<?php

namespace App\Services\Payments\Refunds;

/**
 * WHAT A PROVIDER SAID ABOUT A REFUND — and the type that makes the owner's sentence
 * *"Never label an approved request as refunded before genuine settlement evidence exists"*
 * **unexpressible** rather than merely forbidden.
 * =================================================================================================
 *
 * THE WHOLE POINT IS THE CONSTRUCTOR. `settled()` is the only way to a settled outcome and it
 * REFUSES an empty provider reference, so there is no sequence of calls that produces
 * *"refunded, evidence unknown"*. A `bool $succeeded` would have had one, and `GatewayReference`'s
 * own docblock records what a boolean costs on a money path in this codebase: *"the three honest
 * capture states. A boolean would have to lie about one of them."* The same argument, the same
 * direction, one layer along.
 *
 * FOUR STATES, and each exists because a real answer has that shape:
 *
 *   `SETTLED`     the provider confirmed the refund and named it. This is the ONLY state that may
 *                 become `order_refunds.refund_status = 'Refunded'`.
 *   `PENDING`     the provider ACCEPTED the refund and has not confirmed settlement. Common, and
 *                 **not** settlement: it stays `Accept`. A provider that answers this way needs a
 *                 refund webhook, and `routes/` has none.
 *                 **THIS NOTE CLAIMED SUCH AN OUTCOME "GOES ON APPEARING IN
 *                 `RefundIntegrityService::awaitingSettlement()`", AND IT APPEARS ON NO SCREEN**
 *                 (`F6`(b) of the second authorization review). That method has no production
 *                 caller and no view -- measured tree-wide: its own declaration, two docblock
 *                 mentions, and tests. It is the *subject* D-15 condition 6's "pending review" half
 *                 needed in code, which is a real and stated thing; it is not a surface anybody
 *                 looks at, and a reader of this note would have believed a merchant could see such
 *                 a refund. A `PENDING` outcome is visible today only in the log line
 *                 `settlementStatusFor()` writes.
 *   `REJECTED`    the provider was reachable and said no. A definite refusal, so a retry is wrong.
 *   `UNAVAILABLE` nothing authoritative was learned: no credential, unreachable, unparseable, or
 *                 no driver. **The money may or may not have moved**, which is why this is not
 *                 `REJECTED`. The same distinction `GatewayReference::UNKNOWN` draws.
 *
 * `reason` IS FOR A HUMAN AND IS NOT A STATUS. Collapsing "no credential is configured" and "the
 * provider rejected the amount" into one answer is what a merchant cannot act on, and this
 * repository keeps re-finding that a refusal nobody can read is the trap (`GAP-316`).
 *
 * IMMUTABLE, and `final`: an outcome that can be edited after the call is a settlement claim
 * anybody downstream can write.
 */
final class RefundOutcome
{
    public const SETTLED = 'settled';
    public const PENDING = 'pending';
    public const REJECTED = 'rejected';
    public const UNAVAILABLE = 'unavailable';

    private function __construct(
        public readonly string $state,
        public readonly ?string $providerReference,
        public readonly string $reason,
        public readonly ?int $settledMinorUnits = null,
        public readonly ?string $currencyCode = null,
    ) {
    }

    /**
     * The provider confirmed it, and named it.
     *
     * @throws \InvalidArgumentException when the evidence is absent. Deliberately a throw and not
     *         a degraded outcome: a caller that reaches here without a reference has a bug, and
     *         answering `UNAVAILABLE` would hide it behind a plausible state. The owner's sentence
     *         is about what may be LABELLED refunded, so the label is what is guarded.
     */
    public static function settled(
        string $providerReference,
        int $settledMinorUnits,
        string $currencyCode,
        string $reason = ''
    ): self {
        if (trim($providerReference) === '') {
            throw new \InvalidArgumentException(
                'A settled refund must carry the provider\'s own reference. I6: "Never label an '
                . 'approved request as refunded before genuine settlement evidence exists."'
            );
        }

        if ($settledMinorUnits <= 0) {
            throw new \InvalidArgumentException(
                'A settled refund must carry the amount the provider settled, in minor units. A '
                . 'zero or negative settlement is not evidence of one.'
            );
        }

        /*
         * `GAP-1110` -- AN EMPTY CURRENCY WAS ACCEPTED, AND THE GATE THAT COMPARES CURRENCIES HAS
         * TO BE ABLE TO TELL "NO EXPECTATION" FROM "NO ANSWER".
         *
         * `settled('re_1', 100, '')` used to construct, so an outcome could assert a settlement
         * while naming no denomination at all -- and `RefundIntegrityService::settlementDisagreement()`
         * would then have to choose between reading the absence as agreement (the dangerous
         * direction: `RefundDriver` rule 3 requires a currency REFUSAL rather than a conversion,
         * because `StoreCurrencyConversionService` really does leave two records of one payment in
         * different denominations) and refusing every driver that forgets it. Refusing at
         * construction is the same argument this method already makes for the provider reference:
         * a caller that reaches here without the evidence has a bug, and a degraded outcome would
         * hide it behind a plausible state.
         *
         * NOT A FORMAT CHECK. ISO 4217 is three letters today and this does not police that -- a
         * provider that answers something else is a disagreement for the gate to name, not an
         * exception here. What is refused is the ABSENCE.
         */
        if (trim($currencyCode) === '') {
            throw new \InvalidArgumentException(
                'A settled refund must name the currency the provider settled in. I6 requires a '
                . 'refund to respect "original captured payments, currency": an unnamed currency '
                . 'cannot be compared with the capture\'s, and reading its absence as agreement is '
                . 'how a settlement in the wrong denomination would label this refund.'
            );
        }

        return new self(self::SETTLED, trim($providerReference), $reason, $settledMinorUnits, trim($currencyCode));
    }

    /** Accepted, not confirmed. A reference is optional because some providers issue one later. */
    public static function pending(string $reason, ?string $providerReference = null): self
    {
        return new self(self::PENDING, $providerReference, $reason);
    }

    public static function rejected(string $reason, ?string $providerReference = null): self
    {
        return new self(self::REJECTED, $providerReference, $reason);
    }

    public static function unavailable(string $reason): self
    {
        return new self(self::UNAVAILABLE, null, $reason);
    }

    /**
     * May a caller record `order_refunds.refund_status = 'Refunded'` on this?
     *
     * The single predicate the settlement door asks, so there is one place to read rather than a
     * string comparison repeated at each call site — which is how `payment_status` ended up with
     * two vocabularies in this schema.
     */
    public function isGenuineSettlement(): bool
    {
        return $this->state === self::SETTLED
            && $this->providerReference !== null
            && trim($this->providerReference) !== '';
    }
}
