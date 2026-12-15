<?php

namespace App\Services\Kyc;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `KYC-002` / `J31`'s THIRD LIMB — THE APPROVER SET, DECIDED AND BUILT.
 * =================================================================================================
 *
 * THE QUESTION WAS *"who may approve, beyond the platform operator"*, and the shipped answer was
 * nobody: `KycAccess::permitsReview()` was `UserPolicy::isOperator($user)` and nothing else. That is
 * a defensible place to start and an impossible place to stay — one person cannot be the whole
 * compliance function of a platform, and the alternative that happens in practice is the operator's
 * credentials being shared, which is worse than a delegation nobody can audit.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE DECISION, TAKEN HERE AND RECORDED (`J31`, approvers)
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **The approver set is the platform operator PLUS delegated reviewers**, where a delegated
 *      reviewer holds the `Review Store Verification` permission AND a live row written only by the
 *      operator. The interdependence is the control and the migration's header carries the argument:
 *      a merchant mints their own roles, so a permission name alone is self-assignable, and a row
 *      alone grants nothing.
 *   2. **A delegation is scoped to an authority**, because `KYC-003`'s separation is enforced
 *      everywhere else in this feature and a delegation that could not say *"the Store Syria checks
 *      only"* would be the one place the three collapse — at the point where somebody reads identity
 *      papers. `*` covers all three for an operator who means it.
 *   3. **NO APPROVER COUNT, and that is a decision rather than an omission.** A quorum exists in
 *      this codebase already (`SupportAccessQueue::approvalProgress()`, N distinct approvals, one
 *      decline fatal) and the owner holds that N. Asking two people to approve a passport does not
 *      make the passport more genuine; it halves the throughput of the one function a merchant is
 *      waiting on to get paid. The control that matters here is WHO, not HOW MANY, and every
 *      decision is already attributed in `audit_logs` with the reviewer's identity, the authority
 *      and the expiry. If the owner later wants a quorum, the mechanism to copy is named above.
 *   4. **A delegate may not decide a record of their own tenant.** See
 *      {@see \App\Services\Kyc\KycAccess::permitsReviewOf()}: an unreleased article belongs to the
 *      platform, so the documentation pattern needed no such clause, but a verification belongs to a
 *      STORE and a delegate who runs one could otherwise approve their own.
 *
 * -------------------------------------------------------------------------------------------------
 *  TWO MECHANICAL NOTES WORTH HAVING BEFORE YOU READ THE CODE
 * -------------------------------------------------------------------------------------------------
 *
 * **IT ANSWERS FALSE WHEN THE TABLE IS ABSENT, AND THAT IS FAIL-CLOSED HERE.** The migration is not
 * applied to production, so `available()` is asked rather than assumed — the `OrderShipments`
 * pattern. With no table there are no delegates, the approver set is the operator alone, and that is
 * exactly today's behaviour rather than a degraded one. The opposite default would admit a reviewer
 * on an installation that cannot record who they are.
 *
 * **RAW `DB::table()` AND NOT A MODEL.** A model would mean a new file in `app/Models/`, whose
 * contents `CLAUDE.md`'s caching census asserts against a paragraph no single workstream may edit,
 * and `AuditLog` is in that census's exception list precisely because a cached read of an
 * authorization row is the wrong trade. Note for whoever audits the raw-query inventories:
 * `ServiceLayerRawQueryInventoryTest` globs `app/Services/*.php` and is NOT recursive, so it does
 * not reach this file — the statements here are declared against the app-wide census in
 * `RawQueryTenancyInventoryTest` instead, and this sentence is here so that the gap is recorded
 * rather than used.
 *
 * `kyc_reviewers` CARRIES NO `store_id` AND MUST NOT. A reviewer is platform-side: the row says who
 * may read OTHER tenants' documents, so a tenant discriminator on it would be meaningless at best
 * and, read as a predicate, would scope the gate to the reviewer's own store and admit nothing.
 */
final class KycReviewers
{
    private const TABLE = 'kyc_reviewers';

    /**
     * The permission half of the pair. NOT SEEDED — `Utility::addNewData()` runs on every login and
     * seeding this name would hand it to every merchant's own role editor.
     */
    public const PERMISSION = 'Review Store Verification';

    /** A delegation covering all three authorities. */
    public const AUTHORITY_ANY = '*';

    private function __construct()
    {
    }

