<?php

namespace Tests\Unit\Reports;

use App\Support\Reports\StockLevelWords;
use Tests\TestCase;

/**
 * ANA-003(c) — THE STOCK VERDICT IS WORDED IN EXACTLY ONE PLACE, and the census is the point.
 * =================================================================================================
 *
 * Asserting the four arms return the right sentences catches a drifted copy. It does NOT catch a
 * VERBATIM one -- `ReportFigureNoteIsTheOnlySourceTest`'s docblock records that exact measurement
 * for the report sentences: pasting the literal back into the controller left all seven of its
 * sibling tests green, because an identical string is identical. A verbatim copy is not harmless;
 * it is the state this slice started from, where three partials held byte-identical bodies and a
 * fourth reader was about to be written.
 *
 * So the invariant is STRUCTURAL as well: the verdict words appear in `StockLevelWords` and in no
 * Blade partial, measured with Blade comments stripped so that this file's own prose -- and the
 * partials' historical docblocks, which quote the old code verbatim -- cannot satisfy or break it.
 * That is the census-reads-comments trap CLAUDE.md records being hit eight times.
 */
class StockLevelWordsTest extends TestCase
{
    private const PARTIALS = [
        'resources/views/reports/low_stock_status.blade.php',
        'resources/views/reports/out_stock_status.blade.php',
        'resources/views/reports/most_stock_status.blade.php',
    ];

    public function test_the_low_arm_states_the_threshold_the_verdict_was_reached_against(): void
    {
        $words = StockLevelWords::describe('low', 3, 5);

        $this->assertSame('warning', $words['tone']);
        $this->assertSame('Low stock', $words['label']);
        $this->assertSame('3 left, at or below the low-stock level of 5.', $words['detail'],
            'The detail is the badge title on screen and a column in the file. Without the '
            . 'threshold the verdict has no stated basis, and the basis really varies row to row: '
            . 'a per-product threshold of 0 falls back to the store level.');
    }

    public function test_the_out_arm_does_not_claim_a_threshold_it_did_not_use(): void
    {
        $words = StockLevelWords::describe('out', 0, 5);

        $this->assertSame('danger', $words['tone']);
        $this->assertSame('Out of stock', $words['label']);
        $this->assertSame('None left. 0 in stock.', $words['detail'],
            'trackedStockState() returns out on a quantity of zero or less ALONE. A sentence '
            . 'naming the low-stock level here would state a basis the verdict never used, which '
            . 'is the reading that produced the defect P2-05-3 removed.');
        $this->assertStringNotContainsString('5', $words['detail']);
    }

    public function test_the_in_arm_reads_above_rather_than_at_or_below(): void
    {
        $words = StockLevelWords::describe('in', 40, 5);

        $this->assertSame('success', $words['tone']);
        $this->assertSame('In stock', $words['label']);
        $this->assertSame('40 left, above the low-stock level of 5.', $words['detail']);
    }

    public function test_an_unstated_level_is_named_as_a_defect_rather_than_rendered_as_nothing(): void
    {
        foreach ([null, '', 'unknown', 'LOW'] as $state) {
            $words = StockLevelWords::describe($state === null ? null : (string) $state);

            $this->assertSame('neutral', $words['tone']);
            $this->assertSame('Level unknown', $words['label'], sprintf(
                'A row with state %s must say so. Rendering nothing is exactly how the version '
                . 'before P2-05-3 hid its own failure: the status column was empty on every row '
                . 'of two of the three tabs and a status-code assertion photographed that as the '
                . 'screen.',
                var_export($state, true)
            ));
            $this->assertStringContainsString('defect rather than a state', $words['detail']);
        }
    }

    public function test_a_missing_quantity_reads_as_zero_exactly_as_the_partials_did(): void
    {
        /*
         * THE PRE-EXISTING READING, PINNED SO THE EXTRACTION CANNOT HAVE MOVED IT. The partials
         * interpolated `(int) $count` where `$count` was `$product['stock'] ?? null`, so a row
         * with no quantity rendered "0 left". That is what the screen said before this slice and
         * it is what it must still say -- a change here would be a rendered page moving under an
         * extraction that claims to move nothing.
         */
        $this->assertSame('0 left, at or below the low-stock level of 0.',
            StockLevelWords::describe('low')['detail']);
    }

    public function test_no_partial_words_a_verdict_of_its_own(): void
    {
        foreach (self::PARTIALS as $relative) {
            $source = $this->strippedBlade($relative);

            foreach (['Low stock', 'Out of stock', 'In stock', 'Level unknown'] as $verdict) {
                $this->assertStringNotContainsString($verdict, $source, sprintf(
                    '%s words the verdict "%s" itself. There are four readers of this rule (three '
                    . 'partials and the CSV export) and a copy in any of them is how the file and '
                    . 'the screen start stating different verdicts about the same row.',
                    $relative,
                    $verdict
                ));
            }

            $this->assertStringContainsString('StockLevelWords::describe(', $source,
                $relative . ' no longer asks the shared rule for its words.');
        }
    }

    public function test_no_partial_still_decides_a_tone_or_a_threshold_sentence(): void
    {
        foreach (self::PARTIALS as $relative) {
            $source = $this->strippedBlade($relative);

            $this->assertStringNotContainsString('low-stock level of', $source,
                $relative . ' still holds the threshold sentence.');
            $this->assertStringNotContainsString("'warning'", $source,
                $relative . ' still decides a badge tone. The tone belongs with the verdict.');
            $this->assertSame(1, substr_count($source, 'DsBadge::render('), sprintf(
                '%s renders the badge %d times. One call, from one answer, is the whole shape of '
                . 'this extraction.',
                $relative,
                substr_count($source, 'DsBadge::render(')
            ));
        }
    }

    /**
     * BOTH COMMENT SYNTAXES, because this file is a census over Blade and would otherwise read its
     * own targets' prose as code. `{{-- --}}` is the Blade one; the three partials carry long
     * historical docblocks in it that QUOTE the removed code verbatim, including the string
     * `"In stock"`, so a strip of only PHP comments would fail every assertion above against a
     * correct file. The second strip, for PHP block comments, covers the note inside `@php`.
     */
    private function strippedBlade(string $relative): string
    {
        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', file_get_contents(base_path($relative)));

        return (string) preg_replace('#/\*.*?\*/#s', '', $source);
    }
}
