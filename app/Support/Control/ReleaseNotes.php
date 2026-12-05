<?php

namespace App\Support\Control;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * PHASE 06 `CTRL-003` / OWNER RULING `J46` — WHAT CHANGED IN THE PRODUCT, AS A MERCHANT READS IT.
 * =================================================================================================
 *
 * > `J46` — Preserve an operator audit-oriented change record **and** provide a separate
 * > merchant-readable release-notes surface where required by the original plan.
 *
 * `CTRL-003`'s third limb is *"سجل تغييرات"*, a change log, and it has two defensible readings.
 * `platform_control_changes` is the first — the operator's audit record of platform-control changes,
 * append-only at the Eloquent boundary. **This is the second**, and the owner ruled for both rather
 * than for one: the engineering recommendation said *"it is a different product rather than an
 * extension of this one"*, which the ruling turns into the design. Two surfaces, two stores, one
 * arrow between them.
 *
 * THE TWO SURFACES, SIDE BY SIDE, because confusing them is the only way to get this wrong:
 *
 *     platform_control_changes   the OPERATOR's record. Who switched what, when. Append-only at the
 *                                model boundary; no merchant reads a row of it, ever.
 *     platform_release_notes     the MERCHANT's reading. Editorial copy about a release, in both
 *                                languages, written first and published second.
 *
 * Every write here records an entry THERE, through `PlatformChangeLog::SUBJECT_RELEASE_NOTE`. The
 * direction is one-way on purpose: the audit record covers the release notes, and the release notes
 * never read the audit record, so neither surface can quietly become the other.
 *
 * -------------------------------------------------------------------------------------------------
 * NO MODEL CLASS, ON THE MERITS, WITH THE CENSUS AS A SECOND REASON.
 *
 * On the merits: there is no Eloquent surface to want. No relationship is traversed, no route-model
 * binding exists (the id arrives in the POST body, as it does for an announcement), no model event
 * is needed, and ONE class is the only door to the table — which removes the raw-write/Eloquent-read
 * divergence CLAUDE.md records as three measured false readings, because there is no model layer to
 * serve a pre-write row at all.
 *
 * The second reason, stated rather than hidden: `tests/Unit/Tenancy/ClaudeMdCachableModelClaimTest`
 * re-measures the file count and the `Cachable` exception list in `app/Models/` against CLAUDE.md's
 * prose on every run, so a file added there requires an edit to that paragraph in the same change.
 * CLAUDE.md names both acceptable responses — ask the integrator for the edit, or choose a
 * `DB::table()` service on the merits and record the census as the second reason — and names the two
 * that are not: making a new model `Cachable` to stay off the exception list, or hiding it in a
 * subdirectory. `App\Support\Help\MerchantAnnouncements` made the same call for the same pair of
 * reasons and is the local precedent.
 *
 * ONE `DB::table()` STATEMENT PER QUESTION, AND THE QUESTIONS ARE COUNTED. `RawQueryTenancyInventoryTest`
 * and `BuilderRawQueryVisibilityTest` both census builder use, so each statement here is one a
 * reader can verify: there is no raw SQL, no `selectRaw`, no `orderByRaw` and no string
 * concatenation into a predicate anywhere in this class.
 *
 * -------------------------------------------------------------------------------------------------
 * READS FAIL OPEN TO "NOTHING TO SAY", AND WRITES REFUSE.
 *
 * `MaintenanceAnnouncements`' asymmetry verbatim, and for the same reason: the migration is approved
 * for development and isolated testing only, so first-party code genuinely runs against databases
 * without the table. A merchant screen that 500s over release notes is a worse outcome than one
 * that shows none; a WRITE on such a database has not happened and says so.
 *
 * -------------------------------------------------------------------------------------------------
 * NO AUDIENCE, AND UNDER `J47` THAT IS A DECISION.
 *
 * `J45` gave maintenance announcements a plan/store/pilot audience. These have none. A maintenance
 * announcement says what is HAPPENING to the platform, so "only the affected stores" is a real
 * audience. A release note says what the PRODUCT now does, and one shown to some merchants and not
 * others tells its recipients that a feature exists for a subset — internal operational targeting
 * leaking through a publication channel, which is what `J47` keeps private. A merchant who does not
 * have a feature is told about it by `MerchantFeatureExplanations`, in terms of their own account.
 *
 * THE LOCALE FALLS BACK, the same way and for the same reason as the announcement resolver: an
 * Arabic merchant reading NOTHING about a release is worse than reading it in English, and an
 * operator will not always write both halves. A note with no title in EITHER language is skipped
 * rather than rendered as an empty row — the one case where showing nothing is right.
 */
