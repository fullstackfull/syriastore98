<?php

namespace App\Services\Kyc;

use App\Models\Store;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\MerchantPermissions;

/**
 * WHO MAY TOUCH A PRIVATE IDENTITY DOCUMENT. THE ONE PLACE THAT DECIDES.
 * =================================================================================================
 *
 * THE OPERATOR COMES FIRST, AND THAT IS NOT STYLE. There is no super-admin bypass in this codebase:
 * `permissions_as_gates => false`, so `$user->can('X')` is ALWAYS false, and Laratrust's
 * `isAbleTo()` REFUSES the platform operator because operator status is a string on `users.type`
 * rather than a role. A gate that asked `isAbleTo()` first would lock the platform out of the
 * review queue it exists to work. `UserPolicy::isOperator()` is reused rather than re-derived — it
 * `rtrim`s SPACE only, to match MySQL's PAD SPACE, a distinction `trim()` gets WIDER than the engine
 * (`' super admin'` is not the operator to the database and `trim()` said it was), and
 * `OperatorCheckCensusTest` holds a ceiling against new local copies of that comparison.
 *
 * `$storeId` MUST COME FROM THE PRINCIPAL, NEVER FROM THE REQUEST, and this class gives callers the
 * tool to get it right: `ownStore()`. A predicate built from `$request->store_id` is not a tenant
 * check — it compares the caller's own two values — and CLAUDE.md records that shape producing four
 * separate defects, with the `custom.auth` variant producing thirty-one more. The merchant doors
 * resolve their store from the signed-in `User` and the operator doors take it from the document
 * ROW, so neither has a request-supplied store to get wrong.
 *
 * THREE QUESTIONS, NOT ONE, because they have different answers:
 *
 *   ownDocuments   may this principal upload and open THEIR OWN store's documents, and read the
 *                  trail of who else has? The operator, the merchant themselves, and staff holding
 *                  the permission.
 *   review         may this principal APPROVE OR REJECT somebody's papers? THE OPERATOR ONLY. A
 *                  merchant approving their own identity documents would make the whole record
 *                  worthless, so that is a safety invariant rather than a policy choice. WHICH
 *                  operator staff may review — whether a support agent should, and under what
 *                  record — is an owner decision and is named as such in the report; today the
 *                  answer is the platform operator.
 *   anyStore       may this principal see the review QUEUE across stores? The operator only, for the
 *                  same reason.
 *
 * WHY STAFF NEED AN EXPLICIT PERMISSION AND THE MERCHANT DOES NOT. The merchant — the type-`admin`
 * tenant root who owns the store — is admitted by OWNERSHIP, and a staff member is admitted only
 * once the merchant creates a role carrying `PERMISSION`. That FAILS CLOSED for staff, which is the
 * right direction for identity papers.
 *
 * `PERMISSION` IS NOW SEEDED AS A ROW, AND THE PARAGRAPH THIS REPLACES IS WHY IT WAS NOT.
 * ---------------------------------------------------------------------------------------------
 * It read: *"`PERMISSION` is deliberately NOT added to `Utility.php`'s per-store permission
 * seeding, which runs for every store that has ever been created: adding a name there grants
 * nothing by itself but does change what every merchant's role editor offers, and it would ship a
 * permission for a feature whose policy the owner has not settled."* That was right when written
 * and its premise is spent: owner decision `J31` (2026-11-30) named the four `individual` and five
 * `company` document kinds for the `store_syria` authority, so the merchant-side journey is live
 * rather than inert, and a gate naming a permission NO SEEDER CREATES is a permanent refusal — the
 * staff limb below could never be satisfied by anything, which is not "fails closed", it is "is
 * not there". `GatedPermissionNamesAreSeededTest` makes exactly that a project-wide property and
 * could not see this name, because it is referenced through a class constant rather than written
 * as a literal at the gate.
 *
 * WHAT CHANGED AND WHAT DID NOT. `Utility::addNewData()` now creates the Permission ROW and grants
 * it to NO role — the name is in `$arrPermissions` and in neither `$companyNewPermission` nor
 * `$superadminNewPermission`, the same shape the two `DocumentationEditorialAccess` names carry in
 * the same method. So a merchant may now delegate their own store's verification to a staff role;
 * nobody holds it until they do; and `J31`'s open limbs (validity periods, approvers beyond the
 * platform operator, what a lapse costs) are untouched, because making an existing gate grantable
 * decides none of them. `KycAccessSeedingAndReachabilityTest` asserts both halves.
 *
 * `MerchantPermissions::allows()` AND NOT `$user->isAbleTo()` for the staff limb, because
 * `allPermissions()` unions the permissions of EVERY role a user holds with no store predicate: for
 * a merchant with two stores and one employee in each it reports the union, so store A's employee
 * would be told they hold store B's grants. That class exists to not have that defect.
 */
