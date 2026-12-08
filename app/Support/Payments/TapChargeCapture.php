<?php

namespace App\Support\Payments;

/**
 * THE ONE CAPTURE PREDICATE FOR EVERY TAP-BACKED RAIL — owner decision `J4`.
 * =================================================================================================
 *
 * THE OWNER'S WORDS, verbatim, because they are the authority for this file's existence:
 *
 *   > *"Adopt the provider's documented captured-payment state as the shared capture predicate. Use
 *   > CAPTURED where confirmed by the provider contract and regression evidence. Preserve legitimate
 *   > payments."*
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT WAS THERE BEFORE: TWO PREDICATES, ONE PROVIDER OBJECT
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * **THIS SAID "THREE RAILS" AND THERE ARE FOUR — `GAP-1182`, corrected 2026-12-02 by an independent
 * review of the `J4` change, not by any census.** A class whose whole purpose is *one predicate*
 * asserted a census of three in a repository whose own instructions record that failure mode eight
 * times; the missing row was the storefront **Tap** arm of `PaymentController::getProductStatus()`,
 * which reads the same endpoint as the other three and sits a few lines above the `benefit` arm
 * that every instrument pointed at this file was pointed at. It carried the `GAP-440` shape as well
 * — `isset($request->tap_id)`, so no id meant no verification and the order was written (measured:
 * 1 order) — and it is now converted rather than excluded, because *"state it as an excluded rail"*
 * on a live door is the deferral this project's standing frame forbids.
 *
 * Four rails in this application ask Tap whether a charge settled, and all four read the SAME
 * endpoint — `GET api.tap.company/v2/charges/{id}`. Three read `status`; one read
 * `gateway->response->code`:
 *
 * | rail | method | the gate before `J4` |
 * |---|---|---|
 * | Benefit, SaaS plan | `BenefitPaymentController::call_back()` | `$data->gateway->response->code == '00'` |
 * | Benefit, storefront | `PaymentController::getProductStatus()` | `$benefitCharge->status !== 'CAPTURED'` |
 * | Tap, SaaS plan | `TapPaymnetController::planGetTapStatus()` | `$tapPayStatus->status == "CAPTURED"` |
 * | Tap, storefront | `PaymentController::getProductStatus()` | `$tapPayStatus->status != "CAPTURED"`, **and skipped entirely when `tap_id` was absent** |
 *
 * THE COUNT IS NOT LEFT IN PROSE ALONE. `tests/Unit/Payments/TapCapturePredicateCensusTest` derives
 * the set of rails from `app/` and requires every one of them to go through this class, so a fifth
 * arrives as a failure naming itself rather than as a sentence nobody re-measured. The two
 * storefront rails are in ONE method, which is why the census is keyed on the call sites and not on
 * the methods.
 *
 * `PaymentController`'s own docblock recorded the divergence and declined to resolve it — *"deciding
 * which of the two predicates every Benefit rail should share is a money-path question for the
 * owner, not a side effect of adding a missing check."* This is the owner having decided.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * WHY THIS IS A DOMINANCE AND NOT A TRADE-OFF, which is what makes the third sentence safe
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `'00'` is an ACQUIRER APPROVAL. An authorised-but-uncaptured charge carries it, and so does a
 * charge whose capture has not been attempted — so the plan rail activated subscriptions on
 * approvals from which no money had moved. `CAPTURED` is Tap's own statement that it HAS. The
 * repository's measurement is that `CAPTURED` is a **strict subset** of `'00'` with no genuine
 * capture outside it, so adopting it can only refuse charges the looser gate should never have
 * admitted. *"Preserve legitimate payments"* is therefore satisfied BY the tighter predicate, not
 * traded against it.
 *
 * `App\Package\Reference::$CHARGE_STATUS` is this repository's own enumeration of the states Tap
 * reports — `INITIATED`, `ABANDONED`, `CANCELLED`, `FAILED`, `DECLINED`, `RESTRICTED`, `CAPTURED`,
 * `VOID`, `TIMEDOUT`, `UNKNOWN` — and exactly one of them says the money is taken. That is the
 * "provider contract" half of the ruling, read from a file this application already ships rather
 * than from a document no container here can fetch.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * DEFAULT-DENY, AND THE THREE SHAPES THAT USED TO RAISE INSTEAD OF REFUSING
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `App\Package\Payment::getCharge()` returns `false` for a null id, throws for a cURL error and
 * throws for a 200 carrying an `errors[]` body. `BenefitPaymentController::call_back()`'s
 * `$data->gateway->response->code` therefore read a property chain off whatever `json_decode()`
 * produced — and on a body with no `gateway` key that raises, lands in the method's own
 * `catch (Exception)`, and reaches the merchant as the exception's message rather than as a
 * refusal. Every method here answers for every shape: a non-object, an object with no `status`, a
 * non-string `status`, and `false` all refuse.
 *
 * STRICT STRING EQUALITY, NOT `==`. The replaced Tap gate used `==`, which is a no-op for two
 * strings but is a hazard the moment a provider answers `true` or `0` for a field: `'CAPTURED' ==
 * true` is **true** in PHP 8 only for a non-empty string on the other side, and relying on the
 * version-specific corners of a loose comparison for a money decision is the thing this file exists
 * to stop. `PaymentController` already compared strictly; the plan rails now do too, so a
 * lower-case or space-padded value is a different string and refuses. Tap's own status values are
 * upper-case literals, so nothing legitimate is excluded by that.
 *
 * NOTHING HERE READS A REQUEST. The charge object is the provider's answer, fetched with the
 * platform's own secret; this class is a pure function of that object and has no access to the
 * caller's input at all.
 */
