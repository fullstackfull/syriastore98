<?php

namespace App\Services\Payments\Refunds;

use App\Services\GatewayReference;
use App\Services\Payments\StripeMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * IYZICO'S REFUND RAIL — the SEVENTH, and the only one that must ASK the provider which transaction
 * to refund before it can refund anything.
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
 * unlike the six before it are the point:
 *
 *  1. **IT NAMES THE CAPTURE THROUGH A TOKEN THE PROVIDER RESOLVES.** `order_gateway_references`
 *     holds the checkout-form token {@see IyzipayCaptureHandoff} remembered at initiation; iyzico's
 *     refund endpoint takes a `paymentTransactionId`, which exists only inside the payment. So this
 *     rail spends one call resolving the token into that transaction, and the resolve is also what
 *     supplies the capture's own amount, currency and state. No other rail here has that hop, and
 *     the handoff records why keeping the token is the correct choice rather than a convenience.
 *
 *  2. **IDEMPOTENCY IS THE PLATFORM'S, BECAUSE IYZICO OFFERS NONE ON THIS ENDPOINT.**
 *     `\Iyzipay\Request\CreateRefundRequest` declares no replay key (measured — see
 *     {@see IyzipayRefundApi::refund()}), so the guard against a second payout of the same money is
 *     `RefundIntegrityService`'s entitlement cap, computed from `order_refunds` before any provider
 *     call. That is the same position Authorize.Net's rail is in and it is stated, not assumed:
 *     a provider-side replay guard is not available to this rail and nothing here pretends one is.
 *
 *  3. **A CURRENCY DISAGREEMENT IS A REFUSAL, NEVER A CONVERSION.** The capture's currency is read
 *     from iyzico's own answer and compared with the currency asked.
 *     `StoreCurrencyConversionService` genuinely leaves two records of one payment in different
 *     denominations (`RefundIntegrityService::amountActuallyPaid()` logs `Log::critical` for exactly
 *     that), so a driver that converted would turn a recorded hazard into money in the wrong unit.
 *
 *  4. **PARTIAL REFUNDS: YES** — `CreateRefundRequest::setPrice()` takes the figure, so iyzico
 *     refunds the amount it is given. The driver always sends the amount the entitlement cap has
 *     already decided; it never lets the provider pick.
 *
 *  5. **SETTLEMENT IS NEVER CLAIMED ON THIS RAIL, AND THAT IS A MEASUREMENT RATHER THAN CAUTION.**
 *     `\Iyzipay\Model\RefundResource` carries `paymentId`, `paymentTransactionId`, `price`,
 *     `currency`, `connectorName`, `authCode` and `signature`, and its parent `IyzipayResource` adds
 *     `status`, `errorCode`, `errorMessage` and `errorGroup` — **there is no refund-status field
 *     anywhere in the installed library.** The `status` it does carry is the API-CALL status that
 *     every call in that library shares, including `CheckoutForm::retrieve`, where it plainly means
 *     *"your request was processed"* rather than *"the payment settled"*. Stripe's refund object
 *     carries an explicit per-refund `status` and that is why its rail can report a settlement;
 *     iyzico gives this platform no such field, and reading one shared field as settlement evidence
 *     would be inferring more than the library states. So an accepted refund is
 *     `RefundOutcome::PENDING` and `RefundOutcome::SETTLED` is unreachable here — this driver never
 *     calls `RefundOutcome::settled()`, which `IyzipayGatewayRefundTest` asserts over
 *     comment-stripped source in both directions. *"Never label an approved request as refunded
 *     before genuine settlement evidence exists."* The dependency is named and small: an iyzico
 *     refund webhook, which `routes/` does not have, would make a settlement establishable.
 *
 *  6. **`UNAVAILABLE` RATHER THAN A GUESS**, for: a capture reference this platform never recorded,
 *     a store that cannot be resolved from it, a missing or incomplete credential, a checkout form
 *     iyzico will not return, a form it returns with an error, a `paymentStatus` this rail's two
 *     known values do not contain, a payment iyzico reports no transaction for, a payment with MORE
 *     than one transaction, a capture iyzico puts no figure on, an accepted refund naming nothing,
 *     and any transport throw from either half of the conversation. A `failure` answer is the one
 *     case that is `REJECTED` rather than `UNAVAILABLE` — the provider was reachable and said a
 *     definite no, so a retry is wrong.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE CEILING IS THE CAPTURE'S OWN FIGURE, BECAUSE IYZICO REPORTS NO REFUNDED TOTAL — MEASURED
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Mollie reports `amountRefunded`; midtrans reports `refund_amount`; Xendit's refunds can be listed
 * by invoice. **The installed `iyzico/iyzipay-php` can do none of those, measured as an ABSENCE
 * rather than inferred:** a search of the whole library for any refunded-amount field
 * (`refundedAmount`, `refundAmount`, `refundedPrice`, `totalRefund`) returns **nothing**, and
 * `PaymentItem` — the only per-transaction shape the checkout retrieve returns — declares
 * `price`, `paidPrice`, commission and blockage fields, `transactionStatus` and
 * `paymentTransactionId`, with no refunded figure among them.
 *
 * **SO THE MIDTRANS RULE DOES NOT TRANSFER, AND SAYING WHY MATTERS MORE THAN THE RULE.** That rail
 * refuses when the refunded total *could not be established on this occasion*, which is a real
 * signal. Here it can never be established, so applying the same rule would refuse **every** iyzico
 * refund and the rail would not exist — which `I6` forbids in its first sentence. This is exactly
 * Authorize.Net's position and it takes Authorize.Net's answer: the ceiling is the capture's own
 * paid figure from the provider (so a refund larger than the payment is refused on the provider's
 * authority, not on this platform's columns), and the guard against a SECOND refund of the same
 * money is the platform's entitlement cap named in rule 2.
 *
 * **WHAT THAT LEAVES UNCOVERED IS STATED EXACTLY:** a refund a merchant made by hand in the iyzico
 * merchant interface is invisible to this platform, so the cap does not know about it and the
 * provider's ceiling still permits it. iyzico may well refuse the second refund itself — it is the
 * merchant of record and has the arithmetic — but **this repository contains no evidence of that**,
 * so the rail does not rely on it, and this residual is recorded on `P04-P6-05` rather than assumed
 * away.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHERE THE CREDENTIAL COMES FROM, AND WHY IT IS NOT A PARAMETER
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `RefundDriver::refund()` takes no store, and giving it one would be the wrong fix. The credential
 * is resolved from the CAPTURE ITSELF: `order_gateway_references` records every reference
 * store-scoped, so the row that holds the checkout token names the store whose iyzico account took
 * the money, and that account is the only one a refund of that capture can be made from. Deriving
 * it this way makes the wrong-tenant refund **unexpressible**, where an optional `$storeId`
 * parameter would make it one forgotten argument away. The three settings are the ones the CHARGE
 * reads — `iyzipay_private_key`, `iyzipay_secret_key` and `iyzipay_mode`, through
 * `Utility::GetValueByName(..., $store->id)` — explicitly store-scoped, never letting that helper
 * fall back to `getCurrentStore()`, which on a queue or console run is nobody and on a merchant's
 * own request is their panel session rather than the capture's store.
 *
 * **THE MODE IS PART OF THE CREDENTIAL AND IS REFUSED WHEN ABSENT.** `processIyziPay()` treats any
 * value other than `sandbox` as live, which is the right default for a CHARGE (a misconfigured
 * store fails loudly at its own checkout). For a REFUND the same default would send a live refund
 * for a sandbox capture, so this rail refuses an unset mode instead — the direction that cannot
 * move money to the wrong place. {@see IyzipayRefundApi} records why the environment is a real
 * credential here and not, as on the midtrans rail, a property of the charge path.
 */
class IyzipayRefundDriver implements RefundDriver
{
    /**
     * iyzico's `paymentStatus` for a payment whose money arrived.
     *
     * **NOT A CONSTANT OF THE INSTALLED LIBRARY** — `\Iyzipay\Model\Status::SUCCESS` is the
     * API-CALL status and this is the PAYMENT status, a raw string the library declares nothing
     * about. The two happen to share a spelling; they are different fields and this rail reads both.
     * The value is upper-cased in iyzico's answers and compared case-insensitively here.
     */
    public const PAYMENT_SUCCEEDED = 'success';

    /**
     * iyzico's `paymentStatus` for a payment that did not go through — a DEFINITE answer, so
     * `REJECTED` rather than `UNAVAILABLE`. Refunding one would pay the customer money the merchant
     * never received.
     */
    public const PAYMENT_FAILED = 'failure';

    /**
     * The `status` of the API call itself, as the installed `\Iyzipay\Model\Status` declares it.
     *
     * Named here rather than referenced so that nothing but {@see IyzipaySdkRefundApi} has to load
     * the SDK; `IyzipayGatewayRefundTest` asserts these two against the library's own constants, so
     * a renamed or re-valued constant fails rather than drifts.
     */
    public const CALL_SUCCESS = 'success';
    public const CALL_FAILURE = 'failure';

    /**
     * The mode value and the two hosts, exactly as `PaymentService::processIyziPay()` spells them.
     *
     * Named as constants so `IyzipayGatewayRefundTest` can assert them against that handler's own
     * source: a refund sent to the host that did not take the money is accepted by an account that
     * holds no such payment, and a drift between the two sites is invisible at either one alone.
     */
    public const SANDBOX_MODE = 'sandbox';
    public const SANDBOX_BASE_URL = 'https://sandbox-api.iyzipay.com';
    public const LIVE_BASE_URL = 'https://api.iyzipay.com';

    public function __construct(private IyzipayRefundApi $api)
    {
    }

    public function paymentType(): string
    {
        return IyzipayCaptureHandoff::GATEWAY;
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
                'The iyzico keys and environment for the store that took this payment are not '
                . 'completely configured, so no refund is attempted.'
            );
        }

        try {
            $capture = $this->api->capture($credentials, $reference);
        } catch (\Throwable $iyzicoCouldNotBeAsked) {
            return $this->unavailableFromAThrow(
                'the payment could not be read', $reference, $storeId, $iyzicoCouldNotBeAsked
            );
        }

        $refusal = $this->captureRefusal($capture, $currencyCode);

        if ($refusal !== null) {
            return $refusal;
        }

        $ceiling = $this->capturedMinorUnits($capture, $currencyCode);

        if ($ceiling === null) {
            /*
             * THE DIRECTION OF THE UNKNOWN IS CHOSEN ON WHICH ERROR MOVES MONEY. A capture iyzico
             * puts no figure on cannot be compared with, and the comparison is the only provider-side
             * ceiling this rail has — see the class note on why there is no refunded total to use.
             */
            return RefundOutcome::unavailable(
                'iyzico did not report how much this payment was charged, so the refund could not '
                . 'be checked against it. Check this payment in the iyzico merchant panel.'
            );
        }

        if ($amountInMinorUnits > $ceiling) {
            return RefundOutcome::rejected(
                'The refund is larger than the payment iyzico recorded for this order.'
            );
        }

        /* ESTABLISHED BY {@see captureRefusal()} — exactly one transaction, named. */
        $transactionId = trim((string) ($capture['transaction_id'] ?? ''));

        try {
            $answer = $this->api->refund(
                $credentials,
                $transactionId,
                $this->providerAmount($amountInMinorUnits, $currencyCode),
                $this->captureCurrency($capture, $currencyCode),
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
     * WHY THIS PAYMENT MAY NOT BE REFUNDED AT ALL, or null when it may.
     *
     * AGAINST IYZICO'S ANSWER AND NOT AGAINST THIS PLATFORM'S COLUMNS, which is the whole value of
     * asking: `orders` records what this server believed it charged, and the only authority on what
     * was captured is the provider.
     *
     * @param  array{found: bool, status: ?string, payment_status: ?string, error_code: ?string, transaction_id: ?string, transaction_count: int, amount: ?string, currency: ?string}  $capture
     */
    private function captureRefusal(array $capture, string $currencyCode): ?RefundOutcome
    {
        if (($capture['found'] ?? false) !== true) {
            return RefundOutcome::unavailable(
                'iyzico did not return the checkout this order was paid through, so nothing about '
                . 'the payment could be established.'
            );
        }

        $callStatus = strtolower(trim((string) ($capture['status'] ?? '')));

        if ($callStatus !== self::CALL_SUCCESS) {
            /* THE CALL ITSELF WAS REFUSED — a wrong key, an unknown token, a revoked account. That
               is not a statement about the payment, so it is UNAVAILABLE and names iyzico's code so
               an operator can look it up. */
            $code = trim((string) ($capture['error_code'] ?? ''));

            return RefundOutcome::unavailable(
                'iyzico would not report on this payment'
                . ($code === '' ? '.' : ' (error ' . $code . ').')
                . ' No refund was attempted.'
            );
        }

        $paymentStatus = strtolower(trim((string) ($capture['payment_status'] ?? '')));

        if ($paymentStatus === '') {
            return RefundOutcome::unavailable(
                'iyzico named no state for this payment, so whether it can be refunded is unknown.'
            );
        }

        if ($paymentStatus === self::PAYMENT_FAILED) {
            return RefundOutcome::rejected(
                'iyzico reports that this payment failed, so there is no capture to refund.'
            );
        }

        if ($paymentStatus !== self::PAYMENT_SUCCEEDED) {
            /* RULE 6, AND THE PROVIDER'S OWN WORD IS IN THE MESSAGE. The installed library declares
               no `paymentStatus` vocabulary at all, so every value but the two it does name for the
               call status lands here — a three-D-secure leg still in flight, a state a future
               version adds. An operator can look that word up; a rail that guessed would either
               refund a payment that never completed or refuse a refundable one. */
            return RefundOutcome::unavailable(
                'iyzico reports this payment as ' . $paymentStatus . ', which this platform does '
                . 'not read as either paid or failed, so no refund is attempted.'
            );
        }

        $transactionCount = (int) ($capture['transaction_count'] ?? 0);
        $transactionId = trim((string) ($capture['transaction_id'] ?? ''));

        if ($transactionCount < 1 || $transactionId === '') {
            return RefundOutcome::unavailable(
                'iyzico reported this payment as paid but named no transaction inside it, and a '
                . 'refund has to name one. Check this payment in the iyzico merchant panel.'
            );
        }

        if ($transactionCount > 1) {
            /*
             * A CAPABILITY LIMIT, STATED RATHER THAN GUESSED AROUND. iyzico refunds ONE transaction
             * at a time and this platform's own checkout sends exactly one basket item
             * (`PaymentService::processIyziPay()`, `$basketItems[0]`, `BI101`, priced at the order
             * total), so a payment with several transactions was not written by that handler. Picking
             * one would refund part of the money and record the whole amount; splitting across them
             * is arithmetic no instruction here authorises.
             */
            return RefundOutcome::unavailable(
                'This iyzico payment covers more than one transaction, and this platform refunds '
                . 'one transaction at a time. Refund it in the iyzico merchant panel.'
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
     * What iyzico says was charged, in minor units — or null when it names no figure.
     *
     * THE PROVIDER'S CEILING, AND THE ONLY ONE THIS RAIL HAS. See the class note on why there is no
     * refunded total to subtract and what that leaves uncovered. A numeric `"0.00"` is a REAL
     * ceiling of zero (the over-refund refusal is then the correct answer for it) and is kept
     * distinct from *"iyzico named no figure"*, which cannot be compared with at all — collapsing
     * the two would skip the provider ceiling on exactly the capture that most needs it.
     *
     * @param  array{found: bool, status: ?string, payment_status: ?string, error_code: ?string, transaction_id: ?string, transaction_count: int, amount: ?string, currency: ?string}  $capture
     */
    private function capturedMinorUnits(array $capture, string $currencyCode): ?int
    {
        $amount = trim((string) ($capture['amount'] ?? ''));

        if ($amount === '' || ! is_numeric($amount)) {
            return null;
        }

        $minorUnits = StripeMoney::toMinorUnits($amount, $this->captureCurrency($capture, $currencyCode));

        return $minorUnits < 0 ? 0 : $minorUnits;
    }

    /**
     * iyzico's answer, as one of the four honest outcomes.
     *
     * **THERE IS NO `settled()` ARM AND THAT IS THE MEASUREMENT, NOT AN OMISSION** — see rule 5 on
     * the class. The installed library carries no refund-status field, so the strongest true
     * statement about an accepted refund is *"iyzico accepted it and this platform cannot see it
     * complete"*.
     *
     * @param  array{accepted: bool, refused: bool, error_code: ?string, reference: ?string}  $answer
     */
    private function outcomeOf(array $answer): RefundOutcome
    {
        if (($answer['refused'] ?? false) === true) {
            $code = trim((string) ($answer['error_code'] ?? ''));

            return RefundOutcome::rejected(
                'iyzico did not make this refund'
                . ($code === '' ? '.' : ' (error ' . $code . ').')
            );
        }

        if (($answer['accepted'] ?? false) !== true) {
            /*
             * NEITHER ACCEPTED NOR A DEFINITE REFUSAL. `UNAVAILABLE`: nothing authoritative was
             * learned and the money may or may not have moved, which is exactly what that state
             * means and why it is not `REJECTED`.
             */
            return RefundOutcome::unavailable(
                'iyzico did not confirm a refund this platform can record. Check the refunds on '
                . 'this payment in the iyzico merchant panel before trying again.'
            );
        }

        $reference = trim((string) ($answer['reference'] ?? ''));

        /*
         * ACCEPTED. `PENDING` EITHER WAY, AND THE REFERENCE IS OPTIONAL — STRIPE'S OWN PRECEDENT
         * FOR THE SAME SHAPE. `RefundOutcome::pending()` takes a null reference because some
         * providers issue one later; iyzico names an `authCode` on a successful refund and this rail
         * records it when present rather than refusing an accepted refund for want of a label it
         * does not control. An accepted refund with no reference is still a refund iyzico has taken,
         * and reporting it UNAVAILABLE would tell the merchant nothing happened when something did.
         */
        return RefundOutcome::pending(
            'iyzico has accepted the refund. It does not report a refund\'s completion to this '
            . 'platform and there is no iyzico refund webhook here, so the completion must be read '
            . 'in the iyzico merchant panel.',
            $reference === '' ? null : $reference
        );
    }

    /**
     * The amount as iyzico's API wants it: a major-unit decimal string.
     *
     * The divisor is the ISO fact from `StripeMoney::isZeroDecimal()`, which is the same pair
     * `GatewayRefundExecutor::minorUnitsFor()` used on the way in — the two must be exact inverses
     * or a correct refund becomes a recorded disagreement. `number_format` without a thousands
     * separator, because `"1,070.00"` is not a number to any payment API; iyzico's own
     * `RequestFormatter::formatPrice()` then normalises the decimal form it signs.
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
     * Only reached once {@see captureRefusal()} has established they agree, or that iyzico named
     * none — so this never silently substitutes a different denomination.
     *
     * @param  array{found: bool, status: ?string, payment_status: ?string, error_code: ?string, transaction_id: ?string, transaction_count: int, amount: ?string, currency: ?string}  $capture
     */
    private function captureCurrency(array $capture, string $currencyCode): string
    {
        $currency = trim((string) ($capture['currency'] ?? ''));

        return $currency !== '' ? $currency : $currencyCode;
    }

    /**
     * The store whose iyzico account holds this capture.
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
     * The capture's own store's iyzico credentials, explicitly scoped. See the class note.
     *
     * ALL THREE OR NONE. A refund made with two of the three — or with a defaulted environment —
     * would be sent to the server that never took the money, which is the failure the mode
     * credential exists to prevent. The names are the charge path's own, crossed exactly as
     * {@see IyzipayRefundApi} records.
     *
     * @return array{api_key: string, secret_key: string, base_url: string}|null
     */
    private function credentialsFor(int $storeId): ?array
    {
        $apiKey = trim((string) \App\Models\Utility::GetValueByName('iyzipay_private_key', $storeId));
        $secretKey = trim((string) \App\Models\Utility::GetValueByName('iyzipay_secret_key', $storeId));
        $mode = strtolower(trim((string) \App\Models\Utility::GetValueByName('iyzipay_mode', $storeId)));

        if ($apiKey === '' || $secretKey === '' || $mode === '') {
            return null;
        }

        return [
            'api_key' => $apiKey,
            'secret_key' => $secretKey,
            /* THE SAME TERNARY THE CHARGE USES, with the unset case already refused above rather
               than falling through to live. `processIyziPay()`: sandbox for `sandbox`, the live host
               otherwise. */
            'base_url' => $mode === self::SANDBOX_MODE ? self::SANDBOX_BASE_URL : self::LIVE_BASE_URL,
        ];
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
        Log::error('iyzico refund could not be completed: ' . $half, [
            'store_id' => $storeId,
            'capture_reference_length' => strlen($reference),
            'exception' => $failure::class,
            'error' => $failure->getMessage(),
            'reason' => 'P04-P6-05 / RefundDriver rule 6. Nothing authoritative was learned, so '
                . 'the refund records "approved, not settled" and the money may or may not have '
                . 'moved — which is exactly what UNAVAILABLE means and why it is not REJECTED.',
        ]);

        return RefundOutcome::unavailable(
            'iyzico could not be reached to make this refund. Nothing was recorded as refunded; '
            . 'check the iyzico merchant panel before trying again.'
        );
    }
}
