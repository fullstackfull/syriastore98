<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Services\MarketingScreenAccess;
use App\Support\Referrals\ReferralRewards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-005` — THE MERCHANT'S REFERRAL REPORT: WHO MAY OPEN IT, WHOSE FIGURES IT SHOWS, AND WHETHER
 * IT TELLS THE TRUTH ABOUT BEING SWITCHED OFF.
 * =================================================================================================
 *
 * ONE ROUTE, READ-ONLY, NO WRITER. The rule lives in `affiliate_settings`, a vendored-owned table
 * with a vendored editor; a second writer for the same row is the "two authorities for the same
 * rows" drift `ReferralRewards`'s docblock refuses. So there is deliberately no POST to drill, and
 * `test_there_is_no_writer` pins that as a decision rather than an omission -- otherwise a later
 * reader adds one and the two editors disagree about a percentage that pays money.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DOOR IS DRIVEN FOR FOUR PRINCIPALS, AND THE REFUSALS HAVE A POSITIVE CONTROL
 * -------------------------------------------------------------------------------------------------
 *
 * `permissions_as_gates => false`, so `@can()` and `$user->can()` are ALWAYS false here; Laratrust
 * has no super-admin bypass, so `isAbleTo()` alone refuses the platform operator; and an operator
 * with no store selected must be refused rather than served store 1 (`GAP-223(b)`).
 *
 * NO FLASH ASSERTION CAN NAME WHICH MIDDLEWARE ANSWERED -- the plan gate's refusal and the handler's
 * are the same bytes after translation -- so the discriminator is the control: the SAME route
 * succeeding for a principal who holds the permission. A plan gate cannot admit one and refuse the
 * other; only the handler's own predicate can.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE FIGURES ARE ASSERTED INSIDE THE TABLE BODY
 * -------------------------------------------------------------------------------------------------
 *
 * A page-wide `assertSee` of a number is satisfied by a sidebar badge, an order count or a currency
 * symbol somewhere else in the chrome. The reward rows are read out of `<tbody>`.
 */
final class ReferralProgrammeScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const INDEX = '/marketing/referrals';

    private const PERMISSION = 'Manage Referrals';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->requireTable('affiliate_settings');
        $this->requireTable('affiliate_transactions');
    }

    private function merchantOn($store, $merchant)
    {
        $merchant->current_store = $store->id;
        $merchant->save();

        return $merchant->fresh();
    }

    /** A merchant holding the screen's permission, with a store selected. */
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

    private function rule($store, float $percentage, int $enabled = 1, float $minimumPayout = 0.0): void
    {
        DB::table('affiliate_settings')->insert([
            'percentage' => $percentage,
            'minimum_threshold_amount' => $minimumPayout,
            'is_enable' => $enabled,
            'store_id' => $store->id,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function customer($store, int $code = 0, int $usedCode = 0): Customer
    {
        return Customer::withoutGlobalScopes()->forceCreate([
            'email' => 'refscreen-' . uniqid('', true) . '@example.test',
            'password' => 'x',
            'store_id' => $store->id,
            'created_by' => 1,
            'status' => 1,
            'affiliate_code' => $code,
            'used_affiliate_code' => $usedCode,
        ]);
    }

    private function reward($store, int $code, int $orderId, float $finalPrice, float $rate): void
    {
        DB::table('affiliate_transactions')->insert([
            'company_id' => 1,
            'order_id' => $orderId,
            'product_order_id' => $orderId,
            'final_price' => $finalPrice,
            'commission' => $rate,
            'affiliate_code' => $code,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** The rendered `<tbody>` of the rewards table, or '' when the table is absent. */
    private function tableBody(string $html): string
    {
        if (! preg_match('#<tbody>(.*?)</tbody>#s', $html, $m)) {
            return '';
        }

        return $m[1];
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Premises
     * ---------------------------------------------------------------------------------------------
     */

    public function test_premise_the_route_exists_and_the_permission_is_granted_to_the_merchant_role(): void
    {
        $this->assertTrue(Route::has('marketing.referrals.index'));

        [$merchant] = $this->entitled();

        $this->assertNotSame(404, $this->actingAs($merchant)->get(self::INDEX)->status());

        /*
         * THE NAME MUST BE IN `$companyNewPermission` AND NOT MERELY SOMEWHERE IN THE FILE.
         * `Utility::addNewData()` holds several lists and only that one is iterated against the
         * merchant `admin` role, so a name present elsewhere creates a row nothing grants -- which
         * looks identical on screen to the name being absent, i.e. a permanent 403.
         */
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
         * WHY THIS IS A PREMISE AND NOT A STYLE POINT. The marketing overview filters its tiles by
         * permission, and `Manage Marketing` is what gates the overview itself -- so a tile asking
         * for `Manage Marketing` is visible to everybody who can reach the page and the overview's
         * honest empty state becomes unreachable. That is a real failure this lane caused twice:
         * once with the campaign tile and again, with the reasoning written out beside it arguing it
         * was harmless, with this one. `MarketingOverviewScreenTest` is what said so both times.
         */
        $this->assertNotSame('Manage Marketing', self::PERMISSION);

        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Marketing');

        $response = $this->actingAs($this->merchantOn($store, $merchant)->fresh())->get(self::INDEX);

        $this->assertTrue($this->refused($response),
            'the section permission alone must not open this screen, or the overview cannot filter '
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

    public function test_a_signed_out_visitor_cannot_open_it(): void
    {
        $this->assertTrue($this->get(self::INDEX)->isRedirect(),
            'the referral report was served to a guest');
    }

    public function test_a_merchant_without_the_permission_is_refused(): void
    {
        [$merchant, $store] = $this->makeTenant();

        session()->forget('error');

        $response = $this->actingAs($this->merchantOn($store, $merchant)->fresh())->get(self::INDEX);

        $this->assertTrue($this->refused($response),
            'a merchant with no referral permission read their programme report');
    }

    public function test_the_same_principal_is_admitted_once_the_permission_is_granted(): void
    {
        /*
         * THE POSITIVE CONTROL for every refusal above. Without it a 302 from a plan gate, a missing
         * route or a crash is indistinguishable from a 302 from the handler's own predicate.
         */
        [$merchant] = $this->entitled();

        $this->actingAs($merchant)->get(self::INDEX)->assertOk();
    }

    public function test_a_shopper_cannot_open_it(): void
    {
        /*
         * A `customers` SESSION IS NOT A PANEL SESSION. Registration is open and the guards are
         * separate sessions, so a visitor can hold both; this screen must answer to the `web` one.
         */
        [, $store] = $this->makeTenant();
        $shopper = $this->customer($store);

        $this->actingAs($shopper, 'customers');
        $this->app['auth']->shouldUse('web');

        $this->assertTrue($this->get(self::INDEX)->isRedirect(),
            'a signed-in shopper opened a merchant report');
    }

    public function test_the_platform_operator_with_no_store_selected_is_told_to_choose_one(): void
    {
        $operator = $this->grantOperatorGlobalRole($this->makePlatformAdmin());
        $operator->current_store = null;
        $operator->save();

        session()->forget('error');

        $response = $this->actingAs($operator->fresh())->get(self::INDEX);

        $this->assertTrue($response->isRedirect(),
            'an operator with no store selected was served some store\'s referral figures');
        $this->assertSame(__(MarketingScreenAccess::NO_STORE), session('error'));
    }

    public function test_the_platform_operator_with_a_store_selected_is_admitted(): void
    {
        [, $store] = $this->makeTenant();
        $this->rule($store, 10.0);

        $operator = $this->grantOperatorGlobalRole($this->makePlatformAdmin());
        $operator->current_store = $store->id;
        $operator->save();

        $this->actingAs($operator->fresh())->get(self::INDEX)->assertOk();
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * What it says
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_store_with_no_rule_is_told_it_is_off_rather_than_shown_zeros(): void
    {
        [$merchant] = $this->entitled();

        $response = $this->actingAs($merchant)->get(self::INDEX);

        $response->assertOk();
        $response->assertSee('Your referral programme is off');
        $response->assertSee('The reward percentage is set on the affiliate settings screen');
        $response->assertDontSee('Your referral programme is on');
    }

    public function test_a_store_with_a_live_rule_is_told_the_percentage(): void
    {
        [$merchant, $store] = $this->entitled();
        $this->rule($store, 7.5, minimumPayout: 50.0);

        $response = $this->actingAs($merchant)->get(self::INDEX);

        $response->assertOk();
        $response->assertSee('Your referral programme is on');
        $response->assertSee('7.5', false);
        $response->assertSee('not here');
        $response->assertDontSee('Your referral programme is off');
    }

    public function test_the_figures_and_the_reward_rows_are_this_stores_only(): void
    {
        [$merchant, $store] = $this->entitled();
        [, $other] = $this->makeTenant();

        $this->rule($store, 10.0);
        $this->rule($other, 10.0);

        $this->customer($store, 110001);
        $this->customer($store, usedCode: 110001);
        $this->customer($other, 110002, usedCode: 110002);

        $this->reward($store, 110001, 66001, 100.0, 10.0);
        $this->reward($other, 110002, 66002, 999.0, 10.0);

        $response = $this->actingAs($merchant)->get(self::INDEX);

        $response->assertOk();

        $body = $this->tableBody($response->getContent());

        $this->assertNotSame('', $body, 'the rewards table did not render, so nothing below is measured');
        $this->assertStringContainsString('66001', $body);
        $this->assertStringContainsString('110001', $body);

        $this->assertStringNotContainsString('66002', $body,
            'another store\'s reward row was listed');
        $this->assertStringNotContainsString('110002', $body,
            'another store\'s referral code was listed');
        $this->assertStringNotContainsString('999', $body,
            'another store\'s order total was listed');
    }

    public function test_the_commission_shown_is_the_recomputed_one(): void
    {
        /*
         * `affiliate_transactions` CARRIES NO AMOUNT COLUMN -- only `final_price` and the RATE -- so
         * every reader recomputes, and the one reading is `ReferralRewards::commissionOn()`. 7.5% of
         * 19.99 is 1.49985, i.e. 1.50 in minor units. A row showing 1.49 or 1.4998 would mean this
         * screen had its own arithmetic.
         */
        [$merchant, $store] = $this->entitled();
        $this->rule($store, 7.5);
        $this->customer($store, 110003);
        $this->reward($store, 110003, 66003, 19.99, 7.5);

        $body = $this->tableBody($this->actingAs($merchant)->get(self::INDEX)->getContent());

        $this->assertStringContainsString('1.50', $body,
            'expected the commission recomputed through ReferralRewards::commissionOn()');
        $this->assertStringNotContainsString('1.4998', $body);
    }

    public function test_a_reversal_is_reported_as_a_count_and_only_for_this_store(): void
    {
        [$merchant, $store] = $this->entitled();
        [, $other] = $this->makeTenant();

        $this->rule($store, 10.0);

        DB::table('audit_logs')->insert([
            ['action' => ReferralRewards::REVERSED, 'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now()],
            ['action' => ReferralRewards::REVERSED, 'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now()],
            ['action' => ReferralRewards::REVERSED, 'store_id' => $other->id, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $response = $this->actingAs($merchant)->get(self::INDEX);

        $response->assertOk();
        $response->assertSee('2 rewards have been taken back');
    }

    public function test_a_store_with_no_reversal_is_told_so_in_the_singular_free_wording(): void
    {
        [$merchant, $store] = $this->entitled();
        $this->rule($store, 10.0);

        $this->actingAs($merchant)->get(self::INDEX)
            ->assertOk()
            ->assertSee('Nothing has been taken back.');
    }

    public function test_an_empty_programme_says_no_reward_has_been_earned(): void
    {
        [$merchant, $store] = $this->entitled();
        $this->rule($store, 10.0);

        $this->actingAs($merchant)->get(self::INDEX)
            ->assertOk()
            ->assertSee('No reward has been earned yet.');
    }

    public function test_the_screen_renders_in_arabic(): void
    {
        /*
         * `withSession(['LANGUAGE' => 'ar'])` IS THE MERCHANT ADMIN'S INSTRUMENT -- `SetLocate`
         * re-reads the session key per request, so `App::setLocale()` in a test body is undone
         * before the handler runs. (The STOREFRONT ladder is a different one; see
         * `ReferralShopperJourneyTest`.) The expected strings are literals, because the locale leaks
         * between requests and `__()` at assertion time answers in whichever one is current.
         */
        [$merchant, $store] = $this->entitled();
        $this->rule($store, 10.0);

        $response = $this->actingAs($merchant)
            ->withSession(['LANGUAGE' => 'ar'])
            ->get(self::INDEX);

        $response->assertOk();
        $response->assertSee('برنامج الإحالة');
        $response->assertDontSee('Your referral programme is on');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The absence that is a decision
     * ---------------------------------------------------------------------------------------------
     */

    public function test_there_is_no_writer(): void
    {
        /*
         * PINNED AS A DECISION. The percentage pays money and is edited by the vendored module; a
         * second editor here would be two authorities for one row, and a merchant could set a value
         * the module's own screen then shows differently. If a later change adds a POST, this case
         * fails and whoever adds it has to make that argument rather than discover the drift in
         * production.
         */
        $referralRoutes = array_filter(
            Route::getRoutes()->getRoutes(),
            static fn ($route): bool => str_starts_with((string) $route->getName(), 'marketing.referrals.')
        );

        $this->assertNotSame([], $referralRoutes);

        foreach ($referralRoutes as $route) {
            $this->assertSame(['GET', 'HEAD'], $route->methods(),
                '[' . $route->getName() . '] is not read-only. The reward rule lives in a '
                . 'vendored-owned table with a vendored editor; a second writer is the drift '
                . 'ReferralRewards refuses.');
        }
    }
}
