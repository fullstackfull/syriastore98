<?php

namespace App\Services\Payments\Refunds;

/**
 * THE TWO QUESTIONS A STRIPE REFUND NEEDS ASKED, AS A SEAM — so that `StripeRefundDriver` can be
 * driven in a test WITHOUT A SINGLE BYTE LEAVING THIS SERVER.
 * =================================================================================================
 *
 * THIS IS NOT ARCHITECTURE FOR ITS OWN SAKE, IT IS A MEASURED HAZARD IN THIS CONTAINER. CLAUDE.md
 * records it as a property of the machine rather than of one review: `https_proxy` is set, a
 * payment provider's host is not in `no_proxy`, and *"a lane acting on it drove a gateway route
 * with a valid plan id, so every run really sent a probe and a fake credential to"* a live
 * provider. A driver that reached for `\Stripe\StripeClient` directly could not be tested at all
 * without either that egress or a fabricated response, and `I6`'s own sentence forbids the second:
 * *"Missing credentials or provider capabilities are genuine dependencies, not authorization to
 * fabricate functionality."*
 *
 * So the provider conversation is ONE interface with TWO methods, the real implementation is a thin
 * wrapper over the installed `stripe/stripe-php` (the provider's own documented contract, which is
 * why writing against it invents nothing), and the tests bind a fake. The fake answers what the
 * SDK's documented shapes answer and nothing else, so the driver's logic is exercised in full.
 *
 * PLAIN ARRAYS RATHER THAN SDK OBJECTS, deliberately. `\Stripe\Checkout\Session` and
 * `\Stripe\Refund` are magic-property objects; a fake that returned them would be asserting the
 * SDK's internals rather than the field set this rail depends on. The keys below ARE the contract,
 * they are the ones Stripe's API reference names, and a missing key is read as absent by the driver
 * rather than assumed.
 *
 * EVERY FAILURE IS AN EXCEPTION, NOT A RETURN VALUE. An unreachable provider, a rejected
 * credential, an unparseable answer: the driver catches `\Throwable` and answers
 * `RefundOutcome::unavailable()`, which is `RefundDriver` rule 6 — *"says UNAVAILABLE rather than
 * guessing"* — and the state whose whole meaning is *"the money may or may not have moved"*.
 */
interface StripeRefundApi
{
    /**
     * What Stripe says about the capture a Checkout Session produced.
     *
     * @param  string  $secretKey  the store's own Stripe secret, read from its settings — the SAME
     *                             read `PaymentService::processStripe()` charges with, so a refund
     *                             is made from the account the charge was made to
     * @param  string  $checkoutSessionId  Stripe's `cs_...`, recorded at initiation by
     *                                     {@see StripeCaptureHandoff}
     * @return array{payment_intent: ?string, payment_status: ?string, amount_total: ?int, currency: ?string}
     *
     * @throws \Throwable when Stripe cannot be asked or does not answer
     */
    public function capture(string $secretKey, string $checkoutSessionId): array;

    /**
     * Take money back from one payment intent.
     *
     * @param  int     $amountInMinorUnits  the capture currency's smallest unit — Stripe's own
     *                                      convention, which is why the amount is never a float
     * @param  string  $idempotencyKey      derived from the refund row and its order; see
     *                                      `RefundDriver` rule 2. Sent as Stripe's own
     *                                      `Idempotency-Key`, because a platform-side guard cannot
     *                                      undo a call the provider has already accepted
     * @return array{id: ?string, status: ?string, amount: ?int, currency: ?string}
     *
     * @throws \Throwable when Stripe cannot be asked or does not answer
     */
    public function refund(
        string $secretKey,
        string $paymentIntentId,
        int $amountInMinorUnits,
        string $idempotencyKey
    ): array;
}
