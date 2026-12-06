<?php

namespace Tests\Feature\Commerce;

use App\Services\OrderTotalReconciler;
use App\Support\Commerce\AppliedCouponDiscount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SeedsTaxedCheckoutFixture;

/**
 * `P04-P2-03` / `P4-F120` — WHY `orders.coupon_price` CANNOT BE CORRECTED ON ITS OWN, MEASURED.
 * =================================================================================================
 *
 * `P4-F120` reads: *"`orders.coupon_price` records the coupon's headline amount, not the discount
 * actually given"*, and `P04-P2-03` carries it as `OWNER DECISION REQUIRED` with *"No owner answer
 * exists yet"*. Two things about that are out of date, and the second is the interesting one.
 *
 * THE OWNER ANSWERED, ON 2026-12-04, and the answer is quoted verbatim in
 * `App\Support\Commerce\AppliedCouponDiscount`'s own docblock: *"Financial records and
 * payable-total reconciliation must use the actual applied monetary discount, not the coupon's
 * configured value (a 20%-off coupon on a 50-unit order is a 10-unit discount, and a fixed-amount
 * coupon larger than the subtotal is capped). Preserve historical rows and backward-compatible API
 * semantics — do not silently rewrite historical order values."* It is implemented as a **cap**:
 * `order_coupon_details.applied_discount_amount` carries the money, `user_coupons.amount` carries
 * the money, and `AppliedCouponDiscount::capFor()` is what the refund arithmetic reads. So the
 * records the ruling names are already on the applied figure.
 *
 * `orders.coupon_price` IS NOT, AND `CodAppliedCouponDiscountCoverageTest` PINS THAT — *"MEASURED,
 * NOT WANTED: `orders.coupon_price` records the configured RATE on this path"*, with the reason
 * given as *"other readers depend on it"*. **That reason is true and it was never measured. This
 * file measures it**, because "other readers depend on it" is the kind of sentence that reads like
 * caution and gets overruled by the next person who finds the column wrong.
 *
 * -------------------------------------------------------------------------------------------------
 * THE MEASUREMENT: THE COMPONENTS ARE WRONG IN A WAY THAT CANCELS
 * -------------------------------------------------------------------------------------------------
 *
 * On a 2 x 100.00 basket at 10% tax with 25.00 carriage and a 10% coupon, the charge is right —
 * 245.00 without the coupon, 223.00 with it, i.e. the 22.00 a 10% coupon takes off a 220.00 base.
 * What is recorded is:
 *
 *     product_price  190.00     (200.00 less 10.00 of the discount)
 *     tax_price       18.00     (20.00 less 2.00 of it)
 *     delivery_price  25.00
 *     coupon_price    10.00     (the RATE — and the remaining 10.00 of the discount)
 *     final_price    223.00
 *
 * **190 + 18 + 25 - 10 = 223.** The row reconciles. The whole 22.00 IS reflected; it is just
 * distributed across three columns instead of named in one, and `coupon_price` happens to hold the
 * part that makes the sum come out. So writing the applied 22.00 into `coupon_price` and leaving
 * the other columns alone gives **190 + 18 + 25 - 22 = 211.00 against a charged 223.00**: a row
 * that no longer reconciles, i.e. the F120 "fix" would create the F120 symptom.
 *
 * THAT IS THE FINDING AND IT IS WHY THIS IS NOT A ONE-LINE CHANGE. Correcting `coupon_price` means
 * deciding where the other 12.00 is recorded — whether `product_price` is the gross subtotal or the
 * net one, and whether `tax_price` is the tax charged or the tax before the coupon. Those are
 * three money columns a merchant's reporting reads and Phase 05 revenue reporting will read, and
 * the 2026-12-04 ruling's own second half — *"preserve backward-compatible API semantics"* — is
 * against moving them silently: `orders.product_price` goes out on `/vieworder` to the shipped
 * Flutter admin app. So the residual is a **component-recording decision**, not the arithmetic bug
 * the finding's wording suggests, and it is recorded as such rather than guessed at here.
 *
 * WHAT THIS FILE THEREFORE DOES. It asserts the row reconciles AS RECORDED, states the alternative
 * arithmetic as a figure so nobody has to re-derive it, and asserts the applied figure IS available
 * (so the decision is a recording question and not a missing-data question). A later change that
 * corrects `coupon_price` turns the first case red with a message naming the other two columns —
 * which is the whole point of writing it down.
 *
 * NOTHING HERE RECOMPUTES MONEY. `OrderTotalReconciler` is asked, `AppliedCouponDiscount` is asked,
 * and the cart's own figure is read from the order it wrote. The one arithmetic expression in this
 * file is the counterfactual, which is deliberately NOT a second definition of anything: it is the
 * sum this row would produce under a change that has not been made.
 */