final class TapChargeCapture
{
    /**
     * Tap's own charge status meaning the money has been taken.
     *
     * One literal, in one place. Three rails spelled it (or its acquirer-code alternative)
     * separately, which is how they came to disagree.
     */
    public const CAPTURED = 'CAPTURED';

    /**
     * Did this charge capture? The shared predicate.
     *
     * @param  mixed  $charge  whatever the provider lookup returned: a decoded charge object,
     *                         `false`, null, or something else entirely.
     */
    public static function isCaptured($charge): bool
    {
        return self::isCapturedStatus(self::statusOf($charge));
    }

    /**
     * Is this STATUS a capture? For the one rail that reads the status into a local first.
     *
     * Kept separate so `PaymentController::getProductStatus()`'s two arms — each of which records
     * the status for an operator log before deciding on it — can share the decision without
     * restructuring the handler around it.
     *
     * THE REASON THIS SENTENCE USED TO GIVE IS NO LONGER TRUE, and it is corrected rather than
     * deleted because it was load-bearing when written: it said the handler must not be
     * restructured because *"four inventories are keyed on its line numbers"*. Measured 2026-12-02
     * while adding the fourth rail: nothing is. The observability inventory was converted to a
     * `(file, message)` key on 2026-12-01 and `PaymeraPostCommitClaimTest`'s `(Measured anchors:)`
     * block to METHOD keys on 2026-12-02; the raw-query and `truncate()` inventories name this file
     * in no row. **The design is unchanged and the reason for it is now the one that survives** —
     * the status is logged before it is judged, so a rail that needs the value needs a predicate
     * over the value. Which is also why this correction is worth the three lines: a stale reason
     * for a correct design is what makes the next person afraid to touch the file.
     *
     * @param  mixed  $status
     */
    public static function isCapturedStatus($status): bool
    {
        return is_string($status) && $status === self::CAPTURED;
    }

    /**
     * The charge's status, for an operator log, or null when the body carries none.
     *
     * `J63`'s sibling rule applies to the value this returns: it is the provider's own state name
     * and goes in the operator log, never into a shopper-facing or merchant-facing string. It is a
     * fixed vocabulary of state names and carries no credential and no payment instrument, which is
     * exactly why it is the useful thing to log instead of a gateway's free-text message.
     *
     * STRING ONLY. A non-string `status` is not a state name, so it is reported as absent rather
     * than cast — casting `true` to `'1'` would put a value Tap never sent into a diagnostic.
     *
     * @param  mixed  $charge
     */
    public static function statusOf($charge): ?string
    {
        if (! is_object($charge) || ! isset($charge->status)) {
            return null;
        }

        return is_string($charge->status) ? $charge->status : null;
    }
}
