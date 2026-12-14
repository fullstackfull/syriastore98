<?php

namespace App\Support\Payments;

use App\Services\OrderTotalReconciler;
use App\Services\PaymentVerificationResult;

/**
 * THE STOREFRONT PAYPAL CAPTURE — THE DECISION AND THE READING, WITH NO TRANSPORT — `GAP-483`.
 * =================================================================================================
 *
 * ## THE DEFECT THIS CLASS EXISTS FOR
 *
 * `PaymentService::processPayPal()` creates a PayPal order with `intent: CAPTURE` and hands the
 * shopper the provider's `approve` link. **Nothing on the storefront ever captured it.** PayPal
 * Orders v2 `intent: CAPTURE` states what an order is FOR; `POST /v2/checkout/orders/{id}/capture`
 * is the only call that moves the money, and until this class landed it occurred **once in the
 * whole of `app/`** — on the SaaS *plan* path, in `PaypalPaymentController::planGetPaymentStatus()`.
 * The storefront return is the generic `PaymentController::getProductStatus()`, which held no
 * `paypal` arm at all. So a shopper completed a checkout, PayPal held an approved order that
 * expired, and **nobody was ever charged**.
 *
 * It had been invisible because every control on the path was working as designed:
 * `PaymentVerificationService` holds no `paypal` arm, so the order fell to `STATUS_PENDING` — the
 * owner's approved no-unverified-`Paid` default — and nothing false was recorded anywhere. No
 * wallet credited, no `Paid` row, no failing test. A merchant saw a Pending order and a shopper
 * saw a finished checkout.
 *
 * ## THE OWNER'S RULING, AND WHY THE MODE GATE IS THE SHAPE OF IT
 *
 *   > *"Complete PayPal capture safely in sandbox; keep unverified production payment functionality
 *   > disabled."*
 *
 * Taking a capture changes what a shopper is charged — from nothing to the order total — which
 * `CLAUDE.md` §2 reserves to the owner. The ruling authorises the capture **in sandbox** and leaves
 * production disabled, so the gate is not caution around the edge of the feature: it IS the
 * feature's authorised extent. In any non-sandbox configuration the leg refuses, loudly, naming
 * {@see CAPTURE_DISABLED_OUTSIDE_SANDBOX} — never silently, and never by pretending to succeed.
 *
 * **THE MODE IS A SERVER-SIDE READ AND A CALLER CANNOT INFLUENCE IT.** The arm reads
 * `Utility::GetValueByName('paypal_mode', $store->id)` — the merchant's own `settings` row for the
 * store the ROUTE resolved — and compares it here. Nothing in the request body or query string is
 * consulted; a `paypal_mode` posted by a shopper reaches nothing. That matters because
 * `CLAUDE.md` §1 records four separate defects produced by a predicate built from caller-supplied
 * input, and a mode flag a caller could flip would be the fifth and the most expensive.
 *
 * ## THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE
 *
 * `CLAUDE.md` §3: *"when a census hunts for something dangerous, enumerate the safe set instead"* —
 * a list of dangerous spellings is always short by the one nobody thought of. A gate written
 * `$mode === 'live'` would admit `'production'`, `'prod'`, `'LIVE'`, `''` and every future spelling
 * **into the capture**. So {@see modePermitsCapture()} asks whether the mode IS `sandbox` and
 * treats everything else as production BY DEFAULT. Being wrong then costs a sandbox merchant a
 * refusal; being wrong the other way charges a real shopper.
 *
 * An ABSENT mode refuses too, and that is deliberate rather than incidental: `processPayPal()`'s
 * own branch is `if ($paypal_mode == 'live') { live } else { sandbox }`, so an unset mode INITIATES
 * against the sandbox credentials while being no declaration at all. Refusing it leaves a
 * mis-configured store exactly where it is today — the one direction that can cost nobody anything.
 *
 * ## WHY THE READING IS HERE AND THE TRANSPORT IS NOT
 *
 * This container has live outbound egress (`CLAUDE.md` §3), and the installed `srmklive/paypal`
 * talks through **Guzzle**, which calls `\curl_exec($easy->handle)` **fully qualified** — so
 * `tests/Support/Security/outbound-curl-shims.php` cannot shadow it, and
 * `NoTestReachesALivePaymentHostTest` names that as *"the single biggest gap here"*. A test that
 * constructed the real client would really reach PayPal. Everything in this class is therefore a
 * pure function over the decoded answer, and the one call that opens a socket lives behind
 * `PaymentController::capturePaypalOrder()` — overridable only by subclassing, with no property,
 * no setter and no production container binding (`GAP-1182`'s rule for its Tap sibling).
 *
 * ## DEFAULT-DENY, AND THE TWO STATUSES THAT ARE NOT ONE FACT
 *
 * A capture answer carries the ORDER's status and, inside it, the CAPTURE's own. They are different
 * facts: PayPal returns a `COMPLETED` order whose capture reads `PENDING` when a payment is held
 * for review, and nothing has settled in that case. This is `TapChargeCapture`'s
 * acquirer-approval-versus-capture distinction arriving on a second provider — the one that had the
 * SaaS plan rail activating subscriptions on approvals from which no money had moved — so both are
 * required. Every other shape refuses: a string (what `srmklive` returns for a non-JSON error
 * body), `false`, `null`, an empty array (a 204), an error envelope, a non-string status, a missing
 * capture and an unreadable amount.
 *
 * ## WHAT IS DELIBERATELY NOT CHECKED
 *
 * THE CURRENCY. `processPayPal()` sends the store's `CURRENCY_NAME` SETTING as the order's
 * `currency_code`; a merchant who edits that setting while a shopper is at PayPal would have a
 * GENUINE capture refused by an equality on it. The `benefit` arm records the same reasoning for
 * the same field. The AMOUNT is what a tampered or mismatched capture would have to get wrong, and
 * the amount IS compared — through `OrderTotalReconciler::amountsMatch()`, this repository's own
 * comparator, so that `100.0` and `100.00` are the same amount and a formatting difference cannot
 * refuse a real payment.
 */
