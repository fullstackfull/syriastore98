<?php

namespace Tests\Unit\Commerce;

use PHPUnit\Framework\TestCase;

/**
 * `CHAN-004` / `P04-CH-01` OBLIGATION 4 — THE MUTATION ROSTER STILL MEASURES SOMETHING.
 * =================================================================================================
 *
 * THE FIFTH WAY A MUTATION RUN LIES. `tests/Support/bin/mutate.py`'s own docstring records it: a
 * mutation stops measuring anything the moment an unrelated change edits the line it quotes, and no
 * gate says so. Measured 2026-12-03 on the two `J39` rosters — four anchors were dead, each
 * printing `anchor appears 0 times -- NOT APPLIED, proves nothing`, with nothing in the suite
 * running either script. `check()` is `mutate.py`'s own cheap answer and says plainly that it
 * *"belongs in CI"*; this calls it for the external-order import roster, copying
 * `Tests\Unit\Catalogue\CatalogueMutationRosterIsLiveTest`, which is the first caller.
 *
 * **THIS ROSTER HAS A PARTICULAR REASON TO BE KEPT ALIVE: THREE OF ITS FIFTEEN SURVIVED ON THEIR
 * FIRST RUN AND THE TESTS WERE WRONG, NOT THE MUTATIONS.** Two tenancy predicates were masking each
 * other, so neither was individually load-bearing, and one mapping-name mutation was EXACTLY
 * equivalent for `shopify` and wrong only for `woocommerce`. Three cases were written to tell them
 * apart. A dead anchor in any of those three would quietly restore the state in which the predicate
 * looked proved and was not.
 *
 * WHY NOT THE FULL `run()`: it applies every mutation and runs a test case for each, so it is
 * minutes and it writes to the working tree. `check()` reads files and runs nothing.
 *
 * WHAT A FAILURE HERE MEANS: not that the product is broken, but that a mutation has stopped proving
 * anything — usually because a refactor moved or reworded the line it quotes. Re-point the entry and
 * re-run the roster. Deleting it is how a guard disappears quietly.
 */
class ChannelImportMutationRosterIsLiveTest extends TestCase
{
    private const ROSTER = 'tests/Support/bin/mutate-chan004-external-order-import.py';

    /** @return array{0: int, 1: string} exit status and combined output */
    private function runChecker(): array
    {
        $root = dirname(__DIR__, 3);

        /*
         * The roster is a module with a hyphen in its name, so it cannot be `import`ed; it is loaded
         * by path, exactly as a human running it would. `-I` is deliberately NOT used: the script
         * imports `mutate` from its own directory, which is the whole point.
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

    public function test_every_anchor_and_filter_in_the_import_roster_is_live(): void
    {
        [$status, $output] = $this->runChecker();

        /*
         * THE SIZE LINE IS THE PREMISE. `check()` prints `roster=<n> dead_anchors=<a>
         * dead_filters=<f>`, and a checker handed an empty list would print `roster=0` and exit 0 —
         * a green run over nothing, which is the vacuous-census failure this project has met eight
         * times. Refused before the status is looked at.
         */
        if (! preg_match('/roster=(\d+)\b/', $output, $size)) {
            $this->fail(
                "the checker did not report a roster size, so its exit status says nothing about "
                . "this slice's mutations. Output:\n" . $output
            );
        }

        /*
         * 15 -> 23 [2026-12-06]: the independent review's findings each got a mutation, so a later
         * change that undoes a fix is caught here rather than by the next review. The eight are
         * `F1` in three limbs (the claim READ, the collision branch, the link WRITE), the claim
         * touch's tenant, `F2`'s movement evidence, `F6`'s discarded `false`, `F4`'s date column,
         * and the namespace census's exemption going back to file-wide.
         */
        $this->assertGreaterThanOrEqual(
            23,
            (int) $size[1],
            'the roster has shrunk to ' . $size[1] . ' mutations. It covered fifteen when it was '
            . 'written: the resume check, the no-partial-order guard, both tenancy predicates in '
            . 'the match chain, the declared mapping names, the unverified payment status, the '
            . "reconciled total, the track_stock gate, obligation 5's inbound refusal, the source "
            . 'stamp, the provider-answer distinction, the inbound capability check and F206 on '
            . 'all three doors, and eight more for the 2026-12-06 review findings. Entries '
            . "disappearing is how a slice quietly stops being mutation-proved.\n" . $output
        );

        $this->assertSame(
            0,
            $status,
            'A mutation in ' . self::ROSTER . " no longer measures anything.\n\n"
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
     * Without it, a `check()` that always exited 0 — or a `python3` that is not on `PATH`, whose
     * `exec()` status this test would also read as success — would make the case above permanently
     * green. A deliberately dead anchor goes through the same path and must be refused.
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

        $command = 'cd ' . escapeshellarg($root) . ' && python3 -c ' . escapeshellarg($program) . ' 2>&1';

        exec($command, $lines, $status);

        $this->assertNotSame(
            0,
            $status,
            "the checker accepted an anchor that occurs in no file, so the case above proves "
            . "nothing about this slice's roster:\n" . implode("\n", $lines)
        );
    }
}
