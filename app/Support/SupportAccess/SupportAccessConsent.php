<?php

namespace App\Support\SupportAccess;

use App\Models\Store;
use App\Models\SupportAccessGrant;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Database\Eloquent\Collection;

/**
 * THE MERCHANT'S SIDE OF `SUPPORT-004`: WHOSE GRANTS ARE THESE, AND MAY THIS PERSON ANSWER THEM?
 * =================================================================================================
 *
 * `J30`, decided 2026-11-30: **"Measure first, then enforce."** The owner authorised the
 * merchant-facing consent screen and the measurement, and explicitly did NOT authorise enforcement
 * at the door. So this class resolves what a merchant may see and act on, and it is the ONLY new
 * predicate the screen adds. `config('support_access.enforce')` is not read here, is not read by
 * the controller, and nothing in either behaves as though it were true — the gate that consumes
 * `consented_at` is the one that already existed.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THIS IS NOT `SupportAccessGate`, AND NOT A COUPLE OF LINES IN THE CONTROLLER
 * -------------------------------------------------------------------------------------------------
 *
 * `SupportAccessGate` answers the OPERATOR's question — "is there a live authorisation for me to
 * reach this store" — and deliberately consults no permission, because the principal it is about is
 * the platform operator, whom `isAbleTo()` refuses outright. This class answers the MERCHANT's
 * question, which has the opposite shape: the operator must be REFUSED here, because an operator
 * who could consent on the merchant's behalf would be self-authorising, which is the state
 * `SUPPORT-004` exists to end. Two opposite audiences in one class would be one mistake away from
 * admitting the wrong one.
 *
 * It is not in the controller because the VIEW needs the same answers — which grants to list, and
 * which of them to draw a consent control for. A view and a door that decide that separately drift,
 * and the drift is invisible: the merchant is offered a button that errors, or is refused a button
 * for something they may do.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE TENANT ROOT, AND NOTHING WIDER — THREE PRINCIPALS THIS REFUSES BY NAME
 * -------------------------------------------------------------------------------------------------
 *
 *   THE PLATFORM OPERATOR.   `UserPolicy::merchantTenantRoot()` answers null for them. The hazard
 *                            to avoid is `getCurrentStore()`, which FABRICATES store 1 for the
 *                            operator (`helper.php`: `if ($user->type == 'super admin') return 1;`)
 *                            — a screen resolving its store that way would show the operator store
 *                            1's grants and let them consent to their own request against it.
 *                            Nothing here calls it; the store set comes from `created_by`.
 *   A DEMOTED MERCHANT.      `created_by = 1` IS NOT A TENANT. Every merchant has it, and a
 *                            merchant can demote their own `type` through the product
 *                            (`PUT /users/{self}` with a role they created), which drops
 *                            `creatorId()` to 1. A predicate built on `creatorId()` alone would
 *                            then hand them every store whose `created_by` is 1 — the shape of a
 *                            real account takeover in this repository's history.
 *                            `merchantTenantRoot()` requires the root to be a type-`admin` row.
 *   STAFF OF THE TENANT.     Admitted nowhere here. Who inside a merchant's organisation may hand
 *                            their data to support is a real decision the plan does not state, and
 *                            admitting every staff member with a panel login would answer it the
 *                            widest way. The narrow reading is reversible; the wide one is not —
 *                            `PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md` §5b, and the owner's
 *                            `J30` answer names the TENANT ROOT.
 *
 * -------------------------------------------------------------------------------------------------
 *  AND THE WRITES GO THROUGH `SupportAccessGrants`, NEVER THROUGH THE MODEL
 * -------------------------------------------------------------------------------------------------
 *
 * `consented_at`, `consented_by`, `revoked_at` and `revoked_by` are OUTSIDE `SupportAccessGrant`'s
 * `$fillable` on purpose — they are the columns that decide whether the grant is active, so no mass
 * assignment can reach them. This class resolves WHICH grant; `SupportAccessGrants::consent()` and
 * `::revoke()` do the writing, re-check the merchant identity themselves, and write the audit row.
 * Two layers, and the second one is the one `SupportAccessGrantMechanismTest` already drives.
 */
final class SupportAccessConsent
{
    private function __construct()
    {
    }

    /**
     * May this principal use the consent screen at all?
     *
     * THE TENANT ROOT THEMSELVES — not "a member of a merchant tenant". `merchantTenantRoot()`
     * answers the ROOT's id for staff as well, so comparing it with the principal's own id is what
     * distinguishes the merchant from their employee. A type-`admin` user who owns no store yet
     * passes: they are the right person, with nothing to answer, and an empty screen is a truer
     * answer than a 403.
     */
    public static function permits(mixed $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        $root = UserPolicy::merchantTenantRoot($user);

        return $root !== null && $root === (int) $user->id;
    }

