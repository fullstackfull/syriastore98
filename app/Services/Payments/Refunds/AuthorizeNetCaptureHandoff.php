<?php

namespace App\Services\Payments\Refunds;

/**
 * AUTHORIZE.NET'S CAPTURE REFERENCE — the FIFTH rail, and the only one whose two legs are ONE
 * REQUEST.
 * =================================================================================================
 *
 * {@see CaptureHandoff} holds the mechanism and the three agreements. This subclass supplies the
 * two values that differ per gateway, and records why the shape of this rail is unlike the other
 * four.
 *
 * WHAT WAS MEASURED, AND WHY IT WAS THE CHEAPEST OF THE FIVE TO FIND.
 * `RefundDriverRegistry::REFERENCE_REACHABLE_BUT_UNRECORDED` recorded it before the rail existed:
 * `AuthorizeNetPaymnetController::getOrderPaymentStatus()` holds `$tresponse->getTransId()` —
 * Authorize.Net's own identifier for money it has just taken — and interpolates it into a
 * verification MESSAGE STRING. The strongest capture reference any gateway on this platform
 * produces was being discarded into prose, three statements above the `$order->save()` that could
 * have bound it.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * BOTH LEGS ARE ONE REQUEST HERE, AND THE SESSION HOP IS USED ANYWAY — ON PURPOSE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Stripe, Braintree, Mollie and Xendit all mint their identifier on an INITIATION leg and bind it
 * on a RETURN leg, which is what the session record is for. Authorize.Net is not a redirect
 * gateway: this handler receives the card, BUILDS the `authCaptureTransaction` itself, and writes
 * the order in the same method. `$tresponse` and `$order` are in scope together. So
 * {@see CaptureHandoff::remember()} and {@see CaptureHandoff::bindToOrder()} are called two
 * statements apart, and the session record exists for microseconds.
 *
 * **THAT IS NOT CEREMONY, AND TWO OF THE THREE AGREEMENTS ARE STILL LIVE CHECKS.** The checkout
 * nonce agreement is trivially satisfied (one request, one nonce) — but:
 *
 *   - **THE PAYMENT-TYPE AGREEMENT IS NOT.** `$order->payment_type` is written from
 *     `$requests_data['payment_type']`, the stored checkout state's own value, while the handler
 *     was reached because `storedCheckoutState($request, 'authorizenet')` found a state stamped
 *     with this rail's `checkout_gateway`. Those are two DIFFERENT fields of that array, and
 *     `GuardsGatewayReturn::stateBelongsToAnotherRail()` compares only the second. An order whose
 *     own `payment_type` is not this gateway must not carry this gateway's capture reference, or a
 *     later refund would offer a card refund for money the merchant is holding another way.
 *   - **THE STORE AGREEMENT IS NOT EITHER.** The credential a refund is made with is the capture's
 *     own store's, so a reference recorded against the wrong store is a refund drawn from the
 *     wrong tenant's Authorize.Net account.
 *
 * And the alternative — calling `GatewayReference::recordBoundCapture()` straight from the
 * controller — would be a SECOND writer of the one table this rail's safety rests on, which is the
 * duplicated-logic hazard CLAUDE.md §3 records in those words. One writer, five rails.
 *
 * It is therefore NOT a case for `CaptureHandoffCoverageTest::EXEMPT_FROM_A_HANDOFF`: that
 * exemption is for a rail whose reference is recorded by
 * `GuardsGatewayReturn::gatewayTransactionIdentity()` instead, and nothing in this handler reaches
 * that producer. The exemption list stays empty, asserted.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE GATEWAY LABEL IS LOWER-CASE AND `orders.payment_type` IS NOT
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `PaymentService::process()`'s own `case` label is `'AuthorizeNet'`, so that capitalisation is what
 * reaches the column, while `order_gateway_references.gateway` and `RefundDriverRegistry::DRIVERS`
 * are keyed lower-case. {@see CaptureHandoff::disagreement()} lower-cases the order's column before
 * comparing and `RefundDriverRegistry::for()` normalises its key, so the two spellings meet —
 * and the handler's own `storedCheckoutState($request, 'authorizenet')` already uses the
 * lower-case one, which is why `GATEWAY` matches it exactly.
 */
class AuthorizeNetCaptureHandoff extends CaptureHandoff
{
    /**
     * `orders.payment_type` for this rail, lower-cased — and the same string the controller
     * already passes to every `GuardsGatewayReturn` call in this handler.
     */
    public const GATEWAY = 'authorizenet';

    /**
     * Where the capture reference waits for the bind, two statements later.
     *
     * ITS OWN KEY ALL THE SAME. Sharing a key with another rail would hand an Authorize.Net
     * transaction id to a Mollie return — failure 2 of {@see CaptureHandoff}'s three — and the fact
     * that this rail's record is short-lived makes that no safer, because a request that throws
     * between the two statements leaves the record behind for whatever reads this key next.
     */
    public const SESSION_KEY = 'ss_authorizenet_capture_reference';

    public function gateway(): string
    {
        return self::GATEWAY;
    }

    protected function sessionKey(): string
    {
        return self::SESSION_KEY;
    }
}
