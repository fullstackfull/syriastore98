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
 * An earlier draft of this note sent the reader to `P04-P2-03` — *Pricing semantics* — instead.
 * The mis-pointer was PLAUSIBLE rather than arbitrary, and nothing could have caught it: the id
 * RESOLVES, and `CitedGapIdsAreRegisteredTest`
 * (`test_every_gap_id_cited_in_first_party_code_has_a_register_row`) asks whether a cited id is
 * REGISTERED, never whether it is the right one -- the same hazard `PRICE-007` records against
 * itself for `GAP-1402`, where a citation named a registered id belonging to another subject.
 * `P04-P2-03` quotes `P4-F120` in its own requirement wording, so it reads like the right place;
 * what it does not carry is THIS residual or any of the three landings.
 *
 * -------------------------------------------------------------------------------------------------
 * AND READ `P04-P2-03` ANYWAY, BECAUSE IT CARRIES A SECOND RULING ON THE SAME COLUMN NAME
 * -------------------------------------------------------------------------------------------------
 * `P4-F150` was ruled **`D-28`** on 2026-12-06: *"add `coupon_applied_amount` carrying the money. Do
 * not change what `coupon_discount_amount` returns."* It is stated in full beside the code it
 * governs, in `Api\ApiController::apply_coupon()`'s return, and the reason it must not be missed
 * here is that ONE NAME MEANS TWO THINGS: on that API payload `coupon_discount_amount` is the
 * coupon's CONFIGURED value -- a RATE, where 10.00 means ten per cent -- while
 * `order_coupon_details.coupon_discount_amount`, the column of the same name that
 * {@see self::forLegacyDiscountColumn()} guards, is documented there as holding MONEY (that table's
 * configured value lives in `coupon_discount_number`).
 *
 * **AND THE TWO READINGS OF THAT COLUMN DISAGREE. BOTH ARE RECORDED HERE AND NEITHER IS SETTLED BY
 * THIS CLASS -- the question is on the human financial review pack as its own item, by the
 * integrator's decision of 2026-12-13.** It is a real disagreement about what a stored column MEANS,
 * not a wording difference, and it decides whether a fallback writes a rate into a money column:
 *
 *   - **MONEY.** `D-28`'s own docblock at `Api\ApiController::apply_coupon()` states that the
 *     payload key is the configured RATE *"while `order_coupon_details.coupon_discount_amount`, the
 *     column of the same name, HOLDS MONEY"*, the configured value living in that table's
 *     `coupon_discount_number`.
 *   - **A RATE.** `App\Support\Commerce\RecordedCouponFigure`'s docblock states the opposite for
 *     the column, with its own evidence: its `coupon_discount_amount` fallback takes the resolved
 *     row's CONFIGURED number *"because seventeen display sites print this column as a rate with a
 *     `%` appended, and recording 0 there is how `Order::order_detail()` came to print `( -0
 *     USD)`"*.
 *   - **AND A THIRD OBSERVATION BELONGS BESIDE THEM, because it may be why both readings have
 *     evidence:** `PRICE-007`'s own row measures the column as holding *the configured rate on two
 *     of the seven producers and money on the other five*. If that is right the column is not
 *     consistently either, and "what does it mean" cannot be answered by reading one writer.
 *
 * **THIS SEAM IS SAFE UNDER EVERY ONE OF THE THREE, which is why it lands while the meaning stays
 * open:** it changes no value an honest path produces, and a NEGATIVE is nonsense as a rate and as
 * money alike. Do not resolve the disagreement from here, and do not change `RecordedCouponFigure`'s
 * fallback on the strength of either reading.
 *
 * **NEITHER HALF OF `D-28` IS TOUCHED BY THIS SEAM, and the check is worth writing down rather than
 * re-deriving:** the ruling governs what the apply-coupon RESPONSE returns, which this class never
 * reads or writes; the seam sits at the WRITE of the column, keeps its source, and returns every
 * input verbatim but a negative and a non-finite. A configured RATE is never negative and neither is
 * MONEY, so the floor is value-preserving under BOTH readings of that name -- which is the only
 * reason it can be applied to a column whose meaning is itself still under discussion.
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

        /* THE PAYLOAD ARM IS FLOORED THROUGH THE ONE DEFINITION, NOT A SECOND ONE. Handed back at
           the 2026-12-13 integration as the residual of the limb above: this arm casts REQUEST
           BYTES, so `forHistoryRow(null, '1e999')` answered INF for every writer that passes
           `coupon_info` as the fallback -- which, on the integrated tree, is all but the two
           `whatsapp()` sites. That is `user_coupons.amount`, the column every redemption cap
           counts, and `'strict' => false` on the `mysql` connection stores a warned or clamped
           write rather than failing.

           WHY `self::floor()` AND NOT A LIMB WRITTEN HERE: the finiteness rule already exists once
           in this class and is documented once, so calling it is the opposite of the duplicate
           seam -- the hazard was a second DEFINITION, not a second caller. And why this arm answers
           0.0 where the server arm falls through: there is nothing left to fall through TO. The
           caller's own bytes are the last figure, so "not established" and "no figure" are the same
           state here, which is the sibling's case exactly. 0.0 is not an invented historical value;
           INF is not a value at all, and the floor already maps the other caller-impossible input
           (a negative) the same way. */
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
     * **WHY THIS LIMB GUARDS ONLY THE LEGACY COLUMN, AND `forHistoryRow()`'s SERVER ARM IS LEFT TO
     * THE INTEGRATION'S OWN -- which is better than the one withdrawn from here.** This method is
     * the only caller that casts request bytes with nothing else to fall back on, so refusing a
     * non-finite value and answering `0.0` is the whole of the available answer. `forHistoryRow()`
     * has a SECOND figure, and the integration's limb therefore falls THROUGH to it rather than
     * answering `0.0`: "not established" is exactly the state that arm already handles, and `0.00`
     * there would erase a real give-away. A symmetric `0.0` limb was built here on 2026-12-13 and
     * withdrawn the same day for that reason; the measured divergence was
     * `forHistoryRow(INF, 10.0)` -> **0.0** mine, **10.0** the integration's, and the second is
     * right.
     *
     * Note what this does NOT do: a large FINITE figure (`1e308`) is still recorded verbatim --
     * clamping a real figure would be the derivation the owner refused.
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
