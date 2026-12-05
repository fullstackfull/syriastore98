<?php

namespace App\Support\Commerce;

use App\Models\OrderCouponDetail;

/**
 * `GAP-1401` / `PRICE-007` -- THE ONE DEFINITION OF *"the discount this order actually lost"*.
 * =================================================================================================
 *
 * OWNER AUTHORISATION, 2026-12-04: *"Financial records and payable-total reconciliation must use
 * the actual applied monetary discount, not the coupon's configured value (a 20%-off coupon on a
 * 50-unit order is a 10-unit discount, and a fixed-amount coupon larger than the subtotal is
 * capped). Preserve historical rows and backward-compatible API semantics -- do not silently
 * rewrite historical order values."*
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS WRONG, MEASURED
 * -------------------------------------------------------------------------------------------------
 * Both copies of the return formula -- `Order::returnedAmountOf()` (which reconstructs the refund
 * ENTITLEMENT CEILING through `Order::originalRecordedTotalFor()` and
 * `RefundIntegrityService::refundEntitlementLimit()`) and the live summation in
 * `Order::performProductReturn()` -- deduct `order_coupon_details.coupon_discount_number`, the
 * coupon's CONFIGURED value:
 *
 *     $coupon_price = (float) $detail->coupon_discount_number;              // flat / fixed
 *     if ($detail->coupon_discount_type == 'percentage') {                  // percentage
 *         $coupon_price = $returned * (float) $detail->coupon_discount_number / 100;
 *     }
 *     return max(0.0, $returned - $coupon_price);
 *
 * `GAP-1401` measured, through `POST api/{slug}/order-save` with one 100.00 product and a
 * `fixed product discount` coupon configured at 7.00: `final_price` **100.00** -- the discount was
 * never subtracted -- while the recorded coupon reads 7.00. Returning that line therefore gives the
 * shopper back **93.00 of a 100.00 line**: a 7.00 discount they never received is deducted from
 * their refund. The same shape covers a flat coupon capped at a smaller subtotal, and a percentage
 * coupon whose scope excluded most of the basket.
 *
 * -------------------------------------------------------------------------------------------------
 * THE RULE: A **CAP**, NOT A REPLACEMENT. ONE DIRECTION ONLY.
 * -------------------------------------------------------------------------------------------------
 * `capFor()` answers the applied discount when a writer established one, and the callers apply it
 * as `min(todaysFigure, applied)`. Three properties follow, and each is the reason the change is
 * safe to land on a money path:
 *
 *   1. **The deduction can only ever shrink**, so the reconstruction can only grow -- toward what
 *      the shopper actually paid, never past it. The ceiling cannot be pushed above the truth
 *      because the cap IS the truth: the discount the server itself took off.
 *   2. **No allocation decision is taken.** `Order::performProductReturn()`'s own docblock records
 *      that prorating a flat coupon across the lines of a PARTIAL return *"is a revenue-reporting
 *      decision rather than something to guess at"*, and `OrderRefundController`'s settlement made
 *      the same narrow choice. A cap leaves that choice exactly where it is -- the percentage arm
 *      still derives its figure from the returned subset, the flat arm still does not prorate.
 *   3. **A NULL cap changes nothing.** Every row written before
 *      `2026_12_04_000100_add_applied_discount_amount_to_order_coupon_details` has NULL, so every
 *      historical order keeps the figure it has always produced. That is the authorisation's
 *      "preserve historical rows" as code rather than as an intention.
 *
 * WHY IT DOES NOT READ `coupon_discount_amount`, WHICH LOOKS LIKE THE SAME NUMBER. `GAP-413`
 * records that `PaymentService`'s web writer still takes that column, guarded, **from the request**
 * on the branch where no `coupon_code` is posted. Reading it here would hand a caller a lever on a
 * refund ceiling -- a small posted figure lowers the cap, raising the ceiling -- which is the exact
 * hazard `Order::returnedAmountOf()`'s docblock argues its present column is free of ("If a door
 * ever writes this table from request input, (2) is the one that goes"). `applied_discount_amount`
 * is absent from `OrderCouponDetail::$fillable` AND from every `forceFill()` in `app/`, and is
 * written only from a server-derived figure, so no request can reach it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT A WRITER MUST PASS, STATED EXACTLY, BECAUSE THE TWO API WRITERS DISAGREE
 * -------------------------------------------------------------------------------------------------
 * The figure is *the amount by which this order's stored total is lower because of the coupon* --
 * not what the coupon was worth, and not what `apply_coupon()` said it would be:
 *
 *   `ApiController::ordersave()`   `$ssCouponChargedDiscount`, which that handler already computes
 *                                  as `$cartlist_final_price - $couponedTotal` and which its own
 *                                  comment describes as *"positive only when the basket really lost
 *                                  that much"*.
 *   `ApiController::place_order()` `max(0.0, round($ssPreCouponPayable - (float) $order->final_price, 4))`
 *                                  -- the drop in the order's OWN stored total, which is also
 *                                  correct on a FLOORED order, where `$coupon_price` would
 *                                  overstate what was taken off.
 *
 *                                  **THIS PARAGRAPH SAID `0.00` UNTIL 2026-12-05 AND THAT WAS
 *                                  WRONG IN THE EXPENSIVE DIRECTION.** It described the
 *                                  pre-`P1-ORD-01` handler, which recorded `coupon_price` while
 *                                  `final_price` kept the pre-coupon total; `P1-ORD-01` has since
 *                                  made all four `final_price` arms subtract `$coupon_price`, so a
 *                                  10% coupon on a 100.00 basket really charges 90.00. A writer
 *                                  following the old sentence would have passed `0.0` and removed
 *                                  the refund deduction for a discount the shopper DID receive --
 *                                  an over-refund of the whole coupon. The handler's own call-site
 *                                  comment already recorded the correction; this paragraph did
 *                                  not, which is why a duplicated claim is only safe when
 *                                  something checks it. `AppliedCouponDiscountRecordedTest`
 *                                  ::test_both_writers_record_the_real_drop_in_the_stored_total
 *                                  is that check, and it drives BOTH writers.
 *   The gateway writers           `$ssAppliedCouponDiscount`, added 2026-12-05 at all seventeen
 *                                  `order_coupon_details` writers in nine files (`PaymentService`,
 *                                  `PaymentController` x4, `AuthorizeNet`, `PayU`, `NMIPay`,
 *                                  `Khalti`, `Easebuzz`, `PaiementPro`, `CinetPay`).
 *
 *                                  **THIS PARAGRAPH SAID THEY PASS NOTHING UNTIL THEN**, and gave
 *                                  "needs the `$total_sub_price` derivation each one builds
 *                                  separately" as the reason. That reason was wrong, and measuring
 *                                  it was the whole of the work: thirteen of those seventeen sit in
 *                                  a method that has ALREADY re-derived the figure server-side, as
 *                                  `$coupon_price = $apply_coupon['amount']` from its own
 *                                  `Api\ApiController::apply_coupon()` call -- the same quantity
 *                                  the order's `final_price` is then reduced by. Nothing had to be
 *                                  derived; it had to be CARRIED.
 *
 *                                  A SEPARATE VARIABLE and not `$coupon_price` itself, which is the
 *                                  load-bearing half. On `PaymentService::getProductStatus()` and
 *                                  `NMIPayController` that same local is ALSO assigned from
 *                                  `$requests_data['coupon_info']['coupon_discount_amount']` (and
 *                                  from `['coupon_final_amount']`) on the sibling branch where no
 *                                  `coupon_code` is posted -- the `GAP-413` shape this class's own
 *                                  note above refuses to read. `$ssAppliedCouponDiscount` is
 *                                  assigned ONLY beside `$apply_coupon['amount']`, so on those
 *                                  branches it is never set, the writer's `isset()` leaves the
 *                                  column NULL, and those orders keep today's arithmetic exactly.
 *                                  The invariant stated above -- *"written only from a
 *                                  server-derived figure, so no request can reach it"* -- therefore
 *                                  still holds with the gateway writers included, which is why this
 *                                  could land on a money path at all.
 *
 *                                  WHAT IT IS NOT, CORRECTED 2026-12-05 AFTER TWO INDEPENDENT
 *                                  REVIEWS: the writers' figure is what `apply_coupon()` took off
 *                                  the BASKET, which is NOT always the drop in this order's stored
 *                                  total. The first draft of this paragraph named one exception;
 *                                  there are four, and the enumeration was the part that was wrong
 *                                  rather than the conclusion.
 *
 *                                    1. The PartialPayments deposit arm (`GAP-1395`): `final_price`
 *                                       is the deposit and `ManageDeposit()` halves the coupon, so
 *                                       the drop in that figure can be half the cap.
 *                                    2. `fixed product discount`: `apply_coupon()` grants this type
 *                                       a discount it does not subtract, so the order is charged
 *                                       the no-coupon total and the cap is the whole of the
 *                                       reported discount. MEASURED, same fixture, same route:
 *                                       `final_price` **245.00** with the coupon and **245.00**
 *                                       without it, `coupon_price` and this column both **14.00**
 *                                       (`FixedProductDiscountAppliedFigureTest`).
 *                                    3. `CinetPayController`'s plain arms and every reward arm with
 *                                       shipping off never subtract `$coupon_price` from
 *                                       `final_price` at all (`NMIPayController`'s own note records
 *                                       that as pre-existing item `S32`).
 *                                    4. The shipping-ON arms DO lose the discount, but through
 *                                       `CouponBasketAllocator` and `Cart::getCouponTotalAmount()`
 *                                       — the second coupon arithmetic in this codebase — so the
 *                                       figure agrees with the drop by construction rather than by
 *                                       being its source.
 *
 *                                  In every one of those the cap is too HIGH or exactly right, and
 *                                  a cap that is too high binds less and keeps today's deduction:
 *                                  the direction is the conservative one. A cap that was too LOW
 *                                  would raise a refund entitlement ceiling — on the order-total
 *                                  fallback arm, measured, by exactly the shortfall — and none is
 *                                  written here. That is why `PaymentController::whatsapp()`
 *                                  records NOTHING on its no-stored-state branch: there the caller
 *                                  supplies `coupon_info`, and its `coupon_code` is what gets
 *                                  priced while its `coupon_id` is what the writer records, so a
 *                                  caller holding two of their own coupons could have a SMALL
 *                                  figure recorded against a large one.
 *
 *                                  AND FOUR OF THE SEVENTEEN RECORD NOTHING ON THE LIVE ROUTE,
 *                                  which the paragraph above overstated. In
 *                                  `PaymentService::getProductStatus()` and `NMIPayController` the
 *                                  assignment sits in the `else` of the very condition the writer
 *                                  needs — `$requests_data['coupon_info']` — and
 *                                  `PaymentController::processOrder()` fills `coupon_info` by
 *                                  merging `processCoupon()`'s return BEFORE either handler runs.
 *                                  So those four always leave the column NULL, and cash on delivery
 *                                  is the most ordinary web order there is. MEASURED on it: the
 *                                  CHARGE is right (245.00 -> 223.00, i.e. 22.00 really taken off,
 *                                  through the cart allocator) while `coupon_price`,
 *                                  `coupon_discount_amount` and `user_coupons.amount` all record
 *                                  **10.00**, the rate, and this column is NULL
 *                                  (`CodAppliedCouponDiscountCoverageTest`). Establishing it there
 *                                  needs a server-priced figure derived inside that handler; it
 *                                  cannot be carried out of `processCoupon()`, because the merged
 *                                  array becomes `$request->all()` and that is request-reachable on
 *                                  `whatsapp()`'s fallback branch.
 *
 *                                  ONE CLAUSE OF THE AUTHORISATION IS STILL NOT COVERED BY THESE
 *                                  WRITERS: *"a fixed-amount coupon larger than the subtotal is
 *                                  capped"*. `apply_coupon()`'s FLAT arm is uncapped — `$amount` is
 *                                  `$coupon->discount_amount` with no floor at the basket, so the
 *                                  recorded figure equals `coupon_discount_number` and `min()`
 *                                  changes nothing. It is `CouponBasketAllocator` that floors a
 *                                  50.00 coupon on a 40.00 basket, and these seventeen writers do
 *                                  not read it. The PERCENTAGE clause of the same sentence IS
 *                                  covered.
 */
