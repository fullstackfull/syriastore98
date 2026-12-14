<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\OrderCouponDetail;
use App\Models\Product;
use App\Support\Commerce\ProratedReturnDiscount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * `GAP-261` / `P04-P6-04` (FIN) -- THE RESIDUAL IS CLOSED: AN APPLIED DISCOUNT IS PRORATED ACROSS
 * THE LINES A RETURN GIVES BACK, AND `orders.final_price` CANNOT END NEGATIVE.
 * =================================================================================================
 *
 * OWNER DECISION, 2026-12-14, which settles the pricing question the register row was left open
 * for: *"Refunds and returns must never produce negative payable totals. Prorate actual applied
 * discounts fairly across returned items. Preserve legacy API compatibility and historical
 * records."*
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIXTURE IS THE MEASURED ONE, TO THE CENT
 * -------------------------------------------------------------------------------------------------
 * `GAP-261`'s residual and `P04-P6-04` both recorded the same delivered two-line cod order, and
 * `ReturnedTotalCouponResidualTest` and `ZeroValueReturnCouponTest` each reproduced it on the real
 * migrated schema: 90.00 + 40.00 of goods, `orders.coupon_price` 100.00, so `orders.final_price`
 * is 30.00, and an `order_coupon_details` row whose CONFIGURED `coupon_discount_number` is 0.00.
 *
 *     BEFORE (both pins, reproduced on the real schema)        AFTER (this file)
 *     return the 90.00 line    final_price  -60.00             final_price   9.23
 *     return the 40.00 line    final_price -100.00             final_price   0.00
 *
 * THE FIXTURE IS KEPT IDENTICAL ON PURPOSE -- same two line values, same recorded coupon, same
 * configured 0.00, same door, same order of calls -- so that these figures are a measurement of the
 * fix on the path the defect was measured on, and not of a kinder scenario. What is ADDED is the
 * one column the owner's decision names: `order_coupon_details.applied_discount_amount`, recording
 * the 100.00 the order's own figures say it lost (130.00 of goods, no tax, no carriage, 30.00
 * charged). That column is the server-derived applied figure
 * (`App\Support\Commerce\AppliedCouponDiscount`), it is absent from `$fillable` and from every
 * `forceFill()` in `app/`, and no request can reach it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY 9.23 AND 0.00 ARE THE FAIR FIGURES, CHECKABLE WITHOUT RUNNING ANYTHING
 * -------------------------------------------------------------------------------------------------
 * The shopper paid 30.00 for 130.00 of goods, so each line bore its share of the 100.00:
 *
 *     the 90.00 line cost   90.00 - 100.00 x  90/130 =  90.00 - 69.23 = 20.77
 *     the 40.00 line cost   40.00 - 100.00 x  40/130 =  40.00 - 30.77 =  9.23
 *                                                                       -----
 *                                                                       30.00
 *
 * Returning the first leaves the second's 9.23 owed; returning both leaves nothing. A clamp at zero
 * would have answered 0.00 for the first return as well, which is 9.23 of the shopper's money
 * credited for goods they still have -- and is why the register row rules flooring out in its own
 * words: *"flooring hides it"*.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS LEFT, STATED RATHER THAN HIDDEN
 * -------------------------------------------------------------------------------------------------
 * A row that establishes NO applied figure keeps today's arithmetic to the cent (the owner's
 * "preserve historical records"), so the same fixture with `applied_discount_amount` NULL still
 * computes a negative payable total -- and is REFUSED by the invariant instead of writing one, with
 * the whole workflow rolled back. That is this file's second half, driven with a positive control
 * so the refusal cannot be read as some earlier gate, and it is a disclosed consequence rather than
 * a repair: there is nothing to prorate when nobody recorded what was applied, and deriving a
 * figure from the order's other money columns would be a second coupon arithmetic, which `P4-F120`
 * refused.
 *
 * @see \App\Support\Commerce\ProratedReturnDiscount
 * @see \App\Support\Orders\NegativePayableTotal
 * @see \App\Models\Order::product_return()
 */
