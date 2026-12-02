<?php

namespace App\Support\Docs;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * `P03-D-04` / OWNER RULING `I10` + `I19` — THE VERSION HISTORY OF A REVIEW, NOT OF THE TEXT.
 * =================================================================================================
 *
 * > `I10` / `I19` — Implement the documentation editorial workflow, role-based reviewer permissions,
 * > delegation and **version history**. The owner will assign actual people later.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT "VERSION HISTORY" MEANS HERE, AND WHY IT IS NOT A HISTORY OF THE PROSE.
 *
 * The corpus is Markdown in the repository and **this class does not change that.**
 * `PHASE-03-DOCS-EDITORIAL-WORKFLOW.md` §3.3 is still true: *"A web form that rewrote
 * `resources/docs/*.md` would write to a container filesystem that is replaced on the next deploy,
 * and the edit would be lost with no trace."* A contract test fails if a form, a button or a
 * filesystem write appears, and nothing here adds one. The text's own history is git's, which has an
 * author, a timestamp, a diff and a reviewer already.
 *
 * What git does NOT record is the thing the process needed and did not have: **who read the Arabic
 * and approved it.** A commit records who typed `status: published`; it cannot record that a native
 * Arabic reader checked the wording first, which is §3.1's second role. That is the history this
 * table keeps, and `I19`'s own framing is why it is worth keeping: *"A review process with no named
 * reviewer is a document, not a process."*
 *
 * -------------------------------------------------------------------------------------------------
 * THE REVISION IS A CONTENT HASH, AND THAT IS WHAT MAKES A RECORD MEAN ANYTHING.
 *
 * `revision_hash` is the SHA-256 of the article file's raw bytes at the moment of the decision. So a
 * row says *"this reviewer approved THIS wording"* rather than *"this reviewer approved this
 * article at some point"* — and when the file changes afterwards the hash stops matching, so
 * `latestFor()` reports the decision as **stale** rather than letting a screen credit an approval to
 * text nobody reviewed. A `status:` line in front matter cannot express that at all, which is the
 * whole reason this half of the ruling needs a table.
 *
 * THE HASH IS OVER THE RAW FILE, FRONT MATTER INCLUDED, and that is deliberate rather than
 * convenient. A reviewer approves what a reader will see, and the front matter decides some of
 * that — the title, the summary, the `audience` chip. Hashing only the body would let an editor
 * change the summary after approval with the record still reading "current".
 *
 * -------------------------------------------------------------------------------------------------
 * **THIS TABLE IS NOT IMMUTABLE AND THIS DOCBLOCK WILL NOT SAY IT IS.**
 *
 * Owner ruling `J46`'s second sentence is *"Do not describe a mutable table as immutable"*, and it
 * was issued over a screen that told an operator a change log *"cannot be edited or removed"* about
 * a table a raw `DELETE` empties. So, plainly: **nothing in the database refuses an `UPDATE` or a
 * `DELETE` here.** A raw query-builder delete over this table works, and so does a database
 * client. (Written in words rather than as the call, because several censuses in this repository
 * are text searches over `app/` that do NOT strip comments -- CLAUDE.md records a docblock sentence
 * pushing a dispatch-site census from nine to ten, in the same change that wrote the census. The
 * literal form of that sentence put this file into
 * `RawQueryTenancyInventoryTest`'s per-table map, which is the trap arriving inside the paragraph
 * warning about a different overclaim.)
 *
 * What is true is narrower and still worth having: this class exposes `record()` and two readers and
 * **nothing that updates or deletes**, the table has `created_at` and no `updated_at`, and a
 * correction is a new row. `ThemePublicationEvent`'s docblock is the house wording to copy —
 * *"APPEND-ONLY IS A CONVENTION HERE, NOT A CONSTRAINT"* — and `LoyaltyPointTransaction`'s is the
 * stronger form that throws at the model boundary, which this has no model to do.
 *
 * -------------------------------------------------------------------------------------------------
 * READS FAIL OPEN TO "NO HISTORY", WRITES REFUSE.
 *
 * The asymmetry `MaintenanceAnnouncements` uses, and the reason is the same: the migration is
 * approved for development and isolated testing only, so first-party code genuinely runs against
 * databases without the table, and the operator's editorial screen must not 500 because a history
 * is missing. A WRITE on such a database has not happened and says so.
 *
 * **BUT THE GATE DOES NOT FAIL OPEN, AND THE TWO BELONG TO DIFFERENT CLASSES ON PURPOSE.**
 * `DocumentationEditorialAccess` answers *may this person read unreleased content* and fails CLOSED;
 * this answers *what has been decided about it* and fails to "nothing". Putting both in one class
 * would make one `tableExists()` serve two opposite requirements.
 *
 * NO MODEL CLASS, ON THE MERITS, WITH THE CENSUS AS A SECOND REASON — see
 * `DocumentationEditorialAccess`' docblock, which makes the same call for the same pair of reasons.
 */
