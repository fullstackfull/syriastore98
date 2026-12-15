<?php

namespace App\Support\Reports;

use App\Support\Metrics\MetricCaveat;

/**
 * `ANA-003`(b) + `P05-15` — A CUSTOM REPORT AS A FILE THAT STILL STATES WHAT IT MEANS.
 * =================================================================================================
 *
 * Phase 05's export rule, verbatim from `P05-15`: *"Exports carry the same caveats as the screens;
 * an export that drops a caveat is a defect."* For a merchant-DEFINED report that rule binds
 * harder than for a fixed one, because nobody has reviewed the combination of columns the merchant
 * chose — so the file carries not only the caveats but the DEFINITION of every column in it.
 *
 * EVERYTHING IS A CELL, NEVER A FOOTNOTE. `FigureCsv`'s own docblock makes this point about the
 * analytics export and it is the same point here: a spreadsheet gets sorted, filtered and copied
 * out of, and a disclosure that is not a cell beside the number does not survive any of the three.
 * That is why the partial-bucket flag is its own COLUMN rather than a decoration on the label — a
 * merchant who sorts this file by order value must still be able to see that the first month is
 * half a month.
 *
 * THE ROW SET IS BUILT ONCE AND IN ONE PLACE, which is the lesson `AnalyticsExportRows` records:
 * its row set moved out of the controller the moment a second caller existed, because two copies of
 * "what the export contains" is how a merchant's scheduled file and their clicked file come to
 * disagree. This class has one caller today and is written as though it has two, because the
 * scheduling path is the obvious next one.
 *
 * NOTHING HERE COMPUTES A FIGURE. Every number comes from {@see CustomReportRun}; every sentence
 * comes from {@see CustomReportDefinition} or {@see MetricCaveat}. A formatter that did arithmetic
 * would be a second definition of the report.
 */
final class CustomReportCsv
{
    /**
     * @return list<list<string>>
     */
    public static function rows(CustomReportRun $run): array
    {
        $definition = $run->definition();
        $measures = CustomReportDefinition::measures();

        $rows = [];

        $rows[] = [__('Report'), $definition->name()];
        $rows[] = [__('Period'), $run->period()->label(), $run->period()->from()->toDateString() . ' .. ' . $run->period()->to()->toDateString()];
        $rows[] = [__('Rows'), CustomReportDefinition::dimensions()[$definition->dimension()] ?? $definition->dimension(), CustomReportDefinition::dimensionDefinition($definition->dimension())];
        $rows[] = [__('Which orders'), $definition->filterNote(), CustomReportDefinition::populationNote()];
        $rows[] = [__('Currency'), $run->currency()];

        $rows[] = [''];
        $rows[] = [__('Column'), __('What it counts')];

        foreach ($definition->measureKeys() as $measure) {
            $rows[] = [
                $measures[$measure] ?? $measure,
                CustomReportDefinition::measureDefinition($measure),
            ];
        }

        $rows[] = [''];

        $header = [CustomReportDefinition::dimensions()[$definition->dimension()] ?? $definition->dimension()];

        foreach ($definition->measureKeys() as $measure) {
            $header[] = self::columnHeading($measure, $measures, $run->currency());
        }

        /*
         * THE LAST COLUMN IS ALWAYS PRESENT, even for a grouping that can never be partial (a
         * calendar day inside a whole-day window never is, and a categorical row never is). A
         * column that appears only sometimes makes two files of the same report have different
         * shapes, which breaks anything a merchant has built on top of the first one.
         */
        $header[] = __('Covers the whole row');

        $rows[] = $header;

        foreach ($run->rows() as $row) {
            $line = [$row['label']];

            foreach ($definition->measureKeys() as $measure) {
                $line[] = self::cell($row['values'][$measure] ?? null, $measure);
            }

            $line[] = $row['partial'] ? __('Part of the period only') : __('Yes');

            $rows[] = $line;
        }

        $totals = $run->totals();
        $totalLine = [__('Total')];

        foreach ($definition->measureKeys() as $measure) {
            $totalLine[] = self::cell($totals[$measure] ?? null, $measure);
        }

        $totalLine[] = '';
        $rows[] = $totalLine;

        /*
         * WHAT EACH TOTAL MEANS, as its own row per column. Two of the five totals are NOT the
         * column added up — distinct customers and the period average — and a spreadsheet reader
         * who adds the column themselves and gets a different number will believe the file is
         * wrong. Saying it here is cheaper than being disbelieved.
         */
        foreach ($definition->measureKeys() as $measure) {
            $rows[] = [
                __('Total of :column', ['column' => $measures[$measure] ?? $measure]),
                CustomReportRun::totalMeaning($measure),
            ];
        }

        $notes = $run->notes();
        $caveats = $run->caveats();

        if ($notes !== [] || $caveats !== []) {
            $rows[] = [''];
            $rows[] = [__('What this leaves out')];

            foreach ($caveats as $caveat) {
                $rows[] = [MetricCaveat::message($caveat)];
            }

            foreach ($notes as $note) {
                $rows[] = [$note];
            }
        }

        return $rows;
    }

    /** A money column names its denomination in the heading, so no cell has to repeat it. */
    private static function columnHeading(string $measure, array $measures, string $currency): string
    {
        $label = $measures[$measure] ?? $measure;

        return CustomReportRun::isMoney($measure) ? $label . ' (' . $currency . ')' : $label;
    }

    /**
     * ONE CELL.
     *
     * A NULL IS AN EMPTY CELL AND NEVER A ZERO. `average_order_value` is null when no order
     * contributed a value, and writing `0.00` there would state that the average was nothing —
     * a different and false claim. An empty cell is also what a spreadsheet ignores in its own
     * AVERAGE, which is the right behaviour for a reader who does the arithmetic again.
     *
     * MONEY IS WRITTEN WITH TWO DECIMALS AND NO THOUSANDS SEPARATOR, and no currency symbol: the
     * heading carries the code. A grouping separator is the single most common reason a CSV number
     * imports as text, and `MoneyText::amount()` — which the screen uses — deliberately adds one.
     * So the screen and the file format the same value differently ON PURPOSE, and the VALUE is
     * identical, which is what `P05-15` actually requires.
     */
    private static function cell(float|int|null $value, string $measure): string
    {
        if ($value === null) {
            return '';
        }

        return CustomReportRun::isMoney($measure)
            ? number_format((float) $value, 2, '.', '')
            : (string) (int) $value;
    }
}