class ProratedReturnDiscountTest extends TestCase
{
    use RefreshDatabase;

    private const STORE = 7262;
    private const LINE_A = 90.00;
    private const LINE_B = 40.00;
    private const PRODUCT_A = 2011;
    private const PRODUCT_B = 2012;

    /** `orders.coupon_price`, the recorded coupon the detail row's configured number disagrees with. */
    private const RECORDED_COUPON = 100.00;

    /** 90 + 40 - 100. */
    private const ORDER_TOTAL = 30.00;

    /** The invariant's own sentence. A refusal is asserted on its REASON, never on a status. */
    private const INVARIANT_REFUSAL = 'This return cannot be completed because the order\'s recorded amounts do not add up.';

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    /**
     * The column the owner's decision names is in the migrated schema, without which every case
     * below measures a coupon row that is not carrying an applied figure at all.
     */
    public function test_premise_the_applied_discount_column_is_in_the_migrated_schema(): void
    {
        $this->assertTrue(
            Schema::hasColumn('order_coupon_details', 'applied_discount_amount'),
            'order_coupon_details.applied_discount_amount is missing, so the proration has no '
            . 'basis to read and every figure below is the historical arithmetic instead.'
        );
    }

    /**
     * THE FIXTURE IS THE MEASURED ORDER. 90.00 + 40.00 of goods, a recorded coupon of 100.00 and a
     * stored total of 30.00, which is the state a real discounted order is in -- and the detail
     * row's CONFIGURED number is 0.00, which is the disagreement the defect rests on.
     *
     * Without this the figures below could be the right answer to a different question.
     */
    public function test_premise_the_fixture_reproduces_the_measured_order(): void
    {
        $order = $this->measuredOrder(applied: self::RECORDED_COUPON);

        $row = DB::table('orders')->where('id', $order->id)->first();

        $this->assertSame(self::ORDER_TOTAL, round((float) $row->final_price, 2), 'the stored total');
        $this->assertSame(0.0, round((float) $row->return_price, 2), 'nothing returned yet');
        $this->assertSame(self::RECORDED_COUPON, round((float) $row->coupon_price, 2), 'the recorded coupon');
        $this->assertSame(1, (int) $row->delivered_status, 'the door refuses anything else');

        $lines = json_decode((string) $row->product_json, true);
        $this->assertSame(
            [self::LINE_A, self::LINE_B],
            [round((float) $lines[0]['final_price'], 2), round((float) $lines[1]['final_price'], 2)],
            'the line figures are GROSS, which is what makes the gross-minus-net subtraction overshoot'
        );

        $detail = DB::table('order_coupon_details')->where('order_id', $order->id)->first();
        $this->assertSame(0.0, round((float) $detail->coupon_discount_number, 2),
            'premise: the CONFIGURED number is 0.00. If this is not 0.00 the old arithmetic never '
            . 'produced -60.00 and this file is not measuring the defect.');
        $this->assertSame(self::RECORDED_COUPON, round((float) $detail->applied_discount_amount, 2),
            'premise: the server-derived applied figure is recorded, which is what the owner '
            . 'decision makes the basis');
    }

    // =============================================================================================
    //  THE FIX
    // =============================================================================================

