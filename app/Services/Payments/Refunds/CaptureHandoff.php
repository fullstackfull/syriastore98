<?php

namespace App\Services\Payments\Refunds;

use App\Services\GatewayReference;
use Illuminate\Support\Facades\Log;

/**
 * HOW A PROVIDER'S OWN CAPTURE IDENTIFIER REACHES THE ORDER — the mechanism, once, for every
 * gateway that has one (`P04-P6-05`, axis B).
 * =================================================================================================
 *
 * THIS CLASS EXISTS BECAUSE THE SECOND RAIL ARRIVED. {@see StripeCaptureHandoff} was the first and
 * carried the whole mechanism; {@see BraintreeCaptureHandoff} needs the same mechanism and differs
 * in exactly two values — which gateway label the reference is stored under, and which session key
 * the initiation leg leaves it in. Copying 140 lines for those two values is the hazard this
 * repository keeps re-finding in its own instructions: *"a second copy of a brace walk is the same
 * hazard as a second copy of a figure, and the second copy was wrong AND passing"*. The three
 * agreements below are the thing that stands between a refund and **another order's payment**, so
 * there is one implementation of them and the subclasses supply only the two values.
 *
 * WHAT A SUBCLASS MUST SUPPLY, AND NOTHING ELSE:
 *
 *   {@see gateway()}      `orders.payment_type` for this rail, LOWER-CASE, which is also the
 *                         `order_gateway_references.gateway` label the reference is stored under
 *                         and the key {@see RefundDriverRegistry} registers the driver under.
 *                         Lower-case because `PaymentService::process()` spells seven of its own
 *                         `case` labels with a capital (`Braintree` among them) and
 *                         {@see disagreement()} lower-cases the order's column before comparing.
 *   {@see sessionKey()}   where the initiation leg leaves the reference for the return leg. One key
 *                         per gateway: two rails sharing a key would hand a Stripe `cs_` to a
 *                         Braintree return, which is failure 2 below with the gateways swapped.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THE SERVER SESSION AND NOT THE RETURN URL — the rule for every gateway, not just the first
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * A value that arrives in the shopper's redirect is CALLER-SUPPLIED. `APP_KEY` is in this
 * repository's git history and unrotated, so not even an encrypted id in a URL is a control
 * (`RefundDriver` rule 1 says so in those words), and the thing being decided here is *which
 * payment at the provider a later refund takes money back from*. A forged reference in a return
 * would point one merchant's refund at another's capture. So the reference travels the way the
 * checkout payload already travels — this server writes it, this server reads it, and it is never
 * rendered.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THREE THINGS MUST AGREE BEFORE A REFERENCE IS BOUND TO AN ORDER, and each one is a real failure
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *  1. **THE CHECKOUT NONCE.** `PaymentService::process()` stamps `checkout_nonce` on every
 *     initiation and the return carries it in the stored state, which is what
 *     `GuardsGatewayReturn::claimGatewayReturn()` keys its replay claim on. A shopper who starts a
 *     checkout, abandons it, and then completes a DIFFERENT one in the same browser session would
 *     otherwise have the first checkout's reference bound to the second order — a refund aimed at
 *     a payment that is not this order's. Both nonces present and unequal is a refusal.
 *
 *  2. **THE PAYMENT TYPE.** The abandoned-checkout shape above is worse when the second order is
 *     paid another way: a `cod` order carrying a gateway capture reference would offer a gateway
 *     refund for cash the merchant is holding in a bag. Only an order whose own `payment_type` is
 *     this gateway may take one.
 *
 *  3. **THE STORE.** The reference is written store-scoped because {@see GatewayReference} is, and
 *     because the credential a refund will be made with is the capture's own store's. An order and
 *     a session from two different stores is a refusal, not a bind.
 *
 * SINGLE USE, WHATEVER THE VERDICT. The record describes exactly one checkout's return, so it is
 * forgotten once that return has been judged — including when it is refused. Leaving it would hand
 * a stale reference to the NEXT order written in the same session, which is failure 1 with the
 * sequence reversed.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * `capture_state` STAYS `unknown`, DELIBERATELY
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * At the moment this row is written NOBODY HAS ASKED THE PROVIDER WHETHER THE MONEY ARRIVED —
 * `CaptureVerifierRegistry` holds only Paytm. Writing `confirmed` would be the fabrication `I6`
 * forbids in its own sentence. `GatewayReference::UNKNOWN` is the true state, and each driver asks
 * its own provider before it refunds anything, which is where the question belongs because the
 * answer there is contemporaneous with the refund.
 *
 * NOTHING HERE MAY BREAK A PAID ORDER. Every method is total: a failure is logged and answered
 * `false`. The order on the other side of this call has been paid for, and a refund reference that
 * could not be written is a refund that refuses later for want of evidence — the honest
 * degradation this rail is built on, and a far smaller harm than losing the order.
 */