final class PayPalOrderCapture
{
    /** The one configured mode in which a capture may be taken. */
    public const SANDBOX = 'sandbox';

    /** The order status Orders v2 reports for an order whose capture it has completed. */
    public const COMPLETED = 'COMPLETED';

    /** PayPal's own issue code for a second capture of one order. */
    public const ALREADY_CAPTURED_ISSUE = 'ORDER_ALREADY_CAPTURED';

    // --------------------------------------------------------------------------------- the causes
    //
    //  FIXED CODES, NOT SENTENCES, AND NOT THE PROVIDER'S WORDS. `J63` — never put a provider's
    //  payload in a log: `srmklive` hands back PayPal's whole error body, which on this rail can
    //  carry the payer's name and e-mail. These strings are this platform's own vocabulary, they
    //  are what the arm logs as its `reason`, and they are what a test keys a refusal assertion on
    //  (`CLAUDE.md` §1: key on the REASON — a 302 from a gate and a 302 from a missing row are the
    //  same status and opposite facts).

    /** The store is not configured for sandbox, so the owner's ruling forbids the capture. */
    public const CAPTURE_DISABLED_OUTSIDE_SANDBOX = 'paypal_capture_is_disabled_outside_sandbox';

    /** The return carried no PayPal order id, so there is nothing to capture. */
    public const NO_ORDER_TO_CAPTURE = 'paypal_return_carried_no_order_id';

    /** The answer is not an array at all: a string, `false`, `null`. */
    public const RESPONSE_IS_NOT_READABLE = 'paypal_capture_response_is_not_readable';

    /** An array with no usable `status`: an empty 204 body, or a non-string status. */
    public const RESPONSE_CARRIES_NO_STATUS = 'paypal_capture_response_carries_no_status';

    /** A non-2xx envelope that is not already-captured. Whether money moved is unknown. */
    public const PROVIDER_REFUSED_THE_CAPTURE = 'paypal_refused_the_capture';

    /** This PayPal order was captured by an EARLIER return. The shopper has paid; find that order. */
    public const ORDER_ALREADY_CAPTURED = 'paypal_order_was_already_captured';

    /** The order came back in a state that is not COMPLETED. */
    public const ORDER_IS_NOT_COMPLETED = 'paypal_order_status_is_not_completed';

    /** The order is COMPLETED and the capture inside it is not — a payment held for review. */
    public const CAPTURE_IS_NOT_COMPLETED = 'paypal_capture_status_is_not_completed';

    /** No capture, or no readable amount on it, so there is nothing to reconcile. */
    public const CAPTURE_AMOUNT_NOT_FOUND = 'paypal_capture_amount_not_found';

    /** The captured amount is not the amount this order is for. */
    public const CAPTURED_AMOUNT_DOES_NOT_MATCH = 'paypal_captured_amount_does_not_match_the_order';

