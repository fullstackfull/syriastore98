<?php

namespace App\Services\Payments\Refunds;

use App\Services\GatewayReference;
use App\Services\Payments\StripeMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * MOLLIE'S REFUND RAIL — the THIRD driver, and the first whose ordinary successful answer is NOT a
 * settlement.
 * =================================================================================================
 *
 * OWNER RULING `I6`, 2026-12-02: *"Implement supported refund rails through the existing financial
 * architecture. Respect provider capabilities, original captured payments, currency, partial
 * refunds, idempotency, authorization and confirmed provider settlement. **Never label an approved
 * request as refunded before genuine settlement evidence exists.** Missing credentials or provider
 * capabilities are genuine dependencies, not authorization to fabricate functionality."*
 *
 * {@see RefundDriver}'s six rules, met — and the two that make this rail different first:
 *
 *  1. **A MOLLIE REFUND IS ASYNCHRONOUS, SO THE HAPPY PATH IS `PENDING` AND NOT `SETTLED`.** Mollie
 *     answers a created refund with `status: queued` (then `pending`, `processing`, and finally
 *     `refunded` — its own `Mollie\Api\Types\RefundStatus` constants). The money has NOT left the
 *     merchant's balance when this driver returns. `RefundOutcome::settled()` is therefore reached
 *     only when Mollie itself says `refunded`, which in practice means a later read and not this
 *     one. **THIS IS THE SENTENCE OF `I6` WORKING, NOT A LIMITATION:** the other two rails get a
 *     synchronous confirmation and this one does not, and a driver that mapped `queued` to SETTLED
 *     would be labelling an approved request refunded before settlement evidence exists. The refund
 *     id IS carried on the pending outcome, so the evidence exists to confirm it later and the
 *     merchant is told, in words, that Mollie has accepted it and not yet paid it.
 *
 *  2. **MOLLIE'S `amountRemaining` IS A PERMISSION, NOT A CEILING — AND USING IT AS ONE WOULD
 *     BREAK `I6` IN THE EXPENSIVE DIRECTION.** The SDK documents it: *"For some payment methods
 *     this amount can be higher than the payment amount. This is possible to reimburse the costs
 *     for a return shipment to your customer for example."* So Mollie will knowingly allow a refund
 *     LARGER than the capture, and `I6` says *"Never refund more than the eligible amount actually
 *     paid"*. {@see capturedMinorUnits()} therefore computes the provider ceiling as
 *     **`amount − amountRefunded`** and takes `amountRemaining` only as the lower of the two.
 *     Over-refunding a return shipment may well be a thing a merchant wants; it is not a thing this
 *     refund rail may do on its own, because the figure it was handed came from an order's
 *     entitlement and nothing in it describes postage.
 *
 *  3. **IDEMPOTENCY IS THE PROVIDER'S OWN, AND IT IS REAL HERE.** Mollie accepts an
 *     `Idempotency-Key` header (`MollieApiClient::setIdempotencyKey()`), so the key
 *     {@see GatewayRefundExecutor} derives from the refund row is SENT and a repeated create
 *     returns the first refund instead of making a second. That is rule 2 met by the provider, as
 *     Stripe's is, and unlike Braintree's — whose SDK has no such argument and whose docblock says
 *     so rather than pretending. The platform-side entitlement cap still stands in front of it.
 *
 *  4. **A CURRENCY DISAGREEMENT IS A REFUSAL, NEVER A CONVERSION.** The currency is read from
 *     Mollie's own answer about the capture and compared with the currency the refund was asked in.
 *     This platform does not hold a rate it may move a customer's money at.
 *
 *  5. **PRE-CAPTURE, THE INSTRUMENT IS A CANCEL, AND IT IS ALL-OR-NOTHING.** A Mollie payment that
 *     is `open` or `authorized` has taken nothing yet; `payments->cancel()` withdraws it whole.
 *     There is no partial cancel, so a PARTIAL request against such a payment is REFUSED with the
 *     merchant's two real options named — never rounded up to the whole payment, which would hand
 *     the customer more than the merchant approved. Identical reasoning to
 *     {@see BraintreeRefundDriver::cancelInsteadOfRefunding()}, different provider verbs.
 *
 *  6. **NOTHING IS GUESSED WHEN MOLLIE CANNOT BE ASKED.** A throw from either half of the
 *     conversation is logged with its cause and answered `UNAVAILABLE` — "approved, not settled",
 *     the money may or may not have moved — and the provider's message goes to the log and not to
 *     the merchant's screen.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE TENANT, AND WHY IT IS NOT A PARAMETER
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * {@see storeOfCapture()} reads the store from `order_gateway_references` by the capture reference.
 * The credential a refund is drawn with is therefore the CAPTURE's store's, and a caller cannot
 * name a different one — there is no argument in which to name it. CLAUDE.md §1: *"A tenant
 * predicate built from caller-supplied input is not a tenant check"*, and the input here is a
 * reference whose own row produces the store rather than being compared with it.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY `StripeMoney` IS USED BY A MOLLIE DRIVER
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Because it is the platform's ONE ISO-4217 minor-unit conversion and the class name is a
 * misnomer, not a scope. `GatewayRefundExecutor::minorUnitsFor()` routes every gateway's conversion
 * through it for exactly this reason: a second copy of the zero-decimal list is the duplicated-figure
 * hazard CLAUDE.md §3 records, and the one that would be wrong is always the copy.
 *
 * **AND THE SCALE MOLLIE IS WRITTEN BACK IN COMES FROM MOLLIE.** {@see providerAmount()} counts the
 * decimals in the capture's OWN `amount.value` string and formats the refund to the same scale,
 * rather than assuming two. That is a measurement of the provider's convention for this currency
 * instead of a guess about it, and `StripeMoney::isZeroDecimal()` is used only for the DIVISOR —
 * how many minor units make a major one — which is an ISO fact and not a Mollie one.
 */
