<?php

namespace App\Support\Control;

use App\Models\PlatformFeatureFlagTarget;

/**
 * PHASE 06 `CTRL-003` / OWNER RULING `J45` — WHO AN ANNOUNCEMENT IS FOR, AND WHO IT IS NOT.
 * =================================================================================================
 *
 * > `J45` — Support platform-wide maintenance announcements and authorized audience targeting.
 * > Preserve tenant boundaries and auditability.
 *
 * The shipped behaviour was platform-wide with no targeting, and the engineering recommendation was
 * to keep it. The owner answered the other way, so this class is the axis. The migration
 * `2026_12_02_000100_add_audience_to_platform_maintenance_announcements_table` carries the schema
 * reasoning and quotes the earlier decision it supersedes.
 *
 * -------------------------------------------------------------------------------------------------
 * THE VOCABULARY IS `CTRL-001`'S, REUSED AND NOT RESTATED.
 *
 * `CTRL-001` is *"تفعيل الميزات حسب الباقات والمتاجر والمجموعات التجريبية"* — plan, store, pilot
 * group — and `PlatformFeatureFlagTarget::TARGET_TYPES` already spells those three. `AXES` below is
 * that constant, by reference rather than by copy, and
 * `MaintenanceAnnouncementAudienceTest::test_the_audience_axes_are_exactly_the_feature_control_target_types`
 * asserts the equality in both directions. CLAUDE.md records what a duplicated figure costs when
 * nothing checks it; a duplicated VOCABULARY is the same hazard with a worse failure, because a
 * `pilot_group` target and a `pilot-group` audience would both look correct in isolation.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SUBJECT IS DERIVED, NEVER SUPPLIED.
 *
 * `reaches()` takes a `$subject` array — `['store' => ?int, 'plan' => ?string, 'groups' => string[]]`
 * — and that array comes from `FeatureControl::subjectAxesFor()`, which reads `stores.created_by`
 * and `users.plan_id` out of the database. CLAUDE.md records that a tenant predicate built from
 * caller-supplied input *"is not a tenant check — it only compares the caller's own two values"*,
 * and names four defects produced by exactly that. Nothing in this class or its callers reads a
 * store, plan or group from a request.
 *
 * -------------------------------------------------------------------------------------------------
 * A NULL SUBJECT MATCHES `everyone` AND NOTHING ELSE, WHICH IS THE OPPOSITE OF THE HOUSE DEFAULT.
 *
 * `config/tenancy.php` sets `null_tenant => 'open'`, so when no tenant resolves the global scope
 * adds **no predicate at all** — CLAUDE.md's warning that a handler relying on the scope is
 * unprotected for any principal that does not resolve a tenant. A targeting resolver must fail the
 * other way: an unresolved subject is told only what the platform is telling everybody. Handing a
 * targeted announcement to a principal whose audience could not be computed is the same mistake
 * wearing an announcement instead of a row.
 *
 * -------------------------------------------------------------------------------------------------
 * TWO DEFAULTS, AND THEY DIFFER ON PURPOSE.
 *
 * | stored `audience_type` | reaches |
 * |---|---|
 * | `everyone`, `''`, `null` | everybody |
 * | `plan` / `store` / `pilot_group` with a matching key | that subject |
 * | anything else | **nobody** |
 *
 * The empty case predates the field: a row written before `J45` expressed no audience and the
 * opinion it did not express was "the whole platform", so reading it as "nobody" would silently
 * withdraw every announcement the platform has ever published. The unrecognised case is the
 * opposite, because somebody meant something and we cannot tell what —
 * `PlatformFeatureFlagTarget`'s own docblock already rules that *"an unrecognised type never
 * matches"* in either direction, and the alternative is a truncated column shouting at every
 * merchant on the platform. `DocumentationStatus` makes the same pair of choices for the same
 * stated reason, and both halves are asserted here rather than left as prose.
 *
 * -------------------------------------------------------------------------------------------------
 * `J47` RUNS THROUGH THIS CLASS, SO IT SAYS SO.
 *
 * > `J47` — Keep internal pilot membership details private unless explicitly intended for merchant
 * > disclosure.
 *
 * A pilot-targeted announcement is the operator deliberately speaking to a group, so the WORDS are
 * intended for disclosure. The TARGETING is not. Nothing in this class is rendered to a merchant:
 * `MaintenanceAnnouncements::live()` returns the resolved title, body, severity and window and
 * **never the audience**, and the test asserts the slug and the word "pilot" are both absent from a
 * targeted merchant's banner.
 *
 * **THE CONTROL IS THE ABSENT KEY, AND THERE WAS BRIEFLY A METHOD PRETENDING TO BE ONE.** A
 * `merchantSafeSummary` returning `''` stood here, documented as *"a method rather than an
 * omission"*. It was deleted on review of this diff: nothing called it, so it protected nothing,
 * and an inert thing that looks like a control is the hazard CLAUDE.md records as a null-safe `?->`
 * that *"was dead code"* while the vendored line beside it took a page down. What actually stops
 * the audience reaching a merchant is that `live()`'s array has no audience key — proved by
 * mutation: adding the two keys and printing them in the banner component turns the pilot case red
 * on the slug and on the word "pilot".
 *
 * WHAT THIS CANNOT HIDE, SAID PLAINLY RATHER THAN LEFT TO BE DISCOVERED: a merchant who receives a
 * notice their neighbour did not can infer that *some* audience applied to them. That inference is
 * inherent in targeting and no implementation removes it; what is removable, and is removed, is
 * learning the AXIS, the GROUP NAME or the membership list. The operator screen says so at the point
 * of choosing a pilot audience, because the person choosing is the one who should know.
 */