    /** Is the delegation table present? See the class docblock: asked, never assumed. */
    public static function available(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * Is this user a delegated reviewer — for this authority, or for any?
     *
     * THE PERMISSION IS CHECKED HERE TOO, so no caller can hold half the pair by accident. A user
     * whose role was changed after the delegation was written stops being a reviewer at once,
     * because this is read per request and nothing caches the answer.
     */
    public static function isDelegate(mixed $user, ?string $authority = null): bool
    {
        $held = self::authoritiesFor($user);

        if ($held === []) {
            return false;
        }

        return $authority === null || in_array(KycAuthority::normalise($authority), $held, true);
    }

    /**
     * The authorities this user may review, widest first and `*` expanded.
     *
     * EXPANDED RATHER THAN RETURNED AS A WILDCARD, because every caller wants to compare or to
     * filter a query, and a `*` in a `whereIn` matches no row — the shape that makes a screen
     * silently empty for the principal who was given the most access.
     *
     * @return list<string>
     */
    public static function authoritiesFor(mixed $user): array
    {
        if (! $user instanceof User || ! self::available()) {
            return [];
        }

        if (! $user->isAbleTo(self::PERMISSION)) {
            return [];
        }

        $rows = DB::table(self::TABLE)
            ->where('reviewer_id', (int) $user->id)
            ->whereNull('revoked_at')
            ->pluck('authority')
            ->all();

        $out = [];

        foreach ($rows as $row) {
            $value = (string) $row;

            if ($value === self::AUTHORITY_ANY) {
                return KycAuthority::ALL;
            }

            if (KycAuthority::isKnown($value) && ! in_array($value, $out, true)) {
                $out[] = KycAuthority::normalise($value);
            }
        }

        return $out;
    }

    /**
     * Delegate, or refresh an existing live grant's note. Returns the row id, or null when refused.
     *
     * ONE LIVE ROW PER REVIEWER AND AUTHORITY: delegating twice REFRESHES rather than duplicating,
     * so revoking once really ends the access. A second live row would make revocation a thing you
     * had to do the right number of times.
     *
     * THE CALLER GATES THE OPERATOR. This method writes; it does not decide who may. Both doors are
     * in `KycVerificationController` and both ask `UserPolicy::isOperator()` first — stated here
     * because a writer that looked like it authorised would be the worse mistake.
     */
    public static function delegate(
        int $reviewerId,
        string $authority = self::AUTHORITY_ANY,
        mixed $grantedBy = null,
        ?string $note = null
    ): ?int {
        if (! self::available() || $reviewerId <= 0) {
            return null;
        }

        /*
         * THE ALLOWLIST IS CHECKED BEFORE `normalise()`, NOT AFTER, AND THE ORDER IS THE WHOLE
         * POINT. `KycAuthority::normalise()` THROWS on an unknown value, so the obvious
         * "normalise, then check" ordering made the check unreachable and this method answered a
         * 500 where it documents a refusal. Measured by
         * `KycReviewerDelegationTest::test_an_unknown_kind_of_verification_delegates_nothing`.
         *
         * Not reachable from the shipped screen -- `delegateReviewer()` refuses an unknown
         * authority first -- which is exactly why it needed a test of its own: a writer that is
         * only correct because its one caller guards it is the `GAP-307` shape, and the next
         * caller inherits the 500.
         */
        $authority = trim($authority);

        if ($authority !== self::AUTHORITY_ANY && ! KycAuthority::isKnown($authority)) {
            return null;
        }

        if ($authority !== self::AUTHORITY_ANY) {
            $authority = KycAuthority::normalise($authority);
        }

        $reviewer = User::withoutGlobalScopes()->find($reviewerId);

        if (! $reviewer instanceof User) {
            return null;
        }

        /*
         * THE PLATFORM OPERATOR IS NOT DELEGABLE TO, and refusing it is not pedantry: they already
         * review everything, so a row would be a second, revocable-looking source of an access that
         * does not depend on it — and revoking it would suggest their review had been withdrawn.
         */
        if (\App\Policies\UserPolicy::isOperator($reviewer)) {
            return null;
        }

        $now = Carbon::now();

        $existing = DB::table(self::TABLE)
            ->where('reviewer_id', $reviewerId)
            ->where('authority', $authority)
            ->whereNull('revoked_at')
            ->first();

        if ($existing !== null) {
            DB::table(self::TABLE)->where('id', $existing->id)->update([
                'note' => self::trimOrNull($note),
                'updated_at' => $now,
            ]);

            return (int) $existing->id;
        }

        return (int) DB::table(self::TABLE)->insertGetId([
            'reviewer_id' => $reviewerId,
            'authority' => $authority,
            'granted_by' => self::actorId($grantedBy),
            'note' => self::trimOrNull($note),
            'revoked_at' => null,
            'revoked_by' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Revoke a delegation. THE ROW IS KEPT AND STAMPED, never deleted.
     *
     * `CTRL-004`'s shape applied here: who could read merchants' identity documents, and between
     * which dates, is the question asked after a leak, and a delete answers it with silence. The
     * operator screen offers no delete at all.
     */
    public static function revoke(int $delegationId, mixed $revokedBy = null): bool
    {
        if (! self::available() || $delegationId <= 0) {
            return false;
        }

        return DB::table(self::TABLE)
            ->where('id', $delegationId)
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => Carbon::now(),
                'revoked_by' => self::actorId($revokedBy),
                'updated_at' => Carbon::now(),
            ]) > 0;
    }

    /**
     * Every delegation, live ones first, for the operator's own screen.
     *
     * REVOKED ROWS ARE LISTED, because the screen is also the record: an operator asking "who has
     * had this access" gets the history rather than the current state, which is the question that
     * matters after an incident. The reviewer's name is resolved here and through
     * `withoutGlobalScopes()`, so a reviewer whose account was moved or soft-deleted still reads as
     * a name rather than as an id.
     *
     * @return list<object>
     */
    public static function all(int $limit = 100): array
    {
        if (! self::available()) {
            return [];
        }

        /*
         * LIVE FIRST, AND WITHOUT A RAW FRAGMENT. `orderBy('revoked_at')` ascending puts NULLs
         * first on both engines this project runs — MySQL and SQLite agree here — so the obvious
         * `orderByRaw('revoked_at is null desc')` buys nothing and would add a builder-raw site to
         * two censuses for a sort order.
         */
        $rows = DB::table(self::TABLE)
            ->orderBy('revoked_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();

        $ids = [];

        foreach ($rows as $row) {
            foreach (['reviewer_id', 'granted_by', 'revoked_by'] as $key) {
                if ($row->{$key} !== null) {
                    $ids[(int) $row->{$key}] = true;
                }
            }
        }

        /*
         * THE WHOLE USER, NOT JUST THE NAME, because the screen has to say whether each reviewer
         * STILL HOLDS THE PERMISSION. A row without it grants nothing -- `authoritiesFor()` refuses
         * on the permission before it reads this table -- and an operator looking at a live row
         * beside a reviewer who cannot review would otherwise conclude the delegation is broken.
         * The pair is the control; a screen that shows half of it is a screen that misreports it.
         */
        $people = $ids === []
            ? collect()
            : User::withoutGlobalScopes()->whereIn('id', array_keys($ids))->get()->keyBy('id');

        $names = $people->map(fn (User $user): string => (string) $user->name);

        $out = [];

        foreach ($rows as $row) {
            $out[] = (object) [
                'id' => (int) $row->id,
                'reviewer_id' => (int) $row->reviewer_id,
                'reviewer_name' => $names[(int) $row->reviewer_id] ?? null,
                'holds_permission' => ($people[(int) $row->reviewer_id] ?? null) instanceof User
                    && $people[(int) $row->reviewer_id]->isAbleTo(self::PERMISSION),
                'authority' => (string) $row->authority,
                'note' => $row->note === null ? null : (string) $row->note,
                'granted_by_name' => $row->granted_by === null ? null : ($names[(int) $row->granted_by] ?? null),
                'granted_at' => $row->created_at === null ? null : Carbon::parse($row->created_at),
                'revoked_at' => $row->revoked_at === null ? null : Carbon::parse($row->revoked_at),
                'revoked_by_name' => $row->revoked_by === null ? null : ($names[(int) $row->revoked_by] ?? null),
            ];
        }

        return $out;
    }

    /** The label an operator reads for a delegation's scope. */
    public static function authorityLabel(string $authority): string
    {
        return $authority === self::AUTHORITY_ANY
            ? (string) __('Every kind of verification')
            : KycAuthority::label($authority);
    }

    private static function trimOrNull(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : mb_substr($value, 0, 255);
    }

    private static function actorId(mixed $actor): ?int
    {
        return $actor instanceof User ? (int) $actor->id : null;
    }
}
