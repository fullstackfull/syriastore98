<?php

namespace Tests\Unit\Marketing;

use PHPUnit\Framework\TestCase;

/**
 * `MKT-005` / `GAP-191` — THE MEMBERSHIP-TIER MUTATION ROSTER STILL MEASURES SOMETHING.
 * =================================================================================================
 *
 * `tests/Support/bin/mutate.py`'s docstring records the fifth way a mutation run lies: an entry
 * stops measuring anything the moment an unrelated change edits the line it quotes, and no gate says
 * so. Measured 2026-12-03 on the two `J39` rosters — four anchors were dead, each printing
 * `anchor appears 0 times -- NOT APPLIED, proves nothing`, with nothing in the suite running either
 * script. `check()` is `mutate.py`'s own cheap answer and says it *"belongs in CI"*; this calls it
 * for the tier roster, after the catalogue, channel-import and coupon-cap rosters.
 *
 * **WHY THIS ROSTER IS WORTH GUARDING AND NOT JUST WORTH HAVING.** Its first run found a real hole,
 * and the hole was in the owner's own ruling. `MKT005/M3` makes `ProgrammeTier::publicPayload()` fall
 * back to `customer_segments.name` — the merchant's internal label — and **every rendered case
 * SURVIVED it**, because `publishedFor()` already refuses a row with no public name, so the fallback
 * was unreachable through the page. Two independent guards hold the ruling and the suite was proving
 * only the first. The answer was a case that asks the function directly
 * (`test_the_public_payload_never_falls_back_to_the_internal_name`), and M3 is now CAUGHT. A dead
 * anchor on that entry would quietly return the slice to the state the run found.
 *
 * **AND IT HAS ALREADY EARNED ITS KEEP A SECOND TIME, INSIDE THE SLICE THAT ADDED IT.** When the tier
 * edit endpoint was written it re-stated the same four validation rules — that is what it is for —
 * and `M8`'s anchor stopped being unique the moment it existed. `check()` answered *"anchor appears 2
 * times ... this mutation proves NOTHING"* before any test ran, so the entry was re-pointed at a line
 * only `store()` has and the refusal it used to drive is now driven at the tier endpoint by `M11`.
 * Without this file that mutation would have printed `SURVIVED` at the next human run, months later.
 *
 * WHY NOT THE FULL `run()`: it applies every mutation and runs a test case for each, so it is minutes
 * and it writes to the working tree. `check()` reads files and runs nothing.
 *
 * WHAT A FAILURE HERE MEANS: not that the product is broken, but that a mutation has stopped proving
 * anything — usually because a refactor moved or reworded the line it quotes. Re-point the entry and
 * re-run the roster. Deleting it is how a guard disappears quietly.
 */
class MembershipTierMutationRosterIsLiveTest extends TestCase
{
    private const ROSTER = 'tests/Support/bin/mutate-mkt005-membership-tier.py';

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
            'the membership-tier roster has moved or been deleted. If it was deleted, say in the '
            . 'commit which behaviours stopped being mutation-proved; do not simply delete this test '
            . 'with it.'
        );
    }

    public function test_every_anchor_and_filter_in_the_membership_tier_roster_is_live(): void
    {
        [$status, $output] = $this->runChecker();

        /*
         * THE SIZE LINE IS THE PREMISE. `check()` prints `roster=<n> dead_anchors=<a>
         * dead_filters=<f>`, and a checker handed an empty list would print `roster=0` and exit 0 — a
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
            12,
            (int) $size[1],
            'the membership-tier roster has shrunk to ' . $size[1] . ' mutations. It covered twelve: '
            . 'the published filter dropped (the revert), the empty-public-name filter dropped, the '
            . 'internal segment name published to the shopper, the store taken from the slug instead '
            . 'of the shopper, the ladder inverted, the empty state written in English instead of '
            . 'through __(), the account-area link offered by a shop with no published tier, the '
            . 'create form no longer validating the segment kind, the create form writing the tier on '
            . 'the UPSERT path (the regression this slice shipped and fixed), the tier endpoint no '
            . 'longer requiring a shopper-facing name, the tier form no longer carrying the stored '
            . 'wording back, and the declared survivor that re-states the store predicate in holds(). '
            . "The third is the owner's disclosure ruling and survived its first run; the eighth was "
            . "re-pointed because `updateTier()` made its original anchor non-unique.\n" . $output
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
