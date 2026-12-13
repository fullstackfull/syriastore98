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
 * otherwise — `$coupon_data = (array) $requests_data['coupon_info']`, i.e. caller input.
 *
 * **WHY A FALLBACK IS GENUINELY NEEDED. THIS PARAGRAPH FIRST GAVE THE WRONG REASON, AND THE
 * REASON IS WHAT A FUTURE READER ACTS ON.** It said *"no `coupon_code` is posted, so
 * `apply_coupon()` is never called and there is no server figure to carry"*, citing
 * {@see AppliedCouponDiscount}'s note that `$ssAppliedCouponDiscount` is assigned only beside
 * `$apply_coupon['amount']`. Measured: **21 assignments in `app/`, in THREE shapes, not one** —
 *
 *   - 17 are `(float) $apply_coupon['amount']`, the shape that note describes;
 *   - **2 are `AppliedCouponDiscount::fromServerCart($response)`** — `PaymentService::
 *     getProductStatus()` and `NMIPayController::getNMIProductStatus()`, INSIDE the same branch
 *     this fallback writer sits in. `fromServerCart()` is declared `?float` and really can
 *     answer NULL, which is the live reason the fallback exists;
 *   - 2 are `$hasStoredState ? (float) $apply_coupon['amount'] : null` (`PaymentController`),
 *     a third way the figure is deliberately not established.
 *
 * `AppliedCouponDiscount`'s own docblock records the 2026-12-05 change that added the
 * `fromServerCart()` shape and names `user_coupons.amount` among the records that moved with
 * it, so the correction was available in the class this paragraph was citing. The CODE was
 * right throughout; only that sentence was wrong.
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
 * figure only a pricing engine could supply on these branches. It is `GAP-1417`'s neighbour.
 *
 * THE ROW THAT OWNS THIS TERRITORY IS **`PRICE-007`** in
 * `docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` -- *04-E. Final calculation on the
 * server; store the original price detail in the order* -- whose *Next action* carries `P4-F120`'s
 * ruling and the landing this class is part of.
 *
 * An earlier draft of this note sent the reader to `P04-P2-03` — *Pricing semantics* — instead, and
 * the mis-pointer was PLAUSIBLE rather than arbitrary, which is why it is worth recording: that row
 * quotes `P4-F120` in its own requirement wording and names these columns twice, so it reads like
 * the right place. What it does not carry is this residual or any of the three landings. And
 * nothing could have caught it: the id RESOLVES, and `CitedGapIdsAreRegisteredTest`
 * (`test_every_gap_id_cited_in_first_party_code_has_a_register_row`) asks whether a cited id is
 * REGISTERED, never whether it is the right one -- the same hazard `PRICE-007` records against
 * itself for `GAP-1402`, where a citation named a registered id belonging to another subject.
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
            return self::floor($serverFigure);
        }

        return self::floor($recorded);
    }

    /**
     * The legacy sibling: `order_coupon_details.coupon_discount_amount`, SIGN ONLY.
     *
     * ══════════════════════════════════════════════════════════════════════════════════════════
     * THIS IS NOT THE REJECTED IMPLEMENTATION, AND IT MUST NOT BECOME IT
     * ══════════════════════════════════════════════════════════════════════════════════════════
     * The owner rejected RE-SOURCING this column from the coupon row and ruled *"do not revive the
     * rejected implementation"*. Nothing here re-sources, derives or zeroes it: every writer still
     * reads the same `coupon_info['coupon_discount_amount']` key it has always read, the value is
     * returned unchanged for every input an honest path can produce, and `applied_discount_amount`
     * remains the server-derived authority. Only a NEGATIVE — which is reachable solely because a
     * caller posted one — is floored, on the ruling's own terms: *"correct remaining
     * caller-controlled monetary record fields without changing legitimate historical behaviour."*
     *
     * WHY IT HAD TO BE FLOORED TOO, which `forHistoryRow()` alone did not achieve. Flooring the
     * redemption row and not this one made two stored columns of ONE order disagree, and the
     * merchant's analytics read the unfloored one: {@see \App\Support\Metrics\CouponRedemption}
     * sums `COALESCE(applied_discount_amount, coupon_discount_amount)`, and
     * `applied_discount_amount` is NULL on exactly the branches where this payload arm fires. So
     * the coupon-usage list printed 0.00 while *Coupon discounts given* contributed the negative
     * for the same store. Driven by
     * `RecordedCouponTotalProvenanceTest::test_a_negative_posted_discount_is_not_recorded_as_a_negative_give_away`,
     * which now asserts both columns AND the metric's own total.
     *
     * @param float|int|string|null $recorded the payload figure, kept verbatim but for its sign
     */
    public static function forLegacyDiscountColumn($recorded): float
    {
        return self::floor($recorded);
    }

    /**
     * The whole correction, in one place for both columns: a recorded discount is a finite,
     * non-negative number of the store's own money, and nothing else.
     *
     * THE NON-FINITE LIMB IS NOT DEFENSIVE NOISE -- it is the arm that casts REQUEST BYTES.
     * Measured on PHP 8.3: `(float) '1e999'` is **INF** and `max(0.0, INF)` is **INF**, and a JSON
     * body needs no string route at all -- `json_decode('{"coupon_discount_amount":1e999}', true)`
     * yields `float(INF)` straight into the payload array these writers read. The word spellings
     * are harmless (`(float) 'nan'`, `'inf'` and `'abc'` are all 0.0), so the hazard is the
     * overflowing NUMERIC literal, which is exactly what a `max()` floor passes through.
     *
     * NAN IS FLOORED AS A CONTROL RATHER THAN BY LUCK. `max(0.0, NAN)` is 0.0 only because every
     * NAN comparison is false and `max()` keeps its first operand; `max(NAN, 0.0)` is **NAN**. A
     * refactor flipping those operands would have reintroduced it silently.
     *
     * Why it survives the cast: the `mysql` connection ships `'strict' => false`
     * ({@see config/database.php}; its `mariadb` sibling ships `true`), so an out-of-range double
     * is a WARNING there rather than an error, and SQLite -- which the whole suite runs on -- will
     * not fail for it either. So neither instrument would have reported the stored value.
     *
     * {@see RecordedCouponTotal::fromServerFigure()} has carried this limb since it was written.
     * The asymmetry was the defect, not the policy. Note what it does NOT do: a large FINITE
     * figure (`1e308`) is still recorded verbatim -- clamping a real figure would be the
     * derivation the owner refused.
     *
     * @param float|int|string|null $figure
     */
    private static function floor($figure): float
    {
        $value = (float) $figure;

        if (! is_finite($value)) {
            return 0.0;
        }

        return max(0.0, $value);
    }
}
