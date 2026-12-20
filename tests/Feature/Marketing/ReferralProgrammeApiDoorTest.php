<?php

namespace Tests\Feature\Marketing;

use App\Http\Controllers\Api\ReferralProgrammeApiController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-005(a)` — WHO MAY READ THE REFERRAL PROGRAMME FROM THE PHONE, AND WHAT IT CARRIES.
 * =================================================================================================
 *
 * `GET api/admin/referral-programme` is the admin-API twin of the web referral screen
 * ({@see \App\Http\Controllers\ReferralProgrammeController::index()}) and the sibling of the loyalty
 * door ({@see LoyaltyProgrammeApiDoorTest}). This file asks the questions only an HTTP test on the
 * admin API can — *who gets through `custom.auth`, which store a principal resolves, that the store
 * is never taken from the request, and that the authz has NO tenant-owner pass* — because a
 * `Customer`'s and a `DeliveryBoy`'s token both PASS that middleware while `auth('web')` stays null.
 *
 * THE DECISIVE DIFFERENCE FROM THE INVENTORY/PRICING/SHIPPING DOORS, as with loyalty, is that a
 * type-`admin` tenant owner who does NOT hold `Manage Referrals` is REFUSED here, because the web
 * twin gates through {@see \App\Services\MarketingScreenAccess} which carries no `creatorId()` pass.
 * {@see test_a_tenant_owner_without_manage_referrals_is_refused} is that leg.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, and asserted to be anything but
 * 401. READ ONLY: this door writes nothing, and it carries SUMMARY ONLY — no reward ledger row.
 */
class ReferralProgrammeApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/api/admin/referral-programme';

    private User $merchantA;
    private User $merchantB;
    private User $ownerNoPermission;
    private User $staffWithPermission;
    private User $staffNoPermission;
    private User $operator;
    private int $storeA;
    private int $storeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        /* The affiliate substrate is the programme's: two tables plus three customer columns. Their
           migrations ship (2026_12_02), so `ReferralRewards::available()` is true under RefreshDatabase
           and the active/off distinction is reachable. */
        $this->requireTable('affiliate_settings');
        $this->requireTable('affiliate_transactions');

        [$merchantA, $storeA] = $this->makeTenant();
        $this->storeA = (int) $storeA->id;
        $this->grantPermission($merchantA, ReferralProgrammeApiController::PERMISSION);
        $this->merchantA = User::find($merchantA->id);

        [$merchantB, $storeB] = $this->makeTenant();
        $this->storeB = (int) $storeB->id;
        $this->grantPermission($merchantB, ReferralProgrammeApiController::PERMISSION);
        $this->merchantB = User::find($merchantB->id);

        /* A type-`admin` tenant owner with NO referral permission — refused, unlike the other doors. */
        [$ownerNoPermission] = $this->makeTenant();
        $this->ownerNoPermission = User::find($ownerNoPermission->id);

        $this->staffWithPermission = $this->makeStaff($this->merchantA);
        $this->grantPermission($this->staffWithPermission, ReferralProgrammeApiController::PERMISSION);
        $this->staffWithPermission = User::find($this->staffWithPermission->id);

        $this->staffNoPermission = $this->makeStaff($this->merchantA);

        $this->operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
    }

    /** Switch a store's referral programme on with a rule. */
    private function enableRule(int $storeId, int $percentage, int $threshold): void
    {
        DB::table('affiliate_settings')->insert([
            'percentage' => $percentage,
            'minimum_threshold_amount' => $threshold,
            'is_enable' => 1,
            'store_id' => $storeId,
            'created_by' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** One reward row in the ledger. */
    private function rewardRow(int $storeId, float $finalPrice, int $commission): void
    {
        DB::table('affiliate_transactions')->insert([
            'company_id' => $storeId,
            'order_id' => 1,
            'product_order_id' => 1,
            'final_price' => $finalPrice,
            'commission' => $commission,
            'affiliate_code' => 123456,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_entitled_merchant_reads_the_programme(): void
    {
        $this->enableRule($this->storeA, 10, 50);
        $this->rewardRow($this->storeA, 200.0, 10);
        $this->rewardRow($this->storeA, 120.0, 10);

        // A referrer and a referred customer, so the two counts are non-trivial.
        Customer::create([
            'first_name' => 'Ref', 'last_name' => 'Rer', 'email' => 'referrer-ref@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA, 'affiliate_code' => 123456,
        ]);
        Customer::create([
            'first_name' => 'Ref', 'last_name' => 'Ed', 'email' => 'referred-ref@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA, 'used_affiliate_code' => 123456,
        ]);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);

        $response->assertJsonPath('data.programme.configured_on', true);
        $this->assertSame(10.0, (float) $response->json('data.programme.percentage'));
        // The payout threshold, money to the minor unit as a string.
        $response->assertJsonPath('data.programme.minimum_payout', '50.00');

        $response->assertJsonPath('data.summary.referrers', 1);
        $response->assertJsonPath('data.summary.referred', 1);
        $response->assertJsonPath('data.summary.rewards', 2);
        // Granted is money as a string to the minor unit — the exact figure is the ledger's, so the
        // contract pinned here is the SHAPE (a 2-dp string), not a hand-computed amount.
        $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', (string) $response->json('data.summary.granted'));

        $response->assertJsonPath('data.availability', 'active');
        $response->assertJsonPath('data.substrate_available', true);
    }

    public function test_a_staff_member_with_manage_referrals_is_admitted(): void
    {
        $response = $this->bearer($this->staffWithPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        // No rule configured for store A → off, and a null rule leaves both money-adjacent fields null.
        $response->assertJsonPath('data.availability', 'off');
        $response->assertJsonPath('data.programme.configured_on', false);
        $response->assertJsonPath('data.programme.percentage', null);
        $response->assertJsonPath('data.programme.minimum_payout', null);
    }

    public function test_a_staff_member_without_manage_referrals_is_refused(): void
    {
        $response = $this->bearer($this->staffNoPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.programme'), 'a refusal must carry no programme');
    }

    public function test_a_foreign_merchant_reads_only_their_own_programme(): void
    {
        // Store A is switched on; store B's merchant must see store B's own (off) programme, never A's.
        $this->enableRule($this->storeA, 10, 50);
        $this->rewardRow($this->storeA, 200.0, 10);

        $response = $this->bearer($this->merchantB)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.programme.configured_on', false);
        $response->assertJsonPath('data.summary.rewards', 0);
        $response->assertJsonPath('data.availability', 'off');
    }

    // ---- NO tenant-owner pass: the difference this door exists to hold ---------------------------

    public function test_a_tenant_owner_without_manage_referrals_is_refused(): void
    {
        $this->assertSame((int) $this->ownerNoPermission->creatorId(), (int) $this->ownerNoPermission->id,
            'premise: the fixture is a tenant owner, so this leg measures the absence of the owner-pass');

        $response = $this->bearer($this->ownerNoPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    // ---- caller-supplied store_id cannot widen the tenant set -----------------------------------

    public function test_a_foreign_store_id_in_the_query_resolves_nothing(): void
    {
        $this->enableRule($this->storeA, 10, 50);

        // B names A's store. `forPrincipal` selects only among B's OWN stores → null → no_store.
        $response = $this->bearer($this->merchantB)->getJson(self::URI . '?store_id=' . $this->storeA);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    public function test_an_operator_who_selected_no_store_is_refused_no_store(): void
    {
        $response = $this->bearer($this->operator)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the token-boundary trap ----------------------------------------------------------------

    public function test_a_shoppers_token_is_refused(): void
    {
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-ref@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
        ]);

        $response = $this->bearer($customer)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_drivers_token_is_refused(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-ref@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    // ---- READ ONLY, and SUMMARY ONLY ------------------------------------------------------------

    public function test_the_read_writes_nothing_and_carries_no_ledger_row(): void
    {
        $this->enableRule($this->storeA, 10, 50);
        $this->rewardRow($this->storeA, 200.0, 10);

        $settingsBefore = DB::table('affiliate_settings')->where('store_id', $this->storeA)->count();
        $txBefore = DB::table('affiliate_transactions')->where('store_id', $this->storeA)->count();

        $response = $this->bearer($this->merchantA)->getJson(self::URI);
        $response->assertOk();

        $this->assertSame($settingsBefore, DB::table('affiliate_settings')->where('store_id', $this->storeA)->count(),
            'a read minted or removed a settings row — a GET must write nothing');
        $this->assertSame($txBefore, DB::table('affiliate_transactions')->where('store_id', $this->storeA)->count(),
            'a read minted or removed a ledger row — a GET must write nothing');

        // SUMMARY ONLY: the body carries the programme and summary blocks, and no `rewards` LIST and no
        // `final_price`/`commission` ledger fields — the money+customer-adjacent rows stay on the web.
        $data = $response->json('data');
        $this->assertArrayHasKey('programme', $data);
        $this->assertArrayHasKey('summary', $data);
        $body = json_encode($data);
        $this->assertStringNotContainsString('final_price', $body, 'a ledger row leaked onto the read door');
        $this->assertStringNotContainsString('commission', $body, 'a ledger row leaked onto the read door');
    }

    // =============================================================================================

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }
}
