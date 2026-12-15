<?php

namespace App\Support\Analytics;

use App\Models\SavedView;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * `ANA-002` clause (e) — SAVED PERIODS FOR THE REPORT SCREENS.
 * =================================================================================================
 *
 * The recovered requirement is *"Comparisons, filters and saved periods"*. `GAP-221` gave five
 * report screens a period through `AnalyticsPeriod` and `<x-ss.analytics-period-filter>`; the
 * SAVED half reached `/analytics` only. Measured before this class existed:
 * `TableFilterMemory::VOCABULARY` named `analytics` and no report screen, so
 * `SavedView::sanitiseFilters()` answered `[]` for every one of the five — which that vocabulary's
 * own docblock says a caller must read as *"nothing may be saved here"*. A merchant pressing Save
 * on a report screen would have got the "select at least one filter" refusal on a screen where one
 * is always selected.
 *
 * NOTHING ABOUT THE MECHANISM IS RE-IMPLEMENTED HERE, and that is the whole design.
 * `SavedViewPolicy` still decides who may save, `SavedView::forCurrentPrincipal()` is still the
 * only answer to "whose row is this", and `AnalyticsPeriod` still resolves, clamps and labels the
 * window. This class is the SEAM between them for a screen that is not `/analytics`: it knows the
 * five screen names, their routes, and the precedence between a typed period and a saved one.
 *
 * -------------------------------------------------------------------------------------------------
 * THREE DECISIONS, each of which has a measured reason
 * -------------------------------------------------------------------------------------------------
 *
 * 1. EXPLICIT BEATS SAVED. A period typed into the form is meant for this request; a saved one is a
 *    starting point, not a lock. `/analytics` settled this and said why — the reverse order makes
 *    the filter look broken the first time somebody saves a view — and `MerchantAnalyticsController::
 *    chosenPeriod()` is the statement this follows rather than a second opinion.
 *
 * 2. `ss_view` NAMES A ROW ID, SO IT IS NEVER RESOLVED BY ID. `SavedView` is not in
 *    `config/tenancy.php`'s `scoped_models`, so `SavedView::find($id)` reaches every employee's and
 *    every tenant's rows and nothing narrows it. The predicate is `forCurrentPrincipal($screen)` —
 *    store, employee AND screen together — and the id is parsed with `FILTER_VALIDATE_INT`, not
 *    `is_numeric`, which accepts `'5.9'` and rejects `'5abc'` while the engine coerces `'5abc'` to
 *    row 5.
 *
 * 3. A STORED ROW IS NOT TRUSTED. `appliedFilters()` re-sanitises against the screen's vocabulary
 *    on READ as well as on write — the row outlives the code that wrote it — and the result then
 *    goes through `AnalyticsPeriod::fromRequest()` exactly as request input does. So a hand-written
 *    or stale row cannot reach the window by a path the query string does not have.
 *
 * AND A SAVED "ALL TIME" IS NOT A PERIOD. `sanitiseFilters()` drops empty values and
 * `SavedViewController::store()` refuses a view whose filters sanitise to `[]`, so a row with no
 * `ss_period` cannot exist through the product. If one existed anyway, `periodFor()` answers null
 * — all time — rather than letting `AnalyticsPeriod::fromRequest([])` fall through to its
 * `last_30_days` DEFAULT, which would narrow a figure nobody asked to narrow. That fallthrough is
 * the reason every one of these five handlers resolves a period only when one is asked for.
 */
final class ReportSavedPeriod
{
    /**
     * The report screens that carry a saved period, and the route each returns to.
     *
     * THE SCREEN NAME IS A CONSTANT IN THE HANDLER AND NEVER REQUEST INPUT. It reaches `SavedView`
     * as the `screen` column and `SavedViewPolicy` as the permission key, so a name arriving from a
     * caller would choose its own permission. `SavedViewController::screenFrom()` additionally
     * matches the posted name against `TableFilterMemory::screens()` before anything else.
     *
     * EACH NAME IS AT MOST 32 CHARACTERS, because `saved_views.screen` is `VARCHAR(32)` and SQLite's
     * type affinity would not say so. `ReportSavedPeriodTest` asserts that, the vocabulary entry,
     * the permission entry and the route registration for every row here.
     */
    public const ORDER_STATUS = 'report-order-status';

