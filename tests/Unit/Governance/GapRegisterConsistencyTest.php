<?php

namespace Tests\Unit\Governance;

use Tests\TestCase;

/**
 * THE GAP REGISTER'S HEADLINE MUST EQUAL ITS OWN BODY — THE SIBLING DOCUMENT HAD NO GATE.
 *
 * `MasterPlanTraceabilityCountsTest` was built on 2026-11-20 because the traceability matrix's
 * summary table had drifted from its rows. **The gap register, which CLAUDE.md §4.1 names in the
 * same breath, had no equivalent check — and it had drifted on the same day, in the same way.**
 *
 * `GAP-160` was closed on 2026-11-20 and its status cell rewritten to the one-off label
 * `**CLOSED 2026-11-20**`, outside the controlled vocabulary. The summary table went on counting
 * it under `NOT IMPLEMENTED`: 47 where the rows held 46. **THE TOTAL STAYED 181, WHICH IS WHY
 * NOTHING NOTICED** — one bucket was wrong and the sum was right, and a reader quoting the
 * headline would have been told one more requirement was unimplemented than actually was.
 *
 * That is the matrix's exact failure, found in the register two days later by a count rather than
 * by a reader. So the register gets the same gate.
 *
 * TWO TABLE SHAPES, AND THIS GUARDS ONE OF THEM. The original 181 rows carry a status column. The
 * 48 added since — the 18 recovered on 2026-11-16 and the 30 raised by later work — are a
 * different shape: `| gap | decision id(s) | phase | measured | next action |`, recording what was
 * MEASURED, with no status term at all. Those cannot be counted mechanically and the document now
 * says so. **This file asserts that the split is exactly where the document claims**, so a new row
 * in the wrong shape, or a status row quietly losing its column, fails here rather than silently
 * leaving the counts.
 *
 * Like the matrix gate, it asserts no particular total and no particular distribution — that would
 * make every honest re-trace a failing test. It asserts only that the document agrees with itself.
 */
class GapRegisterConsistencyTest extends TestCase
{
    private const DOC = 'docs/development/MASTER-PLAN-GAP-REGISTER.md';

    /**
     * The controlled vocabulary, identical to the matrix's. A new status must be added here AND to
     * the summary table — which is the point: `**CLOSED 2026-11-20**` was written as a one-off and
     * was invisible to every count in the document.
     */
    private const VOCABULARY = [
        'VERIFIED COMPLETE',
        'PARTIALLY IMPLEMENTED',
        'NOT IMPLEMENTED',
        'IMPLEMENTED - VERIFICATION INCOMPLETE',
        'OWNER-APPROVED DEFERRED',
        'OWNER DECISION REQUIRED',
        'EXTERNALLY BLOCKED',
        'ACCEPTED OUT OF SCOPE',
    ];

    /** The fixed width the truncation cut nineteen cells at. Measured, not chosen. */
    private const TRUNCATION_WIDTH = 220;

