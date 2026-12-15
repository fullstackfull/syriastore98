<?php

namespace App\Support\Reports;

/**
 * ANA-003(c) — THE STOCK REPORT AS A FILE, with the badge's own sentence in a column of its own.
 * =================================================================================================
 *
 * WHY THIS EXISTS. The stock report is one of three report screens that carried NO export at all --
 * measured by grep over `resources/views/reports/`: thirteen report views hold a download control
 * and `stock_report.blade.php`, `delivery_performance.blade.php` and `finance_report.blade.php`
 * hold none (the stock tables' DataTables `buttons` arrays hold reset and reload only). A merchant
 * could read a low-stock list on screen and had no way to take it to a supplier.
 *
 * ONE DEFINITION OF A ROW, NOT TWO. The rows handed to `rows()` are the SAME arrays
 * `ReportController`'s three datatable handlers hand to `datatables()` -- the handlers now build
 * them in `lowStockRows()` / `outOfStockRows()` / `mostStockedRows()` and both readers call those.
 * Nothing here queries, filters, re-sorts or re-judges anything: a second predicate in this file
 * would be a fourth answer to "is this product low", and P2-05-3 exists because there were three.
 *
 * THE STATUS IS WORDS AND A SENTENCE, NOT A BADGE. `StockLevelWords::describe()` is the same call
 * the three Blade partials make, so the file's verdict is the screen's verdict and its explanation
 * is the screen's `title` attribute. The explanation is a COLUMN rather than a note, for
 * `FigureCsv`'s reason: a spreadsheet is sorted, filtered and copied out of, and a threshold that
 * lives in a tooltip survives none of those. "Low stock" with no stated threshold is a verdict with
 * no basis, and the basis genuinely varies row to row -- a per-product threshold of 0 falls back to
 * the store's, so two rows showing the same quantity can honestly carry different verdicts.
 *
 * THE MEMBERSHIP RULE IS STATED IN THE FILE. Each tab answers a DIFFERENT question, and the
 * most-stocked tab answers it over the TOP TEN only. Ten rows with no such sentence read as "this
 * store has ten products in stock", which is the class of claim this whole workstream exists to
 * prevent. `TABS` carries one sentence per tab and `rows()` writes it as row 2.
 *
 * THE QUANTITY IS WRITTEN WITHOUT A THOUSANDS SEPARATOR, and that is deliberate against the house
 * habit of `number_format()`. The screen prints the raw column (`{ data: 'stock' }`), so a
 * separator here would be the file disagreeing with the page; and a separator in a numeric cell
 * defeats `=SUM()` in exactly the way `FigureCsv`'s bidi-isolate note describes. The figure columns
 * elsewhere are formatted because they are prose-adjacent; this one is a count a merchant adds up.
 */
final class StockReportCsv
{
    public const LOW = 'low-stock';

    public const OUT = 'out-of-stock';

    public const MOST = 'most-stocked';

    /**
     * The three tabs: key => [the screen's own heading, what decides membership].
     *
     * THE HEADINGS ARE THE BLADE'S, character for character -- `Low in Stock Products`,
     * `Out of Stock Products`, `Most Stocked Products` are the three `<h5 class="state-set">`
     * strings in `stock_report.blade.php`. A test compares them, so a renamed card cannot leave the
     * file naming the old tab.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function tabs(): array
    {
        return [
            self::LOW => [
                __('Low in Stock Products'),
                __('Every tracked product at or below its low-stock level. A product whose own level is 0 is judged against the store level instead.'),
            ],
            self::OUT => [
                __('Out of Stock Products'),
                __('Every tracked product with none left. The low-stock level does not move this verdict; only a quantity of zero or less does.'),
            ],
            self::MOST => [
                __('Most Stocked Products'),
                __('The ten tracked products holding the most units. This is a ranking, not a warning: a product here can still be below its low-stock level.'),
            ],
        ];
    }

    /** Is this a tab this file knows how to write? */
    public static function knows(?string $tab): bool
    {
        return $tab !== null && array_key_exists($tab, self::tabs());
    }

    /**
     * @param  list<array<string, mixed>>  $productRows  the rows the screen's own table is given
     * @return list<list<string>>
     */
    public static function rows(string $tab, array $productRows): array
    {
        [$heading, $membership] = self::tabs()[$tab];

        $rows = [];

        $rows[] = [__('Report'), $heading];
        $rows[] = [__('Which products'), $membership];

        /*
         * THE ROW COUNT IS STATED. An export of an EMPTY tab is a real and good outcome -- a store
         * with nothing low is the point of the report -- and a file holding nothing but a header
         * row is indistinguishable from a broken download. `bar_chart_order_report.blade.php`'s own
         * note records a merchant receiving exactly that and reading it as a failure.
         */
        $rows[] = [__('Products listed'), (string) count($productRows)];

        $rows[] = [''];

        $rows[] = [
            __('Product Name'),
            __('Category'),
            __('Stock Status'),
            __('Stock Quntity'),
            __('What this level means'),
        ];

        foreach ($productRows as $productRow) {
            $level = StockLevelWords::describe(
                isset($productRow['stock_state']) ? (string) $productRow['stock_state'] : null,
                $productRow['stock'] ?? null,
                $productRow['stock_effective_low'] ?? null,
            );

            $rows[] = [
                (string) ($productRow['product_name'] ?? ''),
                (string) ($productRow['category'] ?? ''),
                $level['label'],
                (string) (int) ($productRow['stock'] ?? 0),
                $level['detail'],
            ];
        }

        return $rows;
    }
}
