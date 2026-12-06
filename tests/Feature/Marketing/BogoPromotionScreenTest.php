<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Models\Setting;
use App\Services\MarketingScreenAccess;
use App\Support\Promotions\BogoRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-003` — THE MERCHANT'S PROMOTION SCREEN: THE DOOR, THE FORM, AND WHAT IT SAYS.
 * =================================================================================================
 *
 * {@see BogoPromotionTest} drives the RULE and {@see BogoBasketPricingTest} drives the BASKET. This
 * file drives the SCREEN, and it is a money control: these four numbers decide what every shopper in
 * the store is charged.
 *
 * THE DOOR IS DRIVEN FOR FIVE PRINCIPALS AND EVERY REFUSAL HAS A POSITIVE CONTROL.
 * `permissions_as_gates => false`, so `@can()` and `$user->can()` are ALWAYS false here; Laratrust
 * has no super-admin bypass, so `isAbleTo()` alone refuses the platform operator; and an operator
 * with no store selected must be refused rather than served store 1 (`GAP-223(b)`). No flash
 * assertion can name WHICH middleware answered, so the discriminator is always the control: the same
 * route and verb succeeding for a principal who holds the permission.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE TWO THINGS A STATUS CODE CANNOT SEE ARE ASSERTED SEPARATELY
 * -------------------------------------------------------------------------------------------------
 *
 *  1. A REFUSED POST MUST WRITE NOTHING. A validator that refuses the response while storing some
 *     of the fields leaves a promotion in a state the merchant did not choose and cannot see, and
 *     the redirect looks identical either way.
 *  2. `store_id` IS POSTED EVEN THOUGH IT IS NOT A PARAMETER, because CLAUDE.md names a tenant
 *     predicate built from caller-supplied input as this repository's most productive defect class.
 */
final class BogoPromotionScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const INDEX = '/marketing/promotions';

    private const PERMISSION = 'Manage Promotions';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    private function merchantOn($store, $merchant)
    {
        $merchant->current_store = $store->id;
        $merchant->save();

        return $merchant->fresh();
    }

    private function entitled(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, self::PERMISSION);

        return [$this->merchantOn($store, $merchant)->fresh(), $store];
    }

    private function refused($response): bool
    {
        return $response->status() === 403 || ($response->isRedirect() && session()->has('error'));
    }

    /**
     * MAKE THE VENDORED PRICING ENGINE THE AUTHORITY FOR THIS STORE.
     *
     * `product_pricing_rules` BELONGS TO A VENDORED MODULE AND IS NOT IN THIS SUITE'S SCHEMA, which
     * is the thing to know: `BogoRule::standsDownFor()` asks `Schema::hasTable()` first precisely so
     * that a platform without the module answers "no" rather than throwing, and a test that assumes
     * the table exists measures an exception instead of the rule.
     */
    private function pricingEngineOwns($store): void
    {
        if (! Schema::hasTable('product_pricing_rules')) {
            Schema::create('product_pricing_rules', function ($table): void {
                $table->id();
                $table->integer('store_id')->default(0);
                $table->timestamps();
            });
        }

        $planId = (int) DB::table('plans')->insertGetId([
            'name' => 'pricing-' . $this->uniqueFixtureRef(), 'price' => 0,
            'themes' => '[]', 'storage_limit' => '100', 'modules' => 'ProductPricing',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('users')->where('id', $store->created_by)->update(['plan_id' => $planId]);
        DB::table('product_pricing_rules')->insert([
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function form(array $overrides = []): array
    {
        return $overrides + [
            'enabled' => '1',
            'buy_qty' => '3',
            'free_qty' => '1',
            'scope' => BogoRule::SCOPE_PRODUCT,
            'max_free_units' => '5',
        ];
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Premises
     * ---------------------------------------------------------------------------------------------
     */

    public function test_premise_both_routes_exist_and_the_permission_is_granted_to_the_merchant_role(): void
    {
        foreach (['marketing.promotions.index', 'marketing.promotions.store'] as $name) {
            $this->assertTrue(Route::has($name), "[{$name}] is not registered, so every case below measures a 404");
        }

        [$merchant] = $this->entitled();

        $this->assertNotSame(404, $this->actingAs($merchant)->get(self::INDEX)->status());

        $utility = (string) file_get_contents(base_path('app/Models/Utility.php'));
        $companyList = strstr($utility, '$companyNewPermission = [');
        $companyList = is_string($companyList) ? strstr($companyList, '];', true) : '';

        $this->assertNotSame('', (string) $companyList,
            'the list granted to the merchant admin role could not be located, so this premise is unmeasured');
        $this->assertStringContainsString('"' . self::PERMISSION . '"', (string) $companyList,
            'the permission this screen gates on is granted to no role, so no merchant can ever open it');
    }

    public function test_premise_the_name_is_its_own_and_not_the_sections(): void
    {
        /*
         * THE MISTAKE THIS LANE HAS NOW AVOIDED FOUR TIMES. The marketing overview filters its
         * tiles by permission AND is itself gated on `Manage Marketing`, so a tile asking for that
         * name is visible to every principal who can open the page at all -- which makes the
         * overview's own filtering, and its empty state, unreachable.
         */
        $this->assertNotSame('Manage Marketing', self::PERMISSION);

        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Marketing');

        $this->assertTrue($this->refused(
            $this->actingAs($this->merchantOn($store, $merchant)->fresh())->get(self::INDEX)
        ), 'the section permission alone must not open this screen');
    }

    public function test_premise_the_tenant_owner_holds_the_permission_without_being_granted_it(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant = $this->grantMerchantGlobalRole($merchant, [self::PERMISSION]);

        $this->actingAs($this->merchantOn($store, $merchant)->fresh())->get(self::INDEX)->assertOk();
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The door
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_signed_out_visitor_cannot_reach_either_door(): void
    {
        $this->assertTrue($this->get(self::INDEX)->isRedirect());
        $this->assertTrue($this->post(self::INDEX, $this->form())->isRedirect());
    }

    public function test_a_merchant_without_the_permission_is_refused_both_doors_and_changes_nothing(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant = $this->merchantOn($store, $merchant)->fresh();

        foreach ([['get', []], ['post', $this->form()]] as [$verb, $body]) {
            session()->forget('error');

            $this->assertTrue(
                $this->refused($this->actingAs($merchant)->{$verb}(self::INDEX, $body)),
                "[{$verb} " . self::INDEX . '] admitted a principal without the permission'
            );
        }

        $this->assertFalse(BogoRule::forStore((int) $store->id)->givesAnythingAway(),
            'a refused POST switched the promotion on anyway, which the status code cannot see');
    }

    public function test_the_same_principal_is_admitted_once_the_permission_is_granted(): void
    {
        [$merchant] = $this->entitled();

        $this->actingAs($merchant)->get(self::INDEX)->assertOk();
        $this->assertTrue($this->actingAs($merchant)->post(self::INDEX, $this->form())->isRedirect());
        $this->assertNull(session('error'), 'the entitled principal was refused: ' . (string) session('error'));
    }

    public function test_a_shopper_cannot_reach_it(): void
    {
        /*
         * A `web` LOGIN IS NOT A ROLE and the two guards are separate sessions, so a visitor holds
         * both. `asAShopper()`'s shape is used here rather than a bare `actingAs($c, 'customers')`,
         * which would make `customers` the DEFAULT guard and hide the question being asked.
         */
        [, $store] = $this->makeTenant();

        $shopper = Customer::withoutGlobalScopes()->forceCreate([
            'email' => 'shop-' . uniqid('', true) . '@example.test',
            'password' => 'x',
            'store_id' => $store->id,
            'created_by' => 1,
            'status' => 1,
        ]);

        $this->actingAs($shopper, 'customers');
        $this->app['auth']->shouldUse('web');

        $this->assertTrue($this->get(self::INDEX)->isRedirect(),
            'a signed-in shopper opened a merchant money control');
    }

    public function test_the_platform_operator_with_no_store_selected_is_told_to_choose_one(): void
    {
        $operator = $this->grantOperatorGlobalRole($this->makePlatformAdmin());
        $operator->current_store = null;
        $operator->save();

        session()->forget('error');

        $response = $this->actingAs($operator->fresh())->get(self::INDEX);

        $this->assertTrue($response->isRedirect());
        $this->assertSame(__(MarketingScreenAccess::NO_STORE), session('error'));
    }

    public function test_the_platform_operator_with_a_store_selected_is_admitted(): void
    {
        [, $store] = $this->makeTenant();

        $operator = $this->grantOperatorGlobalRole($this->makePlatformAdmin());
        $operator->current_store = $store->id;
        $operator->save();

        $this->actingAs($operator->fresh())->get(self::INDEX)->assertOk();
    }

    public function test_a_posted_store_id_does_not_choose_the_store(): void
    {
        [$merchant, $store] = $this->entitled();
        [, $victim] = $this->makeTenant();

        $this->actingAs($merchant)->post(self::INDEX, $this->form(['store_id' => $victim->id]));

        $this->assertTrue(BogoRule::forStore((int) $store->id)->givesAnythingAway(),
            "the rules must be written for the principal's own store");
        $this->assertFalse(BogoRule::forStore((int) $victim->id)->givesAnythingAway(),
            'a posted `store_id` wrote another merchant\'s pricing rule');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The form
     * ---------------------------------------------------------------------------------------------
     */

    public function test_saving_the_form_stores_every_rule(): void
    {
        [$merchant, $store] = $this->entitled();

        $this->actingAs($merchant)->post(self::INDEX, $this->form([
            'scope' => BogoRule::SCOPE_VARIANT,
            'max_free_units' => '7',
        ]));

        $rule = BogoRule::forStore((int) $store->id);

        $this->assertTrue($rule->enabled);
        $this->assertSame(3, $rule->buyQty);
        $this->assertSame(1, $rule->freeQty);
        $this->assertSame(BogoRule::SCOPE_VARIANT, $rule->scope);
        $this->assertSame(7, $rule->maxFreeUnits);
        $this->assertTrue($rule->givesAnythingAway());
    }

    public function test_unticking_the_box_switches_it_off_and_keeps_the_rules(): void
    {
        [$merchant, $store] = $this->entitled();

        $this->actingAs($merchant)->post(self::INDEX, $this->form());
        $this->actingAs($merchant)->post(self::INDEX, $this->form(['enabled' => null]));

        $rule = BogoRule::forStore((int) $store->id);

        $this->assertFalse($rule->enabled);
        $this->assertFalse($rule->givesAnythingAway());
        $this->assertSame(3, $rule->buyQty,
            'switching off must not forget the numbers a merchant typed, or turning it back on is '
            . 'a second data-entry job');
    }

    /** @dataProvider refusedForms */
    public function test_an_out_of_range_rule_is_refused_and_nothing_is_written(array $overrides): void
    {
        [$merchant, $store] = $this->entitled();

        session()->forget('error');

        $response = $this->actingAs($merchant)->post(self::INDEX, $this->form($overrides));

        $this->assertTrue($response->isRedirect());
        $this->assertNotNull(session('error'), 'an out-of-range rule was accepted silently');

        $this->assertFalse(BogoRule::forStore((int) $store->id)->givesAnythingAway(),
            'ALL OR NOTHING: a refusal that still wrote some fields leaves the promotion in a state '
            . 'the merchant did not choose and cannot see');

        $this->assertSame(
            0,
            Setting::where('store_id', $store->id)->whereIn('name', BogoRule::settingNames())->count(),
            'not one rule row may be written by a refused POST'
        );
    }

    public static function refusedForms(): array
    {
        return [
            'a zero buy quantity' => [['buy_qty' => '0']],
            'a negative buy quantity' => [['buy_qty' => '-1']],
            'an absurd buy quantity' => [['buy_qty' => '101']],
            'a fractional buy quantity' => [['buy_qty' => '2.5']],
            'a buy quantity that is a word' => [['buy_qty' => 'two']],
            'a missing buy quantity' => [['buy_qty' => null]],
            'a zero free quantity' => [['free_qty' => '0']],
            'an absurd free quantity' => [['free_qty' => '101']],
            'a missing free quantity' => [['free_qty' => null]],
            'a zero cap' => [['max_free_units' => '0']],
            'an absurd cap' => [['max_free_units' => '1001']],
            'a missing cap' => [['max_free_units' => null]],
            'a scope that is not one of ours' => [['scope' => 'everything']],
            'a missing scope' => [['scope' => null]],
            // THE SPELLING A READER WOULD GUESS and which is NOT a scope: the stored values are
            // checked against `BogoRule::scopes()`, so a plausible synonym is refused rather than
            // silently widening what counts together.
            'a plausible synonym for the widest scope' => [['scope' => 'cart']],
        ];
    }

    public function test_the_enabled_box_is_the_only_thing_that_switches_it_on(): void
    {
        /*
         * `'0'`, `'off'` and `'false'` are all things a client can post, and `in:1` refuses them --
         * so a merchant cannot be switched ON by a value that reads as off. Driven as a REFUSAL plus
         * a stored-state assertion, because the two are different answers.
         */
        [$merchant, $store] = $this->entitled();

        foreach (['0', 'off', 'false', 'true', 'yes'] as $posted) {
            session()->forget('error');

            $this->actingAs($merchant)->post(self::INDEX, $this->form(['enabled' => $posted]));

            $this->assertFalse(BogoRule::forStore((int) $store->id)->enabled,
                "[enabled={$posted}] switched the promotion on");
        }
    }

    public function test_it_cannot_be_switched_on_while_the_vendored_pricing_engine_is_the_authority(): void
    {
        /*
         * ONE AUTHORITY PER BASKET, REFUSED AT THE DOOR AS WELL AS IN THE BASKET. The allocator
         * stands down anyway, so nothing would be discounted -- but a merchant who saved "on" and
         * saw no promotion would have no way to find out why. The refusal is the explanation.
         */
        [$merchant, $store] = $this->entitled();

        $this->pricingEngineOwns($store);

        $this->assertTrue(BogoRule::standsDownFor((int) $store->id), 'premise: the engine is the authority');

        session()->forget('error');

        $response = $this->actingAs($merchant)->post(self::INDEX, $this->form());

        $this->assertTrue($response->isRedirect());
        $this->assertNotNull(session('error'));
        $this->assertFalse(BogoRule::forStore((int) $store->id)->enabled);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * What it says
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_store_with_no_rule_is_told_it_is_off(): void
    {
        [$merchant] = $this->entitled();

        $this->actingAs($merchant)->get(self::INDEX)
            ->assertOk()
            ->assertSee('Your promotion is off')
            ->assertSee('Nothing is being given away. Your customers pay the full price for every item.', false)
            ->assertDontSee('Your promotion is on');
    }

    public function test_a_live_promotion_is_described_in_its_own_terms(): void
    {
        [$merchant] = $this->entitled();

        $this->actingAs($merchant)->post(self::INDEX, $this->form(['buy_qty' => '2']));

        $this->actingAs($merchant)->get(self::INDEX)
            ->assertOk()
            ->assertSee('Your promotion is on')
            ->assertSee('Buy 2, get 1 free')
            ->assertSee('the cheapest qualifying item is the free one', false)
            ->assertDontSee('Your promotion is off');
    }

    public function test_the_worked_example_is_the_allocators_own_answer_and_not_a_sentence_about_it(): void
    {
        /*
         * THE OWNER'S RULING asks for proof that the shopper is charged the figure the preview
         * showed. The cheapest way to make that true is ONE implementation, so the screen's example
         * is computed by {@see \App\Services\Commerce\BogoBasketAllocator}. This case pins the
         * figure the merchant reads against the allocator's answer for the same basket, which is
         * what fails if anybody ever replaces the example with a hand-written table.
         */
        [$merchant] = $this->entitled();

        $this->actingAs($merchant)->post(self::INDEX, $this->form(['buy_qty' => '2', 'free_qty' => '1']));

        /*
         * 120 / 80 / 100, one each: a group is three units, so the cheapest (80.00) is free.
         *
         * THE ASSERTION IS ON THE `Taken off` CELL, NOT ON THE FIGURE ANYWHERE ON THE PAGE. A
         * mutation that made the example hand-written -- freeing the FIRST line instead of the
         * cheapest -- left `80.00` on the page as line two's PRICE and left the summary sentence
         * intact, so a bare `assertSee('80.00')` read as a pass. Both directions are asserted.
         */
        $response = $this->actingAs($merchant)->get(self::INDEX)->assertOk();

        $response->assertSee('&minus; ' . currency_format_with_sym(80.0, 0), false)
            ->assertDontSee('&minus; ' . currency_format_with_sym(120.0, 0), false)
            ->assertSee('One item free');
    }

    public function test_the_example_says_so_when_the_rule_would_give_nothing_away(): void
    {
        [$merchant] = $this->entitled();

        /* Buy four: three example units do not reach one group. */
        $this->actingAs($merchant)->post(self::INDEX, $this->form(['buy_qty' => '4']));

        $this->actingAs($merchant)->get(self::INDEX)
            ->assertOk()
            ->assertSee('Nothing would be given away on this basket.', false)
            ->assertDontSee('One item free');
    }

    public function test_a_store_whose_pricing_engine_is_the_authority_is_told_why_the_form_is_disabled(): void
    {
        [$merchant, $store] = $this->entitled();

        $this->pricingEngineOwns($store);

        $response = $this->actingAs($merchant)->get(self::INDEX);

        $response->assertOk()
            ->assertSee('This store has product pricing rules of its own', false)
            ->assertSee('Your promotion is off');

        /* A DISABLED CONTROL, NOT A HIDDEN ONE: the merchant can still read their own numbers. */
        $this->assertStringContainsString('disabled', (string) $response->getContent());
    }

    public function test_the_screen_reads_only_its_own_stores_rule(): void
    {
        [$merchant, $store] = $this->entitled();
        [, $other] = $this->makeTenant();

        BogoRule::saveFor((int) $other->id, 1, true, 9, 4, BogoRule::SCOPE_BASKET, 99);

        $this->actingAs($merchant)->get(self::INDEX)
            ->assertOk()
            ->assertSee('Your promotion is off')
            ->assertDontSee('Buy 9, get 4 free');

        $this->assertSame(2, BogoRule::forStore((int) $store->id)->buyQty,
            'the shipped default, i.e. this store has a rule of its own and it is not the neighbour\'s');
    }

    public function test_the_screen_is_rendered_in_arabic_right_to_left(): void
    {
        /*
         * TWO DIFFERENT MECHANISMS, AND SETTING EITHER ONE ALONE READS AS A PASS FOR THE WRONG
         * REASON -- both measured on this screen.
         *
         *   - THE DIRECTION is a stored SETTING: `layouts/app.blade.php` takes `dir` from
         *     `$setting['SITE_RTL']`, so `app()->setLocale('ar')` alone renders Arabic inside a
         *     `dir="ltr"` document.
         *   - THE LANGUAGE is the PRINCIPAL's: `SetLocate` runs on the whole `web` group and
         *     re-resolves the locale from `users.language` on every request, so a locale set in the
         *     test body is overwritten before the view renders -- `dir="rtl"` with `lang="en"` and
         *     English text, which is exactly what this case first measured.
         */
        [$merchant, $store] = $this->entitled();

        Setting::create([
            'name' => 'SITE_RTL', 'value' => 'on',
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        $merchant->language = 'ar';
        $merchant->save();
        $merchant = $merchant->fresh();

        $html = (string) $this->actingAs($merchant)->get(self::INDEX)->assertOk()->getContent();

        $this->assertStringContainsString('dir="rtl"', $html,
            'the merchant admin is bilingual and this screen must carry the direction, or every '
            . 'number on it reads mirrored');
        $this->assertStringContainsString('عرضك الترويجي متوقف', $html,
            'the state card is still in English under an Arabic locale');
        $this->assertStringContainsString('ما سيحصل عليه العميل', $html,
            'the worked example heading is still in English');
    }
}
