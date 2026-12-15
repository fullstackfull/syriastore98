<?php

namespace Tests\Unit\Commerce;

use PHPUnit\Framework\TestCase;

/**
 * GAP-280 — THE FOREIGN-CART-LINE MUTATION ROSTER STILL MEASURES SOMETHING.
 * =================================================================================================
 *
 * `tests/Support/bin/mutate.py`'s own docstring records the FIFTH way a mutation run lies: an entry
 * stops measuring anything the moment an unrelated change edits the line it quotes, and NOTHING
 * says so. Measured 2026-12-03 on the two `J39` rosters — four anchors were dead, each printing
 * `anchor appears 0 times -- NOT APPLIED, proves nothing`, two of them killed by the very fixes
 * they were written to guard. `check()` is `mutate.py`'s own cheap answer and says it *"belongs in
 * CI"*; this calls it for the GAP-280 roster, after the coupon-cap, channel-import and
 * payment-status rosters already covered the same way.
 *
 * WHY THIS ROSTER IN PARTICULAR. Three of its thirteen entries are the REVERT of one of the three
 * sites GAP-280 closed — the signed-in reader, the guest reader and `Product::ProductPrice()` — and
 * the revert is this project's stricter-than-TDD rule made repeatable. Two more drive the shared
 * predicate in BOTH directions, which is the only way a three-outcome rule can be shown not to have
 * drifted: tightened to equality it starts dropping legacy `store_id IS NULL` lines a working
 * storefront depends on, and loosened to always-false the entire fix is inert while every line of it
 * is still present to read. A dead anchor in either of those leaves the rule with no guard at all.
 *
 * AND ONE ENTRY GUARDS SOMETHING THIS CHANGE DID NOT TOUCH: `GuardsGatewayReturn`'s checkout gate is
 * now PRE-EMPTED by the readers rather than removed, and seven checkout writers still depend on it
 * for a basket array assembled some other way. Mutation 11 disarms it and the replaced contract case
 * in `ForeignProductCartReadFeedsTheGateTest` must notice.
 *
 * WHY NOT THE FULL `run()`: it applies every mutation and runs a test case for each, so it is
 * minutes and it writes to the working tree. `check()` reads files and runs nothing.
 *
 * WHAT A FAILURE HERE MEANS: not that the product is broken, but that a mutation has stopped proving
 * anything — usually because a refactor moved or reworded the line it quotes. Re-point the entry and
 * re-run the roster. Deleting it is how a guard disappears quietly.
 */
class ForeignCartLineMutationRosterIsLiveTest extends TestCase
{
    private const ROSTER = 'tests/Support/bin/mutate-gap280-foreign-cart-line.py';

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
            'the GAP-280 roster has moved or been deleted. If it was deleted, say in the commit '
            . 'which behaviours stopped being mutation-proved; do not simply delete this test with it.'
        );
    }

    public function test_every_anchor_and_filter_in_the_foreign_cart_line_roster_is_live(): void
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
            21,
            (int) $size[1],
            'the GAP-280 roster has shrunk to ' . $size[1] . ' mutations. It covered twenty-one: the '
            . 'revert of each of the three sites (the signed-in reader, the guest reader and '
            . 'Product::ProductPrice()), the shared predicate tightened to equality and loosened to '
            . 'always-false, the foreign `reason` collapsed into the deleted vocabulary on each arm, '
            . 'the shopper sentence suppressed, its Arabic translation deleted, GAP-241\'s name gate '
            . 'relaxed, the checkout gate disarmed, the engine\'s refusal narrowed to non-variant '
            . 'lines, the tenant source swapped for getCurrentStore(), and -- the four this slice '
            . 'could least afford to lose -- the checkout gate\'s table consultation removed, its '
            . 'bound removed (which refuses a MIXED basket and reverses the decision), the other '
            . "store's name put into the table-side refusal, and that refusal's ownership test "
            . 'dropped; and the four that pin the rest of that repair -- the refusal that '
            . 'replaces the false empty-cart sentence on place_order, the table-side reader '
            . 'going blind for all sixteen empty-basket branches, the remove control losing its '
            . 'handler class, and the guest web writer emptying the whole cookie basket again. '
            . 'Entries disappearing is '
            . "how a basket total quietly stops being mutation-proved.\n" . $output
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
            'the checker accepted an anchor that occurs in no file, so the case above proves '
            . "nothing about this slice's roster:\n" . implode("\n", $lines)
        );
    }
}
