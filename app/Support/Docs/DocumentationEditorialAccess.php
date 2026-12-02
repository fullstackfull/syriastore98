<?php

namespace App\Support\Docs;

use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * `P03-D-04` / OWNER RULING `I10` + `I19` — WHO MAY READ THE PLATFORM'S UNRELEASED DOCUMENTATION.
 * =================================================================================================
 *
 * > `I10` / `I19` — Implement the documentation editorial workflow, **role-based reviewer
 * > permissions, delegation** and version history. The owner will assign actual people later. **Do
 * > not invent named personnel.**
 *
 * `PHASE-03-DOCS-EDITORIAL-WORKFLOW.md` §4 shipped the honest consequence of the gate it had:
 * *"the operator cannot DELEGATE documentation review to a non-operator user today. Doing so needs
 * a real permission seeded in `Utility.php::$arrPermissions`, because a gate naming an unseeded
 * permission refuses everybody — and seeding one is a product decision about who may read
 * unreleased content."* The owner made that decision. This class is it.
 *
 * -------------------------------------------------------------------------------------------------
 * THE RULE, AND WHY IT IS A CONJUNCTION RATHER THAN A PERMISSION CHECK.
 *
 *     the platform operator                                                      -> always
 *     a user who holds `Review Documentation` AND has a LIVE delegation row      -> yes
 *     anybody else                                                               -> no
 *
 * **THE CONJUNCTION IS THE SECURITY CONTROL AND NOT BELT-AND-BRACES.** The workflow document's own
 * reason for gating on identity is still true: *"A merchant creates their own roles through the
 * product, so any permission name is substantially self-assignable."* A merchant can mint a role,
 * tick `Review Documentation` and grant it to themselves — `Utility::addNewData()` creates the
 * Permission row on every login and the role editor is a merchant-facing screen. So gating on the
 * permission ALONE would hand every merchant on the platform the right to read the platform's
 * unreleased content, which is the opposite of what seeding it was for.
 *
 * The delegation is the half a merchant cannot forge: `documentation_reviewers` has **no
 * merchant-facing writer anywhere in the application**, only `delegate()` below behind the
 * operator's own gate. Neither half grants anything alone, and
 * `DocumentationDelegationTest` drives all four combinations rather than the two that look
 * interesting.
 *
 * -------------------------------------------------------------------------------------------------
 * THE OPERATOR LIMB COMES FIRST, AND REVERSING THE TWO IS A LOCKOUT RATHER THAN A TIGHTENING.
 *
 * There is no super-admin bypass in this codebase: the platform operator holds no Laratrust role,
 * so `isAbleTo()` ALONE REFUSES THEM. CLAUDE.md records `App\Http\Middleware\FinancePermission`
 * getting this order wrong once already, for six unseeded finance names. `@can()` and
 * `$user->can()` are worse than wrong here — `permissions_as_gates => false` makes both ALWAYS
 * FALSE, so a gate written with either refuses everybody including the operator.
 *
 * `UserPolicy::isOperator()` AND NOT A SECOND SPELLING OF IT. It is `strtolower(rtrim($type, ' '))`,
 * matching MySQL's PAD SPACE: a TRAILING space is ignored by the engine and a LEADING one is not,
 * so `' super admin'` is a non-operator to the database and must be one here too. A second spelling
 * is how `PlatformOperatorOnly` once came to admit `' super admin'` while every other check refused
 * it.
 *
 * `instanceof User` FIRST, AND THE ORDER IS THE CONTROL. `UserPolicy::isOperator()` takes `$actor`
 * untyped and reads `$actor->type`, and `customers` HAS a `type` column with `'type'` in
 * `Customer::$fillable` — so a registration path that mass-assigns request input decides its value.
 * CLAUDE.md records a `Customer` typed `super admin` reaching a real handler and disabling a plan.
 *
 * -------------------------------------------------------------------------------------------------
 * READS FAIL CLOSED. THIS IS THE OPPOSITE OF THE ANNOUNCEMENT RESOLVERS AND THE DIFFERENCE MATTERS.
 *
 * `MaintenanceAnnouncements` answers "nothing to say" on a database without its table, because a
 * banner must not be able to 500 the panel. Here the question is *may this person read unreleased
 * content*, so a table that cannot be read answers **no**: the migration is dev-and-test only, and
 * on a database without it the product behaves exactly as it did before `I19` — operator-only,
 * which is a working state and a safe one. A delegation that silently worked without its table
 * would be an availability control failing open.
 *
 * NO MODEL CLASS, ON THE MERITS, WITH THE CENSUS AS A SECOND REASON — the call
 * `App\Support\Help\MerchantAnnouncements` made and recorded. There is no Eloquent surface to want:
 * no relationship, no route-model binding, no model event, and this class is the only door to the
 * table. CLAUDE.md names both acceptable responses to its model census and this is the second of
 * them; the two it forbids — making a new model `Cachable` to stay off the exception list, or hiding
 * it in a subdirectory — are not what this is.
 */
