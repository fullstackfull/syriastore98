<?php

namespace App\Services\Payments\Refunds;

use App\Services\GatewayReference;
use App\Services\Payments\StripeMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * BRAINTREE'S REFUND RAIL — the SECOND driver this platform has, and the one that shows what
 * *"respect provider capabilities"* costs when the provider will not do what the merchant asked.
 * =================================================================================================
 *
 * OWNER RULING `I6`, 2026-12-02: *"Implement supported refund rails through the existing financial
 * architecture. Respect provider capabilities, original captured payments, currency, partial
 * refunds, idempotency, authorization and confirmed provider settlement. **Never label an approved
 * request as refunded before genuine settlement evidence exists.** Missing credentials or provider
 * capabilities are genuine dependencies, not authorization to fabricate functionality."*
 *
 * {@see RefundDriver}'s six rules, met — and the awkward ones first:
 *
 *  1. **IT NAMES THE ORIGINAL CAPTURE IN BRAINTREE'S OWN IDENTIFIER, WITH NO HOP AT ALL.** Stripe
 *     needed one (`cs_...` resolved to a payment intent); Braintree's recorded reference IS the
 *     transaction id, because this platform's capture is made by this server on the return leg —
 *     see {@see BraintreeCaptureHandoff} for the measurement. There is correspondingly less to go
 *     wrong and one less provider call in the ordinary path.
 *
 *  2. **IDEMPOTENCY: BRAINTREE OFFERS NO KEY, AND THIS DRIVER DOES NOT PRETEND OTHERWISE.** There
 *     is no idempotency argument in `Braintree\TransactionGateway::refund()` or `::void()`. The key
 *     the executor derives is therefore accepted and not sent — it is not smuggled into a custom
 *     field, because a provider field this platform invents a meaning for is a note, not
 *     idempotency. What exists at the provider is the refundable balance
 *     (`Braintree\Error\Codes::TRANSACTION_REFUND_AMOUNT_IS_TOO_LARGE`, `91521`), which refuses a
 *     refund beyond what the transaction still holds; the platform-side entitlement cap in
 *     `RefundIntegrityService` is what stops a second payout WITHIN that balance. Both halves are
 *     stated in {@see BraintreeRefundApi}'s own docblock so a reader is not left to assume the
 *     stronger of them.
 *
 *  3. **A CURRENCY DISAGREEMENT IS A REFUSAL, NEVER A CONVERSION** — read from Braintree's answer
 *     (`currencyIsoCode`), not from this platform's columns, for the reason
 *     `RefundIntegrityService::amountActuallyPaid()` logs `critical` about:
 *     `StoreCurrencyConversionService` really does leave two records of one payment in different
 *     denominations.
 *
 *  4. **PARTIAL REFUNDS: YES FOR A SETTLED TRANSACTION, AND GENUINELY IMPOSSIBLE BEFORE
 *     SETTLEMENT.** This is the capability clause doing real work. A Braintree transaction cannot
 *     be refunded until it settles (`91506`, `91574`), and this platform's own capture leaves it
 *     `submitted_for_settlement` — so on the DAY of the order the instrument is a **void**, which
 *     Braintree offers for exactly this and which is ALL-OR-NOTHING. Therefore:
 *
 *       settled                                  → `refund(id, amount)`, part or whole
 *       authorized, submitted_for_settlement     → `void(id)`, and ONLY for the whole payment;
 *                                                  a partial request is REJECTED with that reason
 *       settling, settlement_pending             → UNAVAILABLE: mid-settlement at Braintree, where
 *                                                  neither instrument is accepted. A retry later
 *                                                  is right, which is why it is not REJECTED
 *       voided                                   → REJECTED, the money was already given back
 *       anything else                            → REJECTED, there is no capture to refund
 *
 *     {@see supportsPartialRefund()} answers **true**, because the question that method answers is
 *     *"can this provider ever refund part of a capture"* — the executor uses it to refuse a
 *     partial request outright for a provider that never can. Braintree can; the pre-settlement
 *     case is a refusal with a reason the merchant can act on (wait for settlement, or refund the
 *     whole payment), and giving a blanket `false` would deny every legitimate partial refund of a
 *     settled transaction.
 *
 *  5. **SETTLEMENT IS WHAT BRAINTREE SAYS IT IS.** A `refund()` that answers success with a
 *     transaction id and a status of `submitted_for_settlement` or `settled` is a settlement: the
 *     refund transaction exists at the provider and is named. A successful `void()` is also genuine
 *     — the capture is cancelled, so the customer's money is not taken at all — and is recorded as
 *     settled with a reason that SAYS it was a cancellation rather than a refund, because a
 *     merchant reconciling a statement needs to know no refund line will appear on it. Anything
 *     success-but-unnamed is `PENDING`; this platform has no refund webhook, which is a stated
 *     dependency.
 *
 *  6. **`UNAVAILABLE` RATHER THAN A GUESS** for: a reference this platform never recorded, a store
 *     that cannot be resolved from it, missing Braintree credentials, a transaction Braintree will
 *     not return, a mid-settlement transaction, and any throw from the provider conversation.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE CREDENTIAL IS THE CAPTURE'S OWN STORE'S, AND THE CALLER CANNOT CHOOSE IT
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * {@see storeOfCapture()} reads the store id out of `order_gateway_references` by the reference
 * itself, so a wrong-tenant refund is unexpressible rather than merely guarded: there is no
 * parameter on this class that a caller could pass another store through. The same shape, for the
 * same reason, as {@see StripeRefundDriver}.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * `StripeMoney` IS NAMED HERE AND THAT IS PROVENANCE, NOT A LAYERING MISTAKE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `StripeMoney::isZeroDecimal()` and `::toMinorUnits()` hold **ISO 4217 minor-unit arithmetic** and
 * a zero-decimal currency list; the class is called `StripeMoney` because its list was copied out
 * of `PaymentService`'s Stripe arm, which its own docblock records. Braintree speaks major-unit
 * decimal strings, so this driver needs the same two facts in both directions. Renaming that class
 * would edit a live Stripe charging path for a cosmetic reason, which is not this slice's business;
 * naming it here with the reason stated is the smaller debt, and `BraintreeGatewayRefundTest` pins
 * the conversions in both directions so a later rename cannot change an amount silently.
 */
