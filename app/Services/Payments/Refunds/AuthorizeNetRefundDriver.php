<?php

namespace App\Services\Payments\Refunds;

use App\Services\GatewayReference;
use App\Services\Payments\StripeMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * AUTHORIZE.NET'S REFUND RAIL — the FIFTH, and the only one where the provider offers no
 * idempotency and reports no refunded total.
 * =================================================================================================
 *
 * OWNER RULING `I6`, 2026-12-02, verbatim: *"Gateway refunds remain part of the product completion
 * objective. **Do NOT record blanket owner-approved deferral.** Implement supported refund rails
 * through the existing financial architecture. Respect provider capabilities, original captured
 * payments, currency, partial refunds, idempotency, authorization and confirmed provider
 * settlement. **Never label an approved request as refunded before genuine settlement evidence
 * exists.**"*
 *
 * {@see RefundDriver} states the six rules. This rail meets three of them the way the others do and
 * **cannot meet two of them the way the others do** — those two are the substance of this file, and
 * each is written as what Authorize.Net does and does not offer rather than as a shortfall being
 * dressed up.
 *
 *  1. **IT NAMES THE ORIGINAL CAPTURE IN AUTHORIZE.NET'S OWN IDENTIFIER, WITH NO HOP.** The
 *     reference is `$tresponse->getTransId()` from the `authCaptureTransaction` the capture handler
 *     built, and `transactionRequestType.refTransId` takes it directly.
 *     {@see AuthorizeNetCaptureHandoff} carries where it was being thrown away.
 *
 *  2. **IDEMPOTENCY: THE PROVIDER OFFERS NONE THAT THIS REPOSITORY CAN ESTABLISH, AND THE RAIL SAYS
 *     SO RATHER THAN IMPLYING OTHERWISE.** Stripe, Mollie and Xendit each take an idempotency key
 *     as an argument or header; Braintree takes none and its rail says so. Authorize.Net's
 *     `createTransaction` has no such parameter in the installed schema. What it DOES have,
 *     measured in `AnetApiSchema.xsd`'s `settingNameEnum`, is a `duplicateWindow` transaction
 *     setting — *"number. Used by createTransaction method."* — **and that annotation is the whole
 *     of what this repository says about it**: which fields the provider compares inside that
 *     window is not established here, so the rail does not set it and does not rely on it. Sending
 *     a value whose semantics cannot be established, on a path that moves money, is the thing the
 *     lane's own rules forbid.
 *
 *     **SO WHAT ACTUALLY STOPS A DOUBLE PAYOUT HERE IS THE PLATFORM, AND IT IS NAMED:**
 *     `RefundIntegrityService`'s entitlement cap, computed from `order_refunds` before
 *     {@see GatewayRefundExecutor::settle()} is reached, which is `P04-P6-04`'s subject and is
 *     verified against a real MariaDB by
 *     `tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php`. The executor's
 *     idempotency key still reaches the provider — cut to the schema's 20 characters and written to
 *     BOTH `refId` and `order.invoiceNumber`, the latter because Authorize.Net returns it in its own
 *     transaction lists (`TransactionSummaryType::getInvoiceNumber()`) and that is what makes a
 *     duplicate findable in the merchant interface. **IT IS A RECONCILIATION MARKER, NOT A
 *     GUARANTEE**, and this paragraph exists so that nobody later reads a key being sent and
 *     concludes the provider is enforcing it.
 *
 *  3. **CURRENCY: THE TWO LEGS CANNOT DISAGREE, BY CONSTRUCTION — WHICH IS A STRONGER STATEMENT
 *     THAN A COMPARISON, AND IS MADE THAT WAY BECAUSE A COMPARISON IS IMPOSSIBLE.** Measured:
 *     `TransactionDetailsType` declares **no currency property at all**, so Authorize.Net's own
 *     answer about a transaction cannot be asked what denomination it was in. And the capture
 *     (`AuthorizeNetPaymnetController::getOrderPaymentStatus()`) calls `setAmount()` and never
 *     `setCurrencyCode()`, so it was taken in the merchant account's own currency. This rail
 *     therefore sends **no currency either**: both legs resolve to the same account currency and
 *     the refund cannot be in a different denomination than the capture. Setting `currencyCode`
 *     here would be the only way to make them disagree.
 *
 *     **THE RESIDUAL IS REAL, PRE-EXISTING AND NOT INTRODUCED HERE, AND IT IS NAMED RATHER THAN
 *     PAPERED OVER:** the FIGURE is converted to and from minor units using `orders.currency_code`
 *     ({@see GatewayRefundExecutor::minorUnitsFor()}), so a store whose `currency_code` differs
 *     from its Authorize.Net account's currency was already charging in one denomination and
 *     recording another at CAPTURE time. The refund inherits the capture's premise exactly and adds
 *     no new error; closing it means sending a currency on both legs, which is a change to the
 *     charge path and not to a refund rail.
 *
 *  4. **PARTIAL REFUNDS: YES FOR A SETTLED CAPTURE, AND GENUINELY IMPOSSIBLE BEFORE SETTLEMENT.**
 *     The schema makes `transactionRequestType.amount` optional and specifiable, so a refund names
 *     its own figure. Before settlement the instrument is not a refund at all but a **void**, which
 *     carries no amount and so has no partial form — the Braintree rail's rule, reached here from
 *     Authorize.Net's own enum:
 *
 *       authorizedPendingCapture, capturedPendingSettlement → `voidTransaction`, whole payment ONLY
 *       settledSuccessfully                                 → `refundTransaction`, any figure
 *       voided                                              → REJECTED, already given back
 *       chargeback, returnedItem                            → REJECTED, already reclaimed by the bank
 *       declined, expired, settlementError, generalError,
 *         communicationError, failedReview                  → REJECTED, there is no capture
 *       anything else                                       → UNAVAILABLE, naming the provider's word
 *
 *     A partial request against a pre-settlement capture is REFUSED rather than rounded up to the
 *     whole capture: voiding to satisfy a request for part of it would hand the customer MORE than
 *     the merchant approved and leave the order's entitlement arithmetic describing something that
 *     did not happen.
 *
 *  5. **SETTLEMENT IS ESTABLISHED FROM THE PROVIDER'S OWN STATUS OF THE REFUND, OR NOT CLAIMED.**
 *     A `refundTransaction` Authorize.Net has just approved is **`PENDING`**, and the reason is in
 *     the provider's own vocabulary rather than in a judgement of ours: `transactionStatusEnum`
 *     contains BOTH `refundPendingSettlement` AND `refundSettledSuccessfully`, so a refund created
 *     a second ago is demonstrably not settled. This rail then does the one thing that can turn
 *     that into evidence — it reads the REFUND transaction back by its own id and upgrades to
 *     `SETTLED` only when Authorize.Net itself says `refundSettledSuccessfully`. Any other answer,
 *     and any failure of that read, leaves the outcome `PENDING`: the upgrade can never worsen an
 *     accepted refund, and it is the only place on this rail where a settlement exists at all.
 *
 *     **AN APPROVED VOID IS `SETTLED`, AND THAT IS NOT THE SAME CLAIM.** It is the Braintree
 *     precedent and the same argument: a void that Authorize.Net approved means the capture is not
 *     submitted for settlement, so the customer is never charged and **no refund line will ever
 *     appear on their statement**. Reporting that as `PENDING` would leave a merchant waiting for a
 *     refund that will never exist, which is a false statement in the other direction.
 *
 *  6. **`UNAVAILABLE` RATHER THAN A GUESS**, for: a capture reference this platform never recorded,
 *     a store that cannot be resolved from it, any of the three credentials missing (**including
 *     the mode** — see below), a transaction Authorize.Net will not return, a transaction with no
 *     status, a status this rail does not read as either paid or unpaid, a settled capture whose
 *     masked card the provider did not report, an approved refund with no transaction id, and any
 *     throw from the provider conversation.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE MODE IS A CREDENTIAL, AND GETTING IT WRONG IS WORSE THAN FAILING
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Authorize.Net's login id does not say which environment it belongs to. The capture chooses
 * `ANetEnvironment::PRODUCTION` when `authorizenet_mode == 'live'` and `::SANDBOX` otherwise — a
 * SEPARATE setting from the keys. A refund that defaulted the environment either way would, for
 * half of all stores, be accepted by the server that did not take the money: an approved sandbox
 * refund against a live capture, reported as made, with the customer never paid back. So all three
 * settings are required and a missing mode is a refusal, not a default.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE CEILING IS THE CAPTURE'S OWN FIGURE, AND THE REFUNDED-SO-FAR TOTAL IS NOT AVAILABLE AT ALL
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Mollie reports `amountRefunded` on the payment; Xendit's refunds can be listed by invoice. **This
 * repository's Authorize.Net SDK can do neither**, measured: `TransactionDetailsType` reports
 * `settleAmount`, `authAmount`, `requestedAmount` and `returnedItems` and **no refunded total**;
 * `GetTransactionListController` filters by BATCH, and `TransactionSummaryType` — the only row shape
 * either list returns — declares **no `refTransId`**, so a refund cannot be tied to its capture
 * without fetching the details of every transaction in the account.
 *
 * **SO THE XENDIT RULE DOES NOT TRANSFER, AND SAYING WHY MATTERS MORE THAN THE RULE.** That rail
 * refuses when the refunded total *could not be established on this occasion*, which is a real
 * signal. Here it can never be established, so applying the same rule would refuse **every**
 * Authorize.Net refund and the rail would not exist — which `I6` forbids in its first sentence. The
 * ceiling this rail enforces is therefore the capture's own figure from the provider (so a refund
 * larger than the payment is refused on the provider's authority, not on this platform's columns),
 * and the guard against a SECOND refund of the same money is the platform's entitlement cap named
 * in rule 2.
 *
 * **WHAT THAT LEAVES UNCOVERED IS STATED EXACTLY:** a refund a merchant made by hand in the
 * Authorize.Net merchant interface is invisible to this platform, so the cap does not know about it
 * and the provider's ceiling still permits it. Authorize.Net may well refuse the second refund
 * itself — it is the merchant of record and has the arithmetic — but **this repository contains no
 * evidence of that**, so the rail does not rely on it, and this residual is recorded on
 * `P04-P6-05` rather than assumed away.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHERE THE CREDENTIAL COMES FROM, AND WHY IT IS NOT A PARAMETER
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `RefundDriver::refund()` takes no store, and giving it one would be the wrong fix. The credential
 * is resolved from the CAPTURE ITSELF: `order_gateway_references` records every reference
 * store-scoped, so the row that holds the transaction id names the store whose Authorize.Net
 * account took the money, and that account is the only one a refund of that capture can be made
 * from. Deriving it this way makes the wrong-tenant refund **unexpressible**, where an optional
 * `$storeId` parameter would make it one forgotten argument away. The settings are read explicitly
 * store-scoped, never letting `Utility::GetValueByName()` fall back to `getCurrentStore()`, which
 * on a queue or console run is nobody and on a merchant's own request is their panel session rather
 * than the capture's store.
 */
