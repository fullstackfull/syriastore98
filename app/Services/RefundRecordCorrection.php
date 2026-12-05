<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\OrderRefund;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * `J334` — THE CORRECTION PATH THAT REPLACES DELETING A REFUND RECORD. Owner ruling, 2026-12-03.
 * =================================================================================================
 *
 * THE RULING, in the owner's own terms. Ordinary deletion of a financial refund record is
 * prohibited for merchants, staff **and** platform operators, with no operator exemption
 * ({@see \App\Http\Middleware\BulkDeleteTenantGuard::FINANCIAL_RECORDS}). In its place: *"provide a
 * restricted, audited correction mechanism that annotates or corrects through explicit compensating
 * events rather than deleting evidence"*, while *"preserving the original financial record and
 * settlement history"* and *"permanent idempotency and duplicate-refund protection"*. And,
 * explicitly: *"do not introduce soft-delete or archive behaviour that removes records from the
 * duplicate-payment check."*
 *
 * ── WHAT THIS CLASS DOES ─────────────────────────────────────────────────────────────────────────
 *
 * It appends ONE compensating event per correction, naming the actor, the time, a stated reason,
 * and the record's own money figures as they stood. It writes to `audit_logs` and to nothing else.
 * It does not touch `order_refunds`, it does not move money, and it does not restore refund
 * eligibility.
 *
 * ── THE FOUR THINGS IT DELIBERATELY DOES NOT DO, EACH FOR A MEASURED REASON ──────────────────────
 *
 * 1. **IT IS NOT A SOFT DELETE, AND NOT AN ARCHIVE FLAG.** That is the obvious implementation of
 *    "stop deleting" and it is the forbidden one. A `SoftDeletingScope` filters every Eloquent read
 *    — route-model binding included, and `Order::refund()`, the `hasOne` the merchant screen, the
 *    shopper's return list and the storefront's eligibility branch all read. The storefront's
 *    one-row-per-order `exists()` is what makes a second payout on an order unreachable, and
 *    `store_order_financials.paid_amount` is preserved by design (`P4-F124`), so the entitlement
 *    ceiling would NOT shrink to stop one. A record hidden from those readers re-opens exactly the
 *    channel the deletion was opening, with no row missing from any table — so nothing looks wrong.
 *    `RefundRecordCorrectionTest` asks four independent readers after a correction, and asserts the
 *    ABSENCE of the mechanism as well as its effect, because a soft delete added later would pass
 *    the behavioural cases on the day it landed.
 *
 * 2. **IT DOES NOT MOVE MONEY.** A correction that paid out or clawed back would be a new financial
 *    operation, which is a material change to business rules and the owner's to authorise. What
 *    the platform already has for an UNSETTLED record is the state machine's own correction:
 *    `Processing -> Cancel` and `Accept -> Cancel` (`OrderRefundController::LEGAL_TRANSITIONS`).
 *    The gap this class fills is the TERMINAL record — `Refunded`, or an already-cancelled row —
 *    which that machine cannot reach and which deletion was therefore the only tool for.
 *
 * 3. **THE WRITE DOES NOT DECIDE WHO MAY CALL IT; THE READ DOES.**
 *    `OrderRefundController::canManageRefunds()` is the one place this controller's six refund
 *    doors ask that question, operator-first because `permissions_as_gates` is false and
 *    `isAbleTo()` alone REFUSES the platform operator. A second copy of that decision would be a
 *    second thing to drift, so {@see self::record()} still holds none and is gated by its door.
 *
 *    **`corrections()` IS DIFFERENT AND NOW CARRIES ITS OWN CHECK, which is a correction to this
 *    paragraph rather than a restatement of it.** It is a READER, and the owner's instruction that
 *    `AuditAttributionTest` enforces is specifically *"ensure any future audit reader enforces
 *    proper authorization"*. It also has NO caller in `app/` -- it is a read-back API waiting for
 *    a screen -- so there is no door whose gate it could borrow: the exemption that exists for a
 *    reader gated elsewhere (`READERS_GATED_BY_A_CALLER`) requires a real calling file that names
 *    the gate, and asserts `assertGreaterThan(0, $callersSeen)` precisely so a dead reader cannot
 *    be waved through. Gating the reader in place is therefore the only honest answer, and the
 *    duplication argument above does not reach it: a reader nobody calls cannot inherit a
 *    decision from a caller that does not exist.
 *
 * 4. **IT ADDS NO TABLE, NO COLUMN AND NO MODEL.** `AuditLog::record()` is the mechanism this
 *    application already uses for refund attribution; `audit_logs` is one of the models that is NOT
 *    `Cachable`, so a read after a write is never stale; and `AuditAttribution::storeFor()` files
 *    the row under the SUBJECT's own `store_id` rather than the fabricated store 1 that
 *    `getCurrentStore()` hands a platform operator. A new model would also oblige an edit to
 *    `CLAUDE.md`'s cached-model census, which is a cost with nothing bought.
 *
 * ── WHAT REMAINS AN OPEN OWNER QUESTION ──────────────────────────────────────────────────────────
 *
 * THE RETENTION PERIOD. The ruling says *"no automatic financial-record deletion until a legally
 * appropriate retention policy is explicitly approved"* and *"no historical deletion is
 * authorized"*, and asks for the prohibition to be completed without waiting for the period to be
 * settled. So there is deliberately NO expiry, NO scheduled job and NO command anywhere in this
 * class or beside it: the prohibition does not lapse, and nothing here would know what to do if it
 * did.
 *
 * @see \App\Http\Controllers\OrderRefundController::recordCorrection()
 * @see \Tests\Feature\Commerce\RefundRecordCorrectionTest
 */
