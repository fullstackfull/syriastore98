<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P01-C2` — THE PRINTED COUPON FIGURE ON THE **RELAY** DOOR, WHICH `processCoupon()`'S ONE-LINE
 * FIX DOES NOT REACH.
 * =================================================================================================
 *
 * `P01-C2`'s closed defect was *"`order_coupon_details` AND `user_coupons` printed a figure the
 * caller chose"*, and the fix was one line in `PaymentController::processCoupon()` — sound for every
 * writer fed by `PaymentService::process()`, because that method has exactly one caller and every
 * one of its stored-state arms is built from the request `processCoupon()` has already merged into.
 *
 * **`PaymentController::whatsapp()` IS NOT FED THAT WAY.** It serves `POST {slug}/whatsapp` and
 * `POST {slug}/telegram`, and two of its three posting views bypass `processOrder()` entirely
 * ({@see RelayCouponWriterTenancyTest}'s docblock measures that), so
 *
 *     $requests_data = $hasStoredState ? $storedState : $request->all();
 *
 * hands the caller's own body to the coupon writer with no `processCoupon()` in front of it. The
 * figure columns are then written from `$coupon_data['coupon_discount_amount']`, i.e. from request
 * input, on a handler that has ALREADY asked `apply_coupon()` what the coupon is really worth.
 *
 * `RelayCouponWriterTenancyTest` drives this door for `GAP-410` (whose coupon is recorded) and its
 * own-store case posts `coupon_discount_amount => 0`, so the FIGURE was never asserted here. This
 * file asserts it, in both directions, with the identity fields as the control that the writer is
 * still reached.
 *
 * THE CHARGE IS NOT AFFECTED and this is not stated as a theft. What it closes is the same falsified
 * financial record and falsified redemption `P01-C2` closed on the gateway and cash-on-delivery
 * rails — and `user_coupons.amount` is what a spend cap counts.
 *
 * **THE REASON GIVEN HERE WAS *"`whatsapp()` never subtracts the coupon from `final_price` at all"*,
 * AND THAT IS NO LONGER TRUE (`GAP-485`, 2026-12-14)** — the relay row stated a discount it never
 * gave, and it now records the basket less the server's own figure. The conclusion is unchanged on
 * both halves: these two legs still move no money (WhatsApp and Telegram are settled off-platform,
 * `PaymentVerificationService::OFFLINE_PAYMENT_TYPES`), and everything this file asserts is a
 * LEDGER column, which `GAP-485` deliberately did not touch —
 * {@see RelayCouponChargedTotalTest}, which asserts that the printed figures below stay exactly
 * where this file puts them while the total moves.
 */
final class RelayCouponPrintedFigureTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const PRICE = 120.00;

    /** A flat coupon: its configured number and its money are the same 10.00, so the only
     *  figure in play is the one the caller posted. */
    private const DISCOUNT = 10.0;

    private const FORGED = 99999.0;

    /** @return array{0: User, 1: Store, 2: Product} */
    private function tenant(): array
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, [
            'slug' => 'c2relay-' . $this->uniqueFixtureRef(),
            'default_language' => 'en',
        ]);
        $merchant->current_store = $store->id;
        $merchant->save();

        $product = Product::forceCreate([
            'name' => 'Relay Runner',
            'slug' => 'c2relay-runner-' . $this->uniqueFixtureRef(),
            'price' => self::PRICE, 'product_stock' => 50, 'track_stock' => 1,
            'variant_product' => 0, 'stock_order_status' => 'not_allow',
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        foreach ([
            'stock_management' => 'on',
            'is_whatsapp_enabled' => 'on',
            'is_telegram_enabled' => 'on',
        ] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        (new User)->flushCache();
        Cache::forget('admin_details');

        return [$merchant, $store, $product];
    }

    private function coupon(Store $store, string $code): int
    {
        return (int) DB::table('coupons')->insertGetId([
            'coupon_name' => $code, 'coupon_code' => $code,
            'coupon_type' => 'flat', 'discount_amount' => self::DISCOUNT,
            'coupon_limit' => 0, 'coupon_limit_user' => 0,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'free_shipping_coupon' => 0, 'status' => 1, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function basket(Store $store, Product $product): string
    {
        $add = $this->post('/' . $store->slug . '/product_cart', [
            'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
        ]);
        $this->assertSame(200, $add->status(), 'premise: the cart endpoint answered ' . $add->status());

        $cookie = $add->getCookie('cart')?->getValue();
        $this->assertIsString($cookie);

        $this->assertCount(1, Cart::withoutGlobalScopes()->forGuestCookie($cookie)->get(),
            'premise: the minted cookie does not select the basket row (Cart IS scoped).');

        return $cookie;
    }

    private function billing(string $email): array
    {
        return ['billing_info' => [
            'firstname' => 'Guest', 'lastname' => 'Buyer', 'email' => $email,
            'billing_user_telephone' => '0100000000',
            'billing_address' => '12 Souq Street', 'billing_country' => '1',
            'billing_state' => '1', 'billing_city' => '1', 'billing_postecode' => '0000',
            'delivery_address' => '12 Souq Street', 'delivery_country' => '1',
            'delivery_state' => '1', 'delivery_city' => '1', 'delivery_postcode' => '0000',
        ]];
    }

    private function relay(Store $store, string $cookie, array $payload, string $channel = 'whatsapp')
    {
        return $this->withCookie('cart', $cookie)
            ->post('/' . $store->slug . '/' . $channel,
                $payload + ['payment_type' => $channel]);
    }

    /** The forged `coupon_info`, naming a REAL coupon of this store by id AND by code, so
     *  `apply_coupon()` succeeds and the handler holds the server's own figure while the caller
     *  states a different one. */
    private function forgedCouponInfo(int $id, string $code): array
    {
        return [
            'coupon_id' => $id,
            'coupon_name' => $code,
            'coupon_code' => $code,
            'coupon_discount_type' => 'flat',
            'coupon_discount_number' => self::DISCOUNT,
            'coupon_discount_amount' => self::FORGED,
            'coupon_final_amount' => self::FORGED,
        ];
    }

    private function assertFigureIsNotTheCallers(int $couponId): void
    {
        $detail = DB::table('order_coupon_details')->where('coupon_id', $couponId)->first();

        $this->assertNotNull($detail,
            'premise: no `order_coupon_details` row at all, so the writer was never reached and '
            . 'this case proves nothing about the figure.');

        $this->assertNotEqualsWithDelta(self::FORGED, (float) $detail->coupon_discount_amount, 0.005,
            'the relay door recorded the coupon discount the CALLER posted: '
            . $detail->coupon_discount_amount . ' against a coupon configured at ' . self::DISCOUNT
            . '. This is `P01-C2`\'s falsified financial record on the door `processCoupon()` '
            . 'does not sit in front of.');

        $redemption = DB::table('user_coupons')->where('coupon_id', $couponId)->first();

        $this->assertNotNull($redemption, 'premise: no redemption row, so the second column is undriven.');

        $this->assertNotEqualsWithDelta(self::FORGED, (float) $redemption->amount, 0.005,
            'the redemption recorded the amount the CALLER posted (' . $redemption->amount
            . '), which is the figure a spend cap counts.');

        /*
         * AND IT IS THE SERVER'S FIGURE, not merely "not the forged one". `assertNotEquals` alone
         * would be satisfied by a writer that recorded any other wrong number -- 0.00 included,
         * which is the value `Order::order_detail()` printed as "( -0 USD)" before `P01-C2`'s
         * reader half. 10.00 is this store's configured flat coupon, re-derived by the handler's
         * own `apply_coupon()` call over the server's own cart.
         */
        $this->assertEqualsWithDelta(self::DISCOUNT, (float) $detail->coupon_discount_amount, 0.005,
            'the recorded discount is neither the caller\'s nor the coupon\'s own figure.');
        $this->assertEqualsWithDelta(self::DISCOUNT, (float) $redemption->amount, 0.005,
            'the recorded redemption is neither the caller\'s nor the coupon\'s own figure.');

        /*
         * The total-left-to-pay column took the caller's number through the SAME fallback, so it is
         * asserted on the same body: 120.00 of goods less the 10.00 coupon, which is the definition
         * `apply_coupon()` publishes in both of its arms (`final_price - total_coupon_price`).
         */
        $this->assertEqualsWithDelta(self::PRICE - self::DISCOUNT, (float) $detail->coupon_final_amount, 0.005,
            'the recorded total left to pay is still not the server\'s: ' . $detail->coupon_final_amount);

        /*
         * `applied_discount_amount` STAYS NULL on this door and that is deliberate, not an
         * oversight: it caps a refund entitlement, its stated invariant is that no request reaches
         * it, and `whatsapp()`'s caller fallback establishes no such figure. Asserted so a later
         * change cannot widen it quietly.
         */
        $this->assertNull($detail->applied_discount_amount,
            'the refund-cap column was filled on a path that establishes no applied figure — see '
            . 'AppliedCouponDiscount\'s invariant.');

        /* The requirement's own sentence on the forged body too: the printed figure must equal the
           CHARGED one (`orders.coupon_price`, written from the server's `apply_coupon()` answer),
           which is the identity a caller-chosen 99999 broke. */
        $order = DB::table('orders')->where('id', $detail->order_id)->first();
        $this->assertNotNull($order, 'premise: the recorded detail names no order row.');
        $this->assertEqualsWithDelta((float) $order->coupon_price, (float) $detail->coupon_discount_amount, 0.005,
            'the printed coupon and the charged coupon disagree: charged ' . $order->coupon_price
            . ' against printed ' . $detail->coupon_discount_amount);
    }

    // ─────────────────────────────────────────────────────────── the top-level `coupon_info` arm

    #[Test]
    public function test_the_relay_door_does_not_print_the_coupon_figure_the_caller_posted(): void
    {
        [, $store, $product] = $this->tenant();
        $own = $this->coupon($store, 'C2RELAY1');
        $cookie = $this->basket($store, $product);

        $response = $this->relay($store, $cookie, $this->billing(
            'c2relay-1-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_info' => $this->forgedCouponInfo($own, 'C2RELAY1')]);

        $this->assertNotSame(500, $response->status(),
            'the relay door raised a 500 on this body, so nothing below is a measurement.');

        $this->assertFigureIsNotTheCallers($own);
    }

    // ────────────────────────────────────────────────────────── the `cartlist`-nested arm

    /**
     * `P01-C2`'s Gap bullet left the `cartlist`-nested arm UNKNOWN because on `process-order` the
     * cart payload is SERVER-BUILT (`prepareFinalRequestData()` merges its own array over the
     * caller's). **On this door there is no `prepareFinalRequestData()`**, so the nested arm reads
     * caller bytes — which is what makes the arm drivable at all.
     */
    #[Test]
    public function test_the_cartlist_nested_arm_does_not_print_the_callers_figure_either(): void
    {
        [, $store, $product] = $this->tenant();
        $own = $this->coupon($store, 'C2RELAY2');
        $cookie = $this->basket($store, $product);

        $response = $this->relay($store, $cookie, $this->billing(
            'c2relay-2-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['cartlist' => [
            'coupon_code' => 'C2RELAY2',
            'coupon_info' => $this->forgedCouponInfo($own, 'C2RELAY2'),
        ]]);

        $this->assertNotSame(500, $response->status(),
            'the `cartlist`-nested arm raised a 500 on this body, so nothing below is a measurement.');

        $this->assertFigureIsNotTheCallers($own);
    }

    // ───────────────────────────────────────────────────────────────────── the positive control

    #[Test]
    public function test_a_real_coupon_is_still_recorded_with_its_real_money(): void
    {
        [, $store, $product] = $this->tenant();
        $own = $this->coupon($store, 'C2RELAY3');
        $cookie = $this->basket($store, $product);

        $response = $this->relay($store, $cookie, $this->billing(
            'c2relay-3-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_info' => [
            'coupon_id' => $own,
            'coupon_name' => 'C2RELAY3',
            'coupon_code' => 'C2RELAY3',
            'coupon_discount_type' => 'flat',
            'coupon_discount_number' => self::DISCOUNT,
            'coupon_discount_amount' => self::DISCOUNT,
            'coupon_final_amount' => self::PRICE - self::DISCOUNT,
        ]]);

        $this->assertNotSame(500, $response->status());

        $detail = DB::table('order_coupon_details')->where('coupon_id', $own)->first();
        $this->assertNotNull($detail, 'the store\'s own coupon is no longer recorded at all.');

        $this->assertEqualsWithDelta(self::DISCOUNT, (float) $detail->coupon_discount_amount, 0.005,
            'a genuine coupon stopped printing the money it is worth.');

        $redemption = DB::table('user_coupons')->where('coupon_id', $own)->first();
        $this->assertNotNull($redemption, 'the redemption is no longer recorded (P4-F134).');
        $this->assertEqualsWithDelta(self::DISCOUNT, (float) $redemption->amount, 0.005,
            'a genuine redemption stopped recording the money the coupon took off.');

        /*
         * AND THE REQUIREMENT'S OWN SENTENCE, ON THIS DOOR: *"a coupon that is printed is a coupon
         * that is charged"*. `orders.coupon_price` is this handler's CHARGED figure and is written
         * from `$coupon_price`, which is assigned only from `$apply_coupon['amount']` -- the
         * server's own re-derivation. The printed column now comes from the same priced answer, so
         * the two must agree; before the fix the printed one was whatever the caller posted, and
         * that is the divergence `P01-C2` is about.
         */
        $order = DB::table('orders')->where('id', $detail->order_id)->first();
        $this->assertNotNull($order, 'premise: the recorded detail names no order row.');
        $this->assertEqualsWithDelta((float) $order->coupon_price, (float) $detail->coupon_discount_amount, 0.005,
            'the printed coupon and the charged coupon disagree on the relay door: charged '
            . $order->coupon_price . ' against printed ' . $detail->coupon_discount_amount);
    }
}
