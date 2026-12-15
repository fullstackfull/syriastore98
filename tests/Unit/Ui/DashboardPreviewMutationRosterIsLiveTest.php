<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * `P01-LEDGER-OWN-05` — THE DASHBOARD-PREVIEW MUTATION ROSTER STILL MEASURES SOMETHING.
 * =================================================================================================
 *
 * `tests/Support/bin/mutate.py`'s own docstring records the fifth way a mutation run lies: an entry
 * stops measuring anything the moment an unrelated change edits the line it quotes, and no gate says
 * so — four anchors were found dead across the two `J39` rosters on 2026-12-03, two of them killed
 * by the very fixes they were written to guard. `check()` is that file's own cheap answer and says
 * it *"belongs in CI"*; this calls it for the roster that guards the Phase 02 preview fixture's
 * order-value figure, after the catalogue, channel-import and coupon-cap rosters.
 *
 * WHY THIS ROSTER IN PARTICULAR. The fixture it guards is a FIXTURE: nothing a merchant sees depends
 * on it, so a regression there is invisible to every product test and shows up only as a browser
 * suite measuring a figure nobody built. Its four fixture mutations are the ways the repair could be
 * undone while 160 browser checks still report green, and the fifth proves the control is not
 * comparing two identical lists.
 *
 * WHAT A FAILURE HERE MEANS: not that the product is broken, but that a mutation has stopped proving
 * anything — usually because a change moved or reworded the line it quotes. Re-point the entry and
 * re-run the roster. Deleting it is how a guard disappears quietly.
 */
class DashboardPreviewMutationRosterIsLiveTest extends TestCase
{
    private const ROSTER = 'tests/Support/bin/mutate-p01-own-05-dashboard-preview-figure.py';

    /** @return array{0: int, 1: string} exit status and combined output */
    private function runChecker(): array
    {
        $root = dirname(__DIR__, 3);

        /* Loaded by path, exactly as a human running it would: the roster's name has hyphens, so it
           cannot be `import`ed. `-I` is deliberately NOT used — the script imports `mutate` from its
           own directory, which is the point. */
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
            'the dashboard-preview roster has moved or been deleted. If it was deleted, say in the '
            . 'commit which behaviours stopped being mutation-proved; do not simply delete this test '
            . 'with it.'
        );
    }

    public function test_every_anchor_and_filter_in_the_dashboard_preview_roster_is_live(): void
    {
        [$status, $output] = $this->runChecker();

        /* THE SIZE LINE IS THE PREMISE. A checker handed an empty list prints `roster=0` and exits
           0 — a green run over nothing, which is the vacuous-census failure this project has met
           repeatedly. Refused before the status is looked at. */
        if (! preg_match('/roster=(\d+)\b/', $output, $size)) {
            $this->fail(
                "the checker did not report a roster size, so its exit status says nothing about "
                . "this slice's mutations. Output:\n" . $output
            );
        }

        $this->assertGreaterThanOrEqual(
            5,
            (int) $size[1],
            'the dashboard-preview roster has shrunk to ' . $size[1] . ' mutations. It covered five: '
            . "the metric's caveat dropped from the fixture, the figure built from a NULL result, a "
            . 'second MetricResult::make() appearing, the carrier removed altogether (the state '
            . "`P01-LEDGER-OWN-05` recorded), and the control's unrecorded-currency seed replaced by "
            . "a recorded one. Entries disappearing is how a fixture quietly goes back to inventing "
            . "the caveats CaveatedFigure exists to keep attached to a number.\n" . $output
        );

        $this->assertSame(
            0,
            $status,
            'A mutation in ' . self::ROSTER . " no longer measures anything.\n\n"
            . "This is NOT a product failure. An anchor that occurs zero times changes nothing when\n"
            . "applied, so its test passes and the mutation reads as 'survived' — or worse, as 'the\n"
            . "code is fine'. A filter naming a method that no longer exists selects no test, and\n"
            . "PHPUnit exits 0 over an empty selection.\n\n" . $output
        );
    }
}
