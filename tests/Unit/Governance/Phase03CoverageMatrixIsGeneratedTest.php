<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * THE PHASE 03 COVERAGE MATRIX IS GENERATED FROM THE EVIDENCE, AND THIS IS WHAT MAKES THAT TRUE.
 * =================================================================================================
 *
 * `P03-M7-01` asks for a closeout package in the Phase 2.5 shape, and a coverage matrix is one of
 * its four artefacts. **A hand-written one would be the defect, not the deliverable.** On
 * 2026-12-01 another lane replaced a hand-written performance README that asserted a screen was
 * *"still inside the 0.1 good threshold"* while its own data file recorded **0.1182** — a document
 * and its evidence disagreeing, with nothing checking. Phase 2.5 avoided that by GENERATING its
 * matrix from an inventory and shipping a `--check` mode; this test is Phase 03's equivalent, and
 * it is the reason the matrix cannot be edited by hand or go stale while new evidence lands.
 *
 * WHAT THE INVENTORY IS, because that was the real question and not the document's layout.
 * Phase 2.5's source is a hand-maintained `PHASE-2.5-SURFACE-INVENTORY.md`. Phase 03 has none —
 * and does not need one, because its inventory is already on disk: **1,068 PNG captures across
 * nine evidence directories**, whose filenames carry the surface, the store or variant, the
 * locale, the appearance and the viewport. An inventory nobody types cannot disagree with the
 * evidence it describes, so deriving it is stronger than declaring it.
 *
 * WHAT MUST STILL BE DECLARED, AND WHY. The captures use **four mutually incompatible naming
 * conventions** — `{store}_{surface}__{locale}_{appearance}_{viewport}`, `{surface}--{locale}--
 * {appearance}`, `{screen}.{appearance}-{locale}` and `{surface}-{locale}-{appearance}` — which is
 * why no single reader could previously answer which surface had evidence in which combinations.
 * A parser that SNIFFED the convention from the filename would be a hand-written matcher, and this
 * project measured two of those failing in one day: a label census that read `id="x"` and missed
 * `'id' => 'x'`, and a cross-reference census whose pattern matched neither `P01-F4` nor `P02-D12`
 * and reported 38 references against a real 107. Convention five arrives with the next lane's
 * evidence and a sniffing parser drops it in silence. So each directory DECLARES its convention,
 * and a directory with captures and no declaration is **reported as unclassified, never skipped**.
 *
 * THE THREE UNCLASSIFIED BUCKETS ARE PRINTED EVEN WHEN EMPTY, and all three were driven rather than
 * asserted: a stray directory of captures is named in the report; a filename its directory's own
 * convention cannot read is named; and a hand-edit of the committed total from 1068 to 9999 makes
 * `--check` exit 1. An unclassified bucket that appears only when non-empty reads as a clean bill
 * of health when it is absent.
 */
class Phase03CoverageMatrixIsGeneratedTest extends TestCase
{
    private const TOOL = 'docs/development/phase-3/tools/build-coverage-matrix.py';
    private const MATRIX = 'docs/development/phase-3/PHASE-03-COVERAGE-MATRIX.md';

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    #[Test]
    public function test_premise_the_generator_and_its_output_both_exist(): void
    {
        $this->assertFileExists(self::root() . '/' . self::TOOL,
            'the generator is gone, so the matrix is now a hand-written document.');

        $this->assertFileExists(self::root() . '/' . self::MATRIX,
            'the matrix has never been generated. Run ' . self::TOOL);
    }

    /**
     * THE RATCHET: the committed matrix agrees with the evidence on disk.
     *
     * Fails when captures are added or removed and the matrix is not regenerated, and when somebody
     * edits the document by hand — driven by changing its total to 9999, which exits 1.
     */
    #[Test]
    public function test_the_committed_matrix_agrees_with_the_evidence_on_disk(): void
    {
        $tool = escapeshellarg(self::root() . '/' . self::TOOL);

        $output = [];
        $status = 0;
        exec("python3 {$tool} --check 2>&1", $output, $status);

        $this->assertSame(0, $status, sprintf(
            "the Phase 03 coverage matrix disagrees with the captures on disk:\n\n  %s\n\n"
            . 'Regenerate it with `%s` and commit the result. It is GENERATED — do not edit it by '
            . 'hand, which is exactly what this assertion exists to prevent.',
            implode("\n  ", $output), self::TOOL
        ));
    }

    /**
     * The matrix says what it is NOT, because a coverage matrix is the document most likely to be
     * read as a completion claim.
     *
     * A capture is evidence a surface rendered. `P03-A-02` carries human visual acceptance and no
     * Phase 03 surface has had it, and the requirement statuses live in one place only — putting
     * them here as well would create the second source this project has repeatedly measured
     * drifting.
     */
    #[Test]
    public function test_the_matrix_states_the_limits_of_what_a_capture_proves(): void
    {
        $matrix = (string) file_get_contents(self::root() . '/' . self::MATRIX);

        foreach ([
            'GENERATED' => 'the matrix does not say it is generated, so a reader may hand-edit it',
            'not** acceptance' => 'the matrix does not say a capture is not acceptance',
            'P03-A-02' => 'the matrix does not name the row that carries human visual acceptance',
            'no percentages' => 'the matrix does not state that it reports counts rather than percentages',
            'printed even when empty' => 'the matrix does not promise its unclassified buckets are always printed',
        ] as $needle => $why) {
            $this->assertStringContainsString($needle, $matrix, $why
                . ' — and a coverage matrix is the document most likely to be mistaken for a '
                . 'completion claim.');
        }
    }

    /**
     * EVERY DIRECTORY HOLDING CAPTURES IS EITHER DECLARED OR REPORTED — never silently absent.
     *
     * Asserted against the generator's own output rather than by re-implementing the walk here,
     * because a second implementation of the same rule is a second thing to drift.
     */
    #[Test]
    public function test_no_directory_of_captures_is_silently_skipped(): void
    {
        $tool = escapeshellarg(self::root() . '/' . self::TOOL);

        $output = [];
        exec("python3 {$tool} --check 2>&1", $output);

        $line = implode(' ', $output);

        $this->assertMatchesRegularExpression('{(\d+) undeclared directory}', $line,
            'the generator no longer reports an undeclared-directory count, so a directory of '
            . 'captures it cannot read would vanish from the matrix instead of being named.');

        preg_match('{(\d+) undeclared directory}', $line, $m);

        $this->assertSame('0', $m[1] ?? null, sprintf(
            "%s directory/ies hold captures with no declared convention, so this matrix cannot "
            . "read them:\n  %s\n\nAdd each to the generator's DIRECTORIES map with its naming "
            . 'convention. This is a gap in the instrument, not in the evidence.',
            $m[1] ?? '?', implode("\n  ", $output)
        ));
    }
}
