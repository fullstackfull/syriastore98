<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\TestCase;

/**
 * `P03-ACC-05` — "ANYTHING BLOCKED GETS A DISPOSITION, NOT A SILENT OMISSION", AND THE ENUMERATION
 * THAT CARRIES IT CANNOT BE HAND-MAINTAINED.
 * =================================================================================================
 *
 * `P03-ACC-05`'s own `Next action` is *"Produce a Phase 03 dispositions document carrying every row
 * in this matrix that is not VERIFIED COMPLETE, each with a named disposition."*
 * `docs/development/phase-3/PHASE-03-BLOCKED-DISPOSITIONS.md` does that, and measured 2026-12-01 its
 * §7 table and the matrix's Phase 03 section agree exactly, 18 rows for 18 rows.
 *
 * **SO WHY A TEST: BECAUSE THE ROW RECORDS ITS OWN ENUMERATION HAVING GONE STALE, IN THIS EXACT
 * WAY.** Its `Actual behaviour` says so in capitals — *"FIVE ITEMS WERE REMOVED FROM THIS LIST ON
 * 2026-12-01 BECAUSE THEY HAD CLOSED, AND THE REMOVAL IS THE POINT: THIS IS THE HONESTY ROW, AND ITS
 * OWN ENUMERATION HAD GONE STALE BY FOUR ITEMS AND MISDISPATCHED A LANE."* A hand-written list of
 * open rows is a duplicated figure, and `CLAUDE.md` §4 states the rule a duplicated figure lives
 * under: it is only safe if something checks it. Nothing checked this one, and it decayed twice.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SET IS DEFINED BY THE MATRIX'S PHASE 03 **SECTION**, NEVER BY THE `P03-` PREFIX.
 *
 * Measured: the section holds **38** rows and **two of them are `CUST-003` and `CUST-005`** —
 * recovered requirements spliced into Phase 03 — so a census keyed on the id prefix is short by two,
 * and both are currently OPEN. That is not a hypothetical: it is the shape of the staleness this
 * file exists to prevent, so {@see test_the_phase_03_section_holds_rows_whose_id_is_not_prefixed()}
 * asserts the trap itself. If somebody later "simplifies" the parser to `str_starts_with('P03-')`,
 * that case reddens instead of the suite quietly measuring a smaller question.
 *
 * -------------------------------------------------------------------------------------------------
 * THREE DIRECTIONS, BECAUSE TWO WOULD PASS ON A STALE DOCUMENT.
 *
 *   1. every open row is disposed            — a new or reopened row cannot be silently omitted
 *   2. every disposed row is still open      — a CLOSED row's disposition must be removed, which is
 *                                              the direction that had actually rotted
 *   3. every copy of every figure is real    — the row count (three copies), the phase figure, the
 *                                              open figure, each group size (two copies) and the
 *                                              owner summary's arithmetic, all derived
 *
 * `tests/Support/bin/mutate-p03-acc05-dispositions-ratchet.py` breaks each property in turn:
 * **13 mutations, 13 caught, both files restored byte-identical.**
 *
 * -------------------------------------------------------------------------------------------------
 * IT FOUND TWO REAL DEFECTS BEFORE IT WAS FINISHED, BOTH IN THE DOCUMENT IT GUARDS AND BOTH THE
 * SHAPE THIS PROJECT KEEPS PAYING FOR.
 *
 *   * **Two stale group sizes.** Group A read 5 against a real 6 and group C read 7 against a real
 *     6, in BOTH places they are duplicated (§1's table and the section headings) — left behind
 *     when `P03-C-02` moved from C to A. The document's own §1 paragraph RECORDS that move in
 *     capitals. The prose followed the row and the four numbers did not.
 *   * **This file's first version measured the wrong thing twice, and the mutation battery is the
 *     only reason either was found.** (a) `assertStringContainsString("all {$openCount}")` SURVIVED
 *     a mutation of the table heading, because "all 18" occurs three times and two correct copies
 *     satisfied it — CLAUDE.md §3's whole-document assertion, in a test written against a
 *     neighbouring instance of it. (b) An "owner items" count built from a regex for
 *     `Owner (item|decision|review)` matched `P03-E-02`, whose disposition says the INP deferral is
 *     *"a recommendation, not an owner decision"* — a polarity-blind phrase match counting a row
 *     BECAUSE the text denies it, with the total right only by accident. The classification is now
 *     left to the human sentence and only its arithmetic is enforced.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SEARCH IS SCOPED TO THE §7 TABLE, NOT THE DOCUMENT.
 *
 * The document's prose legitimately names rows that are CLOSED — `P03-B-07`, `P03-E-03`, `P03-B-02`
 * are discussed precisely because they closed and left the list — so a whole-file id census would
 * fire on the paragraphs that record the correction. That is `CLAUDE.md` §3's census-reads-its-own-
 * prose trap, which this project has now hit eight times, and the recorded remedy is to scope the
 * read to the block. HTML comments are stripped for the same reason.
 */
