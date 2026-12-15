<?php

namespace Tests\Unit\Marketing;

use App\Support\Referrals\ReferralRewards;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `MKT-005` / `GAP-962` — THE COMMISSION ARITHMETIC HAS EXACTLY ONE READING.
 * =================================================================================================
 *
 * {@see ReferralRewards::commissionOn()} was extracted from two identical copies, one in the grant
 * and one in the reversal's recomputation, immediately before a THIRD caller arrived: the shopper's
 * own panel and the merchant's report both have to total the same figure, and
 * `affiliate_transactions` stores no amount column, so every reader recomputes.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A SECOND COPY IS THE HAZARD AND NOT A TIDINESS QUESTION
 * -------------------------------------------------------------------------------------------------
 *
 * The reversal takes money BACK. It recomputes the granted amount from the ledger row rather than
 * reading a stored one, so the property the whole reversal rests on is that its arithmetic and the
 * grant's agree to the penny. Two copies agreeing is a coincidence maintained by hand; one reading
 * cannot disagree with itself. CLAUDE.md records a measured case where a second copy of a brace walk
 * was *wrong AND passing* and truncated 85 methods of a census -- the same shape, with money.
 *
 * SO THIS FILE ASSERTS BOTH HALVES: the function's behaviour, and that no caller has its own copy.
 * The census is comment-stripped, because this project has been bitten eight times by a census that
 * a docblock about the thing it measures could satisfy -- and the docblocks here DO discuss the
 * expression at length.
 *
 * -------------------------------------------------------------------------------------------------
 * MINOR UNITS
 * -------------------------------------------------------------------------------------------------
 *
 * `GAP-962` (lane F, merged 2026-12-04) settled the precision policy for this path: the rate is
 * normalised to {@see ReferralRewards::RATE_SCALE}'s two places and the amount is rounded to two,
 * which for every currency the repository's own schema carries is the minor unit. This file pins the
 * arithmetic at that boundary rather than restating the policy: the cases below are the halfway
 * cent, the repeating fraction, and the binary-float products that `round()` has to survive.
 *
 * NO DATABASE. The function is pure, which is itself the reason it can be asserted this cheaply.
 */
final class ReferralCommissionArithmeticTest extends TestCase
{
    use StripsSourceComments;

