<?php

namespace App\Services\Payments\Refunds;

use App\Services\GatewayReference;
use App\Services\Payments\StripeMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * MIDTRANS'S REFUND RAIL — the SIXTH, and the only one whose capture reference is a value THIS
 * SERVER MINTS, whose environment is fixed by the charge rather than chosen, and whose statuses are
 * the provider's documented lifecycle rather than an installed schema.
 * =================================================================================================
 *
 * OWNER RULING `I6`, 2026-12-02, verbatim: *"Gateway refunds remain part of the product completion
 * objective. **Do NOT record blanket owner-approved deferral.** Implement supported refund rails
 * through the existing financial architecture. Respect provider capabilities, original captured
 * payments, currency, partial refunds, idempotency, authorization and confirmed provider
 * settlement. **Never label an approved request as refunded before genuine settlement evidence
 * exists.**"*
 *
 * {@see RefundDriver} states the six rules. This driver meets them as follows, and the ones that are
 * unlike the five before it are the point:
 *
 *  1. **IT NAMES THE CAPTURE IN A REFERENCE MIDTRANS ACCEPTS, WITH NO HOP AND NOTHING CAUGHT.**
 *     `Midtrans\Transaction::refund($id, $params)` documents `$id` as *"Order ID or transaction
 *     ID"*, so the usable reference is the `$orderID` `PaymentService::processMidtrans()` already
 *     mints and sends at initiation. {@see MidtransCaptureHandoff} carries why that value is only
 *     REMEMBERED (not caught from a provider answer) and why its three agreements still matter even
 *     though it is partly caller-derived.
 *
 *  2. **IDEMPOTENT ON MIDTRANS'S OWN `refund_key`.** The executor's key — `order_refunds.id` +
 *     `order_id` + the minor-unit amount, hashed — is sent as `refund_key`, which the SDK's own
 *     docblock calls out: *"The same refund id cannot be reused again."* So a retry or a replayed
 *     POST is one refund at Midtrans. **The one unestablished residual on this rail is whether
 *     Midtrans caps `refund_key` shorter than the executor's key length**; the SDK is a thin HTTP
 *     client with no schema to measure it from, so it is named for the human/sandbox review and is
 *     why the rail ships inert — the same shape as Authorize.Net's masked-card residual.
 *
 *  3. **A CURRENCY DISAGREEMENT IS A REFUSAL, NEVER A CONVERSION.** The capture's currency is read
 *     from Midtrans's own answer and compared with the currency asked. `StoreCurrencyConversionService`
 *     genuinely leaves two records of one payment in different denominations
 *     (`RefundIntegrityService::amountActuallyPaid()` logs `Log::critical` for exactly that), so a
 *     driver that converted would turn a recorded hazard into money in the wrong unit.
 *
 *  4. **PARTIAL REFUNDS: YES, AND THE CEILING IS ESTABLISHED IN ONE CALL.** Midtrans's status answer
 *     carries both `gross_amount` and the cumulative `refund_amount`, so unlike Xendit — whose
 *     invoice model has no refunded total and needs a second list call — the remaining headroom is
 *     `gross − refunded` from one read. The driver always sends the amount; it never lets the
 *     provider pick the figure the entitlement cap has already decided.
 *
 *  5. **SETTLEMENT IS NEVER CLAIMED ON THIS RAIL, AND THAT IS `I6` WORKING AS WRITTEN.** Midtrans
 *     returns `status_code 200` for an ACCEPTED refund — *"the refund request has been processed"* —
 *     and for several channels the money then moves asynchronously; `routes/` has no Midtrans refund
 *     webhook to hear a later confirmation. So an accepted refund is `RefundOutcome::PENDING` and
 *     `RefundOutcome::SETTLED` is unreachable here — this driver never calls `RefundOutcome::settled()`,
 *     which `MidtransGatewayRefundTest` asserts over comment-stripped source in both directions.
 *     *"Never label an approved request as refunded before genuine settlement evidence exists"*:
 *     there is no such evidence available to this platform, so the refund stays `Accept` and an
 *     operator confirms it in the Midtrans dashboard. The dependency is named and small — a refund
 *     webhook route would make a settlement establishable.
 *
 *  6. **`UNAVAILABLE` RATHER THAN A GUESS**, for: a capture reference this platform never recorded,
 *     a store that cannot be resolved from it, a missing credential, a transaction Midtrans will not
 *     return, a transaction with no status, a status this rail's known lifecycle does not contain, a
 *     `partial_refund` whose already-refunded total Midtrans puts no figure on, an accepted refund
 *     naming nothing, and any transport throw from either half of the provider conversation. A
 *     `4xx` provider refusal is the one case that is `REJECTED` rather than `UNAVAILABLE` — the
 *     provider was reachable and said a definite no, so a retry is wrong.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE STATUSES ARE MIDTRANS'S DOCUMENTED LIFECYCLE, NOT AN INSTALLED SCHEMA — SO UNKNOWN IS SAFE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Authorize.Net's statuses are in `AnetApiSchema.xsd` and its rail asserts every one against it.
 * Midtrans ships a thin HTTP client with no schema, so these values are named from Midtrans's public
 * `transaction_status` lifecycle and this repository CANNOT assert them against an installed file.
 * The fail-safe is in the driver's own shape: a status not among the sets below reaches the
 * `UNAVAILABLE` arm and NAMES the provider's own word, so a lifecycle that gains a state refuses
 * safely and an operator can look the word up — rather than the rail guessing a refund or a refusal
 * for a state it does not know.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHERE THE CREDENTIAL COMES FROM, AND WHY IT IS NOT A PARAMETER
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `RefundDriver::refund()` takes no store, and giving it one would be the wrong fix. The credential
 * is resolved from the CAPTURE ITSELF: `order_gateway_references` records every reference
 * store-scoped, so the row that holds the minted order id names the store whose Midtrans account
 * took the money, and that store's `midtrans_secret_key` is the only account a refund of that
 * capture can be made from. Deriving it this way makes the wrong-tenant refund **unexpressible**,
 * where an optional `$storeId` parameter would make it one forgotten argument away. It is the same
 * setting the CHARGE reads — `Utility::GetValueByName('midtrans_secret_key', $store->id)` —
 * explicitly store-scoped, never letting that helper fall back to `getCurrentStore()`, which on a
 * queue or console run is nobody and on a merchant's own request is their panel session rather than
 * the capture's store. And because `Midtrans\Config` is wholly static, {@see MidtransSdkRefundApi}
 * sets that key immediately before every provider call and never reads an ambient one.
 */
