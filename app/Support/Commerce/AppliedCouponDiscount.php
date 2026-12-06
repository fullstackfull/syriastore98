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
 * AND THE DISTINCTION FROM `orders.coupon_price`, WHICH IS NOW A DECISION AND NOT AN ACCIDENT
 * -------------------------------------------------------------------------------------------------
 *
 * OWNER DECISION, 2026-12-06, on `P4-F120` (*"`orders.coupon_price` records the coupon's headline
 * amount, not the discount given"*), verbatim:
 *
 *     "`applied_discount_amount` is the authoritative applied-discount figure, and
 *      `orders.coupon_price` is the line-level component -- not the total. Do not redefine
 *      `product_price` as gross or `tax_price` as pre-coupon; three money columns that Phase 05
 *      reads and one of which goes out on `/vieworder` are not worth re-basing to make one column
 *      read more intuitively."
 *
 * THE ARITHMETIC THAT DECIDED IT, measured on a 2 x 100.00 basket at 10% tax with 25.00 carriage
 * and a 10% coupon (`CouponedOrderRecordReconcilesTest`):
 *
 *     charged without the coupon   245.00
 *     charged with it              223.00        so the coupon really took off  22.00
 *     recorded: product 190.00  tax 18.00  delivery 25.00  coupon_price 10.00  final 223.00
 *
 * **190 + 18 + 25 - 10 = 223.** The row RECONCILES as recorded. The whole 22.00 IS reflected --
 * 10.00 named in `coupon_price` and the other 12.00 already absorbed into `product_price` (10.00)
 * and `tax_price` (2.00) by the cart's own per-line allocator. So writing the applied 22.00 into
 * `coupon_price` and leaving the other columns alone gives **190 + 18 + 25 - 22 = 211.00 against a
 * charged 223.00**: the obvious fix for `F120` would CREATE the `F120` symptom.
 *
 * SO THE TWO FIGURES ANSWER DIFFERENT QUESTIONS AND NEITHER IS A SUBSTITUTE FOR THE OTHER:
 *
 *   `applied_discount_amount`  what the coupon took off the ORDER. The authoritative applied
 *                              figure, and what `capFor()` serves to the refund arithmetic.
 *   `orders.coupon_price`      a COMPONENT of the recorded total, to be read only alongside
 *                              `product_price` and `tax_price`, which already carry the rest.
 *
 * TWO READERS DEPEND ON IT BEING THE COMPONENT, and both would break quietly if it became the
 * total -- which is why the dependency is named here instead of left as "other readers depend on
 * it": `OrderFinancialService` computes merchandise as `product_price - coupon_price` (190 - 10 =
 * 180, the true merchandise net; with 22.00 it would read 168.00 and understate gross profit by
 * 12.00), and `RefundIntegrityService::howTheTaxWasCharged()` decomposes the charge with
 * `$excess === $coupon`, which stops matching on ordinary orders and reports
 * `charge_does_not_decompose`. Both carry a note at the read.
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
 *                                    2. `fixed product discount`: **CLOSED 2026-12-06, IN TWO
 *                                       RULINGS, AND KEPT HERE RATHER THAN DELETED BECAUSE THE
 *                                       HISTORY IS WHY THIS ENUMERATION EXISTS.** It was the worst
 *                                       entry on the list: `apply_coupon()` granted the type a
 *                                       discount it did not subtract at all, because its scope
 *                                       predicate was inverted, so the order was charged the
 *                                       no-coupon total and the cap was the WHOLE of the reported
 *                                       discount -- measured at `final_price` **245.00** both with
 *                                       and without the coupon beside a recorded **14.00**. The
 *                                       scope ruling (`P4-F118`) made it apply: **238.00** charged,
 *                                       still **14.00** recorded, because the two sites then
 *                                       disagreed about the AMOUNT -- `apply_coupon()` multiplied
 *                                       the configured figure by the line's quantity while
 *                                       `Cart::getCouponTotalAmount()` took it once per line. The
 *                                       amount ruling (*"the CHARGE is correct and the PREVIEW is
 *                                       wrong"*) put both sides on
 *                                       `FixedProductDiscountScope::lineTotalAfter()`. RE-MEASURED
 *                                       after both, same fixture, same route: **245.00** without
 *                                       the coupon, **238.00** with it, this column **7.00** --
 *                                       exactly what the order lost, so the definition holds with
 *                                       nothing left over (`FixedProductDiscountAppliedFigureTest`).
 *                                       In all three states the cap was too HIGH or exact, never
 *                                       too low, which is why none of it could raise an entitlement.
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
 *                                  So those four always left the column NULL, and cash on delivery
 *                                  is the most ordinary web order there is. MEASURED on it: the
 *                                  CHARGE is right (245.00 -> 223.00, i.e. 22.00 really taken off,
 *                                  through the cart allocator) while `coupon_price`,
 *                                  `coupon_discount_amount` and `user_coupons.amount` all recorded
 *                                  **10.00**, the rate, and this column was NULL
 *                                  (`CodAppliedCouponDiscountCoverageTest`).
 *
 *                                  **CLOSED, 2026-12-05, and NOT by carrying a figure out of
 *                                  `processCoupon()`** -- which is what that paragraph said it
 *                                  would need and is the one thing it must not be: the merged array
 *                                  becomes `$request->all()`, request-reachable on `whatsapp()`'s
 *                                  fallback branch. `fromServerCart()` below reads the figure off
 *                                  the cart payload the SERVER built and handed to those two
 *                                  handlers (`$response`; `$storedCartList` on NMI, out of the
 *                                  session rather than the hidden field), where it is the allocator
 *                                  output the CHARGE itself reflects. Three records moved with it on
 *                                  that path -- this column, `coupon_final_amount` (0.00 before, so
 *                                  the order screen's coupon price row read zero) and
 *                                  `user_coupons.amount`, which every spend cap counts -- and the
 *                                  two that still state the rate are pinned by that test with the
 *                                  reader each one has. The remaining NULL branch is the
 *                                  `cartlist`-nested `coupon_info` arm, where the top-level
 *                                  `coupon_code` the cart builders price is empty by construction,
 *                                  so `total_coupon_price` would not correspond to the claimed
 *                                  coupon; no test drives it, and it is left as UNKNOWN for that
 *                                  reason rather than filled with a figure that might not be about
 *                                  the same coupon.
 *
 *                                  ONE CLAUSE OF THE AUTHORISATION IS COVERED ON TWO WRITERS AND
 *                                  NOT ON THE OTHER FIFTEEN: *"a fixed-amount coupon larger than
 *                                  the subtotal is capped"*. `apply_coupon()`'s FLAT arm is
 *                                  uncapped — `$amount` is `$coupon->discount_amount` with no floor
 *                                  at the basket, so the recorded figure equals
 *                                  `coupon_discount_number` and `min()` changes nothing. It is
 *                                  `CouponBasketAllocator` that floors a 50.00 coupon on a 40.00
 *                                  basket (*"a 50.00 coupon on a 40.00 basket is worth 40.00"*, its
 *                                  own words). **This paragraph said "these seventeen writers do not
 *                                  read it", and that went stale in the same change that corrected
 *                                  the paragraph above it — found by an independent review, not by a
 *                                  test.** `fromServerCart()` reads `total_coupon_price`, which is
 *                                  the SUM of `CouponBasketAllocator::discountForLine()`, so the
 *                                  flat clause IS met on `PaymentService::getProductStatus()` and
 *                                  `NMIPayController` — the two writers this paragraph is otherwise
 *                                  entirely about, which is the direction that misleads. The
 *                                  PERCENTAGE clause is covered everywhere.
 */
final class AppliedCouponDiscount
{
    /**
     * THE APPLIED FIGURE FOR A WRITER THAT HAS THE SERVER'S OWN CART PAYLOAD AND NO
     * `apply_coupon()` ANSWER -- the cash-on-delivery / bank-transfer rail.
     *
     * `PaymentService::getProductStatus()` and `NMIPayController`'s order writer take their
     * `$coupon_price` from `$requests_data['coupon_info']['coupon_discount_amount']` whenever a
     * `coupon_info` is already present, and on the live web route it always is:
     * `PaymentController::processOrder()` calls `processCoupon()` and merges the result into the
     * request before `PaymentService::process()` runs, so the sibling `else` that holds those
     * handlers' own `apply_coupon()` call is **unreachable** there. That is why those writers left
     * this column NULL on the most ordinary web order there is -- measured in
     * `tests/Feature/Commerce/CodAppliedCouponDiscountCoverageTest`.
     *
     * THE FIGURE CANNOT BE THE POSTED ONE. `coupon_info.coupon_discount_amount` is request-writable
     * on that branch (`GAP-413`), and a figure in this column LOWERS a cap, which withholds less
     * from a refund. So it is taken from `total_coupon_price` on the cart payload the SERVER built:
     *
     *   - signed in: `Api\ApiController::cart_list()` -- looks the code up against `coupons` with a
     *     `store_id` predicate (`P01-SEC-14 D2`) and prices it with `CouponBasketAllocator` over
     *     the basket it priced itself;
     *   - guest: `Cart::cart_list_cookie()` -- the same lookup and the same allocator, published
     *     through `SetNumber()`, whose output casts exactly;
     *   - NMI: the SAME array, stored in the session at initiation rather than re-read from the
     *     browser's hidden field (see that writer's `$storedCartList` note).
     *
     * The only caller-controlled input is the coupon CODE, which is the shopper's to choose, and
     * the resulting figure is the one the CHARGE reflects -- measured 245.00 against 223.00 on that
     * file's fixture, i.e. the 22.00 this returns. So the cap can never exceed what the order
     * really lost, which is the direction `GAP-1401`'s authorisation is about.
     *
     * 0.0 IS A REAL ANSWER HERE, not a missing one: a basket the allocator took nothing off lost
     * nothing, and that was exactly the `GAP-1401` shape (a 7.00 flat coupon recorded beside a
     * basket that dropped by zero, which refunded 93.00 for a 100.00 line). **THAT PARTICULAR SHAPE
     * CLOSED ON `ordersave()` ON 2026-12-06** -- owner decision `P4-F118` made the coupon apply to
     * the products it names, and a coupon whose scope refuses the basket now records 0.00 rather
     * than its configured number (`RecordedCouponDoesNotInflateMerchandiseTest::test_a_coupon_whose_scope_refuses_the_basket_records_no_discount_at_all`,
     * measured on both scopes). 0.0 is still a real answer, and a coupon whose scope names nothing
     * in the basket is still how it arises; what no longer accompanies it is a recorded figure. NULL is reserved for a
     * payload that carries no such key or an unreadable one -- `is_numeric` for the reason
     * `capFor()` gives.
     *
     * @param  mixed $cart The server-built cart payload: the array `cart_list()` returns, or the
     *                     object form a `json_decode` of it produces. Never request bytes.
     */
    public static function fromServerCart($cart): ?float
    {
        $value = null;

        if (is_array($cart)) {
            $value = $cart['total_coupon_price'] ?? null;
        } elseif (is_object($cart)) {
            $value = $cart->total_coupon_price ?? null;
        }

        if ($value === null || ! is_numeric($value)) {
            return null;
        }

        return max(0.0, (float) $value);
    }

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
