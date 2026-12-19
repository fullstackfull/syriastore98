<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\Api\PriceListApiController;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-002` WRITE — WHO MAY CREATE, RE-PRICE AND REMOVE A PRICE-LIST ROW FROM THE PHONE, AND WHAT
 * THE DOORS ENFORCE.
 * =================================================================================================
 *
 * `POST api/admin/price-lists`, `POST api/admin/price-lists/{priceList}` and
 * `DELETE api/admin/price-lists/{priceList}` are the write twins of
 * {@see \App\Http\Controllers\PriceListController::store()}/`update()`/`destroy()`, onto the SAME
 * store-scoped writer ({@see \App\Support\Commerce\PriceListDirectory::create()}/`update()`/
 * `delete()`). This file asks the questions only an HTTP test on the admin API can: who gets through
 * `custom.auth` (a `Customer`'s and a `DeliveryBoy`'s token PASS it while `auth('web')` is null),
 * which store a principal resolves, that the target row id is taken from the ROUTE and never the
 * body, that the web twin's product/segment/market ownership checks hold, and that the `has()` vs
 * `isset()` money rule on `market_id` is preserved.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them for the
 * `price-lists/{priceList}` path:
 *   - {@see test_a_staff_member_without_the_product_permission_is_refused_by_reason} — permission.
 *   - {@see test_the_owning_merchant_reprices_a_row} — the positive control / owner limb.
 *   - {@see test_update_of_a_foreign_or_missing_row_is_not_found} — the tenancy control.
 *
 * Every refusal is HTTP 200 + `status: 0` keyed on `data.outcome`, asserted to be anything but 401.
 */
class PriceListApiWriteDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const CREATE_URI = '/api/admin/price-lists';
    private const ROW_URI = '/api/admin/price-lists/';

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

        [$merchantA, $storeA] = $this->makeTenant();
        $this->merchantA = User::find($merchantA->id);
        $this->storeA = (int) $storeA->id;
        $this->categoryA = $this->category($this->storeA);

        [$merchantB, $storeB] = $this->makeTenant();
        $this->merchantB = User::find($merchantB->id);
        $this->storeB = (int) $storeB->id;
        $this->categoryB = $this->category($this->storeB);

        $this->staffWithPermission = $this->makeStaff($this->merchantA);
        $this->grantPermission($this->staffWithPermission, PriceListApiController::PERMISSION);
        $this->staffWithPermission = User::find($this->staffWithPermission->id);

        $this->staffNoPermission = $this->makeStaff($this->merchantA);

        $this->operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
    }

    // ---- premise: the three write routes are declared once and guarded --------------------------

    public function test_the_premise_that_the_three_write_doors_are_declared_once_and_guarded(): void
    {
        $seen = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/admin/price-lists')) {
                continue;
            }

            $action = $route->getActionName();
            // Only the WRITE handlers of this controller; the GET index is a different door.
            if (! str_contains($action, PriceListApiController::class . '@store')
                && ! str_contains($action, PriceListApiController::class . '@update')
                && ! str_contains($action, PriceListApiController::class . '@destroy')) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }
                $key = $method . ' ' . $uri;
                $this->assertArrayNotHasKey($key, $seen, "route $key is declared more than once");
                $seen[$key] = $route->gatherMiddleware();
            }
        }

        ksort($seen);

        $this->assertSame(
            [
                'DELETE api/admin/price-lists/{priceList}',
                'POST api/admin/price-lists',
                'POST api/admin/price-lists/{priceList}',
            ],
            array_keys($seen),
            'exactly the create POST, the re-price POST and the remove DELETE, each once'
        );

        foreach ($seen as $key => $middleware) {
            $this->assertContains('custom.auth', $middleware, "$key must carry custom.auth");
            $this->assertContains('AdminApiLog', $middleware, "$key must carry AdminApiLog");
        }
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_reprices_a_row(): void
    {
        $product = $this->product($this->storeA, 'Widget');
        $row = $this->priceList($this->storeA, $product, 10.0000, ['priority' => 0]);

        $response = $this->bearer($this->merchantA)->postJson(self::ROW_URI . $row, [
            'unit_price' => '14.50',
            'priority' => 3,
            'is_active' => true,
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);

        $stored = DB::table('price_lists')->where('id', $row)->first();
        // SQLite stores the numeric value (no fixed scale); compare as a number, not the '14.5000'
        // string the MySQL decimal(14,4) column would render.
        $this->assertSame(14.5, (float) $stored->unit_price, 'the price was re-written');
        $this->assertSame(3, (int) $stored->priority);
        // The door returns the refreshed list so the client can adopt it.
        $this->assertNotNull($response->json('data.rows'), 'a confirmed write returns the fresh list');
    }

    public function test_a_staff_member_without_the_product_permission_is_refused_by_reason(): void
    {
        $product = $this->product($this->storeA, 'Thing');
        $row = $this->priceList($this->storeA, $product, 5.00);

        // create
        $create = $this->bearer($this->staffNoPermission)->postJson(self::CREATE_URI, [
            'product_id' => $product, 'unit_price' => '5.00',
        ]);
        $create->assertOk();
        $create->assertJsonPath('status', 0);
        $create->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $create->status());

        // update
        $update = $this->bearer($this->staffNoPermission)->postJson(self::ROW_URI . $row, ['unit_price' => '6.00']);
        $update->assertJsonPath('data.outcome', 'not_authorised');

        // delete
        $delete = $this->bearer($this->staffNoPermission)->deleteJson(self::ROW_URI . $row);
        $delete->assertJsonPath('data.outcome', 'not_authorised');

        // Nothing changed.
        $this->assertSame(5.0, (float) DB::table('price_lists')->where('id', $row)->value('unit_price'));
    }

    public function test_update_of_a_foreign_or_missing_row_is_not_found(): void
    {
        $product = $this->product($this->storeA, 'Secret');
        $rowA = $this->priceList($this->storeA, $product, 77.00);

        // Merchant B names store A's row id in the route. The directory's `where('store_id')` means
        // it matches nothing of B's — reported "not found", and store A's row is untouched.
        $response = $this->bearer($this->merchantB)->postJson(self::ROW_URI . $rowA, ['unit_price' => '1.00']);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_found');
        $this->assertNotSame(401, $response->status());
        $this->assertSame(77.0, (float) DB::table('price_lists')->where('id', $rowA)->value('unit_price'),
            "store A's price must not be touched by store B");

        // A row id that exists nowhere is equally "not found".
        $missing = $this->bearer($this->merchantA)->postJson(self::ROW_URI . '99999', ['unit_price' => '1.00']);
        $missing->assertJsonPath('data.outcome', 'not_found');
    }

    // ---- the gate's three limbs on create -------------------------------------------------------

    public function test_a_staff_member_with_the_product_permission_creates(): void
    {
        $product = $this->product($this->storeA, 'Thing');

        $response = $this->bearer($this->staffWithPermission)->postJson(self::CREATE_URI, [
            'product_id' => $product, 'unit_price' => '5.00',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertSame(1, DB::table('price_lists')->where('store_id', $this->storeA)->count());
    }

    public function test_an_operator_who_selected_no_store_is_refused_no_store(): void
    {
        $product = $this->product($this->storeA, 'Thing');

        $response = $this->bearer($this->operator)->postJson(self::CREATE_URI, [
            'product_id' => $product, 'unit_price' => '5.00',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the token-boundary trap: drive a driver AND a shopper, driver first --------------------

    public function test_non_user_tokens_are_refused_by_the_gate(): void
    {
        $product = $this->product($this->storeA, 'Widget');

        // DRIVER FIRST, so no prior `web` login can leave `auth('web')` holding a merchant: a driver
        // logs into the `deliveryboy` guard and never touches `web`, exactly as in production.
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-plw@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);
        $dr = $this->bearer($driver)->postJson(self::CREATE_URI, ['product_id' => $product, 'unit_price' => '5.00']);
        $dr->assertOk();
        $dr->assertJsonPath('status', 0);
        $dr->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $dr->status());

        $this->app['auth']->forgetGuards();

        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-plw@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
        ]);
        $cu = $this->bearer($customer)->postJson(self::CREATE_URI, ['product_id' => $product, 'unit_price' => '5.00']);
        $cu->assertJsonPath('status', 0);
        $cu->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $cu->status());

        $this->assertSame(0, DB::table('price_lists')->where('store_id', $this->storeA)->count(),
            'no non-User principal created a price row');
    }

    public function test_no_bearer_token_is_a_four_oh_one_from_the_middleware(): void
    {
        // `custom.auth` refuses a missing token BEFORE the handler — the one place a 401 is correct,
        // because the shipped app only force-logs-out when it never had a session to begin with.
        $this->postJson(self::CREATE_URI, ['product_id' => 1, 'unit_price' => '5.00'])->assertStatus(401);
    }

    // ---- create field rules, mirroring the web twin's validator ---------------------------------

    public function test_create_without_a_product_is_refused(): void
    {
        $response = $this->bearer($this->merchantA)->postJson(self::CREATE_URI, ['unit_price' => '5.00']);
        $response->assertJsonPath('data.outcome', 'product_required');
        $this->assertSame(0, DB::table('price_lists')->where('store_id', $this->storeA)->count());
    }

    public function test_create_of_a_foreign_product_is_refused(): void
    {
        // A product of store B. Merchant A cannot attach it to their own store's price list.
        $foreign = $this->product($this->storeB, 'B-Widget');

        $response = $this->bearer($this->merchantA)->postJson(self::CREATE_URI, [
            'product_id' => $foreign, 'unit_price' => '5.00',
        ]);
        $response->assertJsonPath('data.outcome', 'product_not_in_store');
        $this->assertSame(0, DB::table('price_lists')->where('store_id', $this->storeA)->count());
    }

    public function test_create_with_a_non_positive_price_is_refused(): void
    {
        $product = $this->product($this->storeA, 'Widget');

        foreach (['0', '0.00', '-3', 'abc', ''] as $bad) {
            $response = $this->bearer($this->merchantA)->postJson(self::CREATE_URI, [
                'product_id' => $product, 'unit_price' => $bad,
            ]);
            $response->assertJsonPath('data.outcome', 'price_invalid', "price '$bad' must be refused");
        }
        $this->assertSame(0, DB::table('price_lists')->where('store_id', $this->storeA)->count());
    }

    public function test_create_of_a_foreign_segment_or_market_is_refused(): void
    {
        $product = $this->product($this->storeA, 'Widget');
        $foreignSegment = $this->segment($this->storeB, 'B-Only');
        $foreignMarket = $this->market($this->storeB, 'B-Market');

        $seg = $this->bearer($this->merchantA)->postJson(self::CREATE_URI, [
            'product_id' => $product, 'unit_price' => '5.00', 'customer_group_id' => $foreignSegment,
        ]);
        $seg->assertJsonPath('data.outcome', 'segment_not_in_store');

        $mkt = $this->bearer($this->merchantA)->postJson(self::CREATE_URI, [
            'product_id' => $product, 'unit_price' => '5.00', 'market_id' => $foreignMarket,
        ]);
        $mkt->assertJsonPath('data.outcome', 'market_not_in_store');

        $this->assertSame(0, DB::table('price_lists')->where('store_id', $this->storeA)->count());
    }

    public function test_create_rounds_the_price_to_two_decimals_and_defaults_segment_to_every_customer(): void
    {
        $product = $this->product($this->storeA, 'Widget');
        $market = $this->market($this->storeA, 'Gulf');

        $response = $this->bearer($this->merchantA)->postJson(self::CREATE_URI, [
            'product_id' => $product,
            'unit_price' => '12.3456',
            'market_id' => $market,
            'priority' => 7,
            'is_active' => false,
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);

        $stored = DB::table('price_lists')->where('store_id', $this->storeA)->first();
        // 12.3456 rounds to 12.35 before storing. SQLite keeps the numeric value, so compare as a
        // number: the point is that the third decimal was dropped, not the column's render width.
        $this->assertSame(12.35, (float) $stored->unit_price, 'the price is rounded to 2 dp before storing');
        $this->assertNull($stored->customer_group_id, 'the app sends no segment, so a row is every-customer');
        $this->assertSame($market, (int) $stored->market_id);
        $this->assertSame(7, (int) $stored->priority);
        $this->assertSame(0, (int) $stored->is_active, 'is_active:false was honoured');
    }

    public function test_create_can_target_an_owned_segment(): void
    {
        $product = $this->product($this->storeA, 'Widget');
        $segment = $this->segment($this->storeA, 'Wholesale');

        $response = $this->bearer($this->merchantA)->postJson(self::CREATE_URI, [
            'product_id' => $product, 'unit_price' => '9.00', 'customer_group_id' => $segment,
        ]);

        $response->assertJsonPath('status', 1);
        $stored = DB::table('price_lists')->where('store_id', $this->storeA)->first();
        $this->assertSame($segment, (int) $stored->customer_group_id);
    }

    // ---- update: the market `has()` money rule --------------------------------------------------

    public function test_update_with_an_empty_market_clears_it_and_absent_leaves_it(): void
    {
        $product = $this->product($this->storeA, 'Widget');
        $market = $this->market($this->storeA, 'Gulf');
        $row = $this->priceList($this->storeA, $product, 10.00, ['market_id' => $market]);

        // A PRESENT but empty market clears it to "every market" (the merchant's own choice).
        $cleared = $this->bearer($this->merchantA)->postJson(self::ROW_URI . $row, [
            'unit_price' => '10.00', 'market_id' => '',
        ]);
        $cleared->assertJsonPath('status', 1);
        $this->assertNull(DB::table('price_lists')->where('id', $row)->value('market_id'),
            'a present-but-empty market_id clears the market');

        // Put the market back, then send a request that does NOT mention market_id: it must be left
        // alone (the `has()` rule — the `false` sentinel the web twin's comment documents).
        DB::table('price_lists')->where('id', $row)->update(['market_id' => $market]);
        $left = $this->bearer($this->merchantA)->postJson(self::ROW_URI . $row, ['unit_price' => '11.00']);
        $left->assertJsonPath('status', 1);
        $this->assertSame($market, (int) DB::table('price_lists')->where('id', $row)->value('market_id'),
            'a request that does not mention market_id leaves the row market alone');
    }

    public function test_update_of_a_foreign_market_is_refused(): void
    {
        $product = $this->product($this->storeA, 'Widget');
        $row = $this->priceList($this->storeA, $product, 10.00);
        $foreignMarket = $this->market($this->storeB, 'B-Market');

        $response = $this->bearer($this->merchantA)->postJson(self::ROW_URI . $row, [
            'unit_price' => '10.00', 'market_id' => $foreignMarket,
        ]);
        $response->assertJsonPath('data.outcome', 'market_not_in_store');
        $this->assertNull(DB::table('price_lists')->where('id', $row)->value('market_id'));
    }

    public function test_update_with_a_non_positive_price_is_refused(): void
    {
        $product = $this->product($this->storeA, 'Widget');
        $row = $this->priceList($this->storeA, $product, 10.00);

        $response = $this->bearer($this->merchantA)->postJson(self::ROW_URI . $row, ['unit_price' => '0']);
        $response->assertJsonPath('data.outcome', 'price_invalid');
        $this->assertSame(10.0, (float) DB::table('price_lists')->where('id', $row)->value('unit_price'));
    }

    // ---- delete ---------------------------------------------------------------------------------

    public function test_the_owning_merchant_removes_a_row(): void
    {
        $product = $this->product($this->storeA, 'Widget');
        $row = $this->priceList($this->storeA, $product, 10.00);

        $response = $this->bearer($this->merchantA)->deleteJson(self::ROW_URI . $row);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertDatabaseMissing('price_lists', ['id' => $row]);
    }

    public function test_delete_of_a_foreign_or_missing_row_is_not_found(): void
    {
        $product = $this->product($this->storeA, 'Secret');
        $rowA = $this->priceList($this->storeA, $product, 77.00);

        $response = $this->bearer($this->merchantB)->deleteJson(self::ROW_URI . $rowA);
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_found');
        // store B must not delete store A's row
        $this->assertDatabaseHas('price_lists', ['id' => $rowA]);

        $missing = $this->bearer($this->merchantA)->deleteJson(self::ROW_URI . '99999');
        $missing->assertJsonPath('data.outcome', 'not_found');
    }

    // ---- a non-integer route segment is "not found", not a lookup -------------------------------

    public function test_a_non_integer_row_segment_is_not_found(): void
    {
        $response = $this->bearer($this->merchantA)->deleteJson(self::ROW_URI . 'abc');
        // The route may 404 at the router if the param is constrained, or reach the handler and be
        // refused "not found"; either way it is never a 200 success and never a 401.
        $this->assertNotSame(401, $response->status());
        if ($response->status() === 200) {
            $response->assertJsonPath('data.outcome', 'not_found');
        }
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

    private function product(int $storeId, string $name): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => $name,
            'slug' => 'p-' . $this->uniqueFixtureRef(),
            'category_id' => $storeId === $this->storeA ? $this->categoryA : $this->categoryB,
            'price' => 10,
            'track_stock' => 1,
            'product_stock' => 0,
            'store_id' => $storeId,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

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