final class ReleaseNotes
{
    private const TABLE = 'platform_release_notes';

    /** The documentation front matter's own cap (`GAP-108`), borrowed so the two agree. */
    public const MAX_VERSION_LABEL = 40;

    /** How many notes any one caller gets. A merchant list, not an archive export. */
    public const MAX_LIMIT = 100;

    // =============================================================================================
    // reading
    // =============================================================================================

    /**
     * What a merchant may read: published notes, newest release first.
     *
     * NEWEST BY `released_at` AND THEN BY `id`, not by `id` alone. The date is the operator's own
     * statement about when the change reached merchants, and an operator writing up three releases
     * on one afternoon would otherwise have them listed in typing order. `id DESC` is the
     * tie-break, so two notes with the same date (or both with none) still have a stable order
     * rather than whatever the engine happens to return.
     *
     * A NULL `released_at` SORTS LAST, STATED EXPLICITLY RATHER THAN LEFT TO THE ENGINE. MySQL sorts
     * NULL first ascending and SQLite agrees — but `ORDER BY released_at DESC` puts NULLs LAST on
     * both, and the sort is done in PHP here anyway so neither engine's collation or NULL ordering
     * is in the answer. CLAUDE.md records SQLite hiding a real MySQL difference as how P01-SEC-13
     * survived; this is one fewer place to find out.
     *
     * @return list<array<string, mixed>>
     */
    public static function published(?string $locale = null, int $limit = self::MAX_LIMIT): array
    {
        return self::resolve(self::rows(true, $limit), $locale, false);
    }

    /**
     * Every note, for the operator's screen: drafts too, and both languages unresolved.
     *
     * BOTH LANGUAGES SEPARATELY, unlike `published()`. The operator's job on their screen is to see
     * which half is missing, and the merchant resolver falls back from one language to the other —
     * so resolving for the operator would hide exactly what they came to check.
     * `MaintenanceAnnouncements::all()` makes the same split for the same stated reason.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(int $limit = self::MAX_LIMIT): array
    {
        return self::resolve(self::rows(false, $limit), null, true);
    }

    // =============================================================================================
    // writing -- every one of these records a change-log entry
    // =============================================================================================

    /**
     * Create or replace a note. Returns its id. A NEW NOTE IS A DRAFT.
     *
     * `is_published` IS NOT IN THE WRITTEN SET, deliberately, exactly as the announcement writer
     * leaves it to the column default: a save that published would mean a half-written release note
     * reaching every merchant the moment the operator tabbed away.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function save(array $attributes, mixed $actor = null, ?int $id = null): ?int
    {
        self::assertWritable();

        $clean = [
            'version_label' => self::trimOrNull($attributes['version_label'] ?? null, self::MAX_VERSION_LABEL),
            'title_en' => self::trimOrNull($attributes['title_en'] ?? null, 160),
            'title_ar' => self::trimOrNull($attributes['title_ar'] ?? null, 160),
            'body_en' => self::trimOrNull($attributes['body_en'] ?? null, 20000),
            'body_ar' => self::trimOrNull($attributes['body_ar'] ?? null, 20000),
            'released_at' => self::timestampOrNull($attributes['released_at'] ?? null),
            'updated_at' => Carbon::now(),
        ];

        $existing = $id === null ? null : self::row($id);

        if ($existing !== null) {
            $before = self::snapshot($existing);

            DB::table(self::TABLE)->where('id', $id)->update($clean);

            $after = self::snapshot(self::row($id));
            $key = (int) $id;
        } else {
            $before = null;

            $key = (int) DB::table(self::TABLE)->insertGetId($clean + [
                'created_by' => self::actorId($actor),
                'created_at' => Carbon::now(),
            ]);

            $after = self::snapshot(self::row($key));
        }

        PlatformChangeLog::record(
            PlatformChangeLog::SUBJECT_RELEASE_NOTE,
            (string) $key,
            PlatformChangeLog::ACTION_DEFINED,
            $before,
            $after,
            $actor
        );

        return $key;
    }

    /** Publish a note, so merchants can read it. */
    public static function publish(int $id, mixed $actor = null): bool
    {
        return self::setPublished($id, true, PlatformChangeLog::ACTION_PUBLISHED, $actor);
    }

