<?php

namespace Tests\Unit\Reports;

use App\Support\Reports\CarrierPerformanceCsv;
use App\Support\Reports\FinanceReportCsv;
use App\Support\Reports\StockReportCsv;
use App\Support\Shipping\CarrierPerformance;
use Tests\TestCase;

/**
 * ANA-003(c) — WHAT THE THREE NEW EXPORT FILES CONTAIN, measured on the row sets themselves.
 * =================================================================================================
 *
 * These are the three report screens that carried NO export at all. The row builders are driven
 * directly rather than through HTTP, for the reason CLAUDE.md records twice: a handler-level fact
 * behind an `abort()`ing middleware is invisible to an HTTP test, and a status-code assertion over
 * a redirect photographs a gate and a missing row as the same thing. The DOORS are driven in
 * `tests/Feature/Reports/ReportExportDoorsTest`; what the files SAY is here.
 *
 * EVERY ASSERTION IS ABOUT A DISCLOSURE SURVIVING, not about a number being right. The numbers come
 * from services with their own tests (`CarrierPerformance`, `FinanceLedgerFigures`,
 * `ProductDataTable::trackedStockState`) and nothing in these builders recomputes one. What these
 * builders can get wrong is dropping a sentence, and that is Phase 05's named defect class: an
 * export which carries a figure without its caveat.
 */
class ReportExportRowsTest extends TestCase
{
    /*
     * -------------------------------------------------------------------------------------------
     * THE STOCK REPORT
     * -------------------------------------------------------------------------------------------
     */

    public function test_the_tab_allowlist_admits_three_keys_and_refuses_everything_else(): void
    {
        foreach ([StockReportCsv::LOW, StockReportCsv::OUT, StockReportCsv::MOST] as $tab) {
            $this->assertTrue(StockReportCsv::knows($tab), $tab . ' is one of the screen\'s tabs.');
        }

        foreach ([null, '', 'low', 'LOW-STOCK', 'pills-low-stock-tab', '../low-stock', 'all'] as $spelling) {
            $this->assertFalse(StockReportCsv::knows($spelling), sprintf(
                '%s is admitted. This is an ALLOWLIST and must stay one: a denylist of bad '
                . 'spellings is always short by the one nobody thought of, which is the census '
                . 'lesson CLAUDE.md records, and here the cost is a file whose first row names a '
                . 'report the merchant did not ask for.',
                var_export($spelling, true)
            ));
        }
    }

    public function test_each_tab_states_which_products_it_lists(): void
    {
        foreach (array_keys(StockReportCsv::tabs()) as $tab) {
            $rows = StockReportCsv::rows($tab, []);

            $this->assertSame('Which products', $rows[1][0]);
            $this->assertNotSame('', trim($rows[1][1]), sprintf(
                'The %s tab states no membership rule. The three tabs answer three different '
                . 'questions over three different populations, and a spreadsheet reader cannot '
                . 'see which one they are holding.',
                $tab
            ));
        }
    }

    public function test_the_most_stocked_file_says_it_is_a_top_ten_and_not_a_warning_list(): void
    {
        $sentence = StockReportCsv::rows(StockReportCsv::MOST, [])[1][1];

        $this->assertStringContainsString('ten', $sentence,
            'Ten rows with no such sentence read as "this store has ten products in stock".');
        $this->assertStringContainsString('ranking, not a warning', $sentence,
            'A product in this file can still be BELOW its low-stock level -- the handler ranks by '
            . 'quantity and takes the top ten, which is a different question from "is this low". '
            . 'A merchant reading it as a healthy list would be reading it backwards.');
    }

    public function test_an_empty_tab_states_a_count_of_zero_rather_than_arriving_as_a_bare_header(): void
    {
        $rows = StockReportCsv::rows(StockReportCsv::LOW, []);

        $this->assertSame(['Products listed', '0'], $rows[2],
            'A file holding nothing but a header row is indistinguishable from a broken download '
            . '-- bar_chart_order_report.blade.php records a merchant receiving exactly that and '
            . 'reading it as a failure. An empty low-stock tab is a GOOD outcome and must say so.');

        $this->assertCount(5, $rows, 'Three metadata rows, a spacer and the header; no data rows.');
    }

