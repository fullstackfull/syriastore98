<?php

namespace App\Support\SupportAccess;

use App\Models\SupportAccessApproval;
use App\Models\SupportAccessGrant;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Support\Carbon;

/**
 * THE ONE PREDICATE: may this person reach this store's data, in this scope, right now?
 *
 * `SUPPORT-004` / `SUPPORT-005`. Every door that consults the grant mechanism asks this class and
 * nothing else, so the four clauses of the approved decision are checked in one place and a new
 * door cannot implement three of them.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE CLAUSES, AND WHERE EACH IS ENFORCED
 * -------------------------------------------------------------------------------------------------
 *
 *   temporary    `grantIsActive()` — `hasExpired()`, and `expires_at` is NOT NULL in the schema;
 *                plus `withinKindCeiling()`, which applies to BOTH kinds (the ordinary ceiling to a
 *                `support` grant, the shorter one to an `emergency` grant), so "temporary" is a
 *                property of every USE and not only of the moment of issue.
 *   scoped       `grantIsActive()` — `SupportAccessScope::covers()`, plus the store predicate in
 *                `activeGrant()`, which is explicit because this model is deliberately unscoped.
 *   consent      `grantIsActive()` — a `support` grant without `consented_at` is inactive.
 *   audit        `App\Support\SupportAccess\SupportAccessAudit` — written by the callers, not here,
 *                because this class is a pure predicate and a predicate that writes rows gets
 *                called twice by the next author and double-counts.
 *   emergency    `grantIsActive()` — N distinct approvals, none from the grantee, no decline, AND
 *                `withinKindCeiling()` reading the SHORTER of the two ceilings for this kind, which
 *                is the half of the elevation that used to be recorded and never read.
 *                `SUPPORT-005`'s «بصلاحيات أعلى» — see that method for why the elevation had to be
 *                enforced here rather than stamped at the point of issue.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY `allows()` DOES NOT CONSULT `isAbleTo()`
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: `isAbleTo()` REFUSES the platform operator, because `permissions_as_gates => false`
 * and operator status is a string comparison on `users.type`. The principal this gate is about IS
 * the platform operator, so a permission check here would refuse exactly the person the mechanism
 * exists to govern. The gate asks a different question — "is there a live authorisation for this" —
 * and leaves "may this role do support work at all" to the existing route permissions.
 *
 * The one place a permission IS read is `approverIsEligible()`, for the owner's optional
 * `approver_permission`, and there the operator is tested FIRST, in CLAUDE.md's required order.
 */
final class SupportAccessGate
{
    /**
     * Is the grant mechanism enforced at the live doors?
     *
     * See `config/support_access.php` question 1. A missing key reads `false` — the shipped default —
     * rather than `true`, because a config file that failed to load must not lock every support
     * agent out of the platform. The complementary protection is that `false` is not silent: the
     * doors write `support_access_ungranted` audit rows in that mode.
     */
    public static function isEnforced(): bool
    {
        return (bool) config('support_access.enforce', false);
    }