final class AppliedCouponDiscount
{
    /**
     * The monetary discount the order's stored total actually lost, or null when no writer
     * established it.
     *
     * NULL rather than 0.0 for an unestablished figure, and that distinction is the whole design:
     * 0.0 means *"the server applied nothing"* (a real, recorded fact that removes the deduction
     * entirely) while NULL means *"unknown"* (and leaves the deduction exactly as it was).
     *
     * A negative stored value is read as 0.0 rather than as a negative cap: a negative discount is
     * not a discount, and `min()` against it would reduce the deduction below zero and so inflate
     * the reconstruction. Floored for the same reason `OrderPriceComponents::productPriceFor()`
     * floors its own answer.
     */
    public static function capFor(?OrderCouponDetail $detail): ?float
    {
        if ($detail === null) {
            return null;
        }

        $applied = $detail->applied_discount_amount;

        /*
         * `is_numeric` rather than a bare cast, for the reason `GAP-1105` records on the sibling
         * line values: `(float) "7abc"` is 7.0, which would invent a cap out of unreadable bytes.
         * Unreadable reads as UNKNOWN, which is the conservative arm -- it keeps today's figure.
         */
        if ($applied === null || ! is_numeric($applied)) {
            return null;
        }

        return max(0.0, (float) $applied);
    }

    /**
     * Today's deduction, capped at what was really applied.
     *
     * The callers keep their own `max(0.0, $returned - ...)` clamp, which `GAP-261` put at both
     * copies of the formula and which `ReturnedTotalCouponResidualTest` counts; this helper is
     * deliberately only the cap, so that clamp stays visible where it is.
     *
     * @param  float  $configuredDeduction  the figure the existing formula produced
     */
    public static function cappedDeduction(float $configuredDeduction, ?OrderCouponDetail $detail): float
    {
        $cap = self::capFor($detail);

        if ($cap === null) {
            return $configuredDeduction;
        }

        return min($configuredDeduction, $cap);
    }
}