    /**
     * The stores this principal owns as their tenant's root, or `[]`.
     *
     * `withoutGlobalScopes()` on the lookup for the reason `SupportAccessGrants::request()` gives
     * about its own read: `Store` carries no `StoreScope` today (CLAUDE.md's table), but if one were
     * ever added, `getCurrentStore()`'s hardcoded `1` would confine this to store 1 — which for a
     * merchant would quietly hide their own stores' grants and, worse, is the shape that makes a
     * cross-tenant read look like a narrow one.
     *
     * @return list<int>
     */
    public static function storeIdsFor(mixed $user): array
    {
        if (! self::permits($user)) {
            return [];
        }

        /** @var User $user */
        return Store::withoutGlobalScopes()
            ->where('created_by', (int) $user->id)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Every grant against this principal's stores, newest first.
     *
     * HISTORY INCLUDED, DELIBERATELY. The screen is also the merchant's answer to "who has had
     * access to my data": a list of only the pending requests would hide the consents they have
     * already given and the uses that followed, which is the half of the trail they most need. The
     * expired, revoked and used rows are therefore here, and the view marks them rather than
     * dropping them.
     *
     * `whereIn` OVER THE PRINCIPAL'S OWN STORE IDS, and never a `store_id` from the request. The
     * model carries no `StoreScope` (see its docblock — the reader is normally the operator, for
     * whom a scope would be wrong), so this predicate IS the tenancy check rather than a belt over
     * one. An empty store set yields an empty query rather than an unfiltered one, which is the
     * failure direction that matters: `whereIn('store_id', [])` matches nothing, and that is
     * asserted rather than assumed.
     *
     * @return Collection<int, SupportAccessGrant>
     */
    public static function grantsFor(mixed $user, int $limit = 200): Collection
    {
        /*
         * NO TABLE, NO GRANTS — AND THAT IS THE TRUTH RATHER THAN A SWALLOWED ERROR.
         *
         * `SUPPORT-004` (c): the migration is NOT applied to production. Every query below then
         * raises, and this screen — a MERCHANT-facing one — answered a **500**. Measured on the
         * impersonation door first (`SupportAccessEnforcementReadinessTest`); the same unguarded
         * read is here.
         *
         * An empty collection is correct, not a paper-over: with no table no grant can exist, so
         * "nobody has support access to your stores" is exactly the state, and this screen already
         * has a measured empty state for it. The authorization answers are untouched —
         * `SupportAccessGate` fails CLOSED on the same condition — and the fault is reported by
         * `php artisan support:access-arm` rather than left for a merchant to discover as an error
         * page. Note the branch below ALSO queried: `whereRaw('1 = 0')` still needs the table.
         */
        if (! SupportAccessSchema::isApplied()) {
            return new Collection;
        }

        $storeIds = self::storeIdsFor($user);

        if ($storeIds === []) {
            return SupportAccessGrant::query()->whereRaw('1 = 0')->get();
        }

        /** @var User $user */
        return SupportAccessGrant::query()
            ->whereIn('store_id', $storeIds)
            ->where('merchant_id', (int) $user->id)
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * One grant this principal may act on, or null.
     *
     * TWO PREDICATES, AND THE SECOND IS NOT REDUNDANT. The store must be one this principal owns
     * NOW, and the grant's own `merchant_id` — taken from `$store->created_by` when the grant was
     * requested, never from a parameter — must still be this principal. If a store changed hands
     * between the request and the consent the two disagree, and a disagreement is a refusal rather
     * than a guess: the person who would be consenting is not the person who was asked.
     *
     * THE ID IS THE ONLY THING TAKEN FROM THE REQUEST, and it is read as an integer and checked
     * against a set derived from the principal. That is the distinction CLAUDE.md insists on: a
     * predicate built from caller-supplied input is not a tenant check, but an id FILTERED by one
     * derived from the principal is.
     */
    public static function grantFor(mixed $user, int $grantId): ?SupportAccessGrant
    {
        if ($grantId <= 0 || ! self::permits($user)) {
            return null;
        }

        // NO TABLE, NO GRANT -- see `grantsFor()`. This is the WRITE path's resolution (consent and
        // revoke both come through here), so without it each answered a 500 instead of its own
        // refusal. Null is the honest answer and the controller already treats it as one; nothing
        // here reads a null as permission, which is asserted rather than assumed in
        // SupportAccessScreensSurviveAnUnappliedMigrationTest.
        if (! SupportAccessSchema::isApplied()) {
            return null;
        }

        $storeIds = self::storeIdsFor($user);

        if ($storeIds === []) {
            return null;
        }

        /** @var User $user */
        return SupportAccessGrant::query()
            ->whereKey($grantId)
            ->whereIn('store_id', $storeIds)
            ->where('merchant_id', (int) $user->id)
            ->first();
    }

    /**
     * Is there anything for the merchant to consent TO on this grant?
     *
     * THE VIEW AND THE DOOR ASK THIS SAME METHOD. A consent control drawn for a grant
     * `SupportAccessGrants::consent()` will refuse offers the merchant a button that errors; a
     * control withheld for one it would accept refuses them something they may do. Neither failure
     * is visible in the source of either half.
     *
     * AN EMERGENCY GRANT IS NOT CONSENTABLE, and that is `SUPPORT-005`'s separation rather than a
     * detail: emergency access is authorised by other operators' approvals INSTEAD of by the
     * merchant, and letting consent satisfy it would collapse the two paths into one — which is
     * what منفصل forbids. The merchant still SEES it, and may still revoke it.
     */
    public static function isConsentable(SupportAccessGrant $grant): bool
    {
        return ! $grant->isEmergency()
            && ! $grant->isRevoked()
            && ! $grant->hasExpired()
            && ! $grant->isConsented();
    }

    /**
     * May the merchant end this grant now?
     *
     * ANY KIND, AND AN EXPIRED ONE TOO. `SupportAccessGrants::revoke()`'s own reasoning: *"consent
     * that cannot be withdrawn is not consent"*, and a merchant clicking withdraw on a grant that
     * expired a minute ago should see it recorded rather than get an error that reads as a failure.
     * An emergency grant is revocable by the merchant deliberately — that path skips asking them,
     * and removing their ability to end it as well would leave them with no say at all.
     *
     * Only an already-revoked grant is excluded, because the writer refuses a second revocation so
     * the trail cannot show two withdrawals of one decision.
     */
    public static function isWithdrawable(SupportAccessGrant $grant): bool
    {
        return ! $grant->isRevoked();
    }
}
