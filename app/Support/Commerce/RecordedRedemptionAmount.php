<?php

namespace App\Support\Commerce;

/**
 * `PRICE-007` RESIDUAL — WHAT `user_coupons.amount` IS ALLOWED TO RECORD.
 * =================================================================================================
 *
 * OWNER RULING (`P4-F120`, 2026-12-13): *"Correct remaining caller-controlled monetary record
 * fields without changing legitimate historical behaviour… the authoritative financial meaning of
 * an applied discount is the actual monetary amount deducted… historical records and legacy field
 * semantics preserved where changing them would break compatibility."*
 *
 * `user_coupons` is the redemption history. Every coupon cap in the application is a COUNT on it
 * ({@see \App\Services\CouponRedemptionRecorder}), its rows are printed on the merchant's
 * coupon-usage screen (`UserCouponDataTable`) and `Api\DashboardController` returns them whole to
 * the shipped admin app — so `amount` is a reported money figure on two surfaces.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE FALLBACK IS KEPT AND NOT REPLACED, WHICH IS THE PART THAT WAS MEASURED
 * -------------------------------------------------------------------------------------------------
 * Fifteen writers read the server's own figure where they established one and the PAYLOAD
 * otherwise — `$coupon_data = (array) $requests_data['coupon_info']`, i.e. caller input. On those
 * sibling branches **no `coupon_code` is posted**, so `apply_coupon()` is never called and there is
 * no server figure to carry ({@see AppliedCouponDiscount}, whose note records that
 * `$ssAppliedCouponDiscount` is assigned only beside `$apply_coupon['amount']`).
 *
 * Three replacements were considered and each changes an honest record, so none was taken:
 *
 *   - **NULL** is not available: the column is `float NOT NULL DEFAULT 0`
 *     (`2023_12_29_100550_create_user_coupons_table`), and no production migration is authorised.
 *   - **0.00** is what the two `coupon_final_amount` siblings correctly store ({@see
 *     RecordedCouponTotal}), because that key is a hard-wired 0.00 on every honest path. This key
 *     is not: on an honest request it is the client echoing the figure `apply_coupon()` returned,
 *     so zeroing it would blank a real give-away on the merchant's screen and in the admin app.
 *   - **A figure derived here** would be a second pricing engine over a basket this writer cannot
 *     see, and `applied_discount_amount` is NULL on exactly these branches *because* the drop in
 *     the stored total is not establishable from them.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS THEREFORE CORRECTED: THE SIGN, AND NOTHING ELSE
 * -------------------------------------------------------------------------------------------------
 * The server arm floored at zero (`max(0.0, …)`) and the payload arm did not, so a posted
 * `coupon_discount_amount: -500` was recorded as the store giving away **-500** — driven, not
 * reasoned, by
 * `RecordedCouponTotalProvenanceTest::test_a_negative_posted_discount_is_not_recorded_as_a_negative_give_away`.
 *
 * Flooring changes no honest record, and this is the whole argument for its being value-preserving:
 * a discount is never negative anywhere in this application — the sibling arm one line above
 * already floors, `AppliedCouponDiscount::capFor()` floors its own answer for the same stated
 * reason (*"a negative is not a discount"*), and the column's own default is `0`.
 *
 * The remaining exposure — a caller posting a positive figure larger than the discount the server
 * actually granted — is recorded rather than forced, for the reason above: capping it needs a
 * figure only a pricing engine could supply on these branches. It is `GAP-1417`'s neighbour and is
 * stated on `P04-P2-03`'s row.
 */
final class RecordedRedemptionAmount
{
    /**
     * The amount one `user_coupons` row may record.
     *
     * @param float|int|string|null $serverFigure what THIS handler derived server-side, or null
     *                                            when it established nothing — never request input
     * @param float|int|string|null $recorded     the figure the order's own coupon row records,
     *                                            kept verbatim but for its sign (see the class note)
     */
    public static function forHistoryRow($serverFigure, $recorded): float
    {
        if ($serverFigure !== null) {
            $established = (float) $serverFigure;

            /* A NON-FINITE FIGURE IS NOT AN ESTABLISHED ONE. This limb is the sibling's
               (`RecordedCouponTotal::fromServerFigure()` refuses one) arriving here at the
               2026-12-13 integration, where an independent review named its absence: `max(0.0, INF)`
               is `INF`, so flooring alone does not close the arm the floor was added for, and a
               column a spend cap counts is the wrong place to store a figure no report can total.
               It falls THROUGH to `$recorded` rather than answering 0.0 as the sibling does --
               this function has a second figure and the sibling does not, and "not established" is
               exactly the state the arm below already handles. */
            if (is_finite($established)) {
                return max(0.0, $established);
            }
        }

        return max(0.0, (float) $recorded);
    }
}