class MidtransRefundDriver implements RefundDriver
{
    /** Midtrans `transaction_status` values this rail acts on — from the provider's lifecycle. */
    public const STATUS_SETTLEMENT = 'settlement';
    public const STATUS_CAPTURE = 'capture';
    public const STATUS_PARTIAL_REFUND = 'partial_refund';
    public const STATUS_REFUND = 'refund';

    /**
     * States in which Midtrans reports money as captured and still (at least partly) refundable.
     *
     * `settlement` and `capture` are the two money-received states (card capture settles as
     * `capture`; most channels as `settlement`); `partial_refund` still has headroom and the ceiling
     * arithmetic covers how much.
     *
     * @var list<string>
     */
    public const REFUNDABLE = [
        self::STATUS_SETTLEMENT,
        self::STATUS_CAPTURE,
        self::STATUS_PARTIAL_REFUND,
    ];

    /**
     * States in which Midtrans was reachable and said no successful capture exists — a definite
     * answer, so `REJECTED` rather than `UNAVAILABLE`. Refunding one of these would pay the customer
     * money the merchant never received.
     *
     * @var list<string>
     */
    public const NEVER_PAID = ['pending', 'deny', 'cancel', 'expire', 'failure'];

    /**
     * States in which the customer has ALREADY taken the money back through their bank. Refunding
     * one pays twice, which is why it is `REJECTED` and not merely unavailable.
     *
     * @var list<string>
     */
    public const ALREADY_RECLAIMED = ['chargeback', 'partial_chargeback'];

