<?php

namespace App\Support\Commerce;

/**
 * `GAP-143` (a) / `S21.4` — THE ONE DEFINITION OF `orders.product_price` FOR A NEWLY WRITTEN ORDER.
 * =================================================================================================
 *
 * AUTHORITY: `docs/development/OWNER-RULINGS-2026-12-03.md` §1 Q2 — **`net_base` APPROVED** as the
 * canonical financial representation **for newly calculated orders**:
 *
 *     product_price   net merchandise value before separately recorded tax
 *     tax_price       the applicable tax
 *     delivery_price  shipping
 *     coupon_price    the recorded discount, consistent with the approved existing contract
 *     final_price     MUST reconcile against the correctly defined components
 *
 * -------------------------------------------------------------------------------------------------
 * WHY `product_price` IS DERIVED FROM THE OTHER FOUR AND NOT CARRIED THROUGH THE CART PAYLOAD
 * -------------------------------------------------------------------------------------------------
 * The ruling's last clause is the binding one: the row MUST reconcile. There are fourteen order
 * writers in `app/` and each assembles `final_price`, `tax_price`, `delivery_price` and
 * `coupon_price` from a different mixture of the cart payload, `CartController::get_shipping_method()`
 * and `ApiController::apply_coupon()` — §4.1 of
 * `docs/development/phase-4/PHASE-04-GAP-143-TAX-DOUBLE-APPLICATION.md` maps all of them. A
 * `product_price` threaded separately through the cart payload would be a FIFTH independently
 * sourced figure, and the row would reconcile only when all five agreed. Deriving it from the four
 * the writer already holds makes reconciliation an identity rather than a hope:
 *
 *     product_price := total_owed_for_basket - tax_price - delivery_price + coupon_price
 *     =>  product_price + tax_price + delivery_price - coupon_price === total_owed_for_basket
 *
 * and `coupon_price` is subtractive in `OrderTotalReconciler::SUBTRACTIVE_COMPONENTS` already, so
 * this is that class's own identity rearranged. **IT CANNOT MOVE A CHARGE**: the total is computed
 * before this is called and is never read back from it, which is the property that makes landing a
 * representation change on fourteen money paths at once defensible.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIRST ARGUMENT IS *THE TOTAL OWED FOR THE BASKET*, WHICH IS NOT ALWAYS `final_price`
 * -------------------------------------------------------------------------------------------------
 * **MEASURED THE HARD WAY: this class took `$order->final_price` on every arm and that was a
 * regression on two of them**, caught by `PartialPaymentDepositSourceTest` and
 * `RewardRedemptionCheckoutGateTest` and not by anything in `GAP-143`'s own suite. On two arms
 * `final_price` has been reduced by something that is recorded in NO order component, so the
 * identity above recovers the reduced figure instead of the merchandise:
 *
 *   A REWARD REDEMPTION (`GAP-1394`). `RewardPointDiscount::applyTo()` takes the discount off
 *   `final_price` and **`orders.reward_discount` is written by nothing in `app/`** — grepped; the
 *   column is in `OrderTotalReconciler::SUBTRACTIVE_COMPONENTS` and no writer fills it. So a
 *   500-point redemption on a 100.00 basket charges 50.00 with the other 50.00 recorded nowhere.
 *   Taking `final_price` made `product_price` 50.00, and the vendored accrual listener reads
 *   `product_price`: the shopper earned 5 points where the basket earns 10.
 *
 *   A PARTIAL PAYMENT (`GAP-1395`). `final_price` is the module's DEPOSIT — 10.00 on a 100.00
 *   basket — and the outstanding 90.00 lives in the module's own tables. Taking `final_price`
 *   made `product_price` 10.00, which is neither the merchandise nor the amount owed.
 *
 * SO EACH WRITER PASSES THE TOTAL OWED FOR THE WHOLE BASKET, which is `final_price` on the plain
 * arms and the pre-reduction server subtotal on those two. `product_price` then keeps meaning
 * *"what this basket was worth"* on every path, which is what its existing consumers read it as.
 *
 * THE CONSEQUENCE IS STATED RATHER THAN HIDDEN: on those two arms the row does NOT reconcile
 * against `final_price`, and it never did. It cannot, without a component that records the
 * reduction — which is a schema change and an owner decision, not something to infer. Owner
 * ruling §1 Q2's reconciliation clause is therefore satisfied on every arm where `final_price` IS
 * the amount owed for the basket, and `GAP-1394`/`GAP-1395` carry the two where it is not.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IT EQUALS, STATED EXACTLY, BECAUSE THE COUPON CASE IS THE ONE THAT NEEDS SAYING
 * -------------------------------------------------------------------------------------------------
 * With no discount recorded it is **exactly the net merchandise value**, which is the ruling's
 * definition word for word. On the reference fixture: `245.00 - 20.00 - 25.00 + 0.00 = 200.00`, the
 * 2 x 100.00 the merchant typed. Under inclusive pricing: `225.00 - 18.18 - 25.00 = 181.82`.
 *
 * WITH A DISCOUNT RECORDED IT IS `net merchandise after the discount + the recorded discount`, and
 * that is a consequence of the ruling rather than a choice:
 *
 *   * the shopper is shown GROSS prices and a GROSS saving, so a 50.00 coupon on a 220.00 gross
 *     basket charges 170.00 of merchandise — *"Preserve the customer-facing meaning"*;
 *   * `tax_price` is the applicable tax on the POST-discount basis — `J18`, *"Apply the legally
 *     appropriate taxable basis after eligible discounts"* — which is 15.4545, not 20.00;
 *   * `coupon_price` stays the recorded 50.00 — *"consistent with the approved existing contract"*;
 *   * and the row must reconcile.
 *
 * Those four over-determine the fifth by one degree of freedom. A 50.00 GROSS discount reduces the
 * net by 45.4545 and the tax by 4.5455, so the only representation in which `product_price` is the
 * UNDISCOUNTED net (200.00) is one where `coupon_price` is the NET-basis 45.4545 — which would move
 * a figure merchants already read in their reports and the Flutter client already decodes. **Keeping
 * `coupon_price` as recorded is the conservative half of that trade, so `product_price` absorbs the
 * discount's tax share.** THIS IS REPORTED TO THE OWNER as the one component whose meaning the
 * `net_base` representation moves, with the alternative named; it is not presented as settled.
 *
 * **MEASURED BOUND ON WHO IS AFFECTED:** the two figures are IDENTICAL whenever the embedded band is
 * 0 — i.e. for every store with no `tax_methods` row, which is every store that has never configured
 * tax — and whenever no discount is recorded. The divergence is confined to baskets carrying BOTH a
 * configured tax band AND a coupon. `SingleTaxApplicationLandedChargeTest` asserts both halves.
 *
 * -------------------------------------------------------------------------------------------------
 * HISTORICAL ROWS ARE NOT TOUCHED, AND NOT READ AS IF THEY WERE NEW
 * -------------------------------------------------------------------------------------------------
 * Binding, from the same ruling: *"Do not assume existing historical rows already follow this
 * representation."* Nothing here reads a stored order. Every caller is an order WRITER assembling a
 * row it is about to insert, and `App\Services\HistoricalTaxOverchargeReport` — the read-only
 * assessment — never calls this class and never writes.
 */
