<?php

namespace App\Support\Control;

use App\Models\PlatformControlChange;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * PHASE 06 `CTRL-003` — THE ONE DOOR EVERY PLATFORM-CONTROL CHANGE IS RECORDED THROUGH.
 * =================================================================================================
 *
 * *"سياسات عامة وإعلانات صيانة وسجل تغييرات"* — public policies, maintenance announcements and a
 * change log. `DECISION-ID-REGISTER.md:251`. This class is the third limb; the other two are named
 * in `database/migrations/2026_11_26_000200_create_platform_control_changes_table.php`'s docblock
 * and in `docs/development/phase-6/PHASE-06-FEATURE-CONTROL.md`.
 *
 * WHY IT TAKES AN OPTIONAL ACTOR INSTEAD OF READING `auth()`. `AuditLog::record()`'s own docblock
 * records the same decision for the same reason: a change made from a console command, a seeder or a
 * queued job has no authenticated user, and a recorder that could only see `auth()` would silently
 * log those as nobody. Passing the actor also lets a caller record the SUBJECT of a change where
 * that differs from the person making it — the divergence that produced the `assignPlan()` defect
 * in `PHASE-06-SAAS-LIFECYCLE-FINDINGS.md` §4.
 *
 * WHY IT NEVER THROWS. A change log that can refuse a change is a change log that can stop the
 * platform being controlled. `FeatureControl` writes the flag FIRST and records SECOND, so a
 * recorder failure costs a log entry and not an availability decision — and the failure is logged
 * at `warning` rather than swallowed, which is the balance `ModuleAvailability` struck for its own
 * fail-open branch after a review found it silent.
 *
 * THE COST OF THAT CHOICE, STATED: a change can therefore be made and not recorded. The alternative
 * — refusing the change — means a database hiccup could leave a feature switched on that an operator
 * is trying to switch off, and for a kill switch that is the worse failure. If the owner wants the
 * stricter contract, it is a one-line change here and an owner decision, not an engineering default.
 */
final class PlatformChangeLog
{
    public const SUBJECT_FEATURE_FLAG = 'feature_flag';
    public const SUBJECT_FEATURE_TARGET = 'feature_flag_target';
    public const SUBJECT_PILOT_GROUP = 'pilot_group';

    /**
     * `CTRL-003`'s own second limb, logged through its own third limb.
     *
     * A maintenance announcement is platform control in exactly the sense §06-H means: the
     * operator publishes words to every tenant, and "who said that, and when did it go up" is the
     * question asked afterwards. Its `subject_key` is the announcement's id as a string rather
     * than a slug, because an announcement has no name — and `PlatformControlChange`'s own
     * docblock explains why the log must survive the thing it records, so the id is kept even when
     * the row is not. (Nothing deletes one: `MaintenanceAnnouncements::withdraw()` unpublishes.)
     */
    public const SUBJECT_ANNOUNCEMENT = 'announcement';

    /**
     * `CTRL-003`'s THIRD limb read the SECOND way, logged through the first reading of itself.
     *
     * Owner ruling `J46` keeps this table as *"an operator audit-oriented change record"* AND asks
     * for *"a separate merchant-readable release-notes surface"*. `platform_release_notes` is that
     * surface, and every write to it records an entry here — so the operator's audit record covers
     * the release notes, and the release notes never read the audit record. One arrow, deliberately,
     * so neither surface becomes the other.
     *
     * WHY THE RELEASE NOTES ARE NOT A COLUMN ON THIS TABLE, which is the obvious first draft: a
     * `merchant_visible` flag here would make an APPEND-ONLY audit table carry editorial copy that
     * somebody has to be able to rewrite before publishing. `PlatformControlChange` throws on
     * `updating` precisely so that cannot happen, so the flag would have been a contradiction
     * rather than a shortcut. The migration's docblock has the full reasoning.
     *
     * Its `subject_key` is the note's id as a string, for `SUBJECT_ANNOUNCEMENT`'s reason verbatim:
     * a release note has no name, and the log must survive the thing it records.
     */
    public const SUBJECT_RELEASE_NOTE = 'release_note';

    public const SUBJECTS = [
        self::SUBJECT_FEATURE_FLAG,
        self::SUBJECT_FEATURE_TARGET,
        self::SUBJECT_PILOT_GROUP,
        self::SUBJECT_ANNOUNCEMENT,
        self::SUBJECT_RELEASE_NOTE,
    ];