    /**
     * A PARTIAL RETURN CREDITS THE LINE'S OWN SHARE, NOT ITS GROSS VALUE. `-60.00` BECOMES `9.23`.
     *
     * This is the half the register's note did not state: the harm does not wait for the order to
     * be fully returned, and a single line already drove the amount owed below zero.
     */
    public function test_a_partial_return_credits_the_prorated_share_instead_of_the_gross_line(): void
    {
        $order = $this->measuredOrder(applied: self::RECORDED_COUPON);

        $result = Order::product_return([
            'order_id' => $order->id, 'product_id' => self::PRODUCT_A, 'variant_id' => 0,
        ]);

        $this->assertSame('success', $result['status'] ?? null,
            'premise: the return was accepted: ' . ($result['message'] ?? ''));

        $this->assertSame([9.23, 20.77], $this->money($order->id),
            'the 90.00 line cost the shopper 90.00 - 100.00 x 90/130 = 20.77, so 9.23 is still '
            . 'owed for the 40.00 line they kept. Before this change the same fixture, the same '
            . 'door and the same single call wrote final_price -60.00 with return_price 90.00 -- '
            . 'the gross line value taken off a total already net of the coupon. On a cod order '
            . 'that figure is the cash a driver collects at the door.');
    }

    /**
     * AND RETURNING EVERY LINE LEAVES NOTHING OWED. `-100.00` BECOMES `0.00`.
     *
     * This case also exercises the part that cannot be seen in one call: the SECOND return rebuilds
     * its base from the stored total plus what the FIRST took off, so it only lands on 30.00 if
     * `returnedAmountOf()` prorates identically. The two copies of the formula have drifted before.
     */
    public function test_returning_every_line_leaves_nothing_owed(): void
    {
        $order = $this->measuredOrder(applied: self::RECORDED_COUPON);

        foreach ([self::PRODUCT_A, self::PRODUCT_B] as $productId) {
            $result = Order::product_return([
                'order_id' => $order->id, 'product_id' => $productId, 'variant_id' => 0,
            ]);

            $this->assertSame('success', $result['status'] ?? null,
                'premise: product ' . $productId . ' was accepted: ' . ($result['message'] ?? ''));
        }

        $this->assertSame([0.0, 30.00], $this->money($order->id),
            'the shopper paid 30.00 and got all of it back, so nothing is owed and the recorded '
            . 'returned total is the 30.00 that was actually charged -- not the 130.00 of gross '
            . 'line value. Before this change the same two calls wrote final_price -100.00 with '
            . 'return_price 130.00, the figure GAP-261 recorded.');
    }

    /**
     * THE INVARIANT IS NEVER REACHED ON THE PRORATED PATH, which is what makes it an invariant
     * rather than a clamp. Driven over every ORDER of the two returns, because the base
     * reconstruction differs between them.
     */
    #[DataProvider('returnOrders')]
    public function test_the_non_negativity_invariant_is_unreachable_when_the_applied_figure_is_recorded(array $sequence): void
    {
        $order = $this->measuredOrder(applied: self::RECORDED_COUPON);

        Log::spy();

        foreach ($sequence as $productId) {
            $result = Order::product_return([
                'order_id' => $order->id, 'product_id' => $productId, 'variant_id' => 0,
            ]);

            $this->assertSame('success', $result['status'] ?? null,
                'the invariant refused a prorated return (' . ($result['message'] ?? '') . '). '
                . 'Correct proration cannot produce a negative payable total, so reaching it means '
                . 'the arithmetic is wrong and not that the guard is working.');

            [$total] = $this->money($order->id);
            $this->assertGreaterThanOrEqual(0.0, $total,
                'the amount owed went negative after returning product ' . $productId);
        }

        Log::shouldNotHaveReceived('error');
    }

    /** @return iterable<string, array{0: array<int,int>}> */
    public static function returnOrders(): iterable
    {
        yield 'the 90.00 line first' => [[self::PRODUCT_A, self::PRODUCT_B]];
        yield 'the 40.00 line first' => [[self::PRODUCT_B, self::PRODUCT_A]];
    }

