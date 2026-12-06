<?php

namespace App\Services\Payments\Refunds;

use App\Services\GatewayReference;
use Illuminate\Support\Facades\Log;

/**
 * HOW STRIPE'S OWN CAPTURE IDENTIFIER REACHES THE ORDER — `P04-P6-05`, axis B.
 * =================================================================================================
 *
 * {@see RefundDriverRegistry} measured why this platform had no refund rail at all, and the finding
 * was NOT a missing SDK: *"A ∩ B = ∅ ... not one of the ten gateways whose refund contract is in
 * this repository records the provider's own capture identifier."* `RefundDriver` rule 1 is
 * absolute about why that mattered -- a refund names the capture in the PROVIDER's identifier, and
 * what the storefront rails record instead is `checkout:<nonce>`, this server's own uuid, which
 * names no payment at Stripe. A driver written without closing that gap would have had nothing to
 * pass as `payment_intent` or `charge`.
 *
 * THIS CLASS IS THE CLOSURE, AND IT NEEDED NO NEW CONVERSATION WITH STRIPE TO DO IT. Measured by
 * reading `PaymentService::processStripe()`: that method calls `\Stripe\Checkout\Session::create()`
 * and holds the created session in `$data` — so `cs_...`, **Stripe's own identifier**, is already
 * in this server's hands at INITIATION. It was being used for one thing (`$data->url`, the
 * redirect) and then dropped. Nothing is asked of the provider here and nothing is invented: a
 * value Stripe minted is kept instead of discarded.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THE SERVER SESSION AND NOT THE RETURN URL
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Stripe will substitute `{CHECKOUT_SESSION_ID}` into a `success_url`, and that is the spelling a
 * reader expects. It is refused here for the reason this codebase states about every other
 * identifier on a money path: a value that arrives in the shopper's redirect is CALLER-SUPPLIED.
 * `APP_KEY` is in this repository's git history and unrotated, so not even an encrypted id in a URL
 * is a control (`RefundDriver` rule 1 says so in those words), and the thing being decided here is
 * *which Stripe payment a later refund takes money back from*. A forged `cs_` in a return would
 * point one merchant's refund at another's capture.
 *
 * So the reference travels the way the checkout payload already travels — `processStripe()` itself
 * does `Session::put('request_data', ...)` and the return reads it back — and the value is written
 * by this server, read by this server, and never rendered.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THREE THINGS MUST AGREE BEFORE A REFERENCE IS BOUND TO AN ORDER, and each one is a real failure
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *  1. **THE CHECKOUT NONCE.** `PaymentService::process()` stamps `checkout_nonce` on every
 *     initiation and the return carries it in the stored state, which is what
 *     `GuardsGatewayReturn::claimGatewayReturn()` keys its replay claim on. A shopper who starts a
 *     Stripe checkout, abandons it, and then completes a DIFFERENT checkout in the same browser
 *     session would otherwise have the first checkout's `cs_` bound to the second order — a refund
 *     aimed at a payment that is not this order's. Both nonces present and unequal is a refusal.
 *
 *  2. **THE PAYMENT TYPE.** The abandoned-checkout shape above is worse when the second order is
 *     paid another way: a `cod` order carrying a Stripe capture reference would offer a gateway
 *     refund for cash the merchant is holding in a bag. Only an order whose own `payment_type` is
 *     Stripe may take one.
 *
 *  3. **THE STORE.** The reference is written store-scoped because {@see GatewayReference} is, and
 *     because the credential a refund will be made with is the capture's own store's. An order and
 *     a session from two different stores is a refusal, not a bind.
 *
 * SINGLE USE, WHATEVER THE VERDICT. The record describes exactly one checkout's return, so it is
 * forgotten once that return has been judged — including when it is refused. Leaving it would hand
 * a stale `cs_` to the NEXT order written in the same session, which is failure 1 with the
 * sequence reversed.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * `capture_state` STAYS `unknown`, DELIBERATELY
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * There is no Stripe capture verifier in this platform — measured: `PaymentVerificationService`
 * has no `stripe` arm and `CaptureVerifierRegistry` holds only Paytm — so at the moment this row is
 * written NOBODY HAS ASKED STRIPE WHETHER THE MONEY ARRIVED. Writing `confirmed` would be the
 * fabrication `I6` forbids in its own sentence. `GatewayReference::UNKNOWN` is the true state, and
 * {@see StripeRefundDriver} asks the provider itself before it refunds anything — which is where
 * the question belongs, because the answer there is contemporaneous with the refund.
 *
 * NOTHING HERE MAY BREAK A PAID ORDER. Every method is total: a failure is logged and answered
 * `false`. The order on the other side of this call has been paid for, and a refund reference that
 * could not be written is a refund that refuses later for want of evidence — the honest
 * degradation this rail is built on, and a far smaller harm than losing the order.
 */
class StripeCaptureHandoff
{
    /**
     * `orders.payment_type` for this rail, exactly as `PaymentService::process()`'s `case` label
     * spells it and therefore as the column stores it.
     */
    public const GATEWAY = 'stripe';

