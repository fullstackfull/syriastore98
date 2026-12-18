<?php

namespace Tests\Feature\Marketing;

use App\Http\Controllers\Api\LoyaltyProgrammeApiController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use App\Support\Loyalty\LoyaltyLedger;
use App\Support\Loyalty\LoyaltyProgramme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-005(a)` — WHO MAY READ THE LOYALTY PROGRAMME FROM THE PHONE, AND WHAT IT CARRIES.
 * =================================================================================================
 *
 * `GET api/admin/loyalty-programme` is the admin-API twin of the web loyalty screen
 * ({@see \App\Http\Controllers\LoyaltyProgrammeController::index()}). This file asks the questions
 * only an HTTP test on the admin API can — *who gets through `custom.auth`, which store a principal
 * resolves, that the store is never taken from the request, and that the authz has NO tenant-owner
 * pass* — because a `Customer`'s and a `DeliveryBoy`'s token both PASS that middleware while
 * `auth('web')` stays null.
 *
 * THE DECISIVE DIFFERENCE FROM THE INVENTORY/PRICING/SHIPPING DOORS is that a type-`admin` tenant
 * owner who does NOT hold `Manage Loyalty` is REFUSED here, because the web twin gates through
 * {@see \App\Services\MarketingScreenAccess} which carries no `creatorId()` pass — an owner decision
 * `SavedViewPolicy` pins. {@see test_a_tenant_owner_without_manage_loyalty_is_refused} is that leg,
 * and it would FAIL if the door copied the owner-pass the other doors carry.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_manage_loyalty_is_refused} — the permission verdict.
 *   - {@see test_the_entitled_merchant_reads_the_programme} — the positive control.
 *   - {@see test_a_foreign_merchant_reads_only_their_own_programme} — the tenancy control.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, and asserted to be anything but
 * 401. READ ONLY: this door writes nothing — no setting row and no ledger row.
 */
class LoyaltyProgrammeApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/api/admin/loyalty-programme';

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

        /* The ledger table is the programme's substrate; the vendored `customers.total_club_point`
           column is absent under RefreshDatabase, so `substrateAvailable()` is true. */
        $this->requireTable('loyalty_point_transactions');

        [$merchantA, $storeA] = $this->makeTenant();
        $this->storeA = (int) $storeA->id;
        /* The entitled owner HOLDS the permission (there is no owner-pass to lean on here). */
        $this->grantPermission($merchantA, LoyaltyProgrammeApiController::PERMISSION);
        $this->merchantA = User::find($merchantA->id);

        [$merchantB, $storeB] = $this->makeTenant();
        $this->storeB = (int) $storeB->id;
        $this->grantPermission($merchantB, LoyaltyProgrammeApiController::PERMISSION);
        $this->merchantB = User::find($merchantB->id);

        /* A type-`admin` tenant owner with NO loyalty permission — refused, unlike the other doors. */
        [$ownerNoPermission] = $this->makeTenant();
        $this->ownerNoPermission = User::find($ownerNoPermission->id);

        $this->staffWithPermission = $this->makeStaff($this->merchantA);
        $this->grantPermission($this->staffWithPermission, LoyaltyProgrammeApiController::PERMISSION);
        $this->staffWithPermission = User::find($this->staffWithPermission->id);

        $this->staffNoPermission = $this->makeStaff($this->merchantA);

        $this->operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_entitled_merchant_reads_the_programme(): void
    {
        LoyaltyProgramme::saveFor($this->storeA, $this->merchantA->id, true, 2.0, 0.05, 200, 25, 30);

        // Two members, points earned and some redeemed — so the summary is non-trivial.
        $this->ledgerRow($this->storeA, 11, LoyaltyLedger::EARN, 120.0);
        $this->ledgerRow($this->storeA, 11, LoyaltyLedger::REDEEM, -100.0);
        $this->ledgerRow($this->storeA, 22, LoyaltyLedger::EARN, 80.0);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);

        // The merchant's rules, as they set them. Numeric figures are cast before comparison because
        // JSON encodes a whole float (2.0) as a bare `2`, so a float-strict path assertion is fragile.
        $response->assertJsonPath('data.programme.configured_on', true);
        $response->assertJsonPath('data.programme.rewards_anything', true);
        $this->assertSame(2.0, (float) $response->json('data.programme.points_per_unit'));
        $response->assertJsonPath('data.programme.point_value', '0.05');
        $response->assertJsonPath('data.programme.min_redeem_points', 200);
        $response->assertJsonPath('data.programme.max_order_share', 25);
        $response->assertJsonPath('data.programme.coupon_days', 30);

        // The performance summary, from the ledger.
        $response->assertJsonPath('data.summary.members', 2);
        $this->assertSame(200.0, (float) $response->json('data.summary.earned'));
        $this->assertSame(100.0, (float) $response->json('data.summary.redeemed'));
        $this->assertSame(100.0, (float) $response->json('data.summary.outstanding'));
        // outstanding (100 pts) × point_value (0.05) = 5.00, money as a string to the minor unit.
        $response->assertJsonPath('data.summary.outstanding_value', '5.00');
        $response->assertJsonPath('data.summary.redemptions', 1);

        $response->assertJsonPath('data.availability', 'active');
        $response->assertJsonPath('data.substrate_available', true);
        $response->assertJsonPath('data.vendored_installed', false);
    }

    public function test_a_staff_member_with_manage_loyalty_is_admitted(): void
    {
        $response = $this->bearer($this->staffWithPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.availability', 'off');
    }

    public function test_a_staff_member_without_manage_loyalty_is_refused(): void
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
        LoyaltyProgramme::saveFor($this->storeA, $this->merchantA->id, true, 2.0, 0.05, 200, 25, 30);
        $this->ledgerRow($this->storeA, 11, LoyaltyLedger::EARN, 120.0);

        $response = $this->bearer($this->merchantB)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.programme.configured_on', false);
        $response->assertJsonPath('data.summary.members', 0);
        $this->assertSame(0.0, (float) $response->json('data.summary.earned'));
        $response->assertJsonPath('data.availability', 'off');
    }

    // ---- NO tenant-owner pass: the difference this door exists to hold ---------------------------

    public function test_a_tenant_owner_without_manage_loyalty_is_refused(): void
    {
        /* A type-`admin` merchant IS the tenant root (`creatorId() === id`). The inventory/pricing/
           shipping doors admit exactly this principal on their owner-limb. This door MUST NOT —
           its web twin gates through MarketingScreenAccess, which carries no owner pass. */
        $this->assertSame((int) $this->ownerNoPermission->creatorId(), (int) $this->ownerNoPermission->id,
            'premise: the fixture is a tenant owner, so this leg measures the absence of the owner-pass');

        $response = $this->bearer($this->ownerNoPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    // ---- availability states --------------------------------------------------------------------

    public function test_the_vendored_add_on_is_reported_rather_than_a_broken_feature(): void
    {
        // The vendored reward-club column exists → this programme stands down and says why.
        Schema::table('customers', function ($table): void {
            $table->float('total_club_point', 15, 2)->default(0)->nullable();
        });

        try {
            LoyaltyProgramme::saveFor($this->storeA, $this->merchantA->id, false, 2.0, 0.05, 200, 25, 30);

            $response = $this->bearer($this->merchantA)->getJson(self::URI);

            $response->assertOk();
            $response->assertJsonPath('status', 1);
            $response->assertJsonPath('data.availability', 'vendored_elsewhere');
            $response->assertJsonPath('data.vendored_installed', true);
            $response->assertJsonPath('data.substrate_available', false);
        } finally {
            Schema::table('customers', function ($table): void {
                $table->dropColumn('total_club_point');
            });
        }
    }

    // ---- caller-supplied store_id cannot widen the tenant set -----------------------------------

    public function test_a_foreign_store_id_in_the_query_resolves_nothing(): void
    {
        LoyaltyProgramme::saveFor($this->storeA, $this->merchantA->id, true, 2.0, 0.05, 200, 25, 30);

        // B names A's store. `forPrincipal` selects only among B's OWN stores, so A's id matches none
        // and resolves to null → `no_store`; A's switched-on programme is never reached.
        $response = $this->bearer($this->merchantB)->getJson(self::URI . '?store_id=' . $this->storeA);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the operator's refusal -----------------------------------------------------------------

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
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-loy@example.test',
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
            'name' => 'Driver', 'email' => 'driver-loy@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    // ---- READ ONLY: a GET mutates no setting row and no ledger row ------------------------------

    public function test_the_read_writes_nothing(): void
    {
        LoyaltyProgramme::saveFor($this->storeA, $this->merchantA->id, true, 2.0, 0.05, 200, 25, 30);
        $this->ledgerRow($this->storeA, 11, LoyaltyLedger::EARN, 120.0);

        $settingsBefore = DB::table('settings')->where('store_id', $this->storeA)->count();
        $ledgerBefore = DB::table('loyalty_point_transactions')->where('store_id', $this->storeA)->count();

        $this->bearer($this->merchantA)->getJson(self::URI)->assertOk();

        $this->assertSame($settingsBefore, DB::table('settings')->where('store_id', $this->storeA)->count(),
            'a read minted or removed a settings row — a GET must write nothing');
        $this->assertSame($ledgerBefore, DB::table('loyalty_point_transactions')->where('store_id', $this->storeA)->count(),
            'a read minted or removed a ledger row — a GET must write nothing');
    }

    // =============================================================================================

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    /** One ledger movement for this programme's own source. */
    private function ledgerRow(int $storeId, int $customerId, string $kind, float $delta): void
    {
        DB::table('loyalty_point_transactions')->insert([
            'store_id' => $storeId,
            'customer_id' => $customerId,
            'kind' => $kind,
            'points_delta' => $delta,
            'source' => LoyaltyProgramme::SOURCE,
            'created_at' => now(),
        ]);
    }
}