    /**
     * BOTH COPIES OF THE FORMULA TAKE THE PRORATION, measured against the figure the live door
     * actually wrote rather than by comparing two source fragments.
     *
     * `returnedAmountOf()` reconstructs what earlier returns took off; `performProductReturn()`
     * writes the money. A rule in one and not the other makes the base disagree with what was
     * written, which is `P4-F082`'s compounding defect arriving by another route.
     */
    public function test_the_proration_is_in_both_copies_of_the_formula(): void
    {
        $order = $this->measuredOrder(applied: self::RECORDED_COUPON);

        Order::product_return([
            'order_id' => $order->id, 'product_id' => self::PRODUCT_A, 'variant_id' => 0,
        ]);

        [, $written] = $this->money($order->id);

        $helper = new ReflectionMethod(Order::class, 'returnedAmountOf');
        $helper->setAccessible(true);

        $lines = json_decode(
            (string) DB::table('orders')->where('id', $order->id)->value('product_json'),
            true
        );

        $reconstructed = round((float) $helper->invoke(
            null,
            [$lines[0]],
            $order->id,
            $lines
        ), 2);

        $this->assertSame($written, $reconstructed,
            'the reconstruction answers ' . $reconstructed . ' for the line the live writer '
            . 'recorded as ' . $written . '. The next return adds this figure to the stored total '
            . 'to rebuild the original, so a disagreement lands the second return on the wrong '
            . 'total.');

        $this->assertSame(
            self::ORDER_TOTAL,
            round(Order::originalRecordedTotalFor(
                Order::withoutGlobalScopes()->findOrFail($order->id)
            ), 2),
            'and the refund ceiling\'s reconstruction of the ORIGINAL total must still be the '
            . '30.00 that was charged, which is the same expression with the same denominator.'
        );
    }

    // =============================================================================================
    //  THE INVARIANT, FOR THE ROWS THAT RECORD NO APPLIED FIGURE
    // =============================================================================================

    /**
     * A ROW THAT ESTABLISHES NO APPLIED FIGURE IS REFUSED, NOT WRITTEN NEGATIVE -- loudly, with the
     * order left exactly as it was.
     *
     * KEYED ON THE REASON. A 'error' status is also what a missing order, an undelivered order, an
     * unreadable `product_json` and a line that names nothing in the order all answer, so the
     * assertion is on the invariant's own sentence.
     */
    public function test_an_order_with_no_applied_figure_is_refused_rather_than_driven_negative(): void
    {
        $order = $this->measuredOrder(applied: null);

        Log::spy();

        $result = Order::product_return([
            'order_id' => $order->id, 'product_id' => self::PRODUCT_A, 'variant_id' => 0,
        ]);

        $this->assertSame('error', $result['status'] ?? null, 'the return was accepted');
        $this->assertSame(__(self::INVARIANT_REFUSAL), $result['message'] ?? null,
            'the refusal did not come from the non-negativity invariant. Another branch answering '
            . '"error" here would make this case pass while the negative total was still written '
            . 'by a path this test never reached.');

        $this->assertSame([self::ORDER_TOTAL, 0.0], $this->money($order->id),
            'the invariant refused and the money moved anyway. The throw unwinds '
            . 'product_return()\'s transaction precisely so that the order is left byte-for-byte '
            . 'as it was.');

        $lines = json_decode(
            (string) DB::table('orders')->where('id', $order->id)->value('product_json'),
            true
        );
        $this->assertSame(0, (int) ($lines[0]['return'] ?? 0),
            'the line was left flagged as returned by a refused call, which is the half-applied '
            . 'state the replay guard then refuses every retry of.');

        Log::shouldHaveReceived('error')
            ->with('Order return refused: it would leave a negative amount owed', \Mockery::any())
            ->once();
    }

    /**
     * THE POSITIVE CONTROL FOR THAT REFUSAL. The same store, the same products, the same two line
     * values and the same door succeed once the applied figure is recorded -- so the refusal above
     * is the invariant and not a plan gate, a missing row, an undelivered order or a line that
     * matches nothing.
     */
    public function test_control_the_same_fixture_is_returnable_once_the_applied_figure_is_recorded(): void
    {
        $order = $this->measuredOrder(applied: self::RECORDED_COUPON);

        $result = Order::product_return([
            'order_id' => $order->id, 'product_id' => self::PRODUCT_A, 'variant_id' => 0,
        ]);

        $this->assertSame('success', $result['status'] ?? null,
            'the control was refused too (' . ($result['message'] ?? '') . '), so the case above '
            . 'measures some other refusal and not the invariant.');
    }