class RefundRecordCorrection
{
    /**
     * The audit action, and it is a CORRECTION rather than a deletion or a void.
     *
     * `audit_logs.action` is `varchar(100)` in the measured production structure, so this must stay
     * short; it is 24 characters. It shares the `refund.` prefix the five existing refund actions
     * use, so an operator reading one store's refund trail sees corrections in it without a second
     * query.
     */
    public const ACTION = 'refund.record.corrected';

    /**
     * The reason is capped, and the cap is about a reader rather than about the column.
     *
     * `audit_logs.new_values` is `json` — `longtext` on MariaDB — so the column would take far
     * more. What the cap protects is the audit trail's usefulness: a correction note is a sentence
     * explaining why a money record is wrong, and an unbounded one lets a caller push a megabyte
     * into a compliance table one request at a time.
     */
    public const MAX_REASON_LENGTH = 2000;

    /**
     * The reason as it will be stored, or null if it is not usable.
     *
     * FAIL CLOSED, in three ways that have each cost something somewhere in this repository:
     *
     *  * A reason that is blank after trimming is refused. An unexplained annotation on a money
     *    record is not evidence of anything, and "corrected" with no cause is worse than no row:
     *    it tells a later reader that somebody decided something and nothing about what.
     *
     *  * Unicode "other" characters are stripped, except tab and newline. A NUL, a carriage
     *    return, a bidi override or a zero-width joiner changes what an audit reader SEES without
     *    changing the bytes they can inspect — the same class of problem as a name that is not
     *    plain printable text reaching a `where name = ?`, and the reason this project judges such
     *    values where they are stored rather than only where they are printed.
     *
     *  * Invalid UTF-8 makes `preg_replace` return null, which lands on the empty string and is
     *    therefore REFUSED rather than stored half-decoded. That is the safe direction: the caller
     *    is told their reason was not usable instead of a mangled one entering the trail.
     *
     * This is a STORAGE rule and not an output filter. Text stored here is still raw text, so any
     * view that ever prints a correction note must escape it like any other stored string —
     * `{{ }}` in Blade, `e()` in anything a controller builds.
     */
    public function normaliseReason($reason): ?string
    {
        if (! is_string($reason)) {
            return null;
        }

        $text = (string) preg_replace('/[^\P{C}\n\t]+/u', '', $reason);
        $text = trim($text);

        if ($text === '') {
            return null;
        }

        return mb_substr($text, 0, self::MAX_REASON_LENGTH);
    }