class Phase03DispositionsCoverEveryOpenRowTest extends TestCase
{
    private const MATRIX = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md';

    private const DISPOSITIONS = 'docs/development/phase-3/PHASE-03-BLOCKED-DISPOSITIONS.md';

    /** The §7 table's heading. Named, not numbered, so inserting a section above it does not break this. */
    private const TABLE_HEADING = 'Final dispositions';

    private function repoPath(string $relative): string
    {
        return dirname(__DIR__, 3) . '/' . $relative;
    }

    private function read(string $relative): string
    {
        $path = $this->repoPath($relative);
        $this->assertFileExists($path, "premise: {$relative} does not exist, so nothing was measured.");

        /* HTML comments out, so prose ABOUT a row inside a comment cannot satisfy or break a census
         * that is looking for the row. */
        return (string) preg_replace('/<!--.*?-->/s', '', (string) file_get_contents($path));
    }

    /**
     * Every `### `ID`` heading inside the matrix's Phase 03 section, with its Status.
     *
     * The bounds are the section's own heading and the NEXT `## Phase ` heading, because that is
     * what makes a row "Phase 03's" — the matrix's per-phase figures are computed the same way, and
     * the id prefix is not the question (see the class docblock).
     *
     * @return array<string,string>
     */
    private function phase03Rows(): array
    {
        $lines = explode("\n", $this->read(self::MATRIX));

        $start = null;
        $end = count($lines);

        foreach ($lines as $i => $line) {
            if (str_starts_with($line, '## Phase 03')) {
                $start = $i;
            } elseif ($start !== null && $i > $start && str_starts_with($line, '## Phase ')) {
                $end = $i;
                break;
            }
        }

        $this->assertNotNull($start, 'premise: the matrix has no "## Phase 03" section heading, so '
            . 'the row set could not be resolved and every assertion below would be vacuous.');

        $section = implode("\n", array_slice($lines, $start, $end - $start));
        $parts = preg_split('/^### `([^`]+)`/m', $section, -1, PREG_SPLIT_DELIM_CAPTURE);

        $rows = [];

        for ($i = 1; $i < count($parts); $i += 2) {
            $id = $parts[$i];
            $body = $parts[$i + 1] ?? '';

            preg_match('/\*\*Status:\s*(.+?)\*\*/s', $body, $m);
            $status = isset($m[1]) ? trim((string) preg_replace('/\s+/', ' ', $m[1])) : 'NO STATUS';

            $rows[$id] = $status;
        }

        return $rows;
    }

    /** @return list<string> */
    private function openRows(): array
    {
        $open = [];

        foreach ($this->phase03Rows() as $id => $status) {
            if (! str_starts_with($status, 'VERIFIED COMPLETE')) {
                $open[] = $id;
            }
        }

        sort($open);

        return $open;
    }

