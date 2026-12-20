<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\Api\PriceListApiController;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-002` — WHO MAY READ THE STORE'S PRICE LISTS FROM THE PHONE, AND WHAT THEY CARRY.
 * =================================================================================================
 *
 * `GET api/admin/price-lists` is the admin-API door onto the reader the web price-list screen has
 * used since `PRICE-002` — {@see \App\Support\Commerce\PriceListDirectory::forStore()}. The
 * directory's own tenancy and shape are tested by the web screen's Feature suite; this file asks
 * the questions only an HTTP test on the admin API can — *who gets through `custom.auth`, which
 * store a principal resolves, that the store is never taken from the request, that a `unit_price`
 * travels but cannot be MOVED, and that product/segment/market names are resolved through the
 * store's OWN catalogue* — because a `Customer`'s and a `DeliveryBoy`'s token both PASS that
 * middleware while `auth('web')` stays null.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_manage_product_is_refused} — the permission verdict (limb 3
 *     denied).
 *   - {@see test_the_owning_merchant_reads_the_price_lists} — the positive control, so "nobody got
 *     in" cannot pass for a working gate. The merchant is a type-`admin` TENANT OWNER and is NOT
 *     granted the permission, so this also proves limb 2 (the web twin keeps an owner out of their
 *     own pricing only if they lack BOTH owner status and the ability — they never lack owner).
 *   - {@see test_a_foreign_merchant_reads_only_their_own_price_lists} — the tenancy control: the
 *     store is resolved from the PRINCIPAL, so a foreign merchant reads their own (empty) list,
 *     never this store's rows, prices or names.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, and asserted to be anything but
 * 401 — the shipped admin app force-clears its session on a 401. READ ONLY: this door writes
 * nothing and cannot change a single price.
 */
class PriceListApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/api/admin/price-lists';

    private User $merchantA;
    private User $merchantB;
    private User $staffWithPermission;
    private User $staffNoPermission;
    private User $operator;
    private int $storeA;
    private int $storeB;
    private int $categoryA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        [$merchantA, $storeA] = $this->makeTenant();
        /* NOT granted the permission on purpose: a type-`admin` merchant is the tenant owner, so
           limb 2 admits them to their OWN pricing with no `Manage Product` row — exactly the web
           twin's behaviour. The positive control therefore also proves the owner limb. */
        $this->merchantA = User::find($merchantA->id);
        $this->storeA = (int) $storeA->id;
        $this->categoryA = $this->category($this->storeA);

        [$merchantB, $storeB] = $this->makeTenant();
        $this->merchantB = User::find($merchantB->id);
        $this->storeB = (int) $storeB->id;

        /* Staff of store A. One holds `Manage Product` (limb 3 admits them), one holds no role at
           all (the question can be asked and the answer is no). creatorId() resolves to the
           EMPLOYER for both, so neither is a tenant owner. */
        $this->staffWithPermission = $this->makeStaff($this->merchantA);
        $this->grantPermission($this->staffWithPermission, PriceListApiController::PERMISSION);
        $this->staffWithPermission = User::find($this->staffWithPermission->id);

        $this->staffNoPermission = $this->makeStaff($this->merchantA);

        /* The platform operator with no store selected: `isAbleTo()` alone refuses them, so the
           operator-first limb lets them past the permission gate; the store gate then refuses
           because they named none — never store 1 by a literal. */
        $this->operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_reads_the_price_lists(): void
    {
        $product = $this->product($this->storeA, 'Widget');
        $segment = $this->segment($this->storeA, 'Wholesale');
        $market = $this->market($this->storeA, 'Gulf');

        $storeWide = $this->priceList($this->storeA, $product, 12.3450, ['priority' => 0]);
        $targeted = $this->priceList($this->storeA, $product, 9.0000, [
            'customer_group_id' => $segment, 'market_id' => $market, 'priority' => 5,
        ]);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 2);

        $rows = collect($response->json('data.rows'))->keyBy('id');

        $wide = $rows[$storeWide];
        $this->assertSame($product, (int) $wide['product_id']);
        $this->assertSame('Widget', $wide['product_name']);
        $this->assertSame('12.345', $wide['unit_price'], 'trailing zeros must be trimmed to the stored value');
        $this->assertNull($wide['customer_group_id'], 'a store-wide row names no segment');
        $this->assertNull($wide['segment_name']);
        $this->assertNull($wide['market_id'], 'a store-wide row names no market');
        $this->assertNull($wide['market_name']);
        $this->assertTrue($wide['is_active']);

        $tier = $rows[$targeted];
        $this->assertSame('9', $tier['unit_price'], '9.0000 reads 9');
        $this->assertSame($segment, (int) $tier['customer_group_id']);
        $this->assertSame('Wholesale', $tier['segment_name'], 'the segment name is resolved store-scoped');
        $this->assertSame($market, (int) $tier['market_id']);
        $this->assertSame('Gulf', $tier['market_name'], 'the market name is resolved store-scoped');
        $this->assertSame(5, $tier['priority']);
    }

    public function test_a_staff_member_with_manage_product_is_admitted(): void
    {
        $product = $this->product($this->storeA, 'Thing');
        $this->priceList($this->storeA, $product, 5.00);

        $response = $this->bearer($this->staffWithPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 1);
    }

    public function test_a_staff_member_without_manage_product_is_refused(): void
    {
        $product = $this->product($this->storeA, 'Thing');
        $this->priceList($this->storeA, $product, 5.00);

        $response = $this->bearer($this->staffNoPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.rows'), 'a refusal must carry no price rows');
    }

    public function test_a_foreign_merchant_reads_only_their_own_price_lists(): void
    {
        $product = $this->product($this->storeA, 'Secret');
        $this->priceList($this->storeA, $product, 77.00);

        /* A valid token for a REAL merchant of another tenant. No `store_id` is read from the
           request; the store is resolved from the principal, so merchant B reads STORE_B's list —
           empty — and never STORE_A's rows, prices or product name. */
        $response = $this->bearer($this->merchantB)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 0);
        $this->assertSame([], $response->json('data.rows'), "store A's price row must not leak to store B");
    }

    // ---- caller-supplied store_id cannot widen the tenant set -----------------------------------

    public function test_a_foreign_store_id_in_the_query_resolves_nothing(): void
    {
        $product = $this->product($this->storeA, 'Secret');
        $this->priceList($this->storeA, $product, 77.00);

        /* Merchant B names STORE A's id in the query string. `AdminApiStore::forPrincipal` selects
           only among the principal's OWN stores, so the named id matches none and the store gate
           refuses — the caller cannot read another tenant's list by naming it. */
        $response = $this->bearer($this->merchantB)->getJson(self::URI . '?store_id=' . $this->storeA);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the operator's refusal -----------------------------------------------------------------

    public function test_an_operator_who_selected_no_store_is_refused_no_store(): void
    {
        $product = $this->product($this->storeA, 'Thing');
        $this->priceList($this->storeA, $product, 5.00);

        $response = $this->bearer($this->operator)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the token-boundary trap: a merchant alone proves nothing -------------------------------

    public function test_a_shoppers_token_is_refused(): void
    {
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-pl@example.test',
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
            'name' => 'Driver', 'email' => 'driver-pl@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    // ---- a foreign-id row renders blank, never another tenant's name ----------------------------

    public function test_a_row_naming_a_foreign_segment_or_market_renders_blank(): void
    {
        $product = $this->product($this->storeA, 'Widget');

        /* A segment and a market that belong to STORE B. A price row of store A that names them
           (as a restored dump might) must render a blank name — the resolvers are store-scoped, so
           store B's label can never travel on store A's row. */
        $foreignSegment = $this->segment($this->storeB, 'B-Only');
        $foreignMarket = $this->market($this->storeB, 'B-Market');
        $row = $this->priceList($this->storeA, $product, 5.00, [
            'customer_group_id' => $foreignSegment, 'market_id' => $foreignMarket,
        ]);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $rendered = collect($response->json('data.rows'))->firstWhere('id', $row);
        $this->assertSame('', $rendered['segment_name'], "store B's segment name must not leak onto store A's row");
        $this->assertSame('', $rendered['market_name'], "store B's market name must not leak onto store A's row");
    }

    // ---- pagination bounds the page -------------------------------------------------------------

    public function test_pagination_bounds_the_page(): void
    {
        $product = $this->product($this->storeA, 'Widget');
        $this->priceList($this->storeA, $product, 1.00);
        $this->priceList($this->storeA, $product, 2.00);

        $response = $this->bearer($this->merchantA)->getJson(self::URI . '?per_page=1&page=1');

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.per_page', 1);
        $response->assertJsonPath('data.total', 2);
        $response->assertJsonPath('data.last_page', 2);
        $this->assertCount(1, $response->json('data.rows'), 'one row to a page of one');
    }

    // ---- READ ONLY: a GET mutates no price row --------------------------------------------------

    public function test_the_read_writes_no_price_row(): void
    {
        $product = $this->product($this->storeA, 'Widget');
        $this->priceList($this->storeA, $product, 5.00);

        $before = DB::table('price_lists')->where('store_id', $this->storeA)->count();
        $beforeRow = DB::table('price_lists')->where('store_id', $this->storeA)->first();

        $this->bearer($this->merchantA)->getJson(self::URI)->assertOk();

        $this->assertSame(
            $before,
            DB::table('price_lists')->where('store_id', $this->storeA)->count(),
            'a read of the price list minted or removed a row — a GET must write nothing'
        );
        $afterRow = DB::table('price_lists')->where('store_id', $this->storeA)->first();
        $this->assertEquals($beforeRow->unit_price, $afterRow->unit_price, 'a read must not re-price a row');
    }

    // =============================================================================================

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    private function category(int $storeId): int
    {
        return (int) Category::withoutGlobalScopes()->create([
            'name' => 'Cat-' . $this->uniqueFixtureRef(),
            'slug' => 'c-' . $this->uniqueFixtureRef(),
            'store_id' => $storeId,
            'created_by' => 1,
        ])->id;
    }

    /** A product of the store. `DB::table()`: `created_by`/`track_stock` are NOT NULL and not fillable. */
    private function product(int $storeId, string $name): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => $name,
            'slug' => 'p-' . $this->uniqueFixtureRef(),
            'category_id' => $this->categoryA,
            'price' => 10,
            'track_stock' => 1,
            'product_stock' => 0,
            'store_id' => $storeId,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** A static segment of the store. Returns its id. */
    private function segment(int $storeId, string $name): int
    {
        return (int) DB::table('customer_segments')->insertGetId([
            'store_id' => $storeId,
            'created_by' => 1,
            'name' => $name,
            'kind' => 'static',
            'definition' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** A market of the store. Returns its id. */
    private function market(int $storeId, string $name): int
    {
        return (int) DB::table('store_markets')->insertGetId([
            'store_id' => $storeId,
            'name' => $name,
            'code' => strtolower($name) . '-' . $this->uniqueFixtureRef(),
            'is_default' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function priceList(int $storeId, int $productId, float $unit, array $overrides = []): int
    {
        return (int) DB::table('price_lists')->insertGetId($overrides + [
            'store_id' => $storeId,
            'product_id' => $productId,
            'variant_id' => 0,
            'customer_group_id' => null,
            'market_id' => null,
            'unit_price' => $unit,
            'is_active' => 1,
            'priority' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