    public const ACTION_DEFINED = 'defined';
    public const ACTION_ENABLED = 'enabled';
    public const ACTION_DISABLED = 'disabled';
    public const ACTION_ROLLOUT_CHANGED = 'rollout_changed';
    public const ACTION_TARGET_ADDED = 'target_added';
    public const ACTION_TARGET_WITHDRAWN = 'target_withdrawn';
    public const ACTION_MEMBER_ADDED = 'member_added';
    public const ACTION_MEMBER_REMOVED = 'member_removed';

    /**
     * An announcement's own two, and they are NOT `enabled`/`disabled` reused.
     *
     * Reusing those was the first draft and is worse than it looks: the change-log screen prints
     * one word per action, and "Released to every store" above an announcement's id is nonsense,
     * while a shared label would have to be vague enough to fit both and would then describe
     * neither. Two constants and two labels cost nothing; a feed an operator cannot read after an
     * incident is the whole thing `CTRL-003`'s change log exists to avoid.
     */
    public const ACTION_PUBLISHED = 'published';
    public const ACTION_WITHDRAWN = 'withdrawn';

    public const ACTIONS = [
        self::ACTION_DEFINED,
        self::ACTION_ENABLED,
        self::ACTION_DISABLED,
        self::ACTION_ROLLOUT_CHANGED,
        self::ACTION_TARGET_ADDED,
        self::ACTION_TARGET_WITHDRAWN,
        self::ACTION_MEMBER_ADDED,
        self::ACTION_MEMBER_REMOVED,
        self::ACTION_PUBLISHED,
        self::ACTION_WITHDRAWN,
    ];

    /**
     * Record one change. Returns the entry, or null when it could not be written.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public static function record(
        string $subjectType,
        string $subjectKey,
        string $action,
        ?array $before = null,
        ?array $after = null,
        mixed $actor = null,
        ?string $note = null
    ): ?PlatformControlChange {
        try {
            /*
             * MEMBERSHIP IS GUARDED HERE AND NOT BY THE COLUMN. The migration's docblock records
             * why the columns are plain strings (an enum needs a migration to extend, and
             * production's non-strict sql_mode truncates rather than refuses). An unknown value
             * is still WRITTEN -- it is logged and kept, not dropped -- because losing the record
             * of a change is worse than recording one whose vocabulary a later reader has to
             * look up.
             */
            if (! in_array($subjectType, self::SUBJECTS, true)) {
                Log::warning('PlatformChangeLog recorded an unknown subject type.', [
                    'subject_type' => $subjectType,
                    'subject_key' => $subjectKey,
                    'action' => $action,
                ]);
            }

            if (! in_array($action, self::ACTIONS, true)) {
                Log::warning('PlatformChangeLog recorded an unknown action.', [
                    'subject_type' => $subjectType,
                    'subject_key' => $subjectKey,
                    'action' => $action,
                ]);
            }

            [$actorId, $actorName] = self::resolveActor($actor);