final class KycAccess
{
    /**
     * The permission a STAFF member needs for their own store's verification documents. Not seeded —
     * see the class docblock.
     */
    public const PERMISSION = 'Manage Store Verification';

    private function __construct()
    {
    }

    /**
     * May this principal upload, open and read the trail for THIS STORE's own documents?
     *
     * @param  int  $storeId  derived from the principal (see `ownStore()`) or from a document row —
     *                        NEVER from request input
     */
    public static function permitsOwnDocuments(mixed $user, int $storeId): bool
    {
        if (! $user instanceof User || $storeId <= 0) {
            return false;
        }

        if (UserPolicy::isOperator($user)) {
            return true;
        }

        $root = UserPolicy::merchantTenantRoot($user);

        if ($root === null) {
            return false;
        }

        /*
         * `Store` carries no global scope at all (CLAUDE.md's table), so this predicate IS the
         * tenancy check and not a belt over one. `merchantTenantRoot()` is what makes
         * `created_by` safe to compare against: for a user rooted at the platform — a merchant who
         * demoted their own `type` through the product, or staff the operator created — `creatorId()`
         * is the OPERATOR's id and a bare `created_by = creatorId()` would select the operator's
         * stores. That helper returns null for them instead.
         */
        $ownsStore = Store::query()
            ->where('id', $storeId)
            ->where('created_by', $root)
            ->exists();

        if (! $ownsStore) {
            return false;
        }

        if ((int) $user->id === $root) {
            return true;        // the merchant themselves
        }

        return MerchantPermissions::allows($user, self::PERMISSION, $storeId);
    }

    /**
     * May this principal review AT ALL — for this authority, or for any?
     *
     * `J31`'s APPROVER LIMB WIDENED THIS, AND THE WIDENING IS THE DELEGATION AND NOTHING ELSE. It
     * read `UserPolicy::isOperator($user)` and nothing more, which is a defensible place to start
     * and an impossible place to stay: one person cannot be a platform's whole compliance function,
     * and what happens instead is the operator's credentials being shared, which is worse than a
     * delegation nobody can audit. {@see \App\Services\Kyc\KycReviewers} carries the decision and
     * the security argument — a merchant mints their own roles, so the permission alone is
     * self-assignable and the row alone grants nothing.
     *
     * THIS ANSWERS "MAY THEY REVIEW", NOT "MAY THEY REVIEW THIS". Use {@see permitsReviewOf()} for a
     * decision about a particular record: it adds the conflict-of-interest refusal, and the two
     * being different methods is what keeps that from being one mistake away — the same reason
     * `permitsOwnDocuments()` and this method are separate.
     */
    public static function permitsReview(mixed $user, ?string $authority = null): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        if (UserPolicy::isOperator($user)) {
            return true;
        }

