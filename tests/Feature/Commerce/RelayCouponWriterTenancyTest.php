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
 * `GAP-410` — THE SAME CROSS-TENANT COUPON WRITE AS `GAP-413`, ON THE RELAY ORDER PATH, DRIVEN.
 * =================================================================================================
 *
 * `GAP-413` closed one writer and the independent review of that fix found **fourteen siblings with
 * the identical shape** — `Coupon::find($coupon_data['coupon_id'])`, no id guard, no store
 * predicate, writing `order_coupon_details` and `user_coupons` from caller-supplied `coupon_info`.
 * All fifteen are now store-scoped and `CouponWritersAreStoreScopedTest` keeps the family closed
 * **by construction**, over the whole of `app/`, so a sixteenth site reds the blocking Unit suite.
 *
 * **THIS FILE DRIVES THE ONE THE REVIEW CALLED MOST DIRECT, because a source census and a driven
 * request answer different questions.** `PaymentController::whatsapp()` serves
 * `POST {slug}/whatsapp` and `POST {slug}/telegram`, and **two of its three posting views bypass
 * `processOrder()` entirely** — so `$requests_data` is `$request->all()` with no `processCoupon()`
 * in front of it, and the no-`coupon_code` precondition `GAP-413` needs **is not even required
 * here.** The caller's `coupon_info` is simply read.
 *
 * It is gated only by a per-store feature switch (`is_whatsapp_enabled`), which is a product
 * setting and not an authorization control — a store that has switched the channel on has not
 * thereby agreed to let anonymous visitors spend other merchants' promotions.
 *
 * -------------------------------------------------------------------------------------------------
 * **WHY THE FAMILY IS AN OMISSION AND NOT A DESIGN, which is the fact that settles it:** in every
 * one of those same files the *guest-cap* site was **already store-scoped**
 * (`Coupon::where('id', …)->where('store_id', $store->id)`). The caps were scoped and the writers
 * were not — so the fix makes each writer agree with the cap sitting a few hundred lines above it.
 *
 * **AND THIS FAMILY WAS WORSE THAN THE SITE `GAP-413` FIXED**, in a way the store predicate alone
 * does not reach: eight of the fifteen called `$OrderCouponDetail->save()` **unconditionally**, so
 * a coupon id resolving to nothing still wrote a row carrying the REQUEST's own `coupon_id`. The
 * write is now gated on a resolved coupon, and the recorded identity fields come off the resolved
 * row — which matters because `coupon_discount_type` and `coupon_discount_number` are inputs to
 * `Order::returnedAmountOf()`, so a posted `percentage` changed what a later RETURN subtracted from
 * `final_price`.
 */
final class RelayCouponWriterTenancyTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const PRICE = 120.00;

    /** @return array{0: User, 1: Store, 2: Product} */
    private function tenant(string $channel = 'whatsapp'): array
    {
        $decoy = User::factory()->create([
            'type' => 'admin', 'created_by' => 1, 'is_active' => 1, 'email_verified_at' => now(),
        ]);
        $this->makeStore($decoy, ['slug' => 'g410-decoy-' . $this->uniqueFixtureRef()]);

        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, [
            'slug' => 'g410-' . $this->uniqueFixtureRef(),
            'default_language' => 'en',
        ]);
        $merchant->current_store = $store->id;
        $merchant->save();

        $product = Product::forceCreate([
            'name' => 'Relay Runner',
            'slug' => 'g410-runner-' . $this->uniqueFixtureRef(),
            'price' => self::PRICE, 'product_stock' => 50, 'track_stock' => 1,
            'variant_product' => 0, 'stock_order_status' => 'not_allow',
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        /* The channel switch the handler gates on, plus stock management. */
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
            'coupon_type' => 'flat', 'discount_amount' => 10,
            'coupon_limit' => 0, 'coupon_limit_user' => 1,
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

    // ───────────────────────────────────────────────────────────────────── the defect, driven

    /**
     * NO `coupon_code` IS NEEDED HERE — that is what makes this site the most direct of the
     * fifteen. The caller's `coupon_info` is read straight out of `$request->all()`.
     */
    #[Test]
    public function test_a_relay_order_cannot_record_another_stores_coupon(): void
    {
        [, $storeA, $productA] = $this->tenant();
        [, $storeB] = $this->tenant();

        $foreign = $this->coupon($storeB, 'G410FOREIGN');
        $cookie = $this->basket($storeA, $productA);

        $response = $this->relay($storeA, $cookie, $this->billing(
            'g410-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_info' => [
            'coupon_id' => $foreign,
            'coupon_name' => 'G410FOREIGN',
            'coupon_code' => 'G410FOREIGN',
            'coupon_discount_type' => 'percentage',
            'coupon_discount_number' => 99.00,
            'coupon_discount_amount' => 99.00,
            'coupon_final_amount' => 0.00,
        ]]);

        $this->assertNotSame(500, $response->status(),
            'the relay writer crashed: ' . substr((string) $response->getContent(), 0, 300));

        /*
         * **THE ORDER MUST ACTUALLY HAVE BEEN WRITTEN, OR EVERY ASSERTION BELOW IS VACUOUS.**
         * Raised by the independent review, and it is the failure mode this very diff fixes
         * elsewhere: `Utility::error()` answers **HTTP 200** with `{status: 0}`, so
         * `assertNotSame(500, …)` plus three zero-counts is satisfied by ANY earlier refusal — the
         * relay channel switch, "Store not found.", "Cart is empty.", the intake lock, the
         * untrusted-customer-id guard. The writer would never have been reached and the test would
         * have reported the tenancy fix as working.
         */
        $this->assertSame(1, (int) DB::table('orders')->where('store_id', $storeA->id)->count(),
            'premise: the relay checkout wrote NO order, so it never reached the coupon writer and '
            . 'the zero-counts below prove nothing. Response: '
            . substr((string) $response->getContent(), 0, 300));

        $this->assertSame(0, (int) DB::table('user_coupons')->where('coupon_id', $foreign)->count(),
            "a store-A relay order consumed store B's coupon. `Coupon::find()` on a posted id has "
            . 'no store predicate and `Coupon` is not in `scoped_models`, so store B\'s '
            . '`coupon_limit` moves and — with a store-B shopper\'s e-mail in `billing_info` — so '
            . 'does that shopper\'s per-user cap.');

        $this->assertSame(0, (int) DB::table('order_coupon_details')
            ->where('coupon_id', $foreign)->count(),
            "store B's coupon was recorded against a store-A order");

        /*
         * AND NO ROW AT ALL FOR A COUPON THAT RESOLVED TO NOTHING — the half the store predicate
         * alone does not reach, because eight of the fifteen sites saved unconditionally and took
         * `coupon_id` from the request.
         */
        $this->assertSame(0, (int) DB::table('order_coupon_details')
            ->whereNull('coupon_id')->count(),
            'a coupon-detail row was written with no resolved coupon');
    }

    /** The same on the telegram rail, which is the same handler behind a second route. */
    #[Test]
    public function test_the_telegram_rail_is_the_same_handler_and_equally_scoped(): void
    {
        [, $storeA, $productA] = $this->tenant();
        [, $storeB] = $this->tenant();

        $foreign = $this->coupon($storeB, 'G410TELEGRAM');
        $cookie = $this->basket($storeA, $productA);

        $response = $this->relay($storeA, $cookie, $this->billing(
            'g410-tg-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_info' => ['coupon_id' => $foreign]], 'telegram');

        $this->assertNotSame(500, $response->status());

        /* The same premise as the case above, for the same reason. */
        $this->assertSame(1, (int) DB::table('orders')->where('store_id', $storeA->id)->count(),
            'premise: the telegram checkout wrote NO order, so it never reached the coupon writer. '
            . 'Response: ' . substr((string) $response->getContent(), 0, 300));

        $this->assertSame(0, (int) DB::table('user_coupons')->where('coupon_id', $foreign)->count(),
            "the telegram route reached store B's coupon, so the fix was applied to one of the "
            . 'two routes this handler serves');
    }

    // ────────────────────────────────────────────────────────────────────────────── controls

    /**
     * THE STORE'S OWN COUPON IS STILL RECORDED, and from the RESOLVED row rather than the posted
     * fields. Without this, a fix that wrote nothing at all would pass both cases above and
     * re-open `P4-F134` — every coupon cap is a count on `user_coupons`.
     */
    #[Test]
    public function test_the_stores_own_coupon_is_still_recorded_from_the_resolved_row(): void
    {
        [, $store, $product] = $this->tenant();
        $own = $this->coupon($store, 'G410OWN');
        $cookie = $this->basket($store, $product);

        $response = $this->relay($store, $cookie, $this->billing(
            'g410-own-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_info' => [
            'coupon_id' => $own,
            'coupon_name' => 'FORGED-NAME',
            // The real code since 2026-12-22: a code that no coupon has is refused, and a refused coupon is no longer
            // recorded as used. See the case below.
            'coupon_code' => 'G410OWN',
            'coupon_discount_type' => 'percentage',
            'coupon_discount_number' => 99.00,
            'coupon_discount_amount' => 0,
            'coupon_final_amount' => 0,
        ]]);

        $this->assertNotSame(500, $response->status());

        $detail = DB::table('order_coupon_details')->where('coupon_id', $own)->first();

        $this->assertNotNull($detail,
            'the store\'s OWN coupon is no longer recorded at all, so the GAP-410 fix deleted the '
            . 'writer rather than scoping it — that re-opens P4-F134, because every coupon cap is '
            . 'a count on `user_coupons`.');

        $this->assertSame('G410OWN', (string) $detail->coupon_name,
            "the caller's forged coupon NAME was recorded");
        $this->assertSame('flat', (string) $detail->coupon_discount_type,
            'the caller set the recorded DISCOUNT TYPE, which is an input to '
            . 'Order::returnedAmountOf() and therefore to what a later return subtracts');
        $this->assertEqualsWithDelta(10.0, (float) $detail->coupon_discount_number, 0.005,
            'the caller set the recorded DISCOUNT NUMBER, the other input to that arithmetic');
    }

    /** The order was written at the full price, and yet the use was counted and the receipt named a discount. */
    #[Test]
    public function test_a_coupon_that_took_nothing_off_is_not_recorded_as_used(): void
    {
        [, $store, $product] = $this->tenant();
        $own = $this->coupon($store, 'G410REFUSED');
        $cookie = $this->basket($store, $product);

        $this->relay($store, $cookie, $this->billing(
            'g410-refused-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_info' => ['coupon_id' => $own, 'coupon_code' => 'NO-SUCH-CODE']]);

        $order = DB::table('orders')->where('store_id', $store->id)->sole();
        $this->assertEqualsWithDelta(0.0, (float) $order->coupon_price, 0.005, 'premise: nothing was taken off');
        $this->assertSame(0, DB::table('user_coupons')->count());
        $this->assertSame(0, DB::table('order_coupon_details')->count());
    }
}
