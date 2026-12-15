<?php

namespace App\Services\Payments\Refunds;

/**
 * HOW BRAINTREE'S OWN TRANSACTION IDENTIFIER REACHES THE ORDER — `P04-P6-05`, axis B, the SECOND
 * rail.
 * =================================================================================================
 *
 * THE MECHANISM IS {@see CaptureHandoff}'S. This file is the Braintree-specific half: the two
 * values, and the measurement that says Braintree can have a rail at all.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE MEASUREMENT, AND IT IS THE STRIPE SHAPE WITH THE LEGS SWAPPED
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `RefundDriverRegistry` listed `Braintree` under `CONTRACT_WITHOUT_A_CAPTURE_REFERENCE`: the SDK
 * `braintree/braintree_php` is a composer dependency, so the refund contract is here, and no
 * provider capture identifier was recorded. Read `PaymentService::processBraintree()` and that is
 * true of the INITIATION leg — it mints a `clientToken`, which identifies a browser session and no
 * payment at all, and redirects.
 *
 * **BUT THE CAPTURE IS NOT MADE AT INITIATION FOR THIS GATEWAY. IT IS MADE ON THE RETURN, BY THIS
 * SERVER, AND THE IDENTIFIER WAS BEING THROWN AWAY ONE LINE LATER.**
 * `BraintreeController::storeGetBraintreeStatus()` calls
 * `$gateway->transaction()->sale([... 'options' => ['submitForSettlement' => True]])` and, on
 * success, uses NOTHING from the answer: it returns `['success' => true, 'return_url' => ...]` and
 * discards `$result->transaction->id`, which is **Braintree's own identifier for the money it has
 * just taken** — a stronger reference than Stripe's `cs_`, because it names the transaction itself
 * rather than a checkout session a driver has to resolve first.
 *
 * So this rail is closed the same way Stripe's was and in the only way `I6` allows: by keeping a
 * value the provider gave this server, not by inventing one and not by asking the provider
 * anything new.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THE SESSION STILL CARRIES IT, WHEN THE CAPTURE AND THE ORDER ARE IN THE SAME SERVER REQUEST
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * THEY ARE NOT. `storeGetBraintreeStatus()` answers **JSON** — `{"success":true,"return_url":...}`
 * — and the shopper's browser then navigates to `store.payment.status`
 * (`PaymentController::getProductStatus`), which is what writes the order. Two requests, one
 * session. That is the same two-leg shape the base class was built for, and the three agreements
 * it enforces are not redundant here: a shopper who pays by card, abandons the redirect, and then
 * completes a cash-on-delivery checkout in the same browser would otherwise have a real Braintree
 * transaction id bound to an order the merchant is collecting cash for.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE CAPITALISATION IS THE ONE TRAP HERE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `PaymentService::process()`'s own `case` label is `Braintree`, so `orders.payment_type` stores it
 * capitalised, while {@see gateway()} must answer lower-case: it is compared against a
 * `strtolower()`ed column in {@see CaptureHandoff::disagreement()} and it is the registry key,
 * which `RefundDriverRegistry::normalise()` lower-cases. A capital here would make every bind
 * refuse with *"the order was not paid through this gateway"* — a refusal that reads like a
 * security finding and is a typo. `BraintreeGatewayRefundTest` asserts both halves against the
 * real `case` label.
 */
class BraintreeCaptureHandoff extends CaptureHandoff
{
    /**
     * LOWER-CASE, and `orders.payment_type` stores `Braintree`. See the class note: the comparison
     * and the registry both normalise, and this is the normalised form.
     */
    public const GATEWAY = 'braintree';

    /** Its own key. Two rails sharing one would hand a `cs_` to a Braintree return. */
    public const SESSION_KEY = 'ss_braintree_capture_reference';

    public function gateway(): string
    {
        return self::GATEWAY;
    }

    protected function sessionKey(): string
    {
        return self::SESSION_KEY;
    }
}
