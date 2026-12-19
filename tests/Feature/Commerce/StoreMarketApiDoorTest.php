<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\Api\StoreMarketApiController;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-002(c)` — WHO MAY READ THE STORE'S MARKETS FROM THE PHONE, AND WHAT THEY CARRY.
 * =================================================================================================
 *
 * `GET api/admin/store-markets` is the admin-API door onto the reader the web markets screen has used
 * since `PRICE-002` — {@see \App\Support\Commerce\MarketDirectory::forStore()}. The directory's own
 * tenancy and ordering are tested by the web screen's suite; this file asks the questions only an HTTP
 * test on the admin API can — *who gets through `custom.auth`, which store a principal resolves, that
 * the store is never taken from the request, that the per-market price count is this store's own, and
 * that the default-market id and names travel* — because a `Customer`'s and a `DeliveryBoy`'s token
 * both PASS that middleware while `auth('web')` stays null.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_manage_product_is_refused} — the permission verdict.
 *   - {@see test_the_owning_merchant_reads_the_markets} — the positive control.
 *   - {@see test_a_foreign_merchant_reads_only_their_own_markets} — the tenancy control.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, and asserted to be anything but
 * 401. READ ONLY: this door writes nothing and cannot create, rename, (de)activate or delete a market.
 */
class StoreMarketApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/api/admin/store-markets';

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
        /* NOT granted the permission: a type-`admin` merchant is the tenant owner, so limb 2 admits
           them to their OWN markets with no `Manage Product` row — the web twin's behaviour. */
        $this->merchantA = User::find($merchantA->id);
        $this->storeA = (int) $storeA->id;
        $this->categoryA = $this->category($this->storeA);

        [$merchantB, $storeB] = $this->makeTenant();
        $this->merchantB = User::find($merchantB->id);
        $this->storeB = (int) $storeB->id;

        $this->staffWithPermission = $this->makeStaff($this->merchantA);
        $this->grantPermission($this->staffWithPermission, StoreMarketApiController::PERMISSION);
        $this->staffWithPermission = User::find($this->staffWithPermission->id);

        $this->staffNoPermission = $this->makeStaff($this->merchantA);

        $this->operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_reads_the_markets(): void
    {
        $gulf = $this->market($this->storeA, 'Gulf', 'gulf', isDefault: true);
        $sham = $this->market($this->storeA, 'الشام', 'sham');

        $product = $this->product($this->storeA);
        // Two price rows target Gulf, none target الشام.
        $this->priceList($this->storeA, $product, 10.00, $gulf);
        $this->priceList($this->storeA, $product, 9.00, $gulf);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 2);
        $response->assertJsonPath('data.default_market_id', $gulf);

        $markets = collect($response->json('data.markets'))->keyBy('id');

        $gulfRow = $markets[$gulf];
        $this->assertSame('Gulf', $gulfRow['name']);
        $this->assertSame('gulf', $gulfRow['code']);
        $this->assertTrue($gulfRow['is_default']);
        $this->assertTrue($gulfRow['is_active']);
        $this->assertSame(2, $gulfRow['price_count'], 'two price rows target Gulf');

        $shamRow = $markets[$sham];
        $this->assertSame('الشام', $shamRow['name'], 'the Arabic market name travels intact');
        $this->assertFalse($shamRow['is_default']);
        $this->assertSame(0, $shamRow['price_count'], 'no price row targets الشام');
    }

    public function test_a_staff_member_with_manage_product_is_admitted(): void
    {
        $this->market($this->storeA, 'Gulf', 'gulf');

        $response = $this->bearer($this->staffWithPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 1);
    }

    public function test_a_staff_member_without_manage_product_is_refused(): void
    {
        $this->market($this->storeA, 'Gulf', 'gulf');

        $response = $this->bearer($this->staffNoPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.markets'), 'a refusal must carry no markets');
    }

    public function test_a_foreign_merchant_reads_only_their_own_markets(): void
    {
        $this->market($this->storeA, 'Gulf', 'gulf');

        /* No `store_id` is read from the request; the store is resolved from the principal, so
           merchant B reads STORE_B's markets — empty — and never STORE_A's rows. */
        $response = $this->bearer($this->merchantB)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 0);
        $this->assertSame([], $response->json('data.markets'), "store A's market must not leak to store B");
        $this->assertNull($response->json('data.default_market_id'), 'store B has no default market');
    }

    // ---- caller-supplied store_id cannot widen the tenant set -----------------------------------

    public function test_a_foreign_store_id_in_the_query_resolves_nothing(): void
    {
        $this->market($this->storeA, 'Gulf', 'gulf');

        $response = $this->bearer($this->merchantB)->getJson(self::URI . '?store_id=' . $this->storeA);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the per-market price count is this store's own -----------------------------------------

    public function test_the_price_count_does_not_leak_another_stores_rows(): void
    {
        $gulfA = $this->market($this->storeA, 'Gulf', 'gulf');

        // Store B has a market and a price row that targets it. Store A's count for its OWN Gulf must
        // be 0 — the count query is scoped to store A's price rows, never store B's.
        $gulfB = $this->market($this->storeB, 'GulfB', 'gulfb');
        $productB = $this->product($this->storeB);
        $this->priceList($this->storeB, $productB, 5.00, $gulfB);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $row = collect($response->json('data.markets'))->firstWhere('id', $gulfA);
        $this->assertSame(0, $row['price_count'], "store B's price rows must not be counted for store A");
    }

    // ---- the operator's refusal -----------------------------------------------------------------

    public function test_an_operator_who_selected_no_store_is_refused_no_store(): void
    {
        $this->market($this->storeA, 'Gulf', 'gulf');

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
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-mk@example.test',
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
            'name' => 'Driver', 'email' => 'driver-mk@example.test',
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
        $this->market($this->storeA, 'Gulf', 'gulf');
        $this->market($this->storeA, 'Levant', 'levant');

        $response = $this->bearer($this->merchantA)->getJson(self::URI . '?per_page=1&page=1');

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.per_page', 1);
        $response->assertJsonPath('data.total', 2);
        $response->assertJsonPath('data.last_page', 2);
        $this->assertCount(1, $response->json('data.markets'), 'one market to a page of one');
    }

    // ---- READ ONLY: a GET mutates no market row -------------------------------------------------

    public function test_the_read_writes_no_market_row(): void
    {
        $gulf = $this->market($this->storeA, 'Gulf', 'gulf', isDefault: true);

        $before = DB::table('store_markets')->where('store_id', $this->storeA)->count();
        $beforeDefault = DB::table('store_markets')->where('store_id', $this->storeA)->where('is_default', 1)->count();

        $this->bearer($this->merchantA)->getJson(self::URI)->assertOk();

        $this->assertSame(
            $before,
            DB::table('store_markets')->where('store_id', $this->storeA)->count(),
            'a read of the markets minted or removed a row — a GET must write nothing'
        );
        $this->assertSame(
            $beforeDefault,
            DB::table('store_markets')->where('store_id', $this->storeA)->where('is_default', 1)->count(),
            'a read must not change which market is the default'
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

    private function category(int $storeId): int
    {
        return (int) Category::withoutGlobalScopes()->create([
            'name' => 'Cat-' . $this->uniqueFixtureRef(),
            'slug' => 'c-' . $this->uniqueFixtureRef(),
            'store_id' => $storeId,
            'created_by' => 1,
        ])->id;
    }

    private function product(int $storeId): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => 'P-' . $this->uniqueFixtureRef(),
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

    private function market(int $storeId, string $name, string $code, bool $isDefault = false): int
    {
        return (int) DB::table('store_markets')->insertGetId([
            'store_id' => $storeId,
            'name' => $name,
            'code' => $code,
            'is_default' => $isDefault,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function priceList(int $storeId, int $productId, float $unit, int $marketId): int
    {
        return (int) DB::table('price_lists')->insertGetId([
            'store_id' => $storeId,
            'product_id' => $productId,
            'variant_id' => 0,
            'customer_group_id' => null,
            'market_id' => $marketId,
            'unit_price' => $unit,
            'is_active' => 1,
            'priority' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
