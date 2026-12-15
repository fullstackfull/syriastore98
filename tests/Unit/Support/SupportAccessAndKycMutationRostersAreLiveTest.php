<?php

namespace Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * THE SUPPORT-ACCESS AND KYC MUTATION ROSTERS STILL MEASURE SOMETHING.
 * =================================================================================================
 *
 * WRITTEN BECAUSE ONE OF THEM HAD STOPPED, AND NOTHING SAID SO. On 2026-12-12 the ops/admin lane
 * made `support_access.enforce` environment-aware — a correct change — and in doing so moved the
 * line `tests/Support/bin/mutate-j30-j31.py` quoted for its most safety-relevant entry: *"switch
 * enforcement on, which the owner's answer does NOT authorise"*. An anchor that occurs zero times
 * is not applied, so its test passes, so the entry reads as caught and **the roster still printed
 * `ALL CAUGHT`**. Measured 2026-12-13: `roster=13 dead_anchors=1`. For one day the roster that
 * exists to prove the owner's `J30` answer is honoured could not have noticed somebody switching
 * enforcement on.
 *
 * `mutate.py`'s own docstring names this as the fifth way a mutation run lies and says `check()`
 * *"belongs in CI"*. Four rosters are covered here; the fifth support-access one
 * (`mutate-support004-scoped-console.py`) already has its own gate in
 * `Tests\Unit\Saas\ScopedSupportConsoleMutationRosterIsLiveTest`, and is deliberately not gated
 * twice — a second copy of a guard is the same hazard as a second copy of a figure.
 *
 * WHY THESE FOUR ARE WORTH A GATE, one sentence each:
 *   • `mutate-j30-j31.py` — the two owner decisions of 2026-11-30 themselves. Its entries assert
 *     that the KYC cells the owner left EMPTY stay empty, that the ones they filled are not
 *     quietly edited, that the consent screen refuses the operator, and that enforcement stays off.
 *   • `mutate-support-access-enforcement.py` — the enforced door, the grace window and the
 *     schema-absent posture, i.e. every branch that decides whether support is refused.
 *   • `mutate-gap379-verification-entry.py` — the merchant's only route to their own verification
 *     screen, including a store id taken from request input as a declared survivor.
 *   • `mutate-j31-shipped-document-policy.py` — the shipped document list, two of whose entries
 *     mutate `config/kyc.php` rather than `app/`, because the fault class is a POLICY fault.
 *
 * WHY NOT THE FULL `run()`: it applies every mutation and runs a case for each — minutes, and it
 * writes to the working tree, which `CLAUDE.md` forbids while a suite is running in the same
 * worktree. `check()` reads files and runs nothing.
 *
 * WHAT A FAILURE HERE MEANS: not that the product is broken, but that a mutation has stopped
 * proving anything, usually because a change moved or reworded the line it quotes. Re-point the
 * entry at the code as it now stands and re-run that one mutation to confirm it is still CAUGHT.
 * Deleting the entry is how a guard disappears quietly.
 */