class MollieRefundDriver implements RefundDriver
{
    /** Mollie's payment statuses — `Mollie\Api\Types\PaymentStatus`. */
    public const STATUS_OPEN = 'open';
    public const STATUS_PENDING = 'pending';
    public const STATUS_AUTHORIZED = 'authorized';
    public const STATUS_PAID = 'paid';
    public const STATUS_CANCELED = 'canceled';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_FAILED = 'failed';

    /** Mollie's refund statuses — `Mollie\Api\Types\RefundStatus`. */
    public const REFUND_REFUNDED = 'refunded';
    public const REFUND_FAILED = 'failed';
    public const REFUND_CANCELED = 'canceled';

    /**
     * A payment that has taken nothing yet, so the instrument is a cancel and not a refund.
     *
     * `open` and `authorized` only. `pending` is NOT here: Mollie's `pending` means the payment is
     * on its way and neither cancellable nor refundable, which is the mid-flight state the
     * Braintree rail calls `MID_SETTLEMENT` and answers `UNAVAILABLE` for.
     */
    public const CANCELLABLE = [self::STATUS_OPEN, self::STATUS_AUTHORIZED];

    /** Mollie was reachable and says this payment never took money. A retry is wrong. */
    public const DEAD = [self::STATUS_CANCELED, self::STATUS_EXPIRED, self::STATUS_FAILED];

    public function __construct(private MollieRefundApi $api)
    {
    }

    public function paymentType(): string
    {
        return MollieCaptureHandoff::GATEWAY;
    }

