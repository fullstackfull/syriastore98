<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P03-M7-01`(c) — THE OWNER-FACING ACCEPTANCE REPORT, AND EVERY FIGURE IN IT IS DERIVED.
 * =================================================================================================
 *
 * `P03-M7-01`'s done-when names four closeout artefacts. Three existed; the fourth — a report
 * written for the owner rather than for an engineer — did not, and its own disposition said it
 * *"cannot be written before (a) and (b)"*, the coverage matrix and the decision register. Both now
 * exist and both are ratcheted, so the precondition is satisfied and the report is written.
 *
 * WHY THIS TEST, AND IT IS NOT A STYLE CHECK. The report is the document the owner reads to decide.
 * Every figure in it is a SECOND COPY of a figure that lives in the traceability matrix, and
 * `CLAUDE.md` §4 states the rule a duplicated figure lives under: **it is only safe if something
 * checks it.** That rule was learned on this exact shape — eleven docblocks carried a stale
 * model-caching figure, the §4 per-phase table was stale by 22 recovered requirements, and
 * `PROJECT-STATE.md`'s gap-register row count was stale at 279 against a real 332. An
 * owner-facing report with a stale count is worse than all three, because the owner cannot see the
 * matrix from inside it.
 *
 * SO THE SET IS DERIVED FROM THE MATRIX'S PHASE 03 **SECTION**, never from the `P03-` prefix: the
 * section holds `CUST-003` and `CUST-005`, two recovered requirements spliced into Phase 03, so a
 * prefix census is short by two and both are OPEN.
 * {@see Phase03DispositionsCoverEveryOpenRowTest} asserts that trap itself; this file reuses the
 * same bounds so the two documents cannot disagree about which rows are Phase 03's.
 *
 * AND THE FOUR-WAY SPLIT IS CHECKED AS ARITHMETIC, NOT BY CLASSIFYING ROWS FROM THEIR PROSE. That
 * is the correction {@see Phase03DispositionsCoverEveryOpenRowTest::test_the_owner_summary_adds_up()}
 * records: a regex for `Owner (item|decision|review)` matched a row whose disposition says the
 * deferral is *"a recommendation, NOT an owner decision"* — a polarity-blind phrase match counting
 * a row BECAUSE the text denies it. The classification stays with the human sentence; only its
 * arithmetic is enforced.
 */
class Phase03AcceptanceReportFiguresTest extends TestCase
{
    private const MATRIX = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md';

    private const REPORT = 'docs/development/phase-3/PHASE-03-ACCEPTANCE-REPORT-AR.md';

    private const DISPOSITIONS = 'docs/development/phase-3/PHASE-03-BLOCKED-DISPOSITIONS.md';

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        $this->assertFileExists($path, "premise: {$relative} does not exist, so nothing was measured.");

        /* HTML comments out, for the same reason every census in this repository strips them:
           prose ABOUT a figure inside a comment must not satisfy or break a census looking for it. */
        return (string) preg_replace('/<!--.*?-->/s', '', (string) file_get_contents($path));
    }

    /**
     * Every row in the matrix's Phase 03 section, with its status.
     *
     * @return array<string,string>
     */
    private function phase03Rows(): array
    {
        $lines = explode("\n", $this->read(self::MATRIX));
        $rows = [];
        $inside = false;
        $current = null;

        foreach ($lines as $line) {
            if (str_starts_with($line, '## Phase ')) {
                $inside = str_contains($line, 'Phase 03');
                $current = null;

                continue;
            }
            if (! $inside) {
                continue;
            }
            if (preg_match('/^### `([^`]+)`/', $line, $m)) {
                $current = $m[1];

                continue;
            }
            if ($current !== null && preg_match('/^\*\*Status: ([A-Z][A-Z \-]*)\*\*/', $line, $m)) {
                $rows[$current] = trim($m[1]);
                $current = null;
            }
        }

        $this->assertGreaterThan(30, count($rows),
            'premise: the Phase 03 section parsed to fewer than 31 rows, which means the section '
            . 'bounds or the heading shape changed and every figure below would be compared against '
            . 'a smaller question. It held 38 when this was written.');

        return $rows;
    }

    #[Test]
    public function test_the_report_quotes_the_real_requirement_and_verified_counts(): void
    {
        $rows = $this->phase03Rows();
        $total = count($rows);
        $verified = count(array_filter($rows, static fn ($s) => $s === 'VERIFIED COMPLETE'));
        $open = $total - $verified;

        $report = $this->read(self::REPORT);

        /* The three figures, each in the one sentence that carries it. Asserted as the pair
           "verified من total" rather than as two loose numbers, because "21" and "38" both occur
           elsewhere in a document of this length and a loose match would pass on a coincidence —
           which is CLAUDE.md §3's whole-document-assertion trap. */
        $this->assertStringContainsString("**{$verified} من {$total}**", $report, sprintf(
            'the acceptance report does not state "%d من %d" anywhere. The matrix Phase 03 section '
            . 'holds %d rows of which %d are VERIFIED COMPLETE. The matrix is the measured one; '
            . 'correct the report.',
            $verified, $total, $total, $verified
        ));

        $this->assertStringContainsString("| متطلَّبات المرحلة 03 | **{$total}** |", $report,
            "the report's figures table does not state {$total} Phase 03 requirements.");
        $this->assertStringContainsString("| مُتحقَّقٌ منها تحقُّقاً كاملاً | **{$verified}** |", $report,
            "the report's figures table does not state {$verified} verified.");
        $this->assertStringContainsString("| ليست كذلك | **{$open}** |", $report,
            "the report's figures table does not state {$open} not verified.");
    }

    #[Test]
    public function test_the_report_four_way_split_adds_up_to_the_open_rows(): void
    {
        $rows = $this->phase03Rows();
        $open = count($rows) - count(array_filter($rows, static fn ($s) => $s === 'VERIFIED COMPLETE'));

        $report = $this->read(self::REPORT);

        $this->assertSame(1, preg_match(
            '/\|\s*\*\*(\d+)\*\*\s*\|\s*\*\*تنتظر قراراً منك أو مادةً منك\*\*.*?'
            . '\|\s*\*\*(\d+)\*\*\s*\|\s*هندسةٌ تهبط على الفرع الآن.*?'
            . '\|\s*\*\*(\d+)\*\*\s*\|\s*عيبٌ مفتوح.*?'
            . '\|\s*\*\*(\d+)\*\*\s*\|\s*أثرٌ دفتري/su',
            $report,
            $m
        ), 'premise: the acceptance report\'s four-way split table was not found in its expected '
            . 'shape, so its arithmetic could not be checked. If the table was rewritten, update '
            . 'this pattern deliberately rather than deleting the case.');

        $parts = array_map('intval', array_slice($m, 1));

        $this->assertSame($open, array_sum($parts), sprintf(
            'the acceptance report splits the open rows as %s = %d, but %d Phase 03 rows are not '
            . 'VERIFIED COMPLETE. One of the four numbers is stale.',
            implode(' + ', $parts), array_sum($parts), $open
        ));
    }

    #[Test]
    public function test_the_report_and_the_dispositions_document_agree_on_the_split(): void
    {
        $report = $this->read(self::REPORT);
        $dispositions = $this->read(self::DISPOSITIONS);

        /* TWO DOCUMENTS, ONE SPLIT. The dispositions document states it in English prose and this
           report in an Arabic table; both are checked against the matrix independently above and
           here against EACH OTHER, because two documents that each satisfy a derived figure can
           still disagree if they derive it at different times. That is exactly how `GAP-356` came
           to read CLOSED in one document and OPEN in another on the same day. */
        $this->assertSame(1, preg_match(
            '/\*\*(\d+) need a decision or a piece of content from you\*\*, (\d+) are '
            . 'engineering landing now, (\d+) is an open\s+defect, and (\d+) is a bookkeeping '
            . 'artefact/s',
            $dispositions,
            $d
        ), 'premise: the dispositions document\'s four-way sentence was not found, so the two '
            . 'documents could not be compared.');

        $this->assertSame(1, preg_match(
            '/\|\s*\*\*(\d+)\*\*\s*\|\s*\*\*تنتظر قراراً منك أو مادةً منك\*\*.*?'
            . '\|\s*\*\*(\d+)\*\*\s*\|\s*هندسةٌ تهبط على الفرع الآن.*?'
            . '\|\s*\*\*(\d+)\*\*\s*\|\s*عيبٌ مفتوح.*?'
            . '\|\s*\*\*(\d+)\*\*\s*\|\s*أثرٌ دفتري/su',
            $report,
            $r
        ), 'premise: the acceptance report\'s four-way split table was not found.');

        $this->assertSame(
            array_map('intval', array_slice($d, 1)),
            array_map('intval', array_slice($r, 1)),
            'the Phase 03 dispositions document and the owner-facing acceptance report give '
            . 'DIFFERENT four-way splits of the open rows. They are the same fact written twice, '
            . 'and a reader given both has to pick — which is the `GAP-356` shape this project has '
            . 'already paid for once.'
        );
    }

    #[Test]
    public function test_the_report_states_all_four_states_as_not_yet(): void
    {
        $report = $this->read(self::REPORT);

        /* THE ONE THING THIS DOCUMENT MUST NOT DO IS READ AS AN ACCEPTANCE. Phase 03 is not
           accepted, not release-ready and not authorised to merge, and an owner-facing report is
           precisely where that would get lost — `CLAUDE.md` §4.1 requires four states and never one
           label. Each of the four is asserted to be present AND negative. */
        foreach ([
            'ENGINEERING COMPLETE',
            'ORIGINAL REQUIREMENT COVERAGE',
            'HUMAN ACCEPTANCE',
            'PRODUCTION READINESS',
        ] as $state) {
            $this->assertMatchesRegularExpression(
                '/\|\s*' . preg_quote($state, '/') . '\s*\|\s*\*\*NO/u',
                $report,
                "the acceptance report does not state {$state} as NO. All four states are NO for "
                . 'Phase 03, and a report that drops or flips one of them is the single-label '
                . 'failure CLAUDE.md §4.1 forbids.'
            );
        }

        $this->assertStringContainsString('غير مصرَّح بدمجها', $report,
            'the acceptance report no longer says Phase 03 is not authorised to merge. No phase '
            . 'after 02 is, and this document is the one the owner reads.');
    }
}