class CouponedOrderRecordReconcilesTest extends SecurityTestCase
{
    use RefreshDatabase;
    use SeedsTaxedCheckoutFixture;

    /** The coupon's configured rate: 10%. */
    private const RATE = 10.0;

    /** 2 x 100.00 at 10% tax = a 220.00 coupon base, so a 10% coupon takes 22.00 off. */
    private const MONEY = 22.0;

    private const CHARGED_WITHOUT_COUPON = 245.0;
    private const CHARGED_WITH_COUPON = 223.0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedTaxedCheckout(100.00, 2, 10.0, 25.00, [
            'price_type' => 'exclusive', 'shop_price' => 'exclusive',
        ]);
        $this->primeTaxedCheckout();
    }

    /** @return object{order: object, printed: ?object} */
    private function codCheckoutWithACoupon(): object
    {
        DB::table('coupons')->insert([
            'coupon_name' => 'Record Percent', 'coupon_code' => 'RECPCT', 'coupon_type' => 'percentage',
            'discount_amount' => self::RATE, 'coupon_limit' => 0, 'status' => 1,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'minimum_spend' => null, 'maximum_spend' => null,
            'store_id' => $this->ssStore->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\Coupon)->flushCache();

        $this->postTaxedCheckout('cod', ['coupon_code' => 'RECPCT']);

        /* RAW. `Order` is `Cachable`, so an Eloquent read here can serve a pre-write row. */
        $order = DB::table('orders')->where('store_id', $this->ssStore->id)
            ->orderByDesc('id')->first();

        $this->assertNotNull($order,
            'premise: the cash-on-delivery checkout wrote no order at all, so nothing below is '
            . 'about a recorded coupon');

        return (object) [
            'order' => $order,
            'printed' => DB::table('order_coupon_details')->where('order_id', $order->id)->first(),
        ];
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    public function test_premise_the_same_basket_without_a_coupon_is_charged_the_declared_baseline(): void
    {
        $this->postTaxedCheckout('cod');

        $order = DB::table('orders')->where('store_id', $this->ssStore->id)
            ->orderByDesc('id')->first();

        $this->assertNotNull($order, 'premise: the cash-on-delivery checkout wrote an order');

        $this->assertSame(self::CHARGED_WITHOUT_COUPON, (float) $order->final_price,
            'the no-coupon baseline for this fixture moved, so the ' . self::MONEY . ' drop every '
            . 'figure below rests on is no longer this basket\'s arithmetic. Re-measure before '
            . 'believing anything else in this file. Two checkouts cannot be driven in one case: '
            . 'the first consumes the cart.');
    }

    // =============================================================================================
    //  THE MEASUREMENT
    // =============================================================================================

    public function test_the_coupon_row_reconciles_as_recorded_and_would_not_if_the_column_were_corrected(): void
    {
        $f = $this->codCheckoutWithACoupon();
        $row = $f->order;

        $this->assertSame(self::CHARGED_WITH_COUPON, (float) $row->final_price,
            'premise: the charge is right — ' . self::CHARGED_WITHOUT_COUPON . ' without the '
            . 'coupon and ' . self::CHARGED_WITH_COUPON . ' with it, i.e. ' . self::MONEY
            . ' really taken off. The record is what this file is about; the charge is not wrong.');

        $this->assertSame(self::RATE, (float) $row->coupon_price,
            '`orders.coupon_price` no longer records the configured rate. If that is deliberate, '
            . 'this case is the one that has to change — and read the next assertion first, '
            . 'because the row only reconciles while this column holds the part of the discount '
            . 'that is not already inside product_price and tax_price.');

        $reconciler = new OrderTotalReconciler();

        $asRecorded = $reconciler->reconcile([
            'product_price' => $row->product_price,
            'tax_price' => $row->tax_price,
            'delivery_price' => $row->delivery_price,
            'coupon_price' => $row->coupon_price,
        ], $row->final_price);

        $this->assertTrue($asRecorded['matches'], sprintf(
            'THE COUPONED ROW DOES NOT RECONCILE AS RECORDED: product %s + tax %s + delivery %s '
            . '- coupon %s against a charged %s. The 2026-12-04 ruling requires payable-total '
            . 'reconciliation to hold, and `P04-P8-02`\'s acceptance clause is this reconciliation.',
            $row->product_price, $row->tax_price, $row->delivery_price,
            $row->coupon_price, $row->final_price
        ));

        /*
         * THE COUNTERFACTUAL, STATED AS A FIGURE SO NOBODY HAS TO RE-DERIVE IT. Not a second
         * definition of the total -- it is the sum this row WOULD produce under the change `P4-F120`
         * reads as a one-liner, and the reconciler is still the thing asked.
         */
        $ifCorrected = $reconciler->reconcile([
            'product_price' => $row->product_price,
            'tax_price' => $row->tax_price,
            'delivery_price' => $row->delivery_price,
            'coupon_price' => self::MONEY,
        ], $row->final_price);

        $this->assertFalse($ifCorrected['matches'],
            'WRITING THE APPLIED ' . self::MONEY . ' INTO `coupon_price` AND LEAVING THE OTHER '
            . 'COLUMNS ALONE NOW RECONCILES, which means the component recording has changed since '
            . 'this was measured. If `product_price` has become the GROSS subtotal and `tax_price` '
            . 'the pre-coupon tax, then `P4-F120`\'s residual is closable and this file should say '
            . 'so. Until then the two readings cannot both be right: '
            . 'product_price ' . self::CHARGED_WITHOUT_COUPON . '-basket arithmetic puts '
            . (self::MONEY - self::RATE) . ' of the discount inside product_price and tax_price.');
    }

    public function test_the_discount_the_order_really_lost_is_recorded_somewhere(): void
    {
        $f = $this->codCheckoutWithACoupon();

        $this->assertNotNull($f->printed,
            'premise: the redemption detail row exists, or there is nowhere for the applied figure '
            . 'to live');

        $cap = AppliedCouponDiscount::capFor(
            \App\Models\OrderCouponDetail::withoutGlobalScopes()->find($f->printed->id)
        );

        $this->assertSame(self::MONEY, $cap,
            'THE APPLIED DISCOUNT IS NOT RECORDED, so `P4-F120`\'s residual would be a '
            . 'missing-data problem rather than a recording decision. The 2026-12-04 ruling is '
            . 'implemented as a cap through `AppliedCouponDiscount::capFor()`, which is the reader '
            . 'the refund arithmetic goes through; if this is null or the rate, that implementation '
            . 'has regressed and the refund ceiling is reconstructed from a figure the shopper '
            . 'never received.');

        $redeemed = DB::table('user_coupons')->where('order_id', $f->order->id)->first();

        $this->assertNotNull($redeemed, 'premise: the redemption row exists');
        $this->assertSame(self::MONEY, (float) $redeemed->amount,
            'and `user_coupons.amount` records the money, which every coupon spend cap counts');
    }

    public function test_no_component_of_the_recorded_row_is_negative(): void
    {
        $f = $this->codCheckoutWithACoupon();
        $row = $f->order;

        foreach (['product_price', 'tax_price', 'delivery_price', 'coupon_price', 'final_price'] as $column) {
            $this->assertGreaterThanOrEqual(0.0, (float) $row->$column, sprintf(
                '`orders.%s` is negative on a coupon that is worth less than the basket. The '
                . 'distribution of a discount across these columns is the open question on this '
                . 'row; a negative component would make it a live defect instead.',
                $column
            ));
        }
    }
}
