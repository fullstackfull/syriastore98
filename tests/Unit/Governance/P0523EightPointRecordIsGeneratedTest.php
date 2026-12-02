<?php

namespace Tests\Unit\Governance;

use Tests\TestCase;

/**
 * `P05-23`'S PER-SLICE EIGHT-POINT RECORD IS DERIVED, AND ITS REACH IS PINNED AS WELL AS ITS TEXT.
 * =================================================================================================
 *
 * `P05-23` asks for a per-slice record against the plan's eight-point verification standard,
 * *"written from what each slice's tests and mutation runs actually show rather than from memory"*.
 * Sixteen slices times eight points is 128 hand-written cells, which is 128 figures nobody checks —
 * the same reasoning `Phase04FindingDispositionsAreGeneratedTest` records for its 94 rows. So the
 * record is generated and this file asserts the committed document is the generator's output, by
 * running the generator's own `--check`. A test that re-derived the content here would be a second
 * copy of the thing whose duplication is the defect.
 *
 * THE PREMISE CASES ARE THE IMPORTANT ONES, FOR THE REASON THE PHASE 04 FILE RECORDS: a parser that
 * silently matches a fraction of its input produces exactly the answer a reader most wants. Two
 * went wrong here before this file existed, and both printed a clean-looking result:
 *
 *   1. Counting mapped test FILES gave `P5-7` 157 and `P5-13` 150, because those sections name a
 *      support class the whole metric layer's tests touch. The cells read like coverage and
 *      measured popularity. Fixed by counting IDENTIFIERS COVERED OUT OF IDENTIFIERS NAMED, and
 *      pinned below: no cell may carry a figure larger than the subjects that slice names.
 *   2. Before that, including `app/Models/` gave one slice 372, because the section names `Order`.
 *
 * AND ONE CASE ASSERTS THE RECORD STILL REPORTS ITS OWN BLOCKED POINTS. Four of the eight points
 * are not per-slice measurable — (5) and (8) are documentary, (6) is blocked by this container
 * having no MySQL and (7) by the blocking Unit suite being red on inherited governance counters —
 * and the document states each once with its reason. A later edit that quietly dropped those
 * paragraphs would turn four stated blocks into four blanks, which is the misreading the whole
 * artefact exists to prevent.
 */
final class P0523EightPointRecordIsGeneratedTest extends TestCase
{
    private const GENERATOR = 'docs/development/phase-5/tools/render-p0523-eight-point-table.php';

    private const DOCUMENT = 'docs/development/phase-5/PHASE-05-P05-23-EIGHT-POINT-RECORD.md';

    private const PLAN = 'docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md';

    private function document(): string
    {
        return (string) file_get_contents(base_path(self::DOCUMENT));
    }

    public function test_premise_the_generator_and_the_document_both_exist(): void
    {
        $this->assertFileExists(base_path(self::GENERATOR));
        $this->assertFileExists(base_path(self::DOCUMENT));
    }

    public function test_the_committed_record_is_exactly_what_the_generator_produces(): void
    {
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path(self::GENERATOR)).' --check 2>&1';

        exec($command, $output, $status);

        $this->assertSame(0, $status,
            "The committed record is not the generator's output. Regenerate it:\n"
            .'  php '.self::GENERATOR."\n\n".implode("\n", $output));
    }

    /**
     * EVERY SLICE THE PLAN DECLARES HAS A ROW. Keyed on the plan's own headings, so a slice added
     * to the plan and not to the record fails here rather than being silently absent -- the
     * inverse-value property the Phase 04 generator records for ids named nowhere.
     */
    public function test_every_slice_heading_in_the_plan_has_a_row_in_the_record(): void
    {
        preg_match_all('/^### (P5-\d+) — /m', (string) file_get_contents(base_path(self::PLAN)), $m);

        $this->assertGreaterThanOrEqual(16, count($m[1]),
            'The plan declares fewer slice headings than when this record was built; the parser '
            .'may be matching a fraction of its input, which is how it lied twice before.');

        $document = $this->document();

        foreach ($m[1] as $slice) {
            $this->assertMatchesRegularExpression(
                '/^\| `'.preg_quote($slice, '/').'` \|/m',
                $document,
                $slice.' is a slice in the execution plan and has no row in the record.'
            );
        }
    }

    /**
     * NO CELL MAY CLAIM MORE COVERAGE THAN THE SLICE NAMES SUBJECTS. This is the case that would
     * have caught the two parser failures recorded in this file's docblock: both produced figures
     * (157, 150, 372) far larger than any slice's subject count, because they were counting files.
     */
    public function test_no_coverage_figure_exceeds_the_subjects_its_slice_names(): void
    {
        preg_match_all(
            '/^\| `(P5-\d+)` \| .*? \| (\*\*none\*\*|\d+) \| (.*?) \| (.*?) \|$/m',
            $this->document(),
            $rows,
            PREG_SET_ORDER
        );

        $this->assertGreaterThanOrEqual(16, count($rows), 'The table rows were not parsed.');

        foreach ($rows as $row) {
            [, $slice, $subjects, $tests, $harnesses] = $row;

            if ($subjects === '**none**') {
                $this->assertStringContainsString('NOTHING NAMED', $tests, $slice);
                $this->assertStringContainsString('NOTHING NAMED', $harnesses, $slice);
                continue;
            }

            foreach (['tests' => $tests, 'harnesses' => $harnesses] as $which => $cell) {
                $this->assertSame(1, preg_match('#\((\d+)/(\d+)\)#', $cell, $parts),
                    $slice.' '.$which.' cell carries no "covered/named" figure: '.$cell);

                $this->assertSame((int) $subjects, (int) $parts[2],
                    $slice.' '.$which.' cell is out of a different total than the subjects it names.');
                $this->assertLessThanOrEqual((int) $subjects, (int) $parts[1],
                    $slice.' '.$which.' cell claims more covered subjects than the slice names. That '
                    .'is the shape of counting FILES instead of identifiers.');
            }
        }
    }

    /** The four points the record cannot measure per slice must still be stated, with a reason. */
    public function test_the_record_states_each_unmeasurable_point_rather_than_leaving_it_blank(): void
    {
        $document = $this->document();

        foreach ([
            '(5) independent review' => 'RECORD',
            '(6) real MySQL' => 'BLOCKED: env',
            '(7) the full applicable gates' => 'BLOCKED: tree',
            '(8) honest documentation' => 'RECORD',
        ] as $point => $kind) {
            $this->assertStringContainsString($point, $document,
                'The record no longer states '.$point.'. Four stated blocks silently becoming four '
                .'blanks is the misreading this artefact exists to prevent.');
            $this->assertStringContainsString($kind, $document,
                'The record no longer carries the cell kind `'.$kind.'`.');
        }

        $this->assertStringContainsString('Connection refused', $document,
            'Point 6 must carry the MEASURED reason it is blocked, not the assertion that it is.');
    }
}
