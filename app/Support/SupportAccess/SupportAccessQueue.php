<?php

namespace App\Support\SupportAccess;

use App\Models\SupportAccessApproval;
use App\Models\SupportAccessGrant;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Support\Collection;

/**
 * THE OPERATOR SIDE OF SUPPORT ACCESS: ONE PLACE THAT ANSWERS "MAY THEY, AND ON WHICH ROWS".
 * =================================================================================================
 *
 * `SUPPORT-004` (b) and `SUPPORT-005` both name the same missing half, and both put it on Phase 06
 * rather than on the owner: *"the operator-facing request and approval UI"*, and
 * *"`SupportAccessGrants::decide()` is callable and nothing calls it from a screen, so the
 * N-approver rule is enforced in code and exercised only by tests."* This is the predicate that
 * half needs, written beside `SupportAccessConsent` — its merchant-side counterpart — rather than
 * inside the controller.
 *
 * WHY IT IS NOT IN THE CONTROLLER. The merchant's consent screen records, in its own view, the
 * reason: *the control is drawn from the same predicate the door checks.* A view that decides for
 * itself whether to render an "Approve" button offers one that errors, or withholds one the
 * operator may use, and neither failure is visible in the source of either half. So
 * `isApprovableBy()` is asked by the view AND by the handler, and there is one answer.
 *
 * WHY IT IS NOT IN `SupportAccessGate`. That file answers the DOOR's question — "is this grant
 * live, for this scope, for this actor" — and is consulted on every reach into a merchant's data.
 * This file answers a SCREEN's question about rows the operator is looking at. Keeping them apart
 * is the same separation `SupportAccessGrants`' own docblock states between asking and writing.
 *
 * -------------------------------------------------------------------------------------------------
 *  THIS FILE READS EVERY TENANT'S GRANTS ON PURPOSE, AND THAT IS WHY `permits()` COMES FIRST
 * -------------------------------------------------------------------------------------------------
 *
 * `SupportAccessGrant` carries no `StoreScope` — deliberately, per the model, because its usual
 * reader is the platform operator — and `config/tenancy.php` does not list it in `scoped_models`,
 * so no predicate would be added even if it did (`StoreScope::isActiveFor()` short-circuits for a
 * model that is not in the allowlist). **Nothing confines these reads but `permits()`.** CLAUDE.md:
 * *never let the scope be your only tenant check* — here there is no scope at all, so the identity
 * test is the whole control and every public reader below is documented as operator-only.
 *
 * `instanceof User` BEFORE `isOperator()`, AND THE ORDER IS THE CONTROL, not a formality.
 * `UserPolicy::isOperator()` takes an untyped `$actor` and reads `$actor->type`; `customers` HAS a
 * `type` column with `'type'` in `Customer::$fillable`. A `Customer` row typed `super admin`
 * therefore satisfies `isOperator()` on its own, and that is not hypothetical — measured on
 * `plan.disable`, which answered **HTTP 200** for exactly that principal.
 *
 * `isOperator()` RATHER THAN A RAW `===`: `users.type` is stored under a case- and
 * trailing-space-folding collation, so `'Super Admin'` IS the operator to every SQL query while a
 * PHP `===` refuses it, and `' super admin'` is the opposite trap (`trim` strips a leading space;
 * the canonical helper does `rtrim($type, ' ')` because MySQL's PAD SPACE ignores only trailing).
 *
 * NOTHING HERE READS WHETHER ACCESS IS ENFORCED. `J30` (2026-11-30) is *"measure first, then
 * enforce"*, which authorised the surfaces and the measurement and not enforcement. A grant this
 * screen creates is inert until the merchant consents or other operators approve, and that is true
 * in both configuration modes.
 */
final class SupportAccessQueue
{
    /**
     * May this principal use the operator's support-access queue at all?
     *
     * The only gate on every reader below. See the class docblock for why the `instanceof` comes
     * first and why `isOperator()` is used rather than a string comparison.
     */
    public static function permits(mixed $actor): bool
    {
        return $actor instanceof User && UserPolicy::isOperator($actor);
    }