final class AnnouncementAudience
{
    /** The whole platform. The default, and what an empty stored value means. */
    public const EVERYONE = 'everyone';

    /** `CTRL-001`'s three axes, by reference to the table that already spells them. */
    public const PLAN = PlatformFeatureFlagTarget::TYPE_PLAN;
    public const STORE = PlatformFeatureFlagTarget::TYPE_STORE;
    public const PILOT_GROUP = PlatformFeatureFlagTarget::TYPE_PILOT_GROUP;

    /** @var array<int, string> the three targeting axes, exactly as feature control spells them */
    public const AXES = PlatformFeatureFlagTarget::TARGET_TYPES;

    /** @var array<int, string> every audience an operator may choose */
    public const ALL = [self::EVERYONE, self::PLAN, self::STORE, self::PILOT_GROUP];

    /**
     * Does an announcement with this audience reach this subject?
     *
     * @param  string|null  $type     the stored `audience_type`
     * @param  string|null  $key      the stored `audience_key`
     * @param  array{store: ?int, plan: ?string, groups: array<int, string>}|null  $subject
     *                                the reader's derived axes, or null when none could be resolved
     */
    public static function reaches(?string $type, ?string $key, ?array $subject): bool
    {
        $type = self::normalise((string) $type);

        /* The empty default. See the table in the class docblock. */
        if ($type === '' || $type === self::EVERYONE) {
            return true;
        }

        if ($subject === null) {
            return false;       // fail closed; see the class docblock on `null_tenant`
        }

        $key = self::normalise((string) $key);

        if ($key === '') {
            /*
             * A TARGETED AUDIENCE WITH NO KEY NAMES NOBODY, and that is the honest answer rather
             * than a fallback to the platform. An operator who chose "one store" and left the box
             * empty has an announcement that reaches no merchant -- which the operator screen
             * refuses at the form, so this limb is the defence for a row written another way.
             */
            return false;
        }

        return match ($type) {
            self::STORE => $subject['store'] !== null && $key === (string) $subject['store'],
            self::PLAN => $subject['plan'] !== null && $key === self::normalise((string) $subject['plan']),
            self::PILOT_GROUP => in_array($key, array_map(
                static fn ($group) => self::normalise((string) $group),
                $subject['groups'] ?? []
            ), true),
            /*
             * UNRECOGNISED NEVER MATCHES, in either direction -- it cannot reach anybody and it
             * cannot be read as the platform. `PlatformFeatureFlagTarget::matches()` has the same
             * `default => false` for the same reason.
             */
            default => false,
        };
    }