    private function root(string $path): string
    {
        return dirname(__DIR__, 3) . '/' . $path;
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The arithmetic
     * ---------------------------------------------------------------------------------------------
     */

    /** @dataProvider exactAmounts */
    public function test_the_commission_is_exact_in_minor_units(float $price, float $rate, float $expected): void
    {
        $actual = ReferralRewards::commissionOn($price, $rate);

        $this->assertSame($expected, $actual,
            "{$rate}% of {$price} must be exactly {$expected} in minor units, not {$actual}");

        /*
         * AND IT MUST CARRY NO MORE THAN THE MINOR UNIT, which is a different assertion from the one
         * above and the one that would catch a future change to the rounding scale: `assertSame`
         * against a literal passes for a value the ledger cannot represent, if somebody writes the
         * literal to match.
         *
         * THE FIRST VERSION OF THIS CHECK WAS ITSELF FLOAT-NAIVE AND IT FAILED ON CORRECT CODE,
         * which is worth the three lines because it is the hazard the file is about arriving in the
         * assertion that screens for it. It read `$cents = $actual * 100;
         * assertSame(round($cents), $cents)` -- and `0.07 * 100` is `7.000000000000001` in IEEE 754,
         * so a correct 0.07 commission was reported as not being a whole number of cents. Scaling a
         * double by 100 to ask whether it is round introduces exactly the error being screened for.
         *
         * The question that can be asked exactly is whether the value is already its own two-place
         * rounding, i.e. is the nearest double to a minor-unit amount. A value carrying a third
         * decimal is not, and fails.
         */
        $this->assertSame(round($actual, 2), $actual,
            "the amount {$actual} carries more than the minor unit, so it cannot be paid");
    }

    public static function exactAmounts(): array
    {
        return [
            // The plain case.
            'ten per cent of a round total' => [1000.0, 10.0, 100.0],

            // THE HALFWAY CENT. 2.5% of 10.10 is 0.2525 -- the digit after the cent is a 5, which is
            // where a rounding mode shows itself. PHP's `round()` is half-away-from-zero.
            'a halfway cent rounds up' => [10.10, 2.5, 0.25],
            'a halfway cent rounds up at a larger scale' => [10.50, 5.0, 0.53],

            // A REPEATING FRACTION. A third of a penny cannot be paid; it must not be carried.
            'a repeating fraction is cut at the cent' => [100.0, 3.33, 3.33],
            'a third of one unit' => [1.0, 33.333, 0.33],

            // THE BINARY-FLOAT PRODUCTS. 0.1 and 0.07 are not representable; these are the values
            // where an unrounded expression leaks a fraction of a cent into a money column.
            'a price that is not representable in binary' => [0.07, 100.0, 0.07],
            'a rate that is not representable in binary' => [19.99, 7.5, 1.50],
            'the classic float pair' => [0.3, 10.0, 0.03],

            // A FRACTIONAL RATE, which `GAP-962` found was being cast to `(int)` on the way into the
            // ledger. 1.5% of 199.99 is 2.99985.
            'a fractional rate' => [199.99, 1.5, 3.0],

            // A LARGE TOTAL. Money in this schema comes off a column `$table->float()` emits as a
            // MySQL `double`, which CLAUDE.md measures as round-tripping 2500000.49 exactly.
            'a large total' => [2500000.49, 2.0, 50000.01],
        ];
    }

    /** @dataProvider nothingToPay */
    public function test_nothing_is_owed_on_a_non_positive_input(float $price, float $rate): void
    {
        $this->assertSame(0.0, ReferralRewards::commissionOn($price, $rate),
            'a non-positive price or rate must yield exactly 0.0, never a negative credit');
    }

    public static function nothingToPay(): array
    {
        return [
            'no price' => [0.0, 10.0],
            'no rate' => [100.0, 0.0],
            // A NEGATIVE PRICE IS NOT A REFUND. The reversal is its own path with its own clamp; a
            // negative here would CREDIT a referrer for a negative order.
            'a negative price' => [-100.0, 10.0],
            'a negative rate' => [100.0, -10.0],
            'both negative' => [-100.0, -10.0],
        ];
    }

    public function test_an_amount_too_small_to_pay_is_zero_and_not_a_fraction_of_a_cent(): void
    {
        /*
         * HALF A CENT ROUNDS AWAY. 0.4% of 1.00 is 0.004, which is not payable; the grant path reads
         * this zero and declines to write a ledger row at all, so a referrer is never credited an
         * amount the balance column cannot hold.
         */
        $this->assertSame(0.0, ReferralRewards::commissionOn(1.0, 0.4),
            'an amount below half a minor unit must be 0.0, so the grant path writes no row');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * One reading
     * ---------------------------------------------------------------------------------------------
     */

    public function test_no_caller_keeps_its_own_copy_of_the_commission_expression(): void
    {
        $files = [
            'app/Support/Referrals/ReferralRewards.php',
            'app/Support/Referrals/ReferralProgramme.php',
            'app/Http/Controllers/ReferralProgrammeController.php',
            'resources/views/marketing/referrals/index.blade.php',
        ];

        foreach ($files as $relative) {
            $path = $this->root($relative);

            $this->assertFileExists($path);

            $source = $relative === 'resources/views/marketing/referrals/index.blade.php'
                ? preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($path))
                : $this->sourceWithoutComments($path);

            /*
             * THE SHAPE, NOT A SPELLING. A division by 100 of a product is the expression; whichever
             * way it is written, `/ 100` after a `*` is what makes it a second copy. Whitespace is
             * squeezed so a line break between the operands does not hide it.
             */
            $squeezed = (string) preg_replace('/\s+/', ' ', (string) $source);

            $matched = preg_match_all('#\*[^;{}]{0,80}?\)\s*/\s*100#', $squeezed, $m);

            $expected = $relative === 'app/Support/Referrals/ReferralRewards.php' ? 1 : 0;

            $this->assertSame($expected, $matched,
                "[{$relative}] holds {$matched} copies of the commission expression and must hold "
                . "{$expected}. The grant and the reversal computing a penny differently is the one "
                . 'failure the reversal cannot recover from: it would take back the wrong amount for '
                . 'ever. Call ReferralRewards::commissionOn() instead. '
                . ($m[0] === [] ? '' : 'Found: ' . implode(' | ', $m[0])));
        }
    }

    public function test_the_three_readers_all_call_the_one_function(): void
    {
        /*
         * THE CENSUS ABOVE PROVES AN ABSENCE AND THAT IS HALF AN ASSERTION. A file that computed
         * nothing at all would satisfy it, which is exactly how a surface can pass a "no second
         * copy" check while showing a figure it invented another way. So the three readers are also
         * required to NAME the function.
         */
        foreach ([
            'app/Support/Referrals/ReferralProgramme.php' => 2,
            'resources/views/marketing/referrals/index.blade.php' => 1,
        ] as $relative => $atLeast) {
            $path = $this->root($relative);

            $source = str_ends_with($relative, '.blade.php')
                ? preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($path))
                : $this->sourceWithoutComments($path);

            $this->assertGreaterThanOrEqual($atLeast, substr_count((string) $source, 'commissionOn('),
                "[{$relative}] must total the commission through ReferralRewards::commissionOn()");
        }
    }
}
