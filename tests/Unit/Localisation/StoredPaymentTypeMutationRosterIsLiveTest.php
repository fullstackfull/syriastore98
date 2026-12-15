<?php

namespace Tests\Unit\Localisation;

use PHPUnit\Framework\TestCase;

/**
 * THE STORED-`payment_type` ROSTER STILL MEASURES SOMETHING.
 * =================================================================================================
 *
 * `tests/Support/bin/mutate.py`'s docstring records the fifth way a mutation run lies: an entry
 * stops measuring anything the moment an unrelated change edits the line it quotes, and nothing
 * says so — it prints `anchor appears 0 times -- NOT APPLIED, proves nothing`, in a run nobody
 * performs. `check()` is the cheap answer and says it *"belongs in CI"*; this calls it for the
 * stored-`payment_type` roster, after `Tests\Unit\Commerce\CouponCapMutationRosterIsLiveTest` and
 * its siblings.
 *
 * **WHY THIS ROSTER IN PARTICULAR.** Fifty-one write sites in forty-three controllers were
 * converted at once, and a line-level census is the only control over them: no behavioural case can
 * drive forty-three gateway returns, several of which would reach a provider host from a container
 * that HAS outbound egress. If M5–M8 go dead, the census can pass over nothing and the conversion
 * silently stops being enforced — and a single merge that reintroduces `__()` at one write site
 * would then land unnoticed.
 *
 * **AND THREE ENTRIES CARRY A MEASUREMENT THAT WAS WRONG THE FIRST TIME.** M9 survived its first
 * run; M12 and M13 were declared `survives` and the roster answered `WRONGLY-CAUGHT`. Each now
 * carries what the re-reading found. Those comments are the evidence that the roster was executed
 * rather than assembled, and an entry disappearing takes the evidence with it.
 *
 * WHY NOT THE FULL `run()`: it applies every mutation and runs a test case for each, so it is
 * minutes and it writes to the working tree — including a Blade view and a language file, both of
 * which need a cache clear afterwards. `check()` reads files and runs nothing.
 *
 * WHAT A FAILURE HERE MEANS: not that the product is broken, but that a mutation has stopped
 * proving anything — usually because a change moved or reworded the line it quotes. Re-point the
 * entry and re-run the roster. Deleting it is how a control disappears quietly.
 */
class StoredPaymentTypeMutationRosterIsLiveTest extends TestCase
{
    private const ROSTER = 'tests/Support/bin/mutate-stored-payment-type-locale.py';

    /** The thirteen entries recorded in the roster's own docstring. */
    private const SIZE = 13;

    /** @return array{0: int, 1: string} exit status and combined output */
    private function runChecker(): array
    {
        $root = dirname(__DIR__, 3);

        /*
         * The roster is a module with hyphens in its name, so it cannot be `import`ed; it is loaded
         * by path, exactly as a human running it would. `-I` is deliberately NOT used: the script
         * imports `mutate` from its own directory, which is the point.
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
            'the stored-payment_type roster has moved or been deleted. If it was deleted, say in '
            . 'the commit which behaviours stopped being mutation-proved; do not simply delete this '
            . 'test with it.'
        );
    }

    public function test_every_anchor_and_filter_in_the_stored_payment_type_roster_is_live(): void
    {
        [$status, $output] = $this->runChecker();

        /*
         * THE SIZE LINE IS THE PREMISE. `check()` prints `roster=<n> dead_anchors=<a>
         * dead_filters=<f>`, and a checker handed an empty list prints `roster=0` and exits 0 — a
         * green run over nothing, which is the vacuous-census failure this project has met
         * repeatedly. Refused before the status is looked at.
         */
        if (! preg_match('/roster=(\d+)\b/', $output, $size)) {
            $this->fail(
                'the checker did not report a roster size, so its exit status says nothing about '
                . "these slices' mutations. Output:\n" . $output
            );
        }

        $this->assertGreaterThanOrEqual(
            self::SIZE,
            (int) $size[1],
            'the stored-payment_type roster has shrunk to ' . $size[1] . ' mutations. It covered '
            . self::SIZE . ': the Stripe plan write reverted, seen twice over (by the census and by '
            . 'the receipt consequence); Iyzipay reverted, the site that was reported; Sspay '
            . 'reverted, one of three identical writes in one file and a site nobody named; the '
            . 'translator declared locale-independent; the census no longer reading app/; each of '
            . 'the two write SHAPES stopping being recognised; the receipt arm drawing its link for '
            . 'every payment type; the zh collision removed, which is what keeps a read-side map '
            . 'off the table; the carrier correction applied, which the pin must report; and the '
            . "two controls on the shipping-method ownership guard.\n" . $output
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
            . "nothing about this roster:\n" . implode("\n", $lines)
        );
    }
}
