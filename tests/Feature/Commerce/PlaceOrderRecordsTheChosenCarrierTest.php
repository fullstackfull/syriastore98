<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `GAP-1423` — `ApiController::place_order()` NOW RECORDS THE CARRIER THE SHOPPER CHOSE.
 * =================================================================================================
 *
 * **CORRECTED 2026-12-14 UNDER OWNER AUTHORISATION.** This file pinned the defect for one day and
 * now guards the fix. The history is kept because the measurement is the reason the correction was
 * safe, and because the next person to read `place_order()` should know what it used to do.
 *
 * THE DEFECT, AS MEASURED THROUGH THE REAL DOOR. Comment-stripped with `StripsSourceComments`, the
 * identifier `requests_data` occurred **exactly once** in this 12,000-line file: a READ, inside
 * `place_order()`, of that array's `method_id` offset, defaulted with `?? 0`. The class never
 * assigned it. PHP evaluates an undefined variable's array offset to null, `?? 0` folds that to
 * `0`, and `OrderShippingMethod::idForStore(0, …)` returns `NO_CARRIER` from its `$methodId <= 0`
 * guard — which sits **above** the log line, so nothing was recorded anywhere. Driven over HTTP
 * with a shipping method the store owns:
 *
 *     POST api/{slug}/place-order   method_id = 1  ->  orders.delivery_id = 0   (BEFORE)
 *     POST api/{slug}/place-order   method_id = 1  ->  orders.delivery_id = 1   (AFTER)
 *
 * THE CORRECTION was the one token the earlier docblock named: `$requests_data` -> `$request`, in
 * place, **zero line delta**, making the line a byte-for-byte twin of `ordersave()`'s — the
 * sibling order writer further down the same class, which always read the request correctly. No new
 * mechanism, and none of the 276 distinct `ApiController.php:<n>` citations in this repository
 * moved.
 *
 * =================================================================================================
 * WHAT MOVED AND WHAT DID NOT — the money question, measured in both directions
 * =================================================================================================
 *
 * **THE SHOPPER'S CHARGE DID NOT MOVE, AND COULD NOT HAVE.** The shipping a shopper pays is priced
 * from `$request->method_id` — `place_order()` hands `$request` to
 * `CartController::get_shipping_method()` and takes `total_final_price` from the answer — and that
 * figure is what reaches `orders.delivery_price` and `final_price`. The broken read was an
 * independent SECOND read of the same choice, consumed only by `orders.delivery_id`. So the
 * recorded carrier diverged from the priced carrier, and the correction brought the record back to
 * the carrier the charge was already computed from.
 * {@see test_the_charge_is_priced_from_the_request_and_always_was} holds that premise from source.
 *
 * **WHAT DID MOVE IS DOWNSTREAM, AND IT IS A DRIVER'S PAY.** `orders.delivery_id` is the whole input
 * to the driver-commission gate in `OrderController::order_assign()` and
 * `Api\DashboardController::assignOrder()`. Both compute
 * `delivery_price * delivery_boys.commission_percentage / 100` and write it into
 * `delivery_earnings`, and both do so only when the resolved method is a local pickup. With
 * `delivery_id = 0` nothing resolved, so **every order this door wrote paid 0.00**. Recording the
 * real carrier makes that branch reachable. That is exactly why `GAP-1423` and `GAP-1421` were
 * authorised and landed TOGETHER: the gate's identity had to be consistent before the gate's input
 * became real. `DeliveryCommissionMethodIsTheOrdersOwnTest` owns that arithmetic and
 * `Tests\Unit\Commerce\ShippingMethodKindTest` owns the identity; this file restates neither.
 *
 * **FORWARD-ONLY.** No historical order was read, rewritten or backfilled, and no commission was
 * invented for one. Orders this door wrote before today still carry `delivery_id = 0` and still pay
 * 0.00, which is what they have always done.
 *
 * =================================================================================================
 * WHY THE SOURCE-LEVEL CASE WAS INVERTED RATHER THAN DELETED
 * =================================================================================================
 *
 * The earlier docblock instructed whoever landed the fix to DELETE the two pinning cases and not to
 * relax them. {@see test_the_order_records_the_posted_carrier_and_is_still_priced} is the drive, so
 * it was simply inverted to assert the real id. But
 * {@see test_the_handler_never_reads_an_array_it_does_not_assign} was kept and inverted instead of
 * deleted, deliberately: asserting the identifier is GONE is a strictly stronger permanent guard
 * than having no case at all, it costs one `preg_match_all` over already-loaded source, and the
 * standing rule against weakening test coverage outranks a disposal note this file wrote about
 * itself. "Do not relax them" is honoured — the assertion got tighter, not looser.
 *
 * MITIGATION WORTH KNOWING BEFORE READING THE SEVERITY. `place-order` and `place-order-guest` are
 * declared in `routes/api.php` **before** its single `Route::prefix('admin')->as('admin.')` group,
 * so they are the storefront API, not the shipped Flutter admin app's base URL. CLAUDE.md records
 * that no client calls the storefront API.
 */
