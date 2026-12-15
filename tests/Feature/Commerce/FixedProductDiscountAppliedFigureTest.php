<?php

namespace Tests\Feature\Commerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SeedsTaxedCheckoutFixture;

/**
 * `GAP-1401` / `P4-F118` — WHAT THE `fixed product discount` COUPON ACTUALLY TAKES OFF A GATEWAY
 * ORDER, AND BY HOW MUCH THE RECORDED FIGURE STILL EXCEEDS IT.
 * =================================================================================================
 *
 * **THIS FILE WAS RE-BASED ON 2026-12-06 AND THE NUMBERS BELOW MOVED. WHAT IT USED TO ASSERT, kept
 * verbatim because the old figures are the measurement `GAP-1401` was opened on:**
 *
 *     final_price            245.00    identical with and without the coupon — nothing subtracted
 *     product_price          214.00    merchandise worth MORE than the 200.00 of goods
 *     coupon_price            14.00    recorded anyway
 *     applied_discount_amount 14.00    "the amount by which this order's stored total is lower",
 *                                      against a total that was not lower at all
 *
 * and the case that carried it was named
 * `test_the_order_is_charged_as_though_there_were_no_coupon_while_every_figure_says_fourteen`,
 * whose own failure message said: *"If this case goes red the type now really applies, which is one
 * of the two answers reserved to the owner on that row — check the other figures below moved with
 * it rather than deleting the case."* It went red at **238.00**. The answer was given — owner
 * decision 2026-12-06, `P4-F118`: *"A `fixed product discount` coupon applies to the products it
 * NAMES, minus any the merchant has excluded"* — `App\Support\Commerce\FixedProductDiscountScope`
 * is now the one predicate both sites ask, and this fixture's coupon names nothing, so it applies
 * to the whole basket. The figures were checked rather than the case deleted.
 *
 * MEASURED AFTER THE SCOPE RULING, same fixture, same route (`order-khalti`'s gateway return),
 * one 100.00 product at quantity 2, 10% tax exclusive, 25.00 carriage, the coupon configured at
 * 7.00 per item -- and then AGAIN a few hours later after the SECOND ruling of the same day, which
 * is the one that closed the exception:
 *
 *                              before any ruling   after the scope one   after the amount one
 *     final_price                       245.00              238.00              **238.00**
 *     product_price                     214.00              207.64              **200.64**
 *     tax_price                          20.00               19.36               **19.36**
 *     delivery_price                     25.00               25.00               **25.00**
 *     coupon_price                       14.00               14.00                **7.00**
 *     applied_discount_amount            14.00               14.00                **7.00**
 *
 * and 200.64 + 19.36 + 25.00 - 7.00 = 238.00, so the row reconciles, which it did not before
 * either ruling.
 *
 * -------------------------------------------------------------------------------------------------
 * THE EXCEPTION IS CLOSED ON THIS PATH, AND THE SECOND RULING IS WHY
 * -------------------------------------------------------------------------------------------------
 * `AppliedCouponDiscount` defines its column as *"the amount by which this order's stored total is
 * lower because of the coupon"*. After the scope ruling that sentence still read 14.00 against a
 * real 7.00, because the two sites disagreed about the AMOUNT: `apply_coupon()` multiplied the
 * configured figure by the line's quantity while `Cart::getCouponTotalAmount()` took it once per
 * line, and this fixture's single line of quantity 2 is exactly where they diverged. OWNER RULING,
 * 2026-12-06: *"the CHARGE is correct and the PREVIEW is wrong. Fix the preview."* Both sides now
 * ask `FixedProductDiscountScope::lineTotalAfter()`, so **the column states 7.00 and the order's
 * total is 7.00 lower: the definition holds here with nothing left over.** The baseline case below
 * is what makes that a subtraction rather than a claim.
 *
 * WHAT REMAINS IS 0.64 OF MERCHANDISE, AND IT IS A DIFFERENT THING FROM THE CAP. `product_price`
 * is 200.64 against 200.00 of goods. The charge allocates the 7.00 across the basket in proportion
 * -- 6.36 off the goods, 0.64 off the tax, which is why `tax_price` is 19.36 rather than 20.00 --
 * while the gateway return's back-derivation adds the WHOLE coupon column back into merchandise. So
 * the residue is exactly the tax-allocated share of the discount, down from 7.64 and before that
 * from 14.00. It is `GAP-1401`'s *"merchandise worth more than the goods in the basket"* on this
 * second path, two orders of magnitude smaller, and it is recorded rather than fixed because the
 * fix is the component-recording question owner decision `P4-F120` has already answered the other
 * way (*"do not redefine `product_price` as gross or `tax_price` as pre-coupon"*).
 *
 * THE CAP ARGUMENT IS KEPT, NOT DELETED, because it is why this could land on a money path at all:
 * `AppliedCouponDiscount::cappedDeduction()` is `min($configuredDeduction, $cap)`, so a cap that is
 * too HIGH binds less and a refund ceiling can only be raised by one that is too LOW. The column
 * was too high by 7.00 and is now exact; in neither state could it raise an entitlement, which is
 * why this was latent rather than a live refund defect.
 *
 * WHAT IS THEREFORE ASSERTED HERE: the charge the ruling produces (and its own no-coupon baseline,
 * so "it really lost 7.00" is arithmetic rather than a claim), that the row reconciles, that the
 * recorded figures are the per-unit ones, and that the payload states one figure instead of three
 * disagreeing ones — which is what `P01-C2` changed and the ruling did not touch.
 */