    /**
     * The §7 table's rows, as id => disposition text.
     *
     * Scoped to the block between the table's heading and the next `## `, for the reason in the
     * class docblock.
     *
     * @return array<string,string>
     */
    private function disposedRows(): array
    {
        $document = $this->read(self::DISPOSITIONS);

        $open = strpos($document, self::TABLE_HEADING);
        $this->assertNotFalse($open, 'premise: the dispositions document has no "'
            . self::TABLE_HEADING . '" section, so the table could not be located.');

        $rest = substr($document, $open);
        $next = strpos($rest, "\n## ");
        $block = $next === false ? $rest : substr($rest, 0, $next);

        $rows = [];

        foreach (explode("\n", $block) as $line) {
            /* A table row whose FIRST cell is a single backticked id. Anything else in the block —
             * the heading, the header row, the separator, the closing prose — is not one. */
            if (preg_match('/^\|\s*`([A-Z0-9][A-Z0-9-]*)`\s*\|(.*)\|/', $line, $m)) {
                $rows[$m[1]] = trim($m[2]);
            }
        }

        $this->assertGreaterThan(5, count($rows), 'premise: the §7 table parsed to '
            . count($rows) . ' rows, which means the row shape changed and this file is measuring '
            . 'nothing. Fix the parser rather than the expectation.');

        return $rows;
    }

    /**
     * How many rows the §7 table files under each group letter.
     *
     * The letter is read from the table because that is where group membership is actually
     * recorded; `P03-C-02`'s cell is `**A**`, bolded to mark that it moved, so the pattern allows
     * the emphasis rather than treating an emphasised letter as a different group.
     *
     * @return array<string,int>
     */
    private function groupSizes(): array
    {
        $document = $this->read(self::DISPOSITIONS);

        $open = strpos($document, self::TABLE_HEADING);
        $this->assertNotFalse($open, 'premise: the dispositions table could not be located.');

        $rest = substr($document, $open);
        $next = strpos($rest, "\n## ");
        $block = $next === false ? $rest : substr($rest, 0, $next);

        $sizes = [];

        foreach (explode("\n", $block) as $line) {
            if (preg_match('/^\|\s*`[A-Z0-9][A-Z0-9-]*`\s*\|\s*\*{0,2}([A-E])\*{0,2}\s*\|/', $line, $m)) {
                $sizes[$m[1]] = ($sizes[$m[1]] ?? 0) + 1;
            }
        }

        $this->assertNotEmpty($sizes, 'premise: no group letter was parsed out of the dispositions '
            . 'table, so every per-group figure below would compare against zero.');

        return $sizes;
    }

    /* --------------------------------------------------------------------------------------- */

    public function test_the_phase_03_section_resolves_to_a_plausible_number_of_rows(): void
    {
        $rows = $this->phase03Rows();

        $this->assertGreaterThanOrEqual(30, count($rows),
            'premise: only ' . count($rows) . ' rows were parsed out of the Phase 03 section. The '
            . 'section has carried 38 since 2026-11-26, so a much smaller number means the heading '
            . 'or the `### `id`` shape moved and every other case here is answering a smaller '
            . 'question than it claims.');

        $this->assertSame([], array_keys(array_filter($rows, fn ($s) => $s === 'NO STATUS')),
            'these Phase 03 rows have no parseable **Status:**, so they are invisible to the '
            . 'open/closed split this file is built on.');
    }

    public function test_the_phase_03_section_holds_rows_whose_id_is_not_prefixed(): void
    {
        $unprefixed = array_values(array_filter(
            array_keys($this->phase03Rows()),
            fn (string $id) => ! str_starts_with($id, 'P03-')
        ));

        $this->assertNotEmpty($unprefixed,
            'THE TRAP THIS CASE PINS HAS BEEN REMOVED OR THE PARSER NARROWED. The Phase 03 section '
            . 'has always held rows whose id is not `P03-`-prefixed — `CUST-003` and `CUST-005` are '
            . 'recovered requirements spliced into it, and both are open — so a census keyed on the '
            . 'prefix silently drops them. If the section genuinely no longer holds any such row, '
            . 'delete this case deliberately and say so; do not let it pass by accident.');
    }