    /** The stored checkout carries no positive server-priced total to verify against. */
    public const NO_SERVER_TOTAL_TO_VERIFY = 'paypal_has_no_server_total_to_verify_against';

    /**
     * MAY A CAPTURE BE TAKEN FOR THIS CONFIGURED MODE? Only for `sandbox`.
     *
     * @param  mixed  $mode  the store's own `paypal_mode` setting, as `GetValueByName()` returns it
     */
    public static function modePermitsCapture($mode): bool
    {
        if (! is_string($mode)) {
            return false;
        }

        return strtolower(trim($mode)) === self::SANDBOX;
    }

    /**
     * The cause to refuse this mode with, or null when the mode permits the capture.
     *
     * Paired with {@see modePermitsCapture()} so a caller cannot refuse without a cause or capture
     * with one — the two are asserted together in both directions by `PayPalOrderCaptureTest`.
     *
     * @param  mixed  $mode
     */
    public static function refusalForMode($mode): ?string
    {
        return self::modePermitsCapture($mode) ? null : self::CAPTURE_DISABLED_OUTSIDE_SANDBOX;
    }

    /**
     * READ PAYPAL'S ANSWER TO A CAPTURE, AND SAY WHETHER THIS ORDER'S MONEY MOVED.
     *
     * The three outcomes are `PaymentVerificationResult`'s own and the distinction between the two
     * refusing ones is the one that class calls *"the whole point of the exercise"*: REJECTED is the
     * gateway saying the money did not move (or moved for an earlier order), UNVERIFIABLE is this
     * platform being unable to tell. Both refuse; they are different operational facts, and
     * `PlatformIntegrationFailureLog` breaks them out separately on the operator's screen.
     *
     * @param  mixed  $response  the decoded capture answer
     * @param  mixed  $expectedTotal  the SERVER-priced total this order is for
     */
    public static function interpret($response, $expectedTotal): PaymentVerificationResult
    {
        $expected = self::usableExpectedTotal($expectedTotal);

        if ($expected === null) {
            return PaymentVerificationResult::unverifiable(self::NO_SERVER_TOTAL_TO_VERIFY);
        }

        if (! is_array($response)) {
            return PaymentVerificationResult::unverifiable(
                self::RESPONSE_IS_NOT_READABLE,
                null,
                $expected
            );
        }

        /*
         * ALREADY CAPTURED IS ASKED FIRST, AND BEFORE THE GENERIC ERROR ARM, because it is the one
         * refusal that means the shopper HAS PAID. An operator reading
         * `paypal_refused_the_capture` goes looking for a failure; an operator reading
         * `paypal_order_was_already_captured` goes looking for the order the first return wrote.
         * Conflating them would send them the wrong way on the only case where money is at stake.
         */
        if (self::saysAlreadyCaptured($response)) {
            return PaymentVerificationResult::rejected(
                self::ORDER_ALREADY_CAPTURED,
                null,
                $expected
            );
        }

        /*
         * `srmklive`'s `doPayPalRequest()` wraps every non-2xx as `['error' => <body|message>]`
         * (its `throwOnError` is off by default) and DISCARDS the HTTP status, so a 422 and a 502
         * arrive identically. UNVERIFIABLE rather than REJECTED for exactly that reason: without
         * the status this platform cannot say whether the capture was refused or never answered.
         * Both refuse, so nothing is admitted either way.
         */
        if (array_key_exists('error', $response)) {
            return PaymentVerificationResult::unverifiable(
                self::PROVIDER_REFUSED_THE_CAPTURE,
                null,
                $expected
            );
        }

        $orderStatus = $response['status'] ?? null;

        if (! is_string($orderStatus) || trim($orderStatus) === '') {
            return PaymentVerificationResult::unverifiable(
                self::RESPONSE_CARRIES_NO_STATUS,
                null,
                $expected
            );
        }

        if (strtoupper(trim($orderStatus)) !== self::COMPLETED) {
            return PaymentVerificationResult::rejected(
                self::ORDER_IS_NOT_COMPLETED,
                null,
                $expected
            );
        }

        $capture = self::firstCapture($response);

        if ($capture === null) {
            return PaymentVerificationResult::unverifiable(
                self::CAPTURE_AMOUNT_NOT_FOUND,
                null,
                $expected
            );
        }

        /* THE CAPTURE'S OWN STATUS. A `COMPLETED` order can hold a `PENDING` capture — see the
           class docblock; the money has not settled in that case. */
        $captureStatus = $capture['status'] ?? null;

        if (! is_string($captureStatus) || strtoupper(trim($captureStatus)) !== self::COMPLETED) {
            return PaymentVerificationResult::rejected(
                self::CAPTURE_IS_NOT_COMPLETED,
                null,
                $expected
            );
        }

        $value = $capture['amount']['value'] ?? null;

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return PaymentVerificationResult::unverifiable(
                self::CAPTURE_AMOUNT_NOT_FOUND,
                null,
                $expected
            );
        }