class AuthorizeNetRefundDriver implements RefundDriver
{
    /** `transactionStatusEnum`, from the installed `AnetApiSchema.xsd`. */
    public const STATUS_SETTLED = 'settledSuccessfully';
    public const STATUS_CAPTURED_PENDING_SETTLEMENT = 'capturedPendingSettlement';
    public const STATUS_AUTHORIZED_PENDING_CAPTURE = 'authorizedPendingCapture';
    public const STATUS_VOIDED = 'voided';
    public const STATUS_REFUND_PENDING_SETTLEMENT = 'refundPendingSettlement';
    public const STATUS_REFUND_SETTLED = 'refundSettledSuccessfully';

    /**
     * States in which Authorize.Net's instrument is a VOID and not a refund — i.e. the capture has
     * not begun settling.
     *
     * **ONLY THE TWO WHOSE NAMES SAY SO UNAMBIGUOUSLY.** The enum also holds `pendingSettlement`,
     * `pendingFinalSettlement`, `updatingSettlement`, `underReview`, `approvedReview`,
     * `FDSPendingReview`, `FDSAuthorizedPendingReview` and `authorizedPendingRelease`, and this
     * repository establishes NOTHING about whether a void applies to any of them — a held or
     * under-review transaction is the provider's `updateHeldTransaction` subject, not this rail's.
     * Guessing would send a void for a capture that may already be settling. Each of those reaches
     * the UNAVAILABLE arm naming the provider's own word, which an operator can act on.
     *
     * @var list<string>
     */
    public const VOIDABLE = [
        self::STATUS_AUTHORIZED_PENDING_CAPTURE,
        self::STATUS_CAPTURED_PENDING_SETTLEMENT,
    ];

