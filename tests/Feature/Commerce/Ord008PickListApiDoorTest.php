<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\Api\OrderPickListApiController;
use App\Http\Controllers\OrderPickListController;
use App\Models\DeliveryBoy;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Orders\PickList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `ORD-008` — THE WAVE PICK LIST ON THE ADMIN API: THE FOURTH ORDER DOCUMENT THE APP NEVER HAD.
 * =================================================================================================
 *
 * The gap, measured from both sides: four sibling order documents ship on the web — invoice,
 * shipping label, per-order packing list and this wave — and the admin app has **only the invoice**.
 * `order.pick_list` is a web GET returning a Blade keyed on `?orders[]=`, so a merchant standing in
 * their own warehouse with a phone could not see which SKUs a batch of orders needs.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY REFUSAL IS KEYED ON ITS REASON, NEVER ON ITS STATUS
 * -------------------------------------------------------------------------------------------------
 *
 * `ApiResponser::error()` answers HTTP **200** with `status: 0`, so all three refusals share one
 * status — and share it with a SUCCESS. The web twin's docblock makes the same point about its four
 * 302s. Each case below reads the `message`, and the messages are the web twin's own CONSTANTS, so a
 * drift between the two doors fails here rather than being discovered by a merchant.
 *
 * -------------------------------------------------------------------------------------------------
 * THE HANDLER IS DRIVEN DIRECTLY AS WELL AS OVER HTTP
 * -------------------------------------------------------------------------------------------------
 *
 * `custom.auth` answers 401 for a missing token before `index()` runs, so no HTTP case can reach the
 * handler's own principal test — the shadowing CLAUDE.md records as having hidden `GAP-307`.
 *
 * -------------------------------------------------------------------------------------------------
 * THREE TOKEN KINDS
 * -------------------------------------------------------------------------------------------------
 *
 * `custom.auth` logs a token's owner into the guard matching the TOKENABLE CLASS, so a `Customer`'s
 * and a `DeliveryBoy`'s token both PASS it while `auth('web')` stays null — and a driver is the
 * principal most plausibly near a warehouse, which makes this the endpoint where that trap would
 * have been most expensive.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ORDERS ARE READ BACK RAW
 * -------------------------------------------------------------------------------------------------
 *
 * `Order` is in no `scoped_models` list, so an Eloquent read in a test body carries NO tenant
 * predicate and `Order::find()` reaches every tenant's orders. The foreign-order case therefore
 * asserts the response body, not a model lookup.
 *
 * @see \App\Http\Controllers\Api\OrderPickListApiController
 * @see \App\Http\Controllers\OrderPickListController  the web twin, whose refusals this imports
 * @see \App\Support\Orders\PickList                   the one builder both doors call
 */
