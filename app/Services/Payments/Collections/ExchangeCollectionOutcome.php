<?php

namespace App\Services\Payments\Collections;

use App\Services\PaymentVerificationResult;

/**
 * `J330` — WHAT A PROVIDER SAID ABOUT A PAYMENT **FROM** A CUSTOMER, and the type that makes the
 * owner's sentences *"Verify authoritative payment confirmation"* and *"Do not treat an obligation
 * as collected merely because it was recorded"* **unexpressible** rather than merely forbidden.
 * =================================================================================================
 *
 * This is `RefundOutcome` pointed the other way, and it is deliberately the same shape, because the
 * property that matters is the same one: **the constructor is private and `settled()` is the only
 * way to a settled outcome, and it REFUSES an empty provider reference** — so there is no sequence
 * of calls anywhere in this application that produces *"collected, evidence unknown"*. A
 * `bool $paid` would have had one.
 *
 * `App\Services\ExchangeDifferenceCollection` asks exactly one predicate of this type,
 * {@see isGenuineSettlement()}, before it writes `state = settled`, and there is no other code path
 * to that state. So *"settled is unreachable without a provider reference"* is a property of the
 * TYPE SYSTEM here rather than of anybody's discipline — which is the distinction the owner's
 * ruling draws when it says *"Do not treat an obligation as collected merely because it was
 * recorded."*
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * FOUR STATES, AND EACH EXISTS BECAUSE A REAL ANSWER HAS THAT SHAPE
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   `SETTLED`     the provider confirmed the payment and named it. The ONLY state that may become
 *                 `exchange_payment_requests.state = 'settled'`, and therefore the only one that may
 *                 move `order_exchanges.settlement_state` to `settled`.
 *   `PENDING`     the provider ACCEPTED the payment and has not confirmed it. Common with
 *                 bank-redirect and wallet methods, and **not** settlement: the request stays
 *                 `accepted` and the shopper keeps seeing an honest awaiting-payment state. A
 *                 provider that answers this way needs a webhook, and `routes/` has none — which
 *                 `RefundIntegrityService::gatewayRequirements()` already records for the opposite
 *                 direction and is equally true here.
 *   `REJECTED`    the provider was reachable and said no. A definite refusal, so a retry with the
 *                 same instrument is wrong and the request stays open for a different one.
 *   `UNAVAILABLE` nothing authoritative was learned: no credential, unreachable, unparseable, or no
 *                 driver at all. **The money may or may not have moved**, which is why this is not
 *                 `REJECTED` — the same distinction `GatewayReference::UNKNOWN` and
 *                 `PaymentVerificationResult::UNVERIFIABLE` both draw, and the reason neither may
 *                 be read as success.
 *
 * `reason` IS FOR A HUMAN AND IS NOT A STATUS. Collapsing *"no credential is configured"* and *"the
 * provider declined the card"* into one answer is what a merchant and a shopper cannot act on, and
 * this repository keeps re-finding that a refusal nobody can read is the trap (`GAP-316`).
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * `fromVerification()` IS THE SEAM ONTO THE EXISTING APPROVED PAYMENT ARCHITECTURE
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The ruling says *"Use the existing approved payment architecture"*, and this platform's answer to
 * *"did a gateway really take this money"* is already written: `PaymentVerificationService` returns
 * a {@see PaymentVerificationResult} whose three outcomes are the three above minus the pending
 * case, and `GatewayReference` holds the capture's own identifier. {@see fromVerification()}
 * translates the pair, so a gateway return or webhook that already produces a verification can
 * confirm an exchange collection **without any gateway-specific code in the collection service**,
 * and nothing has to re-derive *"was this paid"* a second time. A second answer to one question is
 * the mistake `OrderExchange`'s §3 docblock records about the credit.
 *
 * **IT CANNOT UPGRADE A VERIFICATION.** `PaymentVerificationResult::isVerified()` is the only route
 * into `SETTLED` through this factory, and even then only with a non-empty provider reference: a
 * VERIFIED result with no reference is `UNAVAILABLE` with a reason saying so, not a settlement.
 * `PaymentVerificationResult`
 * carries amounts but no provider identifier, so the reference has to come from the caller — from
 * `order_gateway_references`, which is *"the only durable record of what a gateway said"* — and a
 * caller that has no reference has nothing to bind the payment to.
 *
 * IMMUTABLE, and `final`: an outcome that can be edited after the call is a settlement claim
 * anybody downstream can write. `RefundOutcome`'s own words, and the same reason.
 */