        $captured = (string) $value;

        /*
         * FAIL-CLOSED ON AN UNREADABLE OR MISMATCHED AMOUNT, which is a STRICTER choice than
         * `verifyKhaltiCapture()` makes for its absent field — and it is affordable here for one
         * reason that will not survive the gate being widened: this path runs in SANDBOX ONLY, so
         * a refusal costs a test merchant a retry and never a real sale. Anybody authorised to run
         * this in production must re-take that decision rather than inherit it.
         */
        if (! OrderTotalReconciler::amountsMatch($captured, $expected)) {
            return PaymentVerificationResult::rejected(
                self::CAPTURED_AMOUNT_DOES_NOT_MATCH,
                $captured,
                $expected
            );
        }

        return PaymentVerificationResult::verified(
            'paypal_capture_completed_for_the_order_total',
            $captured,
            $expected
        );
    }

    /**
     * THE CAPTURE ID PAYPAL MINTED, which is what makes a refund rail possible later.
     *
     * The installed SDK's refund contract is `PaymentCaptures::refundCapturedPayment(string
     * $capture_id, …)` and `::refundCapturedPaymentInFull(string $capture_id, …)` — **both keyed on
     * a CAPTURE id**, which only the capture call mints. That is why `RefundDriverRegistry`'s cause
     * for `paypal` is about the capture and not about a missing table row.
     *
     * @param  mixed  $response
     */
    public static function captureIdOf($response): ?string
    {
        if (! is_array($response)) {
            return null;
        }

        $capture = self::firstCapture($response);
        $id = $capture['id'] ?? null;

        if (! is_string($id) && ! is_int($id)) {
            return null;
        }

        $id = trim((string) $id);

        return $id === '' ? null : $id;
    }

    /**
     * The first capture inside a capture answer, or null.
     *
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>|null
     */
    private static function firstCapture(array $response): ?array
    {
        $units = $response['purchase_units'] ?? null;

        if (! is_array($units)) {
            return null;
        }

        foreach ($units as $unit) {
            if (! is_array($unit)) {
                continue;
            }

            $captures = $unit['payments']['captures'] ?? null;

            if (! is_array($captures)) {
                continue;
            }

            foreach ($captures as $capture) {
                if (is_array($capture)) {
                    return $capture;
                }
            }
        }

        return null;
    }

    /**
     * Does this answer say the order was already captured?
     *
     * BOTH SHAPES. `srmklive` wraps a non-2xx as `['error' => <body>]`, and a caller holding the
     * raw body sees the same fields at the top level. Reading only one of the two would turn the
     * one refusal that means *"the shopper has paid"* into the generic one.
     *
     * @param  array<string, mixed>  $response
     */
    private static function saysAlreadyCaptured(array $response): bool
    {
        foreach ([$response, $response['error'] ?? null] as $body) {
            if (! is_array($body)) {
                continue;
            }

            $details = $body['details'] ?? null;

            if (! is_array($details)) {
                continue;
            }

            foreach ($details as $detail) {
                $issue = is_array($detail) ? ($detail['issue'] ?? null) : null;

                if (is_string($issue) && strtoupper(trim($issue)) === self::ALREADY_CAPTURED_ISSUE) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The server-priced total as a comparable string, or null when there is nothing to compare.
     *
     * Mirrors `GuardsGatewayReturn::serverPayableAmount()`'s rule — a non-positive or non-numeric
     * stored total is not a total — because a comparison against nothing would be satisfied by a
     * capture of nothing.
     *
     * @param  mixed  $expectedTotal
     */
    private static function usableExpectedTotal($expectedTotal): ?string
    {
        if ($expectedTotal === null || $expectedTotal === '' || ! is_numeric($expectedTotal)) {
            return null;
        }

        return ((float) $expectedTotal) > 0 ? (string) $expectedTotal : null;
    }
}