    public function test_a_row_carries_the_screens_verdict_and_the_screens_explanation(): void
    {
        $rows = StockReportCsv::rows(StockReportCsv::LOW, [[
            'product_name' => 'Olive oil 1L',
            'category' => 'Pantry',
            'stock_status' => 'allow',
            'stock' => 3,
            'stock_state' => 'low',
            'stock_effective_low' => 5,
        ]]);

        $this->assertSame([
            'Product Name', 'Category', 'Stock Status', 'Stock Quntity', 'What this level means',
        ], $rows[4], 'The four leading headers are the screen table\'s own, including its spelling.');

        $this->assertSame([
            'Olive oil 1L', 'Pantry', 'Low stock', '3', '3 left, at or below the low-stock level of 5.',
        ], $rows[5]);
    }

    public function test_the_quantity_cell_carries_no_thousands_separator(): void
    {
        $rows = StockReportCsv::rows(StockReportCsv::MOST, [[
            'product_name' => 'Rice 5kg', 'category' => 'Pantry', 'stock' => 12400,
            'stock_state' => 'in', 'stock_effective_low' => 5,
        ]]);

        $this->assertSame('12400', $rows[5][3], sprintf(
            'The quantity reads "%s". The screen prints the raw column, so a separator here would '
            . 'be the file disagreeing with the page; and a comma makes the cell TEXT in Excel, so '
            . '=SUM() over the column fails -- the same failure, in the same column, that '
            . 'FigureCsv strips bidi isolates to avoid.',
            $rows[5][3]
        ));
    }

    public function test_a_row_that_reached_the_file_without_a_state_is_named_as_a_defect(): void
    {
        $rows = StockReportCsv::rows(StockReportCsv::LOW, [[
            'product_name' => 'Mystery', 'category' => 'Pantry', 'stock' => 2,
        ]]);

        $this->assertSame('Level unknown', $rows[5][2],
            'A row built without withStockState() is a bug rather than a state, and a blank status '
            . 'cell in a spreadsheet is unreadable as either.');
    }

    /**
     * THE FILE MUST NOT NAME A TAB THAT IS NOT ON THE PAGE -- AND THIS ASSERTION WAS KEYED ON THE
     * MARKUP, SO `P2.5-F-02`'s REDESIGN BROKE IT WHILE PRESERVING THE PROPERTY.
     *
     * Until 2026-12-16 this case required the literal
     * `<h5 class="state-set mb-0">{{ __('Low in Stock Products') }}</h5>` in the view. The premium
     * redesign moved the three headings into one `@foreach` table and renders each as
     * `<h2 class="ss-card__title h6 mb-1">{{ $ssTab['heading'] }}</h2>`, so the literal was gone
     * and the case went red against a screen that still heads all three cards correctly. It went
     * red at INTEGRATION, not in the lane: `tests/Unit/Reports` was outside that lane's per-slice
     * set, which is the hazard CLAUDE.md §3 records for `tests/Feature/Tenancy`.
     *
     * The repair is NOT to re-point the assertion at the new element, which would rot the next time
     * the card chrome changes. The redesign made a STRONGER coupling available, so this case now
     * asserts that one instead:
     *
     *   1. the view's tab table pairs the CSV's own tab IDENTIFIER with the CSV's own heading, as
     *      adjacent keys of one entry -- which the old assertion never checked at all. It matched
     *      the heading text anywhere in the file, so a heading on the wrong tab passed; and
     *   2. the loop renders that heading as a card title, exactly once, so the pairing reaches the
     *      page rather than only the table.
     *
     * The same `$ssTab['heading']` also names the tab's own export control, so a renamed card now
     * renames the file, the accessible name and this assertion together.
     */
    public function test_the_file_names_the_tab_with_the_screens_own_card_heading(): void
    {
        $headings = [
            StockReportCsv::LOW => 'Low in Stock Products',
            StockReportCsv::OUT => 'Out of Stock Products',
            StockReportCsv::MOST => 'Most Stocked Products',
        ];

        $view = (string) file_get_contents(base_path('resources/views/reports/stock_report.blade.php'));

        foreach ($headings as $tab => $heading) {
            $this->assertSame(['Report', $heading], StockReportCsv::rows($tab, [])[0]);

            /* The pairing, not merely the presence: the export identifier the CSV knows this tab
               by, immediately followed by the heading the CSV writes into row 0. */
            $pair = sprintf("'export' => '%s',\n%s'heading' => __('%s'),", $tab, str_repeat(' ', 20), $heading);

            $this->assertStringContainsString($pair, $view, sprintf(
                'The screen no longer pairs the export tab "%s" with the card heading "%s", so the '
                . 'file names a tab that is not on the page -- or names it against the wrong card. '
                . 'A renamed card must rename the file.',
                $tab,
                $heading
            ));
        }

        /* And the pairing reaches the page. One rendering, so a second card cannot quietly print a
           heading the table does not hold. */
        $this->assertSame(
            1,
            substr_count($view, '<h2 class="ss-card__title h6 mb-1">{{ $ssTab[\'heading\'] }}</h2>'),
            'The three headings are no longer rendered once each from the tab table, so the pairing '
            . 'asserted above may not reach the screen at all.'
        );
    }