class BraintreeRefundDriver implements RefundDriver
{
    /** Braintree's own transaction states, from `Braintree\Transaction`'s constants. */
    public const STATUS_SETTLED = 'settled';
    public const STATUS_SETTLING = 'settling';
    public const STATUS_SETTLEMENT_PENDING = 'settlement_pending';
    public const STATUS_AUTHORIZED = 'authorized';
    public const STATUS_SUBMITTED_FOR_SETTLEMENT = 'submitted_for_settlement';
    public const STATUS_VOIDED = 'voided';

    /**
     * States in which Braintree accepts a `void` — i.e. the capture has not begun settling.
     *
     * From Braintree's own documented behaviour and consistent with the refusal codes the installed
     * SDK names: a transaction that is already settling is refused by BOTH instruments.
     */
    public const VOIDABLE = [self::STATUS_AUTHORIZED, self::STATUS_SUBMITTED_FOR_SETTLEMENT];

    /** States in which neither instrument is accepted and the answer is "ask again later". */
    public const MID_SETTLEMENT = [self::STATUS_SETTLING, self::STATUS_SETTLEMENT_PENDING];

    public function __construct(private BraintreeRefundApi $api)
    {
    }

    public function paymentType(): string
    {
        return BraintreeCaptureHandoff::GATEWAY;
    }

    public function supportsPartialRefund(): bool
    {
        /* See rule 4 on the class: the question is whether the provider EVER can, and Braintree
           can for a settled transaction. The pre-settlement refusal is made per refund, with its
           own reason, rather than by denying every partial refund this gateway will ever take. */
        return true;
    }

