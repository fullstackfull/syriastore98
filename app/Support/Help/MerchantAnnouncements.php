<?php

namespace App\Support\Help;

use App\Support\Control\AnnouncementAudience;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * PHASE 06 `SUPPORT-002` — «وإعلانات للويب وFlutter» : THE ANNOUNCEMENT, AS THE MERCHANT SEES IT.
 * =================================================================================================
 *
 * `SUPPORT-002` is *"مساعدة سياقية وإعلانات للويب وFlutter"* — contextual help and announcements, for
 * the web **and** Flutter (`DECISION-ID-REGISTER.md` §2, the SUPPORT table, row 2). `ContextualHelp`
 * is the first clause; this is the second.
 *
 * -------------------------------------------------------------------------------------------------
 * THIS IS NOT A SECOND ANNOUNCEMENT SYSTEM. IT IS THE SECOND READER OF `CTRL-003`'s.
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` recorded `SUPPORT-002` as NOT IMPLEMENTED with "no
 * announcement table, model, route or view". That was true when measured and is now PART stale:
 * `CTRL-003` shipped platform maintenance announcements — the table
 * `platform_maintenance_announcements`, `App\Support\Control\MaintenanceAnnouncements`, the operator
 * screen `platform/maintenance`, and `<x-ss.maintenance-notice />` included from the merchant
 * layout.
 *
 * So the division of ownership, stated once here because every other file in this slice assumes it:
 *
 *     CTRL-003  owns the STORE, the operator's WRITES, and the transient in-panel BANNER.
 *     SUPPORT-002 owns DELIVERY TO THE MERCHANT on both clients: a durable list in the panel and
 *                 `GET api/admin/announcements` for the Flutter admin app.
 *
 * `ARCH-002` forbids a parallel engine, and a second table would have been exactly that. **This
 * class adds no table, no model and no write path.** It is a read over `CTRL-003`'s table, and it is
 * the ONE read both merchant clients go through — which is what stops the web and the app from
 * drifting, the half of the requirement that names Flutter explicitly.
 *
 * NO MODEL CLASS, AND THE REASON IS A TEST RATHER THAN A PREFERENCE. `CTRL-003`'s
 * `PlatformMaintenanceAnnouncement` lives in `app/Models/`, and
 * `tests/Unit/Tenancy/ClaudeMdCachableModelClaimTest` re-measures the file count and the
 * `Cachable` exception list in that directory against CLAUDE.md's prose on every run. A workstream
 * that may not edit CLAUDE.md therefore may not add a file to `app/Models/` either. The query
 * builder has no such coupling, and this class holds exactly ONE `DB::table()` statement for that
 * reason — `RawQueryTenancyInventoryTest` counts them.
 *
 * NO AUDIENCE, AND THAT IS A READING OF THE DECISION RATHER THAN A SHORTCUT. `CTRL-003`'s migration
 * declined to invent plan/store/pilot targeting because *"إعلانات صيانة"* names none.
 * `SUPPORT-002`'s text names none either — it names the two CLIENTS, not an audience. So "announce
 * to one plan first" stays an owner question; building it here would be inventing a requirement
 * twice over.
 *
 * -------------------------------------------------------------------------------------------------
 * SUPERSEDED 2026-12-02 BY OWNER RULING `J45`, AND THE PARAGRAPH ABOVE IS KEPT BECAUSE IT WAS RIGHT.
 *
 * > `J45` -- Support platform-wide maintenance announcements and authorized audience targeting.
 * > Preserve tenant boundaries and auditability.
 *
 * The owner question that paragraph correctly declined to answer has been answered the other way, so
 * the axis is instructed rather than invented. It is left unedited so a reader can see the ruling
 * arrive instead of finding the reasoning quietly deleted.
 *
 * **AND THIS CLASS WAS THE HALF THAT LEAKED.** The targeting was built into `CTRL-003`'s banner
 * first. This class is a SEPARATE reader in a separate namespace serving TWO of the three merchant
 * doors -- the durable list at `merchant-announcements` and `GET api/admin/announcements`, the
 * shipped Flutter admin app -- and it held its own query with no audience predicate, so a notice
 * aimed at one store reached every merchant on the platform through both.
 * `TargetedAnnouncementReachesOneReaderPerClientTest` reproduced that against the unfixed code and
 * now asserts, in source, that both readers call ONE predicate:
 * `AnnouncementAudience::readerContext()` plus `AnnouncementAudience::reaches()`. CLAUDE.md states
 * the rule for the storefront's equivalent -- *"reuse it rather than copying the check"* -- and the
 * reason is this class's own: two correct copies drift, and the drift is the web and the app
 * disagreeing about what the platform announced, which is what a single reader exists to prevent.
 *
 * THE AUDIENCE IS MATCHED, NEVER RETURNED. `J47` keeps internal pilot membership private, so the
 * payload below carries no `audience_type` and no `audience_key` -- a key added "for the app to
 * filter on" would put a group slug on a merchant's device, and the API test asserts its absence
 * over the ENCODED response rather than over the array, because a nested key hides from
 * `array_keys()`.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT A MERCHANT MUST NEVER SEE. This is the whole design of the two methods below.
 *
 * `CTRL-003` keeps the operator's INTENT (`is_published`) apart from the WINDOW (`starts_at`,
 * `ends_at`), which yields four states. A banner only ever shows one of them. A durable LIST is the
 * new surface, so it has to decide about the rest:
 *
 *     draft      NEVER — a half-typed notice must not reach anybody.
 *     scheduled  NEVER — `CTRL-003` built this state so an announcement could be written on Monday
 *                and appear on Thursday; showing it on Monday throws that away.
 *     live       both methods.
 *     ended      `feed()` only, flagged `is_live => false`.
 *
 * AND `ended` IS THE ONLY REASON THE LIST EXISTS BESIDE THE BANNER: a merchant who was away during
 * the window has no other way to learn what the platform said. A banner is transient by
 * construction, and "the merchant did not happen to be logged in" is not a reason for the platform's
 * own record of an outage to be unreachable.
 *
 * -------------------------------------------------------------------------------------------------
 * `now()` IS TAKEN ONCE. Two separate `now()` calls can straddle a second, so a window of exactly
 * `[t, t]` could be both "not started" and "already ended" in one query — `CTRL-003` records the
 * same decision, and a one-second difference between two bound comparisons is the kind of thing
 * that makes a test flaky once a month and is then blamed on the test.
 *
 * THE WINDOW IS IN SQL AND THE SEVERITY ORDER IS IN PHP. `pma_live` indexes
 * `(is_published, starts_at, ends_at)` exactly, and the alternative to a PHP sort is an
 * `orderByRaw()` with a constant concatenated into it — a sixteenth dynamic-raw-SQL site for a sort
 * over at most a hundred rows, which CLAUDE.md's census makes the wrong trade. `usort` is stable on
 * PHP 8, so the `id DESC` the database applied survives inside each severity group.
 *
 * READS FAIL OPEN TO "NOTHING TO SAY". `CTRL-003`'s migration is approved for development and
 * isolated database testing only, so first-party code genuinely runs against databases without the
 * table — and a merchant panel that 500s over an announcement is a worse outcome than one that
 * misses it. There is no write path here at all, so there is no asymmetry to state: the operator's
 * screen is `CTRL-003`'s and refuses on such a database itself.
 *
 * NOTHING HERE IS TENANT DATA. The table has no `store_id`, the announcement is the platform's, and
 * the payload deliberately drops `created_by` — who wrote it is the operator's business.
 * `MerchantAnnouncementFeedTest` asserts the absent column and the absent keys rather than arguing
 * it, and the API test requires two different merchants to receive byte-identical payloads.
 */
final class MerchantAnnouncements
{
    private const TABLE = 'platform_maintenance_announcements';

    /**
     * The two severities `CTRL-003` stores.
     *
     * `PlatformMaintenanceAnnouncement::SEVERITIES` is the owner of this vocabulary and is on
     * `CTRL-003`'s branch, not this one, so it cannot be referenced from here yet. The pair is
     * restated rather than guessed: the migration gives `severity` a column DEFAULT of `notice`,
     * which `MerchantAnnouncementFeedTest` reads off the real schema.
     *
     * ANYTHING UNRECOGNISED READS AS `notice`, the quieter of the two, and that direction is
     * deliberate: a truncated or corrupted value shouting "urgent" at every merchant on the
     * platform is the worse outcome, and a severity has no security meaning to fail closed over.
     */
    public const SEVERITY_NOTICE = 'notice';

    public const SEVERITY_URGENT = 'urgent';

    public const SEVERITIES = [self::SEVERITY_NOTICE, self::SEVERITY_URGENT];

    /**
     * HOW MANY ROWS A CALLER CAN BE SERVED AT MOST.
     *
     * The Flutter app sends a page size and `SUPPORT-002`'s endpoint is on `custom.auth` like every
     * other `api/admin` route, so the number is caller-supplied. Capped rather than trusted: this
     * is not a tenancy question — there is no tenant column to leak across — it is the ordinary one
     * of a merchant asking for every announcement the platform has ever made in one response.
     *
     * **IT CAPS THE ROWS SERVED AND NEVER THE ROWS READ, AND THAT SENTENCE IS A FIX RATHER THAN A
     * CLARIFICATION.** It was `->limit($limit)` in SQL with the audience filtered afterwards — see
     * `rows()` for what that cost and why the number is not the window.
     *
     * **IT IS A CEILING ON WHAT A CALLER MAY ASK FOR AND NOT WHAT A SCREEN SHOULD ASK FOR, AND BOTH
     * DOORS READ IT AS THE SECOND THING.** See `SCREENFUL` below.
     *
     * PUBLIC, so the tests that pin the window can NAME it rather than restate it: CLAUDE.md's rule
     * is that a duplicated figure is only safe if something checks it, and
     * `TargetedAnnouncementReachesOneReaderPerClientTest` had `100` written out under a comment
     * saying it must equal this constant. Read-only, and `test_every_public_entry_point_into_a_reader_is_classified`
     * enumerates public METHODS, so this adds no unclassified way into the store — but a merchant-facing
     * file that READS it does emit a `MerchantAnnouncements::MAX_LIMIT` token, which that file's
     * audience-filtered-entry-point case would refuse. That is the census being broad on purpose;
     * `Tests\Support\ScansDeclaredStoreReaders::tokensIn()` discloses it.
     */
    public const MAX_LIMIT = 100;

    /**
     * WHAT A SCREEN ASKS FOR WHEN IT ASKS FOR NOTHING: one page of the merchant's own list.
     *
     * BOTH DOORS USED TO ASK FOR THE CAP, which is what `MAX_LIMIT` is NOT for. `rows()` returns
     * early only once `$wanted` rows have been KEPT, so asking for a hundred means the scan keeps
     * reading pages until it has a hundred of THIS reader's — and on a platform whose published
     * history is longer than one page and whose announcements are not all platform-wide that is
     * several queries per request, rising to the `MAX_SCAN` ceiling and its log line once per
     * request per merchant. Measured on a four-page history a quarter of it platform-wide: the panel
     * door read the table FIVE times (four its own, one the layout banner's) and now reads it twice;
     * `GET api/admin/announcements` read it twice and now reads it once.
     *
     * ONE CONSTANT FOR BOTH DOORS AND NOT A NUMBER IN EACH, which is why it is `feed()`'s own
     * default rather than a literal in two controllers: the panel calls `feed($locale)` and the app
     * door passes `null` when the app sent no `limit`, so neither names a figure that could drift
     * from the other. It also keeps the two merchant-facing files from naming a member of this class
     * at all — see the note on `MAX_LIMIT`.
     *
     * WHAT IT COSTS, STATED RATHER THAN LEFT FOR THE OWNER QUESTION TO CARRY: the durable list now
     * ends at a screenful with no pagination and no marker — the same silent truncation `GAP-1300`
     * closed for the audience case, at a different bound. `GAP-1301` records it beside the
     * `MAX_SCAN` residual, and it is the same owner question (`J420`): paginate the list, age
     * published announcements out, or accept the bound. Today the table ships empty, so no merchant
     * has a screenful of their own to lose.
     */
    public const SCREENFUL = 20;

    /**
     * HOW MANY ROWS ONE EXECUTION OF THE QUERY READS.
     *
     * `MAX_LIMIT`, so a platform whose whole published history fits in one page costs exactly the
     * one query this class cost before `rows()` learnt to page.
     *
     * **THAT SENTENCE USED TO READ *"every platform, for years"* AND IT WAS WRONG IN THE DIRECTION
     * THAT HID A COST.** The condition is on the platform's TOTAL published rows, not on one
     * merchant's: `feed()` is cumulative and nothing prunes it, so the first page stops being the
     * whole history at a hundred rows across the platform — which `J45` makes arrive sooner, because
     * a per-store notice is cheaper to write than a platform-wide one. Past that, the number of
     * pages read depends on what FRACTION of the newest rows this reader is the audience for, and
     * the fraction is not something a reader can see. `SCREENFUL` is what keeps the common case to
     * one page; this constant only decides how big a page is.
     */
    private const PAGE = self::MAX_LIMIT;

    /**
     * HOW DEEP THE SCAN MAY GO BEFORE IT GIVES UP: ten pages.
     *
     * A BOUND IS NEEDED AND IT IS NOT FREE, so both halves are stated. Without one a reader walks
     * the whole table one page at a time — a self-inflicted outage on the merchant panel for a table
     * nobody prunes. With one, a merchant's own announcement that sits deeper than `MAX_SCAN` rows
     * of platform history is not found, which is the suppression `rows()` fixes, returning at a
     * thousand rows instead of at a hundred.
     *
     * **THE WALK IS NOT CONDITIONAL ON BEING THE AUDIENCE FOR NOTHING, which is what this said.** It
     * happens for ANY reader who is the audience for fewer than `$wanted` of the rows the scan has
     * read so far — so with the doors asking for `MAX_LIMIT` it was the ordinary state of a platform
     * with a hundred published announcements and some targeting, not an extreme. `SCREENFUL` lowers
     * `$wanted` and so lowers how often this bound is reached; it does not remove the case of a
     * reader who is the audience for nothing, for whom no page size helps and the ceiling is the only
     * bound. `GAP-1301` carries that residual; the log line below is throttled because it describes
     * a standing condition rather than an event.
     *
     * TEN PAGES RATHER THAN A NUMBER THAT SOUNDS SAFE: the only thing that removes the horizon
     * entirely is matching the audience in SQL, which `2026_12_02_000100`'s own docblock rules out
     * on collation grounds and which would be a second copy of `AnnouncementAudience::reaches()`.
     * `GAP-1301` carries the residual and `J420` asks the owner the product question underneath it
     * — pagination and retention on a list that grows forever.
     */
    private const MAX_SCAN = 10 * self::PAGE;

    /**
     * WHETHER THIS PROCESS HAS ALREADY REPORTED A SCAN THAT STOPPED AT THE CEILING.
     *
     * See the report itself at the foot of `rows()` for why once per process is the right
     * granularity. Private, and reset from the suite by reflection, because a public reset would be
     * a new unclassified entry point into this reader
     * (`TargetedAnnouncementReachesOneReaderPerClientTest::test_every_public_entry_point_into_a_reader_is_classified`).
     */
    private static bool $ceilingReported = false;

    /**
     * What a merchant should be shown RIGHT NOW: published, started, not ended. Urgent first.
     *
     * @return list<array<string, mixed>>
     */
    public static function live(?string $locale = null): array
    {
        return self::resolve(self::rows(true, self::MAX_LIMIT), $locale);
    }

    /**
     * The merchant's durable list: everything published whose window has OPENED, newest first.
     *
     * Includes the ended ones, flagged. Never a draft and never a future window — see the class
     * docblock.
     *
     * @return list<array<string, mixed>>
     */
    public static function feed(?string $locale = null, ?int $limit = null): array
    {
        return self::resolve(self::rows(false, $limit ?? self::SCREENFUL), $locale);
    }

    // =============================================================================================
    // internals
    // =============================================================================================

    /**
     * THE ROWS THIS READER IS THE AUDIENCE FOR, newest first, at most `$wanted` of them.
     *
     * THE ONLY QUERY IN THIS CLASS, and deliberately the only one — see the class docblock on
     * `RawQueryTenancyInventoryTest`. It is now EXECUTED more than once, which is the fix below; it
     * is still one statement over one table with one predicate, and `page()` is where it lives.
     *
     * ---------------------------------------------------------------------------------------------
     * THE LIMIT WAS APPLIED BEFORE THE AUDIENCE PREDICATE, AND BOTH CONSEQUENCES WERE NEW WITH IT.
     *
     * The first form of the `J45` containment asked the database for `limit($limit)` rows ordered by
     * `id DESC` and let `resolve()` drop the ones this reader is not the audience for. Filtering an
     * ALREADY-TRUNCATED window cost two things, and neither could have happened before the
     * containment existed, because before it nothing was filtered at all — CLAUDE.md's *"a fix that
     * moves a read ... can remove an accidental safety"*, here an accidental COMPLETENESS:
     *
     *   (a) OTHER TENANTS' NOTICES HID THIS MERCHANT'S OWN. `MAX_LIMIT` newer rows aimed at anybody
     *       else filled the window, and `MerchantAnnouncementController::index()` reads with exactly
     *       that default. The ENDED rows went first — they are the oldest this surface serves, and
     *       the only reason it exists beside the banner — so the merchant who was away during their
     *       own outage was told nothing by the one screen built to tell them, with no marker and no
     *       count to say a row had been dropped.
     *   (b) THE ROW COUNT COUNTED THEM. `limit` is caller-supplied (`Api\MerchantHelpController`
     *       parses it), so `N` minus the rows served told the caller how many of the platform's
     *       newest published announcements are not theirs, and walking `N` upwards gave each one's
     *       recency position. Not their content, their axis or their key — but existence, count and
     *       order, which is the inference `J47` is about and which `ReleaseNotes`' own docblock
     *       argues is itself the disclosure.
     *
     * So the page size is this class's own constant, the caller's number is a PRESENTATION limit
     * applied to rows that have already been matched, and the scan CONTINUES past a page the
     * audience emptied. After the fix the only figure a caller can read off a response is
     * `min(N, their own total)`, which is monotone and saturates at a number that is their own.
     *
     * AND A HUNDRED IS THE WRONG NUMBER FOR A PRE-FILTER WINDOW, WHICH IS WHY THIS PAGES RATHER
     * THAN JUST READING THE CONSTANT. `feed()` is cumulative: every published announcement whose
     * window has OPENED, ended ones included, and nothing prunes them. Two notices a month passes a
     * hundred inside five years, and `J45` makes a per-store notice cheaper to write than a
     * platform-wide one — so a fixed window over a globally-ordered set is certain to be exceeded,
     * and (a) would return in a form that is narrower and harder to see. `MAX_SCAN` carries what is
     * left of the horizon, and says so in the log rather than in the payload.
     *
     * THE AUDIENCE IS STILL MATCHED IN PHP, which is `2026_12_02_000100`'s own decision and
     * `MaintenanceAnnouncements`': a `whereIn` over pilot slugs answers one way under MySQL's case-
     * and accent-insensitive collation and another under SQLite's `=`, and a predicate in SQL would
     * be a SECOND COPY of `AnnouncementAudience::reaches()` — the drift this single reader exists to
     * prevent, and the exact shape of the leak that made the shared predicate necessary.
     *
     * @return list<object>
     */
    private static function rows(bool $onlyLive, int $wanted): array
    {
        if (! self::tableExists()) {
            return [];
        }

        /* ONE `now()`, EVERY BOUND, EVERY PAGE. See the class docblock. */
        $now    = Carbon::now();
        $wanted = max(1, min($wanted, self::MAX_LIMIT));

        /*
         * `J45`. THE AUDIENCE, RESOLVED ONCE FOR THE WHOLE SCAN, THROUGH THE SHARED PREDICATE.
         *
         * ONCE AND NOT PER PAGE: `AnnouncementAudience::readerContext()` reads the principal's store
         * and plan out of the database, so a call inside the loop would be the same answer at ten
         * times the cost. See the class docblock — this reader serves TWO of the three merchant
         * doors and held no audience predicate at all until it was measured leaking.
         */
        [$readsEveryAudience, $subject] = AnnouncementAudience::readerContext();

        $kept    = [];
        $scanned = 0;
        $below   = null;    /* keyset cursor: the lowest id this scan has already read */

        while ($scanned < self::MAX_SCAN) {
            $page = self::page($onlyLive, $now, $below);

            if ($page === []) {
                return $kept;       // exhausted, or a read that failed and logged
            }

            $scanned += count($page);
            $below = (int) end($page)->id;

            foreach ($page as $row) {
                if (! $readsEveryAudience && ! AnnouncementAudience::reaches(
                    (string) ($row->audience_type ?? ''),
                    (string) ($row->audience_key ?? ''),
                    $subject
                )) {
                    continue;   // not this reader's announcement
                }

                $kept[] = $row;

                if (count($kept) >= $wanted) {
                    return $kept;
                }
            }

            if (count($page) < self::PAGE) {
                return $kept;       // the table ran out, not the scan
            }
        }

        /*
         * THE SCAN HIT ITS CEILING, AND THE OPERATOR IS WHO GETS TOLD.
         *
         * Reaching here means `MAX_SCAN` rows were read and fewer than `$wanted` of them were this
         * reader's, so an announcement of theirs may sit below the floor. Telling the MERCHANT would
         * be a statement about how many rows are not theirs — channel (b) again, wearing a message —
         * so the merchant gets the rows that were found and the platform gets this line. It is the
         * only place the difference between "you have no older announcements" and "we stopped
         * looking" is recorded.
         *
         * ONCE PER PROCESS, AND THAT IS A FIX RATHER THAN A TUNING CHOICE. Every reader who is the
         * audience for few of the newest `MAX_SCAN` rows reaches this line on EVERY render of
         * `merchant-announcements` and every `GET api/admin/announcements`, so unthrottled it fires
         * once per request per merchant — and a line that describes the ordinary state is a line
         * nobody reads, which would quietly undo the row
         * `docs/security/P01-OBSERVABILITY-INVENTORY.md` added to carry it.
         *
         * WHAT IT REPORTS IS A PROPERTY OF THE TABLE — that the published history is deeper than the
         * scan will go — and not of the request that happened to notice, so a second line from the
         * same worker carries nothing the first did not. WHAT THAT COSTS, said rather than hidden:
         * after the first report a worker stays silent for the rest of its life, so the line marks
         * that the condition EXISTS and never how often it is met. The count was never the signal;
         * `scanned`, `served` and `wanted` are, and the first report carries them.
         */
        if (! self::$ceilingReported) {
            self::$ceilingReported = true;

            Log::warning('MerchantAnnouncements stopped scanning the announcement feed at its ceiling.', [
                'scanned' => $scanned,
                'served' => count($kept),
                'wanted' => $wanted,
            ]);
        }

        return $kept;
    }

    /**
     * ONE PAGE OF THE WINDOW, newest first, strictly below `$below` once a page has been read.
     *
     * A KEYSET CURSOR AND NOT `offset`: the bound is an id this scan has already seen, so a row
     * inserted or published while the scan runs cannot shift a later page past a row an earlier one
     * skipped. An `offset` would re-read one row and silently drop another, which on this surface
     * means a merchant's own announcement disappearing between two pages of their own list.
     *
     * @return list<object>
     */
    private static function page(bool $onlyLive, Carbon $now, ?int $below): array
    {
        try {
            return DB::table(self::TABLE)
                ->where('is_published', true)
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                ->when(
                    $onlyLive,
                    fn ($q) => $q->where(
                        fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>=', $now)
                    )
                )
                ->when($below !== null, fn ($q) => $q->where('id', '<', $below))
                ->orderByDesc('id')
                ->limit(self::PAGE)
                ->get()
                ->all();
        } catch (\Throwable $failure) {
            /* LOGGED RATHER THAN SWALLOWED, and then answered as "nothing to say". */
            Log::warning('MerchantAnnouncements could not read the announcement feed.', [
                'exception' => $failure->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    private static function resolve(array $rows, ?string $locale): array
    {
        $locale = ContextualHelp::normaliseLocale($locale);
        $now    = Carbon::now();

        /*
         * URGENT BEFORE QUIET, AND THE ALPHABET IS THE WRONG WAY ROUND: `notice` sorts BEFORE
         * `urgent`, so neither a severity collation nor `id DESC` puts the urgent one on top. A
         * merchant with two live announcements reads the first; if the quiet one is there because it
         * is newer, the urgent one is the one they miss.
         */
        usort(
            $rows,
            fn (object $a, object $b): int => self::severityRank($a) <=> self::severityRank($b)
        );

        /*
         * `J45`. THE AUDIENCE IS ALREADY MATCHED, IN `rows()`, AND THAT IS WHERE IT HAS TO BE.
         *
         * It was filtered HERE, over a window the database had already truncated to the caller's
         * page size — which hid a merchant's own announcements behind other tenants' and made the
         * row count an enumeration channel. `rows()` carries both measurements. This method is now
         * purely the presentation of rows that are already this reader's.
         */
        $out = [];

        foreach ($rows as $row) {
            $title = self::textFor($row, 'title', $locale);

            if ($title === '') {
                /* Nothing to show. The one case where showing nothing is right. */
                continue;
            }

            $endsAt = self::timestamp($row->ends_at ?? null);

            $out[] = [
                'id' => (int) $row->id,
                'title' => $title,
                'body' => self::textFor($row, 'body', $locale),
                'severity' => self::resolvedSeverity($row),
                'starts_at' => self::timestamp($row->starts_at ?? null)?->toDateTimeString(),
                'ends_at' => $endsAt?->toDateTimeString(),
                /* `live` IS NOT THE SAME QUESTION AS "is it in this list". `feed()` carries the
                   ended ones so a merchant who was away can read them, and a merchant who cannot
                   tell last night's outage from tonight's has been told nothing useful. */
                'is_live' => $endsAt === null || $endsAt->greaterThanOrEqualTo($now),
            ];
        }

        return $out;
    }

    /** 0 for urgent, 1 for everything else. */
    private static function severityRank(object $row): int
    {
        return self::resolvedSeverity($row) === self::SEVERITY_URGENT ? 0 : 1;
    }

    private static function resolvedSeverity(object $row): string
    {
        $severity = strtolower(trim((string) ($row->severity ?? '')));

        return in_array($severity, self::SEVERITIES, true) ? $severity : self::SEVERITY_NOTICE;
    }

    /**
     * The reader's language, or the other one when the reader's half is empty.
     *
     * An Arabic merchant seeing NOTHING about tonight's outage is worse than seeing it in English,
     * and an operator writing at 2am will not always write both halves. `CTRL-003` makes the same
     * choice for the banner; `MerchantAnnouncementFeedTest` drives BOTH directions, because a
     * resolver that always returned English would pass a test that only checked the Arabic-missing
     * case.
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
     * A stored timestamp as a `Carbon`, or null.
     *
     * The query builder hands back whatever the driver stored — a string on both MySQL and SQLite,
     * and the column is nullable at both ends because a null bound means "no bound there".
     */
    private static function timestamp(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        try {
            return Carbon::parse((string) $value);
        } catch (\Throwable) {
            /* An unparseable stored timestamp must not take the panel down over an announcement. */
            return null;
        }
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