    /**
     * The live grant authorising `$actor` over `$storeId` in `$scope`, or null.
     *
     * THE STORE PREDICATE IS EXPLICIT AND SO IS THE GRANTEE PREDICATE. `SupportAccessGrant` carries
     * no `StoreScope` (deliberately — see the model), so there is no global scope to fall back on
     * and nothing here depends on `getCurrentStore()`, which answers a hardcoded `1` for the
     * operator and would otherwise match a store-1 grant against every store on the platform.
     *
     * NEWEST FIRST, by `id`. Several grants may exist for one store and grantee — a narrow one from
     * yesterday, a wider one from today — and the gate must not stop at the first row the database
     * happens to return. It walks them and takes the first that is ACTIVE for the requested scope,
     * so a revoked or expired row never shadows a live one.
     *
     * `$storeId <= 0` is refused before any query. `getCurrentStore()` can answer null, and a null
     * cast to int is 0; a `where('store_id', 0)` would match a row only if one existed with that
     * value, which is unlikely but is the wrong reason to be safe. An unidentified store is a
     * refusal, stated as one.
     */
    public static function activeGrant(mixed $actor, ?int $storeId, string $scope): ?SupportAccessGrant
    {
        if (! $actor instanceof User || $storeId === null || $storeId <= 0) {
            return null;
        }

        if (! SupportAccessScope::isKnown($scope)) {
            return null;
        }

        /*
         * NO SCHEMA, NO GRANT — AND THIS LINE REMOVED A LIVE 500 FROM THE SUPPORT LOGIN DOOR.
         *
         * `SUPPORT-004` (c) records that the migration is NOT applied to production, and
         * `StoreController::LoginWithAdmin()` calls `impersonationDecision()` UNCONDITIONALLY,
         * above its `isEnforced()` test. So on that host the query below ran against a table that
         * does not exist and the door answered **HTTP 500** — measured, in `enforce => false`
         * mode, the mode whose whole contract is "the access proceeds exactly as it does today".
         *
         * FAILING CLOSED IS CORRECT HERE AND IS NOT THE WHOLE ANSWER. "Is there a live
         * authorisation" is honestly `null` when there is nowhere for one to live; whether that
         * absence should REFUSE the access is a different question, and
         * `SupportAccessEnforcement::mode()` answers it with `NOT_READY` — admit, loudly — because
         * a refusal no merchant could lift is an unrecoverable outage of the support function.
         * This class stays a pure predicate about grants; that one owns the enforcement decision.
         *
         * SCHEMA PRESENCE, NOT FULL READINESS, AND THE DIFFERENCE IS DELIBERATE. `isReady()` is
         * also false when `enforcement_starts_at` cannot be parsed, and a typo in a timestamp must
         * not make a merchant's LIVE, CONSENTED grant invisible to the door — nothing would be
         * refused either way (the mode is `NOT_READY`, which admits), but the per-use trail the
         * merchant is promised would silently stop being written. A missing table is the only
         * condition under which this question has no answer.
         */
        if (! SupportAccessSchema::isApplied()) {
            return null;
        }

        $candidates = SupportAccessGrant::query()
            ->where('grantee_id', $actor->id)
            ->where('store_id', $storeId)
            ->orderByDesc('id')
            ->get();

        foreach ($candidates as $grant) {
            if (self::grantIsActive($grant, $scope)) {
                return $grant;
            }
        }

        return null;
    }

    public static function allows(mixed $actor, ?int $storeId, string $scope): bool
    {
        return self::activeGrant($actor, $storeId, $scope) !== null;
    }

    /**
     * Impersonation needs a `full` grant, because impersonation IS full access.
     *
     * A PREDICATE, NOT A DOOR: a `false` here refuses nothing on its own — see
     * `impersonationDecision()`'s first paragraph and `SupportAccessEnforcement::refuses()`.
     *
     * `SupportAccessScope::coversImpersonation()` holds the reasoning. This wrapper exists so the
     * door reads as the question it is asking rather than as a scope string the next author might
     * "generalise" to the narrow scopes.
     */
    public static function allowsImpersonation(mixed $actor, ?int $storeId): bool
    {
        $grant = self::activeGrant($actor, $storeId, SupportAccessScope::FULL);

        return $grant !== null && SupportAccessScope::coversImpersonation($grant->scope);
    }

