<?php

namespace App\Support\Reports;

/**
 * ANA-003(c) — THE WORDS A STOCK LEVEL IS GIVEN, IN ONE PLACE, because they now have four readers.
 * =================================================================================================
 *
 * WHAT WAS HERE BEFORE. `reports/low_stock_status.blade.php`, `out_stock_status.blade.php` and
 * `most_stock_status.blade.php` held BYTE-IDENTICAL bodies — measured with `diff` over the three
 * files from `@php` to end of file, which reported no difference at all. Three copies of one rule,
 * and this slice adds a fourth reader (the server-side CSV export), which is the point at which a
 * copied rule stops being tidy and starts being a defect: a file whose badge wording drifts from
 * the screen's states a different verdict about the same row.
 *
 * SO THE WORDS MOVE HERE AND THE PARTIALS STAY DUMB. Each of the three now renders whatever this
 * returns; `StockReportCsv` writes the same `label` and the same `detail` into its two columns. One
 * definition, four readers, and a test asserts the file's words are the screen's words.
 *
 * `detail` IS NOT DECORATION. On screen it is the badge's `title`, and in the file it is a column of
 * its own, for `FigureCsv`'s reason: a spreadsheet is sorted, filtered and copied out of, and a
 * threshold that lives in a tooltip survives none of that. "Low stock" without "at or below the
 * low-stock level of 5" is a verdict with no stated basis, and the basis is the whole content of
 * this report — the per-product threshold falls back to the STORE's when it is 0, so two rows
 * showing the same quantity can honestly carry different verdicts.
 *
 * THE DEFAULT ARM IS NOT DEAD CODE, and the partials' own docblocks say why: a row arriving with no
 * `stock_state` is a row the controller built without `withStockState()`, which is a BUG rather than
 * a state. It is named as one instead of rendering nothing, which is exactly how the version before
 * P2-05-3 hid its own failure (status column empty on every row of two of the three tabs).
 *
 * NOTHING HERE READS THE DATABASE OR DECIDES A STATE. `ProductDataTable::trackedStockState()` is the
 * one rule that decides `low` / `out` / `in` — shared with the product list's badge AND the list's
 * own filter — and `ReportController::withStockState()` is the one caller. This class only puts
 * words on the answer.
 */
final class StockLevelWords
{
    /**
     * The badge tone, the verdict and the sentence that states what the verdict rests on.
     *
     * @param  string|null  $state  `low`, `out`, `in`, or anything else for the defect arm
     * @param  mixed  $count  the row's `stock`
     * @param  mixed  $threshold  the row's `stock_effective_low`
     * @return array{tone: string, label: string, detail: string}
     */
    public static function describe(?string $state, mixed $count = null, mixed $threshold = null): array
    {
        /*
         * CAST ONCE, HERE, exactly as the partials did at each interpolation. `(int) null` is 0 and
         * that is the pre-existing reading for a row with no quantity -- the sentence then says
         * "0 left", which is true of a row carrying no number and is the same thing the screen said
         * before this extraction. Changing it would change a rendered page, which this slice does
         * not do.
         */
        $count = (int) $count;
        $threshold = (int) $threshold;

        return match ($state) {
            'low' => [
                'tone' => 'warning',
                'label' => __('Low stock'),
                'detail' => __(':count left, at or below the low-stock level of :threshold.', [
                    'count' => $count,
                    'threshold' => $threshold,
                ]),
            ],
            'out' => [
                'tone' => 'danger',
                'label' => __('Out of stock'),
                'detail' => __('None left. :count in stock.', ['count' => $count]),
            ],
            'in' => [
                'tone' => 'success',
                'label' => __('In stock'),
                'detail' => __(':count left, above the low-stock level of :threshold.', [
                    'count' => $count,
                    'threshold' => $threshold,
                ]),
            ],
            default => [
                'tone' => 'neutral',
                'label' => __('Level unknown'),
                'detail' => __('This row reached the report without a stock level, which is a defect rather than a state.'),
            ],
        };
    }
}
