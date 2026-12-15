<?php

namespace App\Http\Middleware;

use App\Services\ReportAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who may open or export a report.  P1-SEC-09.
 *
 * ReportController has 29 public methods and no authorization of any kind: the three report permissions (`Manage Reports`,
 * `Manage Order Reports`, `Manage Stock Reports`) were enforced ONLY by the sidebar menu (CompanyMenuListener), so a staff member whose
 * role held none of them received a byte-identical report body to the owner by URL -- order counts, revenue, top products, country
 * breakdown, customer lists, CSV/XLSX exports. Within one tenant (getCurrentStore() scopes the data), a vertical privilege escalation.
 *
 * ONE MECHANISM, attached in ReportController's constructor (`$this->middleware(...)`; Laravel 11's HasMiddleware cannot be implemented on
 * a class that extends this application's legacy Controller -- see PlanCouponController), so a handler added later is covered without a
 * line of its own. The action -> permission map below mirrors the menu entry that links to each screen, and an action NOT in the map is
 * held to `Manage Reports` rather than left open (a census test asserts every routed action is mapped, so that default is a net).
 *
 * ORDER OF THE CHECKS, as everywhere here: the platform operator first (Laratrust has no super-admin bypass, so isAbleTo() alone would
 * refuse the one principal who reads every store); then the tenant OWNER (`creatorId() === id`), because the seeded `admin` role of a
 * merchant created before a permission name existed would otherwise lock the owner out of their own reports -- the same reasoning as
 * StoreSettingsAccess::permits; then the named permission. Staff resolve to their employer's creatorId, so they get no owner pass.
 *
 * A refusal is a redirect with an error (a 403 for a JSON/ajax caller), never a 401: these are web routes, but the shipped Flutter app
 * force-logs-out on any 401 and the rule is applied uniformly.
 */
class ReportPermission
{
    private const REPORTS = 'Manage Reports';
    private const ORDERS = 'Manage Order Reports';
    private const STOCK = 'Manage Stock Reports';

    /*
     * ANA-001. THE FINANCE REPORT TAKES THE FINANCE PERMISSION, NOT `Manage Reports`, AND THAT IS THE
     * WHOLE AUTHORIZATION DECISION OF THIS SLICE.
     *
     * The traceability row's complaint is that finance is absent from the Reports CENTRE -- it is a
     * discoverability gap, not an access one. `/finance` already shows these figures behind
     * `View Finance Dashboard`. Putting the same figures in the centre behind `Manage Reports` would
     * show a tenant's money to every principal holding a reports permission, which is a strictly
     * WIDER audience than the screen they come from. So the centre entry requires the SAME permission
     * as `/finance`: the screen moves, the audience does not.
     *
     * `ACTIONS`'s fallback is `Manage Reports` and is fail-CLOSED for an unmapped action, which means
     * an unmapped finance action would have been admitted by the wrong permission rather than
     * refused. Mapping it explicitly is what prevents that, and `ReportAuthorizationTest` asserts
     * every routed report action is mapped, so the omission could not have passed silently.
     */
    private const FINANCE = 'View Finance Dashboard';