abstract class CaptureHandoff
{
    /**
     * `orders.payment_type` for this rail, lower-cased. See the class note.
     */
    abstract public function gateway(): string;

    /** Where the initiation leg leaves the reference for the return leg to find. */
    abstract protected function sessionKey(): string;

    /**
     * Keep the identifier the provider has just minted, for the return leg of this one checkout.
     *
     * It writes no database row: at initiation there is usually no order to bind to, and a row
     * written here would sit unbound in `GatewayReference::unreconciled()` — the merchant's "a
     * capture produced no order" queue — for every shopper who opens the provider's page and
     * changes their mind.
     */
    public function remember(?string $providerReference, $storeId, ?string $checkoutNonce): bool
    {
        $reference = trim((string) $providerReference);

        if ($reference === '' || ! is_numeric($storeId) || (int) $storeId <= 0) {
            return false;
        }

        session()->put($this->sessionKey(), [
            'reference' => $reference,
            'store_id' => (int) $storeId,
            'checkout_nonce' => $checkoutNonce === null ? null : (string) $checkoutNonce,
            'remembered_at' => now()->toIso8601String(),
        ]);

        return true;
    }

    /**
     * Bind the remembered reference to the order the return has just written.
     *
     * @param  mixed  $order  needs `id`, `store_id`, `payment_type` and (as evidence only)
     *                        `final_price`
     */
    public function bindToOrder($order, ?string $checkoutNonce = null): bool
    {
        $record = session()->get($this->sessionKey());

        /* SINGLE USE, WHATEVER THE VERDICT -- see the class note. Forgotten before the record is
           judged, so no early return can leave it behind for the next order in this session. */
        session()->forget($this->sessionKey());

        if (! is_array($record)) {
            return false;
        }

        $reference = trim((string) ($record['reference'] ?? ''));

        if ($reference === '' || empty($order) || empty($order->id)) {
            return false;
        }

        $refusal = $this->disagreement($record, $order, $checkoutNonce);

        if ($refusal !== null) {
            Log::warning('Gateway capture reference not bound: it does not belong to this order', [
                'gateway' => $this->gateway(),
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
            $this->gateway(),
            $reference,
            $order->id,
            /* EVIDENCE, NOT AUTHORITY. The driver asks the provider for the capture's own amount
               and currency before it refunds; this column records what the platform believed was
               charged, so a disagreement is visible in the row rather than only in a log. */
            isset($order->final_price) ? (string) $order->final_price : null,
            /* See the class note: nothing has verified this capture with the provider. */
            GatewayReference::UNKNOWN
        );

        if (! $recorded) {
            Log::warning('Gateway capture reference was not recorded against the order', [
                'gateway' => $this->gateway(),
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

        return GatewayReference::referenceFor($order->store_id, $this->gateway(), $order->id);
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

        if (strtolower(trim((string) ($order->payment_type ?? ''))) !== $this->gateway()) {
            return 'the order was not paid through this gateway';
        }

        if ((int) ($record['store_id'] ?? 0) !== (int) ($order->store_id ?? 0)) {
            return 'the reference was minted for another store';
        }

        return null;
    }
}
