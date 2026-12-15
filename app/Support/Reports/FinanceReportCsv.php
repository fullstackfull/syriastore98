<?php

namespace App\Support\Reports;

use App\Support\Metrics\FigureCsv;

/**
 * ANA-003(c) — THE FINANCE REPORT AS A FILE, through the caveat writer rather than beside it.
 * =================================================================================================
 *
 * WHY THIS EXISTS. `/reports/finance-reports` was the third report screen with no export at all.
 * It is also the one where an export dropping a disclosure would do the most damage: both its money
 * tiles are CLAMPED to the ledger's verified coverage, so the number on the tile is true of a
 * window that is not always the window the merchant asked for, and the sentence saying so is the
 * only thing that makes the figure honest.
 *
 * SO IT GOES THROUGH `FigureCsv::rows()` AND NOT AROUND IT. Three tiles, three rows, four columns:
 * the figure's name, its value, the period it covers and what it leaves out. That writer already
 * carries every rule this file would otherwise have to restate -- a null value is written as
 * `Not available` rather than blank (a blank cell in a spreadsheet reads as zero), the bidi isolates
 * the figures wrap numbers in are stripped so `=SUM()` works, and the disclosure is a CELL beside
 * the number rather than a footnote, because sorting or copying separates a number from a footnote.
 *
 * NOTHING HERE RE-READS THE LEDGER. It is handed what the Blade is handed:
 * `FinanceLedgerFigures::forStore()`'s two tiles and `WalletEntitlementFigure::forStore()`'s one.
 * A second read would be a second definition of a merchant's money, and the clamp -- which refuses,
 * in words, a period ending before the records begin -- would have to be reimplemented to match.
 * The handler's own note on that is explicit: a second copy of the clamp is how two screens start
 * disagreeing about the same money.
 *
 * THE WALLET TILE IS IN THE FILE AND IS NOT WINDOWED, exactly as on the screen. `Available to
 * withdraw` is a BALANCE -- a position at an instant, whose own `period` reads "right now" -- and
 * its assembler takes no window at all. Its period cell therefore says something different from the
 * two above it, which is the correct and intended reading: a date range over a balance would not
 * narrow a number, it would invent one. Because each row carries its OWN period, the file states
 * that distinction per row without a word of prose, which is the whole argument for this shape.
 *
 * THE LABELS ARE THE ONLY STRINGS CHOSEN HERE and they are the screen's own, byte for byte --
 * `Payments received`, `Estimated gross profit`, `Available to withdraw` are the three `:label`
 * attributes in `reports/finance_report.blade.php`. `AnalyticsExportRows` records the same decision
 * and the test that holds it: the file's row set is compared against the screen's tile set, so a
 * tile added to one and not the other fails rather than ships.
 */
final class FinanceReportCsv
{
    /**
     * The tiles, in the order the screen shows them.
     *
     * @return array<string, string>
     */
    public static function figureLabels(): array
    {
        return [
            'payments' => __('Payments received'),
            'profit' => __('Estimated gross profit'),
            'wallet' => __('Available to withdraw'),
        ];
    }

    /**
     * @param  array<string, mixed>  $ledgerFigures  from `FinanceLedgerFigures::forStore()`
     * @param  array<string, mixed>  $walletFigure  from `WalletEntitlementFigure::forStore()`
     * @return list<list<string>>
     */
    public static function rows(array $ledgerFigures, array $walletFigure, string $currencyCode): array
    {
        $rows = [];

        $rows[] = [__('Report'), __('Finance Report')];

        /*
         * THE CURRENCY IS ITS OWN ROW, because none of the four columns says it. The two ledger
         * tiles are counted in the store's configured currency and the file is read in a
         * spreadsheet with no store behind it -- `product_order_export`'s `figureCurrency` note
         * records the same gap being closed for the same reason: a money column with no stated
         * currency understates or overstates a store's trade without saying which.
         */
        $rows[] = [__('Currency'), $currencyCode];

        $rows[] = [''];

        /*
         * `wallet` IS GRAFTED INTO THE SAME MAP, because it is a figure of the same shape that
         * simply arrives from a different assembler. Keying it here rather than in the handler
         * keeps the key and its label in one file, so the pair cannot be spelled differently by
         * two callers -- which is the mistake `AnalyticsExportRows`'s three notes each record.
         */
        $figures = $ledgerFigures;
        $figures['wallet'] = $walletFigure;

        foreach (FigureCsv::rows($figures, self::figureLabels()) as $row) {
            $rows[] = $row;
        }

        return $rows;
    }
}