    /** Controller action => the permission of the menu entry that links to it. */
    public const ACTIONS = [
        'index' => self::REPORTS, 'reports_chart' => self::REPORTS, 'export' => self::REPORTS, 'top_product' => self::REPORTS,

        /* ANA-003's scheduled exports. `ACTIONS[$action] ?? self::REPORTS` would already gate these
           on `Manage Reports` -- the fallback is fail-CLOSED -- but an implicit gate is one nobody
           can find by reading this map, and a future action that SHOULD carry a different
           permission would inherit this one silently. Named explicitly for that reason. */
        'storeSchedule' => self::REPORTS, 'destroySchedule' => self::REPORTS,
        /* ANA-003(d). Pausing and resuming a schedule is the same authority as creating or
           stopping one -- it decides whether store figures are e-mailed on a timer -- so it is
           named here beside its siblings rather than inheriting the fallback. */
        'setScheduleActive' => self::REPORTS,
        'storeThresholds' => self::REPORTS, 'storeMovementSettings' => self::REPORTS,

        /* `ANA-003`(b)'s custom reports. All four named EXPLICITLY, for the reason the entries
           above give: the fallback would answer `Manage Reports` anyway, so an implicit gate here
           and a decided one are indistinguishable from behaviour — only an explicit entry lets
           `AnalyticsRouteAuthorizationCensusTest` tell them apart. The permission is the same one
           `/analytics` takes because a custom report reads the SAME order rows that screen reads,
           grouped differently: a narrower name would hide a merchant's own reports from them, and
           a wider one would be a second, weaker door onto figures `Manage Reports` already
           governs. */
        'customReports' => self::REPORTS, 'exportCustomReport' => self::REPORTS,
        'storeCustomReport' => self::REPORTS, 'destroyCustomReport' => self::REPORTS,

        'OrderReport' => self::ORDERS, 'order_reports_chart' => self::ORDERS, 'order_report_export' => self::ORDERS,
        'order_bar_report_export' => self::ORDERS, 'BarChartOrderReport' => self::ORDERS, 'order_reports_chart_data' => self::ORDERS,
        'OrderSaleProductReport' => self::ORDERS, 'order_product_reports' => self::ORDERS, 'product_order_export' => self::ORDERS,
        'OrderSaleCategoryReport' => self::ORDERS, 'order_category_reports' => self::ORDERS, 'category_order_export' => self::ORDERS,
        'OrderDownlodableReport' => self::ORDERS, 'OrderSaleBrandReport' => self::ORDERS, 'order_brand_reports' => self::ORDERS,
        'brand_order_export' => self::ORDERS, 'showOrderStatusReport' => self::ORDERS, 'showCountryOrderReport' => self::ORDERS,
        /* Section 04-D bullet 10's carrier-performance screen. An ORDER report: it counts a
           store's own orders per carrier, so it belongs with the other order reports rather
           than under the broader `Manage Reports`. An unmapped action would fall back to
           `Manage Reports`, which is fail-closed but answers a different question. */
        'deliveryPerformanceReport' => self::ORDERS,
        /* `ANA-003`(c)'s server-side export of that same table. Named explicitly for the
           reason every entry here is: the fallback would answer `Manage Reports`, which is a
           DIFFERENT permission from the screen's, so an unmapped export would have been
           admitted by the wrong one rather than refused. */
        'delivery_performance_export' => self::ORDERS,

        'financeReport' => self::FINANCE,
        /* `ANA-003`(c). THE EXPORT TAKES THE FINANCE PERMISSION TOO, and this is the entry
           the fallback would have got most wrong: `Manage Reports` would have let every
           principal holding a reports permission DOWNLOAD a tenant's money, which outlives
           the session in a way a screen does not. Its route carries `finance.permission` as
           well, for the reason the route's own note gives. */
        'finance_report_export' => self::FINANCE,

        'StockReport' => self::STOCK, 'getLowStockProducts' => self::STOCK, 'getOutOfStockProducts' => self::STOCK, 'getMostStockedProducts' => self::STOCK,
        /* `ANA-003`(c). The three tabs as files. One action, one `?tab=` per request, the
           same permission as the three datatable handlers whose rows it writes. */
        'stock_report_export' => self::STOCK,
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $action = $route === null ? '' : $route->getActionMethod();
        $permission = self::ACTIONS[$action] ?? self::REPORTS;

        $user = auth('web')->user();

        /*
         * DELEGATED, NOT REIMPLEMENTED. The three checks and their order moved verbatim into
         * `ReportAccess::permits()` so that a VIEW can ask the same question before offering a link
         * to a report screen (MKT-001). A null user is refused inside it, which is what the old
         * `if ($user !== null)` did by falling through to the refusal below.
         */
        if (ReportAccess::permits($user, $permission)) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['status' => 'error', 'message' => __('Permission denied.')], 403);
        }

        return redirect()->back()->with('error', __('Permission denied.'));
    }
}
