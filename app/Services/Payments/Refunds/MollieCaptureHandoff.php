<?php

namespace App\Services\Payments\Refunds;

/**
 * HOW MOLLIE'S OWN PAYMENT IDENTIFIER REACHES THE ORDER — `P04-P6-05`, axis B, the THIRD rail.
 * =================================================================================================
 *
 * THE MECHANISM IS {@see CaptureHandoff}'S. This file is the Mollie-specific half: the two values,
 * and the measurement that says Mollie can have a rail at all.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE MEASUREMENT — AND THIS ONE IS DIFFERENT FROM BOTH RAILS BEFORE IT
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Stripe's identifier had to be kept, and Braintree's had to be caught on the other leg. MOLLIE'S
 * WAS ALREADY BEING PERSISTED — `PaymentService::processMollie()` has, for as long as it has
 * existed, called `session()->put('mollie_payment_id', $payment->id)`. That is Mollie's own `tr_…`,
 * the identifier of the payment the shopper is about to make, written into the server session at
 * initiation, exactly where Stripe's rail puts its own.
 *
 * **AND NO STOREFRONT PATH READS IT.** Measured over `app/`, `routes/`, `resources/` and
 * `packages/`: seven sites write that key and the only READER is
 * `MolliePaymentController::getPaymentStatus()` — the PLAN purchase path, which writes its own
 * value on its own initiation leg and polls Mollie with it. Nothing on the storefront return reads
 * it, and `processMollie()`'s own P4-F143 comment names the use it was meant for — *"polling the
 * payment with the id this method already stores as `mollie_payment_id` below. The material exists;
 * it is simply unread on the storefront return."* So the blocking half of `RefundDriverRegistry`'s
 * axis B was, for Mollie, neither a missing identifier nor a wrong leg: it was an identifier
 * persisted on one path and never read on the other. That is the third distinct way axis B can read
 * as empty, and it is the cheapest one to miss, because a `grep` for the provider's id finds a
 * written line that looks like the rail already exists.
 *
 * THE OLD KEY IS LEFT EXACTLY WHERE IT IS, AND NOT REUSED. {@see SESSION_KEY} is this rail's own,
 * written beside it by `remember()`. Three reasons, and the first is not style:
 *
 *   - **`mollie_payment_id` IS SHARED BY TWO FEATURES ALREADY.** The storefront initiation and the
 *     plan initiation write the same entry, and the plan return `forget()`s it. The single-use
 *     `forget()` in {@see CaptureHandoff::bindToOrder()} would therefore delete a value the plan
 *     path expects to find, and a plan purchase would refuse because a shopper had looked at a
 *     storefront checkout. (THE CONVERSE IS NOT A DEFECT, and was checked rather than assumed: a
 *     storefront-written `tr_…` presented to the plan return is refused by
 *     `PlanPurchaseIntent::consumeForPlanBinding()`, which requires a recorded purchase intent for
 *     that exact reference. The shared key is not an activation vector.)
 *   - The handoff record carries three things the bare id does not — the store, the checkout nonce
 *     and the moment — which are {@see CaptureHandoff}'s three agreements.
 *   - P4-F143 may still want the raw id for a finality poll that has nothing to do with refunds.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT MOLLIE'S REFUND CONTRACT LOOKS LIKE, AND THE TWO THINGS THAT MAKE IT UNLIKE THE OTHERS
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *  1. **A MOLLIE REFUND IS ASYNCHRONOUS.** `queued`, `pending`, `processing`, then `refunded`. So a
 *     refund Mollie has just accepted is `RefundOutcome::PENDING` and NOT `SETTLED` — see
 *     {@see MollieRefundDriver} — which is the first rail here where the normal successful answer
 *     is not a settlement. `I6`: *"Never label an approved request as refunded before genuine
 *     settlement evidence exists."*
 *  2. **MOLLIE WILL LET A MERCHANT REFUND MORE THAN THE CAPTURE.** `amountRemaining` is documented
 *     by the SDK as *"for some payment methods this amount can be higher than the payment amount"*,
 *     for reimbursing return postage. It is therefore a PERMISSION and not a ceiling, and the
 *     driver does not use it as one.
 *
 * The lower-case spelling is not a trap here, as it was for Braintree: `PaymentService::process()`'s
 * own `case` label is `mollie` and `PaymentController::getValidPaymentTypes()` lists it lower-case,
 * so {@see gateway()} matches the column as stored. `MollieGatewayRefundTest` asserts that against
 * the real list rather than trusting this sentence.
 */
class MollieCaptureHandoff extends CaptureHandoff
{
    /** `orders.payment_type` stores exactly this, already lower-case. */
    public const GATEWAY = 'mollie';

    /**
     * Its own key, and NOT the pre-existing `mollie_payment_id`. See the class note: that one has a
     * named future reader (P4-F143) and this one is forgotten on every return, whatever the verdict.
     */
    public const SESSION_KEY = 'ss_mollie_capture_reference';

    public function gateway(): string
    {
        return self::GATEWAY;
    }

    protected function sessionKey(): string
    {
        return self::SESSION_KEY;
    }
}