        return KycReviewers::isDelegate($user, $authority);
    }

    /**
     * May this principal decide THIS record — the authority AND the conflict of interest?
     *
     * **A DELEGATE MAY NOT DECIDE A RECORD OF THEIR OWN TENANT, and this clause is the one the
     * documentation-reviewer pattern did not need.** An unreleased article belongs to the platform,
     * so a reviewer reading one has no conflict to have. A verification belongs to a STORE, and a
     * delegate who also runs a store could otherwise APPROVE THEIR OWN — self-verification, which
     * is the single thing this entire feature exists to prevent.
     *
     * IT IS CHECKED HERE AND NOT AT DELEGATION TIME, deliberately: the operator cannot know which
     * stores a person will come to own later, so a check when the row is written would be a snapshot
     * of a fact that moves. Checked at the decision, it cannot go stale.
     *
     * THE OPERATOR IS EXEMPT BECAUSE THEY OWN NO STORE — `merchantTenantRoot()` answers null for a
     * principal rooted at the platform, which is the helper's whole purpose (a bare `created_by =
     * creatorId()` would select the OPERATOR's stores for the operator). If a platform operator ever
     * did own a merchant store, the honest fix is a policy decision about that, not a silent refusal
     * here that would also stop them reviewing every other merchant.
     *
     * @param  int  $storeId  the record's own `store_id`, never request input
     */
    public static function permitsReviewOf(mixed $user, int $storeId, ?string $authority = null): bool
    {
        if (! self::permitsReview($user, $authority)) {
            return false;
        }

        /** @var User $user */
        if (UserPolicy::isOperator($user)) {
            return true;
        }

        /*
         * OWNERSHIP IS ASKED OF THE STORE ROW DIRECTLY, BEFORE THE TENANT ROOT, AND THAT ORDER IS
         * THE WHOLE CORRECTION (2026-12-06, found by an independent authorization review of the
         * `J31` merge).
         *
         * The `$root === null` shortcut below reads *"platform-side reviewer: no tenant, so no
         * conflict"*, and it FAILED OPEN for the one principal that matters.
         * `UserPolicy::merchantTenantRoot()` answers null unless `creatorId()` resolves to a
         * type-`admin` row -- and `CLAUDE.md` §1 records as MEASURED that a merchant can demote
         * their own `type` through the product (`PUT /users/{self}` with a role they created),
         * which drops `creatorId()` to 1, which is not a tenant root. Such a user still OWNS
         * STORES: `stores.created_by` is their own id, untouched by the demotion. So a delegated
         * reviewer who demoted themselves got `$root === null`, skipped the conflict clause
         * entirely, and could APPROVE THEIR OWN STORE'S VERIFICATION -- the single thing this
         * method exists to prevent, and through `KycWithdrawalRestriction` a self-service lift of a
         * money gate.
         *
         * **THE SIBLING TWENTY LINES UP READ THE SAME NULL THE OPPOSITE WAY**:
         * `permitsOwnDocuments()` has `if ($root === null) return false;`. Same helper, same
         * answer, one refusing and one admitting -- which is why neither reading looks wrong on its
         * own and why the asymmetry is the finding rather than either line.
         *
         * The shortcut is KEPT rather than deleted, because a genuine platform-side reviewer has no
         * tenant and inventing one for them would refuse the delegation this ruling created. What
         * changes is that it can no longer be reached by somebody who owns the store: the direct
         * question is asked first, of the row, and a principal who owns this store is refused
         * whatever their type currently says. Both limbs now have to be false to admit a reviewer.
         */
        $ownsThisStoreItself = Store::query()
            ->where('id', $storeId)
            ->where('created_by', $user->id)
            ->exists();

        if ($ownsThisStoreItself) {
            return false;
        }

        $root = UserPolicy::merchantTenantRoot($user);

        if ($root === null) {
            return true;        // platform-side reviewer with no store of their own: no conflict
        }

        return ! Store::query()
            ->where('id', $storeId)
            ->where('created_by', $root)
            ->exists();
    }

    /**
     * May this principal see the cross-store review queue?
     *
     * The operator, or any delegate. A delegate sees only the authorities they hold — the FILTER is
     * `reviewableAuthorities()` and the handler applies it, because `KYC-003`'s separation would be
     * worth nothing if a `store_syria` delegate could read payment-provider documents on the way
     * past.
     */
    public static function permitsAnyStore(mixed $user): bool
    {
        return self::permitsReview($user);
    }

    /**
     * The authorities this principal may review, for a `whereIn` on the queue.
     *
     * ALL THREE FOR THE OPERATOR, the delegation's own set for a delegate, and EMPTY for anybody
     * else — which a caller must treat as "show nothing" rather than "no filter". The empty case is
     * unreachable through the queue door (`permitsAnyStore()` refuses first) and is still the
     * honest return value, because the alternative is a method whose empty answer means "everything".
     *
     * @return list<string>
     */
    public static function reviewableAuthorities(mixed $user): array
    {
        if (! $user instanceof User) {
            return [];
        }

        if (UserPolicy::isOperator($user)) {
            return KycAuthority::ALL;
        }

        return KycReviewers::authoritiesFor($user);
    }

    /**
     * THE STORE A MERCHANT IS ACTING IN, resolved from the principal and from nothing else.
     *
     * Reproduced from `AuditAttribution::storeFor()`'s rule 3 rather than delegated to
     * `getCurrentStore()`, and for that method's own stated reason: the helper FABRICATES store 1
     * for the platform operator (`helper.php`'s `if ($user->type == 'super admin') { return 1; }`),
     * so an operator would be handed a tenant they are not. Here the operator gets null — they have
     * no "own store" and reach documents through the review queue, by the row's store.
     *
     * A principal that is not a merchant tenant (staff of the operator, a demoted merchant) also
     * gets null rather than a guess.
     */
    public static function ownStore(mixed $user): ?int
    {
        if (! $user instanceof User || UserPolicy::isOperator($user)) {
            return null;
        }

        $root = UserPolicy::merchantTenantRoot($user);

        if ($root === null) {
            return null;
        }

        $current = (int) ($user->current_store ?: 0);

        if ($current > 0 && Store::query()->where('id', $current)->where('created_by', $root)->exists()) {
            return $current;
        }

        $store = Store::query()->where('created_by', $root)->orderBy('id')->first();

        return $store === null ? null : (int) $store->id;
    }
}