    // =============================================================================================
    //  THE RULE ITSELF
    // =============================================================================================

    /**
     * THE DEDUCTION IS THE APPLIED FIGURE'S SHARE OF WHAT CAME BACK, bounded at both ends.
     *
     * @param  float  $returned  R
     * @param  float  $allLines  G
     */
    #[DataProvider('shares')]
    public function test_the_deduction_is_the_applied_figures_share(
        float $returned,
        float $allLines,
        float $applied,
        float $expected
    ): void {
        $detail = new OrderCouponDetail();
        $detail->forceFill(['applied_discount_amount' => $applied]);

        $this->assertSame(
            $expected,
            ProratedReturnDiscount::deductionFor($returned, $allLines, 999.00, $detail),
            sprintf('R %.2f of G %.2f under an applied %.2f', $returned, $allLines, $applied)
        );
    }

    /** @return iterable<string, array{0: float, 1: float, 2: float, 3: float}> */
    public static function shares(): iterable
    {
        yield 'the measured partial return' => [90.00, 130.00, 100.00, 69.23];
        yield 'the measured whole return' => [130.00, 130.00, 100.00, 100.00];
        yield 'half the basket' => [50.00, 100.00, 20.00, 10.00];
        yield 'nothing returned' => [0.00, 100.00, 20.00, 0.00];
        yield 'a worthless basket prorates nothing' => [0.00, 0.00, 20.00, 0.00];
        yield 'a discount larger than the goods is capped at them'
            => [100.00, 100.00, 500.00, 100.00];
        yield 'and capped before it is shared' => [50.00, 100.00, 500.00, 50.00];
        yield 'a recorded zero removes the deduction' => [90.00, 130.00, 0.00, 0.00];
    }

    /**
     * THE CREDITED AMOUNT CAN NEVER BE NEGATIVE, which is the property the invariant asserts and
     * the reason it is unreachable. Over the same grid, read as `R - deduction`.
     *
     * @param  float  $returned  R
     * @param  float  $allLines  G
     */
    #[DataProvider('shares')]
    public function test_the_credited_amount_is_never_negative_and_never_exceeds_what_came_back(
        float $returned,
        float $allLines,
        float $applied,
        float $expected
    ): void {
        $detail = new OrderCouponDetail();
        $detail->forceFill(['applied_discount_amount' => $applied]);

        $credited = $returned - ProratedReturnDiscount::deductionFor($returned, $allLines, 999.00, $detail);

        $this->assertGreaterThanOrEqual(0.0, $credited, 'the credited amount is negative');
        $this->assertLessThanOrEqual($returned, $credited, 'more was credited than came back');
    }

    /**
     * AND AN UNESTABLISHED FIGURE KEEPS TODAY'S DEDUCTION, to the cent -- the owner's "preserve
     * historical records" as a measurement rather than an intention. Every row written before
     * `2026_12_04_000100_add_applied_discount_amount_to_order_coupon_details` is this case.
     */
    public function test_a_row_with_no_applied_figure_keeps_todays_deduction(): void
    {
        $this->assertSame(7.00, ProratedReturnDiscount::deductionFor(90.00, 130.00, 7.00, null),
            'no detail row at all must leave the caller\'s own figure untouched');

        $detail = new OrderCouponDetail();
        $detail->forceFill(['applied_discount_amount' => null]);

        $this->assertSame(7.00, ProratedReturnDiscount::deductionFor(90.00, 130.00, 7.00, $detail),
            'NULL is "no writer established one", which is not the same answer as a recorded 0.00');

        $unreadable = new OrderCouponDetail();
        $unreadable->forceFill(['applied_discount_amount' => '7abc']);

        $this->assertSame(7.00, ProratedReturnDiscount::deductionFor(90.00, 130.00, 7.00, $unreadable),
            'an unreadable stored value reads as UNKNOWN, not as a basis invented from its digits'
        );
    }

