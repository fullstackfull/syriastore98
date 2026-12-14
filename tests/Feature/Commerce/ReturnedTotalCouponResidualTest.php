<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\OrderCouponDetail;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GAP-261's RESIDUAL, MEASURED ON THE REAL SCHEMA. `orders.final_price` CAN STILL END NEGATIVE.
 * =================================================================================================
 *
 * WHAT THIS FILE IS, AND IT IS NOT A CLAIM THAT THE BEHAVIOUR IS CORRECT.
 *
 * GAP-261's headline -- *"a zero-value returned line plus a flat coupon RAISES the order total"* --
 * is CLOSED. The clamp `max(0.0, $return_price - $coupon_price)` is applied at BOTH copies of the
 * formula (`Order.php:1659` in the live summation and `:1168` in `returnedAmountOf()`), and
 * `SecondReturnTotalTest` covers it. Verified before this file was written, by reading both sites
 * and running that suite: 16 green.
 *
 * The same register row then records a RESIDUAL with a DIFFERENT cause, as *"Reported, not
 * repaired"*: when `orders.coupon_price` exceeds what the detail row's `coupon_discount_number`
 * takes off the returned total, the subtraction still overshoots and `orders.final_price` ends
 * NEGATIVE. `Order::product_return()`'s own comment at `:1650-1658` carries that account.
 *
 * NOTHING IN THE SUITE COVERED IT, AND THE REGISTER'S FIGURE CAME FROM A SCHEMA THAT IS NOT THE
 * PRODUCT'S. `SecondReturnTotalTest` builds its own tables in `createSchema()` and drops them in
 * `tearDown()`, and that hand-rolled `orders` carries an `order_status` column **no migration
 * creates** -- measured: the same fixture against the migrated schema dies with *"table orders has
 * no column named order_status"*. So the recorded figure was taken against a shape the product does
 * not have. This file re-measures it under `RefreshDatabase`, on the real migrations, and it
 * reproduces TO THE CENT.
 *
 * -------------------------------------------------------------------------------------------------
 * THE MEASUREMENT
 * -------------------------------------------------------------------------------------------------
 *
 * A delivered two-line cod order: 90.00 + 40.00 of goods, `orders.coupon_price` 100.00, so
 * `orders.final_price` is 30.00. The `order_coupon_details` row's `coupon_discount_number` is
 * 0.00 -- the recorded-versus-configured disagreement P4-F134/F135 left open, where
 * `orders.coupon_price` holds one number and the child row holds another.
 *
 *     start                final_price   30.00   return_price     0.00
 *     return line 201      final_price  -60.00   return_price    90.00
 *     return line 202      final_price -100.00   return_price   130.00
 *
 * AND IT IS ALREADY NEGATIVE AFTER THE FIRST LINE, which the register's note does not say: the
 * harm does not wait for the order to be fully returned. On a cod order `final_price` is the cash
 * a driver collects at the door, so a negative figure is not cosmetic.
 *
 * WHY THE CLAMP DOES NOT CATCH IT, confirmed rather than assumed: the clamp floors a NEGATIVE
 * RETURNED TOTAL, and here the returned total is positive (130.00, because the detail row
 * contributes 0.00 of coupon). What overshoots is the SUBTRACTION, because the line figures in
 * `product_json` are gross while `orders.final_price` is already net of a coupon no line records.
 *
 * -------------------------------------------------------------------------------------------------
 * CLOSED 2026-12-14 BY AN OWNER DECISION, AND THIS FILE IS THE INVERTED PIN
 * -------------------------------------------------------------------------------------------------
 *
 * This section read *"WHY THIS FILE DOES NOT FIX IT"* and gave the reason as an OPEN owner
 * decision: *"Resolving it means deciding how a flat coupon apportions across the lines of a partly
 * returned order, which is a pricing rule."* **That decision has been taken** (2026-12-14):
 * *"Refunds and returns must never produce negative payable totals. Prorate actual applied
 * discounts fairly across returned items. Preserve legacy API compatibility and historical
 * records."* So the measurement below is inverted rather than deleted, exactly as the case's own
 * message required -- the figures are kept in this docblock because they are the input to that
 * decision and the before-and-after of the change that answered it.
 *
 * FLOORING IS STILL NOT THE FIX, and the register row says so in its own words -- *"flooring
 * `final_price` here would hide it rather than fix it"*. `App\Support\Commerce\ProratedReturnDiscount`
 * apportions the order's APPLIED discount across the lines by value, so the arithmetic cannot go
 * negative in the first place; `ProratedReturnDiscountTest` drives this exact fixture with the
 * applied figure recorded and lands on 9.23 after the first line and 0.00 after both.
 *
 * WHAT THIS FILE NOW MEASURES IS THE OTHER HALF: the fixture's `order_coupon_details` row records
 * NO applied figure (`applied_discount_amount` NULL), which is every row written before
 * `2026_12_04_000100_add_applied_discount_amount_to_order_coupon_details` and is the owner's
 * "preserve historical records" arm. There is nothing to prorate, so the non-negativity rule
 * governs on its own and `Order::product_return()` REFUSES -- loudly, with the whole workflow
 * rolled back and the order left exactly as it was -- instead of writing -60.00 into the cash a
 * driver collects. That is a disclosed consequence of the decision, not a repair of the
 * disagreement, which still needs a production read.
 *
 * @see \App\Support\Commerce\ProratedReturnDiscount
 * @see \App\Support\Orders\NegativePayableTotal
 * @see \App\Models\Order::product_return()
 */