    /** Is this a type an operator may choose? Used by the write path's validation. */
    public static function isChoosable(?string $type): bool
    {
        return in_array(self::normalise((string) $type), self::ALL, true);
    }

    /**
     * Does this audience name a subject, i.e. does it need a key?
     *
     * `everyone` is the only audience that names nothing, so this is the one question the form and
     * the writer both have to ask and it is asked in one place.
     */
    public static function needsKey(?string $type): bool
    {
        return self::normalise((string) $type) !== self::EVERYONE;
    }

    /**
     * WHO IS READING: whether they read every audience, and the axes to match them on if not.
     *
     * THE ONE ANSWER BOTH READERS ASK FOR, AND IT LIVES HERE BECAUSE THERE ARE THREE DOORS.
     * `platform_maintenance_announcements` is read by `MaintenanceAnnouncements::live()` (the
     * transient banner on every panel page) and by `MerchantAnnouncements::feed()` (the merchant's
     * durable list AND `GET api/admin/announcements`, the shipped Flutter admin app). The targeting
     * was first built into the banner alone, which left a notice aimed at one store reaching every
     * merchant on the platform through the other two — **measured**, by
     * `TargetedAnnouncementReachesOneReaderPerClientTest`, before this method existed.
     *
     * So the predicate is SHARED rather than copied, which is the rule CLAUDE.md states for the
     * storefront: *"the storefront's shared predicate is `ApiController::resolveStoreCustomer()` —
     * reuse it rather than copying the check"*. Two classes that each compute the audience correctly
     * today will drift, and the drift arrives as one client disagreeing with another about what the
     * platform announced — the exact failure `SUPPORT-002` built a single reader to prevent.
     *
     * TWO RETURN VALUES AND NOT A SENTINEL SUBJECT, because "reads everything" is a different KIND
     * of answer from "these are my axes", and encoding it as a magic array is how a fake subject
     * leaks into a comparison written for a real one.
     *
     * THREE PRINCIPALS AND THREE ANSWERS, because collapsing them is how a targeted announcement
     * reaches the wrong person:
     *
     *   - **THE PLATFORM OPERATOR READS EVERY AUDIENCE.** They wrote the announcements, and
     *     `getCurrentStore()` answers a hardcoded literal `1` for `type === 'super admin'` — so
     *     resolving an operator through the normal path would silently hand them STORE 1's plan and
     *     pilot memberships, a tenant they may not even own. `PlatformMaintenanceController`'s own
     *     docblock records that same literal as the reason it resolves no store at all.
     *   - **A MERCHANT GETS THE AXES OF THE STORE THEY ARE WORKING IN**, derived from the database by
     *     `FeatureControl::subjectAxesFor()`.
     *   - **ANYBODY ELSE GETS `null`**, i.e. platform-wide announcements only. That covers a merchant
     *     with no store (CLAUDE.md records that as a supported product state), a non-`User` on the
     *     `web` guard, and nobody signed in at all.
     *
     * THE `web` GUARD IS NAMED, NEVER DEFAULTED — **FOR THE PRINCIPAL *AND* FOR THE STORE, WHICH
     * IS A CORRECTION RATHER THAN A RESTATEMENT.** `auth()->user()` reads the DEFAULT guard, which
     * `CustomAuth` sets from a token's TOKENABLE CLASS — so on an `api/admin` request carrying a
     * shopper's or a driver's token the default guard is `customers` or `deliveryboy`, and a
     * defaulted read would hand this resolver a `Customer` whose primary key `getCurrentStore()`
     * would then look up in `stores.created_by`. CLAUDE.md records exactly that confusion storing
     * ticket uploads in a folder no store's id is part of.
     *
     * This paragraph claimed that in its first form and the method did it for the PRINCIPAL ONLY:
     * `auth('web')->user()`, and then a bare `getCurrentStore()`, which reads `auth()->user()` —
     * the default guard, the very read the sentence disclaims. So the axes could be derived from a
     * principal that is not the one just resolved. The id is passed now, which makes the helper
     * read NO guard at all: `getCurrentStore($user->id)` is `User::find($id)` and then that user's
     * own `current_store`.
     *
     * **NOT EXPLOITABLE WHEN FOUND, AND THE MEASUREMENT IS WHY IT IS HARDENING RATHER THAN A
     * FINDING:** `CustomAuth`'s tokenable branch calls `auth('customers')->login()`,
     * `auth()->login()` or `auth('deliveryboy')->login()` and **no `shouldUse()`**, so the default
     * guard is `web` on every production path, and a non-`User` is refused by the `instanceof`
     * above before any store is resolved. `MaintenanceAnnouncementAudienceTest::test_the_reader_context_takes_its_store_from_the_web_principal`
     * builds the divergence deliberately and was RED against the bare call — store 3 where store 2
     * was the `web` principal's.
     *
     * @return array{0: bool, 1: array{store: int, plan: ?string, groups: array<int, string>}|null}
     */
    public static function readerContext(): array
    {
        $user = auth('web')->user();

        if (! $user instanceof \App\Models\User) {
            return [false, null];
        }

        if (\App\Policies\UserPolicy::isOperator($user)) {
            return [true, null];
        }

        /*
         * THE ID IS PASSED, so the helper reads no guard at all. See the docblock.
         *
         * WHAT IT COSTS, RECORDED RATHER THAN LEFT FOR A LATER PERFORMANCE PASS TO FIND: handed an
         * id the helper looks the user up by key instead of reading the already-authenticated
         * instance, so this reader -- which the banner component runs on every panel page -- adds
         * one cached model lookup per render. `User` is `Cachable`, so under the suite's array store
         * it is memory and under production's `database` store it is a cache-table read. Accepted on
         * the merits: the alternative is reading `current_store` here and falling back to the
         * helper, which copies the helper's PRECEDENCE into a second place for one query, and
         * CLAUDE.md's whole account of this codebase's defects is duplicated decisions drifting.
         *
         * **AND THE PER-RENDER FIGURE IS TWO, NOT ONE, WHICH THIS SENTENCE COULD NOT SAY ALONE.**
         * `WorkspacePreferences::storeId()` makes the same call with the same justification, and
         * `resources/views/layouts/app.blade.php` runs BOTH on every panel page: its own `@php`
         * block calls `WorkspacePreferences::get(RAIL)` and it renders `<x-ss.maintenance-notice />`,
         * whose `@php` calls `MaintenanceAnnouncements::live()`, which calls this method. Each
         * docblock was true about itself and the two together were read as the cost; corrected
         * 2026-12-02 by an independent review. The number that matters to a reader asking what the
         * named-guard fix costs per render is the SUM, so it is stated in both places and in
         * neither alone -- which is the duplicated-figure rule turned the other way up: a figure
         * about a WHOLE cannot be stated by one of its parts.
         */
        $storeId = getCurrentStore($user->id);

        return [false, FeatureControl::subjectAxesFor(empty($storeId) ? null : (int) $storeId)];
    }

    /**
     * The stored form of an audience type, or `everyone` when it is empty.
     *
     * ONE NORMALISATION USED ON BOTH SIDES, which is `FeatureControl::normaliseKey()`'s own stated
     * rule: *"a key normalised on only one of them is worse than no normalisation at all"*, because
     * MySQL's default collation is case-insensitive and SQLite's `=` is not, so `Early-Access` and
     * `early-access` would be ONE group in production and TWO under the suite. Every comparison in
     * this class runs through `normalise()` on both sides, and the write path stores the normalised
     * form, so the two engines cannot disagree.
     */
    public static function normalise(string $value): string
    {
        return strtolower(trim($value));
    }
}
