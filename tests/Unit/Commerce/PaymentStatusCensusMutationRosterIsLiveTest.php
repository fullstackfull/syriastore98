<?php

namespace Tests\Unit\Commerce;

use PHPUnit\Framework\TestCase;

/**
 * `P01-G4` — THE PAYMENT-STATUS CENSUS ROSTER STILL MEASURES SOMETHING.
 * =================================================================================================
 *
 * `tests/Support/bin/mutate.py`'s own docstring records the fifth way a mutation run lies: an entry
 * stops measuring anything the moment an unrelated change edits the line it quotes, and no gate says
 * so — four anchors were found dead across the two `J39` rosters on 2026-12-03, two of them killed
 * by the very fixes they were written to guard. `check()` is that file's own cheap answer and says
 * it *"belongs in CI"*; this calls it for the roster that guards
 * `PaymentStatusDerivationTest`'s widened order-writer census.
 *
 * WHY THIS ROSTER IN PARTICULAR. The census it guards is a census over PARSED SOURCE, and the thing
 * it asserts is an absence: that no customer-order writer assigns `payment_status` as an undeclared
 * literal. An absence assertion over a measured population has two silent failure modes that no
 * product test can see — the population going empty, and the recognition of the derivation seam
 * going wrong — and mutations 5 and 6 are those two. The other four are the live defect the row
 * exists for, taken on writers the census it replaced could not see at all: the replaced version was
 * keyed on two hand-named files while `OrderWriteCensus` measures 16 writers across 11.
 *
 * ONE ANCHOR OF THIS SLICE WAS WITHDRAWN RATHER THAN CONTRIVED, and the roster's docstring records
 * why: `PaymentController::getProductStatus` and `::whatsapp` carry byte-identical order-writing
 * code, so no single-anchor edit reaches one without the other. That is a fact about the writers,
 * not a hole in the roster, and `check()` is what refused the entry.
 *
 * WHAT A FAILURE HERE MEANS: not that the product is broken, but that a mutation has stopped proving
 * anything — usually because a change moved or reworded the line it quotes. Re-point the entry and
 * re-run the roster. Deleting it is how a guard disappears quietly.
 */
class PaymentStatusCensusMutationRosterIsLiveTest extends TestCase
{
    private const ROSTER = 'tests/Support/bin/mutate-p01-g4-payment-status-census.py';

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
            'the payment-status census roster has moved or been deleted. If it was deleted, say in '
            . 'the commit which behaviours stopped being mutation-proved; do not simply delete this '
            . 'test with it.'
        );
    }

    public function test_every_anchor_and_filter_in_the_payment_status_roster_is_live(): void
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
            6,
            (int) $size[1],
            'the payment-status census roster has shrunk to ' . $size[1] . ' mutations. It covered '
            . 'six: a gateway return asserting Paid instead of deriving it, the POS till sale '
            . 'asserting a status it is not declared for, the storefront checkout flipping its '
            . 'pre-arrival Unpaid to Paid, a declaration outliving the writer it names, the '
            . 'derivation seam no longer being recognised, and the scanner finding no assignment at '
            . "all. The last two are the ways the census reads green over nothing.\n" . $output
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
