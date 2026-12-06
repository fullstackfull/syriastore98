<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P2.5-F-02` — THE MENU EDITOR'S MUTATION ROSTER STILL MEASURES SOMETHING.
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
 * WHAT A FAILURE HERE MEANS. Not that the product is broken: that one of these ten inversions has
 * stopped proving anything. Re-point it at the code as it stands and re-run the roster. Do not
 * delete the entry — that is how a guard disappears quietly.
 */
final class MenuEditorMutationRosterIsLiveTest extends TestCase
{
    private const ROSTER = 'tests/Support/bin/mutate-p25-f02-menu-editor.py';

    /** @return array{0: int, 1: string} exit status and combined output */
    private function runChecker(): array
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
            . ' ' . escapeshellarg($root . '/' . self::ROSTER) . ' 2>&1';

        exec($command, $lines, $status);

        return [$status, implode("\n", $lines)];
    }

    #[Test]
    public function test_the_roster_file_is_where_this_test_says_it_is(): void
    {
        $this->assertFileExists(dirname(__DIR__, 3) . '/' . self::ROSTER,
            'the menu-editor roster has moved or been deleted. If it was deleted, say in the '
            . 'commit which of the ten inversions stopped being proved; do not delete this test '
            . 'with it.');
    }

    #[Test]
    public function test_every_anchor_and_filter_in_the_menu_editor_roster_is_live(): void
    {
        [$status, $output] = $this->runChecker();

        /*
         * THE SIZE LINE IS THE PREMISE. `check()` prints `roster=<n> dead_anchors=<a>
         * dead_filters=<f>`, and a checker handed an empty list prints `roster=0` and exits 0 — a
         * green run over nothing, which is the same failure as a regex that matches nothing. This
         * refuses that before it looks at the status.
         */
        if (! preg_match('/roster=(\d+)\b/', $output, $size)) {
            $this->fail('the checker reported no roster size, so its exit status says nothing '
                . "about this slice's mutations. Output:\n" . $output);
        }

        $this->assertGreaterThanOrEqual(12, (int) $size[1], sprintf(
            'the menu-editor roster has shrunk to %s mutations. It covered twelve when the '
            . '`Create Menu` gate was built — ten measurement inversions plus the gate narrowed '
            . 'back to `Edit Menu`, the read-only state deleted, and one DELIBERATELY EQUIVALENT '
            . 'entry recording that the four inner button gates are redundant on purpose. Before '
            . 'the gate it covered ten: '
            . '— the three hard-coded light-mode literals going live, the accordion id tidied away '
            . '(asked of the census AND of the render, because only the response can say whether '
            . 'Blade normalises an attribute), `custom-control-label` swept with the two genuinely '
            . 'dead classes, a fifth live `data-bs-parent`, the design system\'s unqualified '
            . 'required-marker rule renamed, a required marker dropped, the dead branch inverted, '
            . 'the `Create Menu` gate removed from a button, and the drop target emitted '
            . 'unconditionally. Entries disappearing is how a slice quietly stops being '
            . "mutation-proved.\n%s",
            $size[1], $output,
        ));

        $this->assertSame(0, $status, 'A mutation in ' . self::ROSTER . " no longer measures "
            . "anything.\n\nThis is NOT a product failure. An anchor that occurs zero times "
            . "changes nothing when applied, so its test passes and the entry reads as "
            . "'survived'; a --filter naming no method makes PHPUnit exit 0 over an empty "
            . "selection, which looks exactly like a pass. Re-point the entry at the code as it "
            . "now stands and re-run the roster — do not delete it.\n\n" . $output);
    }
}
