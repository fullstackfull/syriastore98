<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * `P2.5-F-02` — THE PREMIUM MERCHANT MUTATION ROSTER STILL MEASURES SOMETHING.
 * =================================================================================================
 *
 * `tests/Support/bin/mutate.py`'s own docstring records the fifth way a mutation run lies: an entry
 * stops measuring anything the moment an unrelated change edits the line it quotes, and no gate
 * says so — four anchors were found dead across the two `J39` rosters on 2026-12-03, two of them
 * killed by the very fixes they were written to guard. `check()` is that file's own cheap answer
 * and says it *"belongs in CI"*; this calls it for the roster behind this pass's composition tests.
 *
 * WHY THIS ROSTER IN PARTICULAR. Its twenty-six entries are the whole reason the composition tests
 * are believable. The full-revert check that the project's stricter TDD rule asks for was run
 * against `ProductCatalogueTileCompositionTest` and reddened all eight cases **on the same premise
 * line** — the shared `markup()` helper's `ssp-tiles` guard — so it proved the guard works and said
 * nothing about any individual assertion. Every per-assertion claim those three test classes make
 * rests on this roster instead, and the roster's anchors are Blade markup and CSS selectors, which
 * is exactly the material a later redesign reformats without thinking about it.
 *
 * WHAT A FAILURE HERE MEANS: not that a merchant screen is broken, but that a mutation has stopped
 * proving anything — usually because a change moved or reworded the line it quotes. Re-point the
 * entry and re-run the roster. Deleting it is how a guard disappears quietly.
 */
class PremiumMerchantMutationRosterIsLiveTest extends TestCase
{
    private const ROSTER = 'tests/Support/bin/mutate-p25-f02-premium-merchant.py';

    /** @return array{0: int, 1: string} exit status and combined output */
    private function runChecker(): array
    {
        $root = dirname(__DIR__, 3);

        /* Loaded by path, exactly as a human running it would: the roster's name has hyphens, so
           it cannot be `import`ed. `-I` is deliberately NOT used — the script imports `mutate`
           from its own directory, which is the point. */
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
            'the premium merchant roster has moved or been deleted. If it was deleted, say in the '
            . 'commit which composition claims stopped being mutation-proved; do not simply delete '
            . 'this test with it.'
        );
    }

    public function test_every_anchor_and_filter_in_the_premium_merchant_roster_is_live(): void
    {
        [$status, $output] = $this->runChecker();

        /* THE SIZE LINE IS THE PREMISE. A checker handed an empty list prints `roster=0` and exits
           0 — a green run over nothing, which is the vacuous-census failure this project has met
           repeatedly. Refused before the status is looked at. */
        if (! preg_match('/roster=(\d+)\b/', $output, $size)) {
            $this->fail(
                'the checker did not report a roster size, so its exit status says nothing about '
                . "this slice's mutations. Output:\n" . $output
            );
        }

        $this->assertGreaterThanOrEqual(
            41,
            (int) $size[1],
            'the premium merchant roster has shrunk to ' . $size[1] . ' mutations from forty-one. '
            . 'Thirteen cover the catalogue tile (the name\'s destination, the heading level, the '
            . 'cover image\'s else arm, the empty alt, key-before-value, the money class, the host '
            . 'card shell, the empty state, the visible Edit, the kebab\'s name, the add tile\'s '
            . 'permission, a widened gate and the meta row\'s reserved slot), ten the stock report (the quarter-page rail, the '
            . 'pane shell, the stray grid row, the rule sentences, the resolved active tab, the '
            . 'hard-coded aria-selected, the misspelt header and the three exports), four the '
            . 'stylesheet (a literal colour, an escaped selector, the fingerprint, the opt-in), '
            . 'FOUR THE GUARDS THIS PASS RE-POINTED OR OBEYED, which are the ones most worth '
            . 'keeping: the stock report\'s pinned-column class now counted on the rendered page '
            . 'rather than in source, the add tile\'s icon mark staying decorative, the host '
            . 'add-product chip not returning, and the stock threshold expression staying written '
            . 'out in full because the shipped Flutter app\'s stock_state.dart cites that exact '
            . 'line, and TEN THE WAREHOUSE INDEX (the grid replacing the table, the host card shell, '
            . 'the duplicated media frame, the name\'s destination, the heading level, '
            . 'key-before-value on Code, ss-num on the order-of-use figure, the is_active-keyed '
            . 'badge, the empty state and the stylesheet opt-in). '
            . "A re-pointed assertion that no longer bites is a guard deleted with extra steps.\n"
            . $output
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
