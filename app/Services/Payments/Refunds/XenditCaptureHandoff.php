<?php

namespace App\Services\Payments\Refunds;

/**
 * HOW XENDIT'S OWN INVOICE IDENTIFIER REACHES THE ORDER — `P04-P6-05`, axis B, the FOURTH rail.
 * =================================================================================================
 *
 * THE MECHANISM IS {@see CaptureHandoff}'S. This file is the Xendit-specific half: the two values,
 * and the measurement that says Xendit can have a rail at all.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE MEASUREMENT — SHAPE THREE AGAIN, AND THEN A DEFECT THE FIRST THREE RAILS DID NOT HAVE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Stripe's identifier had to be KEPT, Braintree's had to be caught on the OTHER LEG, and Mollie's
 * was persisted at initiation and read by nobody on the storefront return. XENDIT IS MOLLIE'S
 * SHAPE: `PaymentService::processXendit()` has always ended `Session()->put('invoice', $invoice)`,
 * and `$invoice['id']` is Xendit's own invoice identifier, minted in a server-to-server
 * `Invoice::create()` before the shopper leaves. The storefront return reads that key nowhere; the
 * only reader in the application is `XenditPaymentController::planGetXenditStatus()`, the PLAN
 * purchase path.
 *
 * SO `RefundDriverRegistry`'s *"no provider capture reference is recorded"* read true for Xendit
 * for the same third reason it did for Mollie — an identifier written on one path and unread on the
 * other. `RefundDriverRegistry::REFERENCE_REACHABLE_BUT_UNRECORDED` carries that measurement.
 *
 * **AND THEN THE SHARED KEY TURNED OUT TO BE A LIVE DEFECT, WHICH MOLLIE'S WAS NOT** (`GAP-449`,
 * 2026-12-06). Mollie's docblock records that it CHECKED the converse of the shared key —
 * presenting a storefront-written `tr_…` to the plan return — and found it refused, because
 * `MolliePaymentController` consumes a server-owned purchase intent. **Xendit's plan return did
 * not.** It read the plan from `$request['plan']`, a plain query parameter of the URL the buyer
 * lands on, and activated it on the single test `$getInvoice['status'] == 'PAID'` — a property of
 * the INVOICE, which names no plan. So a merchant who bought anything at all through Xendit on any
 * storefront held a PAID invoice in the one key that return reads, and could activate any plan
 * without buying a plan; and even within the plan path, paying for the cheapest plan and editing
 * one query parameter on the way back activated the dearest (`F229` substitution). Both halves are
 * closed — the intent is created at initiation and consumed on the return — and the full
 * measurement is in the `GAP-449` row and in `XenditPaymentController::PaywithXendit()`.
 *
 * **THE LESSON FOR THIS FILE IS A METHOD ONE:** Mollie's note did the right thing by checking the
 * converse of a shared session key, and a reader could easily have carried its ANSWER across to
 * the next rail that shares a key. The answer did not carry; only the question did.
 *
 * THE OLD KEY IS LEFT EXACTLY WHERE IT IS, AND NOT REUSED. {@see SESSION_KEY} is this rail's own,
 * written beside it by `remember()`. The reasons are Mollie's, and the first is sharper here:
 *
 *   - **`invoice` IS SHARED BY TWO FEATURES AND NOTHING FORGETS IT.** The storefront initiation and
 *     the plan initiation write the same entry and no path `forget()`s it — `GAP-440` measured that
 *     and called it *"the longest-lived of the three"*. The single-use `forget()` in
 *     {@see CaptureHandoff::bindToOrder()} would therefore delete a value the plan path expects to
 *     find, so a merchant's plan purchase would refuse because they had looked at a storefront
 *     checkout. A refund rail must not break a plan activation.
 *   - The handoff record carries three things the bare array does not — the store, the checkout
 *     nonce and the moment — which are {@see CaptureHandoff}'s three agreements.
 *   - The key's name says nothing about Xendit, so a third feature could reasonably claim it.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT XENDIT'S REFUND CONTRACT LOOKS LIKE, AND THE ONE THING THAT MAKES IT UNLIKE THE OTHER THREE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Measured from the INSTALLED client (`xendit/xendit-php` v6, `vendor/xendit/xendit-php/lib/`), not
 * from memory:
 *
 *  1. `Xendit\Refund\CreateRefund` declares `payment_request_id`, `invoice_id`, `reference_id`,
 *     `amount`, `currency`, `reason` and `metadata`. **`invoice_id` is the field this rail uses**,
 *     and the invoice id is exactly what the handoff records.
 *  2. `Xendit\Refund\RefundApi::createRefund($idempotency_key, $for_user_id, $create_refund)` takes
 *     an idempotency key as its FIRST parameter, so `RefundDriver` rule 2 is met by the provider
 *     itself rather than simulated here.
 *  3. **`Xendit\Refund\Refund` — the model `createRefund()` and `getRefund()` both return —
 *     DECLARES NO `status` PROPERTY.** `Xendit\Refund\RefundCallbackData`, the WEBHOOK model, does.
 *     `ObjectSerializer::deserialize()` iterates `openAPITypes()` and sets only declared
 *     properties, so a `status` in the HTTP body is discarded before this platform can see it.
 *     `routes/` has no Xendit refund webhook. **So a Xendit refund accepted here can never be
 *     SETTLED by this platform** — see {@see XenditRefundDriver}, which says so in one place and
 *     is the only rail of the four that cannot reach `RefundOutcome::SETTLED` at all. That is `I6`
 *     working as written (*"Never label an approved request as refunded before genuine settlement
 *     evidence exists"*), not a defect in the rail, and it is a stated dependency: a refund webhook
 *     route and the callback model would turn it into a settlement.
 *
 * THE GATEWAY SPELLING IS A TRAP HERE, AS IT WAS FOR BRAINTREE AND NOT FOR MOLLIE.
 * `PaymentService::process()`'s own `case` label is `Xendit` with a CAPITAL, and
 * `PaymentController::getValidPaymentTypes()` lists it that way, so that is what reaches
 * `orders.payment_type`. {@see gateway()} answers the LOWER-CASE spelling because
 * {@see CaptureHandoff::disagreement()} lower-cases the column before comparing and
 * {@see RefundDriverRegistry::for()} normalises its keys the same way.
 * `XenditGatewayRefundTest` asserts both halves against the real list rather than trusting this
 * sentence.
 */
class XenditCaptureHandoff extends CaptureHandoff
{
    /**
     * `orders.payment_type` stores `Xendit` with a capital; this is the normalised form every
     * comparison in the rail uses. See the class note.
     */
    public const GATEWAY = 'xendit';

    /**
     * Its own key, and NOT the pre-existing `invoice`. See the class note: that one is shared by
     * the storefront and plan initiations, nothing forgets it, and this one is forgotten on every
     * return whatever the verdict.
     */
    public const SESSION_KEY = 'ss_xendit_capture_reference';

    public function gateway(): string
    {
        return self::GATEWAY;
    }

    protected function sessionKey(): string
    {
        return self::SESSION_KEY;
    }
}
