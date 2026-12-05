<?php

namespace Tests\Feature\Commerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SeedsTaxedCheckoutFixture;

/**
 * `GAP-1401` — THE CASH-ON-DELIVERY CHECKOUT RECORDS NO APPLIED DISCOUNT, AND THAT IS MEASURED HERE
 * RATHER THAN ARGUED FROM THE BRANCH STRUCTURE.
 * =================================================================================================
 *
 * When `applied_discount_amount` was carried to the gateway writers (`P01-C2`, 2026-12-05), four of
 * the seventeen were left on the NULL path ON PURPOSE: `PaymentService::getProductStatus()` and
 * `NMIPayController` assign `$coupon_price` from `$requests_data['coupon_info']['coupon_discount_amount']`
 * on the branch where a `coupon_info` is already present, which is a figure a caller can post
 * (`GAP-413`), and a refund ceiling must not read one. `$ssAppliedCouponDiscount` is therefore
 * assigned only in the sibling `else`, beside that handler's own `apply_coupon()` call.
 *
 * AN INDEPENDENT REVIEW THEN POINTED OUT THE CONSEQUENCE THE CHANGE HAD NOT STATED: on the
 * canonical web checkout that sibling `else` is **unreachable**, because
 * `PaymentController::processOrder()` calls `processCoupon()` first and merges its `coupon_info`
 * into the request before `PaymentService::process()` ever runs. So the four writers do not merely
 * *sometimes* leave the column NULL — on the live route they **always** do, and cash on delivery is
 * the most ordinary web order there is.
 *
 * THIS FILE IS THE MEASUREMENT, in the direction the review called "probable", AND IT FOUND MORE
 * THAN THE REVIEW ASKED FOR. Measured on this tree, same fixture, through
 * `POST {slug}/process-order` with `payment_type=cod`:
 *
 *     no coupon      final_price 245.00   product_price 200.00   tax 20.00   coupon_price  0.00
 *     10% coupon     final_price 223.00   product_price 190.00   tax 18.00   coupon_price 10.00
 *                    order_coupon_details  number 10.00  amount 10.00  final_amount 0.00  applied NULL
 *                    user_coupons.amount   10.00
 *
 * **THE CHARGE IS CORRECT**: 245.00 - 223.00 = 22.00, the money a 10% coupon takes off a 220.00
 * base, and it gets there through the cart's own allocator (which also re-prices the tax, 18.00
 * rather than 20.00). That is worth stating as plainly as the defect, because the first draft of
 * this file asserted `coupon_price == 22.00` as a PREMISE and its failure read exactly like a
 * 12.00 overcharge on the most ordinary web order there is. It is not one.
 *
 * WHAT IS WRONG IS THE RECORD, FOUR TIMES OVER, ON AN ORDER THAT WAS CHARGED RIGHT: `coupon_price`
 * 10.00, `coupon_discount_amount` 10.00, `user_coupons.amount` 10.00 and `coupon_final_amount`
 * 0.00, against 22.00 actually taken off — and `applied_discount_amount` NULL, so
 * `AppliedCouponDiscount::capFor()` caps nothing here and `Order::order_detail()` falls back to
 * `coupon_discount_amount` for the money it prints. A merchant's order screen and the shipped
 * Flutter admin app are told this coupon gave 10.00.
 *
 * WHY IT IS PINNED RATHER THAN FIXED HERE. The figure cannot simply be read from the merged state:
 * that state is `$request->all()`, and on `PaymentController::whatsapp()`'s no-stored-state branch
 * it is the caller's own array with nothing merged over it — which is why `processCoupon()`
 * deliberately carries nothing out (see the note in that method). Establishing it on this path
 * means deriving it inside `PaymentService::getProductStatus()` from a server-priced figure, which
 * is its own slice of work on a money record. When that lands, THIS FILE GOES RED, and its failure
 * message says so.
 */
class CodAppliedCouponDiscountCoverageTest extends SecurityTestCase
{
    use RefreshDatabase;
    use SeedsTaxedCheckoutFixture;

    private const RATE = 10.0;

    /** 2 x 100.00 at 10% tax = a 220.00 coupon base, so a 10% coupon takes 22.00 off. */
    private const MONEY = 22.0;

