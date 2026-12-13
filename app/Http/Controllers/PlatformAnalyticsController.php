<?php

namespace App\Http\Controllers;

use App\Support\Metrics\PlatformAnalyticsFigures;
use Illuminate\Http\Request;

/**
 * THE PLATFORM OPERATOR'S CROSS-TENANT ANALYTICS SCREEN. P5-7 / ANA-001.
 *
 * ONE READ, NO WRITES, NO REQUEST INPUT. There is no store parameter, no date parameter and no
 * filter, so there is nothing a caller could supply and therefore nothing to validate. That is
 * deliberate: CLAUDE.md records that a tenant predicate built from caller-supplied input is not a
 * tenant check and has produced four separate defects in this codebase, and a screen that reads
 * EVERY tenant is the worst possible place to accept an id from a request.
 *
 * WHY THE GATE IS IDENTITY AND NOT A PERMISSION -- the one decision in this slice.
 *
 * The plan's rule for operator surfaces is "operator-first authorization, never bare isAbleTo()".
 * For a CROSS-TENANT screen, operator-first collapses to operator-ONLY, and the reason is specific
 * to this product rather than a matter of taste: a merchant creates their own roles
 * (`RoleController::store`, reachable with the `Create Role` permission that the shared `admin`
 * role carries for every self-registered merchant). So "holds permission X" is, for a merchant,
 * largely self-assignable. A permission name would therefore be the wrong kind of gate here even
 * though it is the right kind for `/analytics`, where the data is the caller's own either way.
 *
 * `config/superadminaccess.php` does hold 13 names a merchant may NOT grant themselves, filtered
 * server-side on both role write paths by `RoleController::filterGrantablePermissions`. It was
 * considered and not used: it is a GRANTABILITY control over plan, country, language, module and
 * currency administration, and widening it to cover reporting would change an unrelated surface to
 * express something `users.type` already says exactly.
 *
 * So the gate is `PlatformOperatorOnly`, attached in `routes/web.php` beside the merchant screen it
 * mirrors. It is reused rather than re-derived: it already compares `strtolower(trim(users.type))`
 * against `'super admin'` (there is NO super-admin bypass in Laratrust here, so `isAbleTo()` alone
 * refuses the operator), it defers the anonymous case to `auth` rather than answering it, and it
 * answers 403 and never 401 -- repo B's `lib/network/network.dart` maps any 401 to a forced logout
 * that clears stored preferences.
 *
 * NO STORE NEEDS TO BE SELECTED, which is the one way this screen differs from `/analytics`.
 * `getCurrentStore()` returns the hardcoded literal 1 for a `super admin`, so the merchant screen
 * has to refuse an operator who has chosen nothing -- otherwise it would present one particular
 * merchant's figures as "the" figures. This screen never calls it: it is explicitly the view across
 * all stores, so there is nothing to select and nothing to refuse.
 */
class PlatformAnalyticsController extends Controller
{
    public function index(Request $request)
    {
        return view('platform.analytics', [
            'figures' => PlatformAnalyticsFigures::forPlatform(),
        ]);
    }

    /**
     * P5-8 — THE SAME FIGURES AS A FILE, WITH EVERY DISCLOSURE ATTACHED TO ITS OWN ROW.
     *
     * Same figures class, same arguments, no second query: the screen and the file cannot disagree
     * about a number. `FigureCsv` makes the period and the limits COLUMNS rather than a footnote,
     * which matters more here than anywhere else in the product -- the money block is a set of
     * per-currency amounts that must never be added together, and a spreadsheet is exactly the tool
     * that invites someone to add them. So the sentence saying so is repeated on every currency row.
     *
     * SAME GATE AS THE SCREEN. `PlatformOperatorOnly` is attached to this route in `routes/web.php`
     * beside `index`'s. An export route with a weaker guard than the screen it exports is a classic
     * way to lose a control, and this one would lose it across every tenant at once.
     */
    /**
     * THE BREAKDOWN LABELS, kept beside the figure map in `export()` and derived from nothing --
     * it is the file's breakdown set, as `AnalyticsExportRows::breakdownLabels()` is the
     * merchant's. Its labels are the SAME strings the screen's headings use, so the file and the
     * page cannot name the same breakdown differently.
     *
     * @return array<string, string>
     */
    public static function breakdownLabels(): array
    {
        return [
            'devices' => __('Devices'),
            /*
             * THE THREE VISITOR-AUTHORED BREAKDOWNS, released by `D-N41` and `D-N42` on
             * 2026-12-06. Their labels are the merchant screen's own strings, so one quantity
             * carries one name on both screens and in both files.
             */
            'channels' => __('Referring pages'),
            'deviceChannels' => __('Devices by referring page'),
            'sources' => __('Orders by channel'),
            'campaigns' => __('Campaign traffic'),
            'loyalty' => __('Loyalty points'),
            /*
             * `D-N35`, 2026-12-13 — THE TWO MULTI-PART SETTLEMENT PANELS, added in the SAME change
             * as the operator screen's own, because the three notes on the merchant twin's list
             * record a breakdown reaching the screen and not the file three separate times.
             *
             * They carry a THIRD value per row — the currency — and `breakdownRows()` already has
             * the optional `detail` key for exactly that, added for the cross-tenant campaign panel
             * whose store count is not decoration either. A file that dropped the currency would
             * state an amount belonging to no denomination.
             */
            'couponPerformance' => __('Coupon performance'),
            'unpaidOrders' => __('Orders still awaiting payment'),
            'shippingAndTax' => __('Shipping and tax collected'),
        ];
    }