    public function test_every_open_phase_03_row_has_a_disposition(): void
    {
        $open = $this->openRows();
        $disposed = $this->disposedRows();

        $missing = array_values(array_diff($open, array_keys($disposed)));

        $this->assertSame([], $missing,
            'These Phase 03 rows are NOT `VERIFIED COMPLETE` in the matrix and appear in no row of '
            . self::DISPOSITIONS . '\'s dispositions table: ' . implode(', ', $missing) . '. That is '
            . 'the silent omission `P03-ACC-05` exists to prevent. Add each one with a named '
            . 'disposition — "unknown" is a disposition and an absence is not.');
    }

    public function test_every_disposed_row_is_still_open(): void
    {
        $open = $this->openRows();
        $disposed = array_keys($this->disposedRows());
        $rows = $this->phase03Rows();

        $stale = [];

        foreach ($disposed as $id) {
            if (in_array($id, $open, true)) {
                continue;
            }

            $stale[] = $id . ' (' . ($rows[$id] ?? 'not a Phase 03 row at all') . ')';
        }

        $this->assertSame([], $stale,
            'These rows still carry a disposition although they are no longer open: '
            . implode('; ', $stale) . '. THIS IS THE DIRECTION THAT ACTUALLY ROTTED — the row '
            . 'records its list having gone stale by four closed items and misdispatched a lane on '
            . 'one of them. Remove the disposition when the row closes; the document\'s prose may '
            . 'keep discussing it, which is why this reads only the table.');
    }

    public function test_every_copy_of_the_row_count_is_the_real_one(): void
    {
        $document = $this->read(self::DISPOSITIONS);
        $openCount = count($this->openRows());

        /* ALL occurrences, not "at least one correct occurrence" — and the difference is not
         * theoretical. This case asserted `assertStringContainsString("all {$openCount}")` first,
         * and the mutation battery's "the table's own count is typed wrong" mutant SURVIVED:
         * "all 18" appears THREE times in this document, so changing the heading to "all 17" left
         * two correct copies and the assertion passed. That is CLAUDE.md §3's "an assertion over a
         * whole document answers 'does this string exist anywhere'", committed inside a test
         * written to catch a different instance of the same mistake. The right question for a
         * duplicated figure is whether ANY copy is wrong. */
        preg_match_all('/\ball (\d+)\b/i', $document, $matches, PREG_OFFSET_CAPTURE);

        $this->assertNotEmpty($matches[1],
            'premise: the document no longer says "all <n>" anywhere, so this case measures '
            . 'nothing. The phrase was the heading of the dispositions table.');

        foreach ($matches[1] as [$value, $offset]) {
            $this->assertSame($openCount, (int) $value,
                'a copy of the row count at character ' . $offset . ' reads "all ' . $value
                . '" against a real ' . $openCount . ' Phase 03 rows that are not `VERIFIED '
                . 'COMPLETE`. There are several copies of this figure in the document and they '
                . 'must all move together.');
        }
    }

    public function test_the_phase_figure_and_the_open_figure_are_the_real_ones(): void
    {
        $document = $this->read(self::DISPOSITIONS);
        $rows = $this->phase03Rows();
        $open = count($this->openRows());
        $total = count($rows);
        $verified = $total - $open;

        preg_match_all('/Phase 03 is \*\*(\d+) of (\d+)\*\* verified/', $document, $phase);

        $this->assertNotEmpty($phase[0],
            'premise: the owner summary no longer states the phase as "**n of m** verified".');

        foreach ($phase[1] as $i => $saidVerified) {
            $this->assertSame([$verified, $total], [(int) $saidVerified, (int) $phase[2][$i]],
                'the owner summary says ' . $saidVerified . ' of ' . $phase[2][$i]
                . ' verified; the matrix\'s Phase 03 section holds ' . $verified . ' of ' . $total . '.');
        }

        preg_match_all('/Of the (\d+) that are not/', $document, $notVerified);

        $this->assertNotEmpty($notVerified[0],
            'premise: the owner summary no longer says "Of the <n> that are not".');

        foreach ($notVerified[1] as $said) {
            $this->assertSame($open, (int) $said,
                'the owner summary says ' . $said . ' rows are not verified; the real number is '
                . $open . '. This is the sentence the owner reads.');
        }
    }