class FixedProductDiscountAppliedFigureTest extends SecurityTestCase
{
    use RefreshDatabase;
    use SeedsTaxedCheckoutFixture;

    /** Configured per item; the fixture has two lines, which is where 14.00 comes from. */
    private const CONFIGURED = 7.0;

    /**
     * What every coupon figure on the order states — AND, since the amount ruling of 2026-12-06,
     * what the order actually lost. Read 14.00 (the per-UNIT reading, 7.00 x qty 2) until then.
     */
    private const RECORDED = 7.0;

    /** The same basket with no coupon at all. MEASURED. */
    private const BASELINE = 245.0;

    /**
     * And what the order is charged WITH the coupon, after owner decision `P4-F118`: 7.00 less than
     * the baseline, because the configured amount comes off once per LINE. Read 245.0 until
     * 2026-12-06, when the coupon reached nothing. UNMOVED by the amount ruling later that day —
     * the charge was the side that was already right.
     */
    private const CHARGED = 238.0;

    /**
     * `orders.product_price` with the coupon, against 200.00 of goods in the basket. MEASURED at
     * 214.00, then 207.64 after the scope ruling, then 200.64 after the amount ruling — all on
     * 2026-12-06.
     *
     * `GAP-1401` names this shape: *"merchandise worth more than the goods in the basket"*. That row
     * fixed it on `ApiController::ordersave()` by handing `OrderPriceComponents::productPriceFor()`
     * the discount the basket really lost; the gateway returns still hand it `orders.coupon_price`,
     * so the back-derivation adds the whole coupon column back into merchandise while the charge
     * had allocated 0.64 of it to the tax. That residue was the entire 14.00, then 7.64, and is now
     * the 0.64 tax-allocated share. Pinned at the measured figure because it is the same defect in a
     * second place, far smaller, not a new one.
     */
    private const MERCHANDISE = 200.64;

    /** The other two components, so the reconciliation below is arithmetic and not a restatement. */
    private const TAX = 19.36;

    private const CARRIAGE = 25.0;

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
     * consumes the cart — two checkouts in one case leave the second with no coupon at all. It is
     * what makes the 7.00 below a subtraction rather than an assertion: 245.00 - 238.00.
     */
    public function test_premise_the_same_basket_without_the_coupon_is_charged_the_baseline(): void
    {
        $base = $this->checkout(null);

        $this->assertSame(self::BASELINE, (float) $base->order->final_price,
            'the no-coupon baseline for this fixture moved, so "the order lost 7.00" is no longer '
            . 'this basket\'s arithmetic. Re-measure before believing the rest of this file.');

        $this->assertNull($base->printed,
            'premise: no coupon, no coupon row');
    }

