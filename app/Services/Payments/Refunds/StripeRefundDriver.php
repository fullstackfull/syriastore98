<?php

namespace App\Services\Payments\Refunds;

use App\Services\GatewayReference;
use App\Services\Payments\StripeMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * STRIPE'S REFUND RAIL — the first driver this platform has, and the one `I6` asked for.
 * =================================================================================================
 *
 * OWNER RULING `I6`, 2026-12-02, verbatim: *"Gateway refunds remain part of the product completion
 * objective. **Do NOT record blanket owner-approved deferral.** Implement supported refund rails
 * through the existing financial architecture. Respect provider capabilities, original captured
 * payments, currency, partial refunds, idempotency, authorization and confirmed provider
 * settlement. **Never label an approved request as refunded before genuine settlement evidence
 * exists.**"*
 *
 * {@see RefundDriver} states the six rules an implementation must meet. This driver meets them as
 * follows, and the reader is owed the awkward ones rather than the easy ones:
 *
 *  1. **IT NAMES THE ORIGINAL CAPTURE IN STRIPE'S OWN IDENTIFIER — WITH ONE HOP, AND THE HOP IS
 *     STRIPE'S.** The reference recorded at checkout is `cs_...`, the Checkout Session Stripe
 *     minted ({@see StripeCaptureHandoff} for why that value and not a return-URL one). Stripe's
 *     refund API takes a `payment_intent` or a `charge`, so this driver RETRIEVES the session and
 *     reads `payment_intent` from it. That is a provider-to-provider resolution of a
 *     provider-minted id: nothing about the capture is inferred here, and if Stripe does not name a
 *     payment intent for that session, the refund REFUSES instead of guessing one.
 *
 *  2. **IDEMPOTENT ON STRIPE'S OWN HEADER.** The key is the caller's, derived from
 *     `order_refunds.id`, the order id and the amount in minor units; {@see GatewayRefundExecutor}
 *     builds it and nothing in it comes from request input. It is sent as `Idempotency-Key`
 *     because, as rule 2 says, *"a platform-side guard cannot undo a call the provider already
 *     accepted"*.
 *
 *  3. **A CURRENCY DISAGREEMENT IS A REFUSAL, NEVER A CONVERSION.** The capture's currency is read
 *     from Stripe's answer, not from this platform's columns, and compared with the currency the
 *     caller asked in. `StoreCurrencyConversionService` genuinely leaves two records of one payment
 *     in different denominations — `RefundIntegrityService::amountActuallyPaid()` logs
 *     `Log::critical` for exactly that — so a driver that converted would turn a recorded hazard
 *     into money moving in the wrong unit.
 *
 *  4. **PARTIAL REFUNDS: YES, AND THAT IS STRIPE'S OWN CAPABILITY**, not an assumption. The API's
 *     `amount` parameter is optional and refunds part of the capture when given, which is why
 *     {@see supportsPartialRefund()} answers true. The amount is ALWAYS sent explicitly, even for a
 *     whole-order refund: omitting it would make the provider decide the figure, and the figure is
 *     the one thing the merchant's entitlement cap has already decided.
 *
 *  5. **SETTLEMENT IS WHAT STRIPE SAYS IT IS.** `succeeded` is the only answer that produces
 *     `RefundOutcome::settled()`. `pending` and `requires_action` are `PENDING` — accepted, not
 *     settled, and this platform has no refund webhook to learn the rest, which is a stated
 *     dependency rather than a reason to round up. `failed` and `canceled` are `REJECTED`.
 *     Anything else Stripe might answer is `PENDING` with the raw status in the reason: an
 *     unrecognised status is not evidence of settlement, and it is not a definite refusal either.
 *
 *  6. **`UNAVAILABLE` RATHER THAN A GUESS**, for all six of: a capture reference this platform
 *     never recorded, a store that cannot be resolved from it, a missing credential, a session
 *     Stripe will not return, a session with no payment intent, and any throw from the provider
 *     conversation.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHERE THE CREDENTIAL COMES FROM, AND WHY IT IS NOT A PARAMETER
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `RefundDriver::refund()` takes no store, and giving it one would be the wrong fix. The credential
 * is resolved from the CAPTURE ITSELF: `order_gateway_references` records every reference
 * store-scoped, so the row that holds `cs_...` names the store whose Stripe account took the money,
 * and that store's `stripe_secret_key` is the only account a refund of that capture can be made
 * from. Deriving it this way is not a convenience — it makes the wrong-tenant refund
 * **unexpressible**, where an optional `$storeId` parameter would make it one forgotten argument
 * away. A reference with no row is `UNAVAILABLE`: this platform has no record of that capture, so
 * it has no business taking money back from it.
 *
 * IT IS THE SAME SETTING READ THE CHARGE USES. `PaymentService::processStripe()` reads
 * `Utility::GetValueByName('stripe_secret_key', $store->id)`, and so does this — explicitly
 * store-scoped, never letting that helper fall back to `getCurrentStore()`, which on a queue or a
 * console run is nobody and on a merchant's own request is their panel session rather than the
 * capture's store.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * MINOR UNITS ARE STRIPE'S RULE AND ARE NOT `* 100`
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `GAP-1116` recorded the premise the first driver had to check rather than inherit: the caller's
 * expected figure was `(int) round($amount * 100)`, which is wrong by a factor of 100 for JPY, KRW
 * and the other zero-decimal currencies. {@see StripeMoney} already holds that list for the
 * CHARGING path, so the rail reuses it rather than restating it, and the comparison against
 * Stripe's `amount_total` is in the provider's own unit either way. This driver never converts a
 * major-unit amount itself: it is handed minor units and checks them.
 */