    public function test_every_group_size_in_the_document_matches_the_dispositions_table(): void
    {
        $document = $this->read(self::DISPOSITIONS);
        $sizes = $this->groupSizes();

        /* §1's group table: `| **A** | 6 | …`. */
        preg_match_all('/^\|\s*\*\*([A-E])\*\*\s*\|\s*(\d+)\s*\|/m', $document, $table);

        $this->assertNotEmpty($table[1],
            'premise: §1\'s group table no longer has `| **X** | n |` rows, so the per-group '
            . 'figures could not be read and this case measures nothing.');

        foreach ($table[1] as $i => $letter) {
            $this->assertSame($sizes[$letter] ?? 0, (int) $table[2][$i],
                '§1\'s group table says group ' . $letter . ' holds ' . $table[2][$i]
                . ' rows; the dispositions table holds ' . ($sizes[$letter] ?? 0) . '.');
        }

        /* The section headings: `## 2. Group A — … (6 rows)`. */
        preg_match_all('/^#{2,3} \d+\. Group ([A-E]) —[^\n]*?\((\d+) rows\)/m', $document, $headings);

        $this->assertNotEmpty($headings[1],
            'premise: no `## n. Group X — … (n rows)` heading was found.');

        foreach ($headings[1] as $i => $letter) {
            $this->assertSame($sizes[$letter] ?? 0, (int) $headings[2][$i],
                'the Group ' . $letter . ' heading says ' . $headings[2][$i] . ' rows; the '
                . 'dispositions table holds ' . ($sizes[$letter] ?? 0)
                . '. THIS CASE FOUND TWO REAL STALE FIGURES ON ITS FIRST RUN — group A read 5 '
                . 'against 6 and group C read 7 against 6, both left behind when `P03-C-02` moved '
                . 'from C to A, in a document whose own §1 paragraph RECORDS that move. The prose '
                . 'followed the row and the numbers did not.');
        }
    }

