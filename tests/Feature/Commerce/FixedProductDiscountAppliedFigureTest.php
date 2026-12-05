<?php

namespace Tests\Feature\Commerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SeedsTaxedCheckoutFixture;

/**
 * `GAP-1401` — THE ONE COUPON TYPE WHOSE RECORDED "APPLIED DISCOUNT" IS NOT A DISCOUNT THE ORDER
 * ACTUALLY LOST, PINNED SO THE EXCEPTION IS ASSERTED RATHER THAN DESCRIBED.
 * =================================================================================================
 *
 * `App\Support\Commerce\AppliedCouponDiscount` defines its column as *"the amount by which this
 * order's stored total is lower because of the coupon"*. On `fixed product discount` that sentence
 * is FALSE, and an independent financial review measured it on the gateway return before this file
 * existed. The cause is upstream and already recorded: `GAP-1401`'s own measurement is that
 * `Api\ApiController::apply_coupon()` grants this type a discount it then does not subtract, so the
 * basket loses nothing while the coupon reports a figure.
 *
 * SO WHY RECORD IT AT ALL, rather than skipping the type. Three reasons, in order of weight:
 *
 *   1. **As a CAP it is conservative and cannot hurt.** `AppliedCouponDiscount::cappedDeduction()`
 *      is `min($configuredDeduction, $cap)`, so a cap that is too HIGH binds less and the existing
 *      deduction survives untouched. A refund ceiling can only be raised by a cap that is too LOW.
 *   2. **Skipping the type would not change what is PRINTED anyway.** `Order::order_detail()` falls
 *      back to `coupon_discount_amount` when the column is NULL, and for this type
 *      `apply_coupon()` puts the MONEY in that column — the same figure. The only way to print a
 *      smaller number would be to restore the derivation this work removed, which answered 0 by
 *      accident and nonsense everywhere else.
 *   3. **It is the figure the rest of the record already states.** `orders.coupon_price` and
 *      `coupon_info['discount_amount']` BOTH carried it before this change; what moved is that
 *      `discount_string2` stopped contradicting them with "( -0 USD)".
 *
 * WHAT THIS FILE THEREFORE ASSERTS IS A KNOWN DISAGREEMENT, not a desired state: the order is
 * charged as though there were no coupon, and every coupon figure on it says otherwise. The
 * component question — whether `apply_coupon()` must really apply this type, or `coupon_price` must
 * stop recording a refused discount — is reserved to the owner on `GAP-1401`'s row, because either
 * answer moves a figure merchant reports show and the Flutter client decodes.
 */
class FixedProductDiscountAppliedFigureTest extends SecurityTestCase
{
    use RefreshDatabase;
    use SeedsTaxedCheckoutFixture;

    /** Configured per item; the fixture has two lines, which is where 14.00 comes from. */
    private const CONFIGURED = 7.0;

    /** What every coupon figure on the order states. MEASURED, not wanted. */
    private const RECORDED = 14.0;

    /** And what the order is charged — identical with and without the coupon. MEASURED. */
    private const CHARGED = 245.0;

