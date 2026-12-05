<?php

namespace Tests\Unit\Governance;

use Tests\TestCase;

/**
 * THE TRACEABILITY MATRIX'S HEADLINE MUST EQUAL ITS OWN BODY.
 *
 * CLAUDE.md §4.1 makes reconciling every requirement against this matrix mandatory before any
 * completion claim, and the figure a reader quotes is the summary table at the top — not 350
 * sections further down. On 2026-11-20 those two disagreed: the table read `PARTIALLY IMPLEMENTED
 * 76` / `NOT IMPLEMENTED 47` while the rows held 79 and 44, because three rows had been re-traced
 * from NOT to PARTIAL and the summary was never updated. The headline understated what had
 * actually been examined, and nothing anywhere checked.
 *
 * A stale count in this file is not a cosmetic defect. It is the number the owner is given for
 * "how much of the approved scope is done", and §4.1 forbids a percentage or a sample precisely so
 * that the exact figure carries the weight. So it is asserted, in both directions, like any other
 * census in this repository.
 *
 * This deliberately does NOT assert a particular total or a particular distribution — that would
 * turn every honest re-trace into a failing test. It asserts only that the document agrees with
 * itself.
 */
class MasterPlanTraceabilityCountsTest extends TestCase
{
    private const DOC = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md';

    /**
     * The controlled vocabulary. A new status must be added here AND to the summary table, which is
     * the point: `IMPLEMENTED (2026-11-20)` was written as a one-off label while this was being
     * built, and it would have been invisible to every count in the document.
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

    /**
     * Rows that are summaries rather than requirements, so they are not counted in the 350 and are
     * not expected in the summary table. Each must be justified here by name.
     */
    private const AGGREGATE_ROWS = [
        // The eighteen recovered MKT/ANA decision ids, held together as one row because their
        // individual texts were unavailable when the matrix was built (gap register category R).
        'MEASURED, NONE VERIFIED COMPLETE',
    ];


    /** The owner-facing closure package, which restates these figures for a merge decision. */
    private const CLOSURE_PACKAGE = 'docs/development/FINAL-CLOSURE-PACKAGE.md';

    /**
     * The shortest label prefix that identifies each phase row in BOTH documents.
     *
     * Short on purpose: the matrix spells phase 05/06 with "AND" and the package with "**and**", and
     * phases 01, 03 and 04 carry parenthetical scope in the matrix that the package does not repeat.
     * A key that matched only one spelling would silently stop comparing that row.
     */
    private const CLOSURE_PHASE_KEYS = [
        '01 Foundation',
        '02 Merchant Experience',
        '2.5 Premium Merchant Experience',
        '03 Storefront',
        '04 Commerce',
        '05 Marketing & Analytics',
    ];