    /**
     * `CUST-003` IS OPEN AND `GAP-356` IS CLOSED, AND THE DOCUMENT MUST SAY BOTH.
     *
     * The two records disagreed in a way no reader could reconcile. `MASTER-PLAN-GAP-REGISTER.md`
     * and the traceability matrix both record `GAP-356` as **CLOSED at its three storefront call
     * sites (2026-11-30, re-verified by execution 2026-12-01)**; this document's §5 Group D
     * headed the same id *"a live defect, OPEN"* and gave the closed defect as its whole
     * substance. Both statements are individually defensible — the listing door is shut, the
     * general question of the other 26 predicate-less reads is owner decision `J36` and is open —
     * but a reader given only the two documents has to pick, and the one they would pick is the
     * one that sends a lane to redo a finished fix. The matrix's `Next action` says in capitals
     * *"do not redo it"*, which is the cost being guarded here.
     *
     * SO THIS CASE ASSERTS THE CONJUNCTION, NOT EITHER HALF. The row stays open (that is
     * {@see test_every_disposed_row_is_still_open()}'s business and `J36`'s), and the Group D
     * entry must carry, in its own block, (a) that the three storefront call sites are closed and
     * re-verified, naming `GAP-356`, and (b) that what remains is `J36` and open. Removing either
     * sentence reddens this case, so the document cannot drift back to half the truth in either
     * direction — including the direction where a later lane "tidies" the entry by deleting the
     * open half and declaring the row done.
     */
    public function test_group_d_states_both_the_closed_call_sites_and_the_open_decision(): void
    {
        $document = $this->read(self::DISPOSITIONS);

        $open = strpos($document, '### Group D');
        $this->assertNotFalse($open, 'premise: the Group D entry could not be located, so nothing '
            . 'was measured. It is the only place this document discusses `CUST-003` at length.');

        $rest = substr($document, $open);
        $next = strpos($rest, "
### ");
        $block = $next === false ? $rest : substr($rest, 0, $next);

        /* THE CLOSED HALF. `GAP-356` by name, the three call sites, and the re-verification -- a
           bare "closed" would be satisfied by prose that says the opposite nearby. */
        $this->assertMatchesRegularExpression('/`GAP-356`/', $block,
            'the Group D entry must name `GAP-356`, which is the id both other records resolve.');
        $this->assertMatchesRegularExpression('/three storefront call sites/i', $block,
            'the Group D entry must say that the THREE STOREFRONT CALL SITES are the closed scope. '
            . 'That is the wording the gap register and the matrix both use, and the precision is '
            . 'the point: the relation itself is deliberately left unfiltered.');
        $this->assertMatchesRegularExpression('/\bCLOSED\b/', $block,
            'the Group D entry must state that the call sites are CLOSED. It headed the entry "a '
            . 'live defect, OPEN" while the gap register recorded the same id closed, and a reader '
            . 'given both would have redone a finished fix.');
        $this->assertMatchesRegularExpression('/re-verified/i', $block,
            'the Group D entry must say the closure was RE-VERIFIED, because "closed" alone is the '
            . 'claim this project does not accept without the execution behind it.');

        /* THE OPEN HALF, which is what keeps the disposition alive. */
        $this->assertMatchesRegularExpression('/`J36`/', $block,
            'the Group D entry must name `J36` as the open question. Without it the entry reads as '
            . 'a closed row and the disposition has been discharged by prose rather than by the '
            . 'owner.');
        $this->assertMatchesRegularExpression('/\bOPEN\b/', $block,
            'the Group D entry must still state that something is OPEN. `CUST-003` is not '
            . '`VERIFIED COMPLETE` in the matrix and this document may not say otherwise.');
    }

    public function test_the_owner_summary_adds_up(): void
    {
        $document = $this->read(self::DISPOSITIONS);
        $open = count($this->openRows());

        /* The four-way split in one sentence. Deliberately checked as ARITHMETIC rather than by
         * classifying rows from their disposition prose: the first version of this case counted
         * "owner items" with a regex for `Owner (item|decision|review)`, and it matched
         * `P03-E-02` — whose disposition says the INP deferral is *"a recommendation, NOT an owner
         * decision"*. A polarity-blind phrase match counted a row BECAUSE the text denies it, and
         * the total was right only by accident (it also missed `P03-C-02`, an owner decision filed
         * in group A). CLAUDE.md records this shape for comment censuses; it is the same mistake in
         * a prose matcher, so the classification is left to the human-written sentence and only its
         * arithmetic is enforced. */
        $pattern = '/\*\*(\d+) need a decision or a piece of content from you\*\*, (\d+) are '
            . 'engineering landing now, (\d+) is an open\s+defect, and (\d+) is a bookkeeping '
            . 'artefact/s';

        $this->assertSame(1, preg_match($pattern, $document, $m),
            'premise: the owner summary\'s four-way split sentence was not found in its expected '
            . 'wording, so its arithmetic could not be checked. If the sentence was rewritten, '
            . 'update this pattern deliberately rather than deleting the case.');

        $parts = array_map('intval', array_slice($m, 1));

        $this->assertSame($open, array_sum($parts),
            'the owner summary splits the open rows as ' . implode(' + ', $parts) . ' = '
            . array_sum($parts) . ', but ' . $open . ' Phase 03 rows are not `VERIFIED COMPLETE`. '
            . 'One of the four numbers is stale.');
    }
}
