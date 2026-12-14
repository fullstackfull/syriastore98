<?php

namespace Tests\Unit\Commerce;

use PHPUnit\Framework\TestCase;

/**
 * `GAP-214` / `GAP-203` RESIDUAL — THE GATEWAY-RETURN REDEMPTION ROSTER STILL MEASURES SOMETHING.
 * =================================================================================================
 *
 * `tests/Support/bin/mutate.py`'s own docstring records the fifth way a mutation run lies: an entry
 * stops measuring anything the moment an unrelated change edits the line it quotes, and no gate says
 * so — it prints `anchor appears 0 times -- NOT APPLIED, proves nothing`, in a run nobody performs.
 * `check()` is its cheap answer and says it *"belongs in CI"*; this calls it for the reward-return
 * roster, after `Tests\Unit\Commerce\CouponCapMutationRosterIsLiveTest` and its siblings.
 *
 * **WHY THIS ROSTER IN PARTICULAR.** Two of its seventeen entries protect a property **no
 * behavioural case in this suite can hold**: that the four gateway returns which cannot be driven
 * here still ask the guard at all. AuthorizeNet fatals on its own SDK setup before it reaches its
 * order writer, Khalti and NMI would reach a provider host from a container that HAS outbound
 * egress, and PayU's writer is unrouted. For those four the structural census is the only control,
 * and a dead anchor in M12 leaves a money path with nothing watching it.
 *
 * **AND TWO ENTRIES ARE DECLARED `survives`, WHICH IS WHY THE SIZE IS ASSERTED AND NOT JUST THE
 * STATUS.** M14 and M15 record two operands that read as independent controls and are not — each is
 * covered by its neighbour in the same `if`. Both were MEASURED rather than assumed: the roster's
 * first run had two genuine survivors, and one of them (the empty-stored-id half) was a real dead
 * guard that was then removed from the code. An entry disappearing from this roster is how such a
 * measurement quietly becomes a claim again.
 *
 * WHY NOT THE FULL `run()`: it applies every mutation and runs a test case for each, so it is
 * minutes and it writes to the working tree. `check()` reads files and runs nothing.
 *
 * WHAT A FAILURE HERE MEANS: not that the product is broken, but that a mutation has stopped
 * proving anything — usually because a refactor moved or reworded the line it quotes. Re-point the
 * entry and re-run the roster. Deleting it is how a guard disappears quietly.
 */
class RewardReturnPrincipalMutationRosterIsLiveTest extends TestCase
{
    private const ROSTER = 'tests/Support/bin/mutate-gap214-reward-return-principal.py';

    /** The seventeen entries recorded in the roster's own docstring and in the slice's hand-back. */
    private const SIZE = 18;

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
            'the reward-return roster has moved or been deleted. If it was deleted, say in the commit '
            . 'which behaviours stopped being mutation-proved; do not simply delete this test with it.'
        );
    }

    public function test_every_anchor_and_filter_in_the_reward_return_roster_is_live(): void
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
            self::SIZE,
            (int) $size[1],
            'the reward-return roster has shrunk to ' . $size[1] . ' mutations. It covered '
            . self::SIZE . ': the withdrawal made a no-op; the removal softened to an `off` the '
            . 'vendored listener still reads as truthy; `final_amount_point` left beside a withdrawn '
            . 'redemption; the request bag left carrying a query-string copy of the flag; the log '
            . 'line dropped; a return that claimed nothing withdrawn from and logged anyway; the '
            . 'scalar test dropped; the positive-id test dropped; `filter_var` relaxed to a cast; the '
            . 'identity comparison forced true and forced false; the DEFAULT guard reading the '
            . 'decision instead of `customers`; the file bag not consulted; PayU no longer asking '
            . '(which only the structural census can see); a driven writer discarding the array the '
            . "guard hands back; and the two declared-equivalent operands.\n" . $output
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