    private string $doc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->doc = file_get_contents(base_path(self::DOC));
    }

    /** @return array<string,int> status => number of rows carrying it */
    private function bodyCounts(): array
    {
        preg_match_all('/^\*\*Status: ([^*]+)\*\*/m', $this->doc, $m);

        $counts = [];
        foreach ($m[1] as $status) {
            $status = trim($status);
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }

        return $counts;
    }

    public function test_the_premise_that_the_statuses_can_be_read_at_all(): void
    {
        // Guards every assertion below against a silently empty scan.
        $this->assertGreaterThan(300, array_sum($this->bodyCounts()),
            'Read fewer than 300 status lines from ' . self::DOC . '; the scan is stale.');
    }

    public function test_every_row_uses_a_status_from_the_controlled_vocabulary(): void
    {
        $allowed = array_merge(self::VOCABULARY, self::AGGREGATE_ROWS);

        foreach (array_keys($this->bodyCounts()) as $status) {
            $this->assertContains($status, $allowed,
                "'{$status}' is not in the controlled vocabulary. A one-off status label is counted "
                . 'by nothing in this document. Use an existing status, or add it to VOCABULARY and '
                . 'to the summary table together.');
        }
    }

    public function test_the_summary_table_agrees_with_the_rows_it_summarises(): void
    {
        $body = $this->bodyCounts();

        foreach (self::VOCABULARY as $status) {
            $this->assertMatchesRegularExpression(
                '/^\| ' . preg_quote($status, '/') . ' \| \*\*\d+\*\* \|$/m',
                $this->doc,
                "The summary table has no row for '{$status}'."
            );

            preg_match('/^\| ' . preg_quote($status, '/') . ' \| \*\*(\d+)\*\* \|$/m', $this->doc, $m);

            $this->assertSame((int) $m[1], $body[$status] ?? 0,
                "The summary table says {$m[1]} rows are '{$status}'; " . ($body[$status] ?? 0)
                . ' rows actually carry it. Update the table in the same change as the status.');
        }
    }

    public function test_the_narrative_headline_agrees_with_the_table(): void
    {
        preg_match('/^\| VERIFIED COMPLETE \| \*\*(\d+)\*\* \|$/m', $this->doc, $table);
        $verified = (int) $table[1];
        $total = array_sum(array_map(
            fn (string $s) => (int) (preg_match('/^\| ' . preg_quote($s, '/') . ' \| \*\*(\d+)\*\* \|$/m', $this->doc, $m) ? $m[1] : 0),
            self::VOCABULARY
        ));

        $this->assertMatchesRegularExpression(
            '/\*\*' . $total . ' requirements recovered\. ' . $verified . ' VERIFIED COMPLETE\. '
            . ($total - $verified) . ' are not\.\*\*/',
            $this->doc,
            "The headline must read '{$total} requirements recovered. {$verified} VERIFIED COMPLETE. "
            . ($total - $verified) . " are not.' to match the summary table."
        );
    }

    /*
     * TWO MORE DERIVED FIGURES, ADDED 2026-11-22 BECAUSE BOTH WENT STALE IN ONE CHANGE AND EVERY
     * TEST ABOVE STILL PASSED.
     *
     * `P05-14` was re-traced from VERIFIED COMPLETE to PARTIALLY IMPLEMENTED. The status table and
     * the headline were repaired by the resync tool, and this class was green -- while the
     * per-phase table still credited Phase 05/06 with three verified rows, and the sentence under
     * the headline still said 172 of 368. The same failure this class exists for, one summary
     * further down: a number a reader quotes, derived from the rows, checked by nothing.
     */

    /**
     * @return list<array{title: string, total: int, verified: int}> one entry per `## Phase` section,
     *         counting REQUIREMENT rows only -- an aggregate row is a summary, not a requirement
     */
    private function phaseSections(): array
    {
        preg_match_all('/^## (.+)$/m', $this->doc, $headings, PREG_OFFSET_CAPTURE);

        $sections = [];

        foreach ($headings[1] as $index => [$title, $offset]) {
            if (! str_starts_with($title, 'Phase ')) {
                continue;
            }

            $end = $headings[1][$index + 1][1] ?? strlen($this->doc);
            preg_match_all('/^\*\*Status: ([^*]+)\*\*/m', substr($this->doc, $offset, $end - $offset), $m);

            $statuses = array_values(array_filter(
                array_map('trim', $m[1]),
                fn (string $status): bool => in_array($status, self::VOCABULARY, true)
            ));

            $sections[] = [
                'title' => substr($title, strlen('Phase ')),
                'total' => count($statuses),
                'verified' => count(array_keys($statuses, 'VERIFIED COMPLETE', true)),
            ];
        }

        return $sections;
    }

    public function test_the_per_phase_table_agrees_with_the_sections_it_summarises(): void
    {
        preg_match_all('/^\| (\d[^|]*?) \| (\d+) \| (\d+) \| \*\*(\d+)\*\* \|$/m', $this->doc, $rows, PREG_SET_ORDER);

        $sections = $this->phaseSections();

        $this->assertGreaterThan(3, count($sections), 'PREMISE: fewer than four `## Phase` sections were read; the scan is stale.');
        $this->assertCount(count($sections), $rows,
            'The per-phase table does not have one row per `## Phase` section.');

        foreach ($sections as $index => $section) {
            [, $label, $recovered, $verified, $notComplete] = $rows[$index];

            // The table truncates long phase names, so the label is a prefix of the section title.
            $this->assertStringStartsWith($label, $section['title'],
                "Row {$index} of the per-phase table is labelled '{$label}', which is not the section in that position.");

            $this->assertSame(
                [$section['total'], $section['verified'], $section['total'] - $section['verified']],
                [(int) $recovered, (int) $verified, (int) $notComplete],
                "The per-phase table's row for '{$label}' does not match the rows of that section. "
                . 'Run docs/development/tools/resync-traceability-summaries.py --write.'
            );
        }

        $this->assertSame(
            array_sum(array_column($sections, 'total')),
            array_sum(array_map(fn (string $s): int => $this->bodyCounts()[$s] ?? 0, self::VOCABULARY)),
            'The phase sections do not account for every requirement row: one sits outside every `## Phase` heading.'
        );
    }

    /**
     * THE FIGURE THAT INCLUDES THE EIGHTEEN. The recovered requirements are held in the gap
     * register, not here, so the sentence adds them to the matrix total -- and none of them is
     * verified complete, so the verified figure is the matrix's own.
     */
    /**
     * THE FIGURES THE OWNER WAS GIVEN ARE A SELECTION, NOT A PARTITION, AND THAT IS WHY THEY LOOKED
     * LIKE A CONTRADICTION.
     *
     * The published matrix summary reads "399 known requirements, 183 verified complete, 120
     * partially implemented, 9 not implemented, 26 with incomplete verification". Those sum to 338.
     * The four statuses it does not name — OWNER-APPROVED DEFERRED, OWNER DECISION REQUIRED,
     * EXTERNALLY BLOCKED, ACCEPTED OUT OF SCOPE — plus the twenty recovered requirements that have
     * no row in this matrix make up the other 61. Thirteen of those 61 are blocked on the OWNER,
     * and read against the published list they look like part of the 120.
     *
     * So the reconciliation block is asserted the way every other census here is: the counts it
     * quotes must equal the summary table's, and the "120 -> 122" / "9 -> 7" arrows must point at
     * whatever the table says TODAY. A later honest re-trace that moves PARTIALLY IMPLEMENTED again
     * reddens this instead of leaving the block quietly wrong — which is the failure mode this
     * document has already had twice, both times on a figure nothing checked.
     *
     * This deliberately asserts the RELATIONSHIP and not any particular total, for the same reason
     * the class docblock gives.
     */
    public function test_the_published_five_figure_list_is_a_subset_and_says_so(): void
    {
        $table = [];
        foreach (self::VOCABULARY as $status) {
            $this->assertSame(1, preg_match(
                '/^\| ' . preg_quote($status, '/') . ' \| \*\*(\d+)\*\* \|$/m', $this->doc, $m
            ), "PREMISE: the summary table has no readable row for '{$status}'.");
            $table[$status] = (int) $m[1];
        }

        // The four statuses the published list names, plus VERIFIED COMPLETE.
        $published = ['VERIFIED COMPLETE', 'PARTIALLY IMPLEMENTED', 'NOT IMPLEMENTED', 'IMPLEMENTED - VERIFICATION INCOMPLETE'];
        $omitted = ['OWNER-APPROVED DEFERRED', 'OWNER DECISION REQUIRED', 'EXTERNALLY BLOCKED', 'ACCEPTED OUT OF SCOPE'];
        $this->assertSame(
            self::VOCABULARY,
            array_values(array_merge($published, $omitted)),
            'PREMISE: published + omitted must together be the whole controlled vocabulary, or the '
            . 'reconciliation below is not a partition of anything. A new status must be classified '
            . 'into one of the two lists here.'
        );

        // Every count the reconciliation block quotes must equal the summary table's.
        foreach ($omitted as $status) {
            $this->assertSame(1, preg_match(
                '/^\| `' . preg_quote($status, '/') . '` \| \*\*(\d+)\*\* \|/m', $this->doc, $m
            ), "The reconciliation block does not list '{$status}' with a count. All four statuses "
                . 'the published figures omit must be named there, or the 61 is unexplained.');

            $this->assertSame($table[$status], (int) $m[1],
                "The reconciliation block says {$m[1]} rows are '{$status}'; the summary table says "
                . $table[$status] . '. Update both in the same change.');
        }

        /*
         * ALL FOUR PUBLISHED STATUS FIGURES MUST POINT AT TODAY'S TABLE.
         *
         * This limb originally covered only PARTIALLY IMPLEMENTED and NOT IMPLEMENTED, because when
         * the block was written those were the two the re-trace had moved. Promoting `P01-E3` and
         * `P01-F4` in the same session moved the other two as well -- and the five-figure list's own
         * SUM did not change, because the movements cancelled. So a total-only check would have read
         * clean over four stale figures. Each is therefore asserted separately, against the status
         * it belongs to.
         */
        foreach (['VERIFIED COMPLETE' => 183, 'PARTIALLY IMPLEMENTED' => 120, 'NOT IMPLEMENTED' => 9,
            'IMPLEMENTED - VERIFICATION INCOMPLETE' => 26] as $status => $asPublished) {
            $this->assertSame(1, preg_match(
                '/`' . preg_quote($status, '/') . '` ' . $asPublished . ' \| \*\*(\d+)\*\*/u', $this->doc, $m
            ), "The reconciliation block must still record that the published figure for "
                . "'{$status}' was {$asPublished}, and what it is now.");

            $this->assertSame($table[$status], (int) $m[1],
                "The block says '{$status}' moved {$asPublished} -> {$m[1]}; the table says "
                . $table[$status] . ". A re-trace that moves this status again must update the row, "
                . 'or the owner reads a correction that is itself stale.');
        }

        // The derivation itself: published subset + omitted + untracked = the known total.
        $this->assertSame(1, preg_match('/\*\*(\d+) requirements recovered\./', $this->doc, $headline));
        $this->assertSame(1, preg_match('/\*\*Plus (\d+) recovered on /', $this->doc, $plus));
        $this->assertSame(1, preg_match('/^\| recovered, never tracked here \| \*\*(\d+)\*\* \|/m', $this->doc, $untracked),
            'PREMISE: the reconciliation block must carry the untracked count in the same table, so '
            . 'the 61 can be read off it.');

        $this->assertSame((int) $plus[1], (int) $untracked[1],
            'The reconciliation block and the headline sentence disagree about how many recovered '
            . 'requirements have no row in this matrix.');

        $knownTotal = (int) $headline[1] + (int) $plus[1];
        $publishedSum = array_sum(array_map(fn ($s) => $table[$s], $published));
        $omittedSum = array_sum(array_map(fn ($s) => $table[$s], $omitted));

        $this->assertSame($knownTotal, $publishedSum + $omittedSum + (int) $plus[1],
            'The published subset, the four omitted statuses and the untracked requirements do not '
            . 'add up to the known total. One of the three is being counted twice or not at all.');

        $this->assertMatchesRegularExpression(
            '/' . $publishedSum . ' \+ ' . $omittedSum . ' \+ ' . (int) $plus[1] . ' = ' . $knownTotal . '/',
            $this->doc,
            "The reconciliation block must spell the sum out as {$publishedSum} + {$omittedSum} + "
            . $plus[1] . " = {$knownTotal}, so a reader can check it without rebuilding it."
        );
    }

    public function test_the_project_wide_sentence_agrees_with_the_headline(): void
    {
        $this->assertSame(1, preg_match('/\*\*(\d+) requirements recovered\. (\d+) VERIFIED COMPLETE\./', $this->doc, $headline));
        $this->assertSame(1, preg_match('/\*\*Plus (\d+) recovered on /', $this->doc, $plus),
            'PREMISE: the sentence naming how many requirements were recovered later could not be found.');

        $known = (int) $headline[1] + (int) $plus[1];
        $verified = (int) $headline[2];

        $this->assertMatchesRegularExpression(
            '/\*\*' . $known . ' known requirements, ' . $verified . ' verified complete, ' . ($known - $verified) . ' not\.\*\*/',
            $this->doc,
            "The project-wide sentence must read '{$known} known requirements, {$verified} verified complete, "
            . ($known - $verified) . " not.' to match the headline above it."
        );
    }

    /**
     * AND THE COPY EVERY SESSION READS FIRST. `CLAUDE.md` quotes these figures in its "Where to
     * look" table. It said 171 for a day while this document said 172, and nothing noticed: the
     * instruction file is the one place a stale figure is read before the matrix is.
     */
    public function test_the_instruction_file_quotes_the_matrix_figures(): void
    {
        $this->assertSame(1, preg_match('/\*\*(\d+) requirements recovered\. (\d+) VERIFIED COMPLETE\. (\d+) are not\.\*\*/', $this->doc, $headline));
        $this->assertSame(1, preg_match('/\*\*Plus (\d+) recovered on /', $this->doc, $plus));

        $claude = (string) file_get_contents(base_path('CLAUDE.md'));

        $this->assertSame(
            1,
            preg_match('/(\d+) requirements, \*\*(\d+) verified complete, (\d+) not, \+(\d+) recovered and untracked = (\d+) open\*\*/', $claude, $quoted),
            'PREMISE: CLAUDE.md no longer quotes the traceability figures in the form this test reads.'
        );

        $this->assertSame(
            [(int) $headline[1], (int) $headline[2], (int) $headline[3], (int) $plus[1], (int) $headline[3] + (int) $plus[1]],
            array_map('intval', array_slice($quoted, 1)),
            'CLAUDE.md quotes traceability figures that are not the matrix\'s. It is read before the matrix is.'
        );
    }

    /**
     * CLAUDE.md §4's PHASE-06 DOCUMENT COUNT, which drifted by TEN before anything checked it.
     *
     * The table said "14 documents under `docs/development/phase-6/`" while the directory held 24 --
     * found by a workstream that had read the directory for its own reasons, not by any gate. Ten
     * documents is the difference between "a phase with some notes" and "a phase with a body of
     * analysis", which is exactly the judgement a reader makes from this sentence.
     *
     * It is the third unasserted figure in this file to be caught in two days, after the per-phase
     * pairs below and the model-caching census in §1. The rule the three of them establish: a count
     * that lives in prose drifts, and the only question is whether something notices.
     */
    public function test_the_instruction_file_states_the_phase_six_document_count(): void
    {
        $found = glob(base_path('docs/development/phase-6/*.md'));

        $this->assertNotEmpty(
            $found,
            'PREMISE: no markdown found under docs/development/phase-6/, so this test is measuring '
            . 'nothing. If the directory moved, re-point this test rather than deleting it.'
        );

        $claude = (string) file_get_contents(base_path('CLAUDE.md'));

        $this->assertSame(
            1,
            preg_match('/\((\d+) documents under `docs\/development\/phase-6\/`/', $claude, $m),
            'PREMISE: CLAUDE.md no longer states a phase-6 document count in the form this test reads.'
        );

        $this->assertSame(
            count($found),
            (int) $m[1],
            sprintf('CLAUDE.md says %d documents under docs/development/phase-6/; there are %d. It '
                . 'drifted by ten before this assertion existed.', (int) $m[1], count($found))
        );
    }

    /**
     * CLAUDE.md §4's PER-PHASE FIGURES, which nothing asserted until 2026-11-27.
     *
     * The sibling test above covers the project-wide line in §5. §4's table carries a verified/total
     * pair per phase, in prose, and all three were stale: 03 read "14 of 36" against a real 38, 04
     * read "18 of 43" against 48, and 05/06 read "1 of 35" against a real **3 of 57** -- wrong by 22
     * recovered requirements, in the one row a reader uses to judge how much of Phases 05 and 06 is
     * left.
     *
     * This is the same shape as the eleven `app/` docblocks that carried a stale model-caching
     * figure: a figure duplicated into a second file is only safe if something checks it. The
     * remedy there was to stop restating it and point at the source. Here the figures are
     * load-bearing at a glance for somebody deciding what to work on, so they stay -- and are
     * asserted instead.
     *
     * Keyed on the PHASE LABEL, not on row order, so inserting a phase cannot silently re-point a
     * pair at the wrong row.
     */
    public function test_the_instruction_file_quotes_the_per_phase_figures(): void
    {
        $claude = (string) file_get_contents(base_path('CLAUDE.md'));

        /* phase label in the matrix => the sentence CLAUDE.md uses for it */
        $pairs = [
            '03 Storefront' => '/\*\*(\d+) of (\d+)\*\* requirements verified\. Not authorised to merge or release \|\n\| 04/',
            '04 Commerce' => '/\*\*(\d+) of (\d+)\*\* requirements verified\. Not authorised to merge or release \|\n\| 05/',
            '05 Marketing & Analytics AND 06' => '/\*\*05 and 06 together: (\d+) of (\d+)\*\* requirements verified/',
        ];

        $checked = 0;

        foreach ($pairs as $label => $pattern) {
            $this->assertSame(
                1,
                preg_match('/^\| ' . preg_quote($label, '/') . '[^|]*\| (\d+) \| (\d+) \|/m', $this->doc, $row),
                sprintf('PREMISE: the matrix has no per-phase row starting "%s". Re-point this test '
                    . 'at the label the table really uses -- do NOT drop the phase.', $label)
            );

            $this->assertSame(
                1,
                preg_match($pattern, $claude, $quoted),
                sprintf('PREMISE: CLAUDE.md no longer states a verified/total pair for "%s" in the form '
                    . 'this test reads. If the wording changed, re-point the pattern; if the figure was '
                    . 'removed, remove it here in the same change and say why.', $label)
            );

            $this->assertSame(
                [(int) $row[2], (int) $row[1]],
                [(int) $quoted[1], (int) $quoted[2]],
                sprintf('CLAUDE.md says phase "%s" is %d of %d; the matrix rows say %d of %d. CLAUDE.md '
                    . 'is read BEFORE the matrix, so its figure is the one somebody acts on.',
                    $label, (int) $quoted[1], (int) $quoted[2], (int) $row[2], (int) $row[1])
            );

            $checked++;
        }

        $this->assertSame(3, $checked, 'Three per-phase pairs are expected; a different number means a '
            . 'phase was added or dropped from the pairing without this test being told.');
    }

    /**
     * AND THE HANDOFF DOCUMENT, WHICH IS READ BEFORE EITHER OF THEM.
     *
     * `PROJECT-STATE.md` is the first file CLAUDE.md tells a new or transferred session to open, and
     * its NEXT EXECUTABLE ACTION block quotes the per-status remainder. On 2026-11-26 an account
     * transfer handed over "NOT IMPLEMENTED 12, PARTIALLY IMPLEMENTED 99" while the matrix held 10
     * and 101 -- the figures had moved under it and nothing checked, because the test above covers
     * `CLAUDE.md` and this document was never in the set. That is the same failure the class
     * docblock describes, one file further out: a derived figure with no consumer asserting it.
     *
     * Asserted in BOTH directions, like the rest: the handoff may not quote a figure the matrix does
     * not hold, and the matrix may not move without the handoff following.
     */
    public function test_the_handoff_document_quotes_the_matrix_figures(): void
    {
        $state = (string) file_get_contents(base_path('docs/development/PROJECT-STATE.md'));

        $this->assertSame(
            1,
            preg_match('/\*\*Current figures \(gate-enforced\): (\d+) known requirements, (\d+) verified complete, (\d+) not\.\*\*/', $state, $headline),
            'PREMISE: PROJECT-STATE.md no longer quotes the project-wide figures in the form this test reads.'
        );

        $this->assertSame(
            1,
            preg_match('/Remaining: NOT IMPLEMENTED (\d+), PARTIALLY IMPLEMENTED (\d+)\./', $state, $remaining),
            'PREMISE: PROJECT-STATE.md no longer quotes the per-status remainder in the form this test reads.'
        );

        // The project-wide sentence, which the matrix states as 350 recovered plus the 20 held in the
        // gap register at COVERAGE NOT ASSESSED.
        $this->assertSame(1, preg_match('/\*\*(\d+) requirements recovered\. (\d+) VERIFIED COMPLETE\. (\d+) are not\.\*\*/', $this->doc, $matrixHeadline));
        $this->assertSame(1, preg_match('/\*\*Plus (\d+) recovered on /', $this->doc, $plus));

        $known = (int) $matrixHeadline[1] + (int) $plus[1];

        $this->assertSame(
            [$known, (int) $matrixHeadline[2], $known - (int) $matrixHeadline[2]],
            array_map('intval', array_slice($headline, 1)),
            'PROJECT-STATE.md quotes project-wide figures that are not the matrix\'s. It is the first file a transferred session reads.'
        );

        // The per-status remainder comes from the summary table, which the tests above have already
        // pinned to the rows themselves -- so this compares the handoff against measured counts, not
        // against another unchecked summary.
        foreach (['NOT IMPLEMENTED' => 1, 'PARTIALLY IMPLEMENTED' => 2] as $status => $group) {
            $this->assertSame(
                1,
                preg_match('/^\| ' . preg_quote($status, '/') . ' \| \*\*(\d+)\*\* \|$/m', $this->doc, $cell),
                "PREMISE: the matrix's summary table has no {$status} row in the form this test reads."
            );

            $this->assertSame(
                (int) $cell[1],
                (int) $remaining[$group],
                "PROJECT-STATE.md says {$status} " . $remaining[$group] . " and the matrix says {$cell[1]}. "
                . 'The handoff figure is the one an incoming session acts on.'
            );
        }
    }

    /**
     * THE HANDOFF'S GAP-REGISTER ROW COUNT MUST BE THE REGISTER'S OWN.
     *
     * It read **279** while the register's header said **332** -- a third copy of a derived figure,
     * read by nobody. That is the identical shape as the `NOT IMPLEMENTED 12 / PARTIALLY
     * IMPLEMENTED 99` pair the case above guards, and it went stale for the same reason: the
     * register's header IS asserted against its rows by `GapRegisterConsistencyTest`, and the
     * matrix's table IS asserted here, but the handoff's copy of the row count had no consumer.
     *
     * THE REMEDY FOR A STALE DERIVED FIGURE IS NOT TO RE-DERIVE IT MORE CAREFULLY. It is to give it
     * a consumer. This is that consumer.
     */
    public function test_the_handoff_document_quotes_the_gap_registers_own_row_count(): void
    {
        $register = (string) file_get_contents(base_path('docs/development/MASTER-PLAN-GAP-REGISTER.md'));
        $handoff = (string) file_get_contents(base_path('docs/development/PROJECT-STATE.md'));

        $this->assertSame(1, preg_match('/\*\*(\d+) rows in total\.\*\*/', $register, $m),
            'The gap register no longer declares "**<n> rows in total.**". Either it was restructured '
            . 'or this pattern has gone blind -- and a blind pattern passes this test for the wrong '
            . 'reason, which is the failure this repository has recorded eight times.');

        $declared = (int) $m[1];

        $this->assertSame(1, preg_match('/register holds \*\*?(\d+)\*\*? rows/', $handoff, $h),
            'PROJECT-STATE.md no longer states how many rows the gap register holds. If that sentence '
            . 'was removed on purpose, delete this test with it; if it was reworded, re-point the '
            . 'pattern. Do not leave the figure unasserted -- it was stale at 279 against a real 332 '
            . 'precisely because nothing read it.');

        $this->assertSame($declared, (int) $h[1], sprintf(
            'PROJECT-STATE.md says the gap register holds %d rows and the register itself declares %d. '
            . "The register's header is the measured one -- GapRegisterConsistencyTest asserts it "
            . 'against the rows in both directions -- so correct the handoff, not the register.',
            (int) $h[1], $declared
        ));

        /*
         * THE TWO STATUS FIGURES IN THE SAME SENTENCE ARE **NOT** THIS REGISTER'S, AND AN ATTEMPT TO
         * ASSERT THEM AGAINST IT WAS MADE AND WITHDRAWN ON 2026-12-04. Recorded here because the
         * mistake is the obvious one and the next reader will reach for it too.
         *
         * WHAT HAPPENED. The handoff sentence reads *"The register holds 579 rows. Remaining: NOT
         * IMPLEMENTED 7, PARTIALLY IMPLEMENTED 111"*, and the gap register's own summary table says
         * **13** and **95**. That looks exactly like the stale-duplicate-figure defect this file
         * exists to catch, and a block was added here asserting the pair against the register --
         * which reddened {@see self::test_the_handoff_document_quotes_the_matrix_figures()} in the
         * same run, because those two figures are the REQUIREMENT MATRIX's and that case already
         * asserts them.
         *
         * THE TWO POPULATIONS ARE DIFFERENT ON PURPOSE: the gap register counts GAP ROWS, the matrix
         * counts MASTER-PLAN REQUIREMENTS. Agreement between them would be the surprising thing.
         * The row COUNT above is shared and is asserted; the status figures are not shared and must
         * not be made to agree.
         *
         * SO THE RULE HAS A SECOND HALF WORTH STATING: *a duplicated figure is only safe if
         * something checks it* -- and a figure that merely LOOKS duplicated must be traced to its
         * source before anything checks it against the wrong one. Two sibling cases in this file
         * read the two tables; neither is the other's authority.
         */
    }

    /**
     * AND THE CLOSURE PACKAGE, WHICH IS THE ONE DOCUMENT THE OWNER READS INSTEAD OF EITHER.
     * =============================================================================================
     *
     * `FINAL-CLOSURE-PACKAGE.md` restates the whole per-phase table and the project-wide totals,
     * because an owner deciding whether to authorise a merge should not have to open the matrix to
     * learn how much of the plan is unbuilt. That makes it the **fourth** copy of these figures, and
     * this file's standing rule is that *a duplicated figure is only safe if something checks it*.
     * The three siblings above are the consumers for `CLAUDE.md` and `PROJECT-STATE.md`. This is the
     * consumer for the closure package, written in the same change that created it rather than after
     * the first time it went stale -- which is the only part of this pattern the repository has not
     * previously demonstrated the hard way.
     *
     * Keyed on the PHASE LABEL and not on row order, like its siblings, so inserting or reordering a
     * phase cannot silently re-point a pair at the wrong row. Asserted in BOTH directions: the
     * package may not quote a figure the matrix does not hold, and the matrix may not move without
     * the package following.
     */
    public function test_the_closure_package_quotes_the_matrix_figures(): void
    {
        $package = (string) file_get_contents(base_path(self::CLOSURE_PACKAGE));

        /* ---- the project-wide sentence ---------------------------------------------------- */

        $this->assertSame(
            1,
            preg_match('/\*\*Totals:\s*(\d+) recovered\s*\x{00B7}\s*(\d+) verified complete\s*\x{00B7}\s*(\d+) not complete\.\*\*/u', $package, $quoted),
            'PREMISE: ' . self::CLOSURE_PACKAGE . ' no longer states the project-wide totals in the '
            . 'form this test reads. If the sentence was reworded, re-point the pattern; if the '
            . 'figures were removed, delete this block in the same change and say why. Do not leave '
            . 'them unasserted -- an owner authorises a merge on them.'
        );

        $this->assertSame(
            1,
            preg_match('/\*\*(\d+) requirements recovered\. (\d+) VERIFIED COMPLETE\. (\d+) are not\.\*\*/', $this->doc, $matrix),
            'PREMISE: the matrix no longer carries its own project-wide headline.'
        );

        $this->assertSame(
            array_map('intval', array_slice($matrix, 1)),
            array_map('intval', array_slice($quoted, 1)),
            'The closure package quotes project-wide figures that are not the matrix\'s. The matrix '
            . 'is the source of record; correct the package.'
        );

        /* ---- the twenty that were never tracked, and the open population ------------------ */

        $this->assertSame(1, preg_match('/\*\*Plus (\d+) recovered on /', $this->doc, $plus),
            'PREMISE: the matrix no longer states how many requirements were recovered and left untracked.');

        $this->assertSame(
            1,
            preg_match('/so the open\s+population is \*\*(\d+)\*\*/', $package, $open),
            'PREMISE: the closure package no longer states the open population in the form this test reads.'
        );

        $this->assertSame(
            (int) $matrix[3] + (int) $plus[1],
            (int) $open[1],
            sprintf(
                'The closure package says %d requirements are open. The matrix says %d are not '
                . 'complete plus %d recovered-and-untracked, which is %d. The open figure is the one '
                . 'an owner reads as "how much is left".',
                (int) $open[1], (int) $matrix[3], (int) $plus[1], (int) $matrix[3] + (int) $plus[1]
            )
        );

        /* ---- every per-phase pair -------------------------------------------------------- */

        $checked = 0;

        foreach (self::CLOSURE_PHASE_KEYS as $key) {
            $pattern = '/^\| ' . preg_quote($key, '/') . '[^|]*\| (\d+) \| (\d+) \|/m';

            $this->assertSame(1, preg_match($pattern, $this->doc, $matrixRow), sprintf(
                'PREMISE: the matrix has no per-phase row starting "%s". Re-point this test at the '
                . 'label the table really uses -- do NOT drop the phase.', $key));

            $this->assertSame(1, preg_match($pattern, $package, $packageRow), sprintf(
                'PREMISE: the closure package has no per-phase row starting "%s". A phase missing '
                . 'from the package is a silently reduced scope, which is the one thing CLAUDE.md '
                . 'section 4.1 forbids outright.', $key));

            $this->assertSame(
                [(int) $matrixRow[1], (int) $matrixRow[2]],
                [(int) $packageRow[1], (int) $packageRow[2]],
                sprintf(
                    'Phase "%s": the closure package says %d recovered / %d verified, the matrix says '
                    . '%d / %d.', $key, (int) $packageRow[1], (int) $packageRow[2],
                    (int) $matrixRow[1], (int) $matrixRow[2]
                )
            );

            $checked++;
        }

        $this->assertSame(
            count(self::CLOSURE_PHASE_KEYS),
            $checked,
            'A different number of phases was compared than declared. A phase added to the plan must '
            . 'be added to this list too.'
        );

        /* The package's own table must add up to the headline it quotes -- otherwise six correct
         * rows and a wrong total would both pass the comparisons above. */
        $this->assertSame(
            1,
            preg_match_all('/^\| (?:0[1-6]|2\.5)[^|]*\| (\d+) \| (\d+) \| \*\*(\d+)\*\* \|/m', $package, $rows, PREG_PATTERN_ORDER) > 0 ? 1 : 0,
            'PREMISE: the closure package table no longer has the three-column numeric shape.'
        );

        $this->assertSame(
            [(int) $matrix[1], (int) $matrix[2], (int) $matrix[3]],
            [array_sum(array_map('intval', $rows[1])), array_sum(array_map('intval', $rows[2])), array_sum(array_map('intval', $rows[3]))],
            'The closure package\'s per-phase rows do not sum to the totals it states. One of the two '
            . 'is wrong, and both are in the same document.'
        );
    }

}
