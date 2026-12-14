<?php

namespace App\Support\Commerce;

use App\Models\OrderCouponDetail;

/**
 * `GAP-261` / `P04-P6-04` (FIN) -- HOW AN ORDER'S **APPLIED** DISCOUNT APPORTIONS ACROSS THE LINES
 * A RETURN GIVES BACK.
 * =================================================================================================
 *
 * OWNER DECISION, 2026-12-14, which settles the pricing question `GAP-261`'s residual was left open
 * for, verbatim in substance: *"Refunds and returns must never produce negative payable totals.
 * Prorate actual applied discounts fairly across returned items. Preserve legacy API compatibility
 * and historical records."*
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS WRONG, MEASURED TWICE INDEPENDENTLY
 * -------------------------------------------------------------------------------------------------
 * `Order::product_return()` deducts the detail row's **configured** `coupon_discount_number` from
 * the per-line sum, while `orders.final_price` has already been reduced by the discount the order
 * really lost. The line figures in `product_json` are GROSS; the stored total is NET. Subtracting a
 * gross line value from a net total therefore overshoots by that line's share of the discount.
 *
 * MEASURED on a delivered two-line cod order -- 90.00 + 40.00 of goods, `orders.coupon_price`
 * 100.00, so `orders.final_price` is 30.00, and a detail row whose configured number is 0.00:
 *
 *     return the 90.00 line     30.00 -  90.00  =   -60.00
 *     return the 40.00 line    -60.00 + 90.00 - 130.00  = -100.00
 *
 * On a `cod` order `orders.final_price` is the cash a driver collects at the door, so a negative
 * figure is an instruction to hand money over. **AND THE FIRST LINE IS ALREADY NEGATIVE**, so this
 * is not only the full-return case.
 *
 * -------------------------------------------------------------------------------------------------
 * THE RULE, AND WHY IT IS FAIR
 * -------------------------------------------------------------------------------------------------
 * An order-level discount belongs to the basket, so each line bore a share of it in proportion to
 * what that line was worth. What the shopper actually paid for line *i* is therefore
 * `L_i - D * L_i / G`, where `G` is the gross value of every line and `D` the discount the order
 * actually lost. Returning a set of lines gives back exactly what was paid for them:
 *
 *     deduction = min(D, G) * (R / G)          R = the returned lines' gross value
 *     credited  = R - deduction                  = R * (1 - min(D, G) / G)
 *
 * Three properties follow, and each is the reason this can land on a money path:
 *
 *   1. **`credited` is never negative and never exceeds `R`.** `min(D, G) <= G` makes the factor
 *      `(1 - min(D, G) / G)` lie in `[0, 1]`, so the arithmetic cannot drive what is owed below
 *      what the unreturned lines, the carriage and the tax come to. The non-negativity rule is then
 *      an INVARIANT that correct arithmetic never reaches -- `Order::performProductReturn()` states
 *      it as one, and refuses loudly rather than clamping, because a clamp would hide exactly the
 *      disagreement this class exists to resolve. Flooring was measured and ruled out by the
 *      register row itself: *"flooring hides it"*.
 *   2. **A whole-order return deducts exactly `min(D, G)`**, because `R == G` makes the share 1.
 *      So the two ends of the workflow agree with each other by construction rather than by luck,
 *      and a single-line order is arithmetically unchanged by this class.
 *   3. **The percentage arm is unchanged where no applied figure was recorded.** Today's percentage
 *      figure is `R * rate / 100`, which is already this proration with `D = G * rate / 100`.
 *      The arm that moves is the FLAT one, which deducted the whole coupon from whatever came back.
 *
 * `D` IS THE **APPLIED** FIGURE, NOT THE CONFIGURED ONE, which is the half the owner's decision
 * turns on and the half that fixes the measured case above: the detail row's configured number is
 * 0.00 there while the order really lost 100.00, so no amount of prorating the CONFIGURED figure
 * moves it. `App\Support\Commerce\AppliedCouponDiscount::capFor()` is the one definition of that
 * figure in this codebase and this class reads it through that helper rather than re-deriving it --
 * see its docblock for why it is `applied_discount_amount` and never `coupon_discount_amount`
 * (`GAP-413` leaves that column request-writable on one web branch) and never `orders.coupon_price`
 * (`P4-F120`: the line-level component, which on a percentage coupon records the RATE).
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS DELIBERATELY DOES NOT DO
 * -------------------------------------------------------------------------------------------------
 *  - **A row that establishes no applied figure keeps today's arithmetic, to the cent.** Every row
 *    written before `2026_12_04_000100_add_applied_discount_amount_to_order_coupon_details` has
 *    NULL, as do the branches `AppliedCouponDiscount`'s docblock enumerates, and the owner's
 *    "preserve historical records" is this `null` arm rather than an intention. There is nothing to
 *    prorate when nobody recorded what was applied, and inventing a figure from the order's other
 *    money columns would be a second coupon arithmetic -- which is what `P4-F120` refused. Such an
 *    order whose figures do not reconcile is refused by the invariant instead, loudly and with the
 *    order left exactly as it was.
 *  - **It does not touch tax or carriage**, for the reason `Order::performProductReturn()` already
 *    records at its own tax note: apportioning those is `OrderTaxDetail`'s question.
 *  - **It repairs no row already written.** Future returns only; no backfill, no migration.
 */
