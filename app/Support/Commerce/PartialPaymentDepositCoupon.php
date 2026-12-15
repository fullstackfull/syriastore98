<?php

namespace App\Support\Commerce;

/**
 * `P01-C2` ITEM (d) / `GAP-1401` — WHICH COUPON FIGURE THE **DEPOSIT CHARGE** IS ALLOWED TO USE.
 * =================================================================================================
 *
 * THE DEFECT, MEASURED END TO END THROUGH `POST {slug}/process-order` WITH `payment_type=cod` AND
 * THE `PartialPayments` MODULE ACTIVE — 2 x 100.00 at 10% exclusive tax, 25.00 carriage, a 10%
 * coupon, a 10% per-product deposit rule and `coupon_option = with_deposit`:
 *
 *     deposit CHARGED   55.00      (`orders.final_price`)
 *     second payment   198.00      (`order_partial_payments`)
 *     total            253.00
 *
 * The coupon really took **22.00** off the 220.00 coupon base — that is the figure the cart's own
 * `CouponBasketAllocator` applied, and it is recorded on this very order as
 * `order_coupon_details.applied_discount_amount = 22.00`. The deposit subtracted **10.00**: the
 * coupon's configured RATE. So the shopper was asked for **12.00 more deposit than the discount
 * they were granted leaves owing**, and the figure the checkout screen quoted them — which comes
 * from `Api\ApiController::cart_list()`, where the component IS the allocator's 22.00 — disagreed
 * with the figure they were charged.
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `P01-C2` row records exactly this and names the
 * amount: *"`PaymentService::getProductStatus()` and `NMIPayController` read the configured rate as
 * `$coupon_price` into `PartialPaymentsController::ManageDeposit()`, so the deposit QUOTED (which
 * uses the cart's money) and the deposit CHARGED disagree — 12.00 on this fixture. A live charge
 * defect."*
 *
 * -------------------------------------------------------------------------------------------------
 * THE RULE: THE DEPOSIT USES THE **APPLIED MONETARY DISCOUNT**, IN BOTH DIRECTIONS
 * -------------------------------------------------------------------------------------------------
 * The owner's authorisation of 2026-12-04, quoted in {@see AppliedCouponDiscount}, is already the
 * rule for every financial RECORD: *"Financial records and payable-total reconciliation must use
 * the actual applied monetary discount, not the coupon's configured value (a 20%-off coupon on a
 * 50-unit order is a 10-unit discount, and a fixed-amount coupon larger than the subtotal is
 * capped)."* A deposit is not a record — it is what the card or the driver collects — so it is
 * *more* bound by that sentence than the columns the authorisation names, not less.
 *
 * **UNLIKE `AppliedCouponDiscount::cappedDeduction()` THIS IS NOT A ONE-DIRECTION CAP, AND THAT IS
 * DELIBERATE.** A cap is right for a refund ENTITLEMENT CEILING, where being wrong upward hands a
 * shopper money that is not theirs. Here the quantity is *how much of the coupon the deposit may
 * take off*, and both errors are real money:
 *
 *   - **configured ABOVE applied** (a percentage rate read as money; a flat coupon floored by a
 *     smaller basket) — the deposit subtracts a discount the basket never received and the shopper
 *     pays LESS than they owe. 12.00 per order on the fixture above, in the merchant's pocket.
 *   - **configured BELOW applied** — the shopper pays MORE deposit than the discount leaves owing,
 *     which is the direction measured on the live cash-on-delivery rail.
 *
 * So the answer is the applied figure itself whenever a server-derived one exists, not
 * `min()`/`max()` of the two. The figure can only ever be *the discount this basket really lost*,
 * which is the one number both the quote and the charge can agree on.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS DOES **NOT** TOUCH, AND WHY THE NARROWNESS IS THE WHOLE SAFETY ARGUMENT
 * -------------------------------------------------------------------------------------------------
 * An independent financial review refused the obvious form of this correction — overriding
 * `coupon_info.coupon_discount_amount` at `PaymentController::processCoupon()`, the chokepoint every
 * gateway return inherits — because that key has many readers and three of them would break:
 * `PaymentController::getProductStatus()` and `PaiementProPaymentController::getProductStatus()`
 * put it into `user_coupons.amount` where it would become the post-coupon SUBTOTAL, and seventeen
 * display sites build `'-' . coupon_discount_amount . '%'`, two of them inside `whatsapp()` — a
 * message a customer reads, where `-10%` is true today. That review is the reason this class exists
 * at all: the figure is corrected **at the deposit computation and nowhere else**.
 *
 * `orders.coupon_price`, `order_coupon_details.coupon_discount_amount`, `user_coupons.amount` and
 * every printed percentage keep exactly the values they have today. `CLAUDE.md` §2 reserves a
 * material change to what a shopper is charged; this is the one charge the project has already
 * recorded as WRONG, with the amount, so correcting it to the figure the shopper was quoted is the
 * narrowest reading of that reservation rather than a new pricing decision.
 *
 * -------------------------------------------------------------------------------------------------
 * WHERE THE SERVER-DERIVED FIGURE COMES FROM — THE TWO SHAPES, BOTH ALREADY IN THE HANDLER
 * -------------------------------------------------------------------------------------------------
 * Nothing is derived here. Both call sites already hold `$ssAppliedCouponDiscount`, computed for
 * the `applied_discount_amount` column in the same method:
 *
 *   `coupon_info` present   `AppliedCouponDiscount::fromServerCart($response)` — `total_coupon_price`
 *                           off the cart payload the SERVER built, i.e. the sum of
 *                           `CouponBasketAllocator::discountForLine()`. This is the branch the live
 *                           web route always takes, because `PaymentController::processOrder()`
 *                           merges a `coupon_info` in before either handler runs.
 *   otherwise               `(float) $apply_coupon['amount']` — that handler's own
 *                           `Api\ApiController::apply_coupon()` answer.
 *
 * Neither can be posted. `$coupon_price` on the first branch IS request-writable (`GAP-413`), which
 * is the second reason not to charge from it: a shopper who posts a large
 * `coupon_info.coupon_discount_amount` lowers their own deposit. That lever is closed here as a
 * side effect, and {@see \Tests\Feature\Commerce\PartialPaymentDepositCouponBasisTest} drives it.
 *
 * THE FALLBACK IS TODAY'S FIGURE, NOT ZERO. A null or unreadable applied figure means no writer
 * established one — the `cartlist`-nested `coupon_info` arm, which no test drives and where the
 * top-level `coupon_code` the cart builders price is empty by construction. Returning 0.0 there
 * would stop subtracting a discount that WAS granted and raise that deposit by the whole coupon;
 * returning the handler's existing figure leaves those orders charged exactly as they are now.
 */
final class PartialPaymentDepositCoupon
{
    /**
     * The `coupon_price` component for `PartialPaymentsController::ManageDeposit()`.
     *
     * @param  mixed  $serverApplied   `$ssAppliedCouponDiscount`, or null where no writer set it.
     * @param  mixed  $handlerFigure   the handler's own `$coupon_price` — today's behaviour, used
     *                                 only when there is no server-derived figure at all.
     * @return mixed                   the component to merge; the handler's own value unchanged
     *                                 when nothing better exists, so the fallback cannot introduce
     *                                 a type the module has not already been handed.
     */
    public static function componentFor($serverApplied, $handlerFigure)
    {
        if ($serverApplied === null || ! is_numeric($serverApplied)) {
            return $handlerFigure;
        }

        /*
         * Floored for the reason `AppliedCouponDiscount::capFor()` floors its own answer: a
         * negative discount is not a discount, and `$deposit_price -= $coupon_price` with a
         * negative component would ADD to the charge.
         */
        return max(0.0, (float) $serverApplied);
    }
}
