<?php

namespace App\Support\Control;

use App\Models\PlatformMaintenanceAnnouncement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * PHASE 06 `CTRL-003` — WHAT THE PLATFORM IS TELLING ITS MERCHANTS RIGHT NOW.
 * =================================================================================================
 *
 * `CTRL-003`'s second limb: *"إعلانات صيانة"*, maintenance announcements. The table's docblock
 * carries the schema decisions; this class is the two questions asked of it — *what is live* (every
 * merchant request) and *what exists* (the operator's screen) — plus the writes, each of which
 * records a change-log entry.
 *
 * -------------------------------------------------------------------------------------------------
 * THE WINDOW IS COMPUTED IN SQL, NOT IN PHP, and that is not an optimisation.
 *
 * A PHP filter over `all()` would read every announcement the platform has ever made on every
 * merchant request. The predicate is `is_published` AND (`starts_at` is null OR `starts_at` <= now)
 * AND (`ends_at` is null OR `ends_at` >= now), which `pma_live` indexes exactly.
 *
 * `now()` IS TAKEN ONCE, at the top, and passed into both bounds. Two separate `now()` calls can
 * straddle a second, so an announcement whose window is exactly `[t, t]` could be both "not started"
 * and "already ended" in one query. A one-second window is contrived; a one-second difference
 * between two bound comparisons is the kind of thing that makes a test flaky once a month and is
 * then blamed on the test.
 *
 * -------------------------------------------------------------------------------------------------
 * THE LOCALE FALLS BACK, AND THE FALLBACK IS THE POINT.
 *
 * `textFor()` prefers the reader's language and uses the other one when the reader's is empty. An
 * Arabic merchant seeing NOTHING about tonight's outage is worse than seeing it in English, and an
 * operator writing at 2am will not always write both. `MaintenanceAnnouncementTest` asserts both
 * directions — the preference AND the fallback — because a resolver that always returned English
 * would pass a test that only checked "something was shown".
 *
 * An announcement with no title in EITHER language is skipped entirely rather than rendered as an
 * empty banner. That is the one case where showing nothing is right: there is nothing to show.
 *
 * -------------------------------------------------------------------------------------------------
 * `J45` — THE AUDIENCE IS MATCHED IN PHP, AND THAT IS A COLLATION DECISION RATHER THAN A SHORTCUT.
 *
 * The window and `is_published` stay in SQL, indexed by `pma_live`. The audience is matched over the
 * handful of rows that survive them, by `AnnouncementAudience::reaches()`. Two reasons, in order:
 *
 *   (a) **IT ADDS NO SCAN.** This class already reads every live row in order to sort urgent-first
 *       in PHP (see the note inside `live()`), so the rows are in memory either way.
 *   (b) **A SQL PREDICATE WOULD ANSWER DIFFERENTLY ON THE TWO ENGINES.** CLAUDE.md records that
 *       MySQL's default collation is case- and accent-insensitive while SQLite's `=` is not, and
 *       that SQLite's affinity hiding a real MySQL difference *"is how P01-SEC-13 survived"*. A
 *       `whereIn` over pilot-group slugs is exactly that shape. Matching in PHP with ONE
 *       normalisation on both sides removes the question instead of answering it twice.
 *
 * THE READER'S AXES COME FROM `FeatureControl::subjectAxesFor()`, which derives them from
 * `stores.created_by` and `users.plan_id`. Nothing here reads a store, plan or group from a request:
 * CLAUDE.md records a tenant predicate built from caller input as the cause of four defects.
 *
 * AND THE PRINCIPAL IS READ FROM THE `web` GUARD EXPLICITLY. `auth()->user()` is the DEFAULT guard,
 * which `CustomAuth` can leave set to `customers` or `deliveryboy` — so on such a request the
 * default guard would hand this resolver a `Customer` and `getCurrentStore()` would answer for
 * whichever store had a `created_by` equal to that customer's id. The banner is panel-only, so the
 * `web` guard is the right one and is named rather than assumed.
 *
 * -------------------------------------------------------------------------------------------------
 * READS FAIL OPEN TO "NOTHING TO SAY", AND WRITES REFUSE.
 *
 * The same asymmetry `FeatureControl` uses and for the same reason: the migration is approved for
 * development and isolated testing only, so first-party code may run against a database without the
 * table, and a banner component on every merchant page must not be able to 500 the panel. A WRITE
 * on such a database has not happened and says so.
 */
final class MaintenanceAnnouncements
{
    /**
     * The announcements a merchant should be shown now, newest first, resolved into one language.
     *
     * @param  string|null  $locale  the reader's language; the application's current one if null
     * @return array<int, array<string, mixed>>
     */
    public static function live(?string $locale = null): array
    {
        if (! self::tableExists()) {
            return [];
        }

        $locale = self::normaliseLocale($locale);

        try {
            /* ONE `now()`, BOTH BOUNDS. See the class docblock. */
            $now = Carbon::now();

            $rows = PlatformMaintenanceAnnouncement::query()
                ->where('is_published', true)
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now))
                ->orderByDesc('id')
                ->get();
        } catch (\Throwable $failure) {
            Log::warning('MaintenanceAnnouncements could not read the live announcements.', [
                'exception' => $failure->getMessage(),
            ]);

            return [];
        }

        /*
         * URGENT FIRST, THEN NEWEST, SORTED IN PHP AND NOT IN SQL.
         *
         * A merchant with two live announcements reads the top one; if the quiet one is on top
         * because it is newer, the urgent one is the one they miss. `severity` is a string and
         * `notice` sorts BEFORE `urgent` alphabetically -- the wrong way round -- so the order has
         * to be stated rather than inherited from a collation.
         *
         * THE FIRST VERSION STATED IT IN `orderByRaw()`, with the constant concatenated into the
         * SQL. It was safe -- a class constant, not input -- and it is gone anyway: CLAUDE.md
         * records a LIVE cross-tenant injection found among this codebase's dynamic raw-SQL sites,
         * and a census that whitelists static strings and treats everything else as dynamic BY
         * DEFAULT, precisely so that an unthought-of spelling is caught. Adding a sixteenth site
         * that a reader has to verify by hand, for an ordering over at most a handful of rows, is
         * the wrong trade. There is now no raw SQL in this class at all.
         *
         * `usort` IS STABLE ON PHP 8, so the `id DESC` the database applied survives inside each
         * severity group and only the grouping is decided here.
         */
        $rows = $rows->all();

        usort(
            $rows,
            fn (PlatformMaintenanceAnnouncement $a, PlatformMaintenanceAnnouncement $b): int
                => self::severityRank($a) <=> self::severityRank($b)
        );

        /*
         * `J45`. THE READER'S AXES, RESOLVED ONCE FOR THE WHOLE LIST AND NOT PER ROW.
         *
         * `null` means "no subject could be resolved", which `AnnouncementAudience::reaches()` reads
         * as *only the platform-wide announcements*. It is NOT the same as a subject with no plan.
         */
        [$readsEveryAudience, $subject] = AnnouncementAudience::readerContext();

        $live = [];

        foreach ($rows as $row) {
            if (! $readsEveryAudience && ! AnnouncementAudience::reaches(
                $row->resolvedAudienceType(),
                $row->resolvedAudienceKey(),
                $subject
            )) {
                continue;   // not this reader's announcement
            }

            $title = self::textFor($row, 'title', $locale);

            if ($title === '') {
                continue;   // nothing to show; see the class docblock
            }

            /*
             * `J47`. THE AUDIENCE IS NOT IN THIS ARRAY, AND ITS ABSENCE IS THE CONTROL.
             *
             * A merchant reading a pilot-targeted notice reads the operator's words. The axis, the
             * group slug and the membership stay internal -- "Keep internal pilot membership
             * details private unless explicitly intended for merchant disclosure". The only caller
             * is a Blade component, so a key added here would be printable from the view by
             * accident. The control IS this absent key, and it is proved by mutation rather than
             * by a method: adding `audience_type` and `audience_key` here and printing them in the
             * banner component turns the pilot case red on the slug and on the word "pilot". An
             * earlier draft also carried an inert `merchantSafeSummary` returning `''`; it was
             * deleted on review, because nothing called it and so it protected nothing.
             */
            $live[] = [
                'id' => (int) $row->getKey(),
                'title' => $title,
                'body' => self::textFor($row, 'body', $locale),
                'severity' => $row->resolvedSeverity(),
                'starts_at' => $row->starts_at,
                'ends_at' => $row->ends_at,
            ];
        }

        return $live;
    }

    /*
     * `readerContext()` USED TO LIVE HERE AND IS NOW `AnnouncementAudience::readerContext()`.
     *
     * Moved rather than duplicated, and the move is the fix for a measured defect rather than
     * tidying: this class is only ONE of three merchant-facing readers of
     * `platform_maintenance_announcements`. `App\Support\Help\MerchantAnnouncements` is the other,
     * and it serves both the merchant's durable list and `GET api/admin/announcements` -- the
     * shipped Flutter admin app. With the predicate private to this file, targeting applied to the
     * banner and to nothing else, so a notice aimed at one store reached every merchant on the
     * platform through two other doors. `TargetedAnnouncementReachesOneReaderPerClientTest`
     * reproduced that and now asserts, in source, that BOTH readers call the shared predicate.
     */

    /**
     * Every announcement, for the operator's screen, newest first — drafts and expired ones too.
     *
     * BOTH LANGUAGES ARE RETURNED SEPARATELY here, unlike `live()`. The operator's job on this
     * screen is to see which half is missing, so resolving a fallback for them would hide exactly
     * what they came to check.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function all(int $limit = 50): array
    {
        if (! self::tableExists()) {
            return [];
        }

        $now = Carbon::now();

        $rows = PlatformMaintenanceAnnouncement::query()
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();

        /*
         * `J45`. WHICH OF THESE HAVE EVER BEEN SENT, IN ONE QUERY RATHER THAN ONE PER ROW.
         *
         * The screen needs this for every row it prints -- the picker is disabled on a sent
         * announcement and says why -- so asking `audienceIsFrozen()` inside the map would be
         * fifty change-log queries to render one page. The per-row method exists for the WRITE
         * path, which has one id; this is the same question asked of a page.
         */
        $everPublished = PlatformChangeLog::subjectsWithAction(
            PlatformChangeLog::SUBJECT_ANNOUNCEMENT,
            PlatformChangeLog::ACTION_PUBLISHED,
            $rows->map(static fn (PlatformMaintenanceAnnouncement $row): string => (string) $row->getKey())->all()
        );

        return $rows
            ->map(fn (PlatformMaintenanceAnnouncement $row): array => [
                'id' => (int) $row->getKey(),
                'title_en' => (string) ($row->title_en ?? ''),
                'title_ar' => (string) ($row->title_ar ?? ''),
                'body_en' => (string) ($row->body_en ?? ''),
                'body_ar' => (string) ($row->body_ar ?? ''),
                'severity' => $row->resolvedSeverity(),
                /*
                 * `J45`. THE OPERATOR'S SCREEN GETS THE AUDIENCE AND THE MERCHANT'S BANNER DOES
                 * NOT, which is the whole of `J47` expressed as two different projections of one
                 * row. The RAW stored type is handed over rather than a validated one, so a row
                 * carrying an unrecognised value shows the operator what it actually says instead
                 * of quietly reading as `everyone` on the one screen where it could be repaired.
                 */
                'audience_type' => $row->resolvedAudienceType(),
                'audience_key' => (string) ($row->audience_key ?? ''),
                'audience_is_recognised' => AnnouncementAudience::isChoosable($row->resolvedAudienceType()),
                'starts_at' => $row->starts_at,
                'ends_at' => $row->ends_at,
                'is_published' => (bool) $row->is_published,
                /*
                 * `J45`. SENT ONCE IS SENT: the audience of an announcement merchants have already
                 * read is held, and the screen says so beside a disabled picker rather than
                 * letting the operator meet the rule as a refusal. EVER published, not currently
                 * published -- `withdraw()` is deliberately not a delete, so a withdrawn row has
                 * still been read; `audienceIsFrozen()`'s docblock carries the reasoning.
                 */
                'audience_is_frozen' => (bool) $row->is_published
                    || in_array((string) $row->getKey(), $everPublished, true),
                /*
                 * THE COMPUTED STATE, so the operator does not have to hold a published flag, two
                 * nullable timestamps and the current time in their head and work out whether a
                 * merchant can see this. The screen prints this word; the window is printed beside
                 * it, which is the other half of the same answer.
                 */
                'state' => self::stateOf($row, $now),
            ])
            ->all();
    }

    /**
     * `J45` — HAS THIS ANNOUNCEMENT ALREADY BEEN SENT, so that its audience is now history?
     *
     * THE OWNER RULING THIS ANSWERS: *"an announcement already sent is not retargetable -- the
     * setting governs admission, never retrospect."* A published announcement has already been
     * READ. Changing its audience afterwards cannot un-tell the merchants who saw it, so the row
     * would stop describing what the platform DID and start describing what it currently intends --
     * and `platform_control_changes`, the record an operator consults when somebody asks *"who was
     * told about the outage?"*, would then answer with an audience that was never the audience.
     *
     * "ALREADY SENT" MEANS *EVER PUBLISHED*, NOT *CURRENTLY PUBLISHED*, and that is the whole of
     * the definition. `withdraw()` is deliberately not a delete -- it keeps the wording "so it can
     * be published again" -- so a withdrawn row has still been read by its audience. Reading
     * `is_published` alone would leave a one-step evasion: withdraw, retarget, republish.
     *
     * TWO SOURCES, AND NEITHER IS REDUNDANT. The append-only change log's `published` action is
     * the one no withdrawal erases; the row's own `is_published` flag catches a row published out
     * of band (a seeder, a database client, a migration) that the log never saw. The log read
     * fails to "none of them" by design, so the flag is also what keeps the guard answering on a
     * database whose change log cannot be read.
     *
     * THE FREEZE IS ON THE AUDIENCE AND ON NOTHING ELSE. Wording, severity and the window stay
     * editable after publication, because an operator who cannot fix a typo in a live notice
     * writes a SECOND announcement -- and then the audience is fragmented for a reason that has
     * nothing to do with targeting.
     */
    public static function audienceIsFrozen(int $id): bool
    {
        if ($id <= 0 || ! self::tableExists()) {
            return false;
        }

        $row = PlatformMaintenanceAnnouncement::query()->find($id);

        if (! $row instanceof PlatformMaintenanceAnnouncement) {
            return false;
        }

        if ((bool) $row->is_published) {
            return true;
        }

        return PlatformChangeLog::subjectsWithAction(
            PlatformChangeLog::SUBJECT_ANNOUNCEMENT,
            PlatformChangeLog::ACTION_PUBLISHED,
            [(string) $row->getKey()]
        ) !== [];
    }

    /**
     * `J45` — would this save CHANGE who an existing announcement reaches? False if it would not.
     *
     * THE COMPARISON LIVES HERE AND NOT IN THE CONTROLLER, for one reason: `cleanAudience()` is
     * what the save would actually store, and a second copy of its rules in a handler is the
     * duplicated-figure hazard in code -- a key emptied to `null`, a type downgraded to `everyone`
     * because the key is blank, a slug normalised. A handler that re-derived those would refuse a
     * save that changes nothing, or admit one that changes something, as soon as either copy moved.
     *
     * IT ANSWERS ABOUT THE CHANGE, NOT ABOUT THE PERMISSION. `audienceIsFrozen()` is the other
     * half, and the controller asks both: a save that would not change the audience is allowed on
     * a sent announcement, which is what keeps a typo fixable while it is live.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function audienceWouldChange(array $attributes, int $id): bool
    {
        if ($id <= 0 || ! self::tableExists()) {
            return false;
        }

        $row = PlatformMaintenanceAnnouncement::query()->find($id);

        if (! $row instanceof PlatformMaintenanceAnnouncement) {
            return false;
        }

        $posted = self::cleanAudience($attributes);
        $storedKey = $row->resolvedAudienceKey();

        return $posted['audience_type'] !== $row->resolvedAudienceType()
            || (string) ($posted['audience_key'] ?? '') !== $storedKey;
    }

    /** Create or replace an announcement. Returns the row. A new one is a DRAFT. */
    public static function save(array $attributes, mixed $actor = null, ?int $id = null): PlatformMaintenanceAnnouncement
    {
        self::assertWritable();

        $clean = [
            'title_en' => self::trimOrNull($attributes['title_en'] ?? null, 160),
            'title_ar' => self::trimOrNull($attributes['title_ar'] ?? null, 160),
            'body_en' => self::trimOrNull($attributes['body_en'] ?? null, 20000),
            'body_ar' => self::trimOrNull($attributes['body_ar'] ?? null, 20000),
            'severity' => in_array($attributes['severity'] ?? null, PlatformMaintenanceAnnouncement::SEVERITIES, true)
                ? $attributes['severity']
                : PlatformMaintenanceAnnouncement::SEVERITY_NOTICE,
            'starts_at' => $attributes['starts_at'] ?? null,
            'ends_at' => $attributes['ends_at'] ?? null,
        ] + self::cleanAudience($attributes);

        $row = $id === null
            ? null
            : PlatformMaintenanceAnnouncement::query()->find($id);

        if ($row instanceof PlatformMaintenanceAnnouncement) {
            /*
             * `J45`. THE AUDIENCE OF A SENT ANNOUNCEMENT IS KEPT, AND THIS IS THE SINGLE WRITER.
             *
             * `PlatformMaintenanceController::apply()` refuses the attempt and tells the operator
             * why, which is what a person needs. This is the layer below it, and it is not
             * redundant: this method is the only way an announcement is written, so a later caller
             * -- a console command, a second screen, a seeder -- would otherwise bypass the rule
             * entirely. CLAUDE.md's `GAP-307` is the same lesson from the other side: a check that
             * lives only in a handler is a check that only that handler has.
             *
             * IT KEEPS THE STORED VALUES RATHER THAN THROWING. A caller that posts a whole row
             * back must not be made to FAIL by a field it did not mean to change -- and a throw
             * here would turn "fix a typo in a live notice" into an exception for any caller that
             * resubmits the audience it read. The operator's screen is where the attempt is named.
             */
            if (self::audienceIsFrozen((int) $row->getKey())) {
                $clean['audience_type'] = $row->resolvedAudienceType();
                $clean['audience_key'] = $row->resolvedAudienceKey() === '' ? null : $row->resolvedAudienceKey();
            }

            $before = self::snapshot($row);
            $row->fill($clean)->save();
            $after = self::snapshot($row);
        } else {
            $before = null;
            /*
             * `is_published` IS NOT IN `$clean`, SO A NEW ROW TAKES THE COLUMN DEFAULT: false. An
             * announcement is written and THEN published, deliberately -- a save that published
             * would mean a half-typed notice reaching every merchant the moment the operator
             * tabbed away.
             */
            $row = PlatformMaintenanceAnnouncement::create($clean + [
                'created_by' => self::actorId($actor),
            ]);
            $after = self::snapshot($row);
        }

        PlatformChangeLog::record(
            PlatformChangeLog::SUBJECT_ANNOUNCEMENT,
            (string) $row->getKey(),
            PlatformChangeLog::ACTION_DEFINED,
            $before,
            $after,
            $actor
        );

        return $row;
    }

    /** Publish an announcement, so merchants inside its window see it. */
    public static function publish(int $id, mixed $actor = null): bool
    {
        return self::setPublished($id, true, PlatformChangeLog::ACTION_PUBLISHED, $actor);
    }

    /**
     * Withdraw an announcement. The row and both languages are kept.
     *
     * NOT A DELETE, and that is `CTRL-004`'s shape applied here: withdrawing an announcement is
     * availability, and the words the platform published -- and when -- are the record somebody
     * asks for after an incident. The operator screen offers no delete at all for the same reason.
     */
    public static function withdraw(int $id, mixed $actor = null): bool
    {
        return self::setPublished($id, false, PlatformChangeLog::ACTION_WITHDRAWN, $actor);
    }

    // =============================================================================================
    // internals
    // =============================================================================================

    private static function setPublished(int $id, bool $published, string $action, mixed $actor): bool
    {
        self::assertWritable();

        $row = PlatformMaintenanceAnnouncement::query()->find($id);

        if (! $row instanceof PlatformMaintenanceAnnouncement) {
            return false;
        }

        $before = self::snapshot($row);

        $row->is_published = $published;
        $row->save();

        PlatformChangeLog::record(
            PlatformChangeLog::SUBJECT_ANNOUNCEMENT,
            (string) $row->getKey(),
            $action,
            $before,
            self::snapshot($row),
            $actor
        );

        return true;
    }

    /**
     * `draft` | `scheduled` | `live` | `ended`.
     *
     * FOUR WORDS BECAUSE THERE ARE FOUR SITUATIONS, and three of them look identical on a screen
     * that prints only `is_published`: an unpublished draft, a published announcement whose window
     * has not opened, and a published one whose window has closed all show nothing to a merchant.
     * An operator asking "why can't they see it" needs to be told which.
     */
    /** 0 for urgent, 1 for everything else — see the sort in `live()`. */
    private static function severityRank(PlatformMaintenanceAnnouncement $row): int
    {
        return $row->resolvedSeverity() === PlatformMaintenanceAnnouncement::SEVERITY_URGENT ? 0 : 1;
    }

    private static function stateOf(PlatformMaintenanceAnnouncement $row, Carbon $now): string
    {
        if (! $row->is_published) {
            return 'draft';
        }

        if ($row->starts_at !== null && $row->starts_at->greaterThan($now)) {
            return 'scheduled';
        }

        if ($row->ends_at !== null && $row->ends_at->lessThan($now)) {
            return 'ended';
        }

        return 'live';
    }

    /**
     * The reader's language, or the other one when the reader's is empty.
     *
     * @param  string  $field  `title` or `body`
     */
    private static function textFor(PlatformMaintenanceAnnouncement $row, string $field, string $locale): string
    {
        $preferred = trim((string) ($row->getAttribute($field . '_' . $locale) ?? ''));

        if ($preferred !== '') {
            return $preferred;
        }

        $other = $locale === 'ar' ? 'en' : 'ar';

        return trim((string) ($row->getAttribute($field . '_' . $other) ?? ''));
    }

    /**
     * `ar` or `en`, and nothing else.
     *
     * The table has two language columns, so a reader whose application locale is `fr` -- and
     * `resources/lang/` carries several -- must resolve to one of them rather than to
     * `title_fr`, which would be a null attribute and an empty banner. English is the fallback
     * because it is the column every other locale's reader is most likely to be able to read, and
     * because `PlatformContent::LOCALES` makes the same two-language choice for the official site.
     */
    private static function normaliseLocale(?string $locale): string
    {
        $locale = strtolower(trim((string) ($locale ?? app()->getLocale())));

        return str_starts_with($locale, 'ar') ? 'ar' : 'en';
    }

    /**
     * `J45`. The audience an operator chose, normalised, defaulting to the whole platform.
     *
     * NORMALISED ON THE WAY IN, which is the half that makes PHP matching safe: `reaches()`
     * normalises both sides, and the stored form is normalised too, so the question is never asked
     * of a mixed-case slug under a collation that would answer it differently from PHP.
     * `FeatureControl::normaliseKey()`'s docblock records the same rule and the reason.
     *
     * AN UNRECOGNISED TYPE IS STORED AS `everyone` RATHER THAN AS ITSELF, and this is the one place
     * the two defaults meet. `reaches()` must read an unrecognised stored value as reaching nobody,
     * because a row can arrive from an import or a database client. A WRITE is different: the
     * operator's form offers four choices, so a fifth value here is a programming error, and
     * storing it would create exactly the unreachable row the read-side rule exists to contain.
     * The controller refuses it at the form with a message; this is the defence behind that.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{audience_type: string, audience_key: ?string}
     */
    private static function cleanAudience(array $attributes): array
    {
        $type = AnnouncementAudience::normalise((string) ($attributes['audience_type'] ?? ''));

        if (! AnnouncementAudience::isChoosable($type)) {
            $type = AnnouncementAudience::EVERYONE;
        }

        if (! AnnouncementAudience::needsKey($type)) {
            return ['audience_type' => $type, 'audience_key' => null];
        }

        $key = AnnouncementAudience::normalise((string) ($attributes['audience_key'] ?? ''));

        return [
            'audience_type' => $key === '' ? AnnouncementAudience::EVERYONE : $type,
            'audience_key' => $key === '' ? null : mb_substr($key, 0, 191),
        ];
    }

    /** @return array<string, mixed> */
    private static function snapshot(PlatformMaintenanceAnnouncement $row): array
    {
        return [
            'severity' => $row->resolvedSeverity(),
            /*
             * `J45`: "Preserve tenant boundaries and auditability." Without these two keys,
             * narrowing an announcement from the whole platform to one store would leave a
             * change-log entry whose before and after are IDENTICAL -- a record that something
             * changed and not what, which is the one thing `CTRL-003`'s change log exists to stop.
             */
            'audience_type' => $row->resolvedAudienceType(),
            'audience_key' => $row->resolvedAudienceKey() === '' ? null : $row->resolvedAudienceKey(),
            'is_published' => (bool) $row->is_published,
            'starts_at' => $row->starts_at?->toDateTimeString(),
            'ends_at' => $row->ends_at?->toDateTimeString(),
        ];
    }

    private static function trimOrNull(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private static function actorId(mixed $actor): ?int
    {
        if ($actor === null) {
            $actor = auth()->user();
        }

        /*
         * `User` AND ONLY `User`. `customers` has a `type` column with `'type'` in
         * `Customer::$fillable`, and CLAUDE.md records a `Customer` typed `super admin` reaching a
         * real handler -- writing its primary key into `created_by` would make this row name a
         * `User` who had nothing to do with it. `PlatformChangeLog` makes the same distinction and
         * keeps the class name instead.
         */
        return $actor instanceof \App\Models\User ? (int) $actor->getKey() : null;
    }

    private static function assertWritable(): void
    {
        if (self::tableExists()) {
            return;
        }

        throw new \RuntimeException(
            'platform_maintenance_announcements is not present, so this announcement cannot be '
            . 'stored. Apply 2026_11_26_000300_create_platform_maintenance_announcements_table. '
            . 'Reads answer "nothing to say" on such a database by design -- the merchant banner '
            . 'must not be able to 500 the panel -- but a write refuses rather than reporting an '
            . 'announcement it did not store.'
        );
    }

    private static function tableExists(): bool
    {
        try {
            return Schema::hasTable('platform_maintenance_announcements');
        } catch (\Throwable) {
            return false;
        }
    }
}