    public function refund(
        string $captureReference,
        int $amountInMinorUnits,
        string $currencyCode,
        string $idempotencyKey
    ): RefundOutcome {
        $reference = trim($captureReference);

        if ($reference === '') {
            return RefundOutcome::unavailable('No capture reference was supplied for this refund.');
        }

        if ($amountInMinorUnits <= 0) {
            return RefundOutcome::unavailable(
                'A refund must name a positive amount in the capture currency\'s smallest unit.'
            );
        }

        if (trim($currencyCode) === '') {
            return RefundOutcome::unavailable(
                'A refund must name the currency of the capture it is taking money back from.'
            );
        }

        $storeId = $this->storeOfCapture($reference);

        if ($storeId === null) {
            return RefundOutcome::unavailable(
                'This platform holds no record of that capture, so it cannot be refunded here.'
            );
        }

        $credentials = $this->credentialsFor($storeId);

        if ($credentials === null) {
            return RefundOutcome::unavailable(
                'No Braintree credentials are configured for the store that took this payment.'
            );
        }

        try {
            $capture = $this->api->capture($credentials, $reference);
        } catch (\Throwable $braintreeCouldNotBeAsked) {
            return $this->unavailableFromAThrow(
                'the transaction could not be read', $reference, $storeId, $braintreeCouldNotBeAsked
            );
        }

        $refusal = $this->captureRefusal($capture, $amountInMinorUnits, $currencyCode);

        if ($refusal !== null) {
            return $refusal;
        }

        $status = strtolower(trim((string) ($capture['status'] ?? '')));

        if (in_array($status, self::VOIDABLE, true)) {
            return $this->cancelInsteadOfRefunding(
                $credentials, $reference, $storeId, $capture, $amountInMinorUnits, $currencyCode
            );
        }

        try {
            $answer = $this->api->refund(
                $credentials,
                $reference,
                $this->providerAmount($amountInMinorUnits, $currencyCode)
            );
        } catch (\Throwable $theRefundCouldNotBeMade) {
            return $this->unavailableFromAThrow(
                'the refund call did not complete', $reference, $storeId, $theRefundCouldNotBeMade
            );
        }

        return $this->outcomeOf($answer, $amountInMinorUnits, $currencyCode, false);
    }

    /**
     * THE PRE-SETTLEMENT PATH — a void, and only for the whole payment.
     *
     * A PARTIAL REQUEST IS REFUSED RATHER THAN ROUNDED UP TO THE WHOLE CAPTURE. Voiding a
     * transaction to satisfy a request for part of it would hand the customer MORE than the
     * merchant approved and leave the order's own entitlement arithmetic describing something that
     * did not happen. The merchant is told the two things they can do about it.
     *
     * @param  array{environment: string, merchant_id: string, public_key: string, private_key: string}  $credentials
     * @param  array{found: bool, status: ?string, amount: ?string, currency: ?string}  $capture
     */
    private function cancelInsteadOfRefunding(
        array $credentials,
        string $reference,
        int $storeId,
        array $capture,
        int $amountInMinorUnits,
        string $currencyCode
    ): RefundOutcome {
        $capturedMinorUnits = $this->capturedMinorUnits($capture, $currencyCode);

        if ($capturedMinorUnits !== null && $amountInMinorUnits < $capturedMinorUnits) {
            return RefundOutcome::rejected(
                'This card payment has not settled at Braintree yet, and a payment that has not '
                . 'settled can only be cancelled in full — Braintree offers no partial '
                . 'cancellation. Either refund the whole payment now, or wait until it has settled '
                . '(usually the next day) and then refund part of it.'
            );
        }

        try {
            $answer = $this->api->void($credentials, $reference);
        } catch (\Throwable $theVoidCouldNotBeMade) {
            return $this->unavailableFromAThrow(
                'the cancellation call did not complete', $reference, $storeId, $theVoidCouldNotBeMade
            );
        }

        return $this->outcomeOf(
            $answer,
            /* The void returns the WHOLE capture, which is what was asked for to reach this line.
               Reporting the asked figure rather than the capture's own keeps the settled amount
               the one the merchant approved; `settlementStatusFor()` compares them and the
               capture's amount is already known to be equal or smaller. */
            $amountInMinorUnits,
            $currencyCode,
            true
        );
    }