    /** The denominator refuses an unreadable line value, as both summations in `Order` do. */
    public function test_the_denominator_reads_an_unreadable_line_as_nothing(): void
    {
        $this->assertSame(130.00, ProratedReturnDiscount::lineValueTotal([
            ['final_price' => 90.00],
            ['final_price' => '40.00'],
            ['final_price' => '300abc'],
            ['final_price' => null],
            [],
            'not an array',
        ]), 'GAP-1105: a cast would invent 300.00 out of "300abc" and shrink every other line\'s '
            . 'share of the discount.');
    }

    // =============================================================================================
    //  FIXTURE
    // =============================================================================================

    /** @return array{0: float, 1: float} final_price and return_price, from the raw table */
    private function money(int $orderId): array
    {
        $row = DB::table('orders')->where('id', $orderId)->first();

        return [round((float) $row->final_price, 2), round((float) $row->return_price, 2)];
    }

    /**
     * The measured order: 90.00 + 40.00 of gross goods, `orders.coupon_price` 100.00, stored total
     * 30.00, and a detail row whose CONFIGURED number is 0.00.
     *
     * `track_stock => 0` on both products, for the reason the two sibling files state: the restock
     * half of this door is covered elsewhere and a failure there would read as a money defect here.
     *
     * `forceFill()`, not `create()` -- `OrderCouponDetail::$fillable` omits both
     * `coupon_discount_number` and `applied_discount_amount`, so `create()` would silently drop the
     * entire fixture.
     */
    private function measuredOrder(?float $applied): Order
    {
        foreach ([self::PRODUCT_A => self::LINE_A, self::PRODUCT_B => self::LINE_B] as $id => $price) {
            (new Product())->forceFill([
                'id' => $id, 'name' => 'Line ' . $id, 'track_stock' => 0,
                'stock_order_status' => 'not_allow', 'price' => $price, 'product_stock' => 0,
                'variant_product' => 0, 'store_id' => self::STORE, 'created_by' => 1,
            ])->save();
        }

        $lines = [
            ['product_id' => self::PRODUCT_A, 'variant_id' => 0, 'qty' => 1, 'final_price' => self::LINE_A, 'return' => 0, 'store_id' => self::STORE],
            ['product_id' => self::PRODUCT_B, 'variant_id' => 0, 'qty' => 1, 'final_price' => self::LINE_B, 'return' => 0, 'store_id' => self::STORE],
        ];

        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'GAP261-PRORATED-' . uniqid(),
            'customer_id' => 1, 'store_id' => self::STORE,
            'product_json' => json_encode($lines),
            'product_price' => self::LINE_A + self::LINE_B,
            'tax_price' => 0, 'delivery_price' => 0,
            'coupon_price' => self::RECORDED_COUPON,
            'final_price' => self::ORDER_TOTAL, 'return_price' => 0,
            'payment_type' => 'cod', 'payment_status' => 'Unpaid',
            'delivered_status' => 1, 'return_status' => 0,
        ])->save();

        (new OrderCouponDetail())->forceFill([
            'order_id' => $order->id, 'product_order_id' => $order->product_order_id,
            'coupon_id' => 1, 'coupon_name' => 'c', 'coupon_code' => 'C',
            'coupon_discount_type' => 'flat',
            'coupon_discount_number' => 0.00,
            'coupon_discount_amount' => 0.00,
            'applied_discount_amount' => $applied,
            'coupon_final_amount' => self::ORDER_TOTAL,
        ])->save();

        return $order;
    }
}
