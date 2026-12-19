<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\Api\ShippingZoneApiController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `SHIP-ZONES(a)` — WHO MAY READ THE STORE'S SHIPPING ZONES FROM THE PHONE, AND WHAT THEY CARRY.
 * =================================================================================================
 *
 * `GET api/admin/shipping-zones` is the admin-API twin of the web zones screen
 * ({@see \App\Http\Controllers\ShippingZoneController::index()}). This file asks the questions only an
 * HTTP test on the admin API can — *who gets through `custom.auth`, which store a principal resolves,
 * that the store is never taken from the request, that method names are this store's own, and that NO
 * CHARGE is ever published* — because a `Customer`'s and a `DeliveryBoy`'s token both PASS that
 * middleware while `auth('web')` stays null.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_manage_shipping_zone_is_refused} — the permission verdict.
 *   - {@see test_the_owning_merchant_reads_the_zones} — the positive control.
 *   - {@see test_a_foreign_merchant_reads_only_their_own_zones} — the tenancy control.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, and asserted to be anything but
 * 401. READ ONLY: this door writes nothing and publishes no shipping charge.
 */
class ShippingZoneApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/api/admin/shipping-zones';

    private User $merchantA;
    private User $merchantB;
    private User $staffWithPermission;
    private User $staffNoPermission;
    private User $operator;
    private int $storeA;
    private int $storeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        [$merchantA, $storeA] = $this->makeTenant();
        /* NOT granted the permission: a type-`admin` merchant is the tenant owner, so limb 2 admits
           them to their OWN zones with no `Manage Shipping Zone` row — the web twin's behaviour. */
        $this->merchantA = User::find($merchantA->id);
        $this->storeA = (int) $storeA->id;

        [$merchantB, $storeB] = $this->makeTenant();
        $this->merchantB = User::find($merchantB->id);
        $this->storeB = (int) $storeB->id;

        $this->staffWithPermission = $this->makeStaff($this->merchantA);
        $this->grantPermission($this->staffWithPermission, ShippingZoneApiController::PERMISSION);
        $this->staffWithPermission = User::find($this->staffWithPermission->id);

        $this->staffNoPermission = $this->makeStaff($this->merchantA);

        $this->operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_reads_the_zones(): void
    {
        $gulf = $this->zone($this->storeA, 'Gulf');
        $flat = $this->method($this->storeA, $gulf, 'Flat Rate', cost: 5.00);
        $free = $this->method($this->storeA, $gulf, 'Free shipping', cost: 0.00);
        DB::table('shipping_zones')->where('id', $gulf)->update(['shipping_method' => "$flat,$free"]);

        $this->zone($this->storeA, 'الشام', methodCsv: '');

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 2);

        $zones = collect($response->json('data.zones'))->keyBy('id');

        $gulfRow = $zones[$gulf];
        $this->assertSame('Gulf', $gulfRow['zone_name']);
        $this->assertSame(['Flat Rate', 'Free shipping'], $gulfRow['method_names'], 'both method names, in CSV order');
        $this->assertSame(2, $gulfRow['method_count']);

        // NO MONEY: not one key anywhere in the payload carries a charge.
        $this->assertStringNotContainsStringIgnoringCase('cost', json_encode($response->json('data.zones')), 'no charge key may appear on this door');
    }

    public function test_a_staff_member_with_manage_shipping_zone_is_admitted(): void
    {
        $this->zone($this->storeA, 'Gulf');

        $response = $this->bearer($this->staffWithPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 1);
    }

    public function test_a_staff_member_without_manage_shipping_zone_is_refused(): void
    {
        $this->zone($this->storeA, 'Gulf');

        $response = $this->bearer($this->staffNoPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.zones'), 'a refusal must carry no zones');
    }

    public function test_a_foreign_merchant_reads_only_their_own_zones(): void
    {
        $this->zone($this->storeA, 'Gulf');

        /* No `store_id` is read from the request; the store is resolved from the principal, so
           merchant B reads STORE_B's zones — empty — and never STORE_A's rows. */
        $response = $this->bearer($this->merchantB)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 0);
        $this->assertSame([], $response->json('data.zones'), "store A's zone must not leak to store B");
    }

    // ---- method names are confined to this store's zones ----------------------------------------

    public function test_a_method_name_from_another_stores_zone_does_not_leak(): void
    {
        // Store A's zone names, in its CSV, the id of a method that belongs to STORE B's zone. The
        // resolver is confined by `zone_id IN (store A's zone ids)`, so that id resolves to nothing
        // and is dropped — store B's method name never appears on store A's door.
        $zoneA = $this->zone($this->storeA, 'Gulf');
        $ownMethod = $this->method($this->storeA, $zoneA, 'Own Flat', cost: 3.00);

        $zoneB = $this->zone($this->storeB, 'GulfB');
        $foreignMethod = $this->method($this->storeB, $zoneB, 'Foreign Secret Method', cost: 9.00);

        DB::table('shipping_zones')->where('id', $zoneA)->update(['shipping_method' => "$ownMethod,$foreignMethod"]);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $row = collect($response->json('data.zones'))->firstWhere('id', $zoneA);
        $this->assertSame(['Own Flat'], $row['method_names'], "store B's method name must not leak into store A's zone");
        $this->assertSame(1, $row['method_count']);
    }

    // ---- caller-supplied store_id cannot widen the tenant set -----------------------------------

    public function test_a_foreign_store_id_in_the_query_resolves_nothing(): void
    {
        $this->zone($this->storeA, 'Gulf');

        $response = $this->bearer($this->merchantB)->getJson(self::URI . '?store_id=' . $this->storeA);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the operator's refusal -----------------------------------------------------------------

    public function test_an_operator_who_selected_no_store_is_refused_no_store(): void
    {
        $this->zone($this->storeA, 'Gulf');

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
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-sz@example.test',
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
            'name' => 'Driver', 'email' => 'driver-sz@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    // ---- pagination bounds the page -------------------------------------------------------------

    public function test_pagination_bounds_the_page(): void
    {
        $this->zone($this->storeA, 'Gulf');
        $this->zone($this->storeA, 'Levant');

        $response = $this->bearer($this->merchantA)->getJson(self::URI . '?per_page=1&page=1');

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.per_page', 1);
        $response->assertJsonPath('data.total', 2);
        $response->assertJsonPath('data.last_page', 2);
        $this->assertCount(1, $response->json('data.zones'), 'one zone to a page of one');
    }

    // ---- READ ONLY: a GET mutates no zone row ---------------------------------------------------

    public function test_the_read_writes_no_zone_row(): void
    {
        $this->zone($this->storeA, 'Gulf');

        $before = DB::table('shipping_zones')->where('store_id', $this->storeA)->count();

        $this->bearer($this->merchantA)->getJson(self::URI)->assertOk();

        $this->assertSame(
            $before,
            DB::table('shipping_zones')->where('store_id', $this->storeA)->count(),
            'a read of the zones minted or removed a row — a GET must write nothing'
        );
    }

    // =============================================================================================

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    private function zone(int $storeId, string $name, string $methodCsv = ''): int
    {
        return (int) DB::table('shipping_zones')->insertGetId([
            'zone_name' => $name,
            'country_id' => null,
            'state_id' => null,
            'shipping_method' => $methodCsv,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function method(int $storeId, int $zoneId, string $name, float $cost = 0.00): int
    {
        return (int) DB::table('shipping_methods')->insertGetId([
            'method_name' => $name,
            'zone_id' => $zoneId,
            'cost' => $cost,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