    /**
     * Append one compensating event against a refund record.
     *
     * The record is NOT written and NOT saved: this method performs no write against
     * `order_refunds` at all, which is what
     * `RefundRecordCorrectionTest::test_the_correction_writes_only_a_compensating_event()` asserts
     * by comparing the whole table before and after.
     *
     * THE FIGURES COME FROM THE RECORD'S LOADED ATTRIBUTES — `getRawOriginal()`, NOT `$refund->x`
     * AND NOT A SECOND QUERY. Three reasons, in the order they matter:
     *
     *  * `getRawOriginal()` is what the database handed this instance, so a caller that assigned to
     *    the model without saving cannot put a value it invented into an audit row. `$refund->x`
     *    can. That is the whole hazard a snapshot has.
     *  * It is the raw column value, not the cast one, so a `float` column and a timestamp land in
     *    the event as the engine spelled them rather than as a `Carbon` object's string form.
     *    `AccountProfileController::order_refund_request()`'s freshness check reads
     *    `getRawOriginal('product_json')` for the same reason.
     *  * A SECOND READ WOULD BUY NOTHING AND COST SOMETHING. A raw `DB::table('order_refunds')`
     *    re-read was the first form of this method; it is a store-less raw statement in the
     *    service layer, so it lands in four tenancy raw-query inventories
     *    (`RawQueryTenancyInventoryTest`, `ServiceLayerRawQueryInventoryTest`,
     *    `BuilderRawQueryVisibilityTest`) and would have to be declared there with a reason — and
     *    the only reason available was a cache worry that does not apply: nothing writes to this
     *    record between the caller's tenant-scoped read and here, by construction, because this
     *    method is the only thing that runs.
     *
     * @param  OrderRefund  $refund  a record the CALLER has already established belongs to it
     * @param  string  $reason  already through {@see normaliseReason()}
     * @param  User|null  $actor  the principal to attribute; null lets `AuditLog::record()` read
     *                            the `web` guard explicitly, which writes null for a non-`User`
     * @return AuditLog the event, so a caller can report its id
     *
     * @throws \InvalidArgumentException when the reason is not usable, so that a second caller
     *                                   cannot write an unexplained correction by skipping the
     *                                   normalisation the door performs
     */
    public function record(OrderRefund $refund, string $reason, ?User $actor = null): AuditLog
    {
        $stated = $this->normaliseReason($reason);

        if ($stated === null) {
            throw new \InvalidArgumentException('A refund correction must state a usable reason.');
        }

        /*
         * FAIL CLOSED ON A RECORD THAT WAS NEVER LOADED. `$refund->exists` is Eloquent's own flag
         * for "this instance came from the database", so a `new OrderRefund()` with attributes
         * assigned by hand — which has no id and no row — cannot produce an audit event claiming
         * to be about a stored refund.
         */
        if (! $refund->exists || $refund->getKey() === null) {
            throw new \InvalidArgumentException('A refund correction needs a record that exists.');
        }

        /*
         * `old_values` IS THE PRESERVED SNAPSHOT, and it is the half that makes this an audit entry
         * rather than a note. `recordRefundAction()` was corrected once for exactly the opposite
         * error -- every row claimed the refund was already in the state the action had moved it to
         * -- so what goes in here is what the record said AT THE MOMENT OF THE CORRECTION, and the
         * record itself then stays exactly as it was.
         */
        $old = [
            'refund_status' => (string) $refund->getRawOriginal('refund_status'),
            'refund_amount' => (float) $refund->getRawOriginal('refund_amount'),
            'product_refund_price' => (string) $refund->getRawOriginal('product_refund_price'),
            'product_refund_id' => (string) ($refund->getRawOriginal('product_refund_id') ?? ''),
            'store_id' => (int) $refund->getRawOriginal('store_id'),
            'order_id' => (int) $refund->getRawOriginal('order_id'),
            'recorded_at' => (string) ($refund->getRawOriginal('created_at') ?? ''),
        ];

        /*
         * `new_values` STATES WHAT CHANGED, AND NOTHING ON THE RECORD DID. So it carries the
         * correction's own facts and, explicitly, the fact that the record was preserved -- which
         * is the claim a later reader needs and the one a bare "corrected" row does not make.
         */
        $new = [
            'refund_id' => (int) $refund->getKey(),
            'order_id' => (int) $refund->getRawOriginal('order_id'),
            'correction_reason' => $stated,
            'record_preserved' => true,
            'refund_status_unchanged' => (string) $refund->getRawOriginal('refund_status'),
        ];

        return AuditLog::record(self::ACTION, $refund, $old, $new, $actor);
    }