final class DocumentationEditorialAccess
{
    private const TABLE = 'documentation_reviewers';

    /**
     * MAY READ UNPUBLISHED DOCUMENTATION. Seeded in `Utility.php::$arrPermissions`.
     *
     * The name is the ROLE the process document describes, not the screen it unlocks: §3.1's blank
     * rows are *"Documentation owner"* and *"Arabic reviewer"*, and both review. A permission named
     * after the screen would have to be renamed the first time the screen moved.
     */
    public const PERMISSION_REVIEW = 'Review Documentation';

    /**
     * MAY RECORD AN APPROVAL OR A REQUEST FOR CHANGES.
     *
     * SEPARATE FROM READING, DELIBERATELY. The process has a reviewer who reads the Arabic and an
     * approver who merges the change, and they are different rows in §3.1 — so a delegate can be
     * given reading without being given the authority to record a verdict. Collapsing the two would
     * make "let somebody check the Arabic" and "let somebody sign it off" one grant.
     */
    public const PERMISSION_APPROVE = 'Approve Documentation';

    /** A delegation for both languages. */
    public const LOCALE_ANY = '*';

    /** @var array<int, string> what `delegate()` accepts */
    public const LOCALES = ['ar', 'en', self::LOCALE_ANY];

    // =============================================================================================
    // the gate
    // =============================================================================================

    /**
     * May this principal open the editorial screen and preview an unpublished article?
     *
     * @param  string|null  $locale  when given, the delegation must cover this language
     */
    public static function allows(mixed $actor, ?string $locale = null): bool
    {
        if (! $actor instanceof User) {
            return false;       // see the class docblock on `instanceof` first
        }

        if (UserPolicy::isOperator($actor)) {
            return true;        // the operator limb FIRST -- see the class docblock
        }

        /*
         * BOTH HALVES, AND THE PERMISSION IS ASKED FIRST ONLY BECAUSE IT IS CHEAPER. Neither order
         * changes the answer: this is a conjunction, and the class docblock sets out why it has to
         * be one.
         */
        if (! $actor->isAbleTo(self::PERMISSION_REVIEW)) {
            return false;
        }

        return self::hasLiveDelegation((int) $actor->getKey(), $locale);
    }

    /**
     * May this principal RECORD a review decision?
     *
     * The same conjunction with the second permission. An operator may always; a delegate needs
     * `Approve Documentation` on top of the delegation that lets them read.
     */
    public static function allowsApproval(mixed $actor, ?string $locale = null): bool
    {
        if (! $actor instanceof User) {
            return false;
        }

        if (UserPolicy::isOperator($actor)) {
            return true;
        }

        if (! $actor->isAbleTo(self::PERMISSION_APPROVE)) {
            return false;
        }

        return self::hasLiveDelegation((int) $actor->getKey(), $locale);
    }

