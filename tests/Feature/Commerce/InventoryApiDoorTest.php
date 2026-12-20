<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\Api\InventoryApiController;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-002` / `INV-009` — WHO MAY READ THE STOCK-LEVELS CATALOGUE FROM THE PHONE, AND WHAT TRAVELS.
 * =================================================================================================
 *
 * `GET api/admin/inventory` is the admin-API door onto the stock-levels screen the web panel renders
 * ({@see \App\Http\Controllers\InventoryController::index()}) — a paged walk of the store's whole
 * catalogue showing each product's three quantities. The figure engine's own arithmetic and the
 * clamp are tested by `InventoryQuantitySourceAndWarehouseTest` and the web screen's suite; this file
 * asks the questions only an HTTP test on the admin API can — *who gets through `custom.auth`, which
 * store a principal resolves, that the store is never taken from the request, that another store's
 * products and figures never leak, and that a GET writes no stock column* — because a `Customer`'s
 * and a `DeliveryBoy`'s token both PASS that middleware while `auth('web')` stays null.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_manage_products_is_refused} — the permission verdict.
 *   - {@see test_the_owning_merchant_reads_the_catalogue} — the positive control.
 *   - {@see test_a_foreign_merchant_reads_only_their_own_catalogue} — the tenancy control.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, and asserted to be anything but
 * 401. READ ONLY: this door writes no stock column and mints no row.
 */
class InventoryApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/api/admin/inventory';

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
        $this->merchantA = User::find($merchantA->id);
        $this->storeA = (int) $storeA->id;
        $this->categoryA = $this->category($this->storeA);

        [$merchantB, $storeB] = $this->makeTenant();
        $this->merchantB = User::find($merchantB->id);
        $this->storeB = (int) $storeB->id;

        $this->staffWithPermission = $this->makeStaff($this->merchantA);
        $this->grantPermission($this->staffWithPermission, InventoryApiController::PERMISSION);
        $this->staffWithPermission = User::find($this->staffWithPermission->id);

        $this->staffNoPermission = $this->makeStaff($this->merchantA);

        $this->operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_reads_the_catalogue(): void
    {
        $widget = $this->product($this->storeA, 'Widget', stock: 12);
        $gadget = $this->product($this->storeA, 'Gadget', stock: -3); // oversold: INV-009 clamps available to 0

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 2);
        $response->assertJsonPath('data.store_id', $this->storeA);

        $byId = [];
        foreach ($response->json('data.products') as $row) {
            $byId[$row['product']['product_id']] = $row;
        }

        $widgetLine = $byId[$widget]['product'];
        $this->assertSame('Widget', $widgetLine['name']);
        $this->assertSame(12, $widgetLine['recorded']);
        $this->assertSame(12, $widgetLine['available']);
        $this->assertSame([], $byId[$widget]['variants'], 'a simple product has no variant lines');

        /* INV-009: a negative recorded column is NOT an available quantity — available clamps to 0
           while the negative survives in recorded, the merchant's only oversell signal. */
        $gadgetLine = $byId[$gadget]['product'];
        $this->assertSame(-3, $gadgetLine['recorded']);
        $this->assertSame(0, $gadgetLine['available'], 'INV-009: negative stock is never available');
    }

    public function test_a_staff_member_with_manage_products_is_admitted(): void
    {
        $this->product($this->storeA, 'Widget', stock: 5);

        $response = $this->bearer($this->staffWithPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 1);
    }

    public function test_a_staff_member_without_manage_products_is_refused(): void
    {
        $this->product($this->storeA, 'Widget', stock: 5);

        $response = $this->bearer($this->staffNoPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.products'), 'a refusal must carry no catalogue');
    }

    public function test_a_foreign_merchant_reads_only_their_own_catalogue(): void
    {
        $this->product($this->storeA, 'Widget', stock: 5);

        $response = $this->bearer($this->merchantB)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 0);
        $this->assertSame([], $response->json('data.products'), "store A's product must not leak to store B");
    }

    // ---- caller-supplied store_id cannot widen the tenant set -----------------------------------

    public function test_a_foreign_store_id_in_the_query_resolves_nothing(): void
    {
        $this->product($this->storeA, 'Widget', stock: 5);

        $response = $this->bearer($this->merchantB)->getJson(self::URI . '?store_id=' . $this->storeA);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- variant figures are confined to this store's product ----------------------------------

    public function test_a_variant_product_lists_its_own_variant_lines(): void
    {
        $shirt = $this->product($this->storeA, 'Shirt', stock: 0, variantProduct: true);
        $small = $this->variant($this->storeA, $shirt, 'Small', stock: 7);
        $large = $this->variant($this->storeA, $shirt, 'Large', stock: 4);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);
        $response->assertOk();

        $row = collect($response->json('data.products'))->firstWhere('product.product_id', $shirt);
        $this->assertNotNull($row);

        $variants = collect($row['variants'])->keyBy('variant_id');
        $this->assertSame(7, $variants[$small]['recorded'], 'the small variant reports its own stock');
        $this->assertSame(4, $variants[$large]['recorded'], 'the large variant reports its own stock');
        $this->assertStringContainsString('Small', $variants[$small]['name']);
    }

    public function test_another_stores_variant_is_not_listed_under_this_products_heading(): void
    {
        // A product in store A that is a variant product, and a variant row that (through a bad
        // write) names store B. The store_id + product_id predicate must exclude it.
        $shirt = $this->product($this->storeA, 'Shirt', stock: 0, variantProduct: true);
        $mine = $this->variant($this->storeA, $shirt, 'Mine', stock: 2);
        // A variant row carrying store B under store A's product id — must not be listed for store A.
        DB::table('product_variants')->insert([
            'product_id' => $shirt, 'store_id' => $this->storeB, 'variant' => 'Foreign', 'sku' => 'F1',
            'price' => 10, 'stock' => 99, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);
        $response->assertOk();

        $row = collect($response->json('data.products'))->firstWhere('product.product_id', $shirt);
        $labels = collect($row['variants'])->pluck('name')->implode('|');
        $this->assertStringContainsString('Mine', $labels);
        $this->assertStringNotContainsString('Foreign', $labels, "a variant row naming store B must not list under store A");
    }

    // ---- the operator's refusal -----------------------------------------------------------------

    public function test_an_operator_who_selected_no_store_is_refused_no_store(): void
    {
        $this->product($this->storeA, 'Widget', stock: 5);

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
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-inv@example.test',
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
            'name' => 'Driver', 'email' => 'driver-inv@example.test',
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
        $this->product($this->storeA, 'Alpha', stock: 1);
        $this->product($this->storeA, 'Beta', stock: 1);
        $this->product($this->storeA, 'Gamma', stock: 1);

        $response = $this->bearer($this->merchantA)->getJson(self::URI . '?per_page=2&page=1');

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.per_page', 2);
        $response->assertJsonPath('data.total', 3);
        $response->assertJsonPath('data.last_page', 2);
        $this->assertCount(2, $response->json('data.products'), 'two products to a page of two');
    }

    // ---- READ ONLY: a GET mutates no stock column -----------------------------------------------

    public function test_the_read_writes_no_stock_column(): void
    {
        $widget = $this->product($this->storeA, 'Widget', stock: 12);

        $before = (int) DB::table('products')->where('id', $widget)->value('product_stock');

        $this->bearer($this->merchantA)->getJson(self::URI)->assertOk();

        $this->assertSame(
            $before,
            (int) DB::table('products')->where('id', $widget)->value('product_stock'),
            'a read of the stock levels changed product_stock — a GET must write no stock column'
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

    private function product(int $storeId, string $name, int $stock, bool $variantProduct = false): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => $name,
            'slug' => 'p-' . $this->uniqueFixtureRef(),
            'category_id' => $this->categoryA,
            'price' => 10,
            'track_stock' => 1,
            'product_stock' => $stock,
            'variant_product' => $variantProduct ? 1 : 0,
            'store_id' => $storeId,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function variant(int $storeId, int $productId, string $label, int $stock): int
    {
        return (int) DB::table('product_variants')->insertGetId([
            'product_id' => $productId,
            'store_id' => $storeId,
            'variant' => $label,
            'sku' => strtolower($label) . '-' . $this->uniqueFixtureRef(),
            'price' => 10,
            'stock' => $stock,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