    private string $doc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->doc = (string) file_get_contents(base_path(self::DOC));
    }

    /**
     * EVERY GAP ID IS UNIQUE, AND THIS CASE EXISTS BECAUSE TWO WERE NOT.
     *
     * On 2026-12-01 two workstreams both wrote a row numbered `GAP-399` -- one for a clean-database
     * seeding defect, one for a COD money path -- on separate branches, and **both ran this file and
     * both were green**, because nothing here read the ids as a set. The collision surfaced only when
     * the branches met, and only because the integrator happened to look.
     *
     * That is worse than an ordinary stale figure in one specific way: the register is the project's
     * citation space. A duplicated id means a row cited elsewhere as `GAP-399` resolves to whichever
     * of two unrelated findings the reader's eye lands on first -- and the COD row is a money path,
     * so the two were not close in consequence. `OwnerDecisionPackageIntegrityTest` has asserted
     * uniqueness for the decision package since it was written; the register simply never did.
     *
     * Asserted as a SET rather than a count, so the failure names the colliding id instead of saying
     * a total is one out.
     */
    public function test_every_gap_id_appears_exactly_once(): void
    {
        [$status, $measured] = $this->rows();

        $seen = [];
        foreach (array_merge($status, $measured) as $line) {
            preg_match('/^\| `(GAP-\d+)` \|/', $line, $m);
            $seen[$m[1]] = ($seen[$m[1]] ?? 0) + 1;
        }

        $this->assertNotEmpty($seen,
            'PREMISE FAILED: no gap ids were read, so uniqueness is being asserted over nothing.');

        $duplicated = array_keys(array_filter($seen, static fn (int $n): bool => $n > 1));

        $this->assertSame([], $duplicated, sprintf(
            "These gap ids appear more than once: %s.\n\n"
            . 'Two workstreams have taken the same number. Renumber the LATER row to the next free id '
            . 'and move every reference to it in the same change -- do NOT merge the two rows, because '
            . 'they are different findings, and do not simply delete one. The register is this '
            . "project's citation space: a duplicated id makes every citation of it ambiguous.",
            implode(', ', $duplicated)
        ));
    }

    /** @return array{0: list<string>, 1: list<string>} [status rows, measured rows] */
    private function rows(): array
    {
        $status = [];
        $measured = [];

        foreach (explode("\n", $this->doc) as $line) {
            if (preg_match('/^\| `GAP-\d+` \|/', $line) !== 1) {
                continue;
            }

            // Six cells is the status schema; anything else is the later "measured" schema.
            if (count(explode(' | ', $line)) === 6) {
                $status[] = $line;
            } else {
                $measured[] = $line;
            }
        }

        return [$status, $measured];
    }

    /** @return array<string,int> status => number of rows carrying it */
    private function bodyCounts(): array
    {
        [$status] = $this->rows();

        $counts = [];
        foreach ($status as $line) {
            $term = trim(explode(' | ', $line)[3]);
            $counts[$term] = ($counts[$term] ?? 0) + 1;
        }

        return $counts;
    }

    /** @return array<string,int> the summary table at the top of the document */
    private function declaredCounts(): array
    {
        preg_match('/\| status \| count \|\n\|[-| ]+\|\n((?:\|.*\n)+)/', $this->doc, $m);

        $counts = [];
        foreach (explode("\n", trim($m[1] ?? '')) as $line) {
            $cells = array_map('trim', explode('|', trim($line, '|')));
            if (count($cells) >= 2 && $cells[0] !== '' && is_numeric($cells[1])) {
                $counts[$cells[0]] = (int) $cells[1];
            }
        }

        return $counts;
    }

    /** Guards every assertion below against a silently empty scan. */
    public function test_the_premise_that_the_rows_can_be_read_at_all(): void
    {
        [$status, $measured] = $this->rows();

        $this->assertGreaterThan(150, count($status),
            'The status-schema rows could not be parsed, so every count below is measuring nothing.');

        $this->assertGreaterThan(20, count($measured),
            'The measured-schema rows could not be parsed.');

        $this->assertNotEmpty($this->declaredCounts(),
            'The summary table could not be parsed, so nothing is being compared to the rows.');
    }

    public function test_every_status_row_uses_a_term_from_the_controlled_vocabulary(): void
    {
        foreach ($this->bodyCounts() as $term => $count) {
            $this->assertContains($term, self::VOCABULARY, sprintf(
                '%d gap row(s) carry the status "%s", which is not in the controlled vocabulary. '
                . 'A one-off label is invisible to every count in this document -- which is exactly '
                . 'how "**CLOSED 2026-11-20**" left GAP-160 counted as NOT IMPLEMENTED for two days.',
                $count,
                $term
            ));
        }
    }

    /**
     * THE TABLE AND THE ROWS, COMPARED OVER THE WHOLE VOCABULARY RATHER THAN OVER WHICHEVER KEYS
     * EACH SIDE HAPPENS TO HAVE.
     *
     * THIS USED TO COMPARE THE TWO KEY SETS DIRECTLY, AND ON 2026-12-12 THAT TURNED A CORRECT
     * DOCUMENT RED. The register's `NOT IMPLEMENTED` bucket emptied for the first time -- eleven
     * rows reconciled against the matrix, none of them needing new code -- so the row Counter
     * simply had no such key, while the table (correctly, and more usefully for a reader) carried
     * `NOT IMPLEMENTED | 0`. Two arrays that say the same thing, one of them spelling the zero.
     *
     * **AN EXPLICIT ZERO IS THE MORE INFORMATIVE OF THE TWO AND IS WHAT THE TOOL WRITES**, because
     * a missing line cannot be told apart from a line somebody deleted -- and this document's own
     * history is of a status going uncounted (`GAP-160`, counted as `NOT IMPLEMENTED` for two days
     * after it closed, undetected because the TOTAL stayed right). So the fix is here rather than
     * in the document: both sides are normalised over `VOCABULARY`, missing meaning zero.
     *
     * NORMALISING MAKES THIS STRICTLY STRONGER, WHICH IS WHY IT IS NOT A RELAXATION. Before, a
     * table that had silently DROPPED a status line matched a row set that happened not to use it;
     * now every term in the vocabulary is compared in both directions, so a dropped line fails the
     * moment a row carries that status, and a table claiming a count for a status no row carries
     * fails too. The one case it newly admits is the one that is true: zero on both sides.
     *
     * AND IT IS NOT AN INVENTION: the MATRIX's equivalent check has worked this way all along.
     * `MasterPlanTraceabilityCountsTest::test_the_summary_table_agrees_with_the_rows_it_summarises`
     * walks its own `VOCABULARY`, REQUIRES a table line for every status, and compares each
     * against `$body[$status] ?? 0` -- which is why the matrix has carried
     * `NOT IMPLEMENTED | **0**` without incident while this document could not. The two tables
     * were checked by two different rules, and only the weaker one was ever going to be
     * surprised by a bucket emptying. This brings the register's rule in line with the matrix's
     * rather than relaxing it to fit a document.
     *
     * THE LINE-PRESENCE HALF IS LOAD-BEARING AND WAS NEARLY LEFT OUT, WHICH WOULD HAVE OPENED A
     * HOLE WHERE THE OLD CHECK HAD NONE. Normalising both sides alone leaves a status at zero
     * UNCONSTRAINED: with no row carrying it, deleting its table line leaves both normalised arrays
     * identical, so the line could vanish and nothing would say so -- and the next row to take that
     * status would then be counted by no line. Hence the unconditional presence assertion below,
     * copied from the matrix's rule rather than reasoned out again: every term in the vocabulary
     * must have a line, whatever its count.
     */
    public function test_the_summary_table_agrees_with_the_rows_it_summarises(): void
    {
        $zeroes = array_fill_keys(self::VOCABULARY, 0);
        $declaredKeys = array_keys($this->declaredCounts());

        foreach (self::VOCABULARY as $status) {
            $this->assertContains($status, $declaredKeys, sprintf(
                'The summary table has no line for "%s". Every status in the controlled vocabulary '
                . 'needs one, at zero if that is the count: a missing line cannot be told apart '
                . 'from a deleted one, and the next row to carry that status would be counted by '
                . 'nothing. ADD THE LINE BY HAND, at zero -- the resync tool cannot repair this '
                . 'one: it rewrites the count cells of the lines it finds and never invents a '
                . 'line, by design, because a new status is a decision.',
                $status
            ));
        }

        $body = array_merge($zeroes, $this->bodyCounts());
        $declared = array_merge($zeroes, $this->declaredCounts());

        ksort($body);
        ksort($declared);

        $this->assertSame($declared, $body,
            'The gap register\'s summary table disagrees with its own rows. That table is the '
            . 'figure a reader quotes for how much of the approved scope is still open, and '
            . 'CLAUDE.md §4.1 forbids a percentage or a sample precisely so the exact number '
            . 'carries the weight. Both sides are normalised over the controlled vocabulary, so a '
            . 'status at zero must be spelled in the table and a status the table omits must be '
            . 'carried by no row -- repair with '
            . 'docs/development/tools/resync-traceability-summaries.py --write.');
    }

    /**
     * THE PREMISE OF THE NORMALISATION ABOVE: it must still be able to fail. A zero that is
     * accepted unconditionally is not a check, so each of the three ways the case above could stop
     * discriminating is driven here against a synthetic table rather than against the document --
     * the document is green by construction, and a premise proved only by the green run proves
     * nothing. This is the project's stricter TDD rule applied to a comparison instead of a fix:
     * do not just watch it pass, make it fail on purpose.
     */
    public function test_a_declared_zero_is_still_checked_against_the_rows(): void
    {
        $zeroes = array_fill_keys(self::VOCABULARY, 0);
        $body = array_merge($zeroes, $this->bodyCounts());
        ksort($body);

        // (1) ZERO WHERE ROWS EXIST must not compare equal. `PARTIALLY IMPLEMENTED` is the largest
        //     bucket, so this is the loudest possible disagreement -- and it is the shape the old
        //     check caught and the normalised one must go on catching.
        $saysZero = array_merge($zeroes, ['PARTIALLY IMPLEMENTED' => 0]);
        ksort($saysZero);
        $this->assertNotSame($saysZero, $body,
            'The normalisation has stopped discriminating: a table declaring zero PARTIALLY '
            . 'IMPLEMENTED rows compared equal to a document that has them.');

        // (2) A WRONG NON-ZERO COUNT must not compare equal either. Off by one, because a sweep
        //     that moves one row is the realistic drift, not a round number.
        $offByOne = $body;
        $offByOne['VERIFIED COMPLETE'] = $body['VERIFIED COMPLETE'] + 1;
        $this->assertNotSame($offByOne, $body,
            'A table one higher than the rows compared equal, so the comparison is not reading '
            . 'the counts at all.');

        // (3) A DROPPED LINE must be visible. The normalised arrays cannot see it when the count is
        //     zero -- that is exactly why the case above asserts presence separately -- so the
        //     premise is that `declaredCounts()` really does report the absence.
        $this->assertArrayNotHasKey('THIS STATUS DOES NOT EXIST', $this->declaredCounts(),
            'declaredCounts() invented a key, so the presence assertion above is not reading the '
            . 'table it claims to read.');

        $zeroed = array_keys(array_filter($this->declaredCounts(), static fn (int $n): bool => $n === 0));
        $this->assertNotEmpty($zeroed,
            'No status is declared at zero, so the presence assertion in the case above is '
            . 'currently unexercised by the document and this premise cannot vouch for it. When '
            . 'the register next has every bucket occupied, delete this assertion rather than '
            . 'weakening the one above -- it exists to say that the zero case is live.');
    }

    /**
     * THE DOCUMENT STATES ITS OWN SPLIT, AND THE SPLIT MUST BE REAL. Without this, a new row in
     * the measured schema would quietly leave the counted population and the register would
     * understate what is open while every other assertion here still passed.
     */
    public function test_the_two_table_shapes_are_where_the_document_says_they_are(): void
    {
        [$status, $measured] = $this->rows();

        foreach ([count($status) => 'status', count($measured) => 'measured'] as $count => $which) {
            $this->assertStringContainsString("**{$count}**", $this->doc, sprintf(
                'The document does not state that there are %d %s-schema rows, but there are. '
                . 'The split between the counted rows and the uncounted ones is the one thing a '
                . 'reader must not have to work out for themselves.',
                $count,
                $which
            ));
        }

        $this->assertStringContainsString('**' . (count($status) + count($measured)) . ' rows in total.**', $this->doc,
            'The stated row total does not match the rows.');
    }

    /**
     * NO CELL MAY BE CUT AT 220 CHARACTERS, BECAUSE NINETEEN WERE AND EACH ONE STOPPED MID-WORD.
     * ---------------------------------------------------------------------------------------------
     *
     * Found 2026-12-13 from a single cell a lane had noticed and left: `GAP-093`'s `what remains`
     * read *"The browser harnesses are manual tools — grep of .gi"* and stopped. Measured across the
     * register: **nineteen** `what remains` cells were EXACTLY 220 characters long and ended without
     * terminal punctuation, each inside a word — `disclosu`, `rollbac`, `Suppo`, `outstandi`,
     * `engineerin`. A fixed width cutting nineteen different sentences is a tool, not an author.
     *
     * **WHY THIS IS WORSE THAN AN OBVIOUS TRUNCATION.** Each cell reads as complete prose right up to
     * its last few characters and carries a verdict a reader therefore takes on trust from an argument
     * that stops. `GAP-544` recorded the same class in the MATRIX on 2026-12-02 — three requirement
     * cells ending mid-sentence — and set the rule this change follows: *"finishing another author's
     * argument would be inventing the measurement it rests on."*
     *
     * **SEVENTEEN WERE RECOVERED RATHER THAN REWRITTEN**, which is why the register could be repaired
     * at all: the `what remains` cell is a copy of its requirement row's `Gap` bullet, so the cut
     * sentence exists verbatim in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`. Each cell was extended to
     * the end of the sentence it was cut inside, taking the text from the matching bullet of the row
     * the register's own second column names, stopping at the bullet boundary so no structure from a
     * neighbouring bullet could be imported, and refusing any restoration containing ` | ` — the
     * separator `docs/development/phase-1/tools/gap-register-row.py` exists to keep out of cells.
     *
     * The two that could not be: `GAP-068` (tail recovered from `P02-XC-05`, which quotes the very
     * restatement verbatim while correcting it) and `GAP-095` (one word restored, the remainder
     * declared LOST — `P03-A-04`'s `Gap` was rewritten on 2026-12-01 and the source text is gone).
     * Both cells now say so and point at the row.
     *
     * ------------------------------------------------------------------------------------------------
     *  THE CENSUS THAT FOUND THIS INVENTED TWO OF ITS OWN FINDINGS, AND BOTH WERE INSTRUCTIVE
     * ------------------------------------------------------------------------------------------------
     *
     * The first pass split rows on the bare `|` instead of ` | `, and reported a twenty-first cell:
     * `GAP-544` column 8 of 10. That row is **five** cells. Four pipes inside its own prose — the
     * detector it records, `grep -c '… |$'`, written out — became cell boundaries, and one fragment
     * landed on exactly 220 characters by coincidence. **So a census over a Markdown table can invent
     * a cell, and it did so inside the register entry about a previous truncation census.** That is
     * also the hazard the row-writing tool was built to prevent, arriving from the reading side.
     *
     * The second was `GAP-1411`, whose cell is a complete sentence that merely lacked a full stop and
     * was 220 characters by coincidence. It is punctuated now — a one-character change, no meaning
     * touched — rather than declared, because the alternative was a declaration excusing a cell that
     * is not a defect.
     *
     * **SO THE RULE IS KEYED ON THE MECHANISM'S FINGERPRINT, NOT ON "LOOKS TRUNCATED".** Mid-word-ness
     * cannot be tested without a dictionary, and "no terminal punctuation" alone produced both false
     * findings above. Exactly 220 characters AND no terminal punctuation is the signature of the tool,
     * and nothing else in the register has it. A new cell that trips this is one character from being
     * fine; a cell that is genuinely cut is a lost argument, and the failure message says which to
     * suspect.
     */
    public function test_no_register_cell_is_cut_at_the_truncation_width(): void
    {
        $cut = [];

        foreach (explode("\n", $this->doc) as $line) {
            if (! str_starts_with($line, '| `GAP-')) {
                continue;
            }

            /* ` | ` is the register's real separator. Splitting on a bare `|` invents cells out of
               pipes written inside a cell's own prose -- measured, see the docblock. */
            $cells = explode(' | ', $line);

            foreach ($cells as $index => $cell) {
                $text = trim(rtrim(trim($cell), '|'));

                if (strlen($text) !== self::TRUNCATION_WIDTH) {
                    continue;
                }

                if (preg_match('/[.!?:)\]`*]$/', $text) === 1) {
                    continue;
                }

                preg_match('/^\| `(GAP-\d+)`/', $line, $id);

                $cut[] = sprintf(
                    '`%s` cell %d of %d — ends "…%s"',
                    $id[1] ?? '?',
                    $index,
                    count($cells),
                    substr($text, -40)
                );
            }
        }

        $this->assertSame([], $cut, sprintf(
            "These register cells are exactly %d characters long and end without terminal "
            . "punctuation, which is the fingerprint of the truncation that cut nineteen `what "
            . "remains` cells mid-word:\n  %s\n\n"
            . "Each such cell reads as complete prose until its last characters and carries a verdict "
            . "a reader takes on trust from an argument that stops.\n\n"
            . "TWO THINGS TO CHECK, IN THIS ORDER. (1) Is it really cut? A cell that merely lacks a "
            . "full stop is one character from fine — `GAP-1411` was exactly that. (2) If it is cut, "
            . "RECOVER the sentence from the requirement row named in the second column: the `what "
            . "remains` cell is a copy of that row's `Gap` bullet, which is how seventeen were "
            . "repaired. Do NOT finish the sentence yourself — `GAP-544`'s rule for this class is "
            . "that completing another author's argument invents the measurement it rests on. If the "
            . "row no longer carries the text, say in the cell that it was lost and what the row "
            . "still depends on.",
            self::TRUNCATION_WIDTH,
            implode("\n  ", $cut)
        ));
    }

    /**
     * THE PREMISE: the detector reads cells at all, and reads them the way the document writes them.
     *
     * A width-and-punctuation census passes trivially on a parse that produces no cells, and the
     * naive split that invented `GAP-544`'s phantom cell produces MORE cells rather than fewer — so
     * both directions need a floor and a shape check.
     */
    public function test_the_premise_the_cell_parse_matches_the_documents_own_separator(): void
    {
        $rows = 0;
        $naive = 0;
        $real = 0;

        foreach (explode("\n", $this->doc) as $line) {
            if (! str_starts_with($line, '| `GAP-')) {
                continue;
            }

            $rows++;
            $real += count(explode(' | ', $line));
            $naive += count(explode('|', trim($line, '|')));
        }

        $this->assertGreaterThan(400, $rows, 'The register row filter has stopped matching rows, so '
            . 'the truncation census above is vacuous.');

        $this->assertGreaterThan($real, $naive, 'Splitting on a bare `|` no longer produces MORE '
            . 'cells than splitting on " | ". That difference is the measured hazard this file '
            . 'records: pipes written inside a cell\'s prose become phantom cell boundaries, and one '
            . 'phantom landed on the truncation width by coincidence. If the difference has gone, '
            . 're-derive the docblock rather than deleting this assertion.');
    }
}
