<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P2.5-F-02` / `P06-06` / `P2.5-G-03` — THIS LANE'S MUTATION ROSTERS STILL MEASURE SOMETHING.
 * =================================================================================================
 *
 * `tests/Support/bin/mutate-p25-f02-menu-editor.py` inverts every claim the two menu-editor
 * instruments make. A mutation stops measuring anything the moment an unrelated change edits the
 * text it quotes, and nothing says so: an anchor that occurs zero times changes no bytes, so its
 * test passes and the entry reads as "survived" — or, with `--filter` naming a method that no
 * longer exists, PHPUnit exits 0 over an empty selection, which is indistinguishable from a pass.
 * `mutate.py` ships `check()` for exactly this and says it belongs in CI. This calls it, in the
 * shape `Tests\Unit\Catalogue\CatalogueMutationRosterIsLiveTest` established.
 *
 * IT EARNED ITS PLACE ON THE FIRST RUN, before a single mutation was applied: `--check` rejected
 * two of the ten anchors — one quoting three lines of context that did not exist in that order
 * (zero occurrences), one quoting a `Form::label('menu_name', …)` line that appears twice because
 * both dead branches carry it. Both would have printed "survived" in a full run and been read as
 * weak assertions in the tests rather than as broken anchors in the roster.
 *
 * WHY NOT THE FULL `run()`. It applies every mutation and runs a test case for each — minutes, and
 * it writes to the working tree. `check()` reads files and runs nothing.
 *
 * WHAT A FAILURE HERE MEANS. Not that the product is broken: that one of the registered rosters'
 * inversions has stopped proving anything. (The count is deliberately not quoted here: each roster
 * carries its own floor below, and a figure restated in prose is the drift this file exists to
 * catch.) Re-point it at the code as it stands and re-run the roster. Do not
 * delete the entry — that is how a guard disappears quietly.
 */
final class UiMutationRostersAreLiveTest extends TestCase
{
    /**
     * Roster => the smallest size that still covers the slice it was written for.
     *
     * A FLOOR PER ROSTER, not an exact count: an exact figure duplicated here would have to move
     * with every entry added, and a figure nothing forces you to update is the drift this
     * repository records everywhere. A floor only fires when entries DISAPPEAR, which is the
     * failure worth catching -- a slice quietly stopping being mutation-proved.
     */
    private const ROSTERS = [
        'tests/Support/bin/mutate-p25-f02-menu-editor.py' => 12,
        'tests/Support/bin/mutate-p06-06-coupon-pdf.py' => 7,
        'tests/Support/bin/mutate-p25-g03-evidence-tree-coverage.py' => 10,
        'tests/Support/bin/mutate-p25-f02-staff-roster.py' => 12,
        'tests/Support/bin/mutate-p06-06-brand-ink-space.py' => 18,
        'tests/Support/bin/mutate-p25-f02-brand-as-text-utility.py' => 21,

        /*
         * REGISTERED 2026-12-13, AND IT WAS ALREADY BROKEN WHEN IT ARRIVED -- which is the whole
         * argument for this file. `mutate-gap179-slice3.py` had been written for slice 3 and
         * registered NOWHERE, so nothing asked whether its anchors were still live. One was not:
         * mutation 4 quoted the exemption reason string in `PlanCouponScreenLegibilityTest`, and
         * correcting the word `unrouted` in that string left the anchor matching ZERO times. A
         * mutation that changes no bytes prints "survived", which reads as a weak assertion in the
         * test rather than as a broken roster -- found only by running the roster by hand. It also
         * had to gain `--check` support (it called `run()` directly), which is why it could not
         * have been registered here before.
         */
        'tests/Support/bin/mutate-gap179-slice3.py' => 14,
    ];

    /** @return array{0: int, 1: string} exit status and combined output */
    private function runChecker(string $roster): array
    {
        $root = dirname(__DIR__, 3);

        /*
         * The roster has a hyphen in its name, so it cannot be `import`ed; it is loaded by path,
         * exactly as a human running it would. `-I` is deliberately NOT passed: the roster imports
         * `mutate` from its own directory, which is the point.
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

    #[Test]
    public function test_every_roster_file_is_where_this_test_says_it_is(): void
    {
        foreach (array_keys(self::ROSTERS) as $roster) {
            $this->assertFileExists(dirname(__DIR__, 3) . '/' . $roster, sprintf(
                '%s has moved or been deleted. If it was deleted, say in the commit which '
                . 'inversions stopped being proved; do not delete this test with it.',
                $roster,
            ));
        }
    }

    #[Test]
    public function test_every_anchor_and_filter_in_every_roster_is_live(): void
    {
        foreach (self::ROSTERS as $roster => $floor) {
            $this->assertRosterIsLive($roster, $floor);
        }
    }

    private function assertRosterIsLive(string $roster, int $floor): void
    {
        [$status, $output] = $this->runChecker($roster);

        /*
         * THE SIZE LINE IS THE PREMISE. `check()` prints `roster=<n> dead_anchors=<a>
         * dead_filters=<f>`, and a checker handed an empty list prints `roster=0` and exits 0 — a
         * green run over nothing, which is the same failure as a regex that matches nothing. This
         * refuses that before it looks at the status.
         */
        if (! preg_match('/roster=(\d+)\b/', $output, $size)) {
            $this->fail(sprintf('%s reported no roster size, so its exit status says nothing '
                . "about that slice's mutations. Output:\n%s", $roster, $output));
        }

        $this->assertGreaterThanOrEqual($floor, (int) $size[1], sprintf(
            '%s has shrunk to %s mutations, below the %d it covered when it was written. Entries '
            . 'disappearing is how a slice quietly stops being mutation-proved, and it does not '
            . 'show up anywhere else: a roster with fewer entries still exits 0. Read the roster\'s '
            . 'own docstring for what each entry was for before lowering this floor -- several of '
            . "them exist BECAUSE they survived once and improved the test.\n%s",
            $roster, $size[1], $floor, $output,
        ));

        $this->assertSame(0, $status, 'A mutation in ' . $roster . " no longer measures "
            . "anything.\n\nThis is NOT a product failure. An anchor that occurs zero times "
            . "changes nothing when applied, so its test passes and the entry reads as "
            . "'survived'; a --filter naming no method makes PHPUnit exit 0 over an empty "
            . "selection, which looks exactly like a pass. Re-point the entry at the code as it "
            . "now stands and re-run the roster — do not delete it.\n\n" . $output);
    }
}