    /**
     * WHY THIS CAPTURE MAY NOT BE REFUNDED FOR THE FIGURE ASKED, or null when it may.
     *
     * AGAINST BRAINTREE'S ANSWER AND NOT AGAINST THIS PLATFORM'S COLUMNS, which is the whole value
     * of asking: `orders` records what this server believed it charged, and the only authority on
     * what was captured is the provider.
     *
     * @param  array{found: bool, status: ?string, amount: ?string, currency: ?string}  $capture
     */
    private function captureRefusal(array $capture, int $amountInMinorUnits, string $currencyCode): ?RefundOutcome
    {
        if (empty($capture['found'])) {
            return RefundOutcome::unavailable(
                'Braintree does not return a payment for this order\'s recorded reference, so the '
                . 'refund has nothing to act on.'
            );
        }

        $status = strtolower(trim((string) ($capture['status'] ?? '')));

        if ($status === '') {
            return RefundOutcome::unavailable(
                'Braintree did not say what state this payment is in, so it is not known whether '
                . 'it can be refunded.'
            );
        }

        $captureCurrency = strtoupper(trim((string) ($capture['currency'] ?? '')));
        $asked = strtoupper(trim($currencyCode));

        if ($captureCurrency !== '' && $captureCurrency !== $asked) {
            /* RULE 3. A refusal, never a conversion — see the class note. */
            return RefundOutcome::rejected(
                'The payment was taken in ' . $captureCurrency . ' and the refund was asked in '
                . $asked . '. A refund is only made in the currency the money arrived in.'
            );
        }

        if ($status === self::STATUS_VOIDED) {
            return RefundOutcome::rejected(
                'This payment was already cancelled at Braintree, so the customer was never '
                . 'charged and there is nothing to refund.'
            );
        }

        if (in_array($status, self::MID_SETTLEMENT, true)) {
            /*
             * NEITHER INSTRUMENT IS ACCEPTED IN THIS STATE, so nothing authoritative can be done
             * now and a retry later is the right action — which is `UNAVAILABLE`'s own meaning and
             * not `REJECTED`'s. `RefundOutcome`'s note draws exactly this line.
             */
            return RefundOutcome::unavailable(
                'This payment is in the middle of settling at Braintree (' . $status . '), where '
                . 'it can be neither refunded nor cancelled. Try again once it has settled.'
            );
        }

        if ($status !== self::STATUS_SETTLED && ! in_array($status, self::VOIDABLE, true)) {
            /*
             * DECLINED, FAILED, GATEWAY-REJECTED, AUTHORIZATION EXPIRED. Braintree was reachable
             * and says this transaction never took money, which is a definite answer: a retry is
             * wrong. The raw status is given because the merchant's next step differs between them.
             */
            return RefundOutcome::rejected(
                'Braintree reports that this payment never completed (' . $status . '), so there '
                . 'is no money to give back.'
            );
        }

        $capturedMinorUnits = $this->capturedMinorUnits($capture, $currencyCode);

        if ($capturedMinorUnits !== null && $amountInMinorUnits > $capturedMinorUnits) {
            /*
             * THE PROVIDER'S OWN CEILING, BENEATH THE MERCHANT'S. `RefundIntegrityService` has
             * already capped this figure at the order's entitlement; this is the capture saying
             * what it actually holds, which can be LOWER — a store that converted its currency, an
             * order edited after payment. `I6`: *"Never refund more than the eligible amount
             * actually paid."*
             */
            return RefundOutcome::rejected(
                'The refund is larger than the payment Braintree took for this order.'
            );
        }

        return null;
    }

