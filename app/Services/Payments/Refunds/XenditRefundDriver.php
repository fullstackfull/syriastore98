<?php

namespace App\Services\Payments\Refunds;

use App\Services\GatewayReference;
use App\Services\Payments\StripeMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * XENDIT'S REFUND RAIL — the FOURTH, and the only one of the four that can never report a
 * settlement.
 * =================================================================================================
 *
 * OWNER RULING `I6`, 2026-12-02, verbatim: *"Gateway refunds remain part of the product completion
 * objective. **Do NOT record blanket owner-approved deferral.** Implement supported refund rails
 * through the existing financial architecture. Respect provider capabilities, original captured
 * payments, currency, partial refunds, idempotency, authorization and confirmed provider
 * settlement. **Never label an approved request as refunded before genuine settlement evidence
 * exists.**"*
 *
 * {@see RefundDriver} states the six rules. This driver meets them as follows, and the awkward ones
 * are the point:
 *
 *  1. **IT NAMES THE ORIGINAL CAPTURE IN XENDIT'S OWN IDENTIFIER, WITH NO HOP AT ALL.** The
 *     reference recorded at checkout is the invoice id Xendit minted in
 *     `PaymentService::processXendit()`'s server-to-server `Invoice::create()`, and
 *     `Xendit\Refund\CreateRefund` takes `invoice_id` directly. Stripe needed a provider hop from
 *     `cs_…` to a payment intent; Xendit's recorded reference IS the refund's argument.
 *     {@see XenditCaptureHandoff} carries why that value and not a return-URL one.
 *
 *  2. **IDEMPOTENT ON XENDIT'S OWN HEADER.** `RefundApi::createRefund()` takes the key as its first
 *     parameter and sends it as `Idempotency-key`. The key is {@see GatewayRefundExecutor}'s,
 *     derived from `order_refunds.id`, the order id and the minor-unit amount, hashed; nothing in
 *     it comes from request input.
 *
 *  3. **A CURRENCY DISAGREEMENT IS A REFUSAL, NEVER A CONVERSION.** The capture's currency is read
 *     from Xendit's own answer and compared with the currency the caller asked in.
 *     `StoreCurrencyConversionService` genuinely leaves two records of one payment in different
 *     denominations — `RefundIntegrityService::amountActuallyPaid()` logs `Log::critical` for
 *     exactly that — so a driver that converted would turn a recorded hazard into money moving in
 *     the wrong unit.
 *
 *  4. **PARTIAL REFUNDS: YES, AND IT IS XENDIT'S OWN CAPABILITY.** `CreateRefund::$amount` is an
 *     optional field and Xendit refunds the remainder when it is omitted; this driver ALWAYS sends
 *     it, even for a whole-order refund, because omitting it would let the provider decide the
 *     figure and the figure is the one thing the merchant's entitlement cap has already decided.
 *
 *  5. **SETTLEMENT IS IMPOSSIBLE TO ESTABLISH HERE, SO IT IS NEVER CLAIMED. MEASURED, AND THIS IS
 *     THE ONE FACT TO CARRY AWAY FROM THIS FILE.** `Xendit\Refund\Refund` — the model both
 *     `createRefund()` and `getRefund()` return — declares `id`, `payment_request_id`, `amount`,
 *     `channel_code`, `country`, `currency`, `reference_id`, `failure_code`, `refund_fee_amount`,
 *     `created`, `updated` and `metadata`, and **NO `status`**. `Xendit\Refund\RefundCallbackData`,
 *     the WEBHOOK model, declares one. `ObjectSerializer::deserialize()` iterates
 *     `openAPITypes()` and sets only declared properties, so a `status` in the response body is
 *     discarded before this platform can see it; and `routes/` has no Xendit refund webhook. So an
 *     accepted Xendit refund is `RefundOutcome::PENDING` and the SETTLED state is unreachable on
 *     this rail — `RefundOutcome::settled()` is never called in this file, which
 *     `XenditGatewayRefundTest` asserts over comment-stripped source in both directions.
 *
 *     **THAT IS `I6` WORKING AS WRITTEN, NOT A SHORTFALL BEING DRESSED UP.** *"Never label an
 *     approved request as refunded before genuine settlement evidence exists"* — there is no
 *     evidence available, so the refund stays `Accept` and an operator confirms it in the Xendit
 *     dashboard. The dependency is named and small: a refund webhook route plus the callback model
 *     the SDK already ships would make a settlement establishable.
 *
 *  6. **`UNAVAILABLE` RATHER THAN A GUESS**, for: a capture reference this platform never recorded,
 *     a store that cannot be resolved from it, a missing credential, an invoice Xendit will not
 *     return, an invoice with no status, an invoice whose ALREADY-REFUNDED total cannot be
 *     established, and any throw from either half of the provider conversation.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE CEILING IS BUILT FROM TWO CALLS, BECAUSE XENDIT REPORTS NO REFUNDED TOTAL ON THE INVOICE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Mollie hands back `amount`, `amountRefunded` and `amountRemaining` on the payment itself, so one
 * call establishes the ceiling. The installed Xendit invoice model declares `amount` and **no
 * refunded or remaining figure at all** — not even a `paid_amount`. So the ceiling is
 * `invoice amount − the sum of the refunds Xendit lists against that invoice`, which takes a second
 * call (`getAllRefunds(invoice_id: …)`).
 *
 * **AND AN UNESTABLISHABLE CEILING IS `UNAVAILABLE`, NOT ZERO AND NOT UNLIMITED.** If the refund
 * list is truncated, or holds a refund Xendit puts no figure on, the sum UNDERSTATES what has
 * already gone back — and an understated sum is how the second refund over-pays, which is
 * `P04-P6-04`'s whole subject. Treating it as unlimited moves money; treating it as zero refuses
 * every refund on an invoice that has had one. Refusing with *"the amount already refunded could not
 * be established"* is the only answer that is true, and it is a refusal a merchant can act on.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHERE THE CREDENTIAL COMES FROM, AND WHY IT IS NOT A PARAMETER
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `RefundDriver::refund()` takes no store, and giving it one would be the wrong fix. The credential
 * is resolved from the CAPTURE ITSELF: `order_gateway_references` records every reference
 * store-scoped, so the row that holds the invoice id names the store whose Xendit account took the
 * money, and that store's `Xendit_api_key` is the only account a refund of that capture can be made
 * from. Deriving it this way makes the wrong-tenant refund **unexpressible**, where an optional
 * `$storeId` parameter would make it one forgotten argument away. It is the same setting the CHARGE
 * reads — `Utility::GetValueByName('Xendit_api_key', $store->id)` — explicitly store-scoped, never
 * letting that helper fall back to `getCurrentStore()`, which on a queue or console run is nobody
 * and on a merchant's own request is their panel session rather than the capture's store.
 *
 * **AND THE PROCESS-GLOBAL HALF OF THAT IS REAL FOR XENDIT IN A WAY IT IS NOT FOR STRIPE.** Both
 * Xendit clients in this repository set their key on a static: the in-app legacy
 * `App\Xendit\Xendit::setApiKey()` and `Xendit\Configuration::setXenditKey()`, which writes into a
 * process-global default configuration. {@see XenditSdkRefundApi} builds a fresh `Configuration`
 * per call and touches neither.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * TWO SMALLER MEASURED FACTS THAT CHANGE WHAT A REFUSAL CAN SAY
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   - **AN UNRECOGNISED XENDIT STATUS CANNOT BE NAMED.** `ObjectSerializer::deserialize()` maps any
 *     value outside an enum's allowable list to `end($class::getAllowableEnumValues())`, which for
 *     `InvoiceStatus` is the literal `UNKNOWN_ENUM_VALUE`. So unlike Stripe and Mollie, whose
 *     refusals quote the provider's own word back, this rail's unrecognised-status refusal can only
 *     report that the client did not recognise it. Saying so is better than printing
 *     `UNKNOWN_ENUM_VALUE` at a merchant.
 *   - **`PAID` AND `SETTLED` ARE BOTH REFUNDABLE.** Xendit's `SETTLED` means the money has reached
 *     the merchant's balance; `PAID` means it has been taken. The difference is a treasury fact, not
 *     a question about whether a refund may be made, and refusing a `PAID` invoice would refuse
 *     every same-day refund.
 */