    /**
     * Every grant, newest request first, with its approvals and its store loaded.
     *
     * OPERATOR-ONLY — the caller has already passed `permits()`. Cross-tenant by design: this is
     * the queue, and a queue that showed one tenant would be a queue the operator cannot work.
     *
     * THE STORE IS NOT EAGER-LOADED, because `SupportAccessGrant` declares no `store()` relation —
     * it has `approvals()` and `grantee()` and no third. The names are read separately by
     * `storeNames()`, which is also where `withoutGlobalScopes()` belongs, for the reason
     * `SupportAccessGrants` records at its own `Store` lookup.
     *
     * THE 200-ROW CAP IS QUEUE COMPLETENESS, NOT AUTHORIZATION, AND IT IS RECORDED RATHER THAN
     * REDESIGNED. Raised by an independent authorization review of this slice: the awaiting / open /
     * finished partition is done in PHP AFTER this read, so past 200 grants a still-pending request
     * can fall off the operator's queue and nobody would be prompted to answer it. **Nothing stays
     * open as a result** -- an unanswered support grant authorises nothing, the merchant can revoke
     * from their own screen, and every grant expires -- so the failure is that an operator does not
     * SEE a request, never that one is granted. The fix is a partitioned query or paging, which is
     * a change to this method's contract and belongs in a slice that can measure the screen with
     * that many rows; today's grant table is far below it. Named here so it is a known limit rather
     * than a surprise.
     *
     * @return Collection<int, SupportAccessGrant>
     */
    public static function grants(int $limit = 200): Collection
    {
        // NO TABLE, NO GRANTS. `SupportAccessConsent::grantsFor()` carries the reasoning; the same
        // unguarded read made this operator screen answer a 500 with the migration unapplied,
        // which `SUPPORT-004` (c) records as production's state.
        if (! SupportAccessSchema::isApplied()) {
            return new Collection;
        }

        return SupportAccessGrant::query()
            ->with(['approvals'])
            ->orderByDesc('requested_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * The store names for a set of grants, read `withoutGlobalScopes()`.
     *
     * OPERATOR-ONLY. A grant names a store in any tenant, so unlike the merchant's own screen —
     * which reads names over the principal's OWN store ids so that a foreign grant cannot pull a
     * foreign name onto the page — there is nothing to confine here and the confinement is
     * `permits()`. `withoutGlobalScopes()` for `SupportAccessGrants`' reason: `Store` carries no
     * `StoreScope` today, and if it ever did, `getCurrentStore()`'s hardcoded fallback would
     * confine this to store 1 and the queue would show one name and blanks for the rest.
     *
     * @param  Collection<int, SupportAccessGrant>  $grants
     * @return Collection<int, string>
     */
    public static function storeNames(Collection $grants): Collection
    {
        return \App\Models\Store::withoutGlobalScopes()
            ->whereIn('id', $grants->pluck('store_id')->unique()->all())
            ->pluck('name', 'id');
    }

    /**
     * One grant by id, or null.
     *
     * OPERATOR-ONLY, and `0` is never a key here: the controller maps a segment that is not a run
     * of digits to `0` rather than passing the raw string, because `whereKey('abc')` matches a row
     * whose id is 0 on SQLite and is coerced by the engine on MySQL.
     */
    public static function grantFor(int $id): ?SupportAccessGrant
    {
        if ($id < 1) {
            return null;
        }

        // Same reasoning as `grants()`, and this one guards the WRITE handlers: approve, decline
        // and revoke all resolve their row here, so without it each answered a 500 rather than
        // their own "no such grant" refusal. A null is the honest answer and the refusal they
        // already have is the right outcome -- asserted in
        // SupportAccessScreensSurviveAnUnappliedMigrationTest, which also pins that no write path
        // reports success in this state.
        if (! SupportAccessSchema::isApplied()) {
            return null;
        }

        return SupportAccessGrant::query()->with('approvals')->find($id);
    }

    /**
     * MAY THIS OPERATOR RECORD AN APPROVAL OR A DECLINE ON THIS GRANT?
     *
     * Every clause here mirrors one `SupportAccessGrants::decide()` enforces by throwing, so the
     * screen never offers a control that errors — and `decide()` keeps its own clause, because a
     * predicate is not a door. The pairs:
     *
     *   emergency only            `SUPPORT-005`'s «منفصل». An ordinary support grant is authorised
     *                             by the MERCHANT's consent instead, and approving one would
     *                             collapse the two paths into one.
     *   not the grantee           the property that makes "approvals" mean more than one person.
     *                             Refused by `decide()` and separately ignored by
     *                             `SupportAccessGate::emergencyIsApproved()`.
     *   eligible approver         `SupportAccessGate::approverIsEligible()`, which is where the
     *                             owner's `approver_permission` is read if it is ever set.
     *   not already decided       one decision per approver, also a UNIQUE index. Without it one
     *                             person satisfies any N-approver rule by posting N times.
     *
     * AND TWO CLAUSES `decide()` DOES NOT HAVE, WHICH IS DELIBERATE AND IS THE REASON THIS METHOD
     * IS NOT JUST A COPY. `decide()` admits a decision on a revoked or expired grant — harmless,
     * since the gate refuses such a grant anyway — but OFFERING that control would invite an
     * operator to approve access that cannot be used and then wonder why. And a grant already
     * carrying a DECLINE is finished: one decline is fatal however many approvals sit beside it, so
     * further decisions change nothing and the screen says so instead of taking them.
     */
    public static function isApprovableBy(SupportAccessGrant $grant, mixed $approver): bool
    {
        if (! self::permits($approver)) {
            return false;
        }

        if (! $grant->isEmergency()) {
            return false;
        }

        if ($grant->isRevoked() || $grant->hasExpired()) {
            return false;
        }

        if ((int) $approver->id === (int) $grant->grantee_id) {
            return false;
        }

        if (! SupportAccessGate::approverIsEligible($approver)) {
            return false;
        }

        if (self::isDeclined($grant)) {
            return false;
        }

        return ! SupportAccessApproval::query()
            ->where('grant_id', $grant->id)
            ->where('approver_id', $approver->id)
            ->exists();
    }

    /** Has anybody declined? One decline is fatal, so this is a terminal state. */
    public static function isDeclined(SupportAccessGrant $grant): bool
    {
        foreach ($grant->approvals as $approval) {
            if ($approval->decision === SupportAccessApproval::DECLINED) {
                return true;
            }
        }

        return false;
    }

    /**
     * How many countable approvals a grant has, and how many it needs.
     *
     * COUNTED THE WAY THE GATE COUNTS, not by counting rows: the grantee's own approval and an
     * approver who is no longer eligible are both rows that do not count, and a screen that showed
     * "2 of 2" for a grant the gate reads as unapproved would be stating the opposite of the truth.
     * `SupportAccessGate::emergencyIsApproved()` is the authority for whether it is live; this is
     * the same arithmetic for DISPLAY, and the two are asserted to agree.
     *
     * @return array{have: int, need: int}
     */
    public static function approvalProgress(SupportAccessGrant $grant): array
    {
        $need = (int) config('support_access.emergency.required_approvals', 2);
        $countable = [];

        foreach ($grant->approvals as $approval) {
            if ($approval->decision !== SupportAccessApproval::APPROVED) {
                continue;
            }

            if ((int) $approval->approver_id === (int) $grant->grantee_id) {
                continue;
            }

            if (! SupportAccessGate::approverIsEligible($approval->approver_id)) {
                continue;
            }

            $countable[(int) $approval->approver_id] = true;
        }

        return ['have' => count($countable), 'need' => max(0, $need)];
    }

    /**
     * May this operator end this grant now?
     *
     * `SupportAccessGrants::revoke()` admits the merchant, the grantee and any operator, and
     * deliberately allows revoking an ALREADY-EXPIRED grant — the row is the actor's own statement
     * that they withdrew, which has a meaning the expiry does not. The only thing it refuses is a
     * second revocation, so that is the only thing this withholds.
     */
    public static function isRevocableBy(SupportAccessGrant $grant, mixed $actor): bool
    {
        return self::permits($actor) && ! $grant->isRevoked();
    }

    /**
     * Is this grant live right now, for the scope it was granted?
     *
     * Asked of the GATE rather than re-derived, so the queue cannot disagree with the door about
     * which grants are open. `covers($scope, $scope)` is true for every declared scope.
     */
    public static function isLive(SupportAccessGrant $grant): bool
    {
        return SupportAccessGate::grantIsActive($grant, (string) $grant->scope);
    }

    /**
     * Is this grant still waiting for somebody's answer?
     *
     * Not live, not revoked, not expired and not declined — i.e. there is an answer outstanding,
     * from the merchant (support) or from other operators (emergency). This is the partition the
     * queue is sorted by, because a queue an operator has to scan for the rows that need them is a
     * queue that stalls.
     */
    public static function isAwaiting(SupportAccessGrant $grant): bool
    {
        if ($grant->isRevoked() || $grant->hasExpired() || self::isDeclined($grant)) {
            return false;
        }

        return ! self::isLive($grant);
    }
}