    public function __construct(private MidtransRefundApi $api)
    {
    }

    public function paymentType(): string
    {
        return MidtransCaptureHandoff::GATEWAY;
    }

    public function supportsPartialRefund(): bool
    {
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
                'No Midtrans server key is configured for the store that took this payment.'
            );
        }

        try {
            $capture = $this->api->capture($credentials, $reference);
        } catch (\Throwable $midtransCouldNotBeAsked) {
            return $this->unavailableFromAThrow(
                'the transaction could not be read', $reference, $storeId, $midtransCouldNotBeAsked
            );
        }

        $refusal = $this->captureRefusal($capture, $currencyCode);

        if ($refusal !== null) {
            return $refusal;
        }

        $ceiling = $this->ceilingFor($capture, $currencyCode);

        if ($ceiling === null) {
            /*
             * THE DIRECTION OF THE UNKNOWN IS CHOSEN ON WHICH ERROR MOVES MONEY. An unestablished
             * already-refunded total understates what has gone back, and this is the second refund.
             */
            return RefundOutcome::unavailable(
                'Midtrans did not report how much of this payment has already been refunded, so '
                . 'this refund is not made. Check the refunds on this transaction in the Midtrans '
                . 'dashboard.'
            );
        }

        if ($amountInMinorUnits > $ceiling) {
            return RefundOutcome::rejected(
                'The refund is larger than the part of this Midtrans payment that has not already '
                . 'been given back.'
            );
        }

        try {
            $answer = $this->api->refund(
                $credentials,
                $reference,
                $this->providerAmount($amountInMinorUnits, $currencyCode),
                $idempotencyKey
            );
        } catch (\Throwable $theRefundCouldNotBeMade) {
            return $this->unavailableFromAThrow(
                'the refund call did not complete', $reference, $storeId, $theRefundCouldNotBeMade
            );
        }

        return $this->outcomeOf($answer);
    }

    /**
     * WHY THIS TRANSACTION MAY NOT BE REFUNDED AT ALL, or null when it may.
     *
     * AGAINST MIDTRANS'S ANSWER AND NOT AGAINST THIS PLATFORM'S COLUMNS, which is the whole value of
     * asking: `orders` records what this server believed it charged, and the only authority on what
     * was captured is the provider.
     *
     * @param  array{found: bool, status: ?string, amount: ?string, currency: ?string, refunded: ?string}  $capture
     */
    private function captureRefusal(array $capture, string $currencyCode): ?RefundOutcome
    {
        if (($capture['found'] ?? false) !== true) {
            return RefundOutcome::unavailable(
                'Midtrans did not return the transaction this order was paid through, so nothing '
                . 'about the payment could be established.'
            );
        }

        $status = strtolower(trim((string) ($capture['status'] ?? '')));

        if ($status === '') {
            return RefundOutcome::unavailable(
                'Midtrans named no state for this payment, so whether it can be refunded is unknown.'
            );
        }

        if ($status === self::STATUS_REFUND) {
            return RefundOutcome::rejected(
                'Midtrans reports this payment as already fully refunded, so there is nothing '
                . 'further to give back.'
            );
        }

        if (in_array($status, self::ALREADY_RECLAIMED, true)) {
            /* A REAL MONEY PROTECTION: the customer has already taken this payment back through
               their bank, so refunding it pays them twice. */
            return RefundOutcome::rejected(
                'The customer has already reclaimed this payment through their bank (Midtrans '
                . 'reports it as ' . $status . '), so refunding it would pay them a second time.'
            );
        }

        if (in_array($status, self::NEVER_PAID, true)) {
            return RefundOutcome::rejected(
                'Midtrans reports that this payment was never completed (' . $status . '), so '
                . 'there is no capture to refund.'
            );
        }

        if (! in_array($status, self::REFUNDABLE, true)) {
            /* RULE 6, AND THE PROVIDER'S OWN WORD IS IN THE MESSAGE. Everything the lifecycle holds
               that this rail does not read as definitely paid or definitely unpaid — `authorize`, a
               state a future version adds — lands here. An operator can look that word up; a rail
               that guessed would either refund an authorization that never captured or refuse a
               refundable payment. */
            return RefundOutcome::unavailable(
                'Midtrans reports this payment as ' . $status . ', which this platform does not '
                . 'read as either refundable or unpaid, so no refund is attempted.'
            );
        }

        $captureCurrency = strtoupper(trim((string) ($capture['currency'] ?? '')));
        $asked = strtoupper(trim($currencyCode));

        if ($captureCurrency !== '' && $captureCurrency !== $asked) {
            /* RULE 3. A refusal, never a conversion — see the class note. */
            return RefundOutcome::rejected(
                'The capture is in ' . $captureCurrency . ' and the refund was asked in ' . $asked
                . '. A refund is only made in the currency the money arrived in.'
            );
        }

        return null;
    }

    /**
     * How much of this capture may still be given back, in minor units — or null when that cannot
     * be established.
     *
     * ONE CALL, because Midtrans's status answer carries the cumulative `refund_amount` on the
     * transaction itself. An ABSENT refunded figure is read as zero for an ordinary paid status
     * (Midtrans reports it only once a refund exists), and as "could not be established" for a
     * `partial_refund` — where a figure MUST exist and its absence would understate what has gone
     * back, which is how a second refund over-pays. ZERO IS A REAL CEILING, not "unknown": a fully
     * refunded transaction has `gross − refunded = 0` and the over-refund refusal is the correct
     * answer for it.
     *
     * @param  array{found: bool, status: ?string, amount: ?string, currency: ?string, refunded: ?string}  $capture
     */
    private function ceilingFor(array $capture, string $currencyCode): ?int
    {
        $amount = trim((string) ($capture['amount'] ?? ''));

        if ($amount === '' || ! is_numeric($amount)) {
            /* Midtrans named no figure for the capture. Nothing can be compared with it. */
            return null;
        }

        $status = strtolower(trim((string) ($capture['status'] ?? '')));
        $refundedRaw = trim((string) ($capture['refunded'] ?? ''));

        if ($status === self::STATUS_PARTIAL_REFUND) {
            if ($refundedRaw === '' || ! is_numeric($refundedRaw)) {
                /* A partial refund that names no refunded total cannot be measured against. */
                return null;
            }

            $refunded = $refundedRaw;
        } else {
            /* No refund has happened on an ordinary paid status, so an absent figure is a true zero
               rather than an unknown. */
            $refunded = is_numeric($refundedRaw) ? $refundedRaw : '0';
        }

        $currency = $this->captureCurrency($capture, $currencyCode);

        $ceiling = StripeMoney::toMinorUnits($amount, $currency)
            - StripeMoney::toMinorUnits($refunded, $currency);

        /* Midtrans says more has been refunded than was captured. Nothing further may be sent, and
           this is a ceiling of zero rather than a wrapped-around positive. */
        return $ceiling < 0 ? 0 : $ceiling;
    }

    /**
     * Midtrans's answer, as one of the four honest outcomes.
     *
     * **THERE IS NO `settled()` ARM AND THAT IS THE MEASUREMENT, NOT AN OMISSION** — see rule 5 on
     * the class. Midtrans reports an accepted refund as processed but gives this platform no
     * asynchronous confirmation and there is no refund webhook here, so the strongest true statement
     * about an accepted refund is *"Midtrans accepted it and this platform cannot see it complete"*.
     *
     * @param  array{accepted: bool, refused: bool, status_code: ?string, reference: ?string}  $answer
     */
    private function outcomeOf(array $answer): RefundOutcome
    {
        if (($answer['refused'] ?? false) === true) {
            $code = trim((string) ($answer['status_code'] ?? ''));

            return RefundOutcome::rejected(
                'Midtrans did not make this refund'
                . ($code === '' ? '.' : ' (status code ' . $code . ').')
            );
        }

        $reference = trim((string) ($answer['reference'] ?? ''));

        if (($answer['accepted'] ?? false) !== true || $reference === '') {
            /*
             * ACCEPTED, NAMING NOTHING — OR NOT ACCEPTED AND NOT A DEFINITE REFUSAL. `UNAVAILABLE`
             * and not `PENDING`: a refund with no identifier cannot be reconciled, looked up or
             * shown to have happened, and this platform has no webhook that would later supply one.
             * The merchant is sent to the dashboard rather than told a refund is in flight that
             * nothing here can point at.
             */
            return RefundOutcome::unavailable(
                'Midtrans did not confirm a refund this platform can record. Check the refunds on '
                . 'this transaction in the Midtrans dashboard before trying again.'
            );
        }

        return RefundOutcome::pending(
            'Midtrans has accepted the refund. It does not report a refund\'s completion to this '
            . 'platform and there is no Midtrans refund webhook here, so the completion must be read '
            . 'in the Midtrans dashboard.',
            $reference
        );
    }

    /**
     * The amount as Midtrans's API wants it: a major-unit decimal string.
     *
     * The divisor is the ISO fact from `StripeMoney::isZeroDecimal()`, which is the same pair
     * `GatewayRefundExecutor::minorUnitsFor()` used on the way in — the two must be exact inverses
     * or a correct refund becomes a recorded disagreement. `number_format` without a thousands
     * separator, because `"1,070.00"` is not a number to any payment API. {@see MidtransSdkRefundApi}
     * casts the result to the integer Midtrans amounts are.
     */
    private function providerAmount(int $amountInMinorUnits, string $currencyCode): string
    {
        if (StripeMoney::isZeroDecimal($currencyCode)) {
            return number_format($amountInMinorUnits, 0, '.', '');
        }

        return number_format($amountInMinorUnits / 100, 2, '.', '');
    }

    /**
     * The capture's own currency, falling back to the one the refund was asked in.
     *
     * Only reached once {@see captureRefusal()} has established they agree, or that Midtrans named
     * none — so this never silently substitutes a different denomination.
     *
     * @param  array{found: bool, status: ?string, amount: ?string, currency: ?string, refunded: ?string}  $capture
     */
    private function captureCurrency(array $capture, string $currencyCode): string
    {
        $currency = trim((string) ($capture['currency'] ?? ''));

        return $currency !== '' ? $currency : $currencyCode;
    }

    /**
     * The store whose Midtrans account holds this capture.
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
     * The capture's own store's Midtrans credential, explicitly scoped. See the class note.
     *
     * @return array{server_key: string}|null
     */
    private function credentialsFor(int $storeId): ?array
    {
        $key = trim((string) \App\Models\Utility::GetValueByName('midtrans_secret_key', $storeId));

        return $key === '' ? null : ['server_key' => $key];
    }

    /**
     * A transport throw from the provider conversation, logged and answered as `UNAVAILABLE`.
     *
     * THE MESSAGE IS LOGGED AND IS NOT PUT IN THE OUTCOME'S REASON. A provider exception message can
     * carry request ids and fragments of what was sent; the outcome's reason reaches a merchant's
     * screen. The merchant is told which half of the conversation failed, which is what they can act
     * on, and the detail goes where an operator reads it.
     */
    private function unavailableFromAThrow(
        string $half,
        string $reference,
        int $storeId,
        \Throwable $failure
    ): RefundOutcome {
        Log::error('Midtrans refund could not be completed: ' . $half, [
            'store_id' => $storeId,
            'capture_reference_length' => strlen($reference),
            'exception' => $failure::class,
            'error' => $failure->getMessage(),
            'reason' => 'P04-P6-05 / RefundDriver rule 6. Nothing authoritative was learned, so '
                . 'the refund records "approved, not settled" and the money may or may not have '
                . 'moved — which is exactly what UNAVAILABLE means and why it is not REJECTED.',
        ]);

        return RefundOutcome::unavailable(
            'Midtrans could not be reached to make this refund. Nothing was recorded as refunded; '
            . 'check the Midtrans dashboard before trying again.'
        );
    }
}