    /**
     * `orders.product_price` with the coupon, against 200.00 of goods in the basket.
     *
     * `GAP-1401` names this shape: *"merchandise worth more than the goods in the basket"*. That
     * row fixed it on `ApiController::ordersave()` by handing `OrderPriceComponents::productPriceFor()`
     * the discount the basket really lost; the gateway returns still hand it `orders.coupon_price`,
     * so the back-derivation adds a refused discount into merchandise here. Pinned because it is
     * the same defect in a second place, not a new one.
     */
    private const MERCHANDISE = 214.0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedTaxedCheckout(100.00, 2, 10.0, 25.00, [
            'price_type' => 'exclusive', 'shop_price' => 'exclusive',
        ]);
        $this->primeTaxedCheckout();
    }

    private function bindConfirmingKhalti(): void
    {
        $this->app->instance(\App\Khalti\Khalti::class, new class extends \App\Khalti\Khalti
        {
            public function __construct()
            {
            }

            public function verifyPayment($secret, $token, $amount)
            {
                return ['status_code' => 200, 'data' => ['idx' => 'fixed-product-double']];
            }
        });
    }

    /** @return object{order: object, printed: ?object} */
    private function checkout(?string $code): object
    {
        $this->bindConfirmingKhalti();

        if ($code !== null) {
            DB::table('coupons')->insert([
                'coupon_name' => 'Fixed Product', 'coupon_code' => $code,
                'coupon_type' => 'fixed product discount',
                'discount_amount' => self::CONFIGURED, 'coupon_limit' => 0, 'status' => 1,
                'coupon_expiry_date' => now()->addYear()->toDateString(),
                'minimum_spend' => null, 'maximum_spend' => null,
                'store_id' => $this->ssStore->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            (new \App\Models\Coupon)->flushCache();
        }

        $this->postTaxedCheckout('khalti', $code === null ? [] : ['coupon_code' => $code]);

        $this->asTaxedShopper()->post('/' . $this->ssStore->slug . '/order-khalti', [
            'token' => 'fixed-product-' . uniqid(),
            'amount' => 20000,
        ]);

        $order = DB::table('orders')->where('store_id', $this->ssStore->id)
            ->orderByDesc('id')->first();

        $this->assertNotNull($order, 'premise: the Khalti return wrote an order');

        return (object) [
            'order' => $order,
            'printed' => DB::table('order_coupon_details')->where('order_id', $order->id)->first(),
        ];
    }

    /**
     * THE BASELINE, IN ITS OWN CASE because each case gets a fresh database and the first checkout
     * consumes the cart — two checkouts in one case leave the second with no coupon at all.
     */
    public function test_premise_the_same_basket_without_the_coupon_is_charged_the_same(): void
    {
        $base = $this->checkout(null);

        $this->assertSame(self::CHARGED, (float) $base->order->final_price,
            'the no-coupon baseline for this fixture moved, so "charged as though there were no '
            . 'coupon" is no longer this basket\'s arithmetic. Re-measure before believing the '
            . 'rest of this file.');

        $this->assertNull($base->printed,
            'premise: no coupon, no coupon row');
    }

    public function test_the_order_is_charged_as_though_there_were_no_coupon_while_every_figure_says_fourteen(): void
    {
        $f = $this->checkout('FIXPROD');

        $this->assertSame(self::CHARGED, (float) $f->order->final_price,
            'THE DISCOUNT WAS NEVER SUBTRACTED. This is `GAP-1401`\'s own measurement reached '
            . 'through the gateway return rather than through `order-save`: the charge equals the '
            . 'no-coupon baseline. If this case goes red the type now really applies, which is one '
            . 'of the two answers reserved to the owner on that row — check the other figures '
            . 'below moved with it rather than deleting the case.');

        $this->assertNotNull($f->printed, 'premise: the coupon is recorded');

        $this->assertSame(self::CONFIGURED, (float) $f->printed->coupon_discount_number,
            'the configured per-item value is in the column that holds configured values');

        $this->assertSame(self::RECORDED, (float) $f->printed->coupon_discount_amount,
            'and for THIS type `apply_coupon()` puts the money in the money column — which is why '
            . 'skipping the type would not change what is printed');

        $this->assertSame(self::RECORDED, (float) $f->order->coupon_price,
            '`orders.coupon_price` states it too, and did so before this work');

        $this->assertSame(self::RECORDED, (float) $f->printed->applied_discount_amount,
            'SO DOES THE APPLIED COLUMN, AND THIS IS THE ONE EXCEPTION TO ITS OWN DEFINITION: '
            . 'nothing was taken off this order\'s stored total. It is kept because as a CAP it is '
            . '`min()`-consumed and a too-high cap binds less, so no refund ceiling moves — and '
            . 'because the alternative, a NULL, prints the identical figure through the fallback.');

        $this->assertSame(self::MERCHANDISE, (float) $f->order->product_price,
            'and the refused discount is added back into merchandise, which is `GAP-1401`\'s '
            . '"merchandise worth more than the goods in the basket" in a second place');
    }

    /**
     * THE PAYLOAD NO LONGER CONTRADICTS ITSELF, which is the whole of what `P01-C2` changed here.
     *
     * Before: `discount_string` "-14% for all products" (a percent sign on a currency amount),
     * `discount_string2` "( -0 USD)" and `discount_amount` "14.00" — three figures, two of them
     * false, disagreeing with each other. After: the configured amount with the currency, and
     * 14.00 in both money fields.
     */
    public function test_the_payload_states_one_figure_instead_of_three_disagreeing_ones(): void
    {
        $f = $this->checkout('FIXPROD');

        $info = \App\Models\Order::order_detail($f->order->id)['coupon_info'] ?? null;

        $this->assertNotNull($info, 'premise: the order detail payload carries the coupon');

        $this->assertStringNotContainsString('%', (string) $info['discount_string'],
            'a `fixed product discount` is a CURRENCY amount per item and took the percentage arm '
            . 'until 2026-12-05, printing "-14%". Printed: ' . $info['discount_string']);

        $this->assertStringContainsString('-' . $f->printed->coupon_discount_number,
            (string) $info['discount_string'],
            'it states the configured per-item value. Printed: ' . $info['discount_string']);

        $this->assertStringContainsString('-' . self::RECORDED, (string) $info['discount_string2'],
            'and the money line agrees with `discount_amount` instead of reading "( -0 USD)" — '
            . 'the old derivation `coupon_final_amount * coupon_discount_amount / 100` was 0 here '
            . 'only because this path never writes `coupon_final_amount`. Printed: '
            . $info['discount_string2']);

        $this->assertSame(SetNumber(self::RECORDED), $info['discount_amount'],
            'which is the figure `discount_amount` already carried');
    }
}