final class ProratedReturnDiscount
{
    /**
     * The gross value of a set of order lines -- the DENOMINATOR of the proration.
     *
     * `is_numeric` rather than a bare cast, which is `GAP-1105`'s rule for every reading of this
     * column: `(float) "300abc"` is 300.0, i.e. money invented out of unreadable bytes, and the
     * two summations in `Order` both refuse it. An unreadable line is worth 0.00 here too, so it
     * contributes to neither side of the ratio and a basket of unreadable lines prorates nothing.
     *
     * This read lives here rather than in `Order` on purpose: it is the proration's own figure, not
     * a third copy of the RETURNED summation that `RefundReconstructionConsistencyTest` counts.
     *
     * @param  array<int,mixed>  $lines  decoded `orders.product_json`
     */
    public static function lineValueTotal(array $lines): float
    {
        $total = 0.0;

        foreach ($lines as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $total += isset($entry['final_price']) && is_numeric($entry['final_price'])
                ? (float) $entry['final_price']
                : 0.0;
        }

        return $total;
    }

    /**
     * The discount to deduct from `$returnedValue`, prorated across the lines it came from.
     *
     * Rounded to cents, and that is load-bearing rather than cosmetic: `orders.final_price` and
     * `orders.return_price` are written through `SetNumber()`, which formats to two decimals, and
     * `Order::performProductReturn()` rebuilds the base of the NEXT return from the stored total
     * plus this method's answer for the EARLIER lines. Were the share left unrounded, the stored
     * (rounded) total plus the unrounded share would reconstruct an original total a fraction of a
     * cent below the real one, and a whole-order return would then land a hair below zero -- which
     * the invariant would read as a defect. Measured on the fixture above: 9.23 + 20.77 = 30.00.
     *
     * @param  float  $returnedValue       R: the gross value of the lines being given back
     * @param  float  $allLinesValue       G: the gross value of every line of the order
     * @param  float  $configuredDeduction the figure today's formula produced, used verbatim when
     *                                     no writer established an applied discount
     */
    public static function deductionFor(
        float $returnedValue,
        float $allLinesValue,
        float $configuredDeduction,
        ?OrderCouponDetail $detail
    ): float {
        $applied = AppliedCouponDiscount::capFor($detail);

        /*
         * UNKNOWN KEEPS TODAY'S FIGURE. NULL is *"no writer established one"* and is not the same
         * answer as 0.00, which is *"the server applied nothing"* and removes the deduction
         * entirely -- the distinction `AppliedCouponDiscount::capFor()` exists to carry.
         */
        if ($applied === null) {
            return $configuredDeduction;
        }

        if ($allLinesValue <= 0.0 || $returnedValue <= 0.0) {
            return 0.0;
        }

        /*
         * CAPPED AT THE GOODS IT WAS TAKEN OFF -- the owner's *"a fixed-amount coupon larger than
         * the subtotal is capped"*, and what keeps the credited amount from going negative. A
         * discount larger than the whole basket credits nothing back rather than charging for the
         * privilege of returning.
         */
        $basis = min($applied, $allLinesValue);

        /*
         * `>=` rather than a division, so a whole-order return deducts EXACTLY the basis and the
         * two copies of the formula cannot disagree over a float remainder.
         */
        $share = $returnedValue >= $allLinesValue ? 1.0 : $returnedValue / $allLinesValue;

        return round($basis * $share, 2);
    }
}
