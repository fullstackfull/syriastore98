<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Models\Setting;
use App\Services\MarketingScreenAccess;
use App\Support\Loyalty\LoyaltyProgramme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-005` — THE MERCHANT'S LOYALTY RULES SCREEN: THE DOOR, THE FORM, AND WHAT IT REFUSES.
 * =================================================================================================
 *
 * THE DOOR IS DRIVEN FOR FOUR PRINCIPALS AND EVERY REFUSAL HAS A POSITIVE CONTROL.
 * `permissions_as_gates => false`, so `@can()` and `$user->can()` are ALWAYS false here; Laratrust
 * has no super-admin bypass, so `isAbleTo()` alone refuses the platform operator; and an operator
 * with no store selected must be refused rather than served store 1 (`GAP-223(b)`).
 *
 * NO FLASH ASSERTION CAN NAME WHICH MIDDLEWARE ANSWERED, so the discriminator is the control: the
 * SAME route and verb succeeding for a principal who holds the permission.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE WRITE IS DRILLED AS A MONEY CONTROL, BECAUSE THAT IS WHAT IT IS
 * -------------------------------------------------------------------------------------------------
 *
 * These five rules decide what every shopper earns and what a point is worth when they spend it. So
 * a refused POST must leave the stored rules UNCHANGED -- a validator that refuses the response while
 * writing some of the fields is the defect a status-code assertion cannot see -- and `store_id` is
 * posted even though it is not a parameter, because CLAUDE.md names a tenant predicate built from
 * caller-supplied input as this repository's most productive defect class.
 */
final class LoyaltyScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const INDEX = '/marketing/loyalty';

    private const PERMISSION = 'Manage Loyalty';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->requireTable('loyalty_point_transactions');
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

    private function form(array $overrides = []): array
    {
        return $overrides + [
            'enabled' => '1',
            'points_per_unit' => '2',
            'point_value' => '0.05',
            'min_redeem_points' => '200',
            'max_order_share' => '25',
            'coupon_days' => '30',
        ];
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Premises
     * ---------------------------------------------------------------------------------------------
     */

    public function test_premise_both_routes_exist_and_the_permission_is_granted_to_the_merchant_role(): void
    {
        foreach (['marketing.loyalty.index', 'marketing.loyalty.store'] as $name) {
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
        $this->assertNotSame('Manage Marketing', self::PERMISSION);

        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Marketing');

        $this->assertTrue($this->refused(
            $this->actingAs($this->merchantOn($store, $merchant)->fresh())->get(self::INDEX)
        ), 'the section permission alone must not open this screen, or the overview cannot filter '
            . 'its own tile and its empty state is unreachable');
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

        $this->assertFalse(LoyaltyProgramme::forStore((int) $store->id)->enabled,
            'a refused POST switched the programme on anyway, which the status code cannot see');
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

        $this->assertTrue(LoyaltyProgramme::forStore((int) $store->id)->enabled,
            'the rules must be written for the principal\'s own store');
        $this->assertFalse(LoyaltyProgramme::forStore((int) $victim->id)->enabled,
            'a posted `store_id` wrote another merchant\'s reward rules');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The form
     * ---------------------------------------------------------------------------------------------
     */

    public function test_saving_the_form_stores_every_rule(): void
    {
        [$merchant, $store] = $this->entitled();

        $this->actingAs($merchant)->post(self::INDEX, $this->form());

        $programme = LoyaltyProgramme::forStore((int) $store->id);

        $this->assertTrue($programme->enabled);
        $this->assertSame(2.0, $programme->pointsPerUnit);
        $this->assertSame(0.05, $programme->pointValue);
        $this->assertSame(200, $programme->minRedeemPoints);
        $this->assertSame(25, $programme->maxOrderSharePercent);
        $this->assertSame(30, $programme->couponDays);
        $this->assertTrue($programme->rewardsAnything());
    }

    public function test_unticking_the_box_switches_the_programme_off_and_keeps_the_rules(): void
    {
        [$merchant, $store] = $this->entitled();

        $this->actingAs($merchant)->post(self::INDEX, $this->form());
        $this->actingAs($merchant)->post(self::INDEX, $this->form(['enabled' => null]));

        $programme = LoyaltyProgramme::forStore((int) $store->id);

        $this->assertFalse($programme->enabled);
        $this->assertFalse($programme->rewardsAnything());
        $this->assertSame(2.0, $programme->pointsPerUnit,
            'switching off must not forget the rules a merchant typed, or turning it back on is a '
            . 'second data-entry job');
    }

    /** @dataProvider refusedForms */
    public function test_an_out_of_range_rule_is_refused_and_nothing_is_written(array $overrides): void
    {
        [$merchant, $store] = $this->entitled();

        session()->forget('error');

        $response = $this->actingAs($merchant)->post(self::INDEX, $this->form($overrides));

        $this->assertTrue($response->isRedirect());
        $this->assertNotNull(session('error'), 'an out-of-range rule was accepted silently');

        $this->assertFalse(LoyaltyProgramme::forStore((int) $store->id)->enabled,
            'ALL OR NOTHING: a refusal that still wrote some fields leaves the programme in a state '
            . 'the merchant did not choose and cannot see');

        $this->assertSame(
            0,
            Setting::where('store_id', $store->id)->whereIn('name', LoyaltyProgramme::settingNames())->count(),
            'not one rule row may be written by a refused POST'
        );
    }

    public static function refusedForms(): array
    {
        return [
            'a negative rate' => [['points_per_unit' => '-1']],
            'an absurd rate' => [['points_per_unit' => '999999']],
            'a rate that is a word' => [['points_per_unit' => 'lots']],
            'a negative point value' => [['point_value' => '-0.01']],
            'an absurd point value' => [['point_value' => '10000']],
            'a zero minimum' => [['min_redeem_points' => '0']],
            'a fractional minimum' => [['min_redeem_points' => '10.5']],
            'a share over one hundred' => [['max_order_share' => '101']],
            'a zero share' => [['max_order_share' => '0']],
            'zero validity' => [['coupon_days' => '0']],
            'absurd validity' => [['coupon_days' => '99999']],
            'a missing rate' => [['points_per_unit' => null]],
            'a missing point value' => [['point_value' => null]],
            // SWITCHED ON AND REWARDING NOTHING. Both pass every field-level rule -- 0 is in range --
            // and together they make a programme that is "on" and pays nobody, which every surface
            // then has to explain. The `after()` closure refuses it and names the field.
            'on with a zero rate' => [['points_per_unit' => '0']],
            'on with a zero point value' => [['point_value' => '0']],
        ];
    }

    public function test_a_zero_rate_is_allowed_while_the_programme_is_off(): void
    {
        /*
         * THE OTHER DIRECTION of the pair above, and it matters because the refusal must be about
         * the COMBINATION. A merchant who switches the programme off while clearing the rate has
         * done nothing wrong, and refusing that would trap them.
         */
        [$merchant, $store] = $this->entitled();

        $response = $this->actingAs($merchant)->post(self::INDEX, $this->form([
            'enabled' => null,
            'points_per_unit' => '0',
            'point_value' => '0',
        ]));

        $this->assertTrue($response->isRedirect());
        $this->assertNull(session('error'));
        $this->assertSame(0.0, LoyaltyProgramme::forStore((int) $store->id)->pointsPerUnit);
    }

    public function test_the_programme_cannot_be_switched_on_while_the_vendored_add_on_is_installed(): void
    {
        [$merchant, $store] = $this->entitled();

        Schema::table('customers', function ($table): void {
            $table->float('total_club_point', 15, 2)->default(0)->nullable();
        });

        session()->forget('error');

        $response = $this->actingAs($merchant)->post(self::INDEX, $this->form());

        $this->assertTrue($response->isRedirect());
        $this->assertNotNull(session('error'),
            'the refusal IS the explanation: a merchant who saved a form and saw "on" stored while '
            . 'nothing happened would have no way to find out why');

        $this->assertFalse(LoyaltyProgramme::forStore((int) $store->id)->enabled);

        Schema::table('customers', function ($table): void {
            $table->dropColumn('total_club_point');
        });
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
            ->assertSee('Your loyalty programme is off')
            ->assertSee('Nobody is earning points.', false)
            ->assertDontSee('Your loyalty programme is on');
    }

    public function test_a_live_programme_is_described_in_its_own_terms(): void
    {
        [$merchant] = $this->entitled();

        $this->actingAs($merchant)->post(self::INDEX, $this->form());

        $this->actingAs($merchant)->get(self::INDEX)
            ->assertOk()
            ->assertSee('Your loyalty programme is on')
            ->assertSee('Points outstanding')
            ->assertSee('Points never expire.')
            ->assertDontSee('Your loyalty programme is off');
    }

    public function test_the_screen_reports_only_its_own_stores_figures(): void
    {
        [$merchant, $store] = $this->entitled();
        [, $other] = $this->makeTenant();

        $this->actingAs($merchant)->post(self::INDEX, $this->form(['points_per_unit' => '1']));

        LoyaltyProgramme::saveFor((int) $other->id, 1, true, 1.0, 0.01, 1, 50, 90);
        LoyaltyProgramme::earnForOrder((int) $other->id, 9001, 77001, 4242.0);
        LoyaltyProgramme::earnForOrder((int) $store->id, 9002, 77002, 111.0);

        $response = $this->actingAs($merchant)->get(self::INDEX);

        $response->assertOk();
        $response->assertSee('111.00');
        $response->assertDontSee('4,242.00');
    }

    public function test_the_screen_renders_in_arabic(): void
    {
        [$merchant] = $this->entitled();

        $this->actingAs($merchant)->post(self::INDEX, $this->form());

        $response = $this->actingAs($merchant)
            ->withSession(['LANGUAGE' => 'ar'])
            ->get(self::INDEX);

        $response->assertOk();
        $response->assertSee('برنامج نقاط الولاء يعمل');
        $response->assertSee('النقاط القائمة');
        $response->assertDontSee('Your loyalty programme is on');
    }

    public function test_the_form_carries_a_label_for_every_control(): void
    {
        /*
         * ACCESSIBILITY, ASSERTED RATHER THAN ASSUMED. Each of the five numeric inputs and the
         * checkbox has its own `<label for>`; a number input with only a neighbouring paragraph is
         * unreadable to a screen reader and this form is a money control.
         */
        [$merchant] = $this->entitled();

        $html = $this->actingAs($merchant)->get(self::INDEX)->getContent();

        foreach ([
            'loyalty-enabled',
            'loyalty-points-per-unit',
            'loyalty-point-value',
            'loyalty-min-redeem',
            'loyalty-max-share',
            'loyalty-coupon-days',
        ] as $id) {
            $this->assertStringContainsString('id="' . $id . '"', $html, "[{$id}] is not on the form");
            $this->assertStringContainsString('for="' . $id . '"', $html, "[{$id}] has no label");
        }
    }
}