    /**
     * Withdraw a note. The row and both languages are kept.
     *
     * NOT A DELETE, and that is `CTRL-004`'s shape applied here as it is to an announcement: what
     * the platform told its merchants about a release, and when, is the record somebody asks for
     * afterwards. The operator screen offers no delete at all for the same reason.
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

        $row = self::row($id);

        if ($row === null) {
            return false;
        }

        $before = self::snapshot($row);

        DB::table(self::TABLE)->where('id', $id)->update([
            'is_published' => $published,
            'updated_at' => Carbon::now(),
        ]);

        PlatformChangeLog::record(
            PlatformChangeLog::SUBJECT_RELEASE_NOTE,
            (string) $id,
            $action,
            $before,
            self::snapshot(self::row($id)),
            $actor
        );

        return true;
    }

    /**
     * The rows, published-only or all.
     *
     * @return list<object>
     */
    private static function rows(bool $onlyPublished, int $limit): array
    {
        if (! self::tableExists()) {
            return [];
        }

        $limit = max(1, min($limit, self::MAX_LIMIT));

        try {
            return DB::table(self::TABLE)
                ->when($onlyPublished, fn ($q) => $q->where('is_published', true))
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->all();
        } catch (\Throwable $failure) {
            /* LOGGED RATHER THAN SWALLOWED, then answered as "nothing to say". */
            Log::warning('ReleaseNotes could not read the release notes.', [
                'exception' => $failure->getMessage(),
            ]);

            return [];
        }
    }

    private static function row(int $id): ?object
    {
        if (! self::tableExists()) {
            return null;
        }

        return DB::table(self::TABLE)->where('id', $id)->first();
    }

    /**
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    private static function resolve(array $rows, ?string $locale, bool $forOperator): array
    {
        /*
         * NEWEST RELEASE FIRST, SORTED IN PHP. See `published()`'s docblock: the engine's NULL
         * ordering and the `released_at` comparison stay out of the answer, and `usort` is stable
         * on PHP 8 so the `id DESC` the database applied survives as the tie-break.
         */
        usort($rows, static function (object $a, object $b): int {
            $left = self::timestampOrNull($a->released_at ?? null);
            $right = self::timestampOrNull($b->released_at ?? null);

            if ($left === null && $right === null) {
                return 0;       // both undated; the database's `id DESC` stands
            }

            if ($left === null) {
                return 1;       // an undated note sorts after a dated one
            }

            if ($right === null) {
                return -1;
            }

            return $right <=> $left;
        });

        $out = [];

        foreach ($rows as $row) {
            if ($forOperator) {
                $out[] = [
                    'id' => (int) $row->id,
                    'version_label' => (string) ($row->version_label ?? ''),
                    'title_en' => (string) ($row->title_en ?? ''),
                    'title_ar' => (string) ($row->title_ar ?? ''),
                    'body_en' => (string) ($row->body_en ?? ''),
                    'body_ar' => (string) ($row->body_ar ?? ''),
                    'released_at' => self::timestampOrNull($row->released_at ?? null),
                    'is_published' => (bool) $row->is_published,
                    /* THE COMPUTED WORD, so the operator does not hold a flag and a date in their
                       head and work out whether a merchant can read this. */
                    'state' => ((bool) $row->is_published) ? 'published' : 'draft',
                ];

                continue;
            }

            $resolved = self::normaliseLocale($locale);
            $title = self::textFor($row, 'title', $resolved);

            if ($title === '') {
                continue;   // nothing to show; see the class docblock
            }

            /*
             * `created_by` IS NOT IN THIS PAYLOAD. Who at the platform wrote a release note is the
             * operator's business, and `MerchantAnnouncements` drops the same column for the same
             * reason. Nor is `is_published`: a merchant only ever receives published notes, so the
             * flag would be a constant `true` on every row and an invitation to filter on it.
             */
            $out[] = [
                'id' => (int) $row->id,
                'version_label' => (string) ($row->version_label ?? ''),
                'title' => $title,
                'body' => self::textFor($row, 'body', $resolved),
                'released_at' => self::timestampOrNull($row->released_at ?? null),
            ];
        }

