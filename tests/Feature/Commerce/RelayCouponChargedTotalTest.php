<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-485` — THE **RECORDED TOTAL** ON THE TWO MESSAGING-APP RELAY LEGS, WHICH RECORDED A DISCOUNT
 * IT NEVER GAVE.
 * =================================================================================================
 *
 * `POST {slug}/whatsapp` and `POST {slug}/telegram` both reach
 * {@see \App\Http\Controllers\PaymentController::whatsapp()} — ONE method, two route declarations
 * (`routes/customer.php`, `user.whatsapp` / `user.telegram`). Both legs are driven here anyway,
 * because a route is the unit a client posts to and a later declaration can be re-pointed at a
 * different handler without this file noticing.
 *
 * MEASURED 2026-12-13 on a 120.00 basket with a flat 10.00 coupon of the store's own:
 *
 *     orders.coupon_price                          10.00   correct, asserted by RelayCouponPrintedFigureTest
 *     order_coupon_details.coupon_discount_amount  10.00   correct, asserted there too
 *     order_coupon_details.coupon_final_amount    110.00   correct, asserted there too
 *     orders.final_price                          120.00   THE WHOLE BASKET — the defect
 *
 * `$coupon_price` was assigned from the handler's own `apply_coupon()` answer and written to
 * `orders.coupon_price`, and the four `final_price` branches then took the cart's pre-coupon
 * subtotal with nothing subtracted. So the row recorded a discount that no figure in it reflected:
 * every total derived from `final_price` was 10.00 too high while the coupon column said otherwise,
 * and `OrderPriceComponents::productPriceFor()`'s identity
 * (`product_price = owed - tax - delivery + coupon`) recovered 130.00 of merchandise from a 120.00
 * basket. `RelayCouponPrintedFigureTest`'s docblock records the same fact from the other side
 * (*"`whatsapp()` never subtracts the coupon from `final_price` at all"*) and was written when the
 * ledger half was the subject.
 *
 * THE OWNER'S DECISION, which is what makes this a defect rather than a representation question:
 * *"Correct WhatsApp and Telegram order discount arithmetic for future orders"*, *"preserve legacy
 * API compatibility and historical records"*, and *"actual server-calculated monetary discounts are
 * authoritative"*. So `final_price` must reflect the server's own discount — on NEW orders only.
 * Nothing here or in the fix reads or rewrites a stored row.
 *
 * WHAT THIS FILE ASSERTS, AND WHY EACH HALF IS HERE
 * -------------------------------------------------------------------------------------------------
 *  1. `final_price` is the basket LESS the server's coupon (110.00) — the correction.
 *  2. `coupon_price` is still 10.00 and the PRINTED figure is still 10.00 — the preserved contract.
 *     A fix that moved either of those would be a second defect wearing this one's fix as a costume.
 *  3. The reply's SHAPE is byte-for-byte the legacy one. `resources/views/payment/{whatsapp,telegram}
 *     .blade.php` forward this payload to `order-complete`, so a new or renamed key is a client
 *     break; the relay publishes no money figure at all and must not start.
 *  4. A basket with NO coupon still records the whole 120.00 — so the correction cannot be satisfied
 *     by subtracting something unconditionally, which is the mutation a one-sided test admits.
 *
 * `Order` IS NOT IN `config/tenancy.php`'s `scoped_models`, so an Eloquent read answers against the
 * table either way; the rows are read through `DB::table()` (CLAUDE.md's assertion discipline — an
 * Eloquent read can serve a cached instance) and cross-checked through `withoutGlobalScopes()` so
 * the claim does not rest on the scope being absent today.
 */
final class RelayCouponChargedTotalTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The measured fixture: 120.00 of goods. */
    private const PRICE = 120.00;

    /** A FLAT coupon, so its configured number and its money are the same 10.00 and the only
     *  quantity in play is whether the total reflects it. */
    private const DISCOUNT = 10.00;

    /** @return array{0: User, 1: Store, 2: Product} */
    private function tenant(): array
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, [
            'slug' => 'g485relay-' . $this->uniqueFixtureRef(),
            'default_language' => 'en',
        ]);
        $merchant->current_store = $store->id;
        $merchant->save();

        $product = Product::forceCreate([
            'name' => 'Relay Total Runner',
            'slug' => 'g485-runner-' . $this->uniqueFixtureRef(),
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

    /** The coupon as the shipped checkout posts it: a real coupon of this store, by id AND code,
     *  so `apply_coupon()` prices it and the handler holds the server's own figure. */
    private function couponInfo(int $id, string $code): array
    {
        return [
            'coupon_id' => $id,
            'coupon_name' => $code,
            'coupon_code' => $code,
            'coupon_discount_type' => 'flat',
            'coupon_discount_number' => self::DISCOUNT,
            'coupon_discount_amount' => self::DISCOUNT,
            'coupon_final_amount' => self::PRICE - self::DISCOUNT,
        ];
    }

    private function relay(Store $store, string $cookie, array $payload, string $channel)
    {
        return $this->withCookie('cart', $cookie)
            ->post('/' . $store->slug . '/' . $channel, $payload + ['payment_type' => $channel]);
    }

    /** The order this request wrote, read from the table rather than through a cached model. */
    private function orderRow(Store $store): object
    {
        $row = DB::table('orders')->where('store_id', $store->id)->orderByDesc('id')->first();

        $this->assertNotNull($row,
            'premise: the relay wrote no order at all, so nothing below is a measurement of its '
            . 'arithmetic.');

        return $row;
    }

    /**
     * The whole claim for one leg, so the two legs cannot drift apart in this file either.
     *
     * @param  string  $channel  the route segment AND the `payment_type` — `RelayChannel::refusalFor()`
     *                           refuses a body whose method is not the matched route's.
     */
    private function assertTheServerCouponIsTakenOffTheTotal(string $channel, string $code): void
    {
        [, $store, $product] = $this->tenant();
        $couponId = $this->coupon($store, $code);
        $cookie = $this->basket($store, $product);

        $response = $this->relay($store, $cookie, $this->billing(
            'g485-' . $channel . '-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_info' => $this->couponInfo($couponId, $code)], $channel);

        $this->assertNotSame(404, $response->status(),
            'premise: `POST /{slug}/' . $channel . '` does not route, so a row assertion below would '
            . 'be satisfied by the absence of a handler.');
        $this->assertNotSame(500, $response->status(),
            'premise: the ' . $channel . ' leg raised a 500 on this body, so nothing below is a '
            . 'measurement.');
        $this->assertSame('success', $response->json('status'),
            'premise: the ' . $channel . ' leg refused this checkout (' . $response->getContent()
            . '), so no order was priced and the figures below are not this handler\'s.');

        $order = $this->orderRow($store);

        /*
         * THE PREMISE THAT MAKES THE REST A MEASUREMENT: the server really priced the coupon. Without
         * it a handler that silently dropped the coupon would satisfy "final_price is 110.00" by
         * charging 110.00 of goods, and "coupon_price is 10.00" is the only thing separating the two
         * readings.
         */
        $this->assertEqualsWithDelta(self::DISCOUNT, (float) $order->coupon_price, 0.005,
            'premise: `orders.coupon_price` is not the server\'s own 10.00, so this request did not '
            . 'apply the coupon and the total below is not the one GAP-485 is about.');

        // 1. THE CORRECTION.
        $this->assertEqualsWithDelta(self::PRICE - self::DISCOUNT, (float) $order->final_price, 0.005,
            'GAP-485: the ' . $channel . ' leg recorded ' . $order->final_price . ' against a basket '
            . 'of ' . self::PRICE . ' less a server-calculated discount of ' . self::DISCOUNT
            . '. The row records a discount it never gave, and every total derived from '
            . '`final_price` is that discount too high.');

        // And the same row through Eloquent, so the claim does not rest on `Order` being unscoped.
        $eloquent = Order::withoutGlobalScopes()->whereKey($order->id)->first();
        $this->assertNotNull($eloquent, 'premise: the row is not readable through the model.');
        $this->assertEqualsWithDelta(self::PRICE - self::DISCOUNT, (float) $eloquent->final_price, 0.005,
            'the stored total and the model\'s view of it disagree.');

        // 2. THE PRESERVED CONTRACT: the printed figure has not moved.
        $printed = DB::table('order_coupon_details')->where('order_id', $order->id)->first();
        $this->assertNotNull($printed,
            'premise: no `order_coupon_details` row, so the printed figure is undriven here.');
        $this->assertEqualsWithDelta(self::DISCOUNT, (float) $printed->coupon_discount_amount, 0.005,
            'the printed coupon figure moved with the total. It is the server\'s 10.00 and `P01-C2` '
            . 'is what put it there — see RelayCouponPrintedFigureTest.');
        $this->assertEqualsWithDelta(self::PRICE - self::DISCOUNT, (float) $printed->coupon_final_amount, 0.005,
            'the printed total-left-to-pay moved.');

        $redemption = DB::table('user_coupons')->where('coupon_id', $couponId)->first();
        $this->assertNotNull($redemption, 'premise: no redemption row.');
        $this->assertEqualsWithDelta(self::DISCOUNT, (float) $redemption->amount, 0.005,
            'the recorded redemption — the figure a spend cap counts — moved with the total.');

        /*
         * AND THE ROW NOW RECONCILES BY `OrderPriceComponents`'S OWN IDENTITY, which is the reason
         * this is a correction rather than a preference: `product_price` is derived from the total,
         * so an unreduced total put 130.00 of merchandise on a 120.00 basket. Asserted here because
         * it is the consequence a reader of `orders` actually meets.
         */
        $this->assertEqualsWithDelta(self::PRICE, (float) $order->product_price, 0.005,
            '`orders.product_price` is derived from the recorded total, so it is still not the '
            . 'merchandise this basket holds.');
        $this->assertEqualsWithDelta(
            (float) $order->final_price,
            (float) $order->product_price + (float) $order->tax_price
                + (float) $order->delivery_price - (float) $order->coupon_price,
            0.005,
            'the row does not reconcile against its own components (OrderTotalReconciler\'s '
            . 'identity, with `coupon_price` subtractive).'
        );
    }

    // ───────────────────────────────────────────────────────────────────────── the two legs

    #[Test]
    public function test_the_whatsapp_leg_takes_the_server_coupon_off_the_recorded_total(): void
    {
        $this->assertTheServerCouponIsTakenOffTheTotal('whatsapp', 'G485WA');
    }

    #[Test]
    public function test_the_telegram_leg_takes_the_server_coupon_off_the_recorded_total(): void
    {
        $this->assertTheServerCouponIsTakenOffTheTotal('telegram', 'G485TG');
    }

    // ──────────────────────────────────────────────────── the control: no coupon, nothing taken off

    /**
     * WITHOUT THIS CASE THE TWO ABOVE ARE SATISFIED BY SUBTRACTING 10.00 FROM EVERY ORDER. The
     * reading that must be separated is *"the total reflects the server's discount"* from *"the
     * total is lower"*, and only a basket with no discount at all tells them apart.
     */
    #[Test]
    public function test_a_relay_order_with_no_coupon_still_records_the_whole_basket(): void
    {
        foreach (['whatsapp', 'telegram'] as $channel) {
            [, $store, $product] = $this->tenant();
            $cookie = $this->basket($store, $product);

            $response = $this->relay($store, $cookie, $this->billing(
                'g485-plain-' . $channel . '-' . $this->uniqueFixtureRef() . '@example.test'
            ), $channel);

            $this->assertSame('success', $response->json('status'),
                'premise: the ' . $channel . ' leg refused a coupon-free checkout: '
                . $response->getContent());

            $order = $this->orderRow($store);

            $this->assertEqualsWithDelta(0.0, (float) $order->coupon_price, 0.005,
                'premise: a basket with no coupon recorded one.');
            $this->assertEqualsWithDelta(self::PRICE, (float) $order->final_price, 0.005,
                'the ' . $channel . ' leg reduced a total that has no discount behind it — the '
                . 'correction is subtracting unconditionally rather than reflecting the server\'s '
                . 'own coupon.');
        }
    }

    // ───────────────────────────────────────────────────────────── the legacy reply shape

    /**
     * THE RELAY'S REPLY IS A LEGACY SURFACE. `resources/views/payment/whatsapp.blade.php` and its
     * telegram twin read `status` and forward `data.order_id` to `order-complete`, so a renamed or
     * added key is a client break. The reply carries NO money figure and this asserts that it still
     * does not: publishing the corrected total here would be a new field on a shipped contract.
     */
    #[Test]
    public function test_the_relay_reply_shape_is_unchanged_by_the_corrected_total(): void
    {
        [, $store, $product] = $this->tenant();
        $couponId = $this->coupon($store, 'G485SHAPE');
        $cookie = $this->basket($store, $product);

        $response = $this->relay($store, $cookie, $this->billing(
            'g485-shape-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_info' => $this->couponInfo($couponId, 'G485SHAPE')], 'whatsapp');

        $this->assertSame('success', $response->json('status'),
            'premise: the leg refused this checkout: ' . $response->getContent());

        $payload = $response->json();
        $this->assertIsArray($payload);

        $this->assertSame(['status', 'success', 'order_id', 'data'], array_keys($payload),
            'the relay reply gained, lost or re-ordered a key. Two shipped views read this payload.');
        $this->assertSame(['order_id'], array_keys($payload['data']),
            'the relay reply\'s `data` envelope changed shape.');

        $order = $this->orderRow($store);
        $this->assertSame((string) $order->product_order_id, (string) $payload['order_id'],
            'the reply no longer names the order reference it has always named.');
        $this->assertSame((int) $order->id, (int) $payload['data']['order_id'],
            'the reply no longer names the primary key `order-complete` is bound to.');

        /*
         * AND THE TWO SCALAR FIELDS ARE THE LITERALS THEY HAVE ALWAYS BEEN, so "the shape is
         * unchanged" is asserted by the key SET plus the values, not by a scan for money figures:
         * `product_order_id` is `'0' . date('YmdHis')`, so at some clock times it really does
         * contain the digits of the basket total, and a substring scan over the payload would be a
         * date-dependent harness — the class of failure CLAUDE.md records as reading like a money
         * regression on exactly one day of the month.
         */
        $this->assertSame(__('Your Order Successfully Added'), $payload['success'],
            'the relay reply\'s confirmation text changed; two shipped views read this payload.');
    }
}
