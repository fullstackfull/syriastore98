<?php

namespace Tests\Unit\Saas;

use PHPUnit\Framework\TestCase;

/**
 * `SUPPORT-004` (fourth clause) — THE SCOPED-CONSOLE MUTATION ROSTER STILL MEASURES SOMETHING.
 * =================================================================================================
 *
 * `tests/Support/bin/mutate.py`'s own docstring records the fifth way a mutation run lies: an entry
 * stops measuring anything the moment an unrelated change edits the line it quotes, and no gate says
 * so. Measured 2026-12-03 on the two `J39` rosters, four anchors were dead and nothing in the suite
 * ran either script. `check()` is `mutate.py`'s cheap answer and its docstring says it *"belongs in
 * CI"*; this calls it for `mutate-support004-scoped-console.py`, after the catalogue, channel-import
 * and coupon-cap roster tests.
 *
 * **WHY THIS ROSTER IS WORTH A GATE.** Its subject is an authorisation surface whose entire suite
 * passed on its FIRST run — which this project treats as unproven rather than as good news, because
 * a test that has never been red has not been shown to measure anything. Three of the ten entries
 * delete an authorisation clause that NO middleware and NO gate can supply: both principals in the
 * grantee case are platform operators, so `PlatformOperatorOnly` admits both and
 * `SupportAccessQueue::permits()` answers true for both, and `grantee_id === $operator->id` is the
 * only thing between operator A and a grant issued to operator B. Two more delete a `store_id`
 * predicate on a model that carries no working `StoreScope` at all, so nothing in the ORM would
 * refuse in their absence. A dead anchor in any of those five leaves a cross-operator or
 * cross-tenant read with no mutation proof in the suite.
 *
 * WHY NOT THE FULL `run()`: it applies every mutation and runs a case for each, so it is minutes and
 * it writes to the working tree. `check()` reads files and runs nothing.
 *
 * WHAT A FAILURE HERE MEANS: not that the product is broken, but that a mutation has stopped proving
 * anything — usually because a refactor moved or reworded the line it quotes. Re-point the entry and
 * re-run the roster. Deleting it is how a guard disappears quietly.
 */
class ScopedSupportConsoleMutationRosterIsLiveTest extends TestCase
{
    private const ROSTER = 'tests/Support/bin/mutate-support004-scoped-console.py';

    /** @return array{0: int, 1: string} exit status and combined output */
    private function runChecker(): array
    {
        $root = dirname(__DIR__, 3);

        /*
         * The roster is a module with hyphens in its name, so it cannot be `import`ed; it is loaded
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
            'the scoped-console roster has moved or been deleted. If it was deleted, say in the '
            . 'commit which behaviours stopped being mutation-proved; do not simply delete this '
            . 'test with it.'
        );
    }

    public function test_every_anchor_and_filter_in_the_scoped_console_roster_is_live(): void
    {
        [$status, $output] = $this->runChecker();

        /*
         * THE SIZE LINE IS THE PREMISE. `check()` prints `roster=<n> dead_anchors=<a>
         * dead_filters=<f>`, and a checker handed an empty list would print `roster=0` and exit 0 —
         * a green run over nothing, which is the vacuous-census failure this project has met
         * repeatedly. Refused before the status is looked at.
         */
        if (! preg_match('/roster=(\d+)\b/', $output, $size)) {
            $this->fail(
                "the checker did not report a roster size, so its exit status says nothing about "
                . "this slice's mutations. Output:\n" . $output
            );
        }

        $this->assertGreaterThanOrEqual(
            10,
            (int) $size[1],
            'the scoped-console roster has shrunk to ' . $size[1] . ' mutations. It covered ten: '
            . 'the grantee clause, the gate being re-asked on every hit, the served-slice test, the '
            . 'store predicate on the orders query and again on the customers query (two different '
            . 'queries, so one case proves one of them), the soft-delete predicate, the audit write, '
            . 'one door value standing in for three, the row ceiling, and the grantee filter on the '
            . "index. Entries disappearing is how an authorisation clause quietly stops being "
            . "mutation-proved.\n" . $output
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