class SupportAccessAndKycMutationRostersAreLiveTest extends TestCase
{
    /**
     * Roster => the number of entries it had when this gate was written.
     *
     * The size is asserted as a FLOOR, not an equality: an entry added later is welcome, an entry
     * that disappears is the thing to notice. A checker handed an empty list prints `roster=0` and
     * exits 0 — a green run over nothing, which is the vacuous-census failure this project has met
     * repeatedly — so the floor is the premise that makes the exit status mean anything.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function rosters(): array
    {
        return [
            'J30/J31 — the two owner decisions of 2026-11-30' => [
                'tests/Support/bin/mutate-j30-j31.py', 13,
            ],
            'SUPPORT-004 — the enforced door, grace window and schema posture' => [
                'tests/Support/bin/mutate-support-access-enforcement.py', 24,
            ],
            'GAP-379 — the merchant entry point to their verification screen' => [
                'tests/Support/bin/mutate-gap379-verification-entry.py', 8,
            ],
            'KYC-001 — the shipped document policy' => [
                'tests/Support/bin/mutate-j31-shipped-document-policy.py', 4,
            ],
        ];
    }

    /** @return array{0: int, 1: string} exit status and combined output */
    private function runChecker(string $roster): array
    {
        $root = dirname(__DIR__, 3);

        /*
         * The rosters are modules with hyphens in their names, so none can be `import`ed; each is
         * loaded by path, exactly as a human running it would. `-I` is deliberately NOT passed: the
         * roster imports `mutate` from its own directory, which is the whole point.
         *
         * Loading a roster EXECUTES it top to bottom, so this is only safe for a file whose run is
         * behind `if __name__ == "__main__":` — asserted for each of the four below, because 16 of
         * the repository's 260 rosters have no such guard and importing one of those performs a
         * full mutation run against the working tree.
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
            . ' ' . escapeshellarg($root . '/' . $roster) . ' 2>&1';

        exec($command, $lines, $status);

        return [$status, implode("\n", $lines)];
    }

    #[DataProvider('rosters')]
    public function test_the_roster_is_where_this_gate_says_it_is(string $roster, int $size): void
    {
        $this->assertFileExists(
            dirname(__DIR__, 3) . '/' . $roster,
            $roster . ' has moved or been deleted. If it was deleted, say in the commit which '
            . 'behaviours stopped being mutation-proved; do not simply delete this gate with it. '
            . 'It carried ' . $size . ' entries.'
        );
    }

    /**
     * THE RUN BEHIND `__main__`, AND `--check` MEANING WHAT IT SAYS.
     *
     * Both halves are the defect that hid the dead anchor. `mutate-j30-j31.py` called `run()`
     * directly from its `__main__` block, so `--check` was accepted and IGNORED: a reader asking
     * for the cheap static read got a full 13-mutation run that writes to the working tree, and
     * nobody ran it that way often enough to see `anchor appears 0 times` scroll past. And without
     * the `__main__` guard, the import this gate performs would itself run the roster.
     */
    #[DataProvider('rosters')]
    public function test_the_roster_runs_only_as_a_program_and_honours_check(string $roster): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $roster);

        $this->assertStringContainsString(
            '__name__',
            $source,
            $roster . ' has no `if __name__ == "__main__":` guard, so merely IMPORTING it applies '
            . 'every mutation and runs a test for each, against the working tree. This gate imports '
            . 'it, so an unguarded roster would turn a Unit test into a multi-minute mutation run.'
        );

        $this->assertMatchesRegularExpression(
            '/sys\.exit\(\s*main\(/',
            $source,
            $roster . ' no longer dispatches through `mutate.main()`, so `--check` is accepted and '
            . 'IGNORED and the whole roster runs instead. That is exactly how the dead anchor in '
            . 'mutate-j30-j31.py survived a day: the cheap static read nobody could perform.'
        );
    }

    #[DataProvider('rosters')]
    public function test_every_anchor_and_filter_is_live(string $roster, int $size): void
    {
        [$status, $output] = $this->runChecker($roster);

        if (! preg_match('/roster=(\d+)\b/', $output, $reported)) {
            $this->fail(
                'the checker did not report a roster size for ' . $roster . ', so its exit status '
                . "says nothing about these mutations. Output:\n" . $output
            );
        }

        $this->assertGreaterThanOrEqual(
            $size,
            (int) $reported[1],
            $roster . ' has shrunk from ' . $size . ' entries to ' . $reported[1] . '. Entries '
            . "disappearing is how a behaviour quietly stops being mutation-proved.\n" . $output
        );

        $this->assertSame(
            0,
            $status,
            'A mutation in ' . $roster . " no longer measures anything.\n\n"
            . "This is NOT a product failure. An anchor that occurs zero times changes nothing when\n"
            . "applied, so its test passes and the entry reads as CAUGHT -- the roster prints ALL\n"
            . "CAUGHT over a guard that is gone. A --filter naming no method is the same shape:\n"
            . "PHPUnit exits 0 over an empty selection, which is indistinguishable from a pass.\n"
            . "Re-point the entry at the code as it now stands, run that one mutation to confirm it\n"
            . "is CAUGHT again, and say in the commit what had stopped being proved.\n\n"
            . $output
        );
    }

    /**
     * THE CHECKER'S OWN POSITIVE CONTROL.
     *
     * Without it, a `check()` that always exited 0 — or a `python3` that is not on `PATH`, whose
     * `exec()` status this test would also read as success — would make every case above
     * permanently green. A deliberately dead anchor goes through the same path and must be refused.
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
            "the checker accepted an anchor that occurs in no file, so every case above proves "
            . "nothing about these rosters:\n" . implode("\n", $lines)
        );
    }
}