    /**
     * Has this user an unrevoked delegation covering `$locale`?
     *
     * A `*` GRANT COVERS EVERY LANGUAGE AND A LANGUAGE GRANT COVERS ONLY ITS OWN. Asked with
     * `$locale === null` the question is "any language at all", which is what the SCREEN needs —
     * a reviewer delegated for the Arabic should see the list — while a PREVIEW of one article
     * passes the article's own locale, so an Arabic reviewer cannot open an English draft.
     */
    public static function hasLiveDelegation(int $userId, ?string $locale = null): bool
    {
        if ($userId <= 0 || ! self::tableExists()) {
            return false;       // fail CLOSED -- see the class docblock
        }

        try {
            return DB::table(self::TABLE)
                ->where('reviewer_id', $userId)
                ->whereNull('revoked_at')
                ->when(
                    $locale !== null,
                    fn ($q) => $q->whereIn('locale', [self::normaliseLocale($locale), self::LOCALE_ANY])
                )
                ->exists();
        } catch (\Throwable $failure) {
            Log::warning('DocumentationEditorialAccess could not read the delegations.', [
                'reviewer_id' => $userId,
                'exception' => $failure->getMessage(),
            ]);

            return false;       // fail CLOSED
        }
    }

    // =============================================================================================
    // the operator's writes
    // =============================================================================================