    /*
     * -------------------------------------------------------------------------------------------
     * THE CARRIER REPORT
     * -------------------------------------------------------------------------------------------
     */

    public function test_the_carrier_file_states_that_there_is_no_on_time_figure(): void
    {
        $rows = CarrierPerformanceCsv::rows([], ['orders' => 0, 'carriers' => 0], 'All time');

        $this->assertSame('What this leaves out', $rows[2][0]);
        $this->assertStringContainsString('no expected delivery date is recorded', $rows[2][1],
            'The obvious carrier number is an on-time rate and this database cannot produce one. A '
            . 'file that silently omitted the sentence would read as a complete carrier report, '
            . 'which is what the requirement\'s own wording forbids.');
    }

    public function test_the_carrier_file_carries_the_period_it_was_taken_for(): void
    {
        $rows = CarrierPerformanceCsv::rows([], ['orders' => 0, 'carriers' => 0], 'last 7 days');

        $this->assertSame(['Period', 'last 7 days'], $rows[1],
            'The page is gone once the file is saved and the label is all that is left. A true '
            . 'number under a false label is the defect these report screens keep recording.');
    }

    public function test_every_hint_the_carrier_screen_shows_is_a_column_of_its_own(): void
    {
        $header = CarrierPerformanceCsv::rows([], [], 'All time')[6];

        $this->assertSame([
            'Carrier', 'Orders', 'Delivered', 'Cancelled', 'Returned', 'Delivered share (%)',
            'Average days to ship', 'Orders behind the average days to ship',
            'Average days to deliver', 'Orders behind the average days to deliver',
            'Orders with dates out of sequence',
        ], $header, 'The sample sizes and the out-of-sequence count are rendered as hint spans on '
            . 'the page. Sorting, filtering or copying a range separates a number from anything '
            . 'that is not beside it, so in a file they are cells.');
    }

    public function test_an_empty_sample_is_words_and_never_a_zero(): void
    {
        $rows = CarrierPerformanceCsv::rows([[
            'carrier_id' => 4, 'name' => 'Aramex', 'orders' => 2, 'delivered' => 0,
            'cancelled' => 2, 'returned' => 0, 'delivered_share' => null,
            'ship_sample' => 0, 'avg_days_to_ship' => null,
            'delivery_sample' => 0, 'avg_days_to_deliver' => null, 'unusable_dates' => 0,
        ]], ['orders' => 2, 'carriers' => 1], 'All time');

        $row = $rows[7];

        $this->assertSame('Nothing delivered yet', $row[5]);
        $this->assertSame('Not enough data', $row[6], 'A 0 in a "days to ship" column reads as '
            . '"same day", which is the opposite of what an empty sample means.');
        $this->assertSame('Not enough data', $row[8]);
        $this->assertSame('0', $row[7], 'The SAMPLE is genuinely zero and is a count, so it is a '
            . 'number; the AVERAGE over it is not a number at all.');
    }