    /** Where the initiation leaves the reference for the return leg to find. */
    public const SESSION_KEY = 'ss_stripe_capture_reference';

    /**
     * Keep the Checkout Session Stripe just minted, for the return leg of this one checkout.
     *
     * Called from `PaymentService::processStripe()` with `$data->id`. It writes no database row:
     * at initiation there is no order to bind to, and a row written here would sit unbound in
     * `GatewayReference::unreconciled()` — the merchant's "a capture produced no order" queue —
     * for every shopper who opens Stripe and changes their mind.
     */
    public function remember(?string $sessionId, $storeId, ?string $checkoutNonce): bool
    {
        $reference = trim((string) $sessionId);

        if ($reference === '' || ! is_numeric($storeId) || (int) $storeId <= 0) {
            return false;
        }

        session()->put(self::SESSION_KEY, [
            'reference' => $reference,
            'store_id' => (int) $storeId,
            'checkout_nonce' => $checkoutNonce === null ? null : (string) $checkoutNonce,
            'remembered_at' => now()->toIso8601String(),
        ]);

        return true;
    }

    /**
     * Bind the remembered reference to the order this return has just written.
     *
     * @param  mixed        $order          the saved order; needs `id`, `store_id`, `payment_type`
     * @param  string|null  $checkoutNonce  the nonce of the state this return was served from
     * @return bool  true when a reference was recorded against the order
     */
    public function bindToOrder($order, ?string $checkoutNonce = null): bool
    {
        $record = session()->get(self::SESSION_KEY);

        /* SINGLE USE. Read and forgotten in one breath, before any verdict, so no path can leave
           it behind for the next order in this session. */
        session()->forget(self::SESSION_KEY);

        if (! is_array($record)) {
            return false;
        }

        $reference = trim((string) ($record['reference'] ?? ''));

        if ($reference === '' || empty($order) || empty($order->id)) {
            return false;
        }

        $refusal = $this->disagreement($record, $order, $checkoutNonce);

        if ($refusal !== null) {
            /*
             * `warning`, WITH THE CAUSE AND WITHOUT THE REFERENCE. The reference is a provider
             * identifier that a refund acts on; it does not belong in a log line. The CAUSE is what
             * an operator needs, and each of the three means something different happened.
             */
            Log::warning('Stripe capture reference not bound: it does not belong to this order', [
                'order_id' => $order->id,
                'store_id' => $order->store_id ?? null,
                'payment_type' => $order->payment_type ?? null,
                'disagreement' => $refusal,
                'reason' => 'P04-P6-05 / RefundDriver rule 1. A capture reference bound to the '
                    . 'wrong order would aim a later refund at a payment that is not this '
                    . 'order\'s. Refusing leaves the order with no gateway refund rail, which is '
                    . 'the honest degradation; binding it would move money to the wrong place.',
            ]);

            return false;
        }

        $recorded = GatewayReference::recordBoundCapture(
            $order->store_id,
            self::GATEWAY,
            $reference,
            $order->id,
            /* EVIDENCE, NOT AUTHORITY. The driver asks Stripe for the capture's own amount and
               currency before it refunds; this column records what the platform believed was
               charged, so a disagreement is visible in the row rather than only in a log. */
            isset($order->final_price) ? (string) $order->final_price : null,
            /* See the class note: nothing has verified this capture with Stripe. */
            GatewayReference::UNKNOWN
        );

        if (! $recorded) {
            Log::warning('Stripe capture reference was not recorded against the order', [
                'order_id' => $order->id,
                'store_id' => $order->store_id ?? null,
                'reason' => 'P04-P6-05. Either the order_gateway_references table is absent (the '
                    . 'state of production by owner decision) or the reference was already '
                    . 'recorded. A gateway refund on this order will refuse for want of a capture '
                    . 'reference rather than guess one.',
            ]);
        }

        return $recorded;
    }

    /** The provider's capture reference for this order, or null. */
    public function referenceFor($order): ?string
    {
        if (empty($order) || empty($order->id) || empty($order->store_id)) {
            return null;
        }

        return GatewayReference::referenceFor($order->store_id, self::GATEWAY, $order->id);
    }

    /**
     * WHICH of the three agreements failed, or null when none did.
     *
     * A named cause rather than a boolean, for the reason this repository keeps re-finding: a
     * refusal nobody can read is the trap, and "another checkout" and "another store" send a
     * reader to different places.
     *
     * @param  array<string, mixed>  $record
     */
    private function disagreement(array $record, $order, ?string $checkoutNonce): ?string
    {
        $recordNonce = $record['checkout_nonce'] ?? null;

        if (is_string($recordNonce) && trim($recordNonce) !== ''
            && is_string($checkoutNonce) && trim($checkoutNonce) !== ''
            && trim($recordNonce) !== trim($checkoutNonce)
        ) {
            return 'the reference was minted for another checkout';
        }

        if (strtolower(trim((string) ($order->payment_type ?? ''))) !== self::GATEWAY) {
            return 'the order was not paid through this gateway';
        }

        if ((int) ($record['store_id'] ?? 0) !== (int) ($order->store_id ?? 0)) {
            return 'the reference was minted for another store';
        }

        return null;
    }
}