class PlaceOrderRecordsTheChosenCarrierTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const OPENING_STOCK = 10;

    // ------------------------------------------------------------------ the defect, from source

    /**
     * THE GUARD, INVERTED: the never-assigned array is GONE and must not come back.
     *
     * Over comment-stripped source, because the raw file (and this very docblock) contains prose
     * naming the identifier — the census-reads-comments trap CLAUDE.md records eight instances of.
     * Both directions are still asserted, so "the read came back" and "somebody assigned it to make
     * a read legal" are distinguishable failures.
     */
    public function test_the_handler_never_reads_an_array_it_does_not_assign(): void
    {
        $code = $this->sourceWithoutComments('app/Http/Controllers/Api/ApiController.php');

        $this->assertSame(
            0,
            preg_match_all('/\$requests_data\s*\[/', $code),
            'The never-assigned array is being READ again in ApiController. Every such read folds '
            . 'to 0 through `?? 0`, which is how GAP-1423 silently discarded the carrier a shopper '
            . 'chose on every order this door wrote. Read this file\'s docblock.'
        );

        $this->assertSame(
            0,
            preg_match_all('/\$requests_data\s*=[^=]/', $code),
            'The array is now ASSIGNED in ApiController. That makes a read of it legal rather than '
            . 'constant-folded, which is a different handler shape from the corrected one — '
            . 're-measure before believing any figure in this file.'
        );
    }

    /**
     * THE CHARGE IS PRICED FROM THE REQUEST, AND ALWAYS WAS. This is the assertion that kept
     * `GAP-1423` a RECORDS defect rather than a pricing one, and it is why the correction could not
     * move a shopper's money in either direction. If the price ever starts coming from
     * `orders.delivery_id` instead, that reasoning no longer holds and this file must be re-read.
     */
    public function test_the_charge_is_priced_from_the_request_and_always_was(): void
    {
        $code = $this->sourceWithoutComments('app/Http/Controllers/Api/ApiController.php');

        $this->assertStringContainsString(
            '$delivery_charge = $del_charge->get_shipping_method($request, $slug);',
            $code,
            'PREMISE: place_order() no longer prices the carrier from $request. The claim that '
            . 'GAP-1423\'s correction did not move the shopper\'s charge rests on this line.'
        );
    }

    /** BOTH order writers now read the request for this value, in the same shape. */
    public function test_both_order_writers_read_the_request_for_the_same_value(): void
    {
        $code = $this->sourceWithoutComments('app/Http/Controllers/Api/ApiController.php');

        $this->assertSame(
            2,
            preg_match_all("/idForStore\(\\\$request\['method_id'\] \?\? 0/", $code),
            'place_order() and ordersave() must both read the posted method_id in the SAME shape. '
            . 'One means GAP-1423 has been reverted in place_order(); more than two means a third '
            . 'order writer appeared and needs its own ownership test.'
        );
    }

    // ------------------------------------------------------------------ the defect, driven

    /**
     * THE DOOR, DRIVEN. The order is written, it is priced, and it records THE CARRIER POSTED.
     *
     * The premise assertions matter more than usual here, and they are what make this case evidence
     * of the fix rather than of a coincidence: a `delivery_id = 0` reading is also what a refused
     * request, a 404 route and an empty basket produce, and `ApiResponser::error()` answers HTTP 200
     * for every one of them. So the order is proved to exist, to be priced, and to have posted a
     * carrier this store really owns before the recorded id is read at all.
     */
    public function test_the_order_records_the_posted_carrier_and_is_still_priced(): void
    {
        [$store, $customer, , $methodId] = $this->checkoutWithACarrier();

        $response = $this->postPlaceOrder($store, $customer, $methodId);

        $this->assertSame(1, (int) $response->json('status'),
            'PREMISE: the order was not written at all, so every reading below would hold for the '
            . 'wrong reason. Body: ' . substr((string) $response->getContent(), 0, 400));

        $order = DB::table('orders')->where('store_id', $store->id)->first();

        $this->assertNotNull($order, 'PREMISE: no order row.');

        // PREMISE: the carrier really was posted and really is this store's.
        $this->assertGreaterThan(0, $methodId);
        $this->assertSame(
            $methodId,
            \App\Support\Shipping\OrderShippingMethod::idForStore($methodId, $store->id, __METHOD__),
            'PREMISE: the posted method is one this store owns, so a 0 below is the undefined '
            . 'variable and not the ownership guard refusing.'
        );

        $this->assertSame(
            $methodId,
            (int) $order->delivery_id,
            'The carrier the shopper chose was DISCARDED — that is GAP-1423 returning. Every order '
            . 'this door writes then records no carrier at all, and the driver-commission gate '
            . 'downstream resolves nothing and pays 0.00 on all of them.'
        );

        $this->assertEquals(
            100.0,
            (float) $order->final_price,
            'and the order is PRICED — two units at 50.00. Without this the case above could be '
            . 'read as "this handler does nothing at all".'
        );
    }

    /**
     * THE OWNERSHIP GUARD IS WHAT MUST SURVIVE ANY CORRECTION.
     *
     * It passes today for a reason that is not the guard — every carrier records 0 — so this case
     * is deliberately kept: it is the one that stops a correction from simply storing the posted
     * number, which is the cross-tenant defect `OrderShippingMethod::idForStore()` exists for.
     */
    public function test_a_carrier_belonging_to_another_store_must_still_be_refused(): void
    {
        [$store, $customer] = $this->checkoutWithACarrier();
        [$otherStore, , , $foreignMethodId] = $this->checkoutWithACarrier();

        // PREMISE: the two stores really are different, and the method really is the other's.
        $this->assertNotSame($store->id, $otherStore->id);
        $this->assertSame(
            0,
            \App\Support\Shipping\OrderShippingMethod::idForStore($foreignMethodId, $store->id, __METHOD__),
            'PREMISE: the ownership guard refuses this pairing, which is what the handler must end '
            . 'up asking.'
        );

        $response = $this->postPlaceOrder($store, $customer, $foreignMethodId);

        $this->assertSame(1, (int) $response->json('status'),
            'PREMISE: the order was not written. Body: '
            . substr((string) $response->getContent(), 0, 400));

        $order = DB::table('orders')->where('store_id', $store->id)->first();

        $this->assertNotNull($order);
        $this->assertSame(0, (int) $order->delivery_id,
            'An order recorded a shipping method belonging to another store. That id gates the '
            . 'driver commission and is stored as a foreign key inside a delivery_earnings row.');
    }

    // ------------------------------------------------------------------ fixture

    /**
     * A tenant, a shopper with a two-unit basket, and a shipping method THIS store owns.
     *
     * The store's plan carries `shipping_method = 'off'`, which is the WorkDo default: the handler
     * then never prices a carrier, so `delivery_price` is 0 and the figures above are the
     * merchandise alone. That keeps this fixture a measurement of the carrier RECORD and nothing
     * else.
     *
     * @return array{0: \App\Models\Store, 1: Customer, 2: Product, 3: int}
     */
    private function checkoutWithACarrier(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'carrier-plan-' . uniqid(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('countries')->insertOrIgnore([
            'id' => 101, 'name' => 'Syria', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('states')->insertOrIgnore([
            'id' => 1, 'name' => 'Damascus', 'country_id' => 101,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('cities')->insertOrIgnore([
            'id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $zoneId = (int) DB::table('shipping_zones')->insertGetId([
            'zone_name' => 'zone-' . uniqid(), 'shipping_method' => 'Flat rate',
            'country_id' => 101, 'state_id' => 1,
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $methodId = (int) DB::table('shipping_methods')->insertGetId([
            'method_name' => 'Flat rate', 'zone_id' => $zoneId, 'cost' => '0',
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $customer = Customer::forceCreate([
            'first_name' => 'Carrier', 'last_name' => 'Shopper',
            'email' => 'carrier-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $product = Product::forceCreate([
            'name' => 'carrier-' . uniqid(), 'slug' => 'carrier-' . uniqid(),
            'product_stock' => self::OPENING_STOCK, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 50.00, 'sale_price' => 50.00,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 2, 'price' => 100.00, 'store_id' => $store->id,
        ]);
        (new Cart)->flushCache();

        return [$store, $customer, $product, $methodId];
    }

    private function postPlaceOrder($store, Customer $customer, int $methodId)
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $customer->createToken('carrier')->plainTextToken,
        ])->postJson('/api/' . $store->slug . '/place-order', [
            'customer_id' => $customer->id,
            'billing_info' => [
                'firstname' => 'A', 'lastname' => 'B', 'email' => 'carrier@example.test',
                'billing_user_telephone' => '555111222',
                'billing_address' => 'Street', 'billing_postecode' => '11111',
                'billing_country' => '101', 'billing_state' => '1', 'billing_city' => '1',
                'billing_company_name' => '',
                'delivery_address' => 'Street', 'delivery_postcode' => '11111',
                'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
            ],
            'payment_type' => 'cod',
            'method_id' => $methodId,
        ]);
    }
}