final class DocumentationReviewHistory
{
    private const TABLE = 'documentation_review_records';

    /** The reviewer read this revision and is content with it. */
    public const APPROVED = 'approved';

    /** The reviewer read this revision and it is not ready. */
    public const CHANGES_REQUESTED = 'changes_requested';

    /** @var array<int, string> the whole vocabulary */
    public const DECISIONS = [self::APPROVED, self::CHANGES_REQUESTED];

    // =============================================================================================
    // the revision
    // =============================================================================================

    /**
     * The SHA-256 of one article file as it stands, or null when there is no such file.
     *
     * NULL IS A REAL ANSWER AND NOT AN ERROR: an article may exist in one language and not the
     * other, which the editorial screen already shows, and a reviewer cannot decide about a file
     * that is not there. `record()` refuses rather than storing a hash of nothing.
     *
     * **THE PATH IS NEVER BUILT FROM THE SLUG, AND THE FIRST DRAFT OF THIS METHOD BUILT IT.**
     * `DocumentationLibrary` strips an ordering prefix, so the file behind
     * `getting-started/create-your-account` is
     * `resources/docs/en/01-getting-started/01-create-your-account.md`. A concatenated path found
     * nothing at all, and `DocumentationDelegationTest`'s premise case is what said so.
     *
     * `DocumentationLibrary::pathOf()` globs the corpus and compares slugs, so every candidate path
     * came out of `glob()` inside `base_path(ROOT)` and the request bytes decide only which of those
     * paths MATCHES. A traversal is therefore not refused — it matches nothing — which is strictly
     * stronger than the `realpath()` confinement this method had first: that one built the path and
     * then asked where it had landed. `EditorialWorkflowGateTest` records the same shape for the
     * handler's own lookup: *"No filesystem call anywhere takes a request value."*
     */
    public static function revisionOf(string $locale, string $category, string $slug): ?string
    {
        $path = DocumentationLibrary::pathOf($locale, $category, $slug);

        if ($path === null || ! is_file($path)) {
            return null;
        }

        $bytes = @file_get_contents($path);

        return $bytes === false ? null : hash('sha256', $bytes);
    }

    // =============================================================================================
    // writing
    // =============================================================================================

    /**
     * Record one decision about one revision of one article in one language. Returns the row id.
     *
     * `$actor` IS THE DECIDING PRINCIPAL AND IS NEVER TAKEN FROM REQUEST INPUT. The caller passes
     * the authenticated user; the name is denormalised beside the id because a record of who
     * approved something must still say so when the account is gone — the opposite choice from
     * `DocumentationEditorialAccess::all()`, whose docblock explains why the two differ.
     *
     * THE LOCALE IS ONE LANGUAGE, NEVER `*`. A decision is about one language's text: approving
     * "both" in one row would lose which reviewer read which half, and §3.1's Arabic-reviewer role
     * exists precisely because those are different people.
     *
     * THE REVISION IS COMPUTED HERE, NOT PASSED IN. A caller that supplied the hash could record an
     * approval against a revision that was never on disk — which is the whole shape CLAUDE.md names
     * as the most productive defect class in this codebase: *"Authenticate a principal, then act
     * entirely on request input."*
     */
    public static function record(
        string $locale,
        string $category,
        string $slug,
        string $decision,
        mixed $actor = null,
        ?string $note = null
    ): ?int {
        self::assertWritable();

        $locale = strtolower(trim($locale));
        $decision = strtolower(trim($decision));

        if (! in_array($locale, DocumentationLibrary::LOCALES, true)) {
            return null;
        }

        if (! in_array($decision, self::DECISIONS, true)) {
            return null;
        }

        $revision = self::revisionOf($locale, $category, $slug);

        if ($revision === null) {
            /* No such file in that language. See `revisionOf()`: refusing is the honest answer. */
            return null;
        }

        [$actorId, $actorName] = self::resolveActor($actor);

        return (int) DB::table(self::TABLE)->insertGetId([
            'article_slug' => $category . '/' . $slug,
            'locale' => $locale,
            'revision_hash' => $revision,
            'decision' => $decision,
            'reviewer_id' => $actorId,
            'reviewer_name' => $actorName,
            'note' => $note === null ? null : mb_substr(trim($note), 0, 20000),
            /* `created_at` only. See the class docblock on what that does and does not mean. */
            'created_at' => Carbon::now(),
        ]);
    }

    // =============================================================================================
    // reading
    // =============================================================================================