class XenditRefundDriver implements RefundDriver
{
    /** Xendit's own invoice statuses, from `Xendit\Invoice\InvoiceStatus`. */
    public const INVOICE_PENDING = 'PENDING';
    public const INVOICE_PAID = 'PAID';
    public const INVOICE_SETTLED = 'SETTLED';
    public const INVOICE_EXPIRED = 'EXPIRED';

    /** What the installed client substitutes for a status it does not know. See the class note. */
    public const INVOICE_UNKNOWN = 'UNKNOWN_ENUM_VALUE';

    /**
     * The one `CreateRefund::$reason` this rail sends.
     *
     * Xendit allows `FRAUDULENT`, `DUPLICATE`, `REQUESTED_BY_CUSTOMER`, `CANCELLATION` and
     * `OTHERS`. A merchant refund through `OrderRefundController` is a customer asking for their
     * money back, so this is the true one — and the merchant's own free-text reason on
     * `order_refunds` is deliberately NOT forwarded: it is merchant-authored text going to a third
     * party, and Xendit would reject anything off its list anyway.
     */
    public const REASON = 'REQUESTED_BY_CUSTOMER';

    public function __construct(private XenditRefundApi $api)
    {
    }

    public function paymentType(): string
    {
        return XenditCaptureHandoff::GATEWAY;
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
                'No Xendit API key is configured for the store that took this payment.'
            );
        }

        try {
            $capture = $this->api->capture($credentials, $reference);
        } catch (\Throwable $xenditCouldNotBeAsked) {
            return $this->unavailableFromAThrow(
                'the invoice could not be read', $reference, $storeId, $xenditCouldNotBeAsked
            );
        }

        $refusal = $this->captureRefusal($capture, $currencyCode);

        if ($refusal !== null) {
            return $refusal;
        }

        try {
            $alreadyRefunded = $this->api->refundsSoFar($credentials, $reference);
        } catch (\Throwable $theRefundsCouldNotBeListed) {
            return $this->unavailableFromAThrow(
                'the refunds already made could not be listed', $reference, $storeId, $theRefundsCouldNotBeListed
            );
        }

        $ceiling = $this->ceilingFor($capture, $alreadyRefunded, $currencyCode);

        if ($ceiling === null) {
            /*
             * THE DIRECTION OF THE UNKNOWN IS CHOSEN ON WHICH ERROR MOVES MONEY — see the class
             * note. An unestablished refunded-total understates what has gone back, and this is the
             * second refund.
             */
            return RefundOutcome::unavailable(
                'Xendit did not report how much of this payment has already been refunded, so this '
                . 'refund is not made. Check the refunds on this invoice in the Xendit dashboard.'
            );
        }

        if ($amountInMinorUnits > $ceiling) {
            return RefundOutcome::rejected(
                'The refund is larger than the part of this Xendit payment that has not already '
                . 'been given back.'
            );
        }

        try {
            $answer = $this->api->refund(
                $credentials,
                $reference,
                $this->providerAmount($amountInMinorUnits, $currencyCode),
                $this->captureCurrency($capture, $currencyCode),
                self::REASON,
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
     * WHY THIS INVOICE MAY NOT BE REFUNDED AT ALL, or null when it may.
     *
     * AGAINST XENDIT'S ANSWER AND NOT AGAINST THIS PLATFORM'S COLUMNS, which is the whole value of
     * asking: `orders` records what this server believed it charged, and the only authority on what
     * was captured is the provider.
     *
     * @param  array{found: bool, status: ?string, amount: ?string, currency: ?string}  $capture
     */
    private function captureRefusal(array $capture, string $currencyCode): ?RefundOutcome
    {
        if (($capture['found'] ?? false) !== true) {
            return RefundOutcome::unavailable(
                'Xendit did not return the invoice this order was paid through, so nothing about '
                . 'the payment could be established.'
            );
        }

        $status = strtoupper(trim((string) ($capture['status'] ?? '')));

        if ($status === '') {
            return RefundOutcome::unavailable(
                'Xendit named no state for this invoice, so whether it was paid is unknown.'
            );
        }

        if ($status === self::INVOICE_UNKNOWN) {
            /* THE CLIENT CANNOT TELL US WHAT IT WAS — see the class note on the enum fallback. */
            return RefundOutcome::unavailable(
                'Xendit reported an invoice state this platform\'s Xendit client does not '
                . 'recognise, so whether the payment can be refunded is unknown.'
            );
        }

        if ($status === self::INVOICE_PENDING || $status === self::INVOICE_EXPIRED) {
            /*
             * REJECTED AND NOT UNAVAILABLE. Xendit was reachable and said this invoice was never
             * paid, which is a definite answer: there is no capture to take money back from and a
             * retry is wrong. `RefundOutcome`'s own note draws exactly this line.
             */
            return RefundOutcome::rejected(
                'Xendit reports that this invoice was never paid (' . $status . '), so there is no '
                . 'capture to refund.'
            );
        }

        if ($status !== self::INVOICE_PAID && $status !== self::INVOICE_SETTLED) {
            return RefundOutcome::unavailable(
                'Xendit reports this invoice as ' . $status . ', which this rail does not read as '
                . 'either paid or unpaid, so no refund is attempted.'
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
     * ZERO IS A REAL CEILING AND NOT "UNKNOWN", which is the lesson the Braintree and Mollie rails
     * learned by mutation: a fully-refunded invoice has `amount − refunded = 0`, and the
     * over-refund refusal is the CORRECT answer for it. Collapsing zero into null would skip the
     * provider ceiling on exactly the capture that most needs it — the one a refund has already
     * been taken from.
     *
     * @param  array{found: bool, status: ?string, amount: ?string, currency: ?string}  $capture
     * @param  array{refunded: ?string, count: int, complete: bool}  $alreadyRefunded
     */
    private function ceilingFor(array $capture, array $alreadyRefunded, string $currencyCode): ?int
    {
        $amount = trim((string) ($capture['amount'] ?? ''));

        if ($amount === '' || ! is_numeric($amount)) {
            /* Xendit named no figure for the capture. Nothing can be compared with it. */
            return null;
        }

        if (($alreadyRefunded['complete'] ?? false) !== true) {
            return null;
        }

        $refunded = trim((string) ($alreadyRefunded['refunded'] ?? ''));

        if ($refunded === '' || ! is_numeric($refunded)) {
            return null;
        }

        $currency = $this->captureCurrency($capture, $currencyCode);

        $ceiling = StripeMoney::toMinorUnits($amount, $currency)
            - StripeMoney::toMinorUnits($refunded, $currency);

        /* Xendit says more has been refunded than was captured. Nothing further may be sent, and
           this is a ceiling of zero rather than an unknown. */
        return $ceiling < 0 ? 0 : $ceiling;
    }

    /**
     * Xendit's answer, as one of the four honest outcomes.
     *
     * **THERE IS NO `settled()` ARM AND THAT IS THE MEASUREMENT, NOT AN OMISSION** — see rule 5 on
     * the class. The installed `Xendit\Refund\Refund` model declares no status, so the strongest
     * true statement about an accepted refund is *"Xendit accepted it and this platform cannot see
     * it complete"*.
     *
     * @param  array{success: bool, id: ?string, amount: ?string, currency: ?string, failure_code: ?string}  $answer
     */
    private function outcomeOf(array $answer): RefundOutcome
    {
        $providerReference = trim((string) ($answer['id'] ?? ''));
        $failure = trim((string) ($answer['failure_code'] ?? ''));

        if ($failure !== '') {
            return RefundOutcome::rejected(
                'Xendit did not make this refund (' . $failure . ').',
                $providerReference === '' ? null : $providerReference
            );
        }

        if (($answer['success'] ?? false) !== true || $providerReference === '') {
            /*
             * ACCEPTED, NAMING NOTHING. `UNAVAILABLE` and not `PENDING`: a refund with no
             * identifier cannot be reconciled, looked up or shown to have happened, and this
             * platform has no webhook that would later supply one. The merchant is sent to the
             * dashboard rather than told a refund is in flight that nothing here can point at.
             */
            return RefundOutcome::unavailable(
                'Xendit answered without naming a refund, so this platform cannot record that one '
                . 'was made. Check the refunds on this invoice in the Xendit dashboard before '
                . 'trying again.'
            );
        }

        return RefundOutcome::pending(
            'Xendit has accepted the refund. Its API does not report a refund\'s status to this '
            . 'platform and there is no Xendit refund webhook here, so the completion must be read '
            . 'in the Xendit dashboard.',
            $providerReference
        );
    }

    /**
     * The amount as Xendit's API wants it: a major-unit decimal string.
     *
     * **THE SCALE IS NOT READ FROM THE PROVIDER, UNLIKE MOLLIE'S, AND THE REASON IS MEASURED.**
     * Mollie writes `amount.value` as a string whose decimals are the currency's, so its driver
     * reads the scale back. Xendit's installed client types every amount as `float`, so the scale
     * is already gone by the time this platform sees it and there is nothing to read. The divisor
     * is the ISO fact and comes from `StripeMoney::isZeroDecimal()`.
     *
     * `number_format` without a thousands separator, because `"1,070.00"` is not a number to any
     * payment API.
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
     * Only reached once {@see captureRefusal()} has established they agree, or that Xendit named
     * none — so this never silently substitutes a different denomination.
     *
     * @param  array{found: bool, status: ?string, amount: ?string, currency: ?string}  $capture
     */
    private function captureCurrency(array $capture, string $currencyCode): string
    {
        $currency = trim((string) ($capture['currency'] ?? ''));

        return $currency !== '' ? $currency : $currencyCode;
    }

    /**
     * The store whose Xendit account holds this capture.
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
     * The capture's own store's Xendit credential, explicitly scoped. See the class note.
     *
     * @return array{api_key: string}|null
     */
    private function credentialsFor(int $storeId): ?array
    {
        $key = trim((string) \App\Models\Utility::GetValueByName('Xendit_api_key', $storeId));

        return $key === '' ? null : ['api_key' => $key];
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
        Log::error('Xendit refund could not be completed: ' . $half, [
            'store_id' => $storeId,
            'capture_reference_length' => strlen($reference),
            'exception' => $failure::class,
            'error' => $failure->getMessage(),
            'reason' => 'P04-P6-05 / RefundDriver rule 6. Nothing authoritative was learned, so '
                . 'the refund records "approved, not settled" and the money may or may not have '
                . 'moved — which is exactly what UNAVAILABLE means and why it is not REJECTED.',
        ]);

        return RefundOutcome::unavailable(
            'Xendit could not be reached to make this refund. Nothing was recorded as refunded; '
            . 'check the Xendit dashboard before trying again.'
        );
    }
}