    /** Mollie refunds any part of a paid payment, repeatedly, up to its remaining balance. */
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
                'No Mollie API key is configured for the store that took this payment.'
            );
        }

        try {
            $capture = $this->api->capture($credentials, $reference);
        } catch (\Throwable $mollieCouldNotBeAsked) {
            return $this->unavailableFromAThrow(
                'the payment could not be read', $reference, $storeId, $mollieCouldNotBeAsked
            );
        }

        $refusal = $this->captureRefusal($capture, $amountInMinorUnits, $currencyCode);

        if ($refusal !== null) {
            return $refusal;
        }

        $status = strtolower(trim((string) ($capture['status'] ?? '')));

        if (in_array($status, self::CANCELLABLE, true)) {
            return $this->cancelInsteadOfRefunding(
                $credentials, $reference, $storeId, $capture, $amountInMinorUnits, $currencyCode
            );
        }

        try {
            $answer = $this->api->refund(
                $credentials,
                $reference,
                $this->providerAmount($amountInMinorUnits, $currencyCode, $capture),
                $this->captureCurrency($capture, $currencyCode),
                $idempotencyKey
            );
        } catch (\Throwable $theRefundCouldNotBeMade) {
            return $this->unavailableFromAThrow(
                'the refund call did not complete', $reference, $storeId, $theRefundCouldNotBeMade
            );
        }

        return $this->outcomeOf($answer, $amountInMinorUnits, $currencyCode, false);
    }

    /**
     * THE PRE-CAPTURE PATH — a cancel, and only for the whole payment.
     *
     * A PARTIAL REQUEST IS REFUSED RATHER THAN ROUNDED UP. Cancelling an `authorized` payment to
     * satisfy a request for part of it would release the whole authorisation: the customer is
     * charged nothing at all, which is MORE than the merchant approved, and the order's entitlement
     * arithmetic would then describe something that did not happen. The merchant is told both of
     * the things they can actually do.
     *
     * @param  array{api_key: string}  $credentials
     * @param  array{found: bool, status: ?string, amount: ?string, refunded: ?string, remaining: ?string, currency: ?string, refundable: bool}  $capture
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
                'Mollie has not collected this payment yet, so it can only be cancelled in full — '
                . 'there is no partial cancellation. Either refund the whole payment, or wait '
                . 'until Mollie reports it as paid and then refund this part of it.'
            );
        }

        try {
            $answer = $this->api->cancel($credentials, $reference);
        } catch (\Throwable $theCancellationFailed) {
            return $this->unavailableFromAThrow(
                'the payment could not be cancelled', $reference, $storeId, $theCancellationFailed
            );
        }

        return $this->outcomeOf($answer, $amountInMinorUnits, $currencyCode, true);
    }

    /**
     * Whether Mollie's answer about the capture refuses the refund outright, and why.
     *
     * @param  array{found: bool, status: ?string, amount: ?string, refunded: ?string, remaining: ?string, currency: ?string, refundable: bool}  $capture
     */
    private function captureRefusal(array $capture, int $amountInMinorUnits, string $currencyCode): ?RefundOutcome
    {
        if (empty($capture['found'])) {
            return RefundOutcome::unavailable(
                'Mollie does not return a payment for this order\'s recorded reference, so the '
                . 'refund has nothing to act on.'
            );
        }

        $status = strtolower(trim((string) ($capture['status'] ?? '')));

        if ($status === '') {
            return RefundOutcome::unavailable(
                'Mollie did not say what state this payment is in, so it is not known whether it '
                . 'can be refunded.'
            );
        }

        $captureCurrency = strtoupper(trim((string) ($capture['currency'] ?? '')));
        $asked = strtoupper(trim($currencyCode));

        if ($captureCurrency !== '' && $captureCurrency !== $asked) {
            /* RULE 4. A refusal, never a conversion — see the class note. */
            return RefundOutcome::rejected(
                'The payment was taken in ' . $captureCurrency . ' and the refund was asked in '
                . $asked . '. A refund is only made in the currency the money arrived in.'
            );
        }

        if (in_array($status, self::DEAD, true)) {
            return RefundOutcome::rejected(
                'Mollie reports that this payment never completed (' . $status . '), so there is '
                . 'no money to give back.'
            );
        }

        if ($status === self::STATUS_PENDING) {
            /*
             * NEITHER INSTRUMENT IS ACCEPTED IN THIS STATE. Mollie's `pending` is a payment on its
             * way: not cancellable, not yet refundable. Nothing authoritative can be done now and a
             * retry later is the right action, which is `UNAVAILABLE`'s meaning and not
             * `REJECTED`'s.
             */
            return RefundOutcome::unavailable(
                'Mollie is still collecting this payment, where it can be neither refunded nor '
                . 'cancelled. Try again once Mollie reports it as paid.'
            );
        }

        if ($status !== self::STATUS_PAID && ! in_array($status, self::CANCELLABLE, true)) {
            /*
             * A STATUS THIS RAIL DOES NOT KNOW. Mollie has added statuses before, and acting on an
             * unrecognised one would be acting on a guess. Named in the message because the
             * merchant's next step depends on which it is.
             */
            return RefundOutcome::unavailable(
                'Mollie reports this payment as "' . $status . '", which this platform does not '
                . 'know how to refund. Check the payment in Mollie before trying again.'
            );
        }

        if ($status === self::STATUS_PAID && empty($capture['refundable'])) {
            /*
             * THE PROVIDER'S OWN "NO". `amountRemaining === null` is Mollie saying this payment
             * method cannot be reversed at all — `Payment::canBeRefunded()` is exactly that test.
             * A definite answer, so `REJECTED`: a retry will not change it, and the merchant needs
             * to refund the customer another way.
             */
            return RefundOutcome::rejected(
                'Mollie reports that this payment cannot be refunded through it. Refund the '
                . 'customer by another means and record it against this order.'
            );
        }

        $capturedMinorUnits = $this->capturedMinorUnits($capture, $currencyCode);

        if ($capturedMinorUnits !== null && $amountInMinorUnits > $capturedMinorUnits) {
            /*
             * THE PROVIDER'S CEILING, BENEATH THE MERCHANT'S. `RefundIntegrityService` has already
             * capped this figure at the order's entitlement; this is the capture saying what it
             * still holds, which can be LOWER — a part of it already refunded, a store that
             * converted its currency, an order edited after payment. `I6`: *"Never refund more than
             * the eligible amount actually paid."*
             */
            return RefundOutcome::rejected(
                'The refund is larger than the part of this payment Mollie can still give back.'
            );
        }

        return null;
    }

    /**
     * Mollie's answer, as one of the four honest outcomes.
     *
     * **`queued` IS THE NORMAL ANSWER AND IT IS `PENDING`.** See rule 1 on the class: Mollie's
     * refunds are asynchronous, so `SETTLED` is reached only when Mollie itself says `refunded`.
     * The refund's own id is carried on the pending outcome, which is what makes a later
     * confirmation possible — `RefundOutcome::pending()` takes a provider reference for exactly
     * this case, and `RefundIntegrityService` can tell "accepted, not yet paid" from "we do not
     * know" because of it.
     *
     * @param  array{success: bool, id: ?string, status: ?string, amount: ?string, currency: ?string, error_code: ?string, message: ?string}  $answer
     * @param  bool  $wasACancellation  so the merchant is told which instrument moved the money
     */
    private function outcomeOf(
        array $answer,
        int $amountInMinorUnits,
        string $currencyCode,
        bool $wasACancellation
    ): RefundOutcome {
        $providerReference = trim((string) ($answer['id'] ?? ''));
        $status = strtolower(trim((string) ($answer['status'] ?? '')));

        if (empty($answer['success'])) {
            $code = trim((string) ($answer['error_code'] ?? ''));
            $message = trim((string) ($answer['message'] ?? ''));

            return RefundOutcome::rejected(
                ($wasACancellation
                    ? 'Mollie did not cancel this payment'
                    : 'Mollie did not make this refund')
                . ($message === '' ? '.' : ': ' . $message)
                . ($code === '' ? '' : ' (' . $code . ')'),
                $providerReference === '' ? null : $providerReference
            );
        }

        if ($providerReference === '') {
            /*
             * SUCCESS WITH NO IDENTIFIER IS NOT SETTLEMENT EVIDENCE, and `RefundOutcome::settled()`
             * would throw rather than construct. `PENDING` is the honest state.
             */
            return RefundOutcome::pending(
                'Mollie reported success without naming the refund, so it cannot be recorded as '
                . 'settled.'
            );
        }

        /*
         * THE CANCELLATION IS JUDGED FIRST, AND THE ORIGINAL ORDER OF THESE TWO BLOCKS WAS A
         * DEFECT THAT A TEST FOUND BEFORE ANY MERCHANT DID.
         *
         * `payments->cancel()` answers the PAYMENT in its new state, and that state is `canceled`
         * — the same word a dead REFUND resource carries. With the dead-status check first, a
         * cancellation that WORKED was reported as *"Mollie accepted the refund and then reported
         * it as canceled, so no money was returned"*: a false statement about money, and the
         * dangerous direction of false. The customer really is never charged, so a merchant told
         * nothing happened would refund them again by another means — the double refund `I6`
         * exists to prevent, arrived at through an over-cautious reading rather than an
         * over-confident one.
         *
         * So `canceled` means SUCCESS on this path and FAILURE on the other, and the two cannot
         * share a branch. Pinned in both directions by
         * `MollieGatewayRefundTest::test_a_whole_refund_before_capture_is_a_cancellation` and
         * `::test_a_cancellation_that_did_not_take_is_not_a_settlement`.
         */
        if ($wasACancellation) {
            if ($status !== self::STATUS_CANCELED) {
                /*
                 * MOLLIE ANSWERED WITHOUT CANCELLING. A payment that raced the cancellation to
                 * `paid` comes back here, and it is neither settled (nothing was returned) nor
                 * refused (the money is now refundable, by the ordinary path, on a retry).
                 */
                return RefundOutcome::unavailable(
                    'Mollie answered the cancellation but reports this payment as "' . $status
                    . '" rather than cancelled, so nothing has been returned. Check the payment '
                    . 'in Mollie and try again.'
                );
            }

            /*
             * A CANCELLED PAYMENT IS SYNCHRONOUSLY FINAL, unlike a refund: the customer is simply
             * never charged.
             */
            return RefundOutcome::settled(
                $providerReference,
                $amountInMinorUnits,
                $this->answerCurrency($answer, $currencyCode),
                'Mollie cancelled the payment before it was collected, so the customer is not '
                . 'charged at all and no refund line will appear on their statement.'
            );
        }

        if (in_array($status, [self::REFUND_FAILED, self::REFUND_CANCELED], true)) {
            /*
             * MOLLIE RETURNED A RESOURCE AND THE RESOURCE SAYS IT DID NOT WORK. A created refund
             * can come back already failed; reading `success` alone would record that as money
             * moved.
             */
            return RefundOutcome::rejected(
                'Mollie accepted the refund and then reported it as "' . $status . '", so no money '
                . 'was returned.',
                $providerReference
            );
        }

        if ($status === self::REFUND_REFUNDED) {
            return RefundOutcome::settled(
                $providerReference,
                $amountInMinorUnits,
                $this->answerCurrency($answer, $currencyCode),
                'Mollie confirmed the refund as paid.'
            );
        }

        /* THE ORDINARY PATH: `queued`, `pending` or `processing`. Rule 1. */
        return RefundOutcome::pending(
            'Mollie accepted the refund' . ($status === '' ? '' : ' (' . $status . ')')
            . ' and has not paid it out yet. It is recorded as approved, not settled, until Mollie '
            . 'reports it as refunded.',
            $providerReference
        );
    }

    /**
     * The provider ceiling: what Mollie can still give back of this capture, in minor units.
     *
     * **NOT `amountRemaining` ALONE, AND THAT IS THE DECISION OF THIS FILE.** The SDK documents
     * `amountRemaining` as possibly HIGHER than the payment — Mollie deliberately allows an
     * over-refund so a merchant can reimburse return postage. `I6` says *"Never refund more than
     * the eligible amount actually paid"*, and the figure this driver is handed came from an
     * order's refund entitlement, which describes goods and tax and nothing about postage. So the
     * ceiling is the LOWER of:
     *
     *   - `amount − refunded`, what was actually paid and not yet given back; and
     *   - `remaining`, Mollie's own permission, which can be lower after a chargeback.
     *
     * NULL IS "UNKNOWN" and applies no provider ceiling, leaving the platform's entitlement cap as
     * the only one — the honest degradation, taken only when Mollie named no amount at all.
     *
     * ZERO IS A REAL CEILING AND NOT "UNKNOWN", which is the lesson the Braintree rail learned by
     * mutation: a fully-refunded Mollie payment has `amount − refunded = 0`, and *"the refund is
     * larger than the part of this payment Mollie can still give back"* is the CORRECT refusal for
     * it. Collapsing zero into null would skip the provider ceiling on exactly the capture that
     * most needs it — the one a refund has already been taken from. That is the double-refund case,
     * so it is a `P04-P6-04` guard as well as a `P04-P6-05` one.
     *
     * @param  array{found: bool, status: ?string, amount: ?string, refunded: ?string, remaining: ?string, currency: ?string, refundable: bool}  $capture
     */
    private function capturedMinorUnits(array $capture, string $currencyCode): ?int
    {
        $amount = trim((string) ($capture['amount'] ?? ''));

        if ($amount === '' || ! is_numeric($amount)) {
            return null;
        }

        $currency = $this->captureCurrency($capture, $currencyCode);
        $paid = StripeMoney::toMinorUnits($amount, $currency);

        $refunded = trim((string) ($capture['refunded'] ?? ''));
        $alreadyGivenBack = $refunded !== '' && is_numeric($refunded)
            ? StripeMoney::toMinorUnits($refunded, $currency)
            : 0;

        $ceiling = $paid - $alreadyGivenBack;

        if ($ceiling < 0) {
            /* Mollie says more has been refunded than was paid. Nothing further may be sent. */
            $ceiling = 0;
        }

        $remaining = trim((string) ($capture['remaining'] ?? ''));

        if ($remaining !== '' && is_numeric($remaining)) {
            $permitted = StripeMoney::toMinorUnits($remaining, $currency);

            if ($permitted < $ceiling) {
                $ceiling = $permitted;
            }
        }

        return $ceiling;
    }

    /**
     * The amount as Mollie's API wants it: a major-unit decimal string.
     *
     * **THE SCALE IS MOLLIE'S OWN, READ FROM THE CAPTURE.** Mollie's `amount.value` must carry the
     * number of decimals the currency has, and this platform does not hold a table of that — the
     * ISO zero-decimal list in `StripeMoney` answers a different question (how many minor units
     * make a major one) and the two are not the same for every currency Mollie supports. The
     * capture Mollie just described is written in Mollie's own convention for this currency, so the
     * refund is written to the same scale. A guess of "always two" would be rejected outright for a
     * zero-decimal currency, and the merchant would see a transport failure rather than an answer.
     *
     * The divisor IS the ISO fact, so it comes from `StripeMoney::isZeroDecimal()`.
     * `number_format` without a thousands separator, because `"1,070.00"` is not a number to any
     * payment API.
     *
     * @param  array{found: bool, status: ?string, amount: ?string, refunded: ?string, remaining: ?string, currency: ?string, refundable: bool}  $capture
     */
    private function providerAmount(int $amountInMinorUnits, string $currencyCode, array $capture): string
    {
        $major = StripeMoney::isZeroDecimal($currencyCode)
            ? $amountInMinorUnits
            : $amountInMinorUnits / 100;

        return number_format($major, $this->scaleOf($capture, $currencyCode), '.', '');
    }

    /**
     * How many decimals Mollie writes this currency with, counted from the capture's own value.
     *
     * Falls back to the ISO shape — 0 for a zero-decimal currency, 2 otherwise — when Mollie named
     * no amount, which is the only case where there is nothing to read.
     *
     * @param  array{found: bool, status: ?string, amount: ?string, refunded: ?string, remaining: ?string, currency: ?string, refundable: bool}  $capture
     */
    private function scaleOf(array $capture, string $currencyCode): int
    {
        $amount = trim((string) ($capture['amount'] ?? ''));
        $dot = strrpos($amount, '.');

        if ($amount !== '' && is_numeric($amount) && $dot !== false) {
            return strlen(substr($amount, $dot + 1));
        }

        if ($amount !== '' && is_numeric($amount)) {
            return 0;
        }

        return StripeMoney::isZeroDecimal($currencyCode) ? 0 : 2;
    }

    /**
     * The capture's own currency, falling back to the one the refund was asked in.
     *
     * Only reached once {@see captureRefusal()} has established they agree, or that Mollie named
     * none — so this never silently substitutes a different denomination.
     *
     * @param  array{found: bool, status: ?string, amount: ?string, refunded: ?string, remaining: ?string, currency: ?string, refundable: bool}  $capture
     */
    private function captureCurrency(array $capture, string $currencyCode): string
    {
        $currency = trim((string) ($capture['currency'] ?? ''));

        return $currency !== '' ? $currency : $currencyCode;
    }

    /**
     * @param  array{success: bool, id: ?string, status: ?string, amount: ?string, currency: ?string, error_code: ?string, message: ?string}  $answer
     */
    private function answerCurrency(array $answer, string $currencyCode): string
    {
        $currency = trim((string) ($answer['currency'] ?? ''));

        return $currency !== '' ? $currency : $currencyCode;
    }

    /**
     * The store whose Mollie account holds this capture.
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
     * The capture's own store's Mollie API key, explicitly scoped.
     *
     * THE SAME SETTING NAME THE CHARGING PATH READS — `PaymentService::processMollie()` reads
     * exactly `mollie_api_key` — so a refund is drawn from the account the charge was made to.
     * ONE value and no mode: Mollie's key prefix carries the mode, so there is nothing here that
     * can point a live key at a sandbox.
     *
     * @return array{api_key: string}|null
     */
    private function credentialsFor(int $storeId): ?array
    {
        $apiKey = trim((string) \App\Models\Utility::GetValueByName('mollie_api_key', $storeId));

        return $apiKey === '' ? null : ['api_key' => $apiKey];
    }

    /**
     * A throw from the provider conversation, logged and answered as `UNAVAILABLE`.
     *
     * THE MESSAGE IS LOGGED AND IS NOT PUT IN THE OUTCOME'S REASON. A Mollie `ApiException` carries
     * the request's own field names and, on a misconfigured call, fragments of what was sent; the
     * outcome's reason reaches a merchant's screen. The merchant is told which half of the
     * conversation failed, which is what they can act on, and the detail goes where an operator
     * reads it.
     */
    private function unavailableFromAThrow(
        string $half,
        string $reference,
        int $storeId,
        \Throwable $failure
    ): RefundOutcome {
        Log::error('Mollie refund could not be completed: ' . $half, [
            'store_id' => $storeId,
            'capture_reference_length' => strlen($reference),
            'exception' => $failure::class,
            'error' => $failure->getMessage(),
            'reason' => 'P04-P6-05 / RefundDriver rule 6. Nothing authoritative was learned, so '
                . 'the refund records "approved, not settled" and the money may or may not have '
                . 'moved — which is exactly what UNAVAILABLE means and why it is not REJECTED.',
        ]);

        return RefundOutcome::unavailable(
            'Mollie could not be reached to make this refund. Nothing was recorded as refunded; '
            . 'check the Mollie dashboard before trying again.'
        );
    }
}
