<?php

namespace Tests\Unit\Catalogue;

use PHPUnit\Framework\TestCase;

/**
 * `PRD-003` / `PRD-006` — THE MUTATION ROSTER STILL MEASURES SOMETHING.
 * =================================================================================================
 *
 * THE FIFTH WAY A MUTATION RUN LIES, AND THE ONLY ONE NOTHING IN THIS REPOSITORY GUARDS.
 * `tests/Support/bin/mutate.py`'s own docstring records it: a mutation stops measuring anything the
 * moment an unrelated change edits the line it quotes, and no gate says so. Measured 2026-12-03 on
 * the two `J39` rosters — FOUR anchors were dead, two in each, including the revert of the `J39`-b
 * bound, the single most important mutation in that set. Each printed `anchor appears 0 times --
 * NOT APPLIED, proves nothing`, and nothing in the suite ran either script: the only tests that
 * read them ratchet the roster COUNT and some docstring words, which a dead anchor does not change.
 * Two of the four had been killed by the very fixes they were written to guard.
 *
 * `mutate.py` ships `check()` as the cheap half of the answer — every anchor occurs EXACTLY ONCE in
 * its file, and every `--filter` names a method that exists — and says plainly that it "belongs in
 * CI". Nothing called it. This does, for this slice's roster.
 *
 * WHY THIS IS NOT THE FULL `run()`. `run()` applies every mutation and runs a test case for each;
 * it is minutes, and it writes to the working tree, so it stays a human instrument. `check()`
 * reads files and runs nothing, so it is milliseconds and belongs in the Unit suite.
 *
 * WHAT A FAILURE HERE MEANS, AND WHAT IT DOES NOT. It does NOT mean the product is broken. It means
 * a mutation in `mutate-prd003-prd006-catalogue.py` has stopped proving anything, usually because a
 * refactor moved or reworded the line it quotes. The remedy is to re-point that mutation at the
 * code as it now stands and RE-RUN the roster — not to delete the entry, which is how a guard
 * disappears quietly.
 *
 * ROSTER SIZE IS ASSERTED TOO, because a checker that found no mutations at all reports success.
 * That is the same failure as a regex that matches nothing, which this codebase has met eight
 * times, and `check()` prints the size it read precisely so a caller can refuse a vacuous answer.
 */
class CatalogueMutationRosterIsLiveTest extends TestCase
{
    private const ROSTER = 'tests/Support/bin/mutate-prd003-prd006-catalogue.py';

    /** @return array{0: int, 1: string} exit status and combined output */
    private function runChecker(): array
    {
        $root = dirname(__DIR__, 3);

        /*
         * The roster is a module with a hyphen in its name, so it cannot be `import`ed; it is
         * loaded by path, exactly as a human running it would. `-I` is deliberately NOT used:
         * the script imports `mutate` from its own directory, which is the whole point.
         */
        $program = <<<'PY'
import importlib.util, sys
sys.path.insert(0, 'tests/Support/bin')
spec = importlib.util.spec_from_file_location('roster', sys.argv[1])
roster = importlib.util.module_from_spec(spec)
spec.loader.exec_module(roster)
from mutate import check
sys.exit(check(roster.MUTATIONS))
PY;

        $command = 'cd ' . escapeshellarg($root) . ' && python3 -c ' . escapeshellarg($program)
            . ' ' . escapeshellarg($root . '/' . self::ROSTER) . ' 2>&1';

        exec($command, $lines, $status);

        return [$status, implode("\n", $lines)];
    }

    public function test_the_roster_file_is_where_this_test_says_it_is(): void
    {
        $this->assertFileExists(
            dirname(__DIR__, 3) . '/' . self::ROSTER,
            'the roster has moved or been deleted. If it was deleted, say in the commit which '
            . 'behaviours stopped being mutation-proved; do not simply delete this test with it.'
        );
    }

    public function test_every_anchor_and_filter_in_the_catalogue_roster_is_live(): void
    {
        [$status, $output] = $this->runChecker();

        /*
         * THE SIZE LINE IS THE PREMISE. `check()` prints `roster=<n> dead_anchors=<a>
         * dead_filters=<f>`, and a checker that read an empty list would print `roster=0` and exit
         * 0 -- a green run over nothing. This refuses that before looking at the status.
         */
        if (! preg_match('/roster=(\d+)\b/', $output, $size)) {
            $this->fail(
                "the checker did not report a roster size, so its exit status says nothing about "
                . "this slice's mutations. Output:\n" . $output
            );
        }

        $this->assertGreaterThan(
            20,
            (int) $size[1],
            "the roster has shrunk to " . $size[1] . " mutations. It covered thirty when it was "
            . "written -- every tenancy predicate, both vocabularies, the cache opt-out, the LIKE "
            . "escape, the PRD-004 price exclusion and the Arabic ratchet -- and FOUR more were "
            . "added by the authorization review of the same slice, each for a defect no test in "
            . "the first thirty could see: a gate and a Blade `@permission` naming a permission "
            . "the product does not define, the cart-to-order move not checking that the ORDER is "
            . "this store's, and a rule reference table with no `store_id`. Entries disappearing "
            . "is how a slice quietly stops being mutation-proved.\n" . $output
        );

        $this->assertSame(
            0,
            $status,
            "A mutation in " . self::ROSTER . " no longer measures anything.\n\n"
            . "This is NOT a product failure. An anchor that occurs zero times changes nothing when\n"
            . "applied, so its test passes and the mutation reads as 'survived' -- and a --filter\n"
            . "that names no method makes PHPUnit exit 0 over an empty selection, which is\n"
            . "indistinguishable from a pass. Re-point the entry at the code as it now stands and\n"
            . "re-run the roster; do not delete it.\n\n"
            . $output
        );
    }

    /**
     * THE CHECKER'S OWN POSITIVE CONTROL.
     *
     * Without this, a `check()` that always exited 0 — or a `python3` that is not on `PATH`, whose
     * `exec()` also yields a status this test would read as success — would make the case above
     * permanently green. So a deliberately dead anchor is fed through the same path and must be
     * refused. This is the same reasoning `PerformanceBaselineReadmeIsGeneratedTest` records for
     * its generator's `--check` mode.
     */
    public function test_the_checker_refuses_a_deliberately_dead_anchor(): void
    {
        $root = dirname(__DIR__, 3);

        $program = <<<'PY'
import importlib.util, sys
sys.path.insert(0, 'tests/Support/bin')
from mutate import Mutation, check
sys.exit(check([Mutation(
    name='a control that cannot possibly match',
    path='tests/Support/bin/mutate.py',
    old='%%THIS STRING IS NOT IN ANY FILE%%',
    new='',
    test_file='tests/Support/bin/mutate.py',
    filter='test_nothing_of_this_name_exists',
)]))
PY;

        exec(
            'cd ' . escapeshellarg($root) . ' && python3 -c ' . escapeshellarg($program) . ' 2>&1',
            $lines,
            $status
        );

        $this->assertNotSame(
            0,
            $status,
            "the checker accepted an anchor that occurs zero times, so a green result from it "
            . "means nothing. Output:\n" . implode("\n", $lines)
        );
    }
}