    /**
     * Delegate review to a user, for one language or both. Returns the row id, or null.
     *
     * **NO NAME IS INVENTED ANYWHERE IN THIS METHOD.** It takes a `users.id` the operator chose at
     * run time and an optional note in the operator's own words. The ruling says *"The owner will
     * assign actual people later. Do not invent named personnel"*, so there is no default reviewer,
     * no seeded row and no placeholder.
     *
     * THE CANDIDATE MUST ALREADY EXIST AND MUST NOT BE A CUSTOMER. `User::find()` and nothing else:
     * `users` is not in `config/tenancy.php`'s `scoped_models`, so no global scope narrows this —
     * which is correct here, because a delegate is a platform-level grant and not a tenant row — and
     * the refusal is therefore explicit rather than inherited.
     *
     * ONE LIVE GRANT PER USER AND LOCALE, ENFORCED HERE AND NOT BY AN INDEX. The identity is
     * `(reviewer_id, locale, revoked_at)` and MySQL treats each NULL as distinct, so a unique index
     * over those three columns would permit any number of live grants. An existing live grant is
     * REUSED (its note refreshed) rather than duplicated, so the history stays readable.
     */
    public static function delegate(
        int $reviewerId,
        string $locale = self::LOCALE_ANY,
        mixed $actor = null,
        ?string $note = null
    ): ?int {
        self::assertWritable();

        $locale = self::normaliseLocale($locale);

        if (! in_array($locale, self::LOCALES, true)) {
            return null;
        }

        $reviewer = User::find($reviewerId);

        if (! $reviewer instanceof User) {
            return null;
        }

        $existing = DB::table(self::TABLE)
            ->where('reviewer_id', $reviewerId)
            ->where('locale', $locale)
            ->whereNull('revoked_at')
            ->first();

        $now = Carbon::now();

        if ($existing !== null) {
            DB::table(self::TABLE)->where('id', $existing->id)->update([
                'note' => self::trimOrNull($note, 255),
                'updated_at' => $now,
            ]);

            return (int) $existing->id;
        }

        return (int) DB::table(self::TABLE)->insertGetId([
            'reviewer_id' => $reviewerId,
            'locale' => $locale,
            'granted_by' => self::actorId($actor),
            'note' => self::trimOrNull($note, 255),
            'revoked_at' => null,
            'revoked_by' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Revoke a delegation. The row is KEPT and stamped.
     *
     * NOT A DELETE, and that is `CTRL-004`'s shape applied here: who could read the platform's
     * unreleased content, and between which dates, is the question asked after a leak, and a delete
     * answers it with silence. The operator screen offers no delete at all.
     */
    public static function revoke(int $delegationId, mixed $actor = null): bool
    {
        self::assertWritable();

        $row = DB::table(self::TABLE)->where('id', $delegationId)->whereNull('revoked_at')->first();

        if ($row === null) {
            return false;
        }

        DB::table(self::TABLE)->where('id', $delegationId)->update([
            'revoked_at' => Carbon::now(),
            'revoked_by' => self::actorId($actor),
            'updated_at' => Carbon::now(),
        ]);

        return true;
    }

    /**
     * Every delegation, live and revoked, newest first — for the operator's screen.
     *
     * THE REVOKED ONES ARE INCLUDED AND FLAGGED, because that is the half the record exists for.
     * A screen that showed only live grants would answer "nobody" after a revocation, which is the
     * same answer as "nobody was ever delegated" and a different fact.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(int $limit = 100): array
    {
        if (! self::tableExists()) {
            return [];
        }

        $rows = DB::table(self::TABLE)->orderByDesc('id')->limit(max(1, $limit))->get();

        /*
         * THE NAMES ARE RESOLVED IN ONE QUERY, not one per row. There is no foreign key and no
         * Eloquent relationship here by design, so the join is explicit -- and a per-row
         * `User::find()` would be the N+1 this screen would otherwise ship with.
         */
        $names = $rows->isEmpty()
            ? collect()
            : DB::table('users')
                ->whereIn('id', $rows->pluck('reviewer_id')->filter()->unique()->all())
                ->pluck('name', 'id');

        return $rows->map(fn (object $row): array => [
            'id' => (int) $row->id,
            'reviewer_id' => (int) $row->reviewer_id,
            /*
             * THE NAME COMES FROM THE `users` ROW AND IS NOT STORED HERE, which is the opposite
             * choice from `documentation_review_records`. A delegation is about a LIVE account --
             * the operator needs to know who can read unreleased content right now, and a
             * denormalised name would go stale the moment somebody is renamed. A review DECISION is
             * historical and must still name its author when the account is gone, so that table
             * keeps the name. The two tables answer different questions.
             */
            'reviewer_name' => (string) ($names[$row->reviewer_id] ?? ''),
            'locale' => (string) $row->locale,
            'note' => (string) ($row->note ?? ''),
            'granted_at' => $row->created_at,
            'revoked_at' => $row->revoked_at,
            'is_live' => $row->revoked_at === null,
        ])->values()->all();
    }

    // =============================================================================================
    // internals
    // =============================================================================================

    /** `ar`, `en` or `*`. Anything else is returned as given so `delegate()` can refuse it. */
    private static function normaliseLocale(?string $locale): string
    {
        $locale = strtolower(trim((string) $locale));

        if ($locale === '' || $locale === self::LOCALE_ANY) {
            return self::LOCALE_ANY;
        }

        /* A REGIONAL TAG RESOLVES TO ITS LANGUAGE: `ar_SY` and `ar-SY` are the Arabic delegation.
           `TimelineMoment` asks Carbon for `ar_SY` precisely because a Syrian reader needs it, so
           that spelling reaches this class through an application locale. */
        return str_starts_with($locale, 'ar') ? 'ar' : (str_starts_with($locale, 'en') ? 'en' : $locale);
    }

    private static function trimOrNull(?string $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /**
     * `User` AND ONLY `User`.
     *
     * `customers` has a `type` column with `'type'` in `Customer::$fillable`, and CLAUDE.md records
     * a `Customer` typed `super admin` reaching a real handler -- writing its primary key into
     * `granted_by` would make this row name a `users` row that had nothing to do with it.
     */
    private static function actorId(mixed $actor): ?int
    {
        if ($actor === null) {
            $actor = auth('web')->user();
        }

        return $actor instanceof User ? (int) $actor->getKey() : null;
    }

    private static function assertWritable(): void
    {
        if (self::tableExists()) {
            return;
        }

        throw new \RuntimeException(
            'documentation_reviewers is not present, so this delegation cannot be stored. Apply '
            . '2026_12_02_000500_create_documentation_editorial_tables. The GATE fails CLOSED on '
            . 'such a database -- operator-only, which is how the product behaved before I19 and is '
            . 'a safe state -- but a write refuses rather than reporting a delegation it did not '
            . 'store.'
        );
    }

    private static function tableExists(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }
}