    /**
     * Every decision about one article, newest first, each flagged current or stale.
     *
     * @return list<array<string, mixed>>
     */
    public static function forArticle(string $category, string $slug, int $limit = 50): array
    {
        if (! self::tableExists()) {
            return [];
        }

        try {
            $rows = DB::table(self::TABLE)
                ->where('article_slug', $category . '/' . $slug)
                ->orderByDesc('id')
                ->limit(max(1, $limit))
                ->get();
        } catch (\Throwable $failure) {
            /*
             * NO APOSTROPHE IN THIS MESSAGE, AND IT IS NOT A STYLE CHOICE. It read "could not read
             * an article's history", and `SecurityLogInventoryTest`'s census matched it as "could
             * not read an article" -- its regex stops at the escaped quote -- so the inventory row
             * and the source could never agree. A log message is read by a census here, so it is
             * written in plain single-quoted text with nothing to escape.
             */
            Log::warning('DocumentationReviewHistory could not read the history of an article.', [
                'article' => $category . '/' . $slug,
                'exception' => $failure->getMessage(),
            ]);

            return [];
        }

        /* THE CURRENT REVISION PER LOCALE, read ONCE rather than per row: the hash is a file read
           and a per-row call would re-read the same two files for every decision ever recorded. */
        $current = [];

        foreach (DocumentationLibrary::LOCALES as $locale) {
            $current[$locale] = self::revisionOf($locale, $category, $slug);
        }

        return $rows->map(fn (object $row): array => [
            'id' => (int) $row->id,
            'locale' => (string) $row->locale,
            'decision' => (string) $row->decision,
            'reviewer_id' => $row->reviewer_id === null ? null : (int) $row->reviewer_id,
            'reviewer_name' => (string) ($row->reviewer_name ?? ''),
            'note' => (string) ($row->note ?? ''),
            'decided_at' => $row->created_at,
            'revision' => (string) $row->revision_hash,
            /*
             * STALE IS THE POINT OF THE WHOLE TABLE. A decision whose hash no longer matches the
             * file was made about text that has since changed, and a screen that did not say so
             * would credit an approval to wording nobody reviewed.
             *
             * AND A MISSING FILE READS AS STALE RATHER THAN AS CURRENT: `revisionOf()` answers null
             * when the article no longer exists in that language, and `null === $hash` is false, so
             * the decision correctly stops counting. That direction was chosen rather than
             * inherited -- the alternative, treating "no file" as matching, would make a deleted
             * article's old approval read as current for ever.
             */
            'is_current' => ($current[(string) $row->locale] ?? null) === (string) $row->revision_hash,
        ])->values()->all();
    }

    /**
     * The newest decision for one article and language, or null.
     *
     * USED BY THE SCREEN TO ANSWER "has this been approved as it stands", which is a different
     * question from "has it ever been approved" — and the one a person about to publish needs.
     *
     * @return array<string, mixed>|null
     */
    public static function latestFor(string $locale, string $category, string $slug): ?array
    {
        foreach (self::forArticle($category, $slug) as $decision) {
            if ($decision['locale'] === strtolower(trim($locale))) {
                return $decision;
            }
        }

        return null;
    }

    /**
     * Is this article's current text approved, in this language?
     *
     * THREE-VALUED BY NECESSITY AND NOT BY TASTE: `true` approved as it stands, `false` a decision
     * exists and it does not approve the current text (either `changes_requested`, or an approval
     * of a revision that has since changed), `null` nothing has been decided at all. A boolean would
     * make "nobody has looked at this" and "a reviewer asked for changes" the same answer, which is
     * the distinction a person about to publish most needs. `FeatureDecision`'s docblock records the
     * same argument for the same shape.
     */
    public static function approvesCurrentText(string $locale, string $category, string $slug): ?bool
    {
        $latest = self::latestFor($locale, $category, $slug);

        if ($latest === null) {
            return null;
        }

        return $latest['decision'] === self::APPROVED && $latest['is_current'] === true;
    }

    // =============================================================================================
    // internals
    // =============================================================================================

    /**
     * @return array{0: ?int, 1: ?string}
     *
     * `User` AND ONLY `User`. `customers` has a `type` column with `'type'` in
     * `Customer::$fillable`, and CLAUDE.md records a `Customer` typed `super admin` reaching a real
     * handler -- writing its primary key here would make this row name a `users` row that had
     * nothing to do with the decision.
     */
    private static function resolveActor(mixed $actor): array
    {
        if ($actor === null) {
            $actor = auth('web')->user();
        }

        if (! $actor instanceof User) {
            return [null, null];
        }

        return [(int) $actor->getKey(), mb_substr((string) $actor->name, 0, 191)];
    }

    private static function assertWritable(): void
    {
        if (self::tableExists()) {
            return;
        }

        throw new \RuntimeException(
            'documentation_review_records is not present, so this decision cannot be stored. Apply '
            . '2026_12_02_000500_create_documentation_editorial_tables. Reads answer "no history" '
            . 'on such a database by design -- the editorial screen must not 500 over a missing '
            . 'history -- but a write refuses rather than reporting a decision it did not store.'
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
