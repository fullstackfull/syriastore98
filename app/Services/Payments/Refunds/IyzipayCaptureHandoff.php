<?php

namespace App\Services\Payments\Refunds;

/**
 * IYZICO'S CAPTURE REFERENCE — the SEVENTH rail, and the only one whose remembered reference is not
 * a capture at all but the HANDLE THAT RESOLVES ONE.
 * =================================================================================================
 *
 * {@see CaptureHandoff} holds the mechanism and the three agreements. This subclass supplies the two
 * values that differ per gateway, and records the shape that makes iyzico unlike the six before it.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE REFERENCE IS A CHECKOUT-FORM TOKEN, NOT A PAYMENT ID — AND THAT IS WHY THE DRIVER HAS A HOP
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `PaymentService::processIyziPay()` ends at
 * `\Iyzipay\Model\CheckoutFormInitialize::create($request, $options)`, whose resource carries
 * `getToken()` (measured in `vendor/iyzico/iyzipay-php/src/Iyzipay/Model/CheckoutFormInitializeResource.php`).
 * That token was in this server's hands at initiation and dropped: the handler reads only
 * `getpaymentPageUrl()`. It is the shape `RefundDriverRegistry::REFERENCE_REACHABLE_BUT_UNRECORDED`
 * describes, with one difference that matters to the driver and to nothing else —
 *
 *   - Stripe's `cs_…`, Braintree's transaction id, Mollie's `tr_…`, Xendit's invoice id,
 *     AuthorizeNet's `transId` and midtrans's minted order id are each a reference the PROVIDER'S
 *     REFUND ENDPOINT ITSELF ACCEPTS.
 *   - iyzico's refund endpoint does not accept a token. `\Iyzipay\Request\CreateRefundRequest` takes
 *     a `paymentTransactionId`, which exists only inside the payment — so the token is the handle
 *     this platform can keep, and {@see IyzipayRefundDriver} spends one call
 *     (`\Iyzipay\Model\CheckoutForm::retrieve`) turning it into the transaction the refund names.
 *
 * KEEPING THE TOKEN RATHER THAN THE TRANSACTION ID IS THE CORRECT CHOICE AND NOT A CONVENIENCE.
 * The transaction id does not exist until the shopper has paid, so remembering it at initiation is
 * impossible; catching it on the RETURN leg would mean making a provider call inside
 * `PaymentController::getProductStatus()`, where a provider timeout would break a PAID order's
 * write. The token costs nothing at initiation and the hop happens at refund time, where a failure
 * is a refund that refuses with a reason rather than an order that is lost.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE TOKEN IS NOT A CREDENTIAL, WHICH IS WHY IT MAY BE STORED
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * It identifies one checkout form; retrieving that form needs the merchant's own `apiKey` and
 * `secretKey`, which this table never holds. So the posture is Stripe's `cs_…` exactly: an
 * identifier that is useless without the account's credentials, kept in
 * `order_gateway_references.reference` (191 characters, measured against the migration) and never
 * rendered.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE GATEWAY SPELLING, AND THE ONE TRAP IN THIS HANDLER
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `PaymentService::process()`'s own `case` label is `'iyzipay'`, all lower-case, so that is what
 * reaches `orders.payment_type`; `IyzipayGatewayRefundTest` asserts the column's spelling against
 * the real dispatcher rather than trusting this sentence.
 *
 * **THE TRAP IS THAT `processIyziPay()` REASSIGNS `$request`.** Half-way through, the incoming HTTP
 * request is replaced by `new \Iyzipay\Request\CreateCheckoutFormInitializeRequest()`, so a
 * `remember()` call placed after the provider call — which is where the other six rails put theirs,
 * because the provider's value only exists there — can no longer read the checkout nonce from the
 * shopper's request. The nonce is therefore captured into a local BEFORE the reassignment and that
 * local is what is handed here. Without it {@see CaptureHandoff}'s first agreement would silently
 * degrade to "no nonce present", which does not refuse — it merely stops protecting against the
 * abandoned-checkout case, and nothing would have said so. `IyzipayGatewayRefundTest` asserts the
 * ordering over comment-stripped source.
 */
class IyzipayCaptureHandoff extends CaptureHandoff
{
    /**
     * `orders.payment_type` for this rail — lower-case, which is the `case` label
     * `PaymentService::process()` already uses, so no normalisation is lost between the column and
     * the registry key.
     */
    public const GATEWAY = 'iyzipay';

    /**
     * Where the checkout-form token waits for the bind on the storefront return.
     *
     * ITS OWN KEY. Sharing one with another rail would hand an iyzico token to that rail's return —
     * failure 2 of {@see CaptureHandoff}'s three agreements — and the plan-purchase iyzipay path
     * (`IyziPayController`) writes no such session value, so there is nothing pre-existing to reuse
     * here as Xendit's `invoice` key was.
     */
    public const SESSION_KEY = 'ss_iyzipay_capture_reference';

    public function gateway(): string
    {
        return self::GATEWAY;
    }

    protected function sessionKey(): string
    {
        return self::SESSION_KEY;
    }
}