    /**
     * Braintree's answer, as one of the four honest outcomes.
     *
     * @param  array{success: bool, id: ?string, status: ?string, amount: ?string, currency: ?string, error_code: ?string, message: ?string}  $answer
     * @param  bool  $wasACancellation  so the merchant is told which instrument moved the money;
     *                                  see rule 5 on the class
     */
    private function outcomeOf(
        array $answer,
        int $amountInMinorUnits,
        string $currencyCode,
        bool $wasACancellation
    ): RefundOutcome {
        $providerReference = trim((string) ($answer['id'] ?? ''));

        if (empty($answer['success'])) {
            $code = trim((string) ($answer['error_code'] ?? ''));
            $message = trim((string) ($answer['message'] ?? ''));

            return RefundOutcome::rejected(
                ($wasACancellation
                    ? 'Braintree did not cancel this payment'
                    : 'Braintree did not make this refund')
                . ($message === '' ? '.' : ': ' . $message)
                . ($code === '' ? '' : ' (' . $code . ')'),
                $providerReference === '' ? null : $providerReference
            );
        }

        if ($providerReference === '') {
            /*
             * SUCCESS WITH NO IDENTIFIER IS NOT SETTLEMENT EVIDENCE, and `RefundOutcome::settled()`
             * would throw rather than construct. `PENDING` is the honest state: Braintree said it
             * worked and named nothing, so the money may well have moved and this platform cannot
             * cite it.
             */
            return RefundOutcome::pending(
                'Braintree reported success without naming the transaction, so it cannot be '
                . 'recorded as settled.'
            );
        }

        return RefundOutcome::settled(
            $providerReference,
            $amountInMinorUnits,
            trim((string) ($answer['currency'] ?? '')) !== ''
                ? (string) $answer['currency']
                : $currencyCode,
            $wasACancellation
                ? 'Braintree cancelled the payment before it settled, so the customer is not '
                    . 'charged at all and no refund line will appear on their statement.'
                : 'Braintree confirmed the refund.'
        );
    }

    /**
     * The capture's own amount in minor units, or null when Braintree named NO amount.
     *
     * "UNKNOWN" AND "ZERO" ARE DIFFERENT ANSWERS AND THIS METHOD WAS WRONG ABOUT IT -- found by
     * MUTATION, in the direction that lets money out. The first version ended
     * `return $minorUnits > 0 ? $minorUnits : null;`, whose stated reason was *"a zero would make
     * every refund look larger than the capture and refuse everything"*. That reason is true of an
     * ABSENT amount and false of a numeric `"0.00"`: Braintree really can hold a zero-amount
     * transaction (a card verification is one), and for such a capture *"the refund is larger than
     * the payment Braintree took"* is the CORRECT refusal. Collapsing the two made a zero capture
     * read as "ceiling unknown", which SKIPS the provider ceiling entirely -- so the only guard
     * left was the platform's own entitlement cap, and a refund could have been sent against a
     * payment that took nothing.
     *
     * The mutation that exposed it was `return $minorUnits;`, which SURVIVED all 35 cases. It
     * survived because no case drove a numerically-zero capture, and it was not a weaker
     * implementation but a STRONGER one. That is recorded here rather than quietly corrected,
     * because the lesson is that a surviving mutant is sometimes the right answer:
     * `test_a_zero_amount_capture_is_refused_and_is_not_read_as_unknown` now holds both halves
     * apart.
     *
     * NULL IS STILL "UNKNOWN", for an absent or non-numeric amount: the driver then applies no
     * provider ceiling and the merchant's own entitlement cap binds, which is the honest
     * degradation and does not refuse every refund on a transaction whose amount Braintree did not
     * echo.
     *
     * @param  array{found: bool, status: ?string, amount: ?string, currency: ?string}  $capture
     */
    private function capturedMinorUnits(array $capture, string $currencyCode): ?int
    {
        $amount = trim((string) ($capture['amount'] ?? ''));

        if ($amount === '' || ! is_numeric($amount)) {
            return null;
        }

        $currency = trim((string) ($capture['currency'] ?? '')) !== ''
            ? (string) $capture['currency']
            : $currencyCode;

        /* `toMinorUnits()` floors at 0 for a zero or negative amount, and 0 is a REAL ceiling
           here: a capture that took nothing can be refunded for nothing. */
        return StripeMoney::toMinorUnits($amount, $currency);
    }