    /**
     * THE CHARGE, AFTER BOTH OWNER DECISIONS OF 2026-12-06. Named for what it measures rather than
     * for the defect it used to measure; both previous names are quoted in the class docblock —
     * `..._charged_as_though_there_were_no_coupon_while_every_figure_says_fourteen` before the scope
     * ruling and `..._loses_the_per_line_discount_while_every_figure_states_the_per_unit_one`
     * between the two.
     */
    public function test_the_order_loses_the_discount_every_figure_on_it_states(): void
    {
        $f = $this->checkout('FIXPROD');

        $this->assertSame(self::CHARGED, (float) $f->order->final_price,
            'the charge moved. Owner decision `P4-F118` (2026-12-06) made this coupon apply to the '
            . 'products it NAMES, and this fixture\'s coupon names none, so it applies to the whole '
            . 'basket: 245.00 baseline - 7.00 per line = 238.00. A reading of 245.00 means the scope '
            . 'predicate stopped reaching this basket; 231.00 would mean the per-line arm became '
            . 'per-unit, which is a decision nobody has taken. final_price ' . $f->order->final_price);

        $this->assertSame(self::BASELINE - self::CHARGED, 7.0,
            'premise, stated as arithmetic rather than as prose: the baseline case and this one '
            . 'differ by the once-per-line configured amount');

        $this->assertNotNull($f->printed, 'premise: the coupon is recorded');

        $this->assertSame(self::CONFIGURED, (float) $f->printed->coupon_discount_number,
            'the configured per-item value is in the column that holds configured values');

        $this->assertSame(self::RECORDED, (float) $f->printed->coupon_discount_amount,
            'and `apply_coupon()` puts its own figure in the money column — which since the amount '
            . 'ruling is the charge\'s figure, not 14.00 of per-unit reading');

        $this->assertSame(self::RECORDED, (float) $f->order->coupon_price,
            '`orders.coupon_price` states it too, and did so before this work');

        $this->assertSame(self::RECORDED, (float) $f->printed->applied_discount_amount,
            'AND THE EXCEPTION TO ITS OWN DEFINITION IS CLOSED ON THIS PATH: the order\'s total is '
            . self::RECORDED . ' lower and the column says ' . self::RECORDED . '. It read 14.00 '
            . 'against a real 7.00 until the 2026-12-06 amount ruling made the preview stop '
            . 'multiplying by the line quantity. A reading of 14.00 is that defect back; it would '
            . 'be too HIGH, which is `min()`-consumed and therefore still could not raise a refund '
            . 'ceiling — but it would mean the two sites had diverged again.');

        $this->assertSame(self::MERCHANDISE, round((float) $f->order->product_price, 2),
            'and what is left of `GAP-1401`\'s "merchandise worth more than the goods in the '
            . 'basket" on this second path is the 0.64 the charge allocated to the TAX while the '
            . 'back-derivation adds the whole coupon column into merchandise — 14.00 of residue '
            . 'before either ruling, 7.64 after the first, 0.64 now. Owner decision `P4-F120` is '
            . 'against re-basing these columns to remove it. product_price '
            . $f->order->product_price);

        /*
         * AND THE ROW NOW RECONCILES, WHICH IT DID NOT BEFORE. Asked of the one authority rather
         * than re-derived here, per this phase's standing rule about second expressions of a figure.
         */
        $reconciliation = app(\App\Services\OrderTotalReconciler::class)->reconcile([
            'product_price' => (float) $f->order->product_price,
            'tax_price' => (float) $f->order->tax_price,
            'delivery_price' => (float) $f->order->delivery_price,
            'coupon_price' => (float) $f->order->coupon_price,
        ], (float) $f->order->final_price);

        $this->assertTrue($reconciliation['matches'],
            'the stored components no longer sum to the charge: '
            . ($reconciliation['reason'] ?? ''));

        $this->assertSame(self::TAX, round((float) $f->order->tax_price, 2),
            'premise for that reconciliation: the tax band is the measured one');

        $this->assertSame(self::CARRIAGE, round((float) $f->order->delivery_price, 2),
            'premise for that reconciliation: so is the carriage');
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