    public function test_the_sample_columns_are_present_even_for_a_carrier_with_nothing_to_report(): void
    {
        $rows = CarrierPerformanceCsv::rows([[
            'carrier_id' => CarrierPerformance::NO_CARRIER, 'name' => null, 'orders' => 1,
            'delivered' => 1, 'cancelled' => 0, 'returned' => 0, 'delivered_share' => 100.0,
            'ship_sample' => 1, 'avg_days_to_ship' => 2.0,
            'delivery_sample' => 1, 'avg_days_to_deliver' => 4.0, 'unusable_dates' => 0,
        ]], ['orders' => 1, 'carriers' => 1], 'All time');

        $this->assertCount(11, $rows[7],
            'Two downloads of this report must have the same shape. A column that appears only '
            . 'sometimes breaks anything a merchant built on the first file.');
    }

    public function test_the_three_carrier_name_facts_come_from_the_shared_resolver(): void
    {
        $rows = CarrierPerformanceCsv::rows([
            ['carrier_id' => 4, 'name' => 'Aramex', 'orders' => 1, 'delivered' => 1, 'cancelled' => 0,
             'returned' => 0, 'delivered_share' => 100.0, 'ship_sample' => 0, 'avg_days_to_ship' => null,
             'delivery_sample' => 0, 'avg_days_to_deliver' => null, 'unusable_dates' => 0],
            ['carrier_id' => CarrierPerformance::NO_CARRIER, 'name' => null, 'orders' => 1, 'delivered' => 0,
             'cancelled' => 0, 'returned' => 0, 'delivered_share' => null, 'ship_sample' => 0,
             'avg_days_to_ship' => null, 'delivery_sample' => 0, 'avg_days_to_deliver' => null,
             'unusable_dates' => 0],
            ['carrier_id' => 9182, 'name' => null, 'orders' => 1, 'delivered' => 0, 'cancelled' => 0,
             'returned' => 0, 'delivered_share' => null, 'ship_sample' => 0, 'avg_days_to_ship' => null,
             'delivery_sample' => 0, 'avg_days_to_deliver' => null, 'unusable_dates' => 0],
        ], ['orders' => 3, 'carriers' => 3], 'All time');

        $this->assertSame('Aramex', $rows[7][0]);
        $this->assertSame('No carrier recorded', $rows[8][0],
            'delivery_id 0 is a real and common row rather than a data fault.');
        $this->assertSame('Unknown carrier (9182)', $rows[9][0],
            'An id naming no method of THIS store is never resolved to a name, because the only '
            . 'row it could name belongs to another merchant. That is a tenancy decision, which is '
            . 'why the file must not resolve it differently from the screen.');
    }

    public function test_the_carrier_file_writes_no_total_row_it_could_not_justify(): void
    {
        $rows = CarrierPerformanceCsv::rows([[
            'carrier_id' => 4, 'name' => 'Aramex', 'orders' => 1, 'delivered' => 1, 'cancelled' => 0,
            'returned' => 0, 'delivered_share' => 100.0, 'ship_sample' => 1, 'avg_days_to_ship' => 2.0,
            'delivery_sample' => 1, 'avg_days_to_deliver' => 4.0, 'unusable_dates' => 0,
        ]], ['orders' => 1, 'carriers' => 1], 'All time');

        $this->assertSame('Aramex', end($rows)[0], sprintf(
            'The file ends with a carrier row and not a total. Four of the eleven columns cannot '
            . 'be added up, and a Total row holding four blanks invites a reader to average the '
            . 'column instead -- an average of per-carrier averages is not the fleet average '
            . 'unless the samples are equal, and they never are. The two meaningful totals are '
            . 'stated at the top: %s.',
            implode(' / ', [$rows[3][0] . ' ' . $rows[3][1], $rows[4][0] . ' ' . $rows[4][1]])
        ));
    }

