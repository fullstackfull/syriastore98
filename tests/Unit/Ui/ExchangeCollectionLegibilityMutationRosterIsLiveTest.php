<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * `J330` — THE EXCHANGE-COLLECTION LEGIBILITY ROSTER STILL MEASURES SOMETHING.
 * =================================================================================================
 *
 * `tests/Support/bin/mutate.py`'s own docstring records the fifth way a mutation run lies: an entry
 * stops measuring anything the moment an unrelated change edits the line it quotes, and no gate
 * says so. `MutationHarnessAnchorsResolveTest` measured 41 harnesses carrying 82 such arms on
 * 2026-12-16. `check()` is `mutate.py`'s own cheap answer and says it *"belongs in CI"*; this calls
 * it for the exchange-collection roster.
 *
 * **ONE OF THIS ROSTER'S NINE ARMS SURVIVED ITS FIRST RUN, AND THAT IS WHY THE FILE IS WORTH
 * REGISTERING RATHER THAN RUNNING ONCE AND FORGETTING.** Arm 7 repaints `.bg-warning` in the
 * vendored `style.css` and the contrast case stayed GREEN, because that case had hard-coded
 * `#f4b41a` and `#f4b41a26` in its own body — a figure ratchet reading no source, which is a figure
 * checking itself. Both colours are now parsed from the sheet the browser really loads. **Nothing
 * except the mutation run could have found that**: the case passed, the markup was correct, and the
 * assertion message said it had re-measured the sheet.
 *
 * ONE ARM IS A DECLARED SURVIVOR with its equivalence argument written beside it, which
 * `mutate.py`'s fourth hazard exists for: the harness checks that set in BOTH directions, so a
 * declared survivor that becomes CAUGHT fails too — meaning the equivalence no longer holds and
 * somebody should read it rather than inherit it.
 *
 * WHY NOT THE FULL `run()`: it applies every mutation, runs a test case for each and writes to the
 * working tree — including to two VENDORED stylesheets, which it restores. `check()` reads files
 * and runs nothing, so it is seconds.
 *
 * WHAT A FAILURE HERE MEANS: not that the product is broken, but that a mutation has stopped
 * proving anything. Re-point the entry at the code as it now stands and re-run the roster;
 * deleting it is how a guard disappears quietly.
 */
class ExchangeCollectionLegibilityMutationRosterIsLiveTest extends TestCase
{
    private const ROSTER = 'tests/Support/bin/mutate-exchange-collection-legibility.py';

    /** @return array{0: int, 1: string} exit status and combined output */
    private function runChecker(): array
    {
        $root = dirname(__DIR__, 3);

        /*
         * The roster has hyphens in its name, so it cannot be `import`ed; it is loaded by path,
         * exactly as a human running it would. `-I` is deliberately NOT used: the script imports
         * `mutate` from its own directory, which is the whole point.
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
            'the exchange-collection legibility roster has moved or been deleted. If it was '
            . 'deleted, say in the commit which assertions stopped being mutation-proved; do not '
            . 'simply delete this test with it.'
        );
    }

    public function test_every_anchor_and_filter_in_the_roster_is_live(): void
    {
        [$status, $output] = $this->runChecker();

        /*
         * THE SIZE LINE IS THE PREMISE. `check()` prints `roster=<n> dead_anchors=<a>
         * dead_filters=<f>`, and a checker handed an empty list prints `roster=0` and exits 0 — a
         * green run over nothing, which is the vacuous-census failure this project has met
         * repeatedly. Refused before the status is looked at.
         */
        if (! preg_match('/roster=(\d+)\b/', $output, $size)) {
            $this->fail(
                "the checker did not report a roster size, so its exit status says nothing about "
                . "this slice's mutations. Output:\n" . $output
            );
        }

        $this->assertGreaterThanOrEqual(
            9,
            (int) $size[1],
            'the roster has shrunk to ' . $size[1] . ' mutations. It covered nine: the three state '
            . 'badges each reverting to its host `.bg-*` utility, the hold warning reverting to the '
            . 'host `.text-danger`, the slot-vs-prop trap, the design system\'s own warning tone '
            . 'dropping below AA, the vendored theme repainting `.bg-warning`, the later sheet '
            . 'dropping its plain-`red` override, and one declared survivor on the hook class. '
            . "Entries disappearing is how a contrast repair quietly stops being proved.\n" . $output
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