    /**
     * States in which Authorize.Net says no money of this transaction is held — a definite answer,
     * so REJECTED rather than UNAVAILABLE.
     *
     * `settlementError` is in this list on purpose: the capture was taken and failed to settle, so
     * the merchant never received it and a refund would pay the customer money the merchant does
     * not have.
     *
     * @var list<string>
     */
    public const NOTHING_TO_REFUND = [
        'declined', 'expired', 'generalError', 'communicationError', 'settlementError',
        'failedReview',
    ];

    /**
     * States in which the customer has ALREADY taken the money back through their bank.
     *
     * REFUNDING ONE OF THESE PAYS TWICE, which is why it is REJECTED and not merely unavailable.
     * `chargebackReversal` is deliberately NOT here — it means the chargeback was reversed and the
     * merchant kept the money, so a refund may well be legitimate; this repository establishes
     * nothing about the resulting refundability, so it takes the UNAVAILABLE arm naming the word.
     *
     * @var list<string>
     */
    public const ALREADY_RECLAIMED = ['chargeback', 'returnedItem'];

    /**
     * States that mean the recorded reference names a REFUND rather than the payment.
     *
     * A platform-side recording fault rather than a provider one, and worth its own refusal: the
     * merchant is told their order's recorded reference points at the wrong transaction, which is
     * actionable, instead of *"Authorize.Net reports this as refundPendingSettlement"*, which reads
     * like the refund already happened.
     *
     * @var list<string>
     */
    public const IS_ITSELF_A_REFUND = [
        self::STATUS_REFUND_PENDING_SETTLEMENT,
        self::STATUS_REFUND_SETTLED,
    ];