    /*
     * -------------------------------------------------------------------------------------------
     * THE FINANCE REPORT
     * -------------------------------------------------------------------------------------------
     */

    public function test_the_finance_file_carries_the_three_tiles_the_screen_shows(): void
    {
        $rows = FinanceReportCsv::rows(
            [
                'payments' => ['value' => '1,200.00', 'period' => 'last 30 days', 'hint' => 'Paid orders only.'],
                'profit' => ['value' => null, 'period' => 'last 30 days', 'hint' => 'No cost price recorded.'],
            ],
            ['value' => '340.00', 'period' => 'right now', 'hint' => 'A balance, not a period figure.'],
            'SYP'
        );

        $labels = array_column(array_slice($rows, 4), 0);

        $this->assertSame(
            ['Payments received', 'Estimated gross profit', 'Available to withdraw'],
            $labels,
            'These are the three `:label` attributes of finance_report.blade.php. A tile added to '
            . 'the screen and not the file is the defect AnalyticsExportRows records three times.'
        );
    }

    public function test_the_finance_labels_are_the_screens_own_strings(): void
    {
        $view = (string) file_get_contents(base_path('resources/views/reports/finance_report.blade.php'));

        foreach (FinanceReportCsv::figureLabels() as $key => $label) {
            $this->assertStringContainsString(":label=\"__('" . $label . "')\"", $view, sprintf(
                'The screen no longer labels a tile "%s" (key %s), so the file and the page name '
                . 'the same money differently.',
                $label,
                $key
            ));
        }
    }

    public function test_a_figure_with_no_value_is_written_as_words_and_not_as_a_blank(): void
    {
        $rows = FinanceReportCsv::rows(
            ['payments' => ['value' => null, 'period' => 'last 30 days', 'hint' => 'x'],
             'profit' => ['value' => null, 'period' => 'last 30 days', 'hint' => 'y']],
            ['value' => null, 'period' => 'right now', 'hint' => 'z'],
            'USD'
        );

        foreach (array_slice($rows, 4) as $row) {
            $this->assertSame('Not available', $row[1],
                'A blank cell in a spreadsheet reads as zero, which is the single most dangerous '
                . 'thing this workstream exists to prevent. "We cannot say" is not "nothing".');
        }
    }

    public function test_each_finance_row_carries_its_own_period_so_the_balance_is_not_read_as_a_window(): void
    {
        $rows = FinanceReportCsv::rows(
            ['payments' => ['value' => '1.00', 'period' => 'last 30 days', 'hint' => 'x'],
             'profit' => ['value' => '1.00', 'period' => 'last 30 days', 'hint' => 'y']],
            ['value' => '2.00', 'period' => 'right now', 'hint' => 'z'],
            'USD'
        );

        $this->assertSame('last 30 days', $rows[4][2]);
        $this->assertSame('last 30 days', $rows[5][2]);
        $this->assertSame('right now', $rows[6][2],
            'Available to withdraw is a BALANCE -- a position at an instant -- and is deliberately '
            . 'not windowed on the screen either. Because every row carries its own period, the '
            . 'file states that distinction per row without a word of prose, which is the whole '
            . 'argument for this shape.');
    }

    public function test_the_finance_file_states_which_currency_the_money_is_counted_in(): void
    {
        $rows = FinanceReportCsv::rows(
            ['payments' => ['value' => '1.00', 'period' => 'p', 'hint' => 'h']],
            ['value' => '2.00', 'period' => 'right now', 'hint' => 'h'],
            'SYP'
        );

        $this->assertSame(['Currency', 'SYP'], $rows[1],
            'None of the four columns says it, and the file is read in a spreadsheet with no store '
            . 'behind it. A money column with no stated currency misstates a store\'s trade '
            . 'without saying which way.');
    }
}
