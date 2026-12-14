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
 * `ApiController::place_order()` DISCARDS THE CARRIER THE SHOPPER CHOSE, and this file PINS that
 * rather than correcting it — because correcting it moves a figure in a money record.
 * =================================================================================================
 *
 * THE DEFECT, MEASURED THROUGH THE REAL DOOR (2026-12-14). Comment-stripped with
 * `StripsSourceComments`, the identifier `requests_data` occurs **exactly once** in this
 * 12,000-line file: a READ, inside `place_order()`, of that array's `method_id` offset, defaulted
 * with `?? 0`. The class never assigns it. PHP evaluates an undefined variable's array offset to
 * null, `?? 0` folds that to `0`, and `OrderShippingMethod::idForStore(0, …)` returns `NO_CARRIER`
 * from its `$methodId <= 0` guard — which sits **above** the log line, so nothing is recorded
 * anywhere. Driven over HTTP with a shipping method the store owns:
 *
 *     POST api/{slug}/place-order   method_id = 1  ->  orders.delivery_id = 0   (raw DB::table read)
 *
 * `ordersave()`, the sibling order writer further down the same class, reads the request for the
 * same value and is correct. That is the shape any correction should take: the neighbouring
 * method's, not a new mechanism.
 *
 * =================================================================================================
 * WHY THIS IS PINNED AND NOT FIXED — the money question, measured in both directions
 * =================================================================================================
 *
 * **THE SHOPPER'S CHARGE DOES NOT MOVE.** The shipping a shopper pays is priced from
 * `$request->method_id` — `place_order()` hands `$request` to `CartController::get_shipping_method()`
 * and takes `total_final_price` from the answer — and that figure is what reaches
 * `orders.delivery_price` and `final_price`. The broken read is an independent SECOND read of the
 * same choice, consumed only by `orders.delivery_id`. So the recorded carrier diverges from the
 * priced carrier; the price itself is correct and a correction cannot change it.
 * `test_the_charge_is_priced_from_the_request_not_from_the_broken_read` asserts that separation
 * from source, and `test_the_order_records_no_carrier_and_is_still_priced` from the written row.
 *
 * **A FIGURE IN A MONEY RECORD WOULD MOVE, DOWNSTREAM.** `orders.delivery_id` is the whole input to
 * the driver-commission gate in `OrderController::order_assign()` and
 * `Api\DashboardController::assignOrder()`. Both compute
 * `delivery_price * delivery_boys.commission_percentage / 100` and write it into
 * `delivery_earnings`, and both do so **only when** `methodForStore($order->delivery_id, …)`
 * resolves a row named `local pickup`. With `delivery_id = 0` nothing resolves, so every order this
 * door has written pays **0.00**. Recording the real carrier makes that branch reachable, which
 * changes what those two doors write. `DeliveryCommissionMethodIsTheOrdersOwnTest` owns that
 * arithmetic and its figures; this file does not restate them.
 *
 * That is material financial semantics, so the one-token correction is withheld for owner review.
 * **The correction, when it is authorised, is to read the request on that single line exactly as
 * `ordersave()` does — an in-place edit with zero line delta, so none of the 276 distinct
 * `ApiController.php:<n>` citations in this repository moves.** When it lands, the two pinning
 * cases below go RED and name themselves; that is the intended signal, not a regression. Delete
 * them then — do not relax them.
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
     * THE MEASUREMENT: one read, no assignment.
     *
     * Over comment-stripped source, because the raw file (and this very docblock) contains prose
     * naming the identifier — the census-reads-comments trap CLAUDE.md records eight instances of.
     * Both directions are asserted: a count of reads AND a count of assignments, so "somebody
     * assigned it" and "somebody deleted the read" are distinguishable failures.
     */
    public function test_the_handler_reads_an_array_variable_this_class_never_assigns(): void
    {
        $code = $this->sourceWithoutComments('app/Http/Controllers/Api/ApiController.php');

        $this->assertSame(
            1,
            preg_match_all('/\$requests_data\s*\[/', $code),
            'The number of READS of the never-assigned array changed. One is the measured defect; '
            . 'zero means it was corrected (good — delete these two pinning cases and read the '
            . 'docblock); more than one means the defect spread.'
        );

        $this->assertSame(
            0,
            preg_match_all('/\$requests_data\s*=[^=]/', $code),
            'The array is now ASSIGNED somewhere in ApiController, so the read above is no longer '
            . 'constant-folding to 0 and every figure in this file\'s docblock must be re-measured.'
        );
    }

    /**
     * THE CHARGE IS PRICED FROM THE REQUEST. This is the assertion that keeps the defect a RECORDS
     * defect: if the price ever came from the same broken read, the severity changes completely.
     */
    public function test_the_charge_is_priced_from_the_request_not_from_the_broken_read(): void
    {
        $code = $this->sourceWithoutComments('app/Http/Controllers/Api/ApiController.php');

        $this->assertStringContainsString(
            '$delivery_charge = $del_charge->get_shipping_method($request, $slug);',
            $code,
            'PREMISE: place_order() no longer prices the carrier from $request. The claim that the '
            . 'shopper\'s charge is unaffected by the discarded carrier rests on this line.'
        );
    }

    /** `ordersave()`, the correct sibling, reads the request. */
    public function test_the_sibling_order_writer_reads_the_request_for_the_same_value(): void
    {
        $code = $this->sourceWithoutComments('app/Http/Controllers/Api/ApiController.php');

        $this->assertSame(
            1,
            preg_match_all("/idForStore\(\\\$request\['method_id'\] \?\? 0/", $code),
            'ordersave() is the shape a correction to place_order() should copy. If this is 2, the '
            . 'correction has landed and the two pinning cases above and below are now the red '
            . 'tests that say so.'
        );
    }

    // ------------------------------------------------------------------ the defect, driven

    /**
     * THE DOOR, DRIVEN. The order is written, it is priced, and it records no carrier at all.
     *
     * The premise assertions matter more than usual here: a `delivery_id = 0` reading is also what
     * a refused request, a 404 route and an empty basket produce, and `ApiResponser::error()`
     * answers HTTP 200 for every one of them.
     */
    public function test_the_order_records_no_carrier_and_is_still_priced(): void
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
            0,
            (int) $order->delivery_id,
            'The carrier is now recorded. If this is the posted id, the correction described in '
            . 'this file\'s docblock has landed: delete this case, keep '
            . 'test_a_carrier_belonging_to_another_store_must_still_be_refused, and re-read the '
            . 'driver-commission consequence before shipping.'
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