    public const ORDER_COUNTRY = 'report-order-country';

    public const TOP_FIVE = 'report-top-five';

    public const DOWNLOADABLE = 'report-downloadable';

    public const FINANCE = 'report-finance';

    public const SCREENS = [
        self::ORDER_STATUS => 'reports.orderStatusReport',
        self::ORDER_COUNTRY => 'reports.orderCountryReport',
        self::TOP_FIVE => 'reports.top_product',
        self::DOWNLOADABLE => 'reports.order_downloadable_report',
        self::FINANCE => 'reports.finance',
    ];

    /** The query-string key naming a saved view, as `/analytics` already spells it. */
    public const KEY_VIEW = 'ss_view';

    /**
     * The period this request is for: the one that was typed, or the one that was saved, or none.
     *
     * NULL MEANS ALL TIME, which is what these screens answered before `GAP-221` and what they must
     * still answer when nobody has asked for a window.
     */
    public static function periodFor(string $screen, Request $request): ?AnalyticsPeriod
    {
        self::assertDeclared($screen);

        // Explicit beats saved. See decision 1 above.
        if ($request->filled(AnalyticsPeriod::KEY_PERIOD)) {
            return AnalyticsPeriod::fromRequest($request->all());
        }

        $view = self::chosenView($screen, $request);

        if ($view === null) {
            return null;
        }

        $filters = $view->appliedFilters();

        if (! is_string($filters[AnalyticsPeriod::KEY_PERIOD] ?? null)
            || trim($filters[AnalyticsPeriod::KEY_PERIOD]) === '') {
            return null;
        }

        return AnalyticsPeriod::fromRequest($filters);
    }

    /**
     * The saved periods this employee may see on this screen, for the screen's own list.
     *
     * `forCurrentPrincipal()` fails CLOSED when no store resolves or nobody is signed in — it
     * answers `whereRaw('1 = 0')` rather than `where('store_id', null)`, which is
     * `WHERE store_id IS NULL` and would match another tenant's orphaned rows.
     *
     * @return Collection<int, SavedView>
     */
    public static function savedFor(string $screen): Collection
    {
        self::assertDeclared($screen);

        return SavedView::forCurrentPrincipal($screen)->get();
    }

    /**
     * The two view keys a report screen needs on top of the six `GAP-221` already passes.
     *
     * RETURNED AS ONE ARRAY AND MERGED WITH `+` AT THE CALL SITE, so a handler gains this feature
     * without gaining a LINE. That is not tidiness: `CLAUDE.md` §3 records six enforced inventories
     * and well over a thousand documentary citations keyed on `file:line`, and two comments in
     * `RawQueryTenancyInventoryTest` already cite a line in this controller. An insertion above them
     * breaks a citation in a file that is in nobody's diff.
     *
     * `+` KEEPS THE HANDLER'S OWN KEYS AUTHORITATIVE: if a screen ever passes its own `periodScreen`
     * the left-hand array wins, so merging can never silently re-point a screen at another's saved
     * views.
     *
     * @return array{periodScreen: string, savedPeriods: Collection<int, SavedView>}
     */
    public static function viewData(string $screen): array
    {
        return [
            'periodScreen' => $screen,
            'savedPeriods' => self::savedFor($screen),
        ];
    }

    /** The view `ss_view` names, resolved through its owner's predicate and never by id alone. */
    private static function chosenView(string $screen, Request $request): ?SavedView
    {
        $id = filter_var($request->query(self::KEY_VIEW), FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0) {
            return null;
        }

        return SavedView::forCurrentPrincipal($screen)->whereKey($id)->first();
    }

    /**
     * A screen this class does not know is a programming error, not a bad request.
     *
     * It is a constant in a handler, so a wrong one can only arrive by somebody adding a screen in
     * one place and not the others — which must fail loudly here rather than silently answer "no
     * saved periods" on a screen that offers a Save button.
     */
    private static function assertDeclared(string $screen): void
    {
        if (! array_key_exists($screen, self::SCREENS)) {
            throw new InvalidArgumentException(
                "`{$screen}` is not a declared report screen; add it to ReportSavedPeriod::SCREENS, "
                .'TableFilterMemory::VOCABULARY and SavedViewPolicy::SCREEN_PERMISSION together.'
            );
        }
    }
}
