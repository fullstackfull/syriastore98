<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P06-04` / `P06-05` — A DERIVED ROW MAY STAY, BUT IT MUST SAY WHAT IT IS COUNTING TWICE.
 * =================================================================================================
 *
 * DECIDED 2026-12-06 under the Phase 06 lane's delegated authority: the two derived rows are NOT
 * retired, and the double count they produce is DISCLOSED instead. `J72` recommends retirement; the
 * reasons for declining are in each row and are not restated here. What this file does is make the
 * disclosure a thing that can fail.
 *
 * WHY A TEST AND NOT A SENTENCE. The whole defect `J72` describes is a FIGURE that nobody checks:
 * two rows reporting obligations that are reported again elsewhere, so a published total counts
 * them twice and reads as scope that is further from done than it is. Fixing that with prose would
 * produce another duplicated figure — which `CLAUDE.md` §4 records as the exact shape that went
 * stale in eleven docblocks and in its own §4 table, because *"a duplicated figure is only safe if
 * something checks it"*. So the disclosure names ids, and this asserts that each named id really
 * has its own row.
 *
 * THE THIRD ASSERTION IS THE ONE WITH TEETH, and it is about a direction nobody is tempted by
 * today: a derived aggregate must never be marked `VERIFIED COMPLETE`. An aggregate cannot be
 * verified — there is no requirement text behind `P06-04` to verify, only seven others — so a
 * `VERIFIED COMPLETE` on it would add one to the verified count for work already counted under its
 * real ids, which is the double count turned from pessimism into a claim. `P06-06` is the warning:
 * `J72`'s own amendment records that it was nearly retired as derived when it is the SOLE tracking
 * of Addendum C, so a label on these rows is not a harmless thing.
 *
 * NOT ASSERTED HERE, deliberately: the denominator, the per-phase totals and the statuses of the
 * nine obligations. `MasterPlanTraceabilityCountsTest` owns those, and a second file asserting the
 * same numbers would be the duplicated figure again — one file further out.
 */
final class DerivedPhase06RowsDiscloseTheirAggregateTest extends TestCase
{
    /** The derived row => the obligations it stands for, per its own disclosure. */
    private const AGGREGATES = [
        'P06-04' => ['CTRL-001', 'CTRL-002', 'CTRL-003', 'CTRL-004', 'OPS-001', 'OPS-002', 'OPS-003'],
        'P06-05' => ['ADM-001', 'ADM-002'],
    ];

    private function matrix(): string
    {
        $path = dirname(__DIR__, 3) . '/docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md';

        $this->assertFileExists($path, 'the requirement matrix has moved, so this ratchet reads nothing');

        return (string) file_get_contents($path);
    }

    /**
     * The row's own text, from its `###` heading to the next one.
     *
     * CUT TO THE SECTION AND NOT SEARCHED WHOLE-DOCUMENT, for the reason `CLAUDE.md` §3 gives about
     * scoping a census to the block: an assertion over the whole file answers *"does this string
     * exist anywhere"*, and this document is 6,500 lines in which every one of these ids appears
     * many times.
     */
    private function section(string $row): string
    {
        $doc = $this->matrix();
        $heading = '### `' . $row . '`';
        $start = strpos($doc, $heading);

        $this->assertNotFalse($start, "the matrix has no `{$heading}` section any more. If the row "
            . 'was retired under J72, delete this file with it rather than re-pointing it.');

        $next = strpos($doc, "\n### ", $start + 1);

        return $next === false ? substr($doc, $start) : substr($doc, $start, $next - $start);
    }

    /**
     * The disclosure itself: the one line of the row that carries it.
     *
     * NARROWED FROM THE WHOLE SECTION AFTER A SURVIVING MUTANT, and the survival is the reason this
     * helper exists. Dropping `OPS-003` from the disclosure left the test green, because these rows
     * are long and name their obligations in other prose too -- so a section-wide `assertStringContains`
     * was answering *"is this id mentioned anywhere in the row"* when the claim being made is
     * *"the disclosure names every obligation it stands for"*. That is the same error one scope out
     * as `CLAUDE.md` §3's stylesheet case, where a mutation dropping one component's tap target
     * survived because another component had the same rule.
     */
    private function disclosure(string $row): string
    {
        foreach (explode("\n", $this->section($row)) as $line) {
            if (str_contains($line, 'DERIVED AGGREGATE')) {
                return $line;
            }
        }

        return '';
    }

    #[Test]
    public function test_each_derived_row_discloses_that_it_is_an_aggregate(): void
    {
        foreach (array_keys(self::AGGREGATES) as $row) {
            $this->assertNotSame('', $this->disclosure($row),
                "`{$row}` no longer says that it is a derived aggregate of obligations tracked "
                . 'elsewhere. A reader of the published totals then counts those obligations twice '
                . 'with nothing to tell them so, which is the whole of what J72 describes.');
        }
    }

    #[Test]
    public function test_each_derived_row_names_the_obligations_it_stands_for(): void
    {
        foreach (self::AGGREGATES as $row => $ids) {
            $disclosure = $this->disclosure($row);

            $this->assertNotSame('', $disclosure,
                "PREMISE: `{$row}` carries no disclosure line, so this assertion reads nothing.");

            foreach ($ids as $id) {
                $this->assertStringContainsString('`' . $id . '`', $disclosure,
                    "`{$row}`'s disclosure does not name `{$id}`, so a reader cannot check the "
                    . 'double count for themselves -- which is the only thing the disclosure is for. '
                    . 'Naming it elsewhere in the row does not count: the disclosure is what a reader '
                    . 'of the totals is sent to.');
            }
        }
    }

    #[Test]
    public function test_every_obligation_named_has_a_row_of_its_own(): void
    {
        /* THE HALF THAT MAKES THE DISCLOSURE TRUE RATHER THAN PLAUSIBLE. "Tracked elsewhere" is a
           claim about this document, and if one of the nine lost its section the derived row would
           become the only tracking of that obligation -- at which point retiring it, or reading it
           as a duplicate, would be the silent scope reduction CLAUDE.md 4.1 forbids. That is
           exactly the `P06-06` near-miss J72's own amendment records. */
        $doc = $this->matrix();

        foreach (self::AGGREGATES as $row => $ids) {
            foreach ($ids as $id) {
                $this->assertStringContainsString('### `' . $id . '`', $doc,
                    "`{$id}` is named by `{$row}`'s aggregate disclosure but has NO section of its "
                    . "own, so `{$row}` is now that obligation's only tracking and the disclosure "
                    . 'is false in the dangerous direction.');
            }
        }
    }

    #[Test]
    public function test_a_derived_aggregate_is_never_marked_verified_complete(): void
    {
        foreach (array_keys(self::AGGREGATES) as $row) {
            $section = $this->section($row);

            $this->assertSame(1, preg_match('/\*\*Status: ([A-Z][A-Z \-]+[A-Z])\*\*/', $section, $m),
                "`{$row}` has no `**Status: ...**` line, so this assertion reads nothing.");

            $this->assertNotSame('VERIFIED COMPLETE', trim($m[1]),
                "`{$row}` is marked VERIFIED COMPLETE. It is a derived aggregate with no "
                . 'requirement text of its own, so there is nothing there to verify -- and the '
                . 'verified count would then include work already counted under the real ids. '
                . 'Verify the obligations; never the aggregate.');
        }
    }

    #[Test]
    public function test_the_mutation_roster_for_this_disclosure_still_measures_something(): void
    {
        /* THE FIFTH WAY A MUTATION RUN LIES, asked statically and cheaply: an unrelated edit to a
           quoted line turns a mutation into a no-op that prints "proves nothing" and that nobody
           reads, because the full run is a human instrument. `--check` asserts every anchor occurs
           exactly once and every filter names a method that exists.

           THIS ROSTER EARNED THE CASE RATHER THAN INHERITING IT. One of its four mutants SURVIVED
           on the first run -- dropping `OPS-003` from the disclosure -- because the assertion was
           scoped to the whole row instead of to the disclosure line, and the row names that id in
           other prose. The roster found a real hole in the test it exists to check, which is the
           argument for running one against a documentation ratchet at all. */
        $script = base_path('tests/Support/bin/mutate-p0604-p0605-derived-aggregate.py');

        $this->assertFileExists($script);

        $output = [];
        $status = 0;
        exec('python3 ' . escapeshellarg($script) . ' --check 2>&1', $output, $status);
        $printed = implode("\n", $output);

        $this->assertSame(0, $status, 'the derived-aggregate disclosure roster no longer measures '
            . "what it says it measures:\n" . $printed);

        $this->assertStringContainsString('roster=4', $printed,
            'the roster has changed size, so either a mutation was dropped or this premise is '
            . 'stale -- read the roster rather than editing the number');
    }
}