        return $out;
    }

    /**
     * The reader's language, or the other one when the reader's half is empty.
     *
     * @param  string  $field  `title` or `body`
     */
    private static function textFor(object $row, string $field, string $locale): string
    {
        $preferred = trim((string) ($row->{$field . '_' . $locale} ?? ''));

        if ($preferred !== '') {
            return $preferred;
        }

        $other = $locale === 'ar' ? 'en' : 'ar';

        return trim((string) ($row->{$field . '_' . $other} ?? ''));
    }

    /**
     * `ar` or `en`, and nothing else.
     *
     * The table has two language columns, so a reader whose application locale is `fr` — and
     * `resources/lang/` carries several — must resolve to one of them rather than to `title_fr`,
     * which would be a null attribute and an empty row.
     */
    private static function normaliseLocale(?string $locale): string
    {
        $locale = strtolower(trim((string) ($locale ?? app()->getLocale())));

        return str_starts_with($locale, 'ar') ? 'ar' : 'en';
    }

    /**
     * WHAT THE CHANGE LOG RECORDS, AND WHAT IT DELIBERATELY DOES NOT.
     *
     * The publication state, the date and whether each language has a title — not the PROSE.
     * `platform_control_changes` is the operator's audit record, not a second copy of the editorial
     * copy: snapshotting the body would put a release note's full text, twice, in an append-only
     * table that can never be corrected. What an audit reader needs is "it was published on the
     * 3rd and the Arabic was still missing", and that is exactly what this carries.
     *
     * @return array<string, mixed>
     */
    private static function snapshot(?object $row): array
    {
        if ($row === null) {
            return [];
        }

        return [
            'version_label' => (string) ($row->version_label ?? ''),
            'released_at' => self::timestampOrNull($row->released_at ?? null)?->toDateTimeString(),
            'is_published' => (bool) $row->is_published,
            'has_english' => trim((string) ($row->title_en ?? '')) !== '',
            'has_arabic' => trim((string) ($row->title_ar ?? '')) !== '',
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

    /**
     * A stored or posted timestamp as a `Carbon`, or null.
     *
     * The query builder hands back whatever the driver stored — a string on both MySQL and SQLite —
     * and the posted value is `datetime-local`'s `Y-m-d\TH:i`. A value that cannot be parsed reads
     * as null rather than throwing: a release note with no date is a supported state, and a
     * malformed one must not take the merchant's list down.
     */
    private static function timestampOrNull(mixed $value): ?Carbon
    {
        if ($value === null || $value === '' || $value === false) {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        try {
            return Carbon::parse((string) $value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * `User` AND ONLY `User`.
     *
     * `customers` has a `type` column with `'type'` in `Customer::$fillable`, and CLAUDE.md records
     * a `Customer` typed `super admin` reaching a real handler — writing its primary key into
     * `created_by` would make this row name a `users` row that had nothing to do with it.
     * `MaintenanceAnnouncements::actorId()` makes the same distinction.
     */
    private static function actorId(mixed $actor): ?int
    {
        if ($actor === null) {
            $actor = auth('web')->user();
        }

        return $actor instanceof \App\Models\User ? (int) $actor->getKey() : null;
    }

    private static function assertWritable(): void
    {
        if (self::tableExists()) {
            return;
        }

        throw new \RuntimeException(
            'platform_release_notes is not present, so this release note cannot be stored. Apply '
            . '2026_12_02_000200_create_platform_release_notes_table. Reads answer "nothing to say" '
            . 'on such a database by design -- a merchant screen must not 500 over release notes -- '
            . 'but a write refuses rather than reporting a note it did not store.'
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
