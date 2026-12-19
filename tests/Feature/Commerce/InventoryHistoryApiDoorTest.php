<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\Api\InventoryApiController;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use App\Services\StockCorrections;
use App\Services\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-003` — WHO MAY READ ONE PRODUCT'S STOCK-MOVEMENT HISTORY FROM THE PHONE, AND WHAT TRAVELS.
 * =================================================================================================
 *
 * `GET api/admin/inventory-history?product=<id>` is the admin-API door onto the history screen the
 * web panel renders ({@see \App\Http\Controllers\InventoryController::history()}) — the time-ordered
 * answer to *"why is this 7 and not 9"*, what orders TOOK and GAVE BACK interleaved with what a
 * person or an import SET. `StockHistory`'s own interleave, three-state availability and "no balance"
 * rule are pinned by `Inv003StockHistoryScreenTest`; this file asks the questions only an HTTP test on
 * the admin API can — *who gets through `custom.auth`, which store a principal resolves, that the
 * store and the product are never taken as a widening predicate, that another store's product and its
 * history never leak, that a variant product's history is not empty, and that NO money and NO balance
 * travel* — because a `Customer`'s and a `DeliveryBoy`'s token both PASS that middleware while
 * `auth('web')` stays null.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_manage_products_is_refused} — the permission verdict.
 *   - {@see test_the_owning_merchant_reads_the_history} — the positive control.
 *   - {@see test_a_foreign_products_history_is_refused} — the tenancy control.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, and asserted to be anything but
 * 401. READ ONLY: this door writes no stock column and mints no row.
 */
class InventoryHistoryApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/api/admin/inventory-history';

    private User $merchantA;
    private User $merchantB;
    private User $staffWithPermission;
    private User $staffNoPermission;
    private User $operator;
    private int $storeA;
    private int $storeB;
    private int $categoryA;
    private int $categoryB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        // PREMISE: the two dev-only history tables exist in the test schema, or every history
        // assertion below would be satisfied by an empty table for the wrong reason.
        $this->assertTrue(Schema::hasTable('stock_movements'), 'PREMISE: stock_movements is missing.');
        $this->assertTrue(Schema::hasTable('stock_corrections'), 'PREMISE: stock_corrections is missing.');

        [$merchantA, $storeA] = $this->makeTenant();
        $this->merchantA = User::find($merchantA->id);
        $this->storeA = (int) $storeA->id;
        $this->categoryA = $this->category($this->storeA);

        [$merchantB, $storeB] = $this->makeTenant();
        $this->merchantB = User::find($merchantB->id);
        $this->storeB = (int) $storeB->id;
        $this->categoryB = $this->category($this->storeB);

        $this->staffWithPermission = $this->makeStaff($this->merchantA);
        $this->grantPermission($this->staffWithPermission, InventoryApiController::PERMISSION);
        $this->staffWithPermission = User::find($this->staffWithPermission->id);

        $this->staffNoPermission = $this->makeStaff($this->merchantA);

        $this->operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_reads_the_history(): void
    {
        $product = $this->product($this->storeA, 'Kettle', $this->categoryA, stock: 7);

        // A correction (a person SET the figure) and a movement (an order TOOK from it) in that order.
        StockCorrections::record([
            'store_id' => $this->storeA, 'product_id' => $product,
            'quantity_before' => 9, 'quantity_after' => 10,
            'source' => StockCorrections::SOURCE_MERCHANT_FORM,
            'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
        ]);
        StockMovement::record([
            'store_id' => $this->storeA, 'product_id' => $product, 'order_id' => 4242,
            'direction' => StockMovement::OUT, 'quantity' => 3, 'applied' => true,
            'reason' => StockMovement::REASON_ORDER_PLACE,
        ]);

        $response = $this->bearer($this->merchantA)->getJson(self::URI . '?product=' . $product);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', $this->storeA);
        $response->assertJsonPath('data.product.id', $product);
        $response->assertJsonPath('data.product.name', 'Kettle');
        $response->assertJsonPath('data.records_available.movements', true);
        $response->assertJsonPath('data.records_available.corrections', true);

        $rows = $response->json('data.history');
        $this->assertCount(2, $rows, 'both a movement and a correction are listed');

        // THE TWO KINDS STAY DISTINGUISHABLE — a movement has direction/quantity, a correction
        // before/after; they are never flattened into one signed number.
        $kinds = array_column($rows, 'kind');
        $this->assertContains('movement', $kinds);
        $this->assertContains('correction', $kinds);

        $movement = collect($rows)->firstWhere('kind', 'movement');
        $this->assertSame('out', $movement['direction']);
        $this->assertSame(3, $movement['quantity']);
        $this->assertSame(4242, $movement['order_id']);
        $this->assertNull($movement['before'], 'a movement never knew a before/after');

        $correction = collect($rows)->firstWhere('kind', 'correction');
        $this->assertSame(9, $correction['before']);
        $this->assertSame(10, $correction['after']);
        $this->assertNull($correction['quantity'], 'an absolute write has no delta');

        // NO BALANCE AND NO TOTAL on the envelope (D-15): the thing a reader would reconcile.
        $data = $response->json('data');
        foreach (['balance', 'total', 'running_total', 'sum'] as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $data, "the history envelope must carry no '$forbidden'");
        }
    }

    public function test_a_staff_member_with_manage_products_is_admitted(): void
    {
        $product = $this->product($this->storeA, 'Kettle', $this->categoryA, stock: 5);

        $response = $this->bearer($this->staffWithPermission)->getJson(self::URI . '?product=' . $product);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.product.id', $product);
    }

    public function test_a_staff_member_without_manage_products_is_refused(): void
    {
        $product = $this->product($this->storeA, 'Kettle', $this->categoryA, stock: 5);

        $response = $this->bearer($this->staffNoPermission)->getJson(self::URI . '?product=' . $product);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.history'), 'a refusal must carry no history');
    }

    // ---- the tenancy control: a foreign product is refused, and with a DIFFERENT sentence --------

    public function test_a_foreign_products_history_is_refused(): void
    {
        // Store B owns the product; merchant A names its id. The product is read without a store
        // filter and its store_id compared, so A learns "another store's product", never its history.
        $foreign = $this->product($this->storeB, 'Not yours', $this->categoryB, stock: 5);
        StockMovement::record([
            'store_id' => $this->storeB, 'product_id' => $foreign, 'order_id' => 9,
            'direction' => StockMovement::OUT, 'quantity' => 1, 'applied' => true,
            'reason' => StockMovement::REASON_ORDER_PLACE,
        ]);

        $response = $this->bearer($this->merchantA)->getJson(self::URI . '?product=' . $foreign);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'foreign_product');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.history'), "store B's history must not leak to store A");
    }

    public function test_a_missing_product_is_not_found(): void
    {
        foreach (['', '?product=0', '?product=abc', '?product=-4', '?product=999999'] as $query) {
            $response = $this->bearer($this->merchantA)->getJson(self::URI . $query);

            $response->assertOk();
            $response->assertJsonPath('status', 0);
            $response->assertJsonPath('data.outcome', 'not_found', "query '$query' should be not_found");
            $this->assertNotSame(401, $response->status());
        }
    }

    // ---- caller-supplied store_id cannot widen the tenant set -----------------------------------

    public function test_a_foreign_store_id_in_the_query_resolves_nothing(): void
    {
        $product = $this->product($this->storeA, 'Kettle', $this->categoryA, stock: 5);

        // Merchant B names store A in the selector AND store A's product id. The selector only
        // selects among B's own stores, so it resolves nothing: no_store, before the product.
        $response = $this->bearer($this->merchantB)
            ->getJson(self::URI . '?store_id=' . $this->storeA . '&product=' . $product);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- a variant product's history is not empty ------------------------------------------------

    public function test_a_variant_products_movement_is_listed(): void
    {
        // A variant movement carries variant_id with product_id NULL; a history keyed on product_id
        // alone would be empty. The door reads the variant ids and passes them.
        $product = $this->product($this->storeA, 'Shirt', $this->categoryA, stock: 0, variantProduct: true);
        $variantId = (int) DB::table('product_variants')->insertGetId([
            'product_id' => $product, 'store_id' => $this->storeA,
            'variant' => 'Large', 'sku' => 'L-' . $this->uniqueFixtureRef(),
            'price' => 10, 'stock' => 4, 'created_at' => now(), 'updated_at' => now(),
        ]);

        StockMovement::record([
            'store_id' => $this->storeA, 'variant_id' => $variantId, 'order_id' => 77,
            'direction' => StockMovement::OUT, 'quantity' => 2, 'applied' => true,
            'reason' => StockMovement::REASON_ORDER_PLACE,
        ]);

        $response = $this->bearer($this->merchantA)->getJson(self::URI . '?product=' . $product);
        $response->assertOk();
        $response->assertJsonPath('status', 1);

        $rows = $response->json('data.history');
        $this->assertCount(1, $rows, 'the variant movement is listed under its parent product');
        $this->assertSame($variantId, $rows[0]['variant_id']);
        $this->assertSame(2, $rows[0]['quantity']);

        // The variant label is carried so the client can name the line.
        $labels = array_column($response->json('data.variants'), 'label', 'id');
        $this->assertSame('Large', $labels[$variantId] ?? null);
    }

    // ---- the operator's refusal -----------------------------------------------------------------

    public function test_an_operator_who_selected_no_store_is_refused_no_store(): void
    {
        $product = $this->product($this->storeA, 'Kettle', $this->categoryA, stock: 5);

        $response = $this->bearer($this->operator)->getJson(self::URI . '?product=' . $product);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the token-boundary trap ----------------------------------------------------------------

    public function test_a_shoppers_token_is_refused(): void
    {
        $product = $this->product($this->storeA, 'Kettle', $this->categoryA, stock: 5);
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-invh@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
        ]);

        $response = $this->bearer($customer)->getJson(self::URI . '?product=' . $product);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_drivers_token_is_refused(): void
    {
        $product = $this->product($this->storeA, 'Kettle', $this->categoryA, stock: 5);
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-invh@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI . '?product=' . $product);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    // ---- NO MONEY travels on this door ----------------------------------------------------------

    public function test_no_money_key_travels_in_a_history_row(): void
    {
        $product = $this->product($this->storeA, 'Kettle', $this->categoryA, stock: 7);
        StockMovement::record([
            'store_id' => $this->storeA, 'product_id' => $product, 'order_id' => 4242,
            'direction' => StockMovement::OUT, 'quantity' => 3, 'applied' => true,
            'reason' => StockMovement::REASON_ORDER_PLACE,
        ]);

        $response = $this->bearer($this->merchantA)->getJson(self::URI . '?product=' . $product);
        $response->assertOk();

        foreach ($response->json('data.history') as $row) {
            foreach (['price', 'cost', 'cost_price', 'amount', 'currency', 'currency_code', 'value'] as $money) {
                $this->assertArrayNotHasKey($money, $row, "a history row carried a money key '$money'");
            }
        }
    }

    // ---- READ ONLY: a GET mutates no stock column -----------------------------------------------

    public function test_the_read_writes_no_stock_column(): void
    {
        $product = $this->product($this->storeA, 'Kettle', $this->categoryA, stock: 12);
        StockMovement::record([
            'store_id' => $this->storeA, 'product_id' => $product, 'order_id' => 4242,
            'direction' => StockMovement::OUT, 'quantity' => 3, 'applied' => true,
            'reason' => StockMovement::REASON_ORDER_PLACE,
        ]);

        $before = (int) DB::table('products')->where('id', $product)->value('product_stock');
        $movementsBefore = (int) DB::table('stock_movements')->where('store_id', $this->storeA)->count();

        $this->bearer($this->merchantA)->getJson(self::URI . '?product=' . $product)->assertOk();

        $this->assertSame(
            $before,
            (int) DB::table('products')->where('id', $product)->value('product_stock'),
            'a read of the history changed product_stock — a GET must write no stock column'
        );
        $this->assertSame(
            $movementsBefore,
            (int) DB::table('stock_movements')->where('store_id', $this->storeA)->count(),
            'a read of the history minted a movement row'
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

    private function product(int $storeId, string $name, int $categoryId, int $stock, bool $variantProduct = false): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => $name,
            'slug' => 'p-' . $this->uniqueFixtureRef(),
            'category_id' => $categoryId,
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
}
