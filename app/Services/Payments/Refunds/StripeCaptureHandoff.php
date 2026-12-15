<?php

namespace App\Services\Payments\Refunds;

/**
 * HOW STRIPE'S OWN CAPTURE IDENTIFIER REACHES THE ORDER — `P04-P6-05`, axis B.
 * =================================================================================================
 *
 * THE MECHANISM IS {@see CaptureHandoff}'S AND IS NOT REPEATED HERE. That class holds the three
 * agreements, the single-use rule, the `capture_state = unknown` decision and the reason the
 * reference travels in the server session rather than in the return URL — all of which are rules
 * about refunds in general and were written for this rail first. This file is the Stripe-specific
 * half: the two values, and the measurement that made closing axis B possible for Stripe at all.
 *
 * {@see RefundDriverRegistry} measured why this platform had no refund rail, and the finding was
 * NOT a missing SDK: *"A ∩ B = ∅ ... not one of the ten gateways whose refund contract is in this
 * repository records the provider's own capture identifier."* `RefundDriver` rule 1 is absolute
 * about why that mattered — a refund names the capture in the PROVIDER's identifier, and what the
 * storefront rails record instead is `checkout:<nonce>`, this server's own uuid, which names no
 * payment at Stripe. A driver written without closing that gap would have had nothing to pass as
 * `payment_intent` or `charge`.
 *
 * THE CLOSURE NEEDED NO NEW CONVERSATION WITH STRIPE. Measured by reading
 * `PaymentService::processStripe()`: that method calls `\Stripe\Checkout\Session::create()` and
 * holds the created session in `$data` — so `cs_...`, **Stripe's own identifier**, is already in
 * this server's hands at INITIATION. It was being used for one thing (`$data->url`, the redirect)
 * and then dropped. Nothing is asked of the provider here and nothing is invented: a value Stripe
 * minted is kept instead of discarded.
 *
 * STRIPE WILL ALSO SUBSTITUTE `{CHECKOUT_SESSION_ID}` INTO A `success_url`, and that is the
 * spelling a reader expects. It is refused for the reason {@see CaptureHandoff} gives for every
 * gateway: a value arriving in the shopper's redirect is caller-supplied, and this one decides
 * which Stripe payment a later refund takes money back from.
 *
 * THERE IS NO STRIPE CAPTURE VERIFIER IN THIS PLATFORM — measured: `PaymentVerificationService`
 * has no `stripe` arm and `CaptureVerifierRegistry` holds only Paytm — which is why the row this
 * writes is `unknown` and {@see StripeRefundDriver} asks Stripe itself before it refunds anything.
 */
class StripeCaptureHandoff extends CaptureHandoff
{
    /**
     * `orders.payment_type` for this rail, exactly as `PaymentService::process()`'s `case` label
     * spells it and therefore as the column stores it.
     */
    public const GATEWAY = 'stripe';

    /** Where the initiation leaves the reference for the return leg to find. */
    public const SESSION_KEY = 'ss_stripe_capture_reference';

    public function gateway(): string
    {
        return self::GATEWAY;
    }

    protected function sessionKey(): string
    {
        return self::SESSION_KEY;
    }
}