    /**
     * THE PER-CURRENCY MONEY BLOCKS THE FILE CARRIES — `D-N35`, 2026-12-13.
     *
     * `export()` called `FigureCsv::currencyRows()` three times with the label written out at the
     * call site, and `FigureExportTest` had to carry a FOURTH copy of those three labels because,
     * in its own words, *"there is no source map to read"*. `D-N35` would have made that six and
     * seven. So the map exists now and both the handler and the guard read it: a block added to the
     * screen and not here is a red test rather than a silent omission, which is the property
     * `breakdownLabels()` and `figureLabels()` already had.
     *
     * The three pre-existing labels are byte-identical to the strings `export()` passed, so no cell
     * in any file moves and no translation key changes.
     *
     * @return array<string, string>
     */
    public static function currencyBlockLabels(): array
    {
        return [
            'payments' => __('Payments collected'),
            'profit' => __('Estimated gross profit'),
            'redemptions' => __('Coupon discounts given'),
            /*
             * `D-N35`'s three single-amount figures. Their labels are the merchant screen's own
             * strings, so one quantity carries one name on both screens and in both files.
             */
            'cancellations' => __('Value of cancelled orders'),
            'refundsPaid' => __('Refunds paid to customers'),
            'netReceipts' => __('Net money received'),
        ];
    }

    /**
     * THE SINGLE-VALUE FIGURES THE FILE CARRIES, extracted from `export()` for the same reason
     * `breakdownLabels()` is: so a TEST can read the map instead of re-declaring it.
     *
     * AND IT CLOSES A MEASURED HOLE IN THAT GUARD, found by a mutation run rather than by reading.
     * `FigureExportTest` derived its expectation from `forPlatform()` and compared it against a
     * hard-coded list of its own, which catches a figure added to the SCREEN and not to this map.
     * It did NOT catch the opposite: deleting `'visits' => self::visits(...)` from `forPlatform()`
     * passed, because `FigureCsv::rows()` iterates this map and SKIPS an entry whose figure has no
     * `value` key -- an absent figure and a breakdown are indistinguishable to it -- so the cell
     * simply vanished and the test, deriving its expectation from the now-shorter figure array,
     * expected nothing. Reading the map from here lets the guard assert BOTH directions, which is
     * what "the map and the source must not disagree" was always supposed to mean.
     *
     * @return array<string, string>
     */
    public static function figureLabels(): array
    {
        return [
            'stores' => __('Stores'),
            'orders' => __('Orders'),
            'visits' => __('Page views'),
            'buyers' => __('Buyers'),
            'retention' => __('Repeat purchase'),
            /*
             * `P05-14`, 2026-12-06. A single figure and therefore a `rows()` entry rather than a
             * breakdown: it is the merchant screen's own conversion quantity read across tenants,
             * on the basis that screen already ships. `PlatformAnalyticsFigures::conversion()`
             * holds why the numerator is restricted to the stores whose page views are recorded.
             */
            'conversion' => __('Conversion'),
        ];
    }

    public function export(Request $request)
    {
        $figures = PlatformAnalyticsFigures::forPlatform();

        /*
         * THIS MAP IS THE FILE'S FIGURE SET, and `FigureCsv::rows()` iterates IT rather than
         * `$figures` -- so a figure the screen renders and this map omits is dropped from the
         * download in silence, with no error anywhere. That has now happened twice in this
         * codebase: `AnalyticsExportRows::breakdownLabels()`'s own comment records the campaign
         * breakdown shipping to the SCREEN and not to the FILE, and `retention` repeated it here,
         * added by the commit that put *Repeat purchase* on the operator screen.
         *
         * `FigureExportTest::test_the_platform_file_carries_every_figure_the_platform_screen_shows`
         * now fails when this map and `PlatformAnalyticsFigures::forPlatform()` disagree. It
         * derives its expectation from the figure source rather than from a second hard-coded
         * list, so adding a figure to the screen and not to this map is a red test rather than a
         * quiet omission. The merchant side has had that guard all along; the operator side did
         * not, which is the whole reason this was missable.
         */
        $rows = \App\Support\Metrics\FigureCsv::rows($figures, self::figureLabels());

        /*
         * THE PER-CURRENCY MONEY BLOCKS, as a LOOP OVER A MAP rather than one hand-added call each
         * — `D-N35`, 2026-12-13. Payments, profit and coupon discounts were three separate calls
         * with their labels written here, and `FigureExportTest` carried a fourth copy of those
         * labels for want of a source map; `D-N35`'s three more would have made that six and seven.
         *
         * The shape is `{rows: [{currency, amount}], period, hint}`, so each gets one row per
         * currency with NO total and every row repeats the sentence saying the rows are not to be
         * added. A spreadsheet is the one tool that invites a reader to total a column, which is
         * why that disclosure travels per row rather than once.
         *
         * `currencyRows()` writes its own `Not available` row for an empty or withheld block and
         * the reason travels in the disclosure column, so the file says "we cannot say" rather than
         * omitting the block. Across tenants that is the COMMON state for coupon discounts, because
         * one store still carrying pre-fix redemption history makes the summed figure carry its
         * errors; it is the correct state and not a fallback.
         */
        foreach (self::currencyBlockLabels() as $key => $label) {
            if (! isset($figures[$key])) {
                continue;
            }

            foreach (\App\Support\Metrics\FigureCsv::currencyRows($figures[$key], $label) as $row) {
                $rows[] = $row;
            }
        }

        foreach (self::breakdownLabels() as $key => $label) {
            if (isset($figures[$key])) {
                foreach (\App\Support\Metrics\FigureCsv::breakdownRows($figures[$key], $label) as $row) {
                    $rows[] = $row;
                }
            }
        }

        return response(\App\Support\Metrics\FigureCsv::render($rows), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="platform-analytics.csv"',
        ]);
    }
}