    /** The same basket with no coupon, pinned so the drop below is a measurement and not a guess. */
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
            'coupon_name' => 'COD Percent', 'coupon_code' => 'CODPCT', 'coupon_type' => 'percentage',
            'discount_amount' => self::RATE, 'coupon_limit' => 0, 'status' => 1,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'minimum_spend' => null, 'maximum_spend' => null,
            'store_id' => $this->ssStore->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\Coupon)->flushCache();

        $this->postTaxedCheckout('cod', ['coupon_code' => 'CODPCT']);

        $order = DB::table('orders')->where('store_id', $this->ssStore->id)
            ->orderByDesc('id')->first();

        $this->assertNotNull($order,
            'premise: the cash-on-delivery checkout wrote no order at all, so nothing below is '
            . 'about the applied-discount column');

        return (object) [
            'order' => $order,
            'printed' => DB::table('order_coupon_details')->where('order_id', $order->id)->first(),
        ];
    }

    /**
     * THE BASELINE, IN ITS OWN CASE because each case gets a fresh database.
     *
     * The drop asserted below is `CHARGED_WITHOUT_COUPON - CHARGED_WITH_COUPON`, and a fixture
     * change that moved either figure would otherwise turn a real finding into a stale arithmetic
     * claim. Two checkouts cannot be driven inside one case: the first consumes the cart, and the
     * second then applies no coupon at all — measured, and it is how the first draft of this file
     * mis-read the charge.
     */
    public function test_premise_the_same_basket_without_a_coupon_is_charged_the_declared_baseline(): void
    {
        $this->postTaxedCheckout('cod');

        $order = DB::table('orders')->where('store_id', $this->ssStore->id)
            ->orderByDesc('id')->first();

        $this->assertNotNull($order, 'premise: the cash-on-delivery checkout wrote an order');

        $this->assertSame(self::CHARGED_WITHOUT_COUPON, (float) $order->final_price,
            'the no-coupon baseline for this fixture moved, so the 22.00 drop the next case '
            . 'measures is no longer this basket\'s arithmetic. Re-measure both figures before '
            . 'believing anything else in this file.');
    }

    /**
     * THE CHARGE IS RIGHT AND EVERY RECORD OF IT IS THE RATE. Both halves in one case, because
     * either on its own is misleading.
     */
    public function test_the_cod_charge_is_correct_while_every_record_of_it_states_the_rate(): void
    {
        $f = $this->codCheckoutWithACoupon();

        $this->assertSame(self::CHARGED_WITH_COUPON, (float) $f->order->final_price,
            'the charge itself must be right: ' . self::CHARGED_WITHOUT_COUPON . ' without the '
            . 'coupon and ' . self::CHARGED_WITH_COUPON . ' with it, i.e. ' . self::MONEY
            . ' really taken off, through the cart allocator rather than through `$coupon_price`');

        $this->assertNotNull($f->printed,
            'premise: and it must be recorded, or there is no row to carry the applied figure');

        $this->assertSame(self::RATE, (float) $f->order->coupon_price,
            'MEASURED, NOT WANTED: `orders.coupon_price` records the configured RATE on this path, '
            . 'against ' . self::MONEY . ' really taken off. `P4-F135` deliberately keeps the '
            . 'configured number in this column and other readers depend on it, so correcting it '
            . 'is not this file\'s business — it is pinned so a change to it is deliberate.');

        $this->assertSame(self::RATE, (float) $f->printed->coupon_discount_amount,
            'and so does `order_coupon_details.coupon_discount_amount`, which `Metric::MONEY_COLUMNS` '
            . 'sums as money');

        $this->assertSame(0.0, (float) $f->printed->coupon_final_amount,
            'and the total the coupon left to pay is not recorded at all on this path');

        $redeemed = DB::table('user_coupons')->where('order_id', $f->order->id)->first();

        $this->assertNotNull($redeemed, 'premise: the redemption row exists');

        $this->assertSame(self::RATE, (float) $redeemed->amount,
            'and the redemption records the rate too, which under-counts every spend cap built on '
            . 'that table by the difference between a rate and the money it came to');
    }

    public function test_the_cod_checkout_records_no_applied_discount_and_that_is_the_open_defect(): void
    {
        $f = $this->codCheckoutWithACoupon();

        $this->assertNull($f->printed->applied_discount_amount,
            'THIS CASE GOING RED IS GOOD NEWS: the cash-on-delivery writer now establishes the '
            . 'applied discount, so delete this case and move the assertion into the positive '
            . 'file. Check first that the figure is SERVER-derived -- `PaymentService` assigns its '
            . '`$coupon_price` from `$requests_data[\'coupon_info\']` on the live branch, and a '
            . 'caller-supplied figure in this column lowers a cap, which RAISES a refund '
            . 'entitlement ceiling.');

        $this->assertNull(
            \App\Support\Commerce\AppliedCouponDiscount::capFor(
                \App\Models\OrderCouponDetail::find($f->printed->id)
            ),
            'and the reader must agree that nothing is established, which is what leaves this '
            . 'order\'s refund arithmetic exactly as it was'
        );
    }

    /**
     * AND THE CONSEQUENCE A PERSON SEES: the money printed on a cod order is still the RATE.
     *
     * This is the same defect `PercentageCouponPrintedFigureTest` closed for the gateway returns,
     * still live on this path because the fallback in `Order::order_detail()` is
     * `coupon_discount_amount` — which on the web writers holds `apply_coupon()`'s configured
     * number. 10.00 is printed as the money for a coupon that took 22.00 off.
     */
    public function test_the_printed_money_on_a_cod_order_is_still_the_rate(): void
    {
        $f = $this->codCheckoutWithACoupon();

        $info = \App\Models\Order::order_detail($f->order->id)['coupon_info'] ?? null;

        $this->assertNotNull($info, 'premise: the order detail payload carries the coupon');

        $this->assertSame(SetNumber(self::RATE), $info['discount_amount'],
            'if this is no longer the rate, the cod path has been fixed and this file is stale: '
            . 'the two cases above it say where the fix has to be, and the positive assertion '
            . 'belongs beside the gateway ones'
        );

        $this->assertStringContainsString('-' . $f->printed->coupon_discount_number . '%',
            (string) $info['discount_string'],
            'the percentage half is already correct here, because it comes from the column that '
            . 'holds the rate rather than from the one that holds the money');
    }
}