class Ord008PickListApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const PATH = 'api/admin/orders/pick-list';

    private const CONTROLLER = 'app/Http/Controllers/Api/OrderPickListApiController.php';

    private const RESOLVER = 'app/Support/Api/AdminApiStore.php';

    /** @return array{merchant: User, store: Store} */
    private function tenant(bool $permitted = true): array
    {
        /* A DECOY TENANT EXISTS IN EVERY CASE, and it burns store id 1 — `getCurrentStore()` answers
           the literal 1 for an operator who has chosen nothing, so a store under test that IS store
           1 would collapse two distinct numbers and the unselected-operator case would pass for the
           wrong reason. */
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();
        $store->default_language = 'en';
        $store->save();

        if ($permitted) {
            $this->grantPermission(User::find($merchant->id), OrderPickListApiController::PERMISSION);
        }

        Cache::forget('admin_details');

        return ['merchant' => User::find($merchant->id), 'store' => $store->fresh()];
    }

    /**
     * ONE ORDER FOR ONE PRODUCT.
     *
     * NO `product_code`, AND THAT IS A PROPERTY OF THE TEST SCHEMA RATHER THAN A SIMPLIFICATION.
     * `products.product_code` is added by the VENDORED `packages/workdo/ProductBarCode` module, so
     * it exists on no migration in this repository and `PackingSlip::productCodes()` guards its read
     * with `Schema::hasColumn()` for exactly that reason. Writing it here is an outright
     * `QueryException` on SQLite — measured, 20 red cases — so every `code` below is null and this
     * file asserts the KEY's presence rather than a value.
     */
    private function orderOf(Store $store, string $name, int $qty, ?int $productId = null): Order
    {
        if ($productId !== null) {
            return $this->orderFor($store, $productId, $name, $qty);
        }

        $product = Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $this->uniqueFixtureRef(),
            'description' => 'x',
            'price' => 10,
            'trending' => 0,
            'status' => 1,
            'variant_product' => 0,
            'track_stock' => 1,
            'product_stock' => 50,
            'stock_status' => 'in_stock',
            'store_id' => $store->id,
            'created_by' => (int) $store->created_by,
        ]);
        (new Product)->flushCache();

        return $this->orderFor($store, (int) $product->id, $name, $qty);
    }

    /**
     * A SECOND ORDER AGAINST A PRODUCT THAT ALREADY EXISTS.
     *
     * THE AGGREGATION KEY IS `product_id:variant_id:name`, SO A SHARED *NAME* IS NOT A SHARED SKU —
     * and the first draft of the aggregation case below created a fresh `Product` per order, got two
     * lines, and read it as a defect. It is not: two products are two SKUs however they are spelled.
     * Aggregation therefore has to be driven with ONE catalogue row named by two orders, which is
     * exactly the warehouse case the wave exists for.
     */
    private function orderFor(Store $store, int $productId, string $name, int $qty): Order
    {
        return $this->makeOrder($store, [
            'product_id' => (string) $productId,
            'delivered_status' => 4,
            'payment_status' => 'Paid',
            'product_json' => json_encode([[
                'product_id' => $productId,
                'name' => $name,
                'qty' => $qty,
                'quantity' => $qty,
                'price' => 10,
                'orignal_price' => 10,
                'final_price' => 10,
                'variant_id' => null,
                'variant_name' => null,
            ]]),
        ]);
    }

    private function customerIn(Store $store): \App\Models\Customer
    {
        return \App\Models\Customer::forceCreate([
            'first_name' => 'Wave',
            'last_name' => 'Probe',
            'email' => 'waveprobe' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
        ]);
    }

    private function driverIn(Store $store): DeliveryBoy
    {
        return DeliveryBoy::forceCreate([
            'name' => 'Driver ' . $this->uniqueFixtureRef(),
            'email' => 'wavedriver' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'contact' => '0100000000',
            'created_by' => $store->created_by,
            'store_id' => $store->id,
        ]);
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    /** @param list<int> $orderIds */
    private function query(array $orderIds, string $extra = ''): string
    {
        $query = http_build_query(['orders' => $orderIds]);

        return self::PATH . '?' . $query . $extra;
    }

    // ───────────────────────────────────────────────────────────── THE ROUTE, BEFORE ANYTHING ELSE

    /**
     * THE PREMISE. KEYED ON `getActionName()` AND NOT ON A LINE, because a later declaration for the
     * same method+URI REPLACES the earlier one and silently drops its middleware.
     */
    public function test_the_route_is_declared_once_inside_the_admin_group_with_the_family_middleware(): void
    {
        $seen = [];

        foreach (Route::getRoutes() as $route) {
            if ($route->uri() !== self::PATH) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }

                $seen[$method] = [
                    'action' => $route->getActionName(),
                    'middleware' => $route->gatherMiddleware(),
                ];
            }
        }

        $this->assertSame(['GET'], array_keys($seen), 'the wave door is not a single GET');

        $this->assertSame(
            OrderPickListApiController::class . '@index',
            $seen['GET']['action']
        );

        foreach (['custom.auth', 'AdminApiLog'] as $expected) {
            $this->assertContains($expected, $seen['GET']['middleware']);
        }
    }

    // ──────────────────────────────────────────────────────────────────── THE DATA IT IS ASKED FOR

    public function test_the_owning_merchant_is_served_the_wave_the_web_document_renders(): void
    {
        $f = $this->tenant();
        $a = $this->orderOf($f['store'], 'Woollen scarf', 3);
        $b = $this->orderFor($f['store'], (int) $a->product_id, 'Woollen scarf', 2);

        $response = $this->bearer($f['merchant'])
            ->getJson($this->query([(int) $a->id, (int) $b->id]));

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        $payload = $response->json('data');

        $this->assertSame(
            ['store_id', 'locale', 'rtl', 'logo', 'orders', 'skus', 'units', 'distinct', 'returned', 'refused', 'max_orders'],
            array_keys($payload)
        );

        $this->assertSame((int) $f['store']->id, $payload['store_id']);
        $this->assertCount(2, $payload['orders']);
        $this->assertSame(5, $payload['units']);
        $this->assertSame(0, $payload['refused']);
        $this->assertSame(PickList::MAX_ORDERS, $payload['max_orders']);
    }

    /**
     * **THE WHOLE REASON THIS DOCUMENT IS NOT PER ORDER.** Two orders naming the same product come
     * back as ONE sku line with the total units on it — a picker fetching nine orders got nine slips
     * and had to add up the same SKU nine times. Asserted on the aggregate, not on the count of
     * lines alone, because a handler that dropped the second order would also answer `distinct: 1`.
     */
    public function test_one_sku_across_two_orders_is_one_line_carrying_the_total(): void
    {
        $f = $this->tenant();
        $a = $this->orderOf($f['store'], 'Woollen scarf', 3);
        $b = $this->orderFor($f['store'], (int) $a->product_id, 'Woollen scarf', 2);

        $payload = $this->bearer($f['merchant'])
            ->getJson($this->query([(int) $a->id, (int) $b->id]))
            ->json('data');

        $this->assertSame(1, $payload['distinct'], 'the two orders did not aggregate onto one line');
        $this->assertCount(1, $payload['skus']);
        $this->assertSame(5, $payload['skus'][0]['quantity']);
        $this->assertCount(2, $payload['skus'][0]['orders'], 'the line does not name both orders');
    }

    /**
     * EVERY SKU LINE CARRIES THE KEYS THE BUILDER ANSWERS WITH, and none is renamed on the way out.
     * A renamed key is how a client ends up parsing a name the server stopped sending — and the app
     * reads keys through helpers that do not throw, so it would show an empty wave and say nothing.
     */
    public function test_every_sku_line_carries_the_builders_own_keys(): void
    {
        $f = $this->tenant();
        $order = $this->orderOf($f['store'], 'Woollen scarf', 3);

        $line = $this->bearer($f['merchant'])
            ->getJson($this->query([(int) $order->id]))
            ->json('data.skus.0');

        $this->assertSame(
            ['product_id', 'variant_id', 'name', 'variant_name', 'code', 'quantity', 'backorder', 'orders'],
            array_keys($line)
        );
        $this->assertIsInt($line['quantity']);
        $this->assertIsBool($line['backorder']);
        $this->assertIsArray($line['orders']);
    }

    /**
     * THE DOCUMENT'S LANGUAGE, DIRECTION AND LOGO COME FROM THE STORE, not from whoever is reading.
     *
     * `P1-SEC-11` criteria 1 and 4: `Utility::Setting()` would hand a platform operator reading a
     * merchant's wave their OWN logo and an `lang="en"` with no direction. Driven with an OPERATOR,
     * because that is the principal for whom the viewer-derived answer differs from the store's.
     */
    public function test_the_wave_takes_its_language_and_direction_from_the_store_not_the_reader(): void
    {
        $f = $this->tenant();
        $f['store']->default_language = 'ar';
        $f['store']->save();
        /*
         * THE COLUMN IS `name`, NOT `key` — a first draft wrote `key` and was an outright
         * `QueryException`. And `Setting` is `Cachable`, with several handlers reading the platform
         * admin through `Cache::remember('admin_details')`, so a fixture written without a flush
         * leaves the payload carrying the PRE-fixture value: the measured false reading CLAUDE.md
         * records three times.
         */
        \App\Models\Setting::create([
            'name' => 'SITE_RTL',
            'value' => 'on',
            'store_id' => $f['store']->id,
            'created_by' => (int) $f['store']->created_by,
        ]);
        (new \App\Models\Setting)->flushCache();
        Cache::flush();

        $order = $this->orderOf($f['store']->fresh(), 'Woollen scarf', 3);

        $operator = $this->makeMerchant(['type' => 'super admin', 'default_language' => 'en']);

        $payload = $this->bearer(User::find($operator->id))
            ->getJson($this->query([(int) $order->id], '&store_id=' . $f['store']->id))
            ->json('data');

        $this->assertSame('ar', $payload['locale'], 'the document took the READER\'s language');
        $this->assertTrue($payload['rtl'], 'the document took the READER\'s direction');
        $this->assertIsString($payload['logo']);
        $this->assertNotSame('', $payload['logo']);
    }

    // ───────────────────────────────────────────────────── AUTHORIZATION, EACH KEYED ON ITS REASON

    public function test_a_merchant_without_the_read_permission_is_refused_by_reason(): void
    {
        $f = $this->tenant(permitted: false);
        $order = $this->orderOf($f['store'], 'Woollen scarf', 3);

        $response = $this->bearer($f['merchant'])->getJson($this->query([(int) $order->id]));

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            OrderPickListController::REFUSED_NOT_AUTHORISED,
            $response->json('message')
        );
        $this->assertSame([], $response->json('data'));
    }

    /**
     * ANOTHER STORE'S ORDER IS ABSENT FROM THE WAVE AND ONLY COUNTED.
     *
     * `Order` is in no `scoped_models` list, so `PickList::forOrders()`'s `where('store_id', …)` is
     * the whole of the isolation. `refused` carries a COUNT and never the ids: echoing back an id
     * belonging to another tenant confirms its existence, and the merchant can neither act on nor
     * verify a number they do not own.
     */
    public function test_a_foreign_order_is_absent_from_the_wave_and_only_counted(): void
    {
        $f = $this->tenant();
        $mine = $this->orderOf($f['store'], 'Woollen scarf', 3);

        [$other, $otherStore] = $this->makeTenant();
        $otherStore->default_language = 'en';
        $otherStore->save();
        $theirs = $this->orderOf($otherStore->fresh(), 'Their secret kettle', 7);

        $response = $this->bearer(User::find($f['merchant']->id))
            ->getJson($this->query([(int) $mine->id, (int) $theirs->id]));

        $payload = $response->json('data');

        $this->assertSame(1, $payload['refused'], 'the foreign order was not reported as refused');
        $this->assertCount(1, $payload['orders']);
        $this->assertSame(3, $payload['units'], 'the foreign order\'s units reached the wave');

        $body = $response->getContent();
        $this->assertStringNotContainsString('Their secret kettle', $body);

        /* READ BACK RAW: the foreign order is still there, so this case measured the predicate and
           not a missing fixture. */
        $this->assertSame(
            (int) $otherStore->id,
            (int) DB::table('orders')->where('id', $theirs->id)->value('store_id')
        );
    }

    /** A WAVE OF NOTHING THIS STORE OWNS IS REFUSED BY REASON, and the refusal still reports the count. */
    public function test_a_wave_of_nothing_this_store_owns_is_refused_by_reason(): void
    {
        $f = $this->tenant();

        [$other, $otherStore] = $this->makeTenant();
        $otherStore->default_language = 'en';
        $otherStore->save();
        $theirs = $this->orderOf($otherStore->fresh(), 'Their kettle', 7);

        $response = $this->bearer(User::find($f['merchant']->id))
            ->getJson($this->query([(int) $theirs->id]));

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            OrderPickListController::REFUSED_NO_ORDERS,
            $response->json('message')
        );
        $this->assertSame(1, $response->json('data.refused'));
    }

    public function test_naming_no_orders_is_refused_by_reason(): void
    {
        $f = $this->tenant();
        $this->orderOf($f['store'], 'Woollen scarf', 3);

        $response = $this->bearer($f['merchant'])->getJson(self::PATH);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            OrderPickListController::REFUSED_NO_ORDERS,
            $response->json('message')
        );
    }

    /** A SINGLE `?orders=12` IS A LEGITIMATE SHAPE, as the web twin accepts too. */
    public function test_a_single_scalar_orders_parameter_is_accepted(): void
    {
        $f = $this->tenant();
        $order = $this->orderOf($f['store'], 'Woollen scarf', 3);

        $payload = $this->bearer($f['merchant'])
            ->getJson(self::PATH . '?orders=' . (int) $order->id)
            ->json('data');

        $this->assertCount(1, $payload['orders']);
        $this->assertSame(3, $payload['units']);
    }

    /**
     * THE PLATFORM OPERATOR READS A STORE THEY NAME, AND `isAbleTo()` IS NOT WHAT LETS THEM IN.
     * On a database built from source no role holds the order permissions at all, so an operator
     * refused by `isAbleTo()` alone would be locked out of their own platform. This operator holds
     * no role.
     */
    public function test_the_platform_operator_reads_a_store_they_name(): void
    {
        $f = $this->tenant(permitted: false);
        $order = $this->orderOf($f['store'], 'Woollen scarf', 4);

        $operator = $this->makeMerchant(['type' => 'super admin']);

        $payload = $this->bearer(User::find($operator->id))
            ->getJson($this->query([(int) $order->id], '&store_id=' . $f['store']->id))
            ->json('data');

        $this->assertSame((int) $f['store']->id, $payload['store_id']);
        $this->assertSame(4, $payload['units']);
    }

    /**
     * AND AN OPERATOR WHO NAMES NO STORE IS REFUSED RATHER THAN SERVED STORE 1 — the measured hazard
     * the web twin's limb 4 exists for. The decoy tenant in `tenant()` owns store 1.
     */
    public function test_an_operator_who_names_no_store_is_refused_rather_than_served_store_one(): void
    {
        $f = $this->tenant();
        $order = $this->orderOf($f['store'], 'Woollen scarf', 3);

        $operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => 1]);

        $response = $this->bearer(User::find($operator->id))
            ->getJson($this->query([(int) $order->id]));

        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            OrderPickListController::REFUSED_NO_STORE,
            $response->json('message')
        );
        $this->assertSame([], $response->json('data'));
    }

    /** A `store_id` NAMING ANOTHER TENANT'S STORE RESOLVES NOTHING. */
    public function test_a_store_id_naming_another_tenant_resolves_nothing(): void
    {
        $f = $this->tenant();

        [$other, $otherStore] = $this->makeTenant();
        $otherStore->default_language = 'en';
        $otherStore->save();
        $theirs = $this->orderOf($otherStore->fresh(), 'Their kettle', 7);

        $response = $this->bearer(User::find($f['merchant']->id))
            ->getJson($this->query([(int) $theirs->id], '&store_id=' . $otherStore->id));

        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            OrderPickListController::REFUSED_NO_STORE,
            $response->json('message'),
            'a foreign store_id resolved a store instead of nothing'
        );
    }

    // ───────────────────────────────── THE TOKEN KINDS `custom.auth` ADMITS BUT DOES NOT GATE

    public function test_a_customer_token_passes_custom_auth_and_is_still_refused(): void
    {
        $f = $this->tenant();
        $order = $this->orderOf($f['store'], 'Woollen scarf', 3);
        $customer = $this->customerIn($f['store']);

        $response = $this->bearer($customer)
            ->getJson($this->query([(int) $order->id], '&store_id=' . $f['store']->id));

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            OrderPickListController::REFUSED_NOT_AUTHORISED,
            $response->json('message')
        );
        $this->assertSame([], $response->json('data'));
    }

    /**
     * AND A DRIVER'S — the principal most plausibly standing in a warehouse, which is what makes this
     * the endpoint where the `auth('customers')`-fallback trap would have been most expensive.
     */
    public function test_a_driver_token_passes_custom_auth_and_is_still_refused(): void
    {
        $f = $this->tenant();
        $order = $this->orderOf($f['store'], 'Woollen scarf', 3);
        $driver = $this->driverIn($f['store']);

        $response = $this->bearer($driver)
            ->getJson($this->query([(int) $order->id], '&store_id=' . $f['store']->id));

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame([], $response->json('data'), 'a driver token read a store\'s wave');
    }

    // ───────────────────────────────── THE HANDLER DRIVEN DIRECTLY, PAST THE MIDDLEWARE'S OWN 401

    public function test_the_handler_itself_refuses_a_caller_with_no_web_principal(): void
    {
        $f = $this->tenant();
        $order = $this->orderOf($f['store'], 'Woollen scarf', 3);

        $this->assertNull(auth('web')->user(), 'the premise: nobody is signed in');

        $body = (new OrderPickListApiController())
            ->index(Request::create('/', 'GET', ['orders' => [(int) $order->id]]))
            ->getData(true);

        $this->assertSame(0, $body['status']);
        $this->assertSame(OrderPickListController::REFUSED_NOT_AUTHORISED, $body['message']);
    }

    /**
     * A `Customer` TYPED `super admin` IS STILL NOT A `User`, DRIVEN AT THE HANDLER IN BOTH GUARDS —
     * `GAP-307`'s shape, which an HTTP case cannot see because the middleware answers first.
     *
     * **THE SECOND HALF IS THE ONE THAT PINS `instanceof`, AND THE FIRST ALONE DOES NOT — MEASURED.**
     * A mutation replacing `! $principal instanceof User` with `$principal === null` left the
     * customers-guard case GREEN: a `Customer` in the `customers` guard leaves `auth('web')->user()`
     * null, so a null test catches it and the TYPE is never exercised. `Customer` extends
     * `Illuminate\Foundation\Auth\User`, so it can sit in the `web` guard — and
     * `UserPolicy::isOperator()` reads `->type` off ANY object, so a `Customer` row typed
     * `super admin` there would be admitted as the platform operator by everything except the
     * `instanceof`. On THIS door that is a wave of another tenant's orders.
     */
    public function test_a_customer_typed_super_admin_is_refused_at_the_handler(): void
    {
        $f = $this->tenant();
        $order = $this->orderOf($f['store'], 'Woollen scarf', 3);

        $customer = $this->customerIn($f['store']);
        DB::table('customers')->where('id', $customer->id)->update(['type' => 'super admin']);
        $impostor = \App\Models\Customer::withoutGlobalScopes()->find($customer->id);

        /* THE PREMISE: everything except the type test would admit this row as the operator. */
        $this->assertTrue(\App\Policies\UserPolicy::isOperator($impostor));

        $request = fn (): Request => Request::create('/', 'GET', [
            'orders' => [(int) $order->id],
            'store_id' => (int) $f['store']->id,
        ]);

        // (a) IN THE `customers` GUARD, which is where `custom.auth` really puts a shopper's token.
        auth('customers')->setUser($impostor);

        $body = (new OrderPickListApiController())->index($request())->getData(true);

        $this->assertSame(0, $body['status']);
        $this->assertSame(OrderPickListController::REFUSED_NOT_AUTHORISED, $body['message']);

        // (b) IN THE `web` GUARD ITSELF. Only `instanceof User` refuses this one.
        auth('web')->setUser($impostor);
        $this->assertNotNull(auth('web')->user(), 'the premise: a non-User is in the web guard');

        $body = (new OrderPickListApiController())->index($request())->getData(true);

        $this->assertSame(0, $body['status'], 'a Customer in the web guard was served a wave');
        $this->assertSame(OrderPickListController::REFUSED_NOT_AUTHORISED, $body['message']);
    }

    /**
     * THE ORDER IDS ARE READ FROM THE QUERY STRING, SO A POSTED BODY KEY SELECTS NOTHING.
     *
     * `Request::input()` reads the MERGED bag, so a handler using it would let a body `orders` key
     * name a wave — and this door is a GET, which means the ids the route is authorised for are the
     * ones in the URL. Driven at the handler with a body carrying a DIFFERENT order, because an
     * HTTP GET case cannot carry one.
     */
    public function test_a_body_orders_key_cannot_name_the_wave(): void
    {
        $f = $this->tenant();
        $inUrl = $this->orderOf($f['store'], 'Woollen scarf', 3);
        $inBody = $this->orderOf($f['store'], 'Hidden kettle', 9);

        auth('web')->setUser(User::find($f['merchant']->id));

        $request = Request::create(
            '/?' . http_build_query(['orders' => [(int) $inUrl->id]]),
            'POST',
            ['orders' => [(int) $inBody->id]]
        );

        $body = (new OrderPickListApiController())->index($request)->getData(true);

        $this->assertSame(1, $body['status']);
        $this->assertSame(3, $body['data']['units'], 'a body key changed which wave was built');
        $this->assertCount(1, $body['data']['orders']);
        $this->assertStringNotContainsString('Hidden kettle', json_encode($body));
    }

    // ──────────────────────────────────────────────────────────────────────── THE 401 AND THE WRITE

    public function test_the_handler_never_answers_401(): void
    {
        $f = $this->tenant();
        $order = $this->orderOf($f['store'], 'Woollen scarf', 3);

        $this->getJson($this->query([(int) $order->id]))->assertStatus(401);

        $this->assertStringNotContainsString('401', $this->sourceWithoutComments(self::CONTROLLER));
        $this->assertStringNotContainsString('401', $this->sourceWithoutComments(self::RESOLVER));
    }

    /**
     * PRINTING THE WAVE CHANGES NO ORDER STATE. The stage write lives at
     * `POST api/admin/orders/fulfilment-stage`, where the owner's 2026-11-29 decision put it; a
     * document that advanced a stage would make printing a side effect.
     */
    public function test_reading_the_wave_writes_nothing(): void
    {
        $f = $this->tenant();
        $order = $this->orderOf($f['store'], 'Woollen scarf', 3);

        $before = (array) DB::table('orders')->where('id', $order->id)->first();
        $stages = DB::table('order_fulfilment_stages')->count();

        $this->bearer($f['merchant'])
            ->getJson($this->query([(int) $order->id]))
            ->assertStatus(200);

        $this->assertEquals(
            $before,
            (array) DB::table('orders')->where('id', $order->id)->first()
        );
        $this->assertSame($stages, DB::table('order_fulfilment_stages')->count());
    }

    /**
     * HOSTILE PARAMETER SHAPES NEVER CRASH AND NEVER REACH ANOTHER TENANT.
     *
     * A malformed `store_id` reads as *"nothing was sent"* and falls through to the principal's own
     * store, which is right and is the same answer they get with no parameter; a malformed ORDER id
     * is dropped by `PickList::requestedIds()` (`filter_var` and not `is_numeric`, because
     * `is_numeric` accepts `'5.9'` and rejects `'5abc'` while MySQL reads `'5abc'` as 5). So the
     * property asserted is the one that matters: the store answered for is never the id in the
     * parameter, and nothing is a 500.
     */
    public function test_hostile_parameter_shapes_never_crash_and_never_reach_another_tenant(): void
    {
        $f = $this->tenant();
        $order = $this->orderOf($f['store'], 'Woollen scarf', 3);

        [$other, $otherStore] = $this->makeTenant();
        $foreign = (int) $otherStore->id;

        $shapes = [
            '&store_id[]=' . $foreign,
            '&store_id=' . $foreign . 'abc',
            '&store_id=-' . $foreign,
            '&store_id=0',
        ];

        foreach ($shapes as $extra) {
            $response = $this->bearer(User::find($f['merchant']->id))
                ->getJson($this->query([(int) $order->id], $extra));

            $response->assertStatus(200, $extra . ' crashed rather than answering');
            $this->assertNotSame($foreign, $response->json('data.store_id'), $extra);

            if ($response->json('status') === 1) {
                $this->assertSame((int) $f['store']->id, $response->json('data.store_id'), $extra);
            }
        }

        /* THE ORDER IDS THEMSELVES, in shapes that must be dropped rather than coerced. */
        $hostileIds = $this->bearer(User::find($f['merchant']->id))
            ->getJson(self::PATH . '?' . http_build_query([
                'orders' => [(int) $order->id, (string) $order->id . 'abc', '0', '-1', ['nested']],
            ]));

        $hostileIds->assertStatus(200);
        $this->assertSame(1, $hostileIds->json('status'));
        $this->assertCount(1, $hostileIds->json('data.orders'));
        $this->assertSame(3, $hostileIds->json('data.units'));
    }

    /**
     * THE REFUSAL SENTENCES ARE THE WEB TWIN'S OWN CONSTANTS, NOT RE-TYPED STRINGS.
     *
     * A second spelling of one refusal is how a phone and a browser come to describe one event
     * differently — `StockHolds::refusalPhrase()` exists for exactly that reason. Asserted over
     * source, because a runtime test passes while the two copies happen to agree.
     */
    public function test_the_refusals_are_imported_from_the_web_twin_rather_than_re_typed(): void
    {
        $source = $this->sourceWithoutComments(self::CONTROLLER);

        foreach (['REFUSED_NOT_AUTHORISED', 'REFUSED_NO_STORE', 'REFUSED_NO_ORDERS'] as $constant) {
            $this->assertStringContainsString(
                'OrderPickListController::' . $constant,
                $source
            );
        }

        foreach ([
            OrderPickListController::REFUSED_NOT_AUTHORISED,
            OrderPickListController::REFUSED_NO_STORE,
            OrderPickListController::REFUSED_NO_ORDERS,
        ] as $sentence) {
            $this->assertStringNotContainsString(
                "'" . $sentence . "'",
                $source,
                'a refusal sentence is re-typed here instead of imported'
            );
        }
    }

    /**
     * THE WAVE IS BUILT BY `PickList`, NOT BY A SECOND AGGREGATOR IN THIS CONTROLLER.
     *
     * Two builders for one document is how the printed sheet and the phone come to disagree about
     * what is in a wave, which is the one failure a wave document must not have.
     */
    public function test_the_handler_computes_no_aggregate_of_its_own(): void
    {
        $source = $this->sourceWithoutComments(self::CONTROLLER);

        $this->assertStringContainsString('PickList::forOrders(', $source);

        foreach (['array_sum', 'foreach', 'usort', "DB::table('orders')", 'Order::'] as $forbidden) {
            $this->assertStringNotContainsString(
                $forbidden,
                $source,
                'this handler aggregates or reads orders itself instead of asking PickList'
            );
        }
    }
}