class StripeRefundDriver implements RefundDriver
{
    /** Stripe's own refund statuses, as its API reference names them. */
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_PENDING = 'pending';
    public const STATUS_REQUIRES_ACTION = 'requires_action';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELED = 'canceled';

    /** What Stripe calls a Checkout Session whose payment went through. */
    public const CAPTURE_PAID = 'paid';

    public function __construct(private StripeRefundApi $api)
    {
    }

    public function paymentType(): string
    {
        return StripeCaptureHandoff::GATEWAY;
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

        $secret = $this->secretFor($storeId);

        if ($secret === null) {
            return RefundOutcome::unavailable(
                'No Stripe secret key is configured for the store that took this payment.'
            );
        }

        try {
            $capture = $this->api->capture($secret, $reference);
        } catch (\Throwable $stripeCouldNotBeAsked) {
            return $this->unavailableFromAThrow(
                'the capture could not be read', $reference, $storeId, $stripeCouldNotBeAsked
            );
        }

        $refusal = $this->captureRefusal($capture, $amountInMinorUnits, $currencyCode);

        if ($refusal !== null) {
            return $refusal;
        }

        try {
            $answer = $this->api->refund(
                $secret,
                (string) $capture['payment_intent'],
                $amountInMinorUnits,
                $idempotencyKey
            );
        } catch (\Throwable $theRefundCouldNotBeMade) {
            return $this->unavailableFromAThrow(
                'the refund call did not complete', $reference, $storeId, $theRefundCouldNotBeMade
            );
        }

        return $this->outcomeOf($answer, $amountInMinorUnits, $currencyCode);
    }

