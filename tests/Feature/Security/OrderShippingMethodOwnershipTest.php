<?php

namespace Tests\Feature\Security;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/**
 * `orders.delivery_id` RECORDED ANY TENANT'S SHIPPING METHOD.  `P04-RET-01` prerequisite.
 * =================================================================================================
 *
 * The owner's Decision 10 ordered this first, in its own clause:
 *
 *   > *"Correct the `delivery_id` tenant-ownership validation before introducing any new dependency
 *   >  on delivery settings."*
 *
 * -------------------------------------------------------------------------------------------------
 * THE DEFECT, AS FOUND
 * -------------------------------------------------------------------------------------------------
 *
 * Thirteen order writers in `app/` spell the carrier identically:
 *
 *     $order->delivery_id = $requests_data['method_id'] ?? 0;
 *
 * and **nothing between the socket and the column asks whose shipping method that is**. The two
 * storefront API writers advertise `delivery_id` in their rule arrays as the bare string
 * `'required'` — which is not even the key they store, because they store `method_id` — and the
 * eleven gateway writers validate neither.
 *
 * `App\Support\Shipping\CarrierPerformance`'s header measured this and left it open by name:
 * *"`orders.delivery_id` is written from the posted `method_id` at nine sites in `app/` ... and
 * **nothing validates that the method belongs to the store taking the order**. So a merchant's own
 * order really can hold an id that names another store's shipping method"*. That reader defends
 * itself with its own `shipping_methods.store_id` predicate; the WRITE was never closed.
 *
 * `F263` closed the four **quote** paths (`CartController::cart_list_sidebar()`,
 * `CartController::get_shipping_method()`, `Api\ApiController::delivery_charge()`, and the shipping
 * class reads) with exactly the predicate this file asks for. It did not touch a writer. So the
 * platform refuses to *quote* a foreign method and then *stores* one.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY IT IS WORTH CLOSING, AND WHY IT IS A PREREQUISITE RATHER THAN A SEPARATE PACKAGE
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **It is a cross-tenant foreign key written into a money table.** Every later reader has to
 *    carry its own predicate forever or print a competitor's carrier name on a merchant's report —
 *    `CarrierPerformance` already pays that tax, and two storefront response builders do not
 *    (see `test_the_confirmation_payload_does_not_resolve_another_tenants_shipping_row`).
 * 2. **The return window is about to depend on it.** Decision 10 authorises a per-store return
 *    window keyed to confirmed delivery; any delivery-settings read keyed on `orders.delivery_id`
 *    would inherit a value the platform never validated. Closing the write first is the owner's
 *    ordering, and it means the new policy reader never has to decide what a foreign carrier means.
 *
 * -------------------------------------------------------------------------------------------------
 * THE PREDICATE IS DERIVED FROM THE PRINCIPAL, NOT FROM THE REQUEST
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: *"A tenant predicate built from caller-supplied input is not a tenant check — it only
 * compares the caller's own two values. This has produced four separate defects."* So the store
 * side of the comparison is **the store the order is being written for** — `$order->store_id`, the
 * same `$store->id` the writer assigns one line later, which `resolveStoreCustomer()` has already
 * proved the authenticated shopper belongs to. The `method_id` side is the only caller-supplied
 * half, and it is the half being judged.
 *
 * -------------------------------------------------------------------------------------------------
 * THREE PRINCIPALS, BECAUSE A CUSTOMER-TOKEN PROBE CANNOT TEST THE GUARD-CLASS TRAP
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md records that `custom.auth` logs a merchant's or a driver's Sanctum token into the `web`
 * or `deliveryboy` guard while `auth('customers')` stays null, and that a `Customer` token takes the
 * *safe* branch of any `if (! auth('customers')->user())` fallback — so a test that drives only a
 * shopper proves nothing about the trap. `order-save` has no such fallback today
 * (`resolveStoreCustomer()` 401s), and this file asserts that for **both** non-customer token
 * classes so that a later re-introduction of the fallback fails here rather than in production.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW EACH ASSERTION IS SHAPED
 * -------------------------------------------------------------------------------------------------
 *
 * READ RAW. `Order` is `Cachable`; CLAUDE.md records three measured false readings from an Eloquent
 * read serving a pre-write row. Every state assertion goes through `DB::table('orders')`.
 *
 * ASSERT THE VALUE THE COLUMN HOLDS, not merely that it is not the foreign id. `assertNotSame()`
 * alone is satisfied by a 404, by a 500 inside the handler's own `try`/`catch`, and by a refusal
 * that writes no order — three of CLAUDE.md's seventeen ways a test passes for the wrong reason.
 * `assertTheOrderWasReallyWritten()` establishes the premise first.
 *
 * AND PROVE THE COLUMN WOULD HAVE TAKEN THE FOREIGN ID — `test_the_premise_the_column_accepts_any
 * _integer` writes it directly — so "the foreign id is not in the column" cannot be the engine
 * refusing a value rather than the guard refusing it.
 */
class OrderShippingMethodOwnershipTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const BASKET = 100.00;

    /** What `orders.delivery_id` holds when no shipping method applies. `CarrierPerformance::NO_CARRIER`. */
    private const NO_CARRIER = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::forget('admin_details');
    }

    /**
     * A merchant, a store, and a shipping method that store owns.
     *
     * @return array{0: User, 1: Store, 2: int}
     */
    private function tenant(string $tag): array
    {
        [$merchant, $store] = $this->makeTenant();

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $n => $v) {
            DB::table('settings')->insert([
                'name' => $n, 'value' => $v, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        (new \App\Models\Setting)->flushCache();

        return [$merchant->fresh(), $store, $this->shippingMethodOf($store->id, $tag)];
    }

    /**
     * `shipping_methods.zone_id` is NOT NULL with a foreign key, so the zone comes first.
     *
     * MEASURED, and it is why `$zoneStoreId` is a separate argument: `shipping_zones.store_id` is
     * **NOT NULL** on the migrated schema while `shipping_methods.store_id` is `nullable()`. The
     * first version of this helper gave the zone the same NULL as the method and the insert failed
     * with *"NOT NULL constraint failed: shipping_zones.store_id"* -- so the legacy case has to be
     * a NULL-`store_id` METHOD hanging off a real store's zone, which is also the only shape a
     * legacy row can actually have.
     */
    private function shippingMethodOf(?int $storeId, string $tag, ?int $zoneStoreId = null): int
    {
        $zoneId = (int) DB::table('shipping_zones')->insertGetId([
            'zone_name' => 'zone-' . $tag, 'shipping_method' => 'flat rate',
            'store_id' => $zoneStoreId ?? $storeId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return (int) DB::table('shipping_methods')->insertGetId([
            'method_name' => 'Method ' . $tag, 'zone_id' => $zoneId, 'cost' => '0',
            'store_id' => $storeId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function shopperWithBasket(Store $store): Customer
    {
        $customer = Customer::forceCreate([
            'first_name' => 'A', 'last_name' => 'B', 'email' => 'ret01-' . uniqid() . '@e.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);
        $product = Product::forceCreate([
            'name' => 'p', 'slug' => 'p-' . uniqid(), 'product_stock' => 50, 'track_stock' => 1,
            'variant_product' => 0, 'price' => self::BASKET, 'sale_price' => self::BASKET,
            'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 1, 'price' => self::BASKET, 'store_id' => $store->id,
        ]);

        return $customer;
    }

    private function billing(): array
    {
        return [
            'firstname' => 'A', 'lastname' => 'B', 'email' => 'a@b.test',
            'billing_address' => '1 St', 'billing_user_telephone' => '555',
            'billing_postecode' => '11111', 'billing_country' => 'X',
            'billing_state' => 'Y', 'billing_city' => 'Z',
            'delivery_address' => '1 St', 'delivery_postcode' => '11111',
            'delivery_country' => 'X', 'delivery_state' => 'Y', 'delivery_city' => 'Z',
        ];
    }

    /** Drive `POST api/{slug}/order-save` with a real Sanctum token for the given principal. */
    private function saveOrderAs(string $token, Store $store, int $methodId)
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $store->slug . '/order-save', [
                'billing_info' => $this->billing(),
                'payment_type' => 'cod',
                'delivery_id' => $methodId,
                'method_id' => $methodId,
            ]);
    }

    private function rawOrderIn(Store $store): ?object
    {
        return DB::table('orders')->where('store_id', $store->id)->orderByDesc('id')->first();
    }

    private function assertTheOrderWasReallyWritten($response, Store $store): object
    {
        $this->assertNotSame(404, $response->getStatusCode(),
            'order-save answered 404, so the route this case drives does not exist and nothing '
            . 'below is evidence about the handler.');
        $this->assertSame(200, $response->getStatusCode(),
            'order-save answered ' . $response->getStatusCode() . '. The handler wraps its body in '
            . 'try/catch, so anything other than 200 means the request did not reach the writer.');
        $this->assertSame(1, $response->json('status'),
            'order-save answered {status: 0} -- it refused the request, so no order was written and '
            . 'the column assertion below would hold for the wrong reason. Message: '
            . json_encode($response->json('message')));

        $order = $this->rawOrderIn($store);

        $this->assertNotNull($order, 'Premise: no order row exists for this store.');
        $this->assertEqualsWithDelta(self::BASKET, (float) $order->final_price, 0.005,
            'Premise: the order was written but not for this basket, so the writer did not run the '
            . 'way production runs it.');

        return $order;
    }

    // ---------------------------------------------------------------------------------------------
    //  PREMISES
    // ---------------------------------------------------------------------------------------------

    /**
     * THE ENGINE WOULD HAVE TAKEN THE FOREIGN ID. Without this, the defect case below could pass
     * because the column refused the value rather than because the guard did.
     */
    public function test_the_premise_the_column_accepts_any_integer(): void
    {
        [, $store] = $this->tenant('premise');
        $foreignId = 987654;

        $order = $this->makeOrder($store);
        $order->delivery_id = $foreignId;
        $order->save();

        $this->assertSame($foreignId,
            (int) DB::table('orders')->where('id', $order->id)->value('delivery_id'),
            '`orders.delivery_id` did not store an arbitrary integer, so the defect case asserts '
            . 'about a column the engine was going to refuse anyway.');
    }

    /**
     * THE HAPPY PATH STILL RECORDS THE STORE'S OWN METHOD. A guard that refuses everything would
     * satisfy every negative case in this file; this is the positive control that forbids it.
     */
    public function test_a_store_s_own_shipping_method_is_still_recorded(): void
    {
        [, $store, $ownMethod] = $this->tenant('own');
        $customer = $this->shopperWithBasket($store);

        $response = $this->saveOrderAs($customer->createToken('t')->plainTextToken, $store, $ownMethod);
        $order = $this->assertTheOrderWasReallyWritten($response, $store);

        $this->assertSame($ownMethod, (int) $order->delivery_id,
            'The store\'s OWN shipping method was not recorded on its own order (delivery_id = '
            . var_export($order->delivery_id, true) . ', method ' . $ownMethod . '). A tenancy fix '
            . 'that also breaks the legitimate case is a regression, not a fix.');
    }

    /**
     * A SHIPPING METHOD WITH A NULL `store_id` IS STILL ACCEPTED, exactly as `F263`'s four quote
     * predicates accept one. The column is nullable and legacy rows may not carry it; refusing
     * those would hide a merchant's own method rather than fix anything.
     */
    public function test_a_shipping_method_with_no_store_id_is_still_recorded(): void
    {
        [, $store] = $this->tenant('legacy');
        $legacyMethod = $this->shippingMethodOf(null, 'legacy-null', $store->id);
        $customer = $this->shopperWithBasket($store);

        $response = $this->saveOrderAs($customer->createToken('t')->plainTextToken, $store, $legacyMethod);
        $order = $this->assertTheOrderWasReallyWritten($response, $store);

        $this->assertSame($legacyMethod, (int) $order->delivery_id,
            'A shipping method whose store_id is NULL was refused. `shipping_methods.store_id` is '
            . 'nullable and F263\'s four quote paths all accept a NULL; refusing it here would hide '
            . 'a merchant\'s own method.');
    }

    /**
     * THE TRAP PROBE, PRINCIPAL 1 OF 2: a MERCHANT's token. `custom.auth` logs a `User` into the
     * `web` guard, so this request passes authentication with `auth('customers')` null.
     */
    public function test_the_premise_a_merchant_token_cannot_reach_this_writer(): void
    {
        [$merchant, $store, $method] = $this->tenant('merchant-probe');
        $this->shopperWithBasket($store);

        $response = $this->saveOrderAs($merchant->createToken('t')->plainTextToken, $store, $method);

        $this->assertSame(401, $response->getStatusCode(),
            'A MERCHANT token was not refused by order-save, so this handler has a non-customer '
            . 'path and the defect case is driving the wrong principal.');
        $this->assertNull($this->rawOrderIn($store), 'A merchant token wrote an order.');
    }

    /** THE TRAP PROBE, PRINCIPAL 2 OF 2: a DRIVER's token -> the `deliveryboy` guard. */
    public function test_the_premise_a_driver_token_cannot_reach_this_writer(): void
    {
        [$merchant, $store, $method] = $this->tenant('driver-probe');
        $this->shopperWithBasket($store);

        $driver = DeliveryBoy::forceCreate([
            'name' => 'RET01 Driver', 'email' => 'ret01-driver@example.test',
            'password' => Hash::make('secret-pass'), 'contact' => '0100000000',
            'type' => 'deliveryboy', 'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        $response = $this->saveOrderAs($driver->createToken('t')->plainTextToken, $store, $method);

        $this->assertSame(401, $response->getStatusCode(),
            'A DRIVER token was not refused by order-save. CLAUDE.md records that a customer-token '
            . 'probe takes the safe branch and proves nothing; this is the other half.');
        $this->assertNull($this->rawOrderIn($store), 'A driver token wrote an order.');
    }

    // ---------------------------------------------------------------------------------------------
    //  THE DEFECT
    // ---------------------------------------------------------------------------------------------

    /**
     * A STORE-A SHOPPER NAMED STORE B'S SHIPPING METHOD AND STORE A'S ORDER RECORDED IT.
     */
    public function test_an_order_cannot_record_another_tenants_shipping_method(): void
    {
        [, $storeA, $methodA] = $this->tenant('victim');
        [, , $methodB] = $this->tenant('attacker');

        $this->assertNotSame($methodA, $methodB, 'Premise: the two methods must be different rows.');

        $customer = $this->shopperWithBasket($storeA);

        $response = $this->saveOrderAs($customer->createToken('t')->plainTextToken, $storeA, $methodB);
        $order = $this->assertTheOrderWasReallyWritten($response, $storeA);

        $this->assertNotSame($methodB, (int) $order->delivery_id, sprintf(
            'A store-A order recorded store B\'s shipping method %d in `orders.delivery_id`. '
            . 'Thirteen writers assign `$requests_data[\'method_id\'] ?? 0` with no ownership '
            . 'predicate; `CarrierPerformance` already carries its own predicate to survive this, '
            . 'and Decision 10 orders it closed before the return window depends on it.',
            $methodB
        ));

        $this->assertSame(self::NO_CARRIER, (int) $order->delivery_id, sprintf(
            '`orders.delivery_id` holds %s. A foreign method must resolve to NO CARRIER (%d) -- the '
            . 'value every writer\'s own `?? 0` default already produces and the bucket '
            . '`CarrierPerformance::NO_CARRIER` names -- not to some other number the readers have '
            . 'never seen.',
            var_export($order->delivery_id, true), self::NO_CARRIER
        ));
    }

    /**
     * AND THE CONFIRMATION PAYLOAD MUST NOT RESOLVE ANOTHER TENANT'S `shippings` ROW.
     *
     * `confirm_order()` and `ordersave()` both build their response's `delivery` key from
     * `Shipping::find($request->delivery_id)`. That read is wrong twice over, and `14f514dcf`
     * measured both halves: `shippings` is not `shipping_methods` (a different id space), and
     * `Shipping` is absent from `config/tenancy.php`'s `scoped_models` so no scope adds a
     * predicate for any principal. A store-A shopper posting an id that happens to exist in
     * `shippings` therefore gets whatever that foreign row answers instead of the default image --
     * a cross-tenant existence oracle on the shopper's own confirmation screen.
     */
    public function test_the_confirmation_payload_does_not_resolve_another_tenants_shipping_row(): void
    {
        [, $storeA, $methodA] = $this->tenant('payload-victim');
        [$merchantB, $storeB] = $this->makeTenant();

        /* A `shippings` row owned by store B, whose id the store-A shopper will name. */
        $foreignClassId = (int) DB::table('shippings')->insertGetId([
            'name' => 'Store B Express', 'description' => 'd', 'slug' => 'store-b-express',
            'store_id' => $storeB->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\Shipping)->flushCache();

        $customer = $this->shopperWithBasket($storeA);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $customer->createToken('t')->plainTextToken,
        ])->postJson('/api/' . $storeA->slug . '/confirm-order', [
            'billing_info' => $this->billing(),
            'payment_type' => 'cod',
            'delivery_id' => $foreignClassId,
            'method_id' => $methodA,
        ]);

        $this->assertNotSame(404, $response->getStatusCode(),
            'confirm-order answered 404: the route does not exist and this case proves nothing.');
        $this->assertSame(1, $response->json('status'),
            'confirm-order refused the request (' . json_encode($response->json('message')) . '), '
            . 'so the payload assertion below would hold for the wrong reason.');

        /*
         * `Shipping` declares no `image_path`, so the FOUND branch answers null while the NOT-FOUND
         * branch answers the default image path. The observable difference between "this id exists
         * in some tenant's `shippings`" and "it does not" is therefore exactly `null` versus the
         * default -- which is why the assertion is on the default being present.
         */
        $this->assertNotNull($response->json('data.delivery'), sprintf(
            'The confirmation payload\'s `delivery` key came back null, which is what '
            . '`Shipping::find(%d)` answers when it FINDS store B\'s row (the model declares no '
            . '`image_path`). An unresolvable id must answer the default image, so that a shopper '
            . 'cannot probe another tenant\'s `shippings` table through their own checkout.',
            $foreignClassId
        ));
    }
}