    /**
     * The `maxLength` the installed schema puts on both `refId` and `orderType.invoiceNumber`.
     *
     * The executor's key is `'ss-refund-' . hash('sha256', …)` — 74 characters — so it must be cut,
     * and WHERE it is cut is the whole value of the marker: the tail is the hash, so the last 20
     * characters are 80 bits of the digest and two different refunds of one order collide only by
     * accident of cryptographic hash. Cutting the FRONT would keep `'ss-refund-'` and throw the
     * distinguishing part away.
     */
    public const MARKER_LENGTH = 20;

    public function __construct(private AuthorizeNetRefundApi $api)
    {
    }

    public function paymentType(): string
    {
        return AuthorizeNetCaptureHandoff::GATEWAY;
    }

    public function supportsPartialRefund(): bool
    {
        /*
         * TRUE, AND THE PRE-SETTLEMENT CASE IS REFUSED BY THIS DRIVER RATHER THAN BY THE EXECUTOR'S
         * DOOR. `GatewayRefundExecutor` asks this question BEFORE it knows the capture's state, and
         * the answer depends on that state: a settled capture takes any figure, a pre-settlement
         * one takes only the whole payment. Answering false would refuse every partial refund on
         * the gateway, including the ordinary next-day one. See rule 4 on the class, and
         * `cancelInsteadOfRefunding()` for the other half.
         */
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
            /*
             * NOT SENT TO AUTHORIZE.NET (rule 3), AND STILL REQUIRED. It is what the minor-unit
             * figure above is denominated in, so without it the amount this rail would put on the
             * wire is meaningless.
             */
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
                'The Authorize.Net credentials for the store that took this payment are '
                . 'incomplete, so no refund can be sent. The login ID, transaction key and mode '
                . 'are all required.'
            );
        }

        try {
            $capture = $this->api->transaction($credentials, $reference);
        } catch (\Throwable $authorizeNetCouldNotBeAsked) {
            return $this->unavailableFromAThrow(
                'the payment could not be read', $reference, $storeId, $authorizeNetCouldNotBeAsked
            );
        }

        $refusal = $this->captureRefusal($capture);

        if ($refusal !== null) {
            return $refusal;
        }

        $ceiling = $this->capturedMinorUnits($capture, $currencyCode);

        if ($ceiling === null) {
            return RefundOutcome::unavailable(
                'Authorize.Net did not report an amount for this payment, so there is nothing to '
                . 'measure this refund against.'
            );
        }

        if ($amountInMinorUnits > $ceiling) {
            return RefundOutcome::rejected(
                'The refund is larger than the payment Authorize.Net took for this order.'
            );
        }

        $marker = $this->markerFor($idempotencyKey);

        if ($this->matches($capture, self::VOIDABLE)) {
            return $this->cancelInsteadOfRefunding(
                $credentials, $reference, $storeId, $amountInMinorUnits, $ceiling, $currencyCode, $marker
            );
        }

        if (($capture['amount_is_settled'] ?? false) !== true) {
            /*
             * THE CEILING MUST BE THE SETTLED FIGURE ON THIS PATH, AND THIS IS A MONEY GUARD RATHER
             * THAN A TIDY-UP — found by reviewing the rail's own seam, where `amount_is_settled`
             * was being reported and never read.
             *
             * `transaction()` answers `getSettleAmount()` when Authorize.Net names one and
             * `getAuthAmount()` otherwise, and the two are NOT interchangeable: an authorization may
             * be captured for less than it was taken for (the schema has an `allowPartialAuth`
             * transaction setting), so the authorized figure can be LARGER than what settled.
             * Measuring a refund against it would let a refund through that is bigger than the
             * money Authorize.Net actually moved. A capture the provider calls
             * `settledSuccessfully` while naming no settled amount is a contradiction this rail
             * cannot resolve, so it refuses instead of picking the generous reading.
             *
             * NOT ON THE VOID PATH, where there IS no settled amount by definition — a capture that
             * has not settled is measured against what was authorized, which is the only figure
             * there is and is also the whole of what a void can cancel.
             */
            return RefundOutcome::unavailable(
                'Authorize.Net reports this payment as settled but named no settled amount, so how '
                . 'much of it can be given back could not be established.'
            );
        }

        $card = $this->maskedCardOf($capture);

        if ($card === null) {
            /*
             * RULE 6. The refund request carries a payment element built from the provider's own
             * masked card ({@see AuthorizeNetRefundApi::refund()}), and this platform stores no
             * card data of its own. With nothing to put there the refund is not attempted —
             * rather than sent without it on the guess that Authorize.Net does not need it.
             */
            return RefundOutcome::unavailable(
                'Authorize.Net did not report the card this payment was taken from, so a refund '
                . 'cannot be sent for it. Refund this payment in the Authorize.Net merchant '
                . 'interface.'
            );
        }

        try {
            $answer = $this->api->refund(
                $credentials,
                $reference,
                $this->providerAmount($amountInMinorUnits, $currencyCode),
                $card['number'],
                $card['expiry'],
                $marker
            );
        } catch (\Throwable $theRefundCouldNotBeMade) {
            return $this->unavailableFromAThrow(
                'the refund call did not complete', $reference, $storeId, $theRefundCouldNotBeMade
            );
        }

        return $this->outcomeOf(
            $answer, $credentials, $amountInMinorUnits, $currencyCode, false
        );
    }

    /**
     * THE PRE-SETTLEMENT PATH — a void, and only for the whole payment.
     *
     * A PARTIAL REQUEST IS REFUSED RATHER THAN ROUNDED UP TO THE WHOLE CAPTURE; see rule 4 on the
     * class. The merchant is told the two things they can do about it, because *"this cannot be
     * done"* with no alternative is the refusal nobody can act on.
     *
     * @param  array{login_id: string, transaction_key: string, mode: string}  $credentials
     */
    private function cancelInsteadOfRefunding(
        array $credentials,
        string $reference,
        int $storeId,
        int $amountInMinorUnits,
        int $capturedMinorUnits,
        string $currencyCode,
        string $marker
    ): RefundOutcome {
        if ($amountInMinorUnits < $capturedMinorUnits) {
            return RefundOutcome::rejected(
                'This card payment has not settled at Authorize.Net yet, and a payment that has '
                . 'not settled can only be cancelled in full — Authorize.Net offers no partial '
                . 'cancellation. Either refund the whole payment now, or wait until it has settled '
                . '(usually the next working day) and then refund part of it.'
            );
        }

        try {
            $answer = $this->api->void($credentials, $reference, $marker);
        } catch (\Throwable $theVoidCouldNotBeMade) {
            return $this->unavailableFromAThrow(
                'the cancellation call did not complete', $reference, $storeId, $theVoidCouldNotBeMade
            );
        }

        return $this->outcomeOf(
            $answer,
            $credentials,
            /* The void returns the WHOLE capture, which is what was asked for to reach this line:
               the partial arm above has already refused anything smaller, so the asked figure and
               the capture's own are equal here. */
            $amountInMinorUnits,
            $currencyCode,
            true
        );
    }

    /**
     * WHY THIS PAYMENT MAY NOT BE REFUNDED AT ALL, or null when it may — which includes the void
     * path, whose own refusal is `cancelInsteadOfRefunding()`'s.
     *
     * AGAINST AUTHORIZE.NET'S ANSWER AND NOT AGAINST THIS PLATFORM'S COLUMNS, which is the whole
     * value of asking: `orders` records what this server believed it charged, and the only
     * authority on what was captured is the provider.
     *
     * @param  array{found: bool, status: ?string, amount: ?string, amount_is_settled: bool, card_number: ?string, card_expiry: ?string}  $capture
     */
    private function captureRefusal(array $capture): ?RefundOutcome
    {
        if (($capture['found'] ?? false) !== true) {
            return RefundOutcome::unavailable(
                'Authorize.Net did not return the transaction this order was paid through, so '
                . 'nothing about the payment could be established.'
            );
        }

        $status = trim((string) ($capture['status'] ?? ''));

        if ($status === '') {
            return RefundOutcome::unavailable(
                'Authorize.Net named no state for this payment, so whether it can be refunded is '
                . 'unknown.'
            );
        }

        if ($this->matches($capture, [self::STATUS_VOIDED])) {
            return RefundOutcome::rejected(
                'Authorize.Net reports this payment as cancelled, so the customer was never '
                . 'charged and there is nothing to give back.'
            );
        }

        if ($this->matches($capture, self::ALREADY_RECLAIMED)) {
            /* A REAL MONEY PROTECTION AND NOT A TECHNICALITY: the customer has already taken this
               payment back through their bank, so refunding it pays them twice. */
            return RefundOutcome::rejected(
                'The customer has already reclaimed this payment through their bank (Authorize.Net '
                . 'reports it as ' . $status . '), so refunding it would pay them a second time.'
            );
        }

        if ($this->matches($capture, self::NOTHING_TO_REFUND)) {
            return RefundOutcome::rejected(
                'Authorize.Net reports that this payment was never completed (' . $status . '), so '
                . 'there is no capture to refund.'
            );
        }

        if ($this->matches($capture, self::IS_ITSELF_A_REFUND)) {
            return RefundOutcome::unavailable(
                'The Authorize.Net transaction recorded for this order is itself a refund '
                . '(' . $status . '), not the payment, so it cannot be refunded. Check this '
                . 'order\'s payment in the Authorize.Net merchant interface.'
            );
        }

        if (! $this->matches($capture, self::VOIDABLE)
            && ! $this->matches($capture, [self::STATUS_SETTLED])
        ) {
            /*
             * RULE 6, AND THE PROVIDER'S OWN WORD IS IN THE MESSAGE. Everything the enum holds that
             * this rail does not read as definitely paid or definitely unpaid lands here —
             * `underReview`, `pendingSettlement`, `updatingSettlement`, `chargebackReversal`,
             * `couldNotVoid` and the rest. An operator can look that word up; a rail that guessed
             * at it would either void a settling capture or refuse a refundable one.
             */
            return RefundOutcome::unavailable(
                'Authorize.Net reports this payment as ' . $status . ', which this platform does '
                . 'not read as either refundable or unpaid, so no refund is attempted.'
            );
        }

        return null;
    }

    /**
     * Authorize.Net's answer, as one of the four honest outcomes.
     *
     * @param  array{approved: bool, id: ?string, code: ?string, message: ?string}  $answer
     * @param  array{login_id: string, transaction_key: string, mode: string}  $credentials
     * @param  bool  $wasACancellation  so the merchant is told which instrument moved the money;
     *                                  see rule 5 on the class
     */
    private function outcomeOf(
        array $answer,
        array $credentials,
        int $amountInMinorUnits,
        string $currencyCode,
        bool $wasACancellation
    ): RefundOutcome {
        $providerReference = trim((string) ($answer['id'] ?? ''));
        $code = trim((string) ($answer['code'] ?? ''));
        $message = trim((string) ($answer['message'] ?? ''));

        if (($answer['approved'] ?? false) !== true) {
            return RefundOutcome::rejected(
                ($wasACancellation
                    ? 'Authorize.Net did not cancel this payment'
                    : 'Authorize.Net did not make this refund')
                . ($message === '' ? '.' : ': ' . $message)
                . ($code === '' ? '' : ' (' . $code . ')'),
                $providerReference === '' ? null : $providerReference
            );
        }

        if ($providerReference === '') {
            /*
             * APPROVED, NAMING NOTHING. `UNAVAILABLE` and not `PENDING`: a refund with no
             * transaction id cannot be reconciled, looked up or shown to have happened, and
             * `RefundOutcome::settled()` would throw rather than construct. The merchant is sent to
             * the merchant interface rather than told a refund is in flight that nothing here can
             * point at.
             */
            return RefundOutcome::unavailable(
                'Authorize.Net accepted the request without naming a transaction, so this platform '
                . 'cannot record that a refund was made. Check this payment in the Authorize.Net '
                . 'merchant interface before trying again.'
            );
        }

        if ($wasACancellation) {
            /* SEE RULE 5. An approved void means the capture is never submitted for settlement, so
               the customer is not charged at all -- the Braintree rail's precedent and the same
               argument. */
            return RefundOutcome::settled(
                $providerReference,
                $amountInMinorUnits,
                $currencyCode,
                'Authorize.Net cancelled the payment before it settled, so the customer is not '
                . 'charged at all and no refund line will appear on their statement.'
            );
        }

        return $this->settlementOf($credentials, $providerReference, $amountInMinorUnits, $currencyCode);
    }

    /**
     * READ THE REFUND BACK, AND UPGRADE TO `SETTLED` ONLY IF AUTHORIZE.NET ITSELF SAYS SO.
     *
     * THE ONLY PLACE A SETTLEMENT EXISTS ON THIS RAIL, and it exists because the provider has a
     * word for each state: `refundPendingSettlement` and `refundSettledSuccessfully` are both in
     * `transactionStatusEnum`, so asking is not a guess. In practice a refund created a moment ago
     * answers the first, and `PENDING` is then the true outcome.
     *
     * **IT CAN NEVER WORSEN AN ACCEPTED REFUND.** A throw, a transaction the provider will not
     * return, a missing status, or any status other than `refundSettledSuccessfully` all leave the
     * outcome `PENDING` with the refund's own reference. Downgrading to `REJECTED` on a status this
     * rail cannot establish would tell the merchant a refund did not happen when it may have, which
     * is the worse of the two errors by a long way — `RefundOutcome`'s own note draws that line.
     *
     * @param  array{login_id: string, transaction_key: string, mode: string}  $credentials
     */
    private function settlementOf(
        array $credentials,
        string $providerReference,
        int $amountInMinorUnits,
        string $currencyCode
    ): RefundOutcome {
        try {
            $refund = $this->api->transaction($credentials, $providerReference);
        } catch (\Throwable $theRefundCouldNotBeReadBack) {
            $refund = [];
        }

        if ($this->matches($refund, [self::STATUS_REFUND_SETTLED])) {
            return RefundOutcome::settled(
                $providerReference,
                $amountInMinorUnits,
                $currencyCode,
                'Authorize.Net reports this refund as ' . self::STATUS_REFUND_SETTLED . '.'
            );
        }

        return RefundOutcome::pending(
            'Authorize.Net has accepted the refund. Its own records show a refund as '
            . 'pending settlement until the next batch closes, so the completion will appear in '
            . 'the Authorize.Net merchant interface rather than here.',
            $providerReference
        );
    }

    /**
     * Does the transaction's status match one of these?
     *
     * CASE-INSENSITIVE ON PURPOSE. Every value compared comes from the installed schema and the
     * provider spells them in camel case, but a status is a string off the wire and a rail whose
     * money decision turns on `strtolower` being unnecessary is one deployment away from being
     * wrong about it.
     *
     * @param  array<string, mixed>  $transaction
     * @param  list<string>  $statuses
     */
    private function matches(array $transaction, array $statuses): bool
    {
        $status = strtolower(trim((string) ($transaction['status'] ?? '')));

        if ($status === '') {
            return false;
        }

        return in_array($status, array_map('strtolower', $statuses), true);
    }

    /**
     * The capture's own amount in minor units, or null when Authorize.Net named none.
     *
     * "UNKNOWN" AND "ZERO" ARE DIFFERENT ANSWERS, which the Braintree rail learned by mutation in
     * the direction that lets money out: a numeric `"0.00"` is a real ceiling and *"the refund is
     * larger than the payment"* is the CORRECT refusal for it, while an ABSENT amount means nothing
     * can be compared. Collapsing the two would skip the provider ceiling on the capture that most
     * needs it.
     *
     * @param  array{found: bool, status: ?string, amount: ?string, amount_is_settled: bool, card_number: ?string, card_expiry: ?string}  $capture
     */
    private function capturedMinorUnits(array $capture, string $currencyCode): ?int
    {
        $amount = trim((string) ($capture['amount'] ?? ''));

        if ($amount === '' || ! is_numeric($amount)) {
            return null;
        }

        return StripeMoney::toMinorUnits($amount, $currencyCode);
    }

    /**
     * The masked card Authorize.Net reported for this capture, or null when it reported neither
     * half of it.
     *
     * BOTH HALVES OR NEITHER. The refund's payment element needs a number AND an expiry; sending
     * one with a blank other would be a request built from a value this platform does not have.
     *
     * @param  array{card_number: ?string, card_expiry: ?string}  $capture
     * @return array{number: string, expiry: string}|null
     */
    private function maskedCardOf(array $capture): ?array
    {
        $number = trim((string) ($capture['card_number'] ?? ''));
        $expiry = trim((string) ($capture['card_expiry'] ?? ''));

        if ($number === '' || $expiry === '') {
            return null;
        }

        return ['number' => $number, 'expiry' => $expiry];
    }

    /**
     * The amount as Authorize.Net's API wants it: a major-unit decimal string.
     *
     * The divisor is the ISO fact and comes from `StripeMoney::isZeroDecimal()`, which is the same
     * pair `GatewayRefundExecutor::minorUnitsFor()` used on the way in — the two must be exact
     * inverses or a correct refund becomes a recorded disagreement.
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
     * The 20-character reconciliation marker. See {@see MARKER_LENGTH} on why it is the TAIL.
     *
     * NOT AN IDEMPOTENCY KEY — rule 2 on the class says what is.
     */
    private function markerFor(string $idempotencyKey): string
    {
        $key = trim($idempotencyKey);

        return substr($key, -self::MARKER_LENGTH);
    }

    /**
     * The store whose Authorize.Net account holds this capture.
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
     * The capture's own store's Authorize.Net credentials, explicitly scoped. See the class note.
     *
     * ALL THREE OR NOTHING, the mode included — see the class note on why a defaulted environment
     * is worse than a refusal.
     *
     * @return array{login_id: string, transaction_key: string, mode: string}|null
     */
    private function credentialsFor(int $storeId): ?array
    {
        $loginId = trim((string) \App\Models\Utility::GetValueByName('authorizenet_login_id', $storeId));
        $transactionKey = trim((string) \App\Models\Utility::GetValueByName('authorizenet_transaction_key', $storeId));
        $mode = trim((string) \App\Models\Utility::GetValueByName('authorizenet_mode', $storeId));

        if ($loginId === '' || $transactionKey === '' || $mode === '') {
            return null;
        }

        return [
            'login_id' => $loginId,
            'transaction_key' => $transactionKey,
            'mode' => $mode,
        ];
    }

    /**
     * A throw from the provider conversation, logged and answered as `UNAVAILABLE`.
     *
     * THE MESSAGE IS LOGGED AND IS NOT PUT IN THE OUTCOME'S REASON. A provider exception message
     * can carry request ids and, on a misconfigured call, fragments of what was sent — on this rail
     * a masked card number among them; the outcome's reason reaches a merchant's screen. The
     * merchant is told which half of the conversation failed, which is what they can act on, and
     * the detail goes where an operator reads it.
     */
    private function unavailableFromAThrow(
        string $half,
        string $reference,
        int $storeId,
        \Throwable $failure
    ): RefundOutcome {
        Log::error('Authorize.Net refund could not be completed: ' . $half, [
            'store_id' => $storeId,
            'capture_reference_length' => strlen($reference),
            'exception' => $failure::class,
            'error' => $failure->getMessage(),
            'reason' => 'P04-P6-05 / RefundDriver rule 6. Nothing authoritative was learned, so '
                . 'the refund records "approved, not settled" and the money may or may not have '
                . 'moved — which is exactly what UNAVAILABLE means and why it is not REJECTED.',
        ]);

        return RefundOutcome::unavailable(
            'Authorize.Net could not be reached to make this refund. Nothing was recorded as '
            . 'refunded; check this payment in the Authorize.Net merchant interface before trying '
            . 'again.'
        );
    }
}