            return PlatformControlChange::create([
                'subject_type' => $subjectType,
                'subject_key' => $subjectKey,
                'action' => $action,
                'before' => $before,
                'after' => $after,
                'actor_id' => $actorId,
                'actor_name' => $actorName,
                'note' => $note === null ? null : mb_substr($note, 0, 255),
            ]);
        } catch (\Throwable $failure) {
            Log::warning('PlatformChangeLog could not record a platform control change.', [
                'subject_type' => $subjectType,
                'subject_key' => $subjectKey,
                'action' => $action,
                'exception' => $failure->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The entries for one subject, newest first.
     *
     * @return \Illuminate\Support\Collection<int, PlatformControlChange>
     */
    public static function forSubject(string $subjectType, string $subjectKey, int $limit = 50): \Illuminate\Support\Collection
    {
        return PlatformControlChange::query()
            ->where('subject_type', $subjectType)
            ->where('subject_key', $subjectKey)
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * Which of these subjects have EVER had this action recorded against them.
     *
     * ONE QUERY FOR A PAGE OF SUBJECTS, and the shape is chosen for the caller `J45` gave it:
     * `MaintenanceAnnouncements` asks *"has this announcement ever been published"* once per row of
     * the operator's screen, and `forSubject()` per row would be fifty queries returning rows
     * nobody reads. It answers EXISTENCE and returns no entries, because a caller that only needs
     * to know whether something happened should not be handed a payload it then has to filter.
     *
     * `forSubject()` CANNOT ANSWER THIS QUESTION SAFELY, which is the real reason this exists
     * rather than a loop over it: `forSubject()` takes a LIMIT and orders newest-first, so a
     * subject with more recent entries than the limit would hide the older `published` row and the
     * question would answer *"never"* about something that had been published fifty edits ago.
     * A `whereIn` existence query has no such horizon.
     *
     * IT FAILS CLOSED-TO-NOTHING, like every other read here: an unreadable log answers "none of
     * them" and logs. A caller that uses this as a GUARD must therefore carry its own second
     * source for the live state -- `MaintenanceAnnouncements::audienceIsFrozen()` reads the row's
     * own `is_published` flag as well, and its docblock records why.
     *
     * @param  list<string>  $subjectKeys
     * @return list<string>  the subset that carries the action, in no particular order
     */
    public static function subjectsWithAction(string $subjectType, string $action, array $subjectKeys): array
    {
        $subjectKeys = array_values(array_unique(array_map(static fn ($key): string => (string) $key, $subjectKeys)));

        if ($subjectKeys === []) {
            return [];
        }

        try {
            return PlatformControlChange::query()
                ->where('subject_type', $subjectType)
                ->where('action', $action)
                ->whereIn('subject_key', $subjectKeys)
                ->distinct()
                ->pluck('subject_key')
                ->map(static fn ($key): string => (string) $key)
                ->all();
        } catch (\Throwable $failure) {
            Log::warning('PlatformChangeLog could not read which subjects carry an action.', [
                'subject_type' => $subjectType,
                'action' => $action,
                'exception' => $failure->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Every entry of one KIND, newest first, whatever subject it names.
     *
     * `forSubject()` answers "what has happened to THIS flag"; this answers "what has happened to
     * announcements". The distinction is not academic: an announcement has no name — its
     * `subject_key` is its row id — so a screen about announcements cannot ask by key, and asking
     * `recent()` instead would put feature-flag rollouts on it, where every row the operator reads
     * is one they have to decide is irrelevant.
     *
     * Ordered by `id` for the reason `recent()` records: several changes made in one request share
     * a timestamp to the second, and `created_at DESC` then returns them in whatever order the
     * database chooses.
     *
     * @return \Illuminate\Support\Collection<int, PlatformControlChange>
     */
    public static function forSubjectType(string $subjectType, int $limit = 50): \Illuminate\Support\Collection
    {
        return PlatformControlChange::query()
            ->where('subject_type', $subjectType)
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * The platform-wide feed, newest first.
     *
     * ORDERED BY `id` AND NOT BY `created_at`. Several changes made in one request share a
     * timestamp to the second, and `created_at DESC` would then return them in an order the
     * database chooses — so a screen would show "rollout changed to 50%" above "flag defined".
     * The index on `created_at` is still the right one for a date filter; it is the TIE that `id`
     * breaks.
     *
     * @return \Illuminate\Support\Collection<int, PlatformControlChange>
     */
    public static function recent(int $limit = 50): \Illuminate\Support\Collection
    {
        return PlatformControlChange::query()
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * @return array{0: int|null, 1: string|null}
     */
    private static function resolveActor(mixed $actor): array
    {
        if ($actor === null) {
            $actor = auth()->user();
        }

        if ($actor instanceof User) {
            return [(int) $actor->getKey(), self::nameOf($actor)];
        }

        /*
         * A BARE ID IS ACCEPTED, AND IS LOOKED UP RATHER THAN STORED NAMELESS. A console command
         * that knows only an id would otherwise write a row no human can read.
         */
        if (is_int($actor) || (is_string($actor) && ctype_digit($actor))) {
            $found = User::withoutGlobalScopes()->find((int) $actor);

            return [(int) $actor, $found instanceof User ? self::nameOf($found) : null];
        }

        /*
         * ANY OTHER PRINCIPAL -- a `Customer`, a `DeliveryBoy` -- IS RECORDED WITHOUT AN ID.
         * CLAUDE.md records that `users.type` and `customers.type` are different columns on
         * different tables, and that a `Customer` typed `super admin` passed a gate that read
         * `->type` without asking what class it was. Writing a `Customer`'s primary key into
         * `actor_id` would make the log say a User did it. The class name is kept instead, because
         * "a Customer reached this" is itself worth seeing in a change log.
         */
        if (is_object($actor)) {
            return [null, 'non-user principal: ' . $actor::class];
        }

        return [null, null];
    }

    private static function nameOf(User $user): ?string
    {
        $name = trim((string) ($user->getAttribute('name') ?? ''));

        if ($name !== '') {
            return mb_substr($name, 0, 191);
        }

        $email = trim((string) ($user->getAttribute('email') ?? ''));

        return $email === '' ? null : mb_substr($email, 0, 191);
    }
}
