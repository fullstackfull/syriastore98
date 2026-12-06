<?php

namespace Tests\Unit\Commerce;

use PHPUnit\Framework\TestCase;

/**
 * `P04-P2-02` — THE COUPON-CAP MUTATION ROSTER STILL MEASURES SOMETHING.
 * =================================================================================================
 *
 * `tests/Support/bin/mutate.py`'s own docstring records the fifth way a mutation run lies: an entry
 * stops measuring anything the moment an unrelated change edits the line it quotes, and no gate
 * says so. Measured 2026-12-03 on the two `J39` rosters — four anchors were dead, each printing
 * `anchor appears 0 times -- NOT APPLIED, proves nothing`, with nothing in the suite running either
 * script. `check()` is `mutate.py`'s own cheap answer and says it *"belongs in CI"*; this calls it
 * for the coupon-cap roster, after `Tests\Unit\Catalogue\CatalogueMutationRosterIsLiveTest` and
 * `Tests\Unit\Commerce\ChannelImportMutationRosterIsLiveTest`.
 *
 * **THIS ROSTER CARRIES A WEIGHT THE OTHERS DO NOT, AND IT IS WORTH BEING EXPLICIT ABOUT.** Five of
 * its fifteen entries exist to protect a property **no behavioural test in this suite can hold**:
 * which coupon reads are LOCKING. The suite runs on SQLite, where `lockForUpdate()` compiles to
 * nothing, so removing it from a COUNT breaks nothing here — while on a real MariaDB that single
 * edit is measured to restore the overspend (7 of 8 concurrent children redeeming a
 * `coupon_limit = 1` coupon). Those five mutations are driven against a STRUCTURAL ratchet, and a
 * dead anchor in any of them leaves a money cap with no guard at all in the suite.
 *
 * **M14's ANCHOR WAS DEAD ON THE FIRST RUN, WHICH IS THE ARGUMENT FOR THIS FILE RATHER THAN A
 * HYPOTHETICAL ONE.** It quoted `// Idempotence`, a comment the fix had replaced with a block
 * docblock minutes earlier, so it printed `anchor appears 0 times` and the removal of the
 * recorder's serialisation statement was proved by nothing. It was re-pointed and is now CAUGHT.
 * One entry in fifteen was already stale before the roster was first committed.
 *
 * WHY NOT THE FULL `run()`: it applies every mutation and runs a test case for each, so it is
 * minutes and it writes to the working tree. `check()` reads files and runs nothing.
 *
 * WHAT A FAILURE HERE MEANS: not that the product is broken, but that a mutation has stopped
 * proving anything — usually because a refactor moved or reworded the line it quotes. Re-point the
 * entry and re-run the roster. Deleting it is how a guard disappears quietly.
 */
class CouponCapMutationRosterIsLiveTest extends TestCase
{
    private const ROSTER = 'tests/Support/bin/mutate-p04p202-coupon-redemption-cap.py';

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
            'the coupon-cap roster has moved or been deleted. If it was deleted, say in the commit '
            . 'which behaviours stopped being mutation-proved; do not simply delete this test with it.'
        );
    }

    public function test_every_anchor_and_filter_in_the_coupon_cap_roster_is_live(): void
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
            20,
            (int) $size[1],
            'the coupon-cap roster has shrunk to ' . $size[1] . ' mutations. It covered twenty: '
            . 'the original fifteen, plus the five added when an independent review found F1 and '
            . 'F2 -- the stock give-back, the cart give-back and the intake-claim release each '
            . 'removed from the refusal\'s compensation, the per-user e-mail limb\'s lock put back '
            . 'over its JOIN, and the two cap thresholds read off the Cachable model again. '
            . 'The original fifteen were '
            . 'when it was written: the claim removed from each of the two API order writers, '
            . '"refuse unless OK" on each of them, the lock dropped from each of the four locking '
            . 'reads, the recorder reverting to a Cachable Eloquent read, the total cap off by one, '
            . 'the legacy per-user e-mail limb dropped, the tenant predicate dropped, '
            . '`coupon_limit = 0` read as exhausted, the own-order exclusion dropped, and the '
            . "per-user refusal answering the total cap's message. Entries disappearing is how a "
            . "money cap quietly stops being mutation-proved.\n" . $output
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
