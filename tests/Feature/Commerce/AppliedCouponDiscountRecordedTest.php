<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-1401` / `PRICE-007` -- THE TWO API ORDER WRITERS RECORD WHAT THE ORDER ACTUALLY LOST.
 * =================================================================================================
 *
 * `AppliedCouponDiscountCapTest` proves the READER: a recorded applied discount caps the deduction
 * a refund makes, and a row without one is untouched. This file proves the WRITERS, end to end
 * through the real routes with a real Sanctum token, because a cap that never receives a figure
 * caps nothing -- and that is the way a fix of this shape passes for the wrong reason.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO WRITERS DISAGREE, AND THE DISAGREEMENT IS THE FINDING RATHER THAN A FIXTURE DETAIL
 * -------------------------------------------------------------------------------------------------
 *   `POST api/{slug}/order-save`   really subtracts the discount, so `applied_discount_amount`
 *                                  equals the 10.00 a 10% coupon takes off a 100.00 basket and
 *                                  equals the drop in `orders.final_price`.
 *   `POST api/{slug}/place-order`  also really subtracts it, and **THAT IS A MEASUREMENT THAT
 *                                  CORRECTED THIS LANE.** `ApiController::place_order()`'s own
 *                                  note still described the pre-`P1-ORD-01` handler -- *"a shopper
 *                                  who uses a coupon here is charged full price with a discount
 *                                  printed beside it"*, open as `S21`/`S24` -- so the first
 *                                  version of the writer passed a hard `0.0`. A premise case
 *                                  written to PIN that stale behaviour failed instead: the same
 *                                  basket charges 100.00 plain and **90.00** with a 10% coupon.
 *                                  `0.0` would have removed the refund deduction for a discount
 *                                  the shopper really received, i.e. over-refunded by the whole
 *                                  coupon -- the opposite error from the one being fixed.
 *
 * So both writers now record a MEASURED figure, and `test_both_writers_record_the_real_drop...`
 * measures it the only way that cannot be fooled: it places the same basket twice, plain and with
 * the coupon, and compares the recorded number against the difference in the two stored totals.
 * No fixture arithmetic, no copy of the handler's expression.
 *
 * The fixture is `ApiCouponRedemptionRecordingTest`'s, deliberately: the same store, the same
 * one-line 100.00 basket and the same code-only `coupon_info`, so a reader comparing the two files
 * is comparing behaviour and not scaffolding.
 *
 * @see \App\Support\Commerce\AppliedCouponDiscount
 */
final class AppliedCouponDiscountRecordedTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** One product, priced so a 10% coupon is an unambiguous 10.00. */
    private const BASKET = 100.00;

    protected function setUp(): void
    {
        parent::setUp();

        // Both writers mail the shopper and the store owner on success.
        Mail::fake();
    }

    /** @return array<string, array{0: string}> the two writers every storefront and mobile client calls */
    public static function writers(): array
    {
        return [
            'place-order' => ['place-order'],
            'order-save' => ['order-save'],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | PREMISES
    |--------------------------------------------------------------------------
    */

    /** Without the column there is nothing for either writer to fill. */
    public function test_premise_the_column_exists(): void
    {
        $this->assertTrue(
            \Illuminate\Support\Facades\Schema::hasColumn('order_coupon_details', 'applied_discount_amount'),
            'order_coupon_details.applied_discount_amount is missing.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | order-save: THE WRITER THAT REALLY DISCOUNTS
    |--------------------------------------------------------------------------
    */

    /**
     * `order-save` records the drop in the order's own total, not the coupon's configured rate.
     *
     * A 10% coupon on a 100.00 basket. `coupon_discount_number` is **10** -- a RATE, which is what
     * made the refund arithmetic wrong -- while `applied_discount_amount` must be **10.00 of
     * money**, and must equal what the order's total actually fell by.
     */
    public function test_order_save_records_the_discount_the_order_total_really_lost(): void
    {
        [$store, $customer, $shippingId] = $this->checkout();
        $coupon = $this->coupon($store);

        $undiscounted = $this->order('order-save', $store, $customer, $shippingId);
        $this->assertSame(200, $undiscounted->status(), 'premise: a plain order must succeed');
        $plainTotal = $this->lastOrderTotal($store->id);

        $this->fillBasket($store, $customer);
        $response = $this->order('order-save', $store, $customer, $shippingId, [
            'coupon_code' => $coupon->coupon_code,
        ]);
        $this->assertSame(200, $response->status(), 'premise: the coupon order must succeed');

        $row = DB::table('order_coupon_details')->where('coupon_id', $coupon->id)->first();

        $this->assertNotNull($row, 'no redemption was recorded, so this measures nothing.');
        $this->assertSame(
            10.0,
            round((float) $row->coupon_discount_number, 2),
            'premise: the CONFIGURED field holds the rate 10, which is what makes it unusable as '
            . 'money. If this is no longer 10 the fixture changed and the case below is about a '
            . 'different coupon.'
        );

        $this->assertNotNull(
            $row->applied_discount_amount,
            'order-save left applied_discount_amount NULL. NULL means "unknown", so the refund '
            . 'arithmetic keeps deducting the configured value -- GAP-1401 unfixed for every new '
            . 'order this writer creates.'
        );

        $applied = round((float) $row->applied_discount_amount, 2);
        $discountedTotal = $this->lastOrderTotal($store->id);

        $this->assertSame(
            round($plainTotal - $discountedTotal, 2),
            $applied,
            sprintf(
                'the recorded applied discount (%.2f) is not the amount the order total actually '
                . 'fell by (%.2f - %.2f = %.2f). The column must be a measurement of this order, '
                . 'not a copy of the coupon.',
                $applied,
                $plainTotal,
                $discountedTotal,
                $plainTotal - $discountedTotal
            )
        );

        $this->assertGreaterThan(
            0.0,
            $applied,
            'order-save recorded a zero applied discount on an order whose total really fell. A '
            . 'zero cap removes the deduction entirely, which over-refunds.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | place-order: THE WRITER THAT DOES NOT
    |--------------------------------------------------------------------------
    */

    /**
     * BOTH WRITERS RECORD THE REAL DROP IN THE STORED TOTAL.
     *
     * The oracle is deliberately NOT a number this test computes. The same one-line basket is
     * placed twice through the same route -- once plain, once with a 10% coupon -- and the recorded
     * `applied_discount_amount` is compared against `plainTotal - discountedTotal`, both read back
     * out of `orders.final_price`. A fixture that asserted "10.00" would pass equally well against
     * a writer that copied the coupon's configured rate, which is the defect.
     *
     * It is also the anti-drift guard for `$ssPreCouponPayable` in `place_order()`: that variable
     * duplicates an expression the four `final_price` arms use, and if an arm ever stops matching
     * it, this case fails and names the figure that moved.
     *
     * @dataProvider writers
     */
    public function test_both_writers_record_the_real_drop_in_the_stored_total(string $path): void
    {
        [$store, $customer, $shippingId] = $this->checkout();
        $coupon = $this->coupon($store);

        $plain = $this->order($path, $store, $customer, $shippingId);
        $this->assertSame(200, $plain->status(), 'premise: a plain order must succeed');
        $plainTotal = $this->lastOrderTotal($store->id);

        $this->fillBasket($store, $customer);
        $withCoupon = $this->order($path, $store, $customer, $shippingId, [
            'coupon_code' => $coupon->coupon_code,
        ]);
        $this->assertSame(200, $withCoupon->status(), 'premise: the coupon order must succeed');
        $discountedTotal = $this->lastOrderTotal($store->id);

        $row = DB::table('order_coupon_details')->where('coupon_id', $coupon->id)->first();

        $this->assertNotNull($row, "`{$path}`: no redemption was recorded, so this measures nothing.");
        $this->assertNotNull(
            $row->applied_discount_amount,
            "`{$path}` left applied_discount_amount NULL. NULL means \"unknown\", so the refund "
            . 'arithmetic keeps deducting the coupon\'s CONFIGURED value -- GAP-1401 unfixed for '
            . 'every new order this writer creates.'
        );

        $this->assertSame(
            round($plainTotal - $discountedTotal, 2),
            round((float) $row->applied_discount_amount, 2),
            sprintf(
                '`%s`: the recorded applied discount %.2f is not the amount the order total '
                . 'actually fell by (%.2f - %.2f). The column must measure THIS ORDER, not copy '
                . 'the coupon.',
                $path,
                (float) $row->applied_discount_amount,
                $plainTotal,
                $discountedTotal
            )
        );
    }

    /**
     * AND THE CONFIGURED FIELD BESIDE IT IS STILL A RATE, which is why a second field was needed.
     *
     * `coupon_discount_number` is **10** for this 10% coupon -- not 10.00 of money, and not
     * anything that can be subtracted from a refund without first knowing the basket. Both copies
     * of the return formula did subtract it. Without this control a reader could conclude the two
     * columns are redundant.
     */
    public function test_the_configured_field_beside_it_is_still_the_rate(): void
    {
        [$store, $customer, $shippingId] = $this->checkout();
        $coupon = $this->coupon($store, ['coupon_type' => 'percentage', 'discount_amount' => 25]);

        $this->order('order-save', $store, $customer, $shippingId, [
            'coupon_code' => $coupon->coupon_code,
        ]);

        $row = DB::table('order_coupon_details')->where('coupon_id', $coupon->id)->first();
        $this->assertNotNull($row, 'premise: a redemption must have been recorded');

        $this->assertSame(25.0, round((float) $row->coupon_discount_number, 2),
            'premise: the configured field holds the RATE 25');
        $this->assertSame(25.0, round((float) $row->applied_discount_amount, 2),
            'a 25% coupon on a 100.00 basket is 25.00 of money. The two agreeing here is a '
            . 'coincidence of this basket size, which is why the case above measures the drop '
            . 'instead of a literal.');
    }

    /** A refused coupon records no row at all, so there is nothing to cap -- unchanged behaviour. */
    public function test_a_refused_coupon_records_no_applied_discount_row(): void
    {
        [$store, $customer, $shippingId] = $this->checkout();
        $coupon = $this->coupon($store, ['status' => 0]);

        $this->order('order-save', $store, $customer, $shippingId, [
            'coupon_code' => $coupon->coupon_code,
        ]);

        $this->assertSame(
            0,
            (int) DB::table('order_coupon_details')->where('coupon_id', $coupon->id)->count(),
            'a coupon the server refused recorded a redemption. P4-F135 closed that; the applied '
            . 'discount column must not have re-opened it.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | FIXTURE -- ApiCouponRedemptionRecordingTest's, so the two files compare
    |--------------------------------------------------------------------------
    */

    /** @return array{0: \App\Models\Store, 1: Customer, 2: int} store, shopper, shipping id */
    private function checkout(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'ad-' . uniqid(), 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
            'shipping_method' => 'off', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();

        // Several handlers read the platform admin through Cache::remember('admin_details', ...).
        Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        (new \App\Models\Setting)->flushCache();

        DB::table('countries')->insertOrIgnore(['id' => 101, 'name' => 'Syria', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('states')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('cities')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $shippingId = (int) DB::table('shippings')->insertGetId([
            'name' => 'standard', 'slug' => 'standard-' . uniqid(),
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $customer = Customer::forceCreate([
            'first_name' => 'Applied', 'last_name' => 'Shopper',
            'email' => 'ad-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $this->fillBasket($store, $customer);

        return [$store, $customer, $shippingId];
    }

    /** A fresh single-line basket. Called again between two orders, because the writers clear the cart. */
    private function fillBasket($store, Customer $customer): void
    {
        $product = Product::forceCreate([
            'name' => 'ad-' . uniqid(), 'slug' => 'ad-' . uniqid(),
            'product_stock' => 50, 'track_stock' => 1, 'variant_product' => 0,
            'price' => self::BASKET, 'sale_price' => self::BASKET,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 1, 'price' => self::BASKET, 'store_id' => $store->id,
        ]);
    }

    /** A genuine 10%-off coupon of this store. */
    private function coupon($store, array $overrides = []): object
    {
        $id = DB::table('coupons')->insertGetId(array_merge([
            'coupon_name' => 'SAVE10', 'coupon_code' => 'SAVE10-' . strtoupper(substr(uniqid(), -6)),
            'coupon_type' => 'percentage', 'discount_amount' => 10,
            'coupon_limit' => 100, 'coupon_limit_user' => 100,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'free_shipping_coupon' => 0, 'status' => 1, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ], $overrides));

        return DB::table('coupons')->where('id', $id)->first();
    }

    /**
     * The total of the most recent order of this store, read through the QUERY BUILDER.
     *
     * `Order` is `Cachable` and these writes go through Eloquent, so a model read would be correct
     * -- but the figure being compared is a stored money column and the builder is the reading
     * that cannot be served stale, which is the discipline CLAUDE.md records for exactly this.
     */
    private function lastOrderTotal(int $storeId): float
    {
        $row = DB::table('orders')->where('store_id', $storeId)->orderByDesc('id')->first();

        $this->assertNotNull($row, 'no order was written, so there is no total to read.');

        return (float) $row->final_price;
    }

    /** Drive the real route with a real Sanctum token. `coupon_info` carries only the code. */
    private function order(string $path, $store, Customer $customer, int $shippingId, ?array $couponInfo = null)
    {
        $body = [
            'customer_id' => $customer->id,
            'billing_info' => [
                'firstname' => 'Applied', 'lastname' => 'Shopper', 'email' => 'ad@example.test',
                'billing_user_telephone' => '555111222',
                'billing_address' => 'Street', 'billing_postecode' => '11111',
                'billing_country' => '101', 'billing_state' => '1', 'billing_city' => '1',
                'billing_company_name' => '',
                'delivery_address' => 'Street', 'delivery_postcode' => '11111',
                'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
            ],
            'payment_type' => 'cod',
            'delivery_id' => $shippingId,
            'method_id' => $shippingId,
        ];

        if ($couponInfo !== null) {
            $body['coupon_info'] = $couponInfo;
        }

        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $customer->createToken('ad')->plainTextToken,
        ])->postJson('/api/' . $store->slug . '/' . $path, $body);
    }
}