    /**
     * May `$actor` sign in AS `$target`? — the live door, and the answer is stricter than it looks.
     *
     * **WHAT "MAY" MEANS HERE, AND IT IS NARROWER THAN THE WORD: THIS IS A CEILING ON WHAT A GRANT
     * AUTHORISES, NOT A STATEMENT OF WHAT THE DOOR ADMITS TODAY.** Everything below describes the
     * predicate. Whether a `false` from it REFUSES the access is
     * `SupportAccessEnforcement::mode()`'s decision, and exactly one of the four modes refuses:
     * in `MEASURING` — the shipped default, `enforce => false` — and in `GRACE` the access
     * proceeds whatever this method answers, and the gap is recorded instead. So the
     * every-store rule below is what a consent BUYS an operator once enforcement is on; it is not
     * a claim that an operator cannot reach a merchant's other three stores today. Added
     * 2026-12-05 after an independent review read these paragraphs as the door's behaviour, which
     * is what they sound like.
     *
     * IMPERSONATING A MERCHANT REACHES EVERY STORE THEY OWN, so authorisation must cover every
     * store they own. Measured rather than assumed: `Impersonate::take()` signs the operator into
     * the `web` guard as the merchant, and from then on `StoreController::changeStore` lets that
     * session move between any store with `created_by = <merchant>` — the merchant's own ordinary
     * ability. So a `full` grant for ONE of a merchant's four stores does not authorise becoming
     * the merchant; it would hand over the other three, which the merchant never consented to.
     *
     * Hence: a `full`, live grant for EACH store the merchant owns. For the common case — a
     * merchant with one store — that is exactly one grant and the rule is invisible. For a merchant
     * with four it is four consents, which is the honest price of a mechanism whose unit is a
     * store.
     *
     * A MERCHANT WHO OWNS NO STORE IS REFUSED, which looks odd and is deliberate. With no store
     * there is no `store_id` for a grant to name, so no consent can exist — and admitting the case
     * would make "owns no store" a bypass of the whole mechanism. It fails closed, and the audit
     * row says so.
     *
     * `withoutGlobalScopes()` on the store lookup, for the reason `SupportAccessGrants::request()`
     * gives: the reader is the operator, and `getCurrentStore()`'s hardcoded `1` would confine this
     * to store 1 if `Store` were ever scoped.
     *
     * @return array{allowed: bool, grants: array<int, SupportAccessGrant>, stores: array<int, int>}
     */
    public static function impersonationDecision(mixed $actor, mixed $target): array
    {
        $storeIds = [];

        if ($target instanceof User) {
            $storeIds = \App\Models\Store::withoutGlobalScopes()
                ->where('created_by', $target->id)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        if ($storeIds === []) {
            return ['allowed' => false, 'grants' => [], 'stores' => []];
        }

        $grants = [];

        foreach ($storeIds as $storeId) {
            $grant = self::activeGrant($actor, $storeId, SupportAccessScope::FULL);

            if ($grant === null || ! SupportAccessScope::coversImpersonation($grant->scope)) {
                return ['allowed' => false, 'grants' => [], 'stores' => $storeIds];
            }

            $grants[] = $grant;
        }

        return ['allowed' => true, 'grants' => $grants, 'stores' => $storeIds];
    }

    /**
     * Every clause of the approved decision, in one place.
     *
     * ORDER IS NOT SIGNIFICANT TO THE RESULT — all five must hold — but revocation and expiry are
     * tested first because they are the two a reader most wants to see cannot be skipped.
     */
    public static function grantIsActive(?SupportAccessGrant $grant, string $scope): bool
    {
        if ($grant === null) {
            return false;
        }

        if ($grant->isRevoked()) {
            return false;
        }

        if ($grant->hasExpired()) {
            return false;
        }

        if (! AccessKind::isKnown($grant->kind)) {
            return false;
        }

        /*
         * `SUPPORT-005`'s SHORTER EMERGENCY CEILING, RE-DERIVED FROM THE KIND ON EVERY USE.
         *
         * Deliberately AFTER `isKnown()` -- the ceiling is a property OF the kind, so an unknown
         * kind is refused above rather than looked up here -- and BEFORE the scope test, because a
         * grant that is not entitled to be live at all should not be judged on what it covers.
         */
        if (! self::withinKindCeiling($grant)) {
            return false;
        }

        if (! SupportAccessScope::covers($grant->scope, $scope)) {
            return false;
        }

        return $grant->isEmergency()
            ? self::emergencyIsApproved($grant)
            : $grant->isConsented();
    }

    /**
     * Is this grant still entitled to the window it is carrying? — `SUPPORT-005`, «بصلاحيات أعلى».
     *
     * THE ELEVATION, ENFORCED AT THE POINT OF USE RATHER THAN STAMPED AT THE POINT OF ISSUE.
     * `SupportAccessElevationCeilingTest` measured that «أعلى» cannot mean a higher CAPABILITY on
     * this platform -- nothing sits above `full`, and there is no platform support permission to
     * bind an elevation to -- and recorded the one reading that IS expressible: emergency access is
     * higher than ORDINARY support access because it is authorised by N distinct approvals instead
     * of merchant consent AND because its ceiling is shorter. The approval half was always checked
     * on every use (`emergencyIsApproved()` is re-evaluated here on each door hit, so a later
     * decline ends live access). The CEILING half was not: `AccessKind::maxDurationMinutes()` was
     * read by `SupportAccessGrants::request()` when it stamped `expires_at`, and by two display
     * reads in `SupportAccessOperatorController`, and by nothing else ever again.
     *
     * So the shorter ceiling was a number in a column -- which is the failure `SUPPORT-005`'s own
     * row names one clause earlier. Two states reached a longer window than the kind allows:
     *
     *   THE KIND FLIP (latent). `kind` and `expires_at` are both `$fillable`. A grant requested as
     *   `support` carries the 1440-minute ordinary window; flipping its `kind` to `emergency` made
     *   the break-glass path run for six times its own ceiling. The flip buys nothing else -- a
     *   flipped grant still needs its approvals -- so the window was the whole of the gain. No route
     *   updates a grant today; it is closed here for the reason `SupportAccessGrants::request()`
     *   gives for closing its own latent hole, that "the caller will check" is how that shape
     *   produced four separate defects.
     *
     *   THE OWNER'S TIGHTENING (not latent). `emergency.max_duration_minutes` is a PLACEHOLDER
     *   awaiting owner question 2b. With the only reader at creation, answering it downwards bound
     *   nothing that already existed -- the opposite of what tightening a ceiling means.
     *
     * THE BOUND HAS TWO LIMBS, AND THE SECOND ONE EXISTS BECAUSE THE FIRST VERSION OF THIS METHOD
     * HAD ONLY THE OTHER. Applying the `tenant-authz-reviewer` checklist to the fix found that a
     * ceiling on the REMAINING life is not a ceiling on the access -- see limb 1 below. So:
     *
     *   LIMB 1  `expires_at <= requested_at + ceiling`  -- was this window one the kind could have
     *           been ISSUED? Closes an `expires_at`-ONLY slide, where that one column is pushed
     *           forward in individually legal steps until a 240-minute grant has run for days.
     *           IT DOES NOT CLOSE EVERY SLIDE, and saying so plainly because an earlier revision of
     *           this docblock did not: `requested_at` sits in the SAME `$fillable` as `expires_at`,
     *           so a writer who re-stamps BOTH to `now` and `now + ceiling` satisfies both limbs
     *           for ever. Found by the `tenant-authz-reviewer` on the fix itself. What holds that
     *           shut is not this bound -- it is that NO route and NO handler updates a grant at
     *           all: the one `create()` is in `SupportAccessGrants::request()` and the three
     *           `forceFill()` sites write consent, revocation and use counters only. That
     *           containment was unasserted until `SupportAccessGrantHasNoUpdatePathTest`.
     *   LIMB 2  `expires_at <= now + ceiling`           -- does it still have no more than the
     *           ceiling LEFT? Closes a row whose whole window was forged into the future, where the
     *           span is legal and the grant has two days ahead of it.
     *
     * Neither is redundant and each is asserted with the other's case as its control.
     *
     * BOTH ARE MONOTONE ON ANYTHING THE MECHANISM ITSELF ISSUED, which is the property that keeps
     * this from taking support access away instead of confining it. `request()` stamps
     * `requested_at = T` and `expires_at = T + D` with `D <= ceiling`: limb 1 holds exactly, with
     * equality at the ceiling, and limb 2 holds at every later instant t because `T + D <= T +
     * ceiling <= t + ceiling`. So no grant created through the front door is ever refused here, and
     * `SupportAccessElevationIsEnforcedAtUseTest` asserts that direction too.
     *
     * AN UNUSABLE CEILING REFUSES, through the comparison itself rather than through a guard of its
     * own -- see the note at the `$ceiling` lookup, which records the mutation that proved a guard
     * there unreachable. `AccessKind::maxDurationMinutes()` floors at 0 so a deleted key cannot read
     * as unbounded, and a 0-minute entitlement cannot cover a grant that has not yet expired. So a
     * config file that failed to load makes live emergency grants inert rather than permanent.
     *
     * THE BOUND IS INCLUSIVE, and that is asserted with the clock FROZEN. A grant issued for exactly
     * the ceiling has `expires_at == now + ceiling` only at the instant it is issued; a running test
     * takes microseconds to reach the gate, so under a moving clock a strict `lessThan()` passes
     * every case here and the choice would be unpinned. `Carbon::setTestNow()` is what makes the
     * equality reachable -- see `::test_the_inclusive_boundary_admits_a_grant_at_exactly_its_ceiling`.
     *
     * NO POLICY IS DECIDED HERE. No number is chosen, no scope added, no role invented, and
     * `config('support_access.enforce')` is not read -- the bound enforced is the one the owner's
     * own config already declares, and whether a DOOR refuses on it stays question 1's to answer.
     */
    public static function withinKindCeiling(?SupportAccessGrant $grant): bool
    {
        if ($grant === null || ! AccessKind::isKnown($grant->kind)) {
            return false;
        }

        /*
         * Stated here as well as in `hasExpired()`, so this method is safe to call on its own: a
         * null `expires_at` must mean EXPIRED and never "no ceiling applies".
         */
        if ($grant->expires_at === null) {
            return false;
        }

        /*
         * A MISSING `requested_at` MUST NOT MEAN "NO SPAN TO CHECK". The column is NOT NULL and
         * `request()` always stamps it, so this is the hand-edited and older-migration case the
         * model's `hasExpired()` names -- and the limb below is the one that bounds the TOTAL
         * window, so a row that evades it by presenting null would be the whole escalation back.
         */
        if ($grant->requested_at === null) {
            return false;
        }

        $ceiling = AccessKind::maxDurationMinutes((string) $grant->kind);

        /*
         * NO SEPARATE `$ceiling < 1` GUARD, AND ITS ABSENCE IS MEASURED RATHER THAN ASSUMED.
         *
         * A first draft had one, mirroring `SupportAccessGrants::request()`. A mutation that
         * deleted it SURVIVED the whole suite, because no input distinguishes it: an unusable key
         * reads 0 (`maxDurationMinutes()` floors there precisely so a deleted key cannot read as
         * unbounded), `addMinutes(0)` is this instant, and an unexpired grant's `expires_at` is by
         * definition later than this instant -- so a 0 ceiling refuses THROUGH the comparison
         * below. Keeping an unreachable branch would have left a predicate nothing can assert,
         * which is the hazard this project's test discipline exists to catch, so it is gone and the
         * BEHAVIOUR is asserted instead: `::test_an_unusable_emergency_ceiling_refuses_at_the_point_of_use`.
         * The direction holds for a negative value too, which would refuse strictly more.
         */
        /*
         * LIMB 1 -- THE ISSUED SPAN: was this a window the kind could have been GIVEN?
         *
         * Found by applying the `tenant-authz-reviewer` checklist to the first version of this
         * method, which had limb 2 only. A bound on the remaining life is not a bound on the
         * access: whoever can write `expires_at` (it is `$fillable`, which is what made the kind
         * flip reachable) can slide it forward in steps that are each individually inside the
         * ceiling, and the total window then grows without limit -- a 240-minute break-glass grant
         * running for days, one legal write at a time. That turns a one-write escalation into a
         * repeated-write one rather than closing it.
         *
         * THE LIMIT OF WHAT THIS LIMB CAN DO, stated here and not only in the summary above:
         * `requested_at` is `$fillable` too, so re-stamping the PAIR defeats limb 1 by moving its
         * own anchor. No bound written inside this method can close that, because both of its
         * operands are writable by whoever can write either. The real containment is the absence of
         * any update path, which `SupportAccessGrantHasNoUpdatePathTest` now asserts.
         */
        if ($grant->expires_at->greaterThan($grant->requested_at->copy()->addMinutes($ceiling))) {
            return false;
        }

        /*
         * LIMB 2 -- THE REMAINING LIFE: does it still have no more than the ceiling left?
         *
         * NEITHER LIMB IS REDUNDANT, and the measurement is in the test file rather than asserted
         * here. Limb 1 alone admits a grant whose whole window was moved into the future (a legal
         * span, two days of life ahead of it); limb 2 alone admits the slide. Each case names the
         * limb it measures and the other limb's case is the control.
         */
        return $grant->expires_at->lessThanOrEqualTo(Carbon::now()->addMinutes($ceiling));
    }

    /**
     * `SUPPORT-005`'s approvals clause.
     *
     * THREE PROPERTIES, AND ONLY ONE OF THEM IS THE OWNER'S NUMBER:
     *
     *  1. A SINGLE DECLINE IS FATAL, whatever the approval count. Checked first, so no amount of
     *     approving outvotes a refusal. There is no majority rule here and inventing one would be
     *     inventing policy; "someone with the authority to review this said no" is a stop.
     *  2. THE APPROVERS MUST BE DISTINCT PEOPLE AND NONE MAY BE THE GRANTEE. The distinctness is
     *     also a UNIQUE index (see the migration) — belt and braces, because an index protects the
     *     table and this protects a grant whose rows predate the index. Excluding the grantee is
     *     the difference between "approved by others" and "approved by me", and it is the property
     *     that makes a two-approver rule mean anything.
     *  3. THE COUNT is `config('support_access.emergency.required_approvals')` — the owner's.
     *
     * A REQUIREMENT OF ZERO IS REFUSED. `(int) null` is 0, so a deleted config key would otherwise
     * make every emergency grant self-approving — an unset value turning into unlimited access,
     * which is the failure mode this whole file is written against. Below 1 the method refuses.
     */
    public static function emergencyIsApproved(SupportAccessGrant $grant): bool
    {
        $required = (int) config('support_access.emergency.required_approvals', 2);

        if ($required < 1) {
            return false;
        }

        $decisions = SupportAccessApproval::query()
            ->where('grant_id', $grant->id)
            ->get();

        foreach ($decisions as $decision) {
            if ($decision->decision === SupportAccessApproval::DECLINED) {
                return false;
            }
        }

        $approverIds = [];

        foreach ($decisions as $decision) {
            if ($decision->decision !== SupportAccessApproval::APPROVED) {
                continue;
            }

            // The grantee's own approval is not an approval.
            if ((int) $decision->approver_id === (int) $grant->grantee_id) {
                continue;
            }

            if (! self::approverIsEligible($decision->approver_id)) {
                continue;
            }

            $approverIds[(int) $decision->approver_id] = true;
        }

        return count($approverIds) >= $required;
    }

    /**
     * May this person approve emergency access?
     *
     * OPERATOR FIRST, THEN THE PERMISSION — CLAUDE.md's required ordering, and here it is not a
     * formality. `isAbleTo()` refuses the platform operator outright, so testing the permission
     * first would reject every operator and, with `approver_permission` set, leave emergency access
     * unapprovable by anyone. The operator test comes first and short-circuits.
     *
     * With `approver_permission` unset (the shipped state, owner question 5), the rule is "any
     * platform operator other than the grantee" — the widest honest reading, since no support-lead
     * role exists in `roles` to name. A non-operator is refused either way: emergency access to a
     * merchant's data is not approved by someone who could not take it themselves.
     *
     * `withoutGlobalScopes()` on the lookup: `User` carries no `StoreScope` today (CLAUDE.md's
     * table), but an approver must be resolvable whoever is asking, and a scope added to `User`
     * later must not silently turn approvals into non-approvals.
     */
    public static function approverIsEligible(mixed $approverId): bool
    {
        $approver = $approverId instanceof User
            ? $approverId
            : User::withoutGlobalScopes()->find($approverId);

        if (! $approver instanceof User) {
            return false;
        }

        if (! UserPolicy::isOperator($approver)) {
            return false;
        }

        $permission = config('support_access.emergency.approver_permission');

        if (! is_string($permission) || trim($permission) === '') {
            return true;
        }

        return $approver->isAbleTo($permission);
    }
}