final class ExchangeCollectionOutcome
{
    public const SETTLED = 'settled';
    public const PENDING = 'pending';
    public const REJECTED = 'rejected';
    public const UNAVAILABLE = 'unavailable';

    private function __construct(
        public readonly string $state,
        public readonly ?string $providerReference,
        public readonly string $reason,
        public readonly ?string $provider = null,
        public readonly ?int $settledMinorUnits = null,
        public readonly ?string $currencyCode = null,
    ) {
    }

    /**
     * The provider confirmed it, named it, and said how much in which currency.
     *
     * @param  string  $providerReference  the PROVIDER's own identifier for the capture. Never an
     *         order id and never an encrypted one: `APP_KEY` is in this repository's git history
     *         and unrotated, so `Crypt::encrypt()` here is an encoding, not a control.
     * @param  string  $provider  which gateway. Stored so a reconciler can ask the right provider.
     * @param  int  $settledMinorUnits  what the provider settled, in minor units. The collection
     *         service compares it against the request's own amount and refuses a disagreement, so
     *         this is not decoration.
     *
     * @throws \InvalidArgumentException when any part of the evidence is absent. Deliberately a
     *         throw and not a degraded outcome: a caller that reaches here without the evidence has
     *         a bug, and answering `UNAVAILABLE` would hide it behind a plausible state. The
     *         ruling is about what may be TREATED as collected, so the label is what is guarded.
     */
    public static function settled(
        string $providerReference,
        string $provider,
        int $settledMinorUnits,
        string $currencyCode,
        string $reason = ''
    ): self {
        if (trim($providerReference) === '') {
            throw new \InvalidArgumentException(
                'A settled exchange collection must carry the provider\'s own reference. J330: '
                . '"Verify authoritative payment confirmation. Do not treat an obligation as '
                . 'collected merely because it was recorded."'
            );
        }

        if (trim($provider) === '') {
            throw new \InvalidArgumentException(
                'A settled exchange collection must name the provider that took the money. An '
                . 'unnamed provider cannot be asked to confirm the reference, so the reference is '
                . 'not evidence anybody can check.'
            );
        }

        if ($settledMinorUnits <= 0) {
            throw new \InvalidArgumentException(
                'A settled exchange collection must carry the amount the provider settled, in '
                . 'minor units. A zero or negative settlement is not evidence of one.'
            );
        }

        /*
         * THE CURRENCY IS REFUSED BY ABSENCE, NOT BY FORMAT — `RefundOutcome::settled()`'s
         * `GAP-1110` argument, and it applies identically in this direction. The ruling says
         * "Bind the amount, currency, exchange, original order, merchant and customer", and the
         * service's currency comparison has to be able to tell "no expectation" from "no answer":
         * reading an absent currency as agreement is how a payment taken in the wrong
         * denomination would be recorded as settling this difference, and
         * `StoreCurrencyConversionService` really does leave two records of one payment in
         * different denominations in this codebase.
         *
         * NOT A FORMAT CHECK. ISO 4217 is three letters today and this does not police that: a
         * provider that answers something else is a disagreement for the service to name, not an
         * exception here. What is refused is the ABSENCE.
         */
        if (trim($currencyCode) === '') {
            throw new \InvalidArgumentException(
                'A settled exchange collection must name the currency the provider settled in. '
                . 'J330 requires the collection to bind the currency: an unnamed currency cannot '
                . 'be compared with the exchange\'s, and reading its absence as agreement is how a '
                . 'payment in the wrong denomination would close this obligation.'
            );
        }

        return new self(
            self::SETTLED,
            trim($providerReference),
            $reason,
            trim($provider),
            $settledMinorUnits,
            trim($currencyCode)
        );
    }