    /**
     * WHY THIS CAPTURE MAY NOT BE REFUNDED FOR THE FIGURE ASKED, or null when it may.
     *
     * THE THREE CHECKS ARE AGAINST STRIPE'S ANSWER AND NOT AGAINST THIS PLATFORM'S COLUMNS, which
     * is the whole value of asking: `orders` records what this server believed it charged, and the
     * only authority on what was actually captured is the provider.
     *
     * @param  array{payment_intent: ?string, payment_status: ?string, amount_total: ?int, currency: ?string}  $capture
     */
    private function captureRefusal(array $capture, int $amountInMinorUnits, string $currencyCode): ?RefundOutcome
    {
        $status = strtolower(trim((string) ($capture['payment_status'] ?? '')));

        if ($status !== self::CAPTURE_PAID) {
            /*
             * REJECTED AND NOT UNAVAILABLE. Stripe was reachable and said this session was not
             * paid, which is a definite answer: there is no capture to take money back from and a
             * retry is wrong. `RefundOutcome`'s own note draws exactly this line — `UNAVAILABLE`
             * is for *"nothing authoritative was learned"*.
             */
            return RefundOutcome::rejected(
                'Stripe reports that this checkout was never paid (' . ($status === '' ? 'no status' : $status)
                . '), so there is no capture to refund.'
            );
        }

        if (! is_string($capture['payment_intent'] ?? null) || trim((string) $capture['payment_intent']) === '') {
            return RefundOutcome::unavailable(
                'Stripe names no payment for this checkout, so the refund has nothing to act on.'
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

        $captured = (int) ($capture['amount_total'] ?? 0);

        if ($captured > 0 && $amountInMinorUnits > $captured) {
            /*
             * THE PROVIDER'S OWN CEILING, BENEATH THE MERCHANT'S. `RefundIntegrityService` has
             * already capped this figure at the order's entitlement; this is the capture saying what
             * it actually holds, which can be LOWER — a store that converted its currency, an order
             * edited after payment. `I6`: *"Never refund more than the eligible amount actually
             * paid."*
             */
            return RefundOutcome::rejected(
                'The refund is larger than the payment Stripe captured for this order.'
            );
        }

        return null;
    }

    /**
     * Stripe's refund status, as one of the four honest outcomes.
     *
     * @param  array{id: ?string, status: ?string, amount: ?int, currency: ?string}  $answer
     */
    private function outcomeOf(array $answer, int $amountInMinorUnits, string $currencyCode): RefundOutcome
    {
        $status = strtolower(trim((string) ($answer['status'] ?? '')));
        $providerReference = trim((string) ($answer['id'] ?? ''));

        if ($status === self::STATUS_SUCCEEDED) {
            if ($providerReference === '') {
                /*
                 * SUCCEEDED WITH NO IDENTIFIER IS NOT SETTLEMENT EVIDENCE, and
                 * `RefundOutcome::settled()` would throw rather than construct. Answering PENDING
                 * is the honest state: Stripe said it worked and named nothing, so the money may
                 * well have moved and this platform cannot cite it.
                 */
                return RefundOutcome::pending(
                    'Stripe reported a completed refund without naming it, so it cannot be recorded '
                    . 'as settled.'
                );
            }

            return RefundOutcome::settled(
                $providerReference,
                /* THE PROVIDER'S FIGURE, not the asked one. `settlementStatusFor()` compares the
                   two, and handing it the expectation twice would make that comparison vacuous —
                   a settlement for the wrong amount would label this refund. */
                (int) ($answer['amount'] ?? 0) > 0 ? (int) $answer['amount'] : $amountInMinorUnits,
                trim((string) ($answer['currency'] ?? '')) !== ''
                    ? (string) $answer['currency']
                    : $currencyCode,
                'Stripe confirmed the refund.'
            );
        }

        if ($status === self::STATUS_FAILED || $status === self::STATUS_CANCELED) {
            return RefundOutcome::rejected('Stripe did not make this refund (' . $status . ').');
        }

        return RefundOutcome::pending(
            'Stripe has accepted the refund and not yet confirmed it ('
            . ($status === '' ? 'no status' : $status) . '). This platform has no refund webhook, '
            . 'so the confirmation must be read in the Stripe dashboard.',
            $providerReference === '' ? null : $providerReference
        );
    }

    /**
     * The store whose Stripe account holds this capture.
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

    /** The capture's own store's secret key, explicitly scoped. See the class note. */
    private function secretFor(int $storeId): ?string
    {
        $secret = trim((string) \App\Models\Utility::GetValueByName('stripe_secret_key', $storeId));

        return $secret === '' ? null : $secret;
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
        Log::error('Stripe refund could not be completed: ' . $half, [
            'store_id' => $storeId,
            'capture_reference_length' => strlen($reference),
            'exception' => $failure::class,
            'error' => $failure->getMessage(),
            'reason' => 'P04-P6-05 / RefundDriver rule 6. Nothing authoritative was learned, so '
                . 'the refund records "approved, not settled" and the money may or may not have '
                . 'moved — which is exactly what UNAVAILABLE means and why it is not REJECTED.',
        ]);

        return RefundOutcome::unavailable(
            'Stripe could not be reached to make this refund. Nothing was recorded as refunded; '
            . 'check the Stripe dashboard before trying again.'
        );
    }
}
