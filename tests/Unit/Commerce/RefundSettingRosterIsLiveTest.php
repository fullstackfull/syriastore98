<?php

namespace Tests\Unit\Commerce;

use PHPUnit\Framework\TestCase;

/**
 * `GAP-1112` / `GAP-1009` — THE PER-STORE REFUND-SETTING MUTATION ROSTER STILL MEASURES SOMETHING.
 * =================================================================================================
 *
 * `tests/Support/bin/mutate.py`'s docstring records the fifth way a mutation run lies: an entry
 * stops measuring anything the moment an unrelated change edits the line it quotes, and no gate says
 * so. `MutationHarnessAnchorsResolveTest` measured 41 harnesses carrying at least one such arm.
 * `check()` is `mutate.py`'s own cheap answer — it reads files and runs nothing — and this calls it
 * for the refund-setting roster.
 *
 * **WHY THIS ROSTER IS WORTH GUARDING AND NOT MERELY WORTH HAVING: ONE OF ITS ARMS SURVIVED THE
 * CASES THIS SLICE FIRST WROTE.** `K2` is the plausible wrong fix — keying the writer on
 * `(store_id, name)` and taking `first()`, i.e. the LOWEST id. It passed every case in
 * `RefundSettingIsPerStoreTest` as first written, because with that key in place no save ever
 * creates a second row, so the lowest and the highest id are the same row and the two readings
 * cannot disagree. They disagree on exactly one population: a store that ALREADY holds the rows the
 * per-user writer left behind — which is the population `GAP-1112`'s own note names as the reason
 * the naive fix was declined. `test_a_merchants_save_reaches_the_gate_on_a_store_that_already_holds
 * _duplicate_rows` exists because `K2` survived, and it is the only case that kills it. An anchor
 * that went dead on that entry would silently return the slice to the state the run found.
 *
 * **AND IT CARRIES A DECLARED SURVIVOR**, `EQ1`: the readers' own spelling of the same row
 * (`orderBy('id')->get()->last()`). It must SURVIVE, so the cases are pinned to the row the writer
 * lands on rather than to the way it is spelled. `check()` validates the `expected` field too, so a
 * typo there is a dead arm like any other.
 *
 * WHY NOT THE FULL `run()`: it applies every mutation and runs a case for each, so it is minutes and
 * it writes to the working tree.
 *
 * WHAT A FAILURE HERE MEANS: not that the product is broken, but that a mutation has stopped proving
 * anything — usually because a change moved or reworded the line it quotes. Re-point the entry at
 * the code as it now stands and re-run the roster. Deleting it is how a guard disappears quietly.
 */
class RefundSettingRosterIsLiveTest extends TestCase
{
    private const ROSTER = 'tests/Support/bin/mutate-gap1112-gap1009-per-store-refund-setting.py';

    /** Computed, not `base_path()`: this is a plain TestCase and boots no container. */
    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return array{0: int, 1: string} exit status and combined output */
    private function runChecker(): array
    {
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

        $command = 'cd ' . escapeshellarg($this->root()) . ' && python3 -c ' . escapeshellarg($program)
            . ' ' . escapeshellarg($this->root() . '/' . self::ROSTER) . ' 2>&1';

        exec($command, $lines, $status);

        return [$status, implode("\n", $lines)];
    }

    public function test_the_roster_file_is_where_this_test_says_it_is(): void
    {
        $this->assertFileExists(
            $this->root() . '/' . self::ROSTER,
            'the per-store refund-setting roster has moved or been deleted. If it was deleted, say '
            . 'in the commit which behaviours stopped being mutation-proved; do not simply delete '
            . 'this test with it.'
        );
    }

    public function test_every_anchor_and_filter_in_the_refund_setting_roster_is_live(): void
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
                'the checker did not report a roster size, so its exit status says nothing about '
                . "this slice's mutations. Output:\n" . $output
            );
        }

        $this->assertGreaterThanOrEqual(
            11,
            (int) $size[1],
            'the per-store refund-setting roster has shrunk to ' . $size[1] . ' mutations. It '
            . 'covered eleven: the per-user key restored against four separate cases (the row '
            . 'count, the stuck inspection switch, the first-saver-cannot-change-it case and the '
            . "`J371` confirmation marker), the plausible wrong fix that takes the LOWEST id, the "
            . '`name` predicate dropped, the empty-store refusal removed, the store predicate '
            . 'dropped from the lookup, the created row written with a null store_id, `user_id` '
            . "left as the previous saver, and one DECLARED SURVIVOR -- the readers' own spelling "
            . "of the same row.\n" . $output
        );

        $this->assertSame(
            0,
            $status,
            'A mutation in ' . self::ROSTER . " no longer measures anything.\n\n"
            . "This is NOT a product failure. An anchor that occurs zero times changes nothing when\n"
            . "applied, so its case passes and the mutation reads as 'survived' -- and a --filter\n"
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

        $command = 'cd ' . escapeshellarg($this->root()) . ' && python3 -c ' . escapeshellarg($program) . ' 2>&1';

        exec($command, $lines, $status);

        $this->assertNotSame(
            0,
            $status,
            "the checker accepted an anchor that occurs in no file, so a green run of the case "
            . "above would mean nothing.\n" . implode("\n", $lines)
        );
    }
}