class ReturnedTotalCouponResidualTest extends TestCase
{
    use RefreshDatabase;

    private const STORE = 7261;
    private const LINE_A = 90.00;
    private const LINE_B = 40.00;

    /** `orders.coupon_price`, the RECORDED coupon -- which the detail row does not agree with. */
    private const RECORDED_COUPON = 100.00;

    /** 90 + 40 - 100. */
    private const ORDER_TOTAL = 30.00;

    /**
     * A delivered two-line order whose recorded coupon and configured coupon disagree.
     *
     * `track_stock => 0` on both products, for `SecondReturnTotalTest`'s own stated reason: the
     * restock half of this method is covered elsewhere, and pulling the stock service in here
     * would make a failure there read as a money defect.
     *
     * `$configuredCoupon` is the detail row's `coupon_discount_number`. The disagreement is the
     * whole fixture, so it is a parameter rather than a constant.
     */
    private function orderWithDisagreeingCoupon(float $configuredCoupon): Order
    {
        foreach ([201 => self::LINE_A, 202 => self::LINE_B] as $id => $price) {
            (new Product())->forceFill([
                'id' => $id, 'name' => 'Line ' . $id, 'track_stock' => 0,
                'stock_order_status' => 'not_allow', 'price' => $price, 'product_stock' => 0,
                'variant_product' => 0, 'store_id' => self::STORE, 'created_by' => 1,
            ])->save();
        }

        $lines = [
            ['product_id' => 201, 'variant_id' => 0, 'qty' => 1, 'final_price' => self::LINE_A, 'return' => 0, 'store_id' => self::STORE],
            ['product_id' => 202, 'variant_id' => 0, 'qty' => 1, 'final_price' => self::LINE_B, 'return' => 0, 'store_id' => self::STORE],
        ];

        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'GAP261-RESIDUAL', 'customer_id' => 1, 'store_id' => self::STORE,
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
            'coupon_discount_number' => $configuredCoupon,
            'coupon_discount_amount' => $configuredCoupon,
            'coupon_final_amount' => self::ORDER_TOTAL,
        ])->save();

        return $order;
    }

    /** @return array{0: float, 1: float} final_price and return_price, from the raw table */
    private function money(int $orderId): array
    {
        $row = DB::table('orders')->where('id', $orderId)->first();

        return [(float) $row->final_price, (float) $row->return_price];
    }

    // =============================================================================================
    //  PREMISES -- the clamp GAP-261 added is present and working
    // =============================================================================================

    /**
     * THE CLAMP IS AT BOTH COPIES OF THE FORMULA, which is what closes GAP-261's headline. Asserted
     * over source because the two sites are the thing that must not drift apart, and a behavioural
     * test of one cannot see the other.
     */
    public function test_premise_the_gap_261_clamp_is_applied_at_both_copies_of_the_formula(): void
    {
        $source = file_get_contents(app_path('Models/Order.php'));

        $this->assertSame(
            2,
            substr_count($source, 'max(0.0, $return'),
            'GAP-261 clamped the returned total at zero in BOTH the live summation and '
            . '`returnedAmountOf()`, which reconstructs the base. If one copy is gone the headline '
            . 'defect is open again and the residual this file measures is the smaller half.'
        );
    }

    /**
     * AND THE CLAMP REALLY BITES, on the case GAP-261 was raised for: a flat coupon larger than the
     * value of the returned line no longer RAISES the amount owed. Without this, "the residual is a
     * different cause" would be an assertion about code rather than a measurement.
     */
    public function test_premise_a_return_worth_less_than_the_flat_coupon_no_longer_raises_the_total(): void
    {
        /* Configured 10.00, so the returned 5.00 line is worth less than the coupon. */
        $order = $this->orderWithDisagreeingCoupon(10.00);

        DB::table('orders')->where('id', $order->id)->update([
            'coupon_price' => 10.00,
            'final_price' => 120.00,
            'product_json' => json_encode([
                ['product_id' => 201, 'variant_id' => 0, 'qty' => 1, 'final_price' => 5.00, 'return' => 0, 'store_id' => self::STORE],
                ['product_id' => 202, 'variant_id' => 0, 'qty' => 1, 'final_price' => 125.00, 'return' => 0, 'store_id' => self::STORE],
            ]),
        ]);
        (new Order)->flushCache();

        Order::product_return(['order_id' => $order->id, 'product_id' => 201, 'variant_id' => 0]);

        [$total, $returned] = $this->money($order->id);

        $this->assertSame(0.0, $returned,
            'the clamp did not floor the returned total: 5.00 - 10.00 should credit NOTHING, which '
            . 'is what GAP-261 settled. It reads ' . $returned . '.');
        $this->assertSame(120.00, $total,
            'returning a line worth less than the flat coupon changed the amount owed. GAP-261 '
            . 'closed exactly this. It reads ' . $total . '.');
    }

    // =============================================================================================
    //  THE RESIDUAL -- present behaviour, recorded, NOT endorsed
    // =============================================================================================

    /**
     * INVERTED 2026-12-14 BY THE OWNER DECISION *"refunds and returns must never produce negative
     * payable totals"*. It used to be `test_MEASURED_a_recorded_coupon_the_detail_row_does_not_carry_drives_the_total_negative`
     * and asserted `[-60.00, 90.00]` then `[-100.00, 130.00]`; it now asserts that neither figure
     * is written and that the order is left untouched instead.
     *
     * THE FIXTURE RECORDS NO APPLIED DISCOUNT, so there is nothing to prorate and the
     * non-negativity rule governs alone. The same fixture WITH the figure recorded is driven by
     * `ProratedReturnDiscountTest`, which lands on 9.23 and then 0.00 -- that file is where the
     * positive half of this decision is measured, and the two together are what closes GAP-261.
     *
     * KEYED ON THE REASON. An "error" status is also what a missing order, an undelivered order and
     * a line that names nothing in the order answer, so the assertion is the invariant's own
     * sentence; the control below proves the fixture is otherwise returnable.
     */
    public function test_a_recorded_coupon_the_detail_row_does_not_carry_is_refused_not_written_negative(): void
    {
        $order = $this->orderWithDisagreeingCoupon(0.00);

        $this->assertSame([self::ORDER_TOTAL, 0.0], $this->money($order->id), 'premise: the starting figures');

        $first = Order::product_return(['order_id' => $order->id, 'product_id' => 201, 'variant_id' => 0]);

        $this->assertSame('error', $first['status'] ?? null,
            'the return was accepted and wrote 30.00 - 90.00 = -60.00. The line figure is gross '
            . 'while the order total is net of a 100.00 coupon no line records, and nothing in '
            . 'this fixture records what was applied, so the only honest answers are a refusal or '
            . 'a guess.');
        $this->assertSame(
            __('This return cannot be completed because the order\'s recorded amounts do not add up.'),
            $first['message'] ?? null,
            'the refusal did not come from the non-negativity invariant, so this case would pass '
            . 'while the negative total was still being written by a path it never reached.'
        );

        $this->assertSame([self::ORDER_TOTAL, 0.0], $this->money($order->id),
            'GAP-261, first line, INVERTED: `orders.final_price` used to be -60.00 after ONE '
            . 'return. The invariant throws from inside product_return()\'s transaction precisely '
            . 'so the restock, the line flag and the money all roll back and the order is left as '
            . 'it was -- a half-applied return is worse than a refused one. On a cod order the old '
            . 'figure was the cash a driver collects at the door.');

        $second = Order::product_return(['order_id' => $order->id, 'product_id' => 202, 'variant_id' => 0]);

        $this->assertSame('error', $second['status'] ?? null, 'the second line was accepted');
        $this->assertSame([self::ORDER_TOTAL, 0.0], $this->money($order->id),
            'GAP-261, both lines, INVERTED: `final_price` -100.00 with `return_price` 130.00 was '
            . 'the figure the register recorded and this file reproduced to the cent on the real '
            . 'migrated schema. Neither column moves now.');
    }

    /**
     * THE CONTROL THAT ISOLATES THE CAUSE. With the two coupon figures in AGREEMENT, the identical
     * fixture behaves correctly -- so the negative total above is the disagreement and not the
     * return arithmetic. Without this, the residual could be read as a second defect in the clamp.
     */
    public function test_the_same_fixture_is_correct_when_the_two_coupon_figures_agree(): void
    {
        $order = $this->orderWithDisagreeingCoupon(self::RECORDED_COUPON);

        Order::product_return(['order_id' => $order->id, 'product_id' => 201, 'variant_id' => 0]);

        [$total, $returned] = $this->money($order->id);

        $this->assertGreaterThanOrEqual(0.0, $total,
            'with `orders.coupon_price` and the detail row\'s `coupon_discount_number` both 100.00, '
            . 'the clamp has the figure it needs and the total must not go negative. It reads '
            . $total . ' with return_price ' . $returned . '. If this is negative too then the '
            . 'cause is NOT the recorded-versus-configured disagreement and the paragraph above is '
            . 'wrong about it.');
    }
}