    /**
     * The amount as Braintree's API wants it: a major-unit decimal string.
     *
     * TWO DECIMALS, OR NONE FOR A ZERO-DECIMAL CURRENCY. `StripeMoney::isZeroDecimal()` holds the
     * ISO list (see the class note on why that name is here), and a JPY amount written `"1000.00"`
     * would be rejected by Braintree, whose amount has at most as many decimals as the currency.
     * `number_format` with no thousands separator, because `"1,070.00"` is not a number to any
     * payment API.
     */
    private function providerAmount(int $amountInMinorUnits, string $currencyCode): string
    {
        if (StripeMoney::isZeroDecimal($currencyCode)) {
            return (string) $amountInMinorUnits;
        }

        return number_format($amountInMinorUnits / 100, 2, '.', '');
    }

    /**
     * The store whose Braintree account holds this capture.
     *
     * Read from `order_gateway_references` rather than taken as a parameter; see the class note on
     * why that makes a wrong-tenant refund unexpressible. Null when the table is absent (which is
     * production by owner decision) or the reference is not recorded.
     */
    private function storeOfCapture(string $reference): ?int
    {
        if (! GatewayReference::available()) {
            return null;
        }

        $storeId = DB::table(GatewayReference::TABLE)
            ->where('gateway', $this->paymentType())
            ->where('reference', $reference)
            ->orderByDesc('id')
            ->value('store_id');

        return is_numeric($storeId) && (int) $storeId > 0 ? (int) $storeId : null;
    }

    /**
     * The capture's own store's Braintree credentials, explicitly scoped.
     *
     * THE SAME FOUR SETTING NAMES THE CHARGING PATH READS — `PaymentService::processBraintree()`
     * and `BraintreeController::storeGetBraintreeStatus()` both read exactly these — so a refund is
     * made from the account the charge was made to. A missing merchant id, public key or private
     * key is a missing credential and answers null; the MODE falls back to `sandbox` the way the
     * charging path's own `?? 'sandbox'` does, because an absent mode is a configuration default
     * rather than a missing secret.
     *
     * @return array{environment: string, merchant_id: string, public_key: string, private_key: string}|null
     */
    private function credentialsFor(int $storeId): ?array
    {
        $read = static fn (string $name): string => trim(
            (string) \App\Models\Utility::GetValueByName($name, $storeId)
        );

        $merchantId = $read('braintree_pay_merchant_id');
        $publicKey = $read('braintree_pay_public_key');
        $privateKey = $read('braintree_pay_private_key');

        if ($merchantId === '' || $publicKey === '' || $privateKey === '') {
            return null;
        }

        $mode = $read('braintree_mode');

        return [
            'environment' => $mode === '' ? 'sandbox' : $mode,
            'merchant_id' => $merchantId,
            'public_key' => $publicKey,
            'private_key' => $privateKey,
        ];
    }

    /**
     * A throw from the provider conversation, logged and answered as `UNAVAILABLE`.
     *
     * THE MESSAGE IS LOGGED AND IS NOT PUT IN THE OUTCOME'S REASON. A provider exception message
     * can carry request ids and, on a misconfigured call, fragments of what was sent; the outcome's
     * reason reaches a merchant's screen. The merchant is told which half of the conversation
     * failed, which is what they can act on, and the detail goes where an operator reads it.
     */
    private function unavailableFromAThrow(
        string $half,
        string $reference,
        int $storeId,
        \Throwable $failure
    ): RefundOutcome {
        Log::error('Braintree refund could not be completed: ' . $half, [
            'store_id' => $storeId,
            'capture_reference_length' => strlen($reference),
            'exception' => $failure::class,
            'error' => $failure->getMessage(),
            'reason' => 'P04-P6-05 / RefundDriver rule 6. Nothing authoritative was learned, so '
                . 'the refund records "approved, not settled" and the money may or may not have '
                . 'moved — which is exactly what UNAVAILABLE means and why it is not REJECTED.',
        ]);

        return RefundOutcome::unavailable(
            'Braintree could not be reached to make this refund. Nothing was recorded as refunded; '
            . 'check the Braintree control panel before trying again.'
        );
    }
}