    /**
     * The compensating events recorded against one refund record, oldest first.
     *
     * APPEND-ONLY BY CONSTRUCTION: nothing in this class updates or deletes an event, so a second
     * correction is a second row and the first is still readable. That is what makes the trail
     * evidence rather than a status field with extra steps.
     *
     * KEYED ON THE SUBJECT **AND ON ITS STORE**, and the second half is a correction. The first
     * form keyed on the subject alone and argued that a `store_id` predicate would be "a second,
     * weaker copy" of the caller's scoping and would hide pre-attribution rows. Both halves of
     * that were wrong here:
     *
     *   * `AuditLog` is in NO global scope and is not `Cachable`, so the subject id is the ONLY
     *     thing standing between this read and another tenant's row. That is not a copy of the
     *     caller's check, it is the only check at this layer, and `null_tenant => 'open'` means a
     *     principal who resolves no tenant can hand in a subject nothing scoped.
     *   * NOTHING IS HIDDEN, measured rather than reasoned: `refund.record.corrected` is declared
     *     only in this class, added 2026-12-03, and the string appears nowhere else in `app/`,
     *     `database/` or `packages/` -- so no row of this action predates `AuditAttribution`, and
     *     there is no store-1 historical row for the predicate to exclude. The write files the row
     *     under the subject's own store ({@see \App\Support\Audit\AuditAttribution::storeFor()},
     *     subject first), which is the same value read back here.
     *
     * AND IT REFUSES A PRINCIPAL WHO MAY NOT READ A REFUND TRAIL -- see point 3 of the class
     * docblock for why this reader gates itself while the write does not. Operator FIRST, because
     * `isAbleTo()` alone refuses the platform operator.
     *
     * THE OPERATOR LIMB GOES THROUGH {@see UserPolicy::isOperator()} RATHER THAN A FOURTH
     * HAND-SPELLED COMPARISON, and the first form here did not -- it read
     * `strtolower(trim((string) $actor->type)) === 'super admin'`, the spelling `CLAUDE.md` §1
     * prescribes. An independent review measured that against the door this method claims
     * agreement with, and it was **LOOSER**: `canManageRefunds()` reaches `isOperator()`, which is
     * `rtrim` of SPACE ONLY to match MySQL's PAD SPACE, so `' super admin'` (leading space) and
     * `"super admin\t"` were admitted HERE and refused THERE -- and refused by the engine, which
     * is what makes the asymmetry a defect rather than a preference. `OperatorCheckCensusTest`
     * cannot see it either way: all three of its patterns want `type` followed directly by the
     * comparison, and a `trim()` wrapper puts `))` in between, so CI was green in both spellings.
     * Precedent is genuinely divided (`AuditAttribution` and `RolePolicy::isPlatformAdmin()` use
     * the `trim` form) -- but this method's stated goal is agreeing with `canManageRefunds()`, and
     * the shared helper is the only thing that delivers that and keeps delivering it.
     *
     * A ZERO OR NULL `store_id` ON THE REFUND READS BACK AS AN EMPTY TRAIL, not as an error:
     * `(int) null` is `0` and no audit row is filed under store 0. Unreachable through
     * `recordCorrection()`, whose resolver requires a `store_id` match, but `config/tenancy.php`
     * records that legacy NULL/0 rows may exist in a deployment, so such a screen would say "no
     * corrections" rather than fail. That is the safe direction and is left as it is.
     *
     * @param  OrderRefund  $refund  a record the CALLER has already established belongs to it --
     *                               the same contract {@see record()} states, and for the same
     *                               reason. THIS METHOD'S GATE IS A PERMISSION CHECK, NOT AN
     *                               OWNERSHIP ONE, and its `store_id` predicate keys on the
     *                               SUBJECT's store, which keeps a contaminated audit row out of
     *                               this refund's trail but can never become a tenant check on the
     *                               caller. A screen that resolves the refund itself must resolve
     *                               it through `OrderRefundController::findRefundInCurrentStore()`
     *                               or an equivalent: staff of store B holding `Manage Order Refund
     *                               Request` with an empty `current_store` pass the gate, and the
     *                               global scope does not save them, because `getCurrentStore()`
     *                               resolves nothing for staff and `null_tenant => 'open'` then
     *                               adds no predicate. Do NOT reach for
     *                               `OrderRefund::isOwnedByCurrentStore()` instead: it fails closed
     *                               for the platform operator by design, which would remove the
     *                               operator correction path that is one of the three reasons
     *                               `J334` was escalated in the first place.
     * @param  User  $actor  the principal reading the trail
     *
     * @throws AuthorizationException when the actor may not read refund records
     *
     * @return list<array{id: int, reason: string, actor_id: int|null, recorded_at: string|null, refund_status_at_the_time: string|null, refund_amount_at_the_time: float|null}>
     */
    public function corrections(OrderRefund $refund, User $actor): array
    {
        if (! UserPolicy::isOperator($actor) && ! $actor->isAbleTo('Manage Order Refund Request')) {
            throw new AuthorizationException(
                'Reading a refund correction trail requires the Manage Order Refund Request permission.'
            );
        }

        return AuditLog::query()
            ->where('action', self::ACTION)
            ->where('store_id', (int) $refund->getRawOriginal('store_id'))
            ->where('subject_type', OrderRefund::class)
            ->where('subject_id', (int) $refund->id)
            ->orderBy('id')
            ->get()
            ->map(function (AuditLog $row): array {
                $new = is_array($row->new_values) ? $row->new_values : [];
                $old = is_array($row->old_values) ? $row->old_values : [];

                return [
                    'id' => (int) $row->id,
                    'reason' => (string) ($new['correction_reason'] ?? ''),
                    'actor_id' => $row->user_id === null ? null : (int) $row->user_id,
                    'recorded_at' => $row->created_at === null ? null : (string) $row->created_at,
                    'refund_status_at_the_time' => isset($old['refund_status'])
                        ? (string) $old['refund_status']
                        : null,
                    'refund_amount_at_the_time' => isset($old['refund_amount'])
                        ? (float) $old['refund_amount']
                        : null,
                ];
            })
            ->all();
    }
}
