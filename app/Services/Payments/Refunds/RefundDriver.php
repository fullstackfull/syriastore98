<?php

namespace App\Services\Payments\Refunds;

/**
 * ONE PROVIDER'S REFUND RAIL — the owner's `I6` ruling of 2026-12-02, verbatim:
 *
 *   *"Gateway refunds remain part of the product completion objective. **Do NOT record blanket
 *   owner-approved deferral.** Implement supported refund rails through the existing financial
 *   architecture. Respect provider capabilities, original captured payments, currency, partial
 *   refunds, idempotency, authorization and confirmed provider settlement. **Never label an
 *   approved request as refunded before genuine settlement evidence exists.** Missing credentials
 *   or provider capabilities are genuine dependencies, not authorization to fabricate
 *   functionality. Mandatory independent financial review applies."*
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THIS IS THE SIBLING OF `CaptureVerifier`, DELIBERATELY AND SHAPE FOR SHAPE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The ruling says *"through the existing financial architecture"*, and the architecture already has
 * exactly this problem solved once, for the other direction of the same money:
 * `App\Services\Payments\Reconciliation\CaptureVerifier` + `CaptureVerifierRegistry` answer *"which
 * providers can be asked authoritatively"*, with a registry that is **short on purpose** and a
 * stated rule that a provider joins it only when an implementation meets the whole contract WITH
 * EVIDENCE. A refund rail is the same question with the arrow reversed, so it is the same shape:
 * one interface, one registry, one place where a provider becomes supported.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT AN IMPLEMENTATION MUST MEET — ALL OF IT, because the thing on the other side is a customer's
 * money leaving a merchant's account with nobody's browser in the loop
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *  1. **IT NAMES THE ORIGINAL CAPTURED PAYMENT, IN THE PROVIDER'S OWN IDENTIFIER.** Not an order
 *     id, not `orders.product_order_id`, and never an encrypted id: `APP_KEY` is in this
 *     repository's git history and unrotated, so `Crypt::encrypt()` here is an ENCODING, not a
 *     control, and an encrypted identifier in a request is forgeable. The capture reference is
 *     read from `order_gateway_references`, which is the platform's only durable record of what a
 *     gateway said, and it must be a reference THAT PROVIDER minted — see
 *     {@see RefundDriverRegistry} for the measurement of which rails actually have one.
 *
 *  2. **IT IS IDEMPOTENT ON A KEY DERIVED FROM THE REFUND ROW AND ITS ORDER**, so a retry, a double
 *     click and a replayed POST are one refund at the provider. `order_refunds.id` + `order_id` +
 *     the amount in minor units is the whole of the identity; nothing in it comes from request
 *     input. Where the provider offers its own idempotency header (Stripe's `Idempotency-Key` is
 *     the canonical one) the driver MUST send it, because a platform-side guard cannot undo a call
 *     the provider already accepted.
 *
 *  3. **IT REFUSES A CURRENCY DISAGREEMENT RATHER THAN CONVERTING.** The capture's currency is the
 *     only currency a refund may be made in. `StoreCurrencyConversionService` rewrites an order's
 *     columns and `orders.currency_code` without touching `store_order_financials`, so the two
 *     records of one payment genuinely can be in different denominations — `amountActuallyPaid()`
 *     already logs `Log::critical` for exactly that, and a refund driver that converted would turn
 *     that recorded hazard into money.
 *
 *  4. **IT REPORTS PARTIAL-REFUND SUPPORT HONESTLY.** A provider that cannot refund part of a
 *     capture must say so through {@see supportsPartialRefund()}, so the door refuses a partial
 *     request instead of silently refunding the whole capture.
 *
 *  5. **IT NEVER REPORTS SETTLEMENT WITHOUT THE PROVIDER'S OWN CONFIRMATION.** The owner's
 *     sentence is *"Never label an approved request as refunded before genuine settlement evidence
 *     exists"*, and {@see RefundOutcome} cannot be constructed as settled without a provider
 *     reference. An accepted-but-asynchronous refund is `PENDING`, not settled; a provider that
 *     answers asynchronously additionally needs a webhook route, and `routes/` has none — which is
 *     a dependency, recorded in `RefundIntegrityService::gatewayRequirements()`.
 *
 *  6. **IT SAYS `UNAVAILABLE` RATHER THAN GUESSING.** A missing credential, an unreachable
 *     endpoint, an unparseable answer: each is a refusal with a reason, never an assumed success
 *     and never an assumed failure. *"Missing credentials or provider capabilities are genuine
 *     dependencies, not authorization to fabricate functionality."*
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * A PROVIDER WITH NO IMPLEMENTATION HAS NO DRIVER, AND THAT IS A **STATE**, NOT A GAP TO PAPER OVER
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `CaptureVerifier`'s docblock says this of its own direction and it is the same rule here. The
 * registry is where it is decided, in one place, with the measurement that decided it.
 */
interface RefundDriver
{
    /**
     * The payment type this driver refunds, exactly as `orders.payment_type` stores it.
     *
     * Compared against the registry's own key by {@see RefundDriverRegistry::for()}, so a driver
     * registered under the wrong key is treated as no driver rather than trusted — the same guard,
     * for the same reason, as `CaptureVerifierRegistry::for()`.
     */
    public function paymentType(): string;

    /** Whether this provider's refund API can refund part of a capture. */
    public function supportsPartialRefund(): bool;

    /**
     * Refund `$amountInMinorUnits` of the capture `$captureReference` names.
     *
     * @param  string  $captureReference  the PROVIDER's own identifier for the original capture,
     *                                    read from `order_gateway_references`
     * @param  int     $amountInMinorUnits the amount, in the capture currency's smallest unit
     * @param  string  $currencyCode       ISO 4217, from the capture — never from a request
     * @param  string  $idempotencyKey     derived from the refund row and its order; see rule 2
     */
    public function refund(
        string $captureReference,
        int $amountInMinorUnits,
        string $currencyCode,
        string $idempotencyKey
    ): RefundOutcome;
}