final class OrderPriceComponents
{
    /**
     * `orders.product_price` for a newly written order, under the ruled `net_base` representation.
     *
     * Every argument is a figure the writer has already derived server-side. Nothing here reads the
     * request, the cart or the database, which is deliberate: this is arithmetic, and a money helper
     * that also resolves its own inputs is a second place for a tenant or input defect to live.
     *
     * @param  mixed  $totalOwedForBasket  THE TOTAL OWED FOR THE WHOLE BASKET, already computed by
     *                                     the caller. This is `$order->final_price` on every arm
     *                                     where that IS the amount owed, and the pre-reduction
     *                                     server subtotal on the reward-redemption and
     *                                     partial-payment arms, where it is not. See this class's
     *                                     docblock — passing `final_price` blindly on those two was
     *                                     a measured regression, not a hypothetical one.
     * @param  mixed  $taxPrice            `orders.tax_price` as the caller will write it
     * @param  mixed  $deliveryPrice       `orders.delivery_price` as the caller will write it
     * @param  mixed  $couponPrice         `orders.coupon_price` as the caller will write it
     */
    public static function productPriceFor($totalOwedForBasket, $taxPrice, $deliveryPrice, $couponPrice): float
    {
        $net = self::amount($totalOwedForBasket)
            - self::amount($taxPrice)
            - self::amount($deliveryPrice)
            + self::amount($couponPrice);

        /*
         * FLOORED AT ZERO. A negative `product_price` is not a merchandise value, and the columns
         * this feeds are read by merchant reports and by the Flutter client. It is reachable only
         * from a caller whose own components already disagree — a recorded discount larger than the
         * basket, or a total floored at 0 by `max(0, ...)` while a coupon stands beside it — in
         * which case the row will not reconcile and `OrderTotalReconciler::warnIfInconsistent()` is
         * what says so. Floor it and let the reconciler report, rather than write a negative
         * merchandise value that no consumer is prepared for.
         *
         * `J18` ALSO REQUIRES THIS DIRECTLY: *"The payable amount cannot become negative."* The
         * payable itself is floored by each writer's own `max(0, ...)`; this floors the stored
         * merchandise so no consumer — a merchant report, the reward accrual, the Flutter client —
         * is handed a negative one.
         */
        return max(0.0, round($net, 4));
    }

    /**
     * Read a money figure the way `OrderTotalReconciler` reads one: a decimal string or a number,
     * never a currency-formatted one.
     *
     * A FORMATTED STRING IS REFUSED RATHER THAN COERCED, and that is this project's own measured
     * reason: `ApiController::place_order()` read `$data['shipping_total_price']` — the output of
     * `currency_format_with_sym()`, i.e. `'$267.00'` — as a number, for which `is_numeric` is false
     * and `(float)` is `0.0`, and on PHP 8.3 the addition raised
     * `TypeError: Unsupported operand types: string + string`. Silently reading such a value as 0.0
     * would turn that crash into a wrong financial record, which is worse.
     */
    private static function amount($value): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (is_string($value) && is_numeric(trim($value))) {
            return (float) trim($value);
        }

        if ($value === null || $value === '') {
            return 0.0;
        }

        throw new \InvalidArgumentException(sprintf(
            'OrderPriceComponents: %s is not a plain money figure. A currency-formatted string must '
                . 'never reach an order component — see the TypeError this class\'s docblock records.',
            var_export($value, true)
        ));
    }
}
