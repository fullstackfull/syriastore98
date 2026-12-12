<?php

namespace App\Services\Payments\Refunds;

/**
 * MIDTRANS'S CAPTURE REFERENCE — the SIXTH rail, and the only one whose reference is a value THIS
 * SERVER MINTS rather than one any provider ever hands back.
 * =================================================================================================
 *
 * {@see CaptureHandoff} holds the mechanism and the three agreements. This subclass supplies the two
 * values that differ per gateway, and records the shape that makes midtrans unlike the five before
 * it.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE FOURTH SHAPE OF AXIS B — "NOTHING HAS TO BE CAUGHT FROM THE PROVIDER AT ALL"
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `RefundDriverRegistry::REFERENCE_REACHABLE_BUT_UNRECORDED` recorded the measurement before this
 * rail existed, and it is a genuinely different shape from the other five:
 *
 *   - Stripe's `cs_…` had to be KEPT (it was used for the redirect and dropped).
 *   - Braintree's transaction id had to be CAUGHT on the RETURN leg.
 *   - Mollie's and Xendit's identifiers were PERSISTED at initiation and read by nobody on the
 *     storefront return.
 *   - AuthorizeNet's transaction id was interpolated into a verification message string.
 *
 * Midtrans needs none of that. `Midtrans\Transaction::refund($id, $params)` documents its `$id` as
 * *"Order ID or transaction ID"* (measured in `vendor/midtrans/midtrans-php/Midtrans/Transaction.php`),
 * so the usable reference is the `$orderID` `PaymentService::processMidtrans()` ALREADY MINTS
 * (`$request->customer_id . date('YmdHis')`) and sends Midtrans at initiation as
 * `transaction_details.order_id`. There is no provider value to catch and no provider hop to make:
 * the reference only has to be REMEMBERED so the return leg can bind it. If a future SDK requires
 * Midtrans's own `transaction_id` instead, midtrans becomes an ordinary two-leg question again and
 * this note is where that is recorded.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE REFERENCE IS PARTLY CALLER-DERIVED, AND THAT IS WHY THE THREE AGREEMENTS MATTER HERE TOO
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `$orderID` is built from `$request->customer_id`, so it is not a value only the server could have
 * produced — which is exactly the case {@see CaptureHandoff}'s nonce, payment-type and store
 * agreements exist for. A forged order id can only ever be bound to the forger's OWN order (the
 * store agreement), and a refund of that capture is then made with THAT store's own midtrans
 * `server_key` (resolved from `order_gateway_references` by {@see MidtransRefundDriver}), against
 * an order id that must exist at that merchant's own midtrans account. So the reference being
 * caller-influenced moves no money to the wrong place; the agreements are what keep it bound to the
 * right order, and the per-store credential is what keeps it on the right account.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE GATEWAY SPELLING IS NOT A TRAP HERE, UNLIKE BRAINTREE AND XENDIT — ASSERTED ANYWAY
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `PaymentService::process()`'s own `case` label is `'midtrans'`, all lower-case, so that is what
 * reaches `orders.payment_type` and there is no capitalisation to normalise away. {@see gateway()}
 * answers the same lower-case string regardless, because {@see CaptureHandoff::disagreement()}
 * lower-cases the column before comparing and {@see RefundDriverRegistry::for()} normalises its
 * keys — the control that makes a `case` label's spelling unable to hide a rail. `MidtransGatewayRefundTest`
 * asserts the column's spelling against the real dispatcher rather than trusting this sentence.
 */
class MidtransCaptureHandoff extends CaptureHandoff
{
    /**
     * `orders.payment_type` for this rail — lower-case, which is the `case` label
     * `PaymentService::process()` already uses, so no normalisation is lost between the column and
     * the registry key.
     */
    public const GATEWAY = 'midtrans';

    /**
     * Where the minted order id waits for the bind on the storefront return.
     *
     * ITS OWN KEY. Sharing one with another rail would hand a midtrans order id to that rail's
     * return — failure 2 of {@see CaptureHandoff}'s three agreements — and the plan-purchase midtrans
     * path (`MidtransController`) writes no such session value, so there is nothing pre-existing to
     * reuse here as Xendit's `invoice` key was.
     */
    public const SESSION_KEY = 'ss_midtrans_capture_reference';

    public function gateway(): string
    {
        return self::GATEWAY;
    }

    protected function sessionKey(): string
    {
        return self::SESSION_KEY;
    }
}