    /** Accepted, not confirmed. A reference is optional because some providers issue one later. */
    public static function pending(string $reason, ?string $provider = null, ?string $providerReference = null): self
    {
        return new self(self::PENDING, $providerReference, $reason, $provider);
    }

    public static function rejected(string $reason, ?string $provider = null, ?string $providerReference = null): self
    {
        return new self(self::REJECTED, $providerReference, $reason, $provider);
    }

    public static function unavailable(string $reason, ?string $provider = null): self
    {
        return new self(self::UNAVAILABLE, null, $reason, $provider);
    }

    /**
     * Translate what `PaymentVerificationService` established into what this rail records.
     *
     * The seam onto the existing approved payment architecture — see the class docblock. It can
     * only ever report the verification's own answer or something weaker: a VERIFIED result with no
     * provider reference becomes `UNAVAILABLE`, because there would be nothing to bind the payment
     * to and nothing a reconciler could ask the provider about.
     *
     * @param  string  $provider  the gateway that produced the verification
     * @param  ?string  $providerReference  the capture's own identifier, out of
     *         `order_gateway_references`. `PaymentVerificationResult` carries amounts and no
     *         identifier, which is why it is a separate argument rather than read off the result.
     * @param  int  $minorUnits  what the caller believes was captured, in minor units
     */
    public static function fromVerification(
        PaymentVerificationResult $verification,
        string $provider,
        ?string $providerReference,
        int $minorUnits,
        string $currencyCode
    ): self {
        if ($verification->outcome === PaymentVerificationResult::REJECTED) {
            return self::rejected(
                'the payment provider was reachable and did not confirm this payment: '
                . $verification->reason,
                $provider,
                $providerReference
            );
        }

        if (! $verification->isVerified()) {
            /*
             * UNVERIFIABLE IS NOT REJECTED AND IS CERTAINLY NOT SUCCESS. `PaymentVerificationResult`'s
             * own docblock: *"Treating it as success is exactly the defect being repaired."* The
             * money may have moved, so the request is left open and a human reconciles it against
             * the provider.
             */
            return self::unavailable(
                'whether this payment was taken could not be established: ' . $verification->reason,
                $provider
            );
        }

        if ($providerReference === null || trim($providerReference) === '') {
            return self::unavailable(
                'the gateway confirmed a payment and named no reference for it, so there is '
                . 'nothing to bind this collection to and nothing a reconciler could ask the '
                . 'provider about. Record the capture in order_gateway_references first.',
                $provider
            );
        }

        return self::settled(
            $providerReference,
            $provider,
            $minorUnits,
            $currencyCode,
            'confirmed by ' . $provider . ': ' . $verification->reason
        );
    }

    /**
     * May a caller record this obligation as collected?
     *
     * The single predicate the collection door asks, so there is one place to read rather than a
     * string comparison repeated at each call site — which is how `payment_status` ended up with
     * two vocabularies in this schema.
     */
    public function isGenuineSettlement(): bool
    {
        return $this->state === self::SETTLED
            && $this->providerReference !== null
            && trim($this->providerReference) !== ''
            && $this->provider !== null
            && trim($this->provider) !== ''
            && ($this->settledMinorUnits ?? 0) > 0
            && $this->currencyCode !== null
            && trim($this->currencyCode) !== '';
    }

    /** Log-safe context. Carries the reference, which is the provider's public id, never a credential. */
    public function context(): array
    {
        return [
            'state' => $this->state,
            'provider' => $this->provider,
            'provider_reference' => $this->providerReference,
            'settled_minor_units' => $this->settledMinorUnits,
            'currency_code' => $this->currencyCode,
            'reason' => $this->reason,
        ];
    }
}
