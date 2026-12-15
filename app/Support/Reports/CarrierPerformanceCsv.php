<?php

namespace App\Support\Reports;

use App\Support\Shipping\CarrierPerformance;

/**
 * ANA-003(c) — THE DELIVERY-PERFORMANCE TABLE AS A FILE, with every hint promoted to a column.
 * =================================================================================================
 *
 * WHY THIS EXISTS. Section 04-D bullet 10's carrier screen shipped with no export: thirteen report
 * views carry a download control and this was one of the three that carried none. A carrier
 * comparison is the report a merchant most wants beside a contract negotiation, which is to say
 * off the screen.
 *
 * NOTHING HERE COMPUTES. It is handed the rows `CarrierPerformance::forStore()` already produced for
 * the screen and the totals `CarrierPerformance::totals()` already derived from them. A second
 * aggregation in this file would be a second definition of every number in it, and the averages are
 * means over two DIFFERENT sample sizes -- the single easiest figure in this codebase to recompute
 * slightly differently.
 *
 * THE CARRIER NAME COMES FROM `CarrierPerformance::displayName()`, the same call the Blade makes.
 * The three arms it resolves (a named method, no method at all, an id naming no method of this
 * store) are a tenancy decision and not a formatting one -- see that method -- and a file resolving
 * them differently would be a file about DIFFERENT CARRIERS that still reconciled on every count.
 *
 * EVERY HINT IS A COLUMN. The screen prints each average next to the sample it is over, and prints
 * an out-of-sequence count when there is one; both are rendered as `ss-field__hint` spans. In a
 * file they must be cells, for `FigureCsv`'s reason: sorting, filtering or copying a range
 * separates a number from anything that is not beside it. An average of "4 days" over one order and
 * over four hundred are different claims, and the screen's own docblock says so.
 *
 *   * THE SAMPLE COLUMNS ARE ALWAYS PRESENT, even for a carrier with no usable dates, so two
 *     downloads of this report always have the same shape. `CustomReportCsv` records the same
 *     decision for its partial-bucket column and the same reason: a column that appears only
 *     sometimes breaks anything a merchant built on the first file.
 *   * AN EMPTY SAMPLE IS WORDS, NEVER 0 -- `Not enough data`, the screen's own string. A 0 in a
 *     "days to deliver" column reads as "same day", which is the opposite of what it means. That
 *     sentence is the screen's docblock, quoted because the hazard is identical here.
 *
 * COUNTS ARE WRITTEN BARE, WITHOUT THE SCREEN'S THOUSANDS SEPARATOR, and the asymmetry is
 * deliberate rather than an oversight. `number_format()` on the page is a rendering choice; in a
 * spreadsheet cell a comma makes the value TEXT, so `=SUM()` over the column fails -- the same
 * failure, in the same column, that `FigureCsv`'s bidi-isolate note was written about. The prose
 * columns keep their formatting because nobody adds them up.
 *
 * THE MISSING METRIC IS NAMED IN THE FILE, exactly as on the screen. There is no on-time figure
 * because no expected delivery date is recorded against an order, and a file that silently omitted
 * that sentence would read as a complete carrier report -- which is what the requirement's own
 * wording forbids. It is row 3.
 */
final class CarrierPerformanceCsv
{
    /**
     * @param  list<array<string, mixed>>  $carrierRows  rows from `CarrierPerformance::forStore()`
     * @param  array<string, int>  $totals  from `CarrierPerformance::totals()`
     * @return list<list<string>>
     */
    public static function rows(array $carrierRows, array $totals, string $periodLabel): array
    {
        $rows = [];

        $rows[] = [__('Report'), __('Delivery Performance Report')];
        $rows[] = [__('Period'), $periodLabel];
        $rows[] = [
            __('What this leaves out'),
            __('There is no on-time figure here because no expected delivery date is recorded against an order. These columns are the dates your orders really carry.'),
        ];
        $rows[] = [__('Total orders'), (string) (int) ($totals['orders'] ?? 0)];
        $rows[] = [__('Carriers'), (string) (int) ($totals['carriers'] ?? 0)];

        $rows[] = [''];

        $rows[] = [
            __('Carrier'),
            __('Orders'),
            __('Delivered'),
            __('Cancelled'),
            __('Returned'),
            __('Delivered share (%)'),
            __('Average days to ship'),
            __('Orders behind the average days to ship'),
            __('Average days to deliver'),
            __('Orders behind the average days to deliver'),
            __('Orders with dates out of sequence'),
        ];

        foreach ($carrierRows as $carrierRow) {
            $rows[] = [
                CarrierPerformance::displayName([
                    'carrier_id' => (int) ($carrierRow['carrier_id'] ?? CarrierPerformance::NO_CARRIER),
                    'name' => $carrierRow['name'] ?? null,
                ]),
                (string) (int) ($carrierRow['orders'] ?? 0),
                (string) (int) ($carrierRow['delivered'] ?? 0),
                (string) (int) ($carrierRow['cancelled'] ?? 0),
                (string) (int) ($carrierRow['returned'] ?? 0),
                /*
                 * THE `%` SIGN IS NOT WRITTEN INTO THE CELL. The screen prints it beside the
                 * number; here it is in the column HEADING instead, so the cell stays a number a
                 * spreadsheet can average or chart. A trailing `%` makes the value text in Excel
                 * just as a comma does.
                 */
                ($carrierRow['delivered_share'] ?? null) === null
                    ? __('Nothing delivered yet')
                    : (string) $carrierRow['delivered_share'],
                ($carrierRow['avg_days_to_ship'] ?? null) === null
                    ? __('Not enough data')
                    : (string) $carrierRow['avg_days_to_ship'],
                (string) (int) ($carrierRow['ship_sample'] ?? 0),
                ($carrierRow['avg_days_to_deliver'] ?? null) === null
                    ? __('Not enough data')
                    : (string) $carrierRow['avg_days_to_deliver'],
                (string) (int) ($carrierRow['delivery_sample'] ?? 0),
                (string) (int) ($carrierRow['unusable_dates'] ?? 0),
            ];
        }

        /*
         * NO TOTAL ROW UNDER THE TABLE, and the omission is the decision. Four of the eleven
         * columns cannot be added up -- two averages, a share and a sample -- and a `Total` row
         * holding four blanks invites a reader to fill them in by averaging the column, which is
         * wrong for every one of the four (an average of per-carrier averages is not the fleet
         * average unless the samples are equal, and they never are). The two totals that ARE
         * meaningful are stated at the top, where the screen's own footer states them.
         */

        return $rows;
    }
}
