<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderCouponDetail;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Models\Customer;
use App\Models\ProductBrand;
use App\Models\Utility;
use App\Support\Metrics\FigureCsv;
use App\Support\Metrics\FinanceLedgerFigures;
use App\Support\Reports\CarrierPerformanceCsv;
use App\Support\Reports\FinanceReportCsv;
use App\Support\Reports\StockReportCsv;
use App\Support\Reports\AppliedCouponDiscountPerOrder;
use App\Support\Reports\CalendarPeriod;
use App\Support\Tenancy\OperatorStoreSelection;
use App\Support\Metrics\MetricWindow;
use App\Support\Reports\DimensionPeriodRevenue;
use App\Support\Reports\OrderChartMoneySeries;
use App\Support\Reports\OrderItemCountIntegrity;
use App\Support\Reports\OrderProductLines;
use App\Support\Reports\ReportCurrencyNarrowing;
use App\Support\Reports\ReportFigureNote;
use App\Support\Reports\TopSellersByOrderCount;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Session;
use App\DataTables\SalesDownloadableProductDataTable;

class ReportController extends Controller
{
    /**
     * P1-SEC-09: every report handler is gated by the permission of the menu entry that links to it (App\Http\Middleware\ReportPermission),
     * one mechanism for the whole controller rather than a copy per handler. Declared here and not as HasMiddleware: see PlanCouponController.
     */
    public function __construct()
    {
        $this->middleware(\App\Http\Middleware\ReportPermission::class);
    }

    /*
     * P5-3b -- WHY EVERY MONTH-WINDOW BOUND IN THIS FILE USES `whereDate` AND NOT `where`.
     *
     * Eighteen bounds across three handlers read
     *   ->where('order_date', '<=', date('Y-m-t', $end))
     * which compares a BARE DATE STRING against a DATETIME column. MySQL casts it to midnight, so
     * `order_date <= '2026-10-31'` admitted an order placed at 2026-10-31 00:00:00 and refused one
     * placed at 00:00:01 -- the whole final day of trading, minus the first second.
     *
     * `date('Y-m-t')` for *this month* and *year* resolves to a date in the future for most of the
     * period, so there it only bit on the final day itself. For *last month* it always resolves to
     * a date already past, so **the last day of trading was missing from that report every single
     * month**.
     *
     * MEASURED, not inferred. On MariaDB 10.11.14 with 195.00 of orders placed inside the period,
     * the sales report returned 112.00 -- short by exactly the 70.00 and 13.00 placed on the final
     * day at 14:00 and 23:59:59, while the 7.00 placed at midnight was admitted.
     * `tests/Support/Security/bin/verify-report-window-boundary-on-mysql.php` is that measurement.
     *
     * `whereDate` compares `DATE(col)` against the bound, which is right at both ends and is the
     * idiom THIS FILE ALREADY USES at :260-261 and :269-297. The lower bound was already correct
     * -- `>= 'Y-m-01'` is midnight on the first -- and was converted with it so the pair reads as
     * one intent; `DATE(col) >= '2026-11-01'` and `col >= '2026-11-01'` select the same rows.
     *
     * THERE IS NO INDEX TO LOSE. `orders` carries no `(store_id, order_date)` composite, so these
     * queries were already a `store_id` scan filtered by date, and wrapping the column in `DATE()`
     * costs nothing that was being used.
     *
     * NOTE FOR ANYONE ADDING A TEST HERE -- AND THIS NOTE SAID THE OPPOSITE UNTIL 2026-12-01.
     * It read: *"this controller calls `MONTH()` 36 times and `YEAR()` 9 times inside `selectRaw`,
     * and SQLite has neither -- so every handler in this file answers HTTP 500 under the project's
     * test suite and CANNOT be covered by it."* **BOTH HALVES ARE NOW FALSE.** `GAP-221`'s chart
     * rewrite removed the last of them, and the count measured over this file's CODE (tokenizer,
     * comments stripped) is **0** for every one of `MONTH(`, `YEAR(`, `DATE_FORMAT(`, `DAYNAME(`,
     * `SUBSTRING_INDEX(`, `DATEDIFF(`, `WEEK(`, `QUARTER(`, `DAYOFWEEK(`, `STR_TO_DATE(` and
     * `GROUP_CONCAT(`. `ChartReportsSuiteReachabilityTest` drives the three chart handlers under
     * the suite and proves it. **So WRITE THE TEST.** The reason this stale note mattered is that
     * it sat at the top of the file telling exactly the reader it addresses not to bother, and
     * nothing could catch it: `InlineMoneyAccumulationCensusTest` strips comments with the
     * tokenizer AND reads method BODIES, so a class-level docblock is outside its reach on both
     * axes. Found by the independent review of that slice, as `F2`.
     *
     * The history is worth keeping, because it is why an eighteen-site date-boundary bug survived
     * 9,112 Feature tests and why the evidence for THAT fix is a MySQL script rather than a test.
     * It is no longer a reason for the NEXT fix to be one.
     *
     * (ROUGHLY TWENTY ABSOLUTE `ReportController.php:<n>` CITATIONS IN `docs/` AND IN OTHER TESTS'
     * DOCBLOCKS WENT STALE ON 2026-12-01, and NO NUMBER IS STATED HERE ON PURPOSE. The first form of
     * this sentence quoted a measured `+31`, and it was wrong before it was saved -- the paragraph
     * CARRYING it is itself an insertion above most of those citations, so writing the delta down
     * changed the delta. That is CLAUDE.md's own lesson arriving inside the note about it, and its
     * resolution is the same: cite `ReportController::<method>()`, which cannot drift and which a
     * grep finds. None of the stale citations is asserted by a test -- the `|...|` arrays in
     * `AnalyticsEloquentTenancyCensusTest` hold COUNTS, not line numbers, and no Eloquent call site
     * moved -- so nothing went red and nothing said so, which is exactly why they are stale.)
     */

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {

        return view('reports.index');
    }

    public function reports_chart(Request $request)
    {
        $store_id = getStoreById(OperatorStoreSelection::reportStoreId());
        if ($request->chart_data == 'last-month') {
            $data = 'last-month';
            /*
             * GAP-223(a). `Carbon::now()->subMonth()` OVERFLOWS -- measured: 31 March 2026 minus one
             * month is 2026-03-03 -- so the `->format('Y')`/`->format('m')` pairs below named the
             * CURRENT month, and these three counts were this month's under a last-month heading.
             */
            $period = CalendarPeriod::lastMonth();
            $lastMonth = Carbon::parse($period['from']);
            $guest = Order::where('store_id', OperatorStoreSelection::reportStoreId())->where('is_guest', '=', 1)->whereYear('order_date', $lastMonth->format('Y'))->whereMonth('order_date', $lastMonth->format('m'))->get()->count();
            $customer = Order::where('store_id', OperatorStoreSelection::reportStoreId())->where('is_guest', '=', 0)->whereYear('order_date', $lastMonth->format('Y'))->whereMonth('order_date', $lastMonth->format('m'))->get()->count();

            $customer_total = Customer::where('store_id', OperatorStoreSelection::reportStoreId())->where('regiester_date', '!=', NULL)->whereYear('regiester_date', $lastMonth->format('Y'))->whereMonth('regiester_date', $lastMonth->format('m'))->get()->count();
            $totaluser = $guest + $customer;



            $user = Order::query();
            /*
             * THE WINDOW AND THE DAY COUNT IT HAS TO AGREE WITH, FROM ONE EXPRESSION.
             *
             * This read `strtotime("-1 month")` and took `date('Y-m-01'|'Y-m-t', ...)` of it, which on
             * an overflow day is the WHOLE CURRENT MONTH. The loop bound below was ALREADY correct
             * (`subMonthNoOverflow()`), so the two disagreed: the query returned 31 days of March
             * while the loop read keys 1..28, and ORDERS ON 29, 30 AND 31 WERE SILENTLY DROPPED FROM
             * THE CHART. Measured. That is the real cost here; the wrong label is only how a merchant
             * might notice.
             *
             * `$date = (int) date('j', strtotime($end))` IS DELETED, NOT CORRECTED. `$end` is an int
             * timestamp, so `strtotime($end)` is `false` -- measured; PHP coerces the int to a numeric
             * string, which is not a date -- and `date('j', false)` is '1'. The variable was 1 on
             * every day of the year. It is also never read in this branch: the only reads of `$date`
             * are in the seven-day branch, which assigns its own first. Dead AND broken.
             */
            $start = strtotime($period['from']);
            $end = strtotime($period['to']);

            $user->whereDate('order_date', '>=', date('Y-m-01', $start))->whereDate('order_date', '<=', date('Y-m-t', $end))->where('is_guest', '=', 0)->where('store_id', OperatorStoreSelection::reportStoreId());
            $user = $user->get();

            $register_customer = Customer::query();
            $register_customer->whereDate('regiester_date', '>=', date('Y-m-01', $start))->whereDate('regiester_date', '<=', date('Y-m-t', $end))->where('regiester_date', '!=', NULL)->where('store_id', OperatorStoreSelection::reportStoreId());
            $register_customer = $register_customer->get();

            $new_guest = Customer::query();
            $new_guest->whereDate('last_active', '>=', date('Y-m-01', $start))->whereDate('last_active', '<=', date('Y-m-t', $end))->where('regiester_date', '=', NULL)->where('store_id', OperatorStoreSelection::reportStoreId());
            $new_guest = $new_guest->get();

            $guests = Order::query();
            $guests->whereDate('order_date', '>=', date('Y-m-01', $start))->whereDate('order_date', '<=', date('Y-m-t', $end))->where('is_guest', '=', 1)->where('store_id', OperatorStoreSelection::reportStoreId());
            $guests = $guests->get();

            $userTotalArray = [];
            $guestTotalArray = [];
            $registerTotalArray = [];
            $newguestTotalArray = [];
            foreach ($user as $users) {
                $day = (int) date('j', strtotime((string) $users->order_date)); // Extract day of the month

                $userTotalArray[$day][] = $users->order_date;
            }

            foreach ($guests as $guestss) {
                $day = (int) date('j', strtotime((string) $guestss->order_date)); // Extract day of the month
                $guestTotalArray[$day][] = $guestss->order_date;
            }

            foreach ($register_customer as $register_c) {
                $day = (int) date('j', strtotime((string) $register_c->regiester_date)); // Extract day of the month
                $registerTotalArray[$day][] = $register_c->regiester_date;
            }
            foreach ($new_guest as $guest_new) {
                $day = (int) date('j', strtotime((string) $guest_new->last_active)); // Extract day of the month
                $newguestTotalArray[$day][] = $guest_new->last_active;
            }
            /*
             * ONE DEFINITION. This was `Carbon::now()->subMonthNoOverflow()->endOfMonth()` -- already
             * CORRECT, and that is precisely why the figures were wrong: it disagreed with the window
             * above on the 33 overflow days. Taking the count from the same `$period` REMOVES the
             * second expression instead of correcting it. MEASURED EQUIVALENT on all 1,827 days of
             * 2024-2028: 0 disagreements between the old expression and `$period['days']`, so the
             * 1,794 ordinary days are byte-identical.
             */
            $lastday = $period['days'];

            for ($i = 1; $i <= $lastday; $i++) {
                $userTotal[] = array_key_exists($i, $userTotalArray) ? count($userTotalArray[$i]) : 0;
                $guestTotal[] = array_key_exists($i, $guestTotalArray) ? count($guestTotalArray[$i]) : 0;
                $registerTotal[] = array_key_exists($i, $registerTotalArray) ? count($registerTotalArray[$i]) : 0;
                $newguestTotal[] = array_key_exists($i, $newguestTotalArray) ? count($newguestTotalArray[$i]) : 0;
            }

            $monthList = $month = $this->getLastMonthDatesFormatted();
        } elseif ($request->chart_data == 'this-month') {

            $guest = Order::where('store_id', OperatorStoreSelection::reportStoreId())->where('is_guest', '=', 1)->whereYear('order_date', date('Y'))->whereMonth('order_date', date('m'))->get()->count();
            $customer = Order::where('store_id', OperatorStoreSelection::reportStoreId())->where('is_guest', '=', 0)->whereYear('order_date', date('Y'))->whereMonth('order_date', date('m'))->get()->count();
            $customer_total = Customer::where('store_id', OperatorStoreSelection::reportStoreId())->where('regiester_date', '!=', NULL)->whereYear('regiester_date', date('Y'))->whereMonth('regiester_date', date('m'))->get()->count();
            $totaluser = $guest + $customer;


            $user = Order::query();
            $start = strtotime(date('Y-m-01'));
            $end = strtotime(date('Y-m-t'));
            $day = (int) date('j', strtotime($end));

            $user->whereDate('order_date', '>=', date('Y-m-01', $start))->whereDate('order_date', '<=', date('Y-m-t', $end))->where('is_guest', '=', 0)->where('store_id', OperatorStoreSelection::reportStoreId());
            $user = $user->get();


            $register_customer = Customer::query();
            $register_customer->whereDate('regiester_date', '>=', date('Y-m-01', $start))->whereDate('regiester_date', '<=', date('Y-m-t', $end))->where('regiester_date', '!=', NULL)->where('store_id', OperatorStoreSelection::reportStoreId());
            $register_customer = $register_customer->get();

            $new_guest = Customer::query();
            $new_guest->whereDate('last_active', '>=', date('Y-m-01', $start))->whereDate('last_active', '<=', date('Y-m-t', $end))->where('regiester_date', '=', NULL)->where('store_id', OperatorStoreSelection::reportStoreId());
            $new_guest = $new_guest->get();

            $guests = Order::query();
            $guests->whereDate('order_date', '>=', date('Y-m-01', $start))->whereDate('order_date', '<=', date('Y-m-t', $end))->where('is_guest', '=', 1)->where('store_id', OperatorStoreSelection::reportStoreId());
            $guests = $guests->get();

            $userTotalArray = [];
            $guestTotalArray = [];
            $customerTotalArray = [];
            $newguestTotalArray = [];
            foreach ($user as $users) {
                $day = (int) date('j', strtotime((string) $users->order_date));
                $userTotalArray[$day][] = $users->order_date;
            }
            foreach ($guests as $guestss) {
                $day = (int) date('j', strtotime((string) $guestss->order_date));
                $guestTotalArray[$day][] = $guestss->order_date;
            }
            foreach ($register_customer as $register_c) {
                $day = (int) date('j', strtotime((string) $register_c->regiester_date));
                $customerTotalArray[$day][] = $register_c->regiester_date;
            }
            foreach ($new_guest as $guest_new) {
                $day = (int) date('j', strtotime((string) $guest_new->last_active));
                $newguestTotalArray[$day][] = $guest_new->last_active;
            }
            $lastDayofMonth = Carbon::now()->endOfMonth()->toDateString();
            $lastday = date('j', strtotime($lastDayofMonth));

            for ($i = 1; $i <= $lastday; $i++) {
                $userTotal[] = array_key_exists($i, $userTotalArray) ? count($userTotalArray[$i]) : 0;
                $guestTotal[] = array_key_exists($i, $guestTotalArray) ? count($guestTotalArray[$i]) : 0;
                $registerTotal[] = array_key_exists($i, $customerTotalArray) ? count($customerTotalArray[$i]) : 0;
                $newguestTotal[] = array_key_exists($i, $newguestTotalArray) ? count($newguestTotalArray[$i]) : 0;
            }
            $monthList = $month = $this->getCurrentMonthDates();
        } elseif ($request->chart_data == 'seven-day') {
            $startDate = now()->subDays(6);
            $guest = Order::where('store_id', OperatorStoreSelection::reportStoreId())->where('is_guest', 1)->where('order_date', '>', $startDate)->get()->count();
            $customer = Order::where('store_id', OperatorStoreSelection::reportStoreId())->where('is_guest', '=', 0)->where('order_date', '>', $startDate)->get()->count();
            $customer_total = Customer::where('store_id', OperatorStoreSelection::reportStoreId())->where('regiester_date', '!=', NULL)->where('regiester_date', '>', $startDate)->get()->count();
            $totaluser = $guest + $customer;


            $userTotal = [];
            $guestTotal = [];
            $monthList = [];
            $newguestTotal = [];
            $previous_week = strtotime("-1 week +1 day");

            for ($i = 0; $i <= 7 - 1; $i++) {
                $date = date('Y-m-d', $previous_week);
                $previous_week = strtotime(date('Y-m-d', $previous_week) . " +1 day");
                $monthList[] = __(date('d-M', strtotime($date)));
                $userTotal[] = Order::whereDate('order_date', $date)->where('is_guest', '=', 0)->where('store_id', OperatorStoreSelection::reportStoreId())->count();
                $guestTotal[] = Order::whereDate('order_date', $date)->where('is_guest', '=', 1)->where('store_id', OperatorStoreSelection::reportStoreId())->count();
                $registerTotal[] = Customer::whereDate('regiester_date', $date)->where('regiester_date', '!=', NULL)->where('store_id', OperatorStoreSelection::reportStoreId())->count();
                $newguestTotal[] = Customer::whereDate('last_active', $date)->where('regiester_date', '=', NULL)->where('store_id', OperatorStoreSelection::reportStoreId())->count();
            }
        } elseif ($request->chart_data == 'year') {

            $guest = Order::where('store_id', OperatorStoreSelection::reportStoreId())->where('is_guest', '=', 1)->whereYear('order_date', date('Y'))->get()->count();
            $customer = Order::where('store_id', OperatorStoreSelection::reportStoreId())->where('is_guest', '=', 0)->whereYear('order_date', date('Y'))->get()->count();
            $customer_total = Customer::where('store_id', OperatorStoreSelection::reportStoreId())->where('regiester_date', '!=', NULL)->whereYear('regiester_date', date('Y'))->get()->count();
            $totaluser = $guest + $customer;

            $user = Order::query();
            $start = strtotime(date('Y-01'));
            $end = strtotime(date('Y-12'));
            $user->whereDate('order_date', '>=', date('Y-m-01', $start))->whereDate('order_date', '<=', date('Y-m-t', $end))->where('is_guest', '=', 0)->where('store_id', OperatorStoreSelection::reportStoreId());
            $user = $user->get();

            $guests = Order::query();
            $guests->whereDate('order_date', '>=', date('Y-m-01', $start))->whereDate('order_date', '<=', date('Y-m-t', $end))->where('is_guest', '=', 1)->where('store_id', OperatorStoreSelection::reportStoreId());
            $guests = $guests->get();

            $register_customer = Customer::query();
            $register_customer->whereDate('regiester_date', '>=', date('Y-m-01', $start))->whereDate('regiester_date', '<=', date('Y-m-t', $end))->where('regiester_date', '!=', NULL)->where('store_id', OperatorStoreSelection::reportStoreId());
            $register_customer = $register_customer->get();

            $new_guest = Customer::query();
            $new_guest->whereDate('last_active', '>=', date('Y-m-01', $start))->whereDate('last_active', '<=', date('Y-m-t', $end))->where('regiester_date', '=', NULL)->where('store_id', OperatorStoreSelection::reportStoreId());
            $new_guest = $new_guest->get();


            $userTotalArray = [];
            $guestTotalArray = [];
            $registerTotalArray = [];
            $newguestTotalArray = [];
            foreach ($user as $user) {
                $userTotalArray[self::monthOf($user->order_date)][] = $user->order_date;
            }

            foreach ($guests as $guests) {
                $guestTotalArray[self::monthOf($guests->order_date)][] = $guests->order_date;
            }
            foreach ($register_customer as $register_c) {
                $registerTotalArray[self::monthOf($register_c->regiester_date)][] = $register_c->regiester_date;
            }
            foreach ($new_guest as $guest_new) {
                $newguestTotalArray[self::monthOf($guest_new->last_active)][] = $guest_new->last_active;
            }
            for ($i = 1; $i <= 12; $i++) {
                $userTotal[] = array_key_exists($i, $userTotalArray) ? count($userTotalArray[$i]) : 0;
                $guestTotal[] = array_key_exists($i, $guestTotalArray) ? count($guestTotalArray[$i]) : 0;
                $registerTotal[] = array_key_exists($i, $registerTotalArray) ? count($registerTotalArray[$i]) : 0;
                $newguestTotal[] = array_key_exists($i, $newguestTotalArray) ? count($newguestTotalArray[$i]) : 0;
            }
            $monthList = $month = $this->yearMonth();
        } else {
            /*
             * GAP-1431. ONE CALL FOR THE BOUNDS AND THE LABEL. This arm used to be a bare
             * `date('Y-m-d', strtotime($request->Date))` pair, which carried three defects:
             * `strtotime(array)` is a PHP 8 TypeError (HTTP 500 on all five routes that read
             * `Date`), a range of more than two parts assigned variable names the query below
             * does not read (HTTP 500 on three of the five -- the 3-versus-2 split is what
             * proved the cause), and an absent or unparseable value gave `date('Y-m-d', false)`,
             * a window on 1 January 1970, under a card labelled "Today". All three measured
             * 2026-12-17 against the live routes. `CalendarPeriod::pickedDays()` carries the
             * full account and is the same expression `chartPeriodLabels()` names the window
             * with, so the two cannot disagree again.
             */
            $pickedWindow = CalendarPeriod::pickedDays($request->input('Date'));
            $form_date = $pickedWindow['from'];
            $to_date = $pickedWindow['to'];
            $guest = Order::whereDate('order_date', '>=', $form_date)->whereDate('order_date', '<=', $to_date)->where('is_guest', '=', 1)->where('store_id', OperatorStoreSelection::reportStoreId())->count();
            $customer = Order::whereDate('order_date', '>=', $form_date)->whereDate('order_date', '<=', $to_date)->where('is_guest', '=', 0)->where('store_id', OperatorStoreSelection::reportStoreId())->count();

            $customer_total = Customer::whereDate('regiester_date', '>=', $form_date)->whereDate('regiester_date', '<=', $to_date)->where('regiester_date', '!=', NULL)->where('store_id', OperatorStoreSelection::reportStoreId())->count();

            $totaluser = $guest + $customer;

            $user = Order::query();
            $user->whereDate('order_date', '>=', $form_date)
                ->whereDate('order_date', '<=', $to_date)->where('is_guest', '=', 0)->where('store_id', OperatorStoreSelection::reportStoreId());
            $user = $user->get();

            $guests = Order::query();
            $guests->whereDate('order_date', '>=', $form_date)
                ->whereDate('order_date', '<=', $to_date)->where('store_id', OperatorStoreSelection::reportStoreId())->where('is_guest', '=', 1);
            $guests = $guests->get();

            $register_customer = Customer::query();
            $register_customer->whereDate('regiester_date', '>=', $form_date)
                ->whereDate('regiester_date', '<=', $to_date)->where('store_id', OperatorStoreSelection::reportStoreId())->where('regiester_date', '!=', NULL);
            $register_customer = $register_customer->get();

            $new_guest = Customer::query();
            $new_guest->whereDate('last_active', '>=', $form_date)
                ->whereDate('last_active', '<=', $to_date)->where('store_id', OperatorStoreSelection::reportStoreId())->where('regiester_date', '=', NULL);
            $new_guest = $new_guest->get();

            $userTotalArray = [];
            $guestTotalArray = [];
            $registerTotalArray = [];
            $newguestTotalArray = [];
            $data = [];
            $data_month = [];
            $guestTotal = [];
            $userTotal = [];
            $monthLists = Order::query();
            $monthLists = Order::whereDate('order_date', '>=', $form_date)
                ->whereDate('order_date', '<=', $to_date)->where('store_id', OperatorStoreSelection::reportStoreId());
            $monthLists = $monthLists->get();

            foreach ($monthLists as $monthLists_date) {
                $data[] = date('y-n-j', strtotime($monthLists_date->order_date));
                $data_month[] = date('Y-m-d', strtotime($monthLists_date->order_date));
            }

            $List = array_values(array_unique($data));
            $monthList_data = $List;
            $List_month = array_values(array_unique($data_month));
            $monthList = $List_month;
            foreach ($user as $users) {
                $day = date('y-n-j', strtotime((string) $users->order_date));
                $userTotalArray[$day][] = date('y-n-j', strtotime($users->order_date));
            }
            foreach ($register_customer as $register_c) {
                $day = date('y-n-j', strtotime((string) $register_c->regiester_date));
                $registerTotalArray[$day][] = date('y-n-j', strtotime($register_c->regiester_date));
            }

            foreach ($new_guest as $guest_new) {
                $day = date('y-n-j', strtotime((string) $guest_new->last_active));
                $newguestTotalArray[$day][] = date('y-n-j', strtotime($guest_new->last_active));
            }
            foreach ($guests as $g) {
                $day = date('y-n-j', strtotime((string) $g->order_date));
                $guestTotalArray[$day][] = date('y-n-j', strtotime($g->order_date));
            }
            foreach ($monthList_data as $month) {
                $userTotal[] = array_key_exists($month, $userTotalArray) ? count($userTotalArray[$month]) : 0;
                $guestTotal[] = array_key_exists($month, $guestTotalArray) ? count($guestTotalArray[$month]) : 0;
                $registerTotal[] = array_key_exists($month, $registerTotalArray) ? count($registerTotalArray[$month]) : 0;
                $newguestTotal[] = array_key_exists($month, $newguestTotalArray) ? count($newguestTotalArray[$month]) : 0;
            }
        }

        /* ANA-007(g). THE ROWS THE `New customer sign-ups` TILE LEAVES OUT, COUNTED.
           =========================================================================================

           That tile is `$customer_total`, built in every arm as
           `Customer::where('regiester_date', '!=', NULL)` -- which Laravel compiles to
           `whereNotNull` -- so a customer whose nullable `regiester_date` is NULL is dropped from
           the figure, silently. This is the count of exactly those, for exactly this window.

           ONE EXPRESSION, HERE, FOR THE SAME REASON THE PERIOD LABEL IS: five per-branch
           assignments are five places for the count and the window to drift apart, which is the
           defect GAP-223(a) already found in this method (a window and a loop bound disagreeing by
           three days and silently dropping orders).

           IT IS THE COLLECTION AND NOT THE CHART'S SERIES, and that distinction is load-bearing.
           `array_sum($newguestTotal)` is the free-looking answer and is WRONG in the custom-range
           arm, whose buckets come from ORDER dates (`array_unique($data)` over a query on `orders`)
           and whose series loop therefore never reads the key of an undated customer last active on
           a day with no order. Four arms fetch `$new_guest` as a collection over their own window,
           so counting it adds no query and no second window expression. `seven-day` is the one arm
           that builds no collection; its loop visits all seven days unconditionally, so summing its
           series is exact there. */
        $undatedCustomerTotal = isset($new_guest)
            ? $new_guest->count()
            : array_sum($newguestTotal ?? []);

        /* PRD-001. A figure with no period is the commonest way a report misleads: the same
           card reads "412 orders" for the year and for last week, and nothing on it says which.
           The window is decided by exactly the input this method already dispatched on, so it is
           named once here rather than in five branches — a per-branch label would be five places
           for the label and the data to drift apart.

           The column header travels with it for the same reason: the year view's buckets are
           MONTHS and every other view's are DAYS, and a table that says "Day" over twelve month
           names is wrong in a way no one notices until they read it aloud. */
        [$periodLabel, $columnLabel] = $this->chartPeriodLabels($request);

        $html = '';
        $html = view('reports.chart_data', compact(
            'customer', 'guest', 'totaluser', 'customer_total',
            'periodLabel', 'columnLabel', 'monthList', 'undatedCustomerTotal'
        ) + [
            'userTotal' => $userTotal ?? [],
            'guestTotal' => $guestTotal ?? [],
            'registerTotal' => $registerTotal ?? [],
            'newguestTotal' => $newguestTotal ?? [],
        ])->render();

        $return['html'] = $html;
        $return['guestTotal'] = $guestTotal ?? [];
        $return['userTotal'] = $userTotal ?? [];
        $return['registerTotal'] = $registerTotal ?? [];
        $return['monthList'] = $monthList;
        $return['customer'] = $customer;
        $return['guest'] = $guest;
        $return['newguestTotal'] = $newguestTotal ?? [];

        /* `P05-15`(a). THE COUNT THE EXPORT'S DISCLOSURE NEEDS, carried rather than recomputed.
           `ReportController::export()` composes the file's cell from
           `ReportFigureNote::customerRowHint()`, whose undated-customers line is conditional on
           this number -- exactly as `chart_data.blade.php`'s fourth tile is. Recomputing it there
           would be a second expression for one figure over a window the export no longer has, which
           is the divergence routing both through one method exists to prevent. */
        $return['undatedCustomerTotal'] = $undatedCustomerTotal;

        Session::put('return', $return);


        return response()->json($return);
    }

    /**
     * THE CALENDAR MONTH OF A DATE VALUE, 1-12, read in PHP instead of by `MONTH()` in SQL.
     *
     * `reports_chart`, `order_reports_chart` and `order_reports_chart_data` projected
     * `MONTH(order_date) as month` (and `DATE(order_date) as DATE`, and a `YEAR()` nothing ever
     * read) alongside `orders.*` in a `selectRaw`, and bucketed on the alias. SQLite implements
     * none of those functions, so all three answered HTTP 500 under the suite and `GAP-221`'s own
     * disposition called removing that dependency *"the change that removes the blindness
     * permanently"*. This is that change: the month comes from the value the row already carries.
     *
     * IT IS EXACTLY WHAT `MONTH()` RETURNED, and the equality is the thing to keep in mind rather
     * than the tidiness. MySQL's `MONTH()` yields 1-12 with no leading zero and PDO hands it back as
     * a STRING, which PHP then coerces when it is used as an array key -- so `(int) date('n', ...)`
     * is the same key, and `array_key_exists($i, ...)` with an integer `$i` still matches.
     * `verify-report-chart-dialect-equivalence-on-mysql.php` proves it as figures rather than as
     * reasoning: 18 (handler, arm) pairs, identical on MariaDB before and after this change, and
     * identical between MariaDB and SQLite after it.
     *
     * `(string)` FIRST, because `order_date` can be null and `strtotime(null)` is deprecated in
     * PHP 8.1+. `(string) null` is `''` and `strtotime('')` is `false`.
     *
     * **AND `false` IS WHY THIS METHOD HAS A GUARD.** An earlier form of this paragraph claimed the
     * two paths agreed for a null "without moving a row between buckets", and that was wrong:
     * `(int) false` is `0` and `date('n', 0)` is `'1'`, so a null would have been counted as
     * JANUARY, where `MONTH(NULL)` is NULL and NULL as an array key is `''` -- a key the `1..12`
     * loop never reads. The SQL path dropped such a row. The guard below returns `0`, which that
     * loop does not read either, so the equivalence the paragraph above claims is now one the code
     * actually has. Found by the independent review of this slice (`F1`); the claim was corrected
     * by changing the code rather than only the sentence.
     */
    private static function monthOf(mixed $value): int
    {
        /*
         * AN UNREADABLE VALUE RETURNS 0, AND 0 IS AS UNREAD AS `''` WAS. Found by the independent
         * review of this slice, as `F1`, against the paragraph above that this guard now makes
         * true. `strtotime('')` is `false`, `(int) false` is `0`, and `date('n', 0)` is `'1'` --
         * so without this line a null `order_date` landed in **January** while the SQL path put it
         * in key `''`, which the `1..12` loop never read. The old path DROPPED such a row; the new
         * one would have counted it as January.
         *
         * LATENT, AND THAT IS NOT A REASON TO LEAVE IT. Every arm filters with
         * `whereDate('order_date', '>=', ...)`, which excludes both NULL and `0000-00-00`, so no
         * shipped arm can reach this today. But `orders.order_date` ACCEPTS `0000-00-00` on the
         * production connection -- this slice's own MariaDB script measured that -- and the only
         * thing between such a row and a January bucket is a predicate in four other places. A
         * month function that invents January for a row with no date is wrong whether or not a
         * caller currently reaches it.
         */
        if (($time = strtotime((string) $value)) === false) {
            return 0;
        }

        return (int) date('n', $time);
    }

    /**
     * The period a `reports_chart` answer covers, and what its buckets are called.
     *
     * Returns [period, column]. Both are already translated, because they go straight into a
     * heading and a table header. The caller dispatches on the same `chart_data` value, so this
     * cannot name a window the data does not cover — which is the whole point of deriving it
     * once instead of writing a literal into each branch.
     *
     * The default branch is a single date or a ` to ` range from the date picker, so it names the
     * actual dates rather than something vague: "12 Mar 2026" or "1 Mar 2026 – 31 Mar 2026".
     *
     * (This docblock was ORPHANED by `monthOf()` being inserted between it and this method, so for
     * one commit `monthOf` appeared to carry two docblocks and this method none. Found by the
     * independent review of that slice, as `F3`.)
     */
    private function chartPeriodLabels(Request $request): array
    {
        switch ($request->chart_data) {
            case 'last-month':
                // GAP-223(a): this label was ALREADY right -- it used `'first day of last month'`
                // while every window used `'-1 month'`. It now reads the same derivation as the
                // bounds, so the card cannot name a month its figures do not cover.
                return [__('Last month') . ' (' . CalendarPeriod::lastMonthLabel() . ')', __('Day')];
            case 'this-month':
                return [__('This month') . ' (' . date('F Y') . ')', __('Day')];
            case 'seven-day':
                return [__('Last 7 days'), __('Day')];
            case 'year':
                return [__('This year') . ' (' . date('Y') . ')', __('Month')];
        }

        /*
         * F2 (independent review), THE SECOND HALF. The date-range ARM was guarded first and the
         * route still answered 500 to `Date[]=x` -- a test proved it -- because this helper is
         * reached by every report chart handler and did the same bare cast. `(string) $array` is
         * a PHP 8 warning, which `HandleExceptions` promotes to an `ErrorException`.
         *
         * `input()` with a string check, and an array now takes the SAME path as an absent
         * `Date`: the "Today" label. That is the honest degradation -- a caller who sent no
         * parseable date gets the default window's label, which is what the arm computes too --
         * and it is behaviour-preserving for every caller that sends a string, which is every
         * legitimate one. Shared by six handlers, so all six stop answering 500 to this.
         */
        /*
         * GAP-1431, THE OTHER HALF. Guarding this helper alone was not enough and the comment
         * above says why it looked like it was: the five handlers' own data arms still parsed
         * `Date` themselves, so the ROUTE kept answering 500 while this function was correct.
         * Worse, fixing only the arms would have INVERTED the disagreement -- `strtotime('rubbish')`
         * is also `false`, so a label computed separately would have read "01 Jan 1970" over
         * today's figures. Both now come from one call.
         */
        return [
            CalendarPeriod::pickedDaysLabel(
                CalendarPeriod::pickedDays($request->input('Date')),
                __('Today')
            ),
            __('Day'),
        ];
    }

    /**
     * The window a `reports_chart` answer actually QUERIES, for a figure that is not accumulated in
     * the handler's own loop. ANA-005 / owner decisions D1 and D2.
     *
     * THIS MIRRORS THE HANDLER'S SQL, NOT `chartPeriodLabels`'s PROSE, and where the two disagree the
     * SQL wins -- because the point of the figure this feeds is to stand beside the six demand tiles
     * and cover the same orders. A figure over a different span under the same heading is the
     * wrong-number-that-looks-right, and it is worse than no figure.
     *
     * The branches are the same four presets plus the date picker, read off the queries themselves:
     * `last-month` and `this-month` are whole calendar months, `seven-day` is the seven days ENDING
     * TODAY (`-1 week +1 day`, then six more), `year` is 1 January to 31 December of this year, and
     * the default is the picker's single date or its ` to ` range.
     *
     * TWO DEGENERATE INPUTS, both of which must not become an exception:
     *
     *   * an unparseable or absent `Date`. THIS BULLET RECORDED THE DEFECT AND CHOSE TO MIRROR IT,
     *     AND GAP-1431 CORRECTED IT AT SOURCE, SO THE MIRROR FOLLOWED. It read: `strtotime('')` is
     *     `false` and `date('Y-m-d', false)` is `1970-01-01`, so the handler queries a single day
     *     in 1970 while its label says "Today" -- *"a real inconsistency"*, mirrored rather than
     *     corrected so that the ledger figure would REFUSE the 1970 window with its reason instead
     *     of printing a zero. That was the right call while the handler kept the defect, and it is
     *     the wrong one now: the handlers resolve through `CalendarPeriod::pickedDays()`, which
     *     answers the day the label names, so there is no 1970 window left to surface and refusing
     *     one would withhold a tile beside a chart that is showing the figures happily.
     *
     *     **THE RULE AT THE TOP OF THIS DOCBLOCK IS WHAT DECIDED IT** -- *"this mirrors the
     *     handler's SQL"* -- so when the SQL was corrected the mirror had to move with it or
     *     become the disagreement it exists to avoid. The mitigation this bullet relied on still
     *     holds and is still worth knowing: the shipped period bar defaults to
     *     `selected => 'year'` with a date field defaulting to `date('Y-m-d')`
     *     (`components/ss/report-filter.blade.php`), so a preset always wins and the field is
     *     never empty -- which is why the defect was route-reachable rather than user-reachable.
     *   * a range the picker sends backwards. `MetricWindow` throws when `from` is after `to`, so
     *     this returns null and the caller omits the tile. Swapping the bounds would invent a window
     *     the six tiles beside it are not answering.
     */
    /**
     * @param  ?int  $now  a reference timestamp for the relative presets. GAP-223(a): the overflow
     *                     shows up on 33 days in five years, `Carbon::setTestNow()` does not move
     *                     `date()`/`strtotime()`, and this container has no `faketime` -- so without
     *                     an injectable clock no test could reach an overflow day at all. Production
     *                     passes nothing.
     */
    private function chartPeriodWindow(Request $request, ?int $now = null): ?MetricWindow
    {
        switch ($request->chart_data) {
            case 'last-month':
                // GAP-223(a). This mirrored the handler's `strtotime('-1 month')` faithfully, overflow
                // included -- mirroring was the point of it. Both now read one corrected derivation.
                $period = CalendarPeriod::lastMonth($now);

                return MetricWindow::between(
                    Carbon::parse($period['from']),
                    Carbon::parse($period['to']),
                );
            case 'this-month':
                return MetricWindow::between(Carbon::parse(date('Y-m-01')), Carbon::parse(date('Y-m-t')));
            case 'seven-day':
                return MetricWindow::between(
                    Carbon::parse(date('Y-m-d', strtotime('-1 week +1 day'))),
                    Carbon::parse(date('Y-m-d')),
                );
            case 'year':
                /* The handler's own bounds, verbatim: `date('Y-01')` parses as 1 January and
                   `date('Y-12')` as 1 December, so `Y-m-t` on the second is 31 December. */
                return MetricWindow::between(
                    Carbon::parse(date('Y-m-01', strtotime(date('Y-01')))),
                    Carbon::parse(date('Y-m-t', strtotime(date('Y-12')))),
                );
        }

        /*
         * GAP-1431. `(string) $request->Date` WAS THE SPELLING THAT ESCAPED THE CENSUS: the sweep
         * that rewired the five data arms searched for `strtotime($request->Date)` and this site
         * casts first, so it matched nothing and kept both defects -- "Array to string conversion"
         * on `?Date[]=x` (measured: HTTP 500 on the two routes that reach this helper) and
         * `count($parts) > 1` reading `$parts[1]` out of a three-part range, i.e. honouring a
         * window the caller never asked for. One derivation now, for the bounds, the label and
         * this mirror alike.
         */
        $picked = CalendarPeriod::pickedDays($request->input('Date'), $now);
        $from = $picked['from'];
        $to = $picked['to'];

        /* UNCHANGED: a backwards range still yields no tile rather than a swapped window -- see
           the second degenerate input above. `pickedDays()` preserves the order it was given
           precisely so this decision stays here, where its reason is written down. */
        if ($from > $to) {
            return null;
        }

        return MetricWindow::between(Carbon::parse($from), Carbon::parse($to));
    }

    /**
     * `Payments received` for the sales report, over the window the report is answering.
     *
     * The fourth of D2's four figures to reach a merchant screen, and the one the labelling proposal
     * recorded as decided-but-unbuilt: `Order value` is already on this card, `Available to withdraw`
     * and `Estimated gross profit` are on `/finance`. It reads through the SAME assembler as those two
     * (`FinanceLedgerFigures`), so there is one definition of the figure, one set of caveats and one
     * rule about the period the ledger can vouch for -- rather than a second copy that drifts.
     *
     * NULL MEANS NO TILE, and the four ways to get there are all "the question cannot be asked":
     * no current store, a PLATFORM OPERATOR who has chosen no store, a window the report itself
     * cannot express, or a reversed range. A null is NOT the figure being unavailable -- that case
     * is a tile with a stated reason, which is the assembler's job and not this method's.
     *
     * THE TENANT IS THE AUTHENTICATED PRINCIPAL'S (`getCurrentStore()`), the same predicate the six
     * tiles beside it use, and it is never read from request input.
     *
     * THE OPERATOR LIMB EXISTS BECAUSE `getCurrentStore()` DOES NOT FAIL CLOSED FOR THEM. For a
     * `super admin` it returns the hard-coded literal 1 (`helper.php:873`), and store 1 is an
     * ordinary merchant's tenant -- owner decision 7's own words, at
     * `StoreFinanceController:833`, are that "store 1 belongs to a merchant who did not ask for
     * it." `/finance` already refuses this exact principal before it reaches the same assembler
     * (`operatorHasChosenNoStore()`, used at eight call sites there), so without this limb ONE
     * assembler would be refused on one surface and render store 1's collected cash on another.
     * Found by the authorization review of this slice, not by a test: the six demand tiles beside
     * this one have disclosed store 1's ORDER VALUE to the same principal for as long as they have
     * existed, so no test encoded the boundary and the MySQL harness drives a type-`admin` owner.
     * That pre-existing disclosure is recorded as `GAP-223` rather than changed here -- narrowing
     * six live figures is not this slice's business, and this limb only declines to widen it to
     * collected cash.
     *
     * IT RETURNS NULL RATHER THAN REFUSING, deliberately. An absent tile is not an authorization
     * refusal: `ReportAuthorizationTest` defines refusal as a 403 or a redirect carrying an error,
     * and answering one here would change what the whole screen does for the operator.
     *
     * `UserPolicy::isOperator()` is the canonical spelling and is reused rather than re-written --
     * it rtrims SPACE only, matching MySQL's PAD SPACE collation, which a hand-rolled
     * `strtolower(trim(...))` gets wrong for a tab or a leading space.
     *
     * @return array{value: ?string, period: string, hint: string, caveats: list<string>, authoritative: bool}|null
     */
    private function salesCollectionTile(Request $request, string $periodLabel): ?array
    {
        /*
         * ONE DEFINITION OF "the operator has chosen no store". This limb was spelled inline here by
         * ANA-005 -- `isOperator($caller) && empty($caller->current_store)` -- and GAP-223(b) gave the
         * same predicate a name. Two spellings of one rule is how an operator limb drifts out of
         * agreement with the helper it guards, so this now calls the shared one.
         */
        if (OperatorStoreSelection::unchosen()) {
            return null;
        }

        $storeId = OperatorStoreSelection::reportStoreId();

        if ($storeId <= 0) {
            return null;
        }

        $window = $this->chartPeriodWindow($request);

        if ($window === null) {
            return null;
        }

        $currencyCode = (string) (Setting::where('store_id', $storeId)
            ->where('name', 'defult_currancy')
            ->value('value') ?? 'USD');

        /*
         * `->toArray()` BECAUSE THIS METHOD'S DECLARED RETURN IS AN ARRAY, and GAP-152 made the
         * tile a `CaveatedFigure`. Flattening here loses nothing: the carrier's `hint` is DERIVED
         * from its caveats before this line runs, so the sentence `ReportFigureNote::salesRowHint()`
         * carries into the two sales exports is the same one the screen shows.
         */
        return FinanceLedgerFigures::forStore($storeId, $currencyCode, $window, $periodLabel)['payments']->toArray();
    }

    public function getCurrentMonthDates()
    {
        $currentYear = date('Y');
        $currentMonth = date('m');
        $daysInMonth = date('t', mktime(0, 0, 0, $currentMonth, 1, $currentYear));

        $dates = [];

        for ($day = 1; $day <= $daysInMonth; $day++) {
            $formattedDate = date('d-M', mktime(0, 0, 0, $currentMonth, $day, $currentYear));
            $dates[] = $formattedDate;
        }

        return $dates;
    }

    /**
     * THE X-AXIS LABELS FOR EVERY LAST-MONTH CHART -- six call sites, and it overflowed too.
     *
     * GAP-223(a). `Carbon::now()->subMonth()` on 31 March 2026 is 2026-03-03 with a `daysInMonth` of
     * 31 (both measured), so this emitted THIRTY-ONE labels beginning "03-Mar" under a card headed
     * "Last month (February 2026)". The labels were not merely miscounted; they named the wrong days.
     *
     * `$lastMonth->setDay($day)` ALSO MUTATED THE INSTANCE IN PLACE each iteration. MEASURED to be
     * BEHAVIOURALLY HARMLESS -- `setDay()` sets an absolute day, so the in-place and copied forms
     * produce identical labels in every month tried, and a mutation removing the `copy()` below
     * SURVIVES because there is nothing for a test to see. It is kept as hygiene, not as a fix: the
     * next reader should not have to re-derive that the loop variable survives its own loop.
     * `$lastMonthYear` and `$lastMonthMonth` were assigned and never read; those two are gone.
     */
    public function getLastMonthDatesFormatted(?int $now = null)
    {
        $period = CalendarPeriod::lastMonth($now);
        $firstDay = Carbon::parse($period['from']);

        $dates = [];

        for ($day = 1; $day <= $period['days']; $day++) {
            // `copy()` is hygiene, not correctness -- see the note above; `setDay()` is absolute.
            $dates[] = $firstDay->copy()->setDay($day)->format('d-M');
        }

        return $dates;
    }
    public function yearMonth()
    {
        $month[] = __('January');
        $month[] = __('February');
        $month[] = __('March');
        $month[] = __('April');
        $month[] = __('May');
        $month[] = __('June');
        $month[] = __('July');
        $month[] = __('August');
        $month[] = __('September');
        $month[] = __('October');
        $month[] = __('November');
        $month[] = __('December');
        return $month;
    }

    /*
     * EVERY KEY DEFAULTS TO AN EMPTY ARRAY, and that is the whole repair here. This method read
     * `Session::get(...)` and indexed it immediately, so on a session that had never fetched a
     * chart -- the ordinary state of a bookmarked or deep-linked report -- `null['monthList']`
     * raised E_WARNING, HandleExceptions turned it into an ErrorException, and a merchant admin
     * route answered HTTP 500. No merchant admin route should.
     *
     * AN ARRAY, not the `''` that category_order_export used to return: the six views now test
     * these series with `Array.isArray`, which is false for a string. And NOT a 403 and NOT a
     * redirect carrying session('error') -- ReportAuthorizationTest defines refusal as exactly
     * those two shapes and asserts these six exports are not refused for the owner or the
     * operator, so a guard of that shape would flip 12 assertions. The status stays 200, the key
     * set is unchanged, and the client decides what an empty period means.
     */
    public function export(Request $request)
    {
        $requests_data = Session::get('return') ?? [];
        $return['monthList'] = $requests_data['monthList'] ?? [];
        $return['userTotal'] = $requests_data['userTotal'] ?? [];
        $return['registerTotal'] = $requests_data['registerTotal'] ?? [];
        $return['guest'] = $requests_data['guestTotal'] ?? [];
        $return['newguestTotal'] = $requests_data['newguestTotal'] ?? [];

        /*
         * `P05-15`(a) / `D-N38`, DECIDED 2026-12-06 AS (a). THE SIXTH AND LAST EXPORT TO CARRY ITS
         * SCREEN'S SENTENCES.
         *
         * This file was called "correctly caveat-free" because every column is a COUNT, and that
         * was true only if a caveat must be about money -- which nothing rules. Its screen prints
         * three qualifying sentences (what `Orders` counts, what the guest/registered split really
         * splits on, and what the sign-ups figure leaves out) and the file carried none of them.
         *
         * ONE METHOD, THE SAME ONE THE SCREEN'S `:hint` CALLS, so the file and the screen cannot
         * state different sentences; `ReportExportsCarryTheScreensCaveatTest` asserts set equality
         * between them in both directions. The undated count comes out of the session the chart
         * handler wrote, so the conditional fourth sentence appears in the file exactly when it
         * appears on the screen.
         *
         * A SESSION WRITTEN BEFORE THIS CHANGE carries no `undatedCustomerTotal`, and the default
         * is the honest reading: the sentence is omitted rather than asserted of an invented zero.
         */
        $return['figureNote'] = ReportFigureNote::customerRowHint(
            (int) ($requests_data['undatedCustomerTotal'] ?? 0)
        );

        return response()->json($return);
    }

    /**
     * ANA-001 -- FINANCE IN THE REPORTS CENTRE.
     *
     * The traceability row's measurement: "FINANCE is not in the centre. The Reports group has no
     * finance screen and no finance permission, and ReportController's 3,835 lines contain 0
     * occurrences of payment_status, refund, cost_price, profit or margin." That is a
     * DISCOVERABILITY gap, and this closes it without becoming a second finance engine.
     *
     * NOTHING IS COMPUTED HERE. Every figure comes from the assemblers `/finance` already uses --
     * `FinanceLedgerFigures` for `Payments received` and `Estimated gross profit`, and
     * `WalletEntitlementFigure` for `Available to withdraw` -- so the centre and the finance screen
     * cannot disagree, and the four labels stay exactly as owner decision D2 approved them. That is
     * also why this method still contains no `payment_status` or `cost_price`: the row counted those
     * strings as evidence the figures were absent, and the right fix is to reach the metric layer,
     * not to spell SQL here a second time.
     *
     * THE PERMISSION IS `View Finance Dashboard`, NOT `Manage Reports`. See the note on
     * `ReportPermission::FINANCE`: these figures are already visible at `/finance` behind the finance
     * permission, and putting them in the centre behind a reports permission would widen the audience
     * rather than move the screen.
     *
     * NO PERIOD PICKER, DELIBERATELY. `FinanceLedgerFigures` reads the window `LedgerCoverage` can
     * vouch for and states its start; `store_order_financials` has no backfill, so an earlier window
     * would read zero for months that merely have no record and a merchant would read that as a
     * business that stopped. Adding a picker here would need D1's clamp-and-refuse semantics wired to
     * a second surface, which is its own slice.
     */
    public function financeReport(Request $request)
    {
        /*
         * GAP-223(b): an operator who has selected no store reads NO store here either. The figures
         * below are tenant money, and the one thing this screen must never do is default to store 1.
         */
        if (OperatorStoreSelection::unchosen()) {
            OperatorStoreSelection::logRefusal('financeReport');

            return redirect()->route('dashboard')->with('error', __('No store is selected.'));
        }

        $storeId = OperatorStoreSelection::reportStoreId();

        if ($storeId <= 0) {
            return redirect()->route('dashboard')->with('error', __('No store is selected.'));
        }

        $currencyCode = \App\Models\Setting::where('store_id', $storeId)
            ->where('name', 'defult_currancy')
            ->value('value') ?? 'USD';

        /*
         * ANA-002 / GAP-221. THE PERIOD IS OPT-IN, as on the two report screens before this one:
         * `AnalyticsPeriod::fromRequest([])` falls through to `last_30_days`, so resolving one
         * unconditionally would narrow every existing reader's figure without being asked.
         */
        $period = \App\Support\Analytics\ReportSavedPeriod::periodFor(
            \App\Support\Analytics\ReportSavedPeriod::FINANCE, $request
        );

        return view('reports.finance_report', [
            /*
             * THE WINDOW GOES TO THE ASSEMBLER, WHICH ALREADY KNEW HOW TO TAKE ONE. D1 Option A
             * gave `FinanceLedgerFigures::forStore()` a `?MetricWindow` and a label: it clamps the
             * request to the ledger's VERIFIED coverage and refuses, in words, a period that ends
             * before the records begin. This handler simply never passed one. Nothing about the
             * clamp is re-implemented here, and it must not be: a second copy of that rule is how
             * two screens start disagreeing about the same money.
             */
            'ledgerFigures' => FinanceLedgerFigures::forStore(
                $storeId,
                (string) $currencyCode,
                $period?->window(),
                $period?->label(),
            ),
            /*
             * AND THE WALLET TILE IS DELIBERATELY NOT WINDOWED. `Available to withdraw` is a
             * BALANCE -- a position at an instant, whose own period reads "right now" and whose
             * assembler takes no window at all. A date range over it would not narrow a number, it
             * would invent one. This is the same argument GAP-221 uses to exclude the stock
             * reports from this workstream, and `FinanceReportPeriodTest` pins it so that a later
             * "consistency" change cannot quietly wire it up.
             */
            'walletFigure' => \App\Support\Metrics\WalletEntitlementFigure::forStore($storeId, (string) $currencyCode),
            'periodOptions' => \App\Support\Analytics\AnalyticsPeriod::options(),
            'periodKey' => $period === null ? '' : $period->key(),
            'periodFrom' => $period === null ? '' : $period->from()->toDateString(),
            'periodTo' => $period === null ? '' : $period->to()->toDateString(),
            'periodToday' => \Carbon\CarbonImmutable::now()->toDateString(),
            'periodClamped' => $period === null ? null : $period->clampNote(),
            /*
             * `ANA-003`(c). WHAT THE DOWNLOAD LINK SENDS. The period as it was ASKED for, so the
             * file is the screen -- `AnalyticsPeriod::asAsked()` carries the measured defect this
             * prevents: a merchant who filtered to a week and pressed Download got thirty days,
             * because the handler resolved a period and the PAGE never sent one.
             */
            'exportQuery' => \App\Support\Analytics\AnalyticsPeriod::asAsked($request),
        ] + \App\Support\Analytics\ReportSavedPeriod::viewData(\App\Support\Analytics\ReportSavedPeriod::FINANCE));
    }

    /**
     * `ANA-003`(c) — THE FINANCE REPORT AS A FILE, behind the SAME TWO GATES as the screen.
     * =============================================================================================
     *
     * THE AUTHORIZATION IS THE POINT OF THIS HANDLER. `financeReport()` is the one report action
     * mapped to `View Finance Dashboard` rather than `Manage Reports` -- `ReportPermission`'s own
     * note explains that putting tenant money behind a reports permission would show it to a
     * strictly WIDER audience than the `/finance` screen it came from. An export is the same figures
     * in a file, so it takes the same permission, and its route carries the same
     * `finance.permission:View Finance Dashboard` middleware on top. An export route with a weaker
     * guard than the surface it exports is how a control gets lost.
     *
     * THE REFUSALS ARE THE SCREEN'S, IN THE SAME ORDER. An operator who has chosen no store is
     * refused rather than shown store 1 -- `getCurrentStore()` returns the hardcoded literal 1 for a
     * `super admin`, so without this the platform operator would DOWNLOAD one particular merchant's
     * money as though it were "the" figures, which is worse than seeing it on a screen because the
     * file outlives the session. The refusal is logged by the same `logRefusal()` call.
     *
     * THE FIGURES ARE ASSEMBLED ONCE, BY THE SAME TWO ASSEMBLERS, WITH THE SAME PERIOD. Nothing here
     * re-reads the ledger and nothing re-implements the clamp -- `FinanceLedgerFigures::forStore()`
     * clamps a requested window to the ledger's verified coverage and refuses, in words, a period
     * ending before the records begin. A second copy of that rule is how two screens start
     * disagreeing about the same money, and the file would be the copy nobody checks.
     */
    public function finance_report_export(Request $request)
    {
        if (OperatorStoreSelection::unchosen()) {
            OperatorStoreSelection::logRefusal('finance_report_export');

            return redirect()->route('dashboard')->with('error', __('No store is selected.'));
        }

        $storeId = OperatorStoreSelection::reportStoreId();

        if ($storeId <= 0) {
            return redirect()->route('dashboard')->with('error', __('No store is selected.'));
        }

        $currencyCode = (string) (Setting::where('store_id', $storeId)
            ->where('name', 'defult_currancy')
            ->value('value') ?? 'USD');

        $period = \App\Support\Analytics\ReportSavedPeriod::periodFor(
            \App\Support\Analytics\ReportSavedPeriod::FINANCE, $request
        );

        return $this->csvDownload(
            FinanceReportCsv::rows(
                FinanceLedgerFigures::forStore(
                    $storeId,
                    $currencyCode,
                    $period?->window(),
                    $period?->label(),
                ),
                \App\Support\Metrics\WalletEntitlementFigure::forStore($storeId, $currencyCode),
                $currencyCode,
            ),
            'finance-report.csv'
        );
    }

    public function OrderReport(Request $request)
    {
        return view('reports.order_report');
    }

    public function order_reports_chart(Request $request)
    {
        /*
         * `DATA-007` — EVERY `Order::` QUERY IN THIS METHOD IS NARROWED BY `newSales()`.
         *
         * «عدم احتساب الطلبات التاريخية كمبيعات جديدة.» This method builds a SALES report, so a
         * row that is not a sale this store received must not be in any of its series. Two
         * populations are excluded by `Order::onlyNewSales()`, which carries the measurement: a
         * REISSUE (`OrderReplacement::cancelAndReplace()` copies every economic value onto a second row, so
         * the pair is one sale twice — gross merchandise value reported 500.00 for a replaced
         * 250.00 sale before this predicate existed) and an order whose `order_source` is an
         * imported history.
         *
         * NARROWED UNIFORMLY, INCLUDING THE COUNTS, AND THAT IS NOT OVER-REACH. The averages here
         * divide a money series by an order count, so narrowing the money and not the denominator
         * would replace one wrong figure with a different wrong figure. `HistoricalOrderImportSalesExclusionTest`
         * is the ratchet that required this: it holds this method in `AGGREGATION_SITES` and says
         * in terms that if a historical-import source is ever added, every entry must exclude it.
         *
         * THE SENTENCE ABOVE WAS FALSE UNTIL 2026-12-05, IN BOTH CHART HANDLERS, AND THE RATCHET
         * WAS GREEN THE WHOLE TIME. It was true of the `seven-day` branch alone. The other four
         * branches built `$orders` -- the hydrated collection every money series in those branches
         * is accumulated from -- and their own order-count figure from an un-narrowed
         * `Order::query()`: fifteen sites across the two methods, of which three were dead code
         * and one -- the seven-day count -- was already narrowed, so the figure is a census count
         * and not a tally of live money sites. So a reissue was reported as a second sale on
         * `this-month`, `last-month`, `year` and a custom range, which is the exact
         * 500.00-for-250.00 figure the paragraph above describes as already prevented.
         *
         * AND IT CLOSED A SECOND DEFECT NOBODY WAS LOOKING FOR, worth stating because the half
         * that was already right is the one that makes it visible. The custom-range X axis
         * (`$monthLists` -> `$data`/`$monthList_data`) was ALREADY narrowed by `newSales()` while
         * `$orders` was not. So a day whose only order was a reissue got no label, its money was
         * accumulated into the day's money bucket (`$grossSaleTotalArray[$day]` when this was
         * written; `OrderChartMoneySeries` holds it now) and then never read by the label loop --
         * while the "Total" tile beside the chart counted it. Money in the tile that no bar
         * accounted for, in a screen a merchant reconciles against. The two sets now agree by
         * construction rather than by one of them happening to be correct.
         *
         * WHY THE RATCHET COULD NOT SEE IT, which is the part worth carrying to the next census.
         * It scans QUERY lines for a money column. In those four branches the money is not summed
         * in SQL -- it is added up in PHP over the hydrated rows, by `$TotalgrossSale += (float)
         * $order->final_price` when this was written and by `OrderChartMoneySeries::accumulate()`
         * since `P05-02`(1) -- so no `Order::` line names a money column and its money axis matched
         * nothing.
         * Its count axis, added the same day for `Customer::Ordercount()`, does not reach a
         * `count()` on a builder it does not hold either. A census keyed on how a figure is
         * SPELLED cannot see a figure computed somewhere else; the fix is to drive the handler.
         * `tests/Feature/Reports/OrderReportChartsCoverOneOrderSetTest` does that, and asserts the
         * absence of `Order::query(` in both methods so this docblock cannot go stale again.
         */
        $store_id = getStoreById(OperatorStoreSelection::reportStoreId());
        $currency = Utility::GetValueByName('CURRENCY');
        /*
         * `P05-05`. THE CURRENCY DECISION FOR EVERY MONEY FIGURE BELOW, MADE ONCE.
         *
         * `$currency` above is the store's single configured SYMBOL, and `reports/_sales_stats`
         * glues it onto four figures accumulated over every order in the window -- by twelve
         * `+= (float)` statements per arm in this method when `P05-05` was written, and by
         * `OrderChartMoneySeries` since `P05-02`(1) -- with no reference, before this, to what
         * currency each order was taken in. A store that had
         * taken 100 USD and 5,000 EUR was shown 5100 behind its dollar sign -- not an amount of
         * anything. `ReportCurrencyNarrowing` carries the rule `P5-R7-C`, `ANA-TOP` and `P5-R7-A`
         * each settled on the same arithmetic, and its own docblock carries the measurement.
         *
         * ONE INSTANCE FOR THE WHOLE REQUEST, because it tallies what it refuses so the screen can
         * name it, and only one of the five period arms below runs.
         */
        $reportMoney = ReportCurrencyNarrowing::forStore(OperatorStoreSelection::reportStoreId());
        /*
         * `P04-P2-03` / `P4-F120`. THE COUPON FIGURE'S BASIS, RESOLVED ONCE FOR THE WHOLE REQUEST.
         *
         * OWNER RULING: *"Actual server-calculated monetary discounts are authoritative across
         * orders, reports and customer-facing surfaces."* `orders.coupon_price` is the LINE-LEVEL
         * COMPONENT of the recorded total, not the discount given, so the tile and the series below
         * read `AppliedCouponDiscountPerOrder` -- the same
         * `COALESCE(applied_discount_amount, coupon_discount_amount)` basis `/analytics`' *Coupon
         * discounts given* sums through `App\Support\Metrics\CouponRedemption`. One instance for
         * the whole request, like `$reportMoney` above, because only one period arm runs and the
         * redemption rows are then loaded once per hydrated collection rather than per order.
         */
        $appliedCoupon = AppliedCouponDiscountPerOrder::make();
        /* GAP-1438 residual (ii). THE ITEM-COUNT DISCLOSURE, tallied once for the whole request
           like `$reportMoney` above, because only one period arm runs. It counts the orders whose
           product list could not be read -- the set GAP-1438 made answer `[]` instead of a 500 --
           so the "Items ordered" tile can say how many of its orders it had to read as zero, the
           way the money tiles say how much money they left out. It changes no count. */
        $itemIntegrity = OrderItemCountIntegrity::make();
        if ($request->chart_data == 'last-month') {
            $data = 'last-month';
            // GAP-223(a): one derivation. `$lastMonth = Carbon::now()->subMonth()` stood here and was
            // ASSIGNED AND NEVER READ anywhere in this method (grep-verified across its whole range),
            // so it is deleted rather than corrected -- an overflowing expression nothing consumed.
            $period = CalendarPeriod::lastMonth();
            $start = strtotime($period['from']);
            $end = strtotime($period['to']);

            $customer = Order::newSales()->where('store_id', OperatorStoreSelection::reportStoreId())->whereYear('order_date', date('Y'))->get()->count();
            $customer_total = Customer::where('store_id', OperatorStoreSelection::reportStoreId())->where('regiester_date', '!=', NULL)->whereYear('regiester_date', date('Y'))->get()->count();
            $totaluser = 0;
            $guest = '';

            // GAP-223(a): the count comes from the same `$period` as the window, so the two cannot
            // disagree. Measured equivalent to the old `subMonthNoOverflow()` expression on all 1,827 days.
            $lastDayofMonth = Carbon::parse($period['to']);
            $lastday = $period['days'];

            $orders = Order::newSales();
            $orders->whereDate('order_date', '>=', date('Y-m-01', $start))->whereDate('order_date', '<=', date('Y-m-t', $end))->where('store_id', OperatorStoreSelection::reportStoreId());
            $orders = $orders->get();
            $appliedCoupon->prime($orders);
            $TotalOrder = $orders->count();

            $totalDuePurchaseorder = 0;
            $OrderTotalArray = [];
            $totalduepurchaseorderArray = [];
            $averageGrossSales = [];
            $PurchasedItemArray = [];
            $totalProductQuantity = 0;
            $PurchasedProductItemTotal = 0;
            /* `P05-02`(1). THE FOUR MONEY FIGURES AND THEIR PER-BUCKET SERIES, accumulated by
               `OrderChartMoneySeries` rather than by twelve statements in the loop below. The
               basis is unchanged to the cent -- see that class's docblock, and
               `tests/Feature/Reports/OrderChartMoneyCharacterisationTest` for the pins. */
            $money = OrderChartMoneySeries::summingOrders($reportMoney, $appliedCoupon);
            foreach ($orders as $order) {
                $day = (int) date('j', strtotime((string) $order->order_date)); // Extract day of the month

                /* `P05-05`. THE MONEY IS NARROWED TO THE STORE'S CURRENCY AND THE ORDER COUNT
                   BELOW IS NOT: a count has no denomination, so narrowing it would under-report
                   how much the store sold -- a different and worse defect than adding two
                   currencies together. `OrderChartMoneySeries::accumulate()` makes that decision
                   exactly once per order, because `accepts()` tallies what it refuses. */
                $money->accumulate($order, $day);
                /* GAP-1438 residual (ii): one count per order, beside the money tally above. */
                $itemIntegrity->observe($order);

                $OrderTotalArray[$day][] = 1;
                $products = OrderProductLines::of($order);
                foreach ($products as $product) {
                    if (!isset($product['qty']) && isset($product['quantity'])) {
                        $product['qty'] = $product['quantity'];
                    }
                    $totalProductQuantity = intval($product['qty'] ?? 1);
                    $PurchasedItemArray[$day][] = $totalProductQuantity;
                    $PurchasedProductItemTotal += $totalProductQuantity;
                }
            }

            /* `P05-02`(1). THE FOUR SUMMARY FIGURES THE CARD PRINTS, read from the accumulator
               instead of being added up by four statements inside the loop above. */
            $TotalgrossSale = $money->totalGross();
            $TotalNetSale = $money->totalNet();
            $TotalCouponAmount = $money->totalCoupon();
            $TotalShippingCharge = $money->totalShipping();


            for ($i = 1; $i <= $lastday; $i++) {
                $GrossSaleTotal[] = $money->gross($i);
                $NetSaleTotal[] = $money->net($i);
                $ShippingTotal[] = $money->shipping($i);
                $CouponTotal[] = $money->coupon($i);
                $TotalOrderCount[] = array_key_exists($i, $OrderTotalArray) ? count($OrderTotalArray[$i]) : 0;

                $PurchasedItemTotal[] = array_key_exists($i, $PurchasedItemArray) ? array_sum($PurchasedItemArray[$i]) : 0;

                $averageGrossSales[] = $money->averageGross($i);
                $averageNetSales[] = $money->averageNet($i);
            }

            $monthList = $month = $this->getLastMonthDatesFormatted();
        } elseif ($request->chart_data == 'this-month') {
            $start = strtotime(date('Y-m-01'));
            $end = strtotime(date('Y-m-t'));
            $day = (int) date('j', strtotime($end));

            $orders = Order::newSales();
            $orders->whereDate('order_date', '>=', date('Y-m-01', $start))->whereDate('order_date', '<=', date('Y-m-t', $end))->where('store_id', OperatorStoreSelection::reportStoreId());
            $orders = $orders->get();
            $appliedCoupon->prime($orders);
            $TotalOrder = $orders->count();

            $totalDuePurchaseorder = 0;
            $OrderTotalArray = [];
            $totalduepurchaseorderArray = [];
            $averageGrossSales = [];
            $PurchasedItemArray = [];
            $totalProductQuantity = 0;
            $PurchasedProductItemTotal = 0;
            /* `P05-02`(1). THE FOUR MONEY FIGURES AND THEIR PER-BUCKET SERIES, accumulated by
               `OrderChartMoneySeries` rather than by twelve statements in the loop below. The
               basis is unchanged to the cent -- see that class's docblock, and
               `tests/Feature/Reports/OrderChartMoneyCharacterisationTest` for the pins. */
            $money = OrderChartMoneySeries::summingOrders($reportMoney, $appliedCoupon);

            foreach ($orders as $order) {
                $day = (int) date('j', strtotime((string) $order->order_date));
                $userTotalArray[$day][] = $order->order_date;

                /* `P05-05`. THE MONEY IS NARROWED TO THE STORE'S CURRENCY AND THE ORDER COUNT
                   BELOW IS NOT: a count has no denomination, so narrowing it would under-report
                   how much the store sold -- a different and worse defect than adding two
                   currencies together. `OrderChartMoneySeries::accumulate()` makes that decision
                   exactly once per order, because `accepts()` tallies what it refuses. */
                $money->accumulate($order, $day);
                /* GAP-1438 residual (ii): one count per order, beside the money tally above. */
                $itemIntegrity->observe($order);

                $OrderTotalArray[$day][] = 1;
                $products = OrderProductLines::of($order);
                foreach ($products as $product) {
                    if (!isset($product['qty']) && isset($product['quantity'])) {
                        $product['qty'] = $product['quantity'];
                    }
                    $totalProductQuantity = intval($product['qty'] ?? 1);
                    $PurchasedItemArray[$day][] = $totalProductQuantity;
                    $PurchasedProductItemTotal += $totalProductQuantity;
                }
            }

            /* `P05-02`(1). THE FOUR SUMMARY FIGURES THE CARD PRINTS, read from the accumulator
               instead of being added up by four statements inside the loop above. */
            $TotalgrossSale = $money->totalGross();
            $TotalNetSale = $money->totalNet();
            $TotalCouponAmount = $money->totalCoupon();
            $TotalShippingCharge = $money->totalShipping();
            $lastDayofMonth = Carbon::now()->endOfMonth()->toDateString();
            $lastday = date('j', strtotime($lastDayofMonth));

            for ($i = 1; $i <= $lastday; $i++) {
                $GrossSaleTotal[] = $money->gross($i);
                $NetSaleTotal[] = $money->net($i);
                $ShippingTotal[] = $money->shipping($i);
                $CouponTotal[] = $money->coupon($i);
                $TotalOrderCount[] = array_key_exists($i, $OrderTotalArray) ? count($OrderTotalArray[$i]) : 0;

                $PurchasedItemTotal[] = array_key_exists($i, $PurchasedItemArray) ? array_sum($PurchasedItemArray[$i]) : 0;

                $averageGrossSales[] = $money->averageGross($i);
                $averageNetSales[] = $money->averageNet($i);
            }
            $monthList = $month = $this->getCurrentMonthDates();
        } elseif ($request->chart_data == 'seven-day') {
            $startDate = now()->subDays(6);

            $TotalOrder = 0;
            $totalDuePurchaseorder = 0;
            $OrderTotalArray = [];
            $totalduepurchaseorderArray = [];
            $averageGrossSales = [];
            $PurchasedItemArray = [];
            $totalProductQuantity = 0;
            $PurchasedProductItemTotal = 0;
            /*
             * `P05-02`(1). THIS ARM'S FOUR MONEY FIGURES, AND ITS TOTALS, LIVE IN THE ACCUMULATOR.
             *
             * `summingBuckets()` is the association this arm ALREADY used -- each date totalled,
             * then the seven dates added up -- and not a style choice: `OrderChartMoneySeries`'
             * docblock carries the measurement showing that is a different float from summing
             * order by order. The basis is unchanged to the cent.
             */
            $money = OrderChartMoneySeries::summingBuckets($reportMoney, $appliedCoupon);
            $monthList = [];
            $previous_week = strtotime("-1 week +1 day");

            for ($i = 0; $i <= 7 - 1; $i++) {
                $date = date('Y-m-d', $previous_week);
                $previous_week = strtotime(date('Y-m-d', $previous_week) . " +1 day");
                $monthList[] = __(date('d-M', strtotime($date)));

                $ordersForDate = Order::newSales()->whereDate('order_date', $date)
                    ->where('store_id', OperatorStoreSelection::reportStoreId())
                    ->get();
                $appliedCoupon->prime($ordersForDate);
                $TotalOrder += $ordersForDate->count();
                $totalPurchasedItemsForDate = 0;

                /*
                 * `P05-05`. THIS DATE'S FOUR MONEY FIGURES COME FROM THE ROWS THIS LOOP ALREADY
                 * HOLDS, instead of from eight further `->get()->sum()` queries.
                 *
                 * THE CORRECTNESS REASON COMES FIRST: the currency decision is per ORDER, and a
                 * `->sum('final_price')` over a freshly built query cannot make it without
                 * re-reading the same rows a ninth time. `ReportCurrencyNarrowing::accepts()` must
                 * also be called exactly once per order, because it tallies what it refuses so the
                 * screen can name the money it left out -- which is why `accumulate()` calls it
                 * rather than this loop.
                 *
                 * THE SECOND REASON IS THAT THE EIGHT QUERIES PER DATE WERE 56 PER REQUEST, every
                 * one re-selecting rows already in memory under the SAME predicates as
                 * `$ordersForDate`.
                 *
                 * `P05-02`(1) then moved the five per-date scalars that stood here onto
                 * `OrderChartMoneySeries`, which keys them by `$date`. The additions are the same
                 * additions over the same rows in the same order, and the ten (handler, arm)
                 * figures are pinned to the cent by `OrderChartMoneyCharacterisationTest`.
                 */
                foreach ($ordersForDate as $order) {
                    $products = OrderProductLines::of($order);

                    $totalProductQuantity = array_reduce($products, function ($carry, $product) {
                        if (!isset($product['qty']) && isset($product['quantity'])) {
                            $product['qty'] = $product['quantity'];
                        }

                        /* `?? 1` AND NOT A BARE READ: an order line carrying neither key is an
                           undefined array key, which `HandleExceptions::handleError()` throws as an
                           `ErrorException` -- i.e. HTTP 500 on the whole report page, not a zero.
                           `1` rather than `0` because the four sibling arms of THIS handler
                           (`last-month`, `this-month`, `year` and the default) all write
                           `intval($product['qty'] ?? 1)`, so this keeps one handler internally
                           consistent. The disagreement with `order_reports_chart_data()`, which
                           writes `?? 0` at all five of its arms, is older than this change, is a
                           published figure either way, and is deliberately NOT touched here. */
                        return $carry + intval($product['qty'] ?? 1);
                    }, 0);
                    $totalPurchasedItemsForDate += $totalProductQuantity;
                    $PurchasedProductItemTotal += $totalProductQuantity;

                    /* A COUNT IS NOT DENOMINATED, so the item tallies above stay outside the
                       accumulator and only the money goes into it. Narrowing a count would
                       under-report how much the store sold -- a worse defect than the one
                       `ReportCurrencyNarrowing` fixes. */
                    $money->accumulate($order, $date);
                    /* GAP-1438 residual (ii): one count per order, beside the money tally above. */
                    $itemIntegrity->observe($order);
                }
                $PurchasedItemTotal[] = $totalPurchasedItemsForDate;

                /* `$ordersForDate`'s OWN COUNT. The query this replaced carried the identical
                   predicates over rows already in memory. */
                $totalOrdersForDate = $ordersForDate->count();

                $GrossSaleTotal[] = $money->gross($date);
                $NetSaleTotal[] = $money->net($date);
                $CouponTotal[] = $money->coupon($date);
                $ShippingTotal[] = $money->shipping($date);
                $TotalOrderCount[] = $totalOrdersForDate;

                /*
                 * THE AVERAGE DIVIDES BY THE ORDERS THE TOTAL IS DENOMINATED IN, not by every order
                 * of the date. A USD total over a count that includes EUR orders is a per-order
                 * figure for neither currency. For a single-currency store the two counts are
                 * equal, so this arm's existing pins do not move.
                 */
                $averageGrossSales[] = $money->averageGross($date);
                $averageNetSales[] = $money->averageNet($date);

                /* The second `$TotalOrderCount[] = $totalOrdersForDate;` STOOD HERE and is removed.
                   It was appended once among the sibling series above and again here, in the same
                   iteration, so this seven-iteration loop produced FOURTEEN order counts against a
                   SEVEN-label axis with every count duplicated -- while `$monthList` and all seven
                   other series produced seven. The surviving append is the one that sits with the
                   series it belongs to; this position is among the `$Total* +=` accumulators, which
                   are scalars, and nothing between the two read it. Pinned by
                   tests/Feature/Reports/SevenDaySeriesLengthTest, which counts every series in the
                   limb rather than just this one. */
            }

            /* `P05-02`(1). THE FOUR SUMMARY FIGURES, summed BUCKET BY BUCKET -- the association
               the four `$Total* += $*ForDate` statements that stood inside this loop used. */
            $TotalgrossSale = $money->totalGross();
            $TotalNetSale = $money->totalNet();
            $TotalCouponAmount = $money->totalCoupon();
            $TotalShippingCharge = $money->totalShipping();
        } elseif ($request->chart_data == 'year') {

            $TotalOrder = Order::newSales()->where('store_id', OperatorStoreSelection::reportStoreId())->whereYear('order_date', date('Y'))->get()->count();

            $orders = Order::newSales();
            $start = strtotime(date('Y-01'));
            $end = strtotime(date('Y-12'));
            $orders->whereDate('order_date', '>=', date('Y-m-01', $start))->whereDate('order_date', '<=', date('Y-m-t', $end))->where('store_id', OperatorStoreSelection::reportStoreId());
            $orders = $orders->get();
            $appliedCoupon->prime($orders);
            $order = Order::newSales()->where('store_id', OperatorStoreSelection::reportStoreId())
                ->whereYear('order_date', date('Y'))
                ->get()->count();

            $totalDuePurchaseorder = 0;
            $OrderTotalArray = [];
            $totalduepurchaseorderArray = [];
            $averageGrossSales = [];
            $PurchasedItemArray = [];
            $totalProductQuantity = 0;
            $PurchasedProductItemTotal = 0;
            /* `P05-02`(1). THE FOUR MONEY FIGURES AND THEIR PER-BUCKET SERIES, accumulated by
               `OrderChartMoneySeries` rather than by twelve statements in the loop below. The
               basis is unchanged to the cent -- see that class's docblock, and
               `tests/Feature/Reports/OrderChartMoneyCharacterisationTest` for the pins. */
            $money = OrderChartMoneySeries::summingOrders($reportMoney, $appliedCoupon);
            foreach ($orders as $order) {
                /* `P05-05`. THE MONEY IS NARROWED TO THE STORE'S CURRENCY AND THE ORDER COUNT
                   BELOW IS NOT: a count has no denomination, so narrowing it would under-report
                   how much the store sold -- a different and worse defect than adding two
                   currencies together. `OrderChartMoneySeries::accumulate()` makes that decision
                   exactly once per order, because `accepts()` tallies what it refuses. */
                $money->accumulate($order, self::monthOf($order->order_date));
                /* GAP-1438 residual (ii): one count per order, beside the money tally above. */
                $itemIntegrity->observe($order);

                $OrderTotalArray[self::monthOf($order->order_date)][] = 1;
                $products = OrderProductLines::of($order);
                foreach ($products as $product) {
                    if (!isset($product['qty']) && isset($product['quantity'])) {
                        $product['qty'] = $product['quantity'];
                    }
                    $totalProductQuantity = intval($product['qty'] ?? 1);
                    $PurchasedItemArray[self::monthOf($order->order_date)][] = $totalProductQuantity;
                    $PurchasedProductItemTotal += $totalProductQuantity;
                }
            }

            /* `P05-02`(1). THE FOUR SUMMARY FIGURES THE CARD PRINTS, read from the accumulator
               instead of being added up by four statements inside the loop above. */
            $TotalgrossSale = $money->totalGross();
            $TotalNetSale = $money->totalNet();
            $TotalCouponAmount = $money->totalCoupon();
            $TotalShippingCharge = $money->totalShipping();
            for ($i = 1; $i <= 12; $i++) {

                $GrossSaleTotal[] = $money->gross($i);
                $NetSaleTotal[] = $money->net($i);
                $ShippingTotal[] = $money->shipping($i);
                $CouponTotal[] = $money->coupon($i);
                $TotalOrderCount[] = array_key_exists($i, $OrderTotalArray) ? count($OrderTotalArray[$i]) : 0;

                $PurchasedItemTotal[] = array_key_exists($i, $PurchasedItemArray) ? array_sum($PurchasedItemArray[$i]) : 0;

                $averageGrossSales[] = $money->averageGross($i);
                $averageNetSales[] = $money->averageNet($i);
            }
            $monthList = $month = $this->yearMonth();
        } else {
            /*
             * GAP-1431. ONE CALL FOR THE BOUNDS AND THE LABEL. This arm used to be a bare
             * `date('Y-m-d', strtotime($request->Date))` pair, which carried three defects:
             * `strtotime(array)` is a PHP 8 TypeError (HTTP 500 on all five routes that read
             * `Date`), a range of more than two parts assigned variable names the query below
             * does not read (HTTP 500 on three of the five -- the 3-versus-2 split is what
             * proved the cause), and an absent or unparseable value gave `date('Y-m-d', false)`,
             * a window on 1 January 1970, under a card labelled "Today". All three measured
             * 2026-12-17 against the live routes. `CalendarPeriod::pickedDays()` carries the
             * full account and is the same expression `chartPeriodLabels()` names the window
             * with, so the two cannot disagree again.
             */
            $pickedWindow = CalendarPeriod::pickedDays($request->input('Date'));
            $form_date = $pickedWindow['from'];
            $to_date = $pickedWindow['to'];
            $orders = Order::newSales();
            $orders->whereDate('order_date', '>=', $form_date)->whereDate('order_date', '<=', $to_date)->where('store_id', OperatorStoreSelection::reportStoreId());
            $orders = $orders->get();
            $appliedCoupon->prime($orders);
            $TotalOrder = $orders->count();

            $totalDuePurchaseorder = 0;
            $OrderTotalArray = [];
            $totalduepurchaseorderArray = [];
            $averageGrossSales = [];
            $PurchasedItemArray = [];
            $totalProductQuantity = 0;
            $PurchasedProductItemTotal = 0;
            /* `P05-02`(1). THE FOUR MONEY FIGURES AND THEIR PER-BUCKET SERIES, accumulated by
               `OrderChartMoneySeries` rather than by twelve statements in the loop below. The
               basis is unchanged to the cent -- see that class's docblock, and
               `tests/Feature/Reports/OrderChartMoneyCharacterisationTest` for the pins. */
            $money = OrderChartMoneySeries::summingOrders($reportMoney, $appliedCoupon);

            $monthLists = Order::newSales()->whereDate('order_date', '>=', $form_date)
                ->whereDate('order_date', '<=', $to_date)->where('store_id', OperatorStoreSelection::reportStoreId());
            $monthLists = $monthLists->get();

            foreach ($monthLists as $monthLists_date) {
                $data[] = date('y-n-j', strtotime($monthLists_date->order_date));
                $data_month[] = date('Y-m-d', strtotime($monthLists_date->order_date));
            }
            if (!empty($data) && is_array($data)) {
                $List = array_values(array_unique($data));
                $monthList_data = $List;
                $List_month = array_values(array_unique($data_month));
                $monthList = $List_month;
            } else {
                $List = [];
                $monthList_data = [];
                $data_month[] = date('y-n-j');
                $List_month = array_values(array_unique($data_month));
                $monthList = $List_month;
            }

            foreach ($orders as $order) {
                $day = date('y-n-j', strtotime((string) $order->order_date));
                $userTotalArray[$day][] = date('y-n-j', strtotime($order->order_date));

                /* `P05-05`. THE MONEY IS NARROWED TO THE STORE'S CURRENCY AND THE ORDER COUNT
                   BELOW IS NOT: a count has no denomination, so narrowing it would under-report
                   how much the store sold -- a different and worse defect than adding two
                   currencies together. `OrderChartMoneySeries::accumulate()` makes that decision
                   exactly once per order, because `accepts()` tallies what it refuses. */
                $money->accumulate($order, $day);
                /* GAP-1438 residual (ii): one count per order, beside the money tally above. */
                $itemIntegrity->observe($order);

                $OrderTotalArray[$day][] = 1;
                $products = OrderProductLines::of($order);
                foreach ($products as $product) {
                    if (!isset($product['qty']) && isset($product['quantity'])) {
                        $product['qty'] = $product['quantity'];
                    }
                    $totalProductQuantity = intval($product['qty'] ?? 1);
                    $PurchasedItemArray[$day][] = $totalProductQuantity;
                    $PurchasedProductItemTotal += $totalProductQuantity;
                }
            }

            /* `P05-02`(1). THE FOUR SUMMARY FIGURES THE CARD PRINTS, read from the accumulator
               instead of being added up by four statements inside the loop above. */
            $TotalgrossSale = $money->totalGross();
            $TotalNetSale = $money->totalNet();
            $TotalCouponAmount = $money->totalCoupon();
            $TotalShippingCharge = $money->totalShipping();

            if (!empty($data) && is_array($data)) {
                foreach ($monthList_data as $month) {
                    $GrossSaleTotal[] = $money->gross($month);
                    $NetSaleTotal[] = $money->net($month);
                    $ShippingTotal[] = $money->shipping($month);
                    $CouponTotal[] = $money->coupon($month);
                    $TotalOrderCount[] = array_key_exists($month, $OrderTotalArray) ? count($OrderTotalArray[$month]) : 0;

                    $PurchasedItemTotal[] = array_key_exists($month, $PurchasedItemArray) ? array_sum($PurchasedItemArray[$month]) : 0;

                    $averageGrossSales[] = $money->averageGross($month);
                    $averageNetSales[] = $money->averageNet($month);
                }
            } else {
                $month = date('y-n-j');
                $GrossSaleTotal[] = $money->gross($month);
                $NetSaleTotal[] = $money->net($month);
                $ShippingTotal[] = $money->shipping($month);
                $CouponTotal[] = $money->coupon($month);
                $TotalOrderCount[] = array_key_exists($month, $OrderTotalArray) ? count($OrderTotalArray[$month]) : 0;

                $PurchasedItemTotal[] = array_key_exists($month, $PurchasedItemArray) ? array_sum($PurchasedItemArray[$month]) : 0;

                $averageGrossSales[] = $money->averageGross($month);
                $averageNetSales[] = $money->averageNet($month);
            }
        }

        $html = '';
        [$periodLabel] = $this->chartPeriodLabels($request);

        /* The series go into the view too, so the charts can ship their numbers as tables. They
           were already being returned to the browser below; the view simply never saw them. */
        /*
         * P5-R7-B. THE LEDGER TILE IS COMPUTED ONCE AND GOES TO BOTH PLACES.
         *
         * It used to be computed INSIDE the `view(...)` argument list, so it reached the browser's
         * HTML and nothing else. The export replays the SESSION, so "Payments received" -- the
         * ledger figure ANA-005 put on this screen, and the largest thing these reports have to
         * say about money -- could not reach the downloaded file at all. A merchant reading the
         * page saw what customers paid; the spreadsheet had only what they were asked to pay.
         *
         * Hoisting it also stops the tile being computed twice if a later edit adds a second
         * reader: `salesCollectionTile()` runs the ledger query through `FinanceLedgerFigures`.
         */
        $collection = $this->salesCollectionTile($request, $periodLabel);

        $html = view('reports.order_chart_data', compact(
            'TotalOrder', 'PurchasedProductItemTotal', 'TotalgrossSale', 'currency',
            'TotalNetSale', 'TotalCouponAmount', 'TotalShippingCharge', 'periodLabel'
        ) + [
            'collection' => $collection,
            /*
             * `P05-05`. THE DISCLOSURE TRAVELS WITH THE FIGURES.
             *
             * A figure that silently EXCLUDES money is the mirror of one that silently adds
             * incommensurable units: the merchant sees a smaller number and has no way to learn
             * why. `_sales_stats` appends this to the four money tiles' own hints, so the sentence
             * sits beside the figure it qualifies rather than somewhere else on the page, and it is
             * '' when there is nothing to disclose.
             */
            'moneyNote' => $reportMoney->note(),
            /* GAP-1438 residual (ii): the item-count disclosure beside the money one, '' when clean. */
            'itemCountNote' => $itemIntegrity->note(),
            'labels' => $monthList ?? [],
            'grossSeries' => $GrossSaleTotal ?? [],
            'netSeries' => $NetSaleTotal ?? [],
            'orderSeries' => $TotalOrderCount ?? [],
        ])->render();

        $return['html'] = $html;

        $return['TotalOrderCount'] = $TotalOrderCount;
        $return['NetSaleTotal'] = $NetSaleTotal;
        $return['AverageNetSales'] = $averageNetSales;
        $return['GrossSaleTotal'] = $GrossSaleTotal;
        $return['AverageGrossSales'] = $averageGrossSales;
        $return['PurchasedItemTotal'] = $PurchasedItemTotal;
        $return['ShippingTotal'] = $ShippingTotal;
        $return['CouponTotal'] = $CouponTotal;
        $return['monthList'] = $monthList;
        /* `P05-05`. THE EXPORT REPLAYS THE SESSION, so the currency disclosure has to be IN it --
           Phase 05's rule is that a downloaded file carries the same caveats as the screen it came
           from, and a file whose money column silently excludes a currency is the clearest case of
           that rule there is. `order_report_export()` and `order_bar_report_export()` append it to
           the disclosure cell they already build from `ReportFigureNote`. */
        $return['currencyNote'] = $reportMoney->note();
        /* GAP-1438 residual (ii): the export replays this, so the item-count caveat travels with it. */
        $return['itemCountNote'] = $itemIntegrity->note();
        /* The export replays this, so the ledger figure has to be IN it. Null stays null:
           `salesCollectionTile()` answers null for "the question cannot be asked" -- no
           store chosen, or a window the report cannot express -- and that is not zero.

           THE STORE IS RECORDED BESIDE IT (review finding 1). `changeStore()` moves
           `users.current_store` and clears no session key, so a merchant who owns two stores can
           seed this for store A, switch to B and export -- and the export handler trusts the
           session completely. Same-tenant, so misattribution rather than disclosure, but a file
           the merchant believes is B's carrying A's money is still wrong. Scoped to the figure
           this slice added; the nine order-derived series have the same shape and are a separate
           disposition. */
        $return['collection'] = $collection;
        $return['collection_store_id'] = OperatorStoreSelection::reportStoreId();

        Session::put('order_line_chart_report', $return);

        return response()->json($return);
    }

    public function order_report_export(Request $request)
    {

        $requests_data = Session::get('order_line_chart_report') ?? [];
        $return['monthList'] = $requests_data['monthList'] ?? [];
        $return['TotalOrderCount'] = $requests_data['TotalOrderCount'] ?? [];
        $return['NetSaleTotal'] = $requests_data['NetSaleTotal'] ?? [];
        $return['AverageNetSales'] = $requests_data['AverageNetSales'] ?? [];
        $return['GrossSaleTotal'] = $requests_data['GrossSaleTotal'] ?? [];
        $return['AverageGrossSales'] = $requests_data['AverageGrossSales'] ?? [];
        $return['PurchasedItemTotal'] = $requests_data['PurchasedItemTotal'] ?? [];
        $return['ShippingTotal'] = $requests_data['ShippingTotal'] ?? [];
        $return['CouponTotal'] = $requests_data['CouponTotal'] ?? [];

        /*
         * P05-15 / ANA-007. THE FILE CARRIES THE SCREEN'S DISCLOSURE, FROM THE SCREEN'S OWN SOURCE.
         *
         * Phase 05's rule is that an export carries the same caveats as the screen and that one
         * which drops a caveat is a defect. Before this, all five of these exports handed the
         * merchant a bare money column: nothing said the figure is not payments received and not
         * profit, and nothing said it is held at limited precision.
         *
         * `ReportFigureNote` is the SAME method the screen's `:hint` calls, so the two cannot
         * drift -- there is one sentence, already resolved by `__()` in this request's locale, so
         * an Arabic session exports Arabic. Read its docblock for why FLOAT_PRECISION is the only
         * caveat here and why no payment-status wording was invented.
         */
        /* Review finding 1: replay the tile only when it was computed for the store that is
           CURRENT NOW. A merchant who switched stores since seeding gets null -- which is the
           same "cannot be stated" path an absent ledger figure takes, already pinned in both
           directions, so the guard costs no new behaviour. */
        $collection = ((int) ($requests_data['collection_store_id'] ?? 0)) === OperatorStoreSelection::reportStoreId()
            ? ($requests_data['collection'] ?? null)
            : null;

        $return['collection'] = $collection;

        /* `P05-05`. The screen's currency disclosure, appended to the same cell. It is seeded by
           the chart handler for the store that was current then, and the guard above has already
           refused a replay for a DIFFERENT store, so the sentence cannot name another store's
           currencies. '' when the screen had nothing to disclose, and `trim()` then leaves the
           cell byte-identical to what it was before this slice. */
        $return['figureNote'] = trim(ReportFigureNote::salesRowHint($collection)
            .' '.trim((string) ($requests_data['currencyNote'] ?? '')));
        /*
         * P5-R7-B. THE SCREEN'S LEDGER FIGURE, REPLAYED VERBATIM.
         *
         * `figureNote` above is the precision caveat, and the column headers carry each figure's
         * settled D1/D2 label -- so what this file was missing was not a definition, it was the
         * "Payments received" figure itself. The screen has shown it since ANA-005 and the export
         * could not, because the chart handlers passed it only to the view.
         *
         * `?? null` AND NOT `?? []`: null is this figure's own "the question cannot be asked",
         * which `salesCollectionTile()` returns for an operator with no store and for a window the
         * report cannot express. An empty array would let the CSV builder print something.
         */
        return response()->json($return);
    }

    public function order_bar_report_export(Request $request)
    {

        $requests_data = Session::get('order_bar_chart_report') ?? [];
        $return['monthList'] = $requests_data['monthList'] ?? [];
        $return['NetSaleTotal'] = $requests_data['NetSaleTotal'] ?? [];
        $return['AverageNetSales'] = $requests_data['AverageNetSales'] ?? [];
        $return['GrossSaleTotal'] = $requests_data['GrossSaleTotal'] ?? [];
        $return['AverageGrossSales'] = $requests_data['AverageGrossSales'] ?? [];
        $return['ShippingTotal'] = $requests_data['ShippingTotal'] ?? [];
        $return['CouponTotal'] = $requests_data['CouponTotal'] ?? [];
        // P5-3: the bar screen also plots Total Orders and Purchased Items (a second chart), and the
        // chart handler already stores both arrays in this same session key -- so the export must carry
        // them too, or the downloaded file is narrower than the screen it came from. Read-only, from the
        // principal's own session; no new query and no request-supplied input.
        $return['TotalOrderCount'] = $requests_data['TotalOrderCount'] ?? [];
        $return['PurchasedItemTotal'] = $requests_data['PurchasedItemTotal'] ?? [];

        /*
         * P05-15 / ANA-007. THE FILE CARRIES THE SCREEN'S DISCLOSURE, FROM THE SCREEN'S OWN SOURCE.
         *
         * Phase 05's rule is that an export carries the same caveats as the screen and that one
         * which drops a caveat is a defect. Before this, all five of these exports handed the
         * merchant a bare money column: nothing said the figure is not payments received and not
         * profit, and nothing said it is held at limited precision.
         *
         * `ReportFigureNote` is the SAME method the screen's `:hint` calls, so the two cannot
         * drift -- there is one sentence, already resolved by `__()` in this request's locale, so
         * an Arabic session exports Arabic. Read its docblock for why FLOAT_PRECISION is the only
         * caveat here and why no payment-status wording was invented.
         */
        /* Review finding 1: replay the tile only when it was computed for the store that is
           CURRENT NOW. A merchant who switched stores since seeding gets null -- which is the
           same "cannot be stated" path an absent ledger figure takes, already pinned in both
           directions, so the guard costs no new behaviour. */
        $collection = ((int) ($requests_data['collection_store_id'] ?? 0)) === OperatorStoreSelection::reportStoreId()
            ? ($requests_data['collection'] ?? null)
            : null;

        $return['collection'] = $collection;

        /* `P05-05`. The screen's currency disclosure, appended to the same cell. It is seeded by
           the chart handler for the store that was current then, and the guard above has already
           refused a replay for a DIFFERENT store, so the sentence cannot name another store's
           currencies. '' when the screen had nothing to disclose, and `trim()` then leaves the
           cell byte-identical to what it was before this slice. */
        $return['figureNote'] = trim(ReportFigureNote::salesRowHint($collection)
            .' '.trim((string) ($requests_data['currencyNote'] ?? '')));
        /*
         * P5-R7-B. THE SCREEN'S LEDGER FIGURE, REPLAYED VERBATIM.
         *
         * `figureNote` above is the precision caveat, and the column headers carry each figure's
         * settled D1/D2 label -- so what this file was missing was not a definition, it was the
         * "Payments received" figure itself. The screen has shown it since ANA-005 and the export
         * could not, because the chart handlers passed it only to the view.
         *
         * `?? null` AND NOT `?? []`: null is this figure's own "the question cannot be asked",
         * which `salesCollectionTile()` returns for an operator with no store and for a window the
         * report cannot express. An empty array would let the CSV builder print something.
         */
        return response()->json($return);
    }

    public function BarChartOrderReport(Request $request)
    {
        return view('reports.bar_chart_order_report');
    }

    public function order_reports_chart_data(Request $request)
    {
        /*
         * `DATA-007` — EVERY `Order::` QUERY IN THIS METHOD IS NARROWED BY `newSales()`.
         *
         * «عدم احتساب الطلبات التاريخية كمبيعات جديدة.» This method builds a SALES report, so a
         * row that is not a sale this store received must not be in any of its series. Two
         * populations are excluded by `Order::onlyNewSales()`, which carries the measurement: a
         * REISSUE (`OrderReplacement::cancelAndReplace()` copies every economic value onto a second row, so
         * the pair is one sale twice — gross merchandise value reported 500.00 for a replaced
         * 250.00 sale before this predicate existed) and an order whose `order_source` is an
         * imported history.
         *
         * NARROWED UNIFORMLY, INCLUDING THE COUNTS, AND THAT IS NOT OVER-REACH. The averages here
         * divide a money series by an order count, so narrowing the money and not the denominator
         * would replace one wrong figure with a different wrong figure. `HistoricalOrderImportSalesExclusionTest`
         * is the ratchet that required this: it holds this method in `AGGREGATION_SITES` and says
         * in terms that if a historical-import source is ever added, every entry must exclude it.
         *
         * THE SENTENCE ABOVE WAS FALSE UNTIL 2026-12-05, IN BOTH CHART HANDLERS, AND THE RATCHET
         * WAS GREEN THE WHOLE TIME. It was true of the `seven-day` branch alone. The other four
         * branches built `$orders` -- the hydrated collection every money series in those branches
         * is accumulated from -- and their own order-count figure from an un-narrowed
         * `Order::query()`: fifteen sites across the two methods, of which three were dead code
         * and one -- the seven-day count -- was already narrowed, so the figure is a census count
         * and not a tally of live money sites. So a reissue was reported as a second sale on
         * `this-month`, `last-month`, `year` and a custom range, which is the exact
         * 500.00-for-250.00 figure the paragraph above describes as already prevented.
         *
         * AND IT CLOSED A SECOND DEFECT NOBODY WAS LOOKING FOR, worth stating because the half
         * that was already right is the one that makes it visible. The custom-range X axis
         * (`$monthLists` -> `$data`/`$monthList_data`) was ALREADY narrowed by `newSales()` while
         * `$orders` was not. So a day whose only order was a reissue got no label, its money was
         * accumulated into the day's money bucket (`$grossSaleTotalArray[$day]` when this was
         * written; `OrderChartMoneySeries` holds it now) and then never read by the label loop --
         * while the "Total" tile beside the chart counted it. Money in the tile that no bar
         * accounted for, in a screen a merchant reconciles against. The two sets now agree by
         * construction rather than by one of them happening to be correct.
         *
         * WHY THE RATCHET COULD NOT SEE IT, which is the part worth carrying to the next census.
         * It scans QUERY lines for a money column. In those four branches the money is not summed
         * in SQL -- it is added up in PHP over the hydrated rows, by `$TotalgrossSale += (float)
         * $order->final_price` when this was written and by `OrderChartMoneySeries::accumulate()`
         * since `P05-02`(1) -- so no `Order::` line names a money column and its money axis matched
         * nothing.
         * Its count axis, added the same day for `Customer::Ordercount()`, does not reach a
         * `count()` on a builder it does not hold either. A census keyed on how a figure is
         * SPELLED cannot see a figure computed somewhere else; the fix is to drive the handler.
         * `tests/Feature/Reports/OrderReportChartsCoverOneOrderSetTest` does that, and asserts the
         * absence of `Order::query(` in both methods so this docblock cannot go stale again.
         */
        $store_id = getStoreById(OperatorStoreSelection::reportStoreId());
        $currency = Utility::GetValueByName('CURRENCY');
        /*
         * `P05-05`. THE CURRENCY DECISION FOR EVERY MONEY FIGURE BELOW, MADE ONCE.
         *
         * `$currency` above is the store's single configured SYMBOL, and `reports/_sales_stats`
         * glues it onto four figures accumulated over every order in the window -- by twelve
         * `+= (float)` statements per arm in this method when `P05-05` was written, and by
         * `OrderChartMoneySeries` since `P05-02`(1) -- with no reference, before this, to what
         * currency each order was taken in. A store that had
         * taken 100 USD and 5,000 EUR was shown 5100 behind its dollar sign -- not an amount of
         * anything. `ReportCurrencyNarrowing` carries the rule `P5-R7-C`, `ANA-TOP` and `P5-R7-A`
         * each settled on the same arithmetic, and its own docblock carries the measurement.
         *
         * ONE INSTANCE FOR THE WHOLE REQUEST, because it tallies what it refuses so the screen can
         * name it, and only one of the five period arms below runs.
         */
        $reportMoney = ReportCurrencyNarrowing::forStore(OperatorStoreSelection::reportStoreId());
        /*
         * `P04-P2-03` / `P4-F120`. THE COUPON FIGURE'S BASIS, RESOLVED ONCE FOR THE WHOLE REQUEST.
         *
         * OWNER RULING: *"Actual server-calculated monetary discounts are authoritative across
         * orders, reports and customer-facing surfaces."* `orders.coupon_price` is the LINE-LEVEL
         * COMPONENT of the recorded total, not the discount given, so the tile and the series below
         * read `AppliedCouponDiscountPerOrder` -- the same
         * `COALESCE(applied_discount_amount, coupon_discount_amount)` basis `/analytics`' *Coupon
         * discounts given* sums through `App\Support\Metrics\CouponRedemption`. One instance for
         * the whole request, like `$reportMoney` above, because only one period arm runs and the
         * redemption rows are then loaded once per hydrated collection rather than per order.
         */
        $appliedCoupon = AppliedCouponDiscountPerOrder::make();
        /* GAP-1438 residual (ii). THE ITEM-COUNT DISCLOSURE for this handler's JSON/export body --
           see the twin note in `order_reports_chart()`. Tallied once for the whole request; it
           records how many orders the item loop could not read and changes no count. */
        $itemIntegrity = OrderItemCountIntegrity::make();
        if ($request->chart_data == 'last-month') {
            $data = 'last-month';
            /*
             * GAP-223(a), AND THE WORST OF ITS THREE CONSEQUENCES WAS HERE.
             *
             * `$lastMonth` came from the OVERFLOWING `Carbon::now()->subMonth()` while `$lastDayofMonth`
             * below came from the CORRECT `subMonthNoOverflow()`, and the
             * `whereBetween('order_date', [$lastMonth, $lastDayofMonth])` further down pairs the two. On
             * 31 March 2026 that is `['2026-03-03', '2026-02-28']` -- A REVERSED RANGE, matching NO ROW,
             * so `$TotalOrderCount` silently read ZERO. Measured. A figure that reads zero is the one wrong
             * answer a merchant cannot tell apart from a quiet month.
             */
            $period = CalendarPeriod::lastMonth();
            $start = strtotime($period['from']);
            $end = strtotime($period['to']);

            $TotalOrder = Order::newSales()->where('store_id', OperatorStoreSelection::reportStoreId())->whereYear('order_date', date('Y'))->get()->count();
            $customer = Order::newSales()->where('store_id', OperatorStoreSelection::reportStoreId())->whereYear('order_date', date('Y'))->get()->count();
            $customer_total = Customer::where('store_id', OperatorStoreSelection::reportStoreId())->where('regiester_date', '!=', NULL)->whereYear('regiester_date', date('Y'))->get()->count();
            $totaluser = 0;
            $guest = '';

            // GAP-223(a): the loop bound comes from the one `$period`, as the window does. The
            // reversed-range `whereBetween` that comment described is now GONE rather than merely
            // correct: the count below is the size of `$orders`, so there is no second window to
            // reverse, and `$lastMonth`/`$lastDayofMonth` -- whose only reader it was -- are gone
            // with it. Measured equivalent to the old `subMonthNoOverflow()` expression on all
            // 1,827 days of 2024-2028.
            $lastday = $period['days'];

            $orders = Order::newSales();
            $orders->whereDate('order_date', '>=', date('Y-m-01', $start))->whereDate('order_date', '<=', date('Y-m-t', $end))->where('store_id', OperatorStoreSelection::reportStoreId());
            $orders = $orders->get();
            $appliedCoupon->prime($orders);
            $TotalOrder = $orders->count();
            /*
             * ONE SET, COUNTED ONCE. `TotalOrderCount` is the "Total Order" figure this screen shows
             * beside `PurchasedItemTotal`, and every other figure this branch returns is accumulated
             * from `$orders` above. It had its OWN query with its OWN window, and the two disagreed --
             * so the screen reported money that no order on it accounted for. Deriving it from the same
             * count makes them equal by construction rather than by a predicate kept in step by hand.
             */
            $TotalOrderCount = $TotalOrder;

            $totalDuePurchaseorder = 0;
            $OrderTotalArray = [];
            $totalduepurchaseorderArray = [];
            $averageGrossSales = [];
            $PurchasedItemArray = [];
            $totalProductQuantity = 0;
            $PurchasedItemTotal = 0;
            $PurchasedProductItemTotal = 0;
            /* `P05-02`(1). THE FOUR MONEY FIGURES AND THEIR PER-BUCKET SERIES, accumulated by
               `OrderChartMoneySeries` rather than by twelve statements in the loop below. The
               basis is unchanged to the cent -- see that class's docblock, and
               `tests/Feature/Reports/OrderChartMoneyCharacterisationTest` for the pins. */
            $money = OrderChartMoneySeries::summingOrders($reportMoney, $appliedCoupon);
            foreach ($orders as $order) {
                $day = (int) date('j', strtotime((string) $order->order_date)); // Extract day of the month

                /* `P05-05`. THE MONEY IS NARROWED TO THE STORE'S CURRENCY AND THE ORDER COUNT
                   BELOW IS NOT: a count has no denomination, so narrowing it would under-report
                   how much the store sold -- a different and worse defect than adding two
                   currencies together. `OrderChartMoneySeries::accumulate()` makes that decision
                   exactly once per order, because `accepts()` tallies what it refuses. */
                $money->accumulate($order, $day);
                /* GAP-1438 residual (ii): one count per order, beside the money tally above. */
                $itemIntegrity->observe($order);

                $OrderTotalArray[$day][] = 1;
                $products = OrderProductLines::of($order);
                foreach ($products as $product) {
                    $totalProductQuantity = intval($product['qty'] ?? 0);
                    $PurchasedItemArray[$day][] = $totalProductQuantity;
                    $PurchasedItemTotal += $totalProductQuantity;
                    $PurchasedProductItemTotal += $totalProductQuantity;
                }
            }

            /* `P05-02`(1). THE FOUR SUMMARY FIGURES THE CARD PRINTS, read from the accumulator
               instead of being added up by four statements inside the loop above. */
            $TotalgrossSale = $money->totalGross();
            $TotalNetSale = $money->totalNet();
            $TotalCouponAmount = $money->totalCoupon();
            $TotalShippingCharge = $money->totalShipping();

            for ($i = 1; $i <= $lastday; $i++) {
                $GrossSaleTotal[] = $money->gross($i);
                $NetSaleTotal[] = $money->net($i);
                $ShippingTotal[] = $money->shipping($i);
                $CouponTotal[] = $money->coupon($i);

                $averageGrossSales[] = $money->averageGross($i);
                $averageNetSales[] = $money->averageNet($i);
            }

            $monthList = $month = $this->getLastMonthDatesFormatted();
        } elseif ($request->chart_data == 'this-month') {

            $guest = Order::newSales()->where('store_id', OperatorStoreSelection::reportStoreId())->where('is_guest', '=', 1)->whereYear('order_date', date('Y'))->whereMonth('order_date', date('m'))->get()->count();
            $customer = Order::newSales()->where('store_id', OperatorStoreSelection::reportStoreId())->where('is_guest', '=', 0)->whereYear('order_date', date('Y'))->whereMonth('order_date', date('m'))->get()->count();
            $customer_total = Customer::where('store_id', OperatorStoreSelection::reportStoreId())->where('regiester_date', '!=', NULL)->whereYear('regiester_date', date('Y'))->get()->count();
            $totaluser = 0;
            $guest = '';
            $start = strtotime(date('Y-m-01'));
            $end = strtotime(date('Y-m-t'));
            $day = (int) date('j', strtotime($end));

            $orders = Order::newSales();
            $orders->whereDate('order_date', '>=', date('Y-m-01', $start))->whereDate('order_date', '<=', date('Y-m-t', $end))->where('store_id', OperatorStoreSelection::reportStoreId());
            $orders = $orders->get();
            $appliedCoupon->prime($orders);
            $TotalOrder = $orders->count();

            /*
             * ONE SET, COUNTED ONCE. `TotalOrderCount` is the "Total Order" figure this screen shows
             * beside `PurchasedItemTotal`, and every other figure this branch returns is accumulated
             * from `$orders` above. It had its OWN query with its OWN window, and the two disagreed --
             * so the screen reported money that no order on it accounted for. Deriving it from the same
             * count makes them equal by construction rather than by a predicate kept in step by hand.
             */
            /*
             * AND THIS ONE HAD NO YEAR PREDICATE AT ALL -- `whereMonth('order_date', date('m'))`
             * alone, so the figure counted the same calendar month of EVERY year the store has
             * traded. A store in its second December reported twice the orders behind one
             * December's money.
             */
            $TotalOrderCount = $TotalOrder;

            $totalDuePurchaseorder = 0;
            $OrderTotalArray = [];
            $totalduepurchaseorderArray = [];
            $averageGrossSales = [];
            $PurchasedItemArray = [];
            $totalProductQuantity = 0;
            $PurchasedItemTotal = 0;
            $PurchasedProductItemTotal = 0;
            /* `P05-02`(1). THE FOUR MONEY FIGURES AND THEIR PER-BUCKET SERIES, accumulated by
               `OrderChartMoneySeries` rather than by twelve statements in the loop below. The
               basis is unchanged to the cent -- see that class's docblock, and
               `tests/Feature/Reports/OrderChartMoneyCharacterisationTest` for the pins. */
            $money = OrderChartMoneySeries::summingOrders($reportMoney, $appliedCoupon);

            foreach ($orders as $order) {
                $day = (int) date('j', strtotime((string) $order->order_date));
                /* `P05-05`. THE MONEY IS NARROWED TO THE STORE'S CURRENCY AND THE ORDER COUNT
                   BELOW IS NOT: a count has no denomination, so narrowing it would under-report
                   how much the store sold -- a different and worse defect than adding two
                   currencies together. `OrderChartMoneySeries::accumulate()` makes that decision
                   exactly once per order, because `accepts()` tallies what it refuses. */
                $money->accumulate($order, $day);
                /* GAP-1438 residual (ii): one count per order, beside the money tally above. */
                $itemIntegrity->observe($order);

                $OrderTotalArray[$day][] = 1;
                $products = OrderProductLines::of($order);
                foreach ($products as $product) {
                    $totalProductQuantity = intval($product['qty'] ?? 0);
                    $PurchasedItemArray[$day][] = $totalProductQuantity;
                    $PurchasedItemTotal += $totalProductQuantity;
                    $PurchasedProductItemTotal += $totalProductQuantity;
                }
            }

            /* `P05-02`(1). THE FOUR SUMMARY FIGURES THE CARD PRINTS, read from the accumulator
               instead of being added up by four statements inside the loop above. */
            $TotalgrossSale = $money->totalGross();
            $TotalNetSale = $money->totalNet();
            $TotalCouponAmount = $money->totalCoupon();
            $TotalShippingCharge = $money->totalShipping();
            $lastDayofMonth = Carbon::now()->endOfMonth()->toDateString();
            $lastday = date('j', strtotime($lastDayofMonth));

            for ($i = 1; $i <= $lastday; $i++) {
                $GrossSaleTotal[] = $money->gross($i);
                $NetSaleTotal[] = $money->net($i);
                $ShippingTotal[] = $money->shipping($i);
                $CouponTotal[] = $money->coupon($i);

                $averageGrossSales[] = $money->averageGross($i);
                $averageNetSales[] = $money->averageNet($i);
            }
            $monthList = $month = $this->getCurrentMonthDates();
        } elseif ($request->chart_data == 'seven-day') {
            $startDate = now()->subDays(6);

            /*
             * THE DONUT'S COUNT IS THE SUM OF THE SEVEN BARS, assigned after the loop below.
             *
             * It was a ROLLING DATETIME window of its own -- `order_date >= now()->subDays(6)`
             * and `<= now()` -- while the loop that builds all seven bars and every money
             * series walks seven CALENDAR days. The two disagreed in both directions: an order
             * placed on the earliest of those days before the current clock time was in the
             * bars and not in the count, and anything stamped later today was in the bars and
             * not in the count either. Measured: two 100.00 orders, one at the start of day
             * one, reported 200.00 of gross sale against a count of ZERO.
             */
            $TotalOrder = 0;
            $totalDuePurchaseorder = 0;
            $OrderTotalArray = [];
            $totalduepurchaseorderArray = [];
            $averageGrossSales = [];
            $PurchasedItemArray = [];
            $totalProductQuantity = 0;
            $PurchasedItemTotal = 0;
            $PurchasedProductItemTotal = 0;
            /*
             * `P05-02`(1). THIS ARM'S FOUR MONEY FIGURES, AND ITS TOTALS, LIVE IN THE ACCUMULATOR.
             *
             * `summingBuckets()` is the association this arm ALREADY used -- each date totalled,
             * then the seven dates added up -- and not a style choice: `OrderChartMoneySeries`'
             * docblock carries the measurement showing that is a different float from summing
             * order by order. The basis is unchanged to the cent.
             */
            $money = OrderChartMoneySeries::summingBuckets($reportMoney, $appliedCoupon);

            $monthList = [];
            $previous_week = strtotime("-1 week +1 day");

            for ($i = 0; $i <= 7 - 1; $i++) {
                $date = date('Y-m-d', $previous_week);
                $previous_week = strtotime(date('Y-m-d', $previous_week) . " +1 day");
                $monthList[] = __(date('d-M', strtotime($date)));

                $ordersForDate = Order::newSales()->whereDate('order_date', $date)                    
                    ->where('store_id', OperatorStoreSelection::reportStoreId())
                    ->get();
                $appliedCoupon->prime($ordersForDate);
                $TotalOrder += $ordersForDate->count();

                $totalPurchasedItemsForDate = 0;

                /*
                 * `P05-05`. THIS DATE'S FOUR MONEY FIGURES COME FROM THE ROWS THIS LOOP ALREADY
                 * HOLDS, instead of from eight further `->get()->sum()` queries.
                 *
                 * THE CORRECTNESS REASON COMES FIRST: the currency decision is per ORDER, and a
                 * `->sum('final_price')` over a freshly built query cannot make it without
                 * re-reading the same rows a ninth time. `ReportCurrencyNarrowing::accepts()` must
                 * also be called exactly once per order, because it tallies what it refuses so the
                 * screen can name the money it left out -- which is why `accumulate()` calls it
                 * rather than this loop.
                 *
                 * THE SECOND REASON IS THAT THE EIGHT QUERIES PER DATE WERE 56 PER REQUEST, every
                 * one re-selecting rows already in memory under the SAME predicates as
                 * `$ordersForDate`.
                 *
                 * `P05-02`(1) then moved the five per-date scalars that stood here onto
                 * `OrderChartMoneySeries`, which keys them by `$date`. The additions are the same
                 * additions over the same rows in the same order, and the ten (handler, arm)
                 * figures are pinned to the cent by `OrderChartMoneyCharacterisationTest`.
                 */
                foreach ($ordersForDate as $order) {
                    $products = OrderProductLines::of($order);

                    $totalProductQuantity = array_reduce($products, function ($carry, $product) {
                        return $carry + intval($product['qty'] ?? 0);
                    }, 0);
                    $PurchasedItemTotal += $totalProductQuantity;
                    $PurchasedProductItemTotal += $totalProductQuantity;

                    /* A COUNT IS NOT DENOMINATED, so the item tallies above stay outside the
                       accumulator and only the money goes into it. Narrowing a count would
                       under-report how much the store sold -- a worse defect than the one
                       `ReportCurrencyNarrowing` fixes. */
                    $money->accumulate($order, $date);
                    /* GAP-1438 residual (ii): one count per order, beside the money tally above. */
                    $itemIntegrity->observe($order);
                }

                /* `$ordersForDate`'s OWN COUNT. The query this replaced carried the identical
                   predicates over rows already in memory. */
                $totalOrdersForDate = $ordersForDate->count();

                $GrossSaleTotal[] = $money->gross($date);
                $NetSaleTotal[] = $money->net($date);
                $CouponTotal[] = $money->coupon($date);
                $ShippingTotal[] = $money->shipping($date);

                /*
                 * THE AVERAGE DIVIDES BY THE ORDERS THE TOTAL IS DENOMINATED IN, not by every order
                 * of the date. A USD total over a count that includes EUR orders is a per-order
                 * figure for neither currency. For a single-currency store the two counts are
                 * equal, so this arm's existing pins do not move.
                 */
                $averageGrossSales[] = $money->averageGross($date);
                $averageNetSales[] = $money->averageNet($date);

            }

            /* `P05-02`(1). THE FOUR SUMMARY FIGURES, summed BUCKET BY BUCKET -- the association
               the four `$Total* += $*ForDate` statements that stood inside this loop used. */
            $TotalgrossSale = $money->totalGross();
            $TotalNetSale = $money->totalNet();
            $TotalCouponAmount = $money->totalCoupon();
            $TotalShippingCharge = $money->totalShipping();

            /* The seven bars, counted once -- see the note where this used to be queried. */
            $TotalOrderCount = $TotalOrder;
        } elseif ($request->chart_data == 'year') {
            $TotalOrder = Order::newSales()->where('store_id', OperatorStoreSelection::reportStoreId())->whereYear('order_date', date('Y'))->get()->count();

            $orders = Order::newSales();
            $start = strtotime(date('Y-01'));
            $end = strtotime(date('Y-12'));
            $orders->whereDate('order_date', '>=', date('Y-m-01', $start))->whereDate('order_date', '<=', date('Y-m-t', $end))->where('store_id', OperatorStoreSelection::reportStoreId());
            $orders = $orders->get();
            $appliedCoupon->prime($orders);
            /*
             * ONE SET, COUNTED ONCE. `TotalOrderCount` is the "Total Order" figure this screen shows
             * beside `PurchasedItemTotal`, and every other figure this branch returns is accumulated
             * from `$orders` above. It had its OWN query with its OWN window, and the two disagreed --
             * so the screen reported money that no order on it accounted for. Deriving it from the same
             * count makes them equal by construction rather than by a predicate kept in step by hand.
             */
            $TotalOrderCount = $orders->count();

            $totalgrossSale = 0;
            $totalDuePurchaseorder = 0;
            $OrderTotalArray = [];
            $totalduepurchaseorderArray = [];
            $averageGrossSales = [];
            $PurchasedItemArray = [];
            $PurchasedItemTotal = 0;
            $PurchasedProductItemTotal = 0;
            /* `P05-02`(1). THE FOUR MONEY FIGURES AND THEIR PER-BUCKET SERIES, accumulated by
               `OrderChartMoneySeries` rather than by twelve statements in the loop below. The
               basis is unchanged to the cent -- see that class's docblock, and
               `tests/Feature/Reports/OrderChartMoneyCharacterisationTest` for the pins. */
            $money = OrderChartMoneySeries::summingOrders($reportMoney, $appliedCoupon);

            foreach ($orders as $order) {
                /* `P05-05`. THE MONEY IS NARROWED TO THE STORE'S CURRENCY AND THE ORDER COUNT
                   BELOW IS NOT: a count has no denomination, so narrowing it would under-report
                   how much the store sold -- a different and worse defect than adding two
                   currencies together. `OrderChartMoneySeries::accumulate()` makes that decision
                   exactly once per order, because `accepts()` tallies what it refuses. */
                $money->accumulate($order, self::monthOf($order->order_date));
                /* GAP-1438 residual (ii): one count per order, beside the money tally above. */
                $itemIntegrity->observe($order);

                $OrderTotalArray[self::monthOf($order->order_date)][] = 1;
                $products = OrderProductLines::of($order);
                foreach ($products as $product) {
                    $totalProductQuantity = intval($product['qty'] ?? 0);
                    $PurchasedItemArray[self::monthOf($order->order_date)][] = $totalProductQuantity;
                    $PurchasedItemTotal += $totalProductQuantity;
                    $PurchasedProductItemTotal += $totalProductQuantity;
                }
            }

            /* `P05-02`(1). THE FOUR SUMMARY FIGURES THE CARD PRINTS, read from the accumulator
               instead of being added up by four statements inside the loop above. */
            $TotalgrossSale = $money->totalGross();
            $TotalNetSale = $money->totalNet();
            $TotalCouponAmount = $money->totalCoupon();
            $TotalShippingCharge = $money->totalShipping();
            for ($i = 1; $i <= 12; $i++) {

                $GrossSaleTotal[] = $money->gross($i);
                $NetSaleTotal[] = $money->net($i);
                $ShippingTotal[] = $money->shipping($i);
                $CouponTotal[] = $money->coupon($i);

                $averageGrossSales[] = $money->averageGross($i);
                $averageNetSales[] = $money->averageNet($i);
            }
            $monthList = $month = $this->yearMonth();
        } else {
            /*
             * GAP-1431. ONE CALL FOR THE BOUNDS AND THE LABEL. This arm used to be a bare
             * `date('Y-m-d', strtotime($request->Date))` pair, which carried three defects:
             * `strtotime(array)` is a PHP 8 TypeError (HTTP 500 on all five routes that read
             * `Date`), a range of more than two parts assigned variable names the query below
             * does not read (HTTP 500 on three of the five -- the 3-versus-2 split is what
             * proved the cause), and an absent or unparseable value gave `date('Y-m-d', false)`,
             * a window on 1 January 1970, under a card labelled "Today". All three measured
             * 2026-12-17 against the live routes. `CalendarPeriod::pickedDays()` carries the
             * full account and is the same expression `chartPeriodLabels()` names the window
             * with, so the two cannot disagree again.
             */
            $pickedWindow = CalendarPeriod::pickedDays($request->input('Date'));
            $form_date = $pickedWindow['from'];
            $to_date = $pickedWindow['to'];

            $orders = Order::newSales();
            $orders->whereDate('order_date', '>=', $form_date)->whereDate('order_date', '<=', $to_date)->where('store_id', OperatorStoreSelection::reportStoreId());
            $orders = $orders->get();
            $appliedCoupon->prime($orders);
            $TotalOrder = $orders->count();

            /* `$guests` stood here: assigned, never read, and the fourth un-narrowed query in
               this branch. Removed rather than narrowed -- a dead query cannot be kept in step
               with anything, and leaving it would make this method's docblock false again the
               next time somebody censuses it. */

            $register_customer = Customer::query();
            $register_customer->whereDate('regiester_date', '>=', $form_date)
                ->whereDate('regiester_date', '<=', $to_date)->where('store_id', OperatorStoreSelection::reportStoreId())->where('regiester_date', '!=', NULL);
            $register_customer = $register_customer->get();

            $new_guest = Customer::query();
            $new_guest->whereDate('last_active', '>=', $form_date)
                ->whereDate('last_active', '<=', $to_date)->where('store_id', OperatorStoreSelection::reportStoreId())->where('regiester_date', '=', NULL);
            $new_guest = $new_guest->get();


            /*
             * ONE SET, COUNTED ONCE. `TotalOrderCount` is the "Total Order" figure this screen shows
             * beside `PurchasedItemTotal`, and every other figure this branch returns is accumulated
             * from `$orders` above. It had its OWN query with its OWN window, and the two disagreed --
             * so the screen reported money that no order on it accounted for. Deriving it from the same
             * count makes them equal by construction rather than by a predicate kept in step by hand.
             */
            $TotalOrderCount = $TotalOrder;

            $totalDuePurchaseorder = 0;
            $OrderTotalArray = [];
            $totalduepurchaseorderArray = [];
            $averageGrossSales = [];
            $PurchasedItemArray = [];
            $totalProductQuantity = 0;
            $PurchasedItemTotal = 0;
            $PurchasedProductItemTotal = 0;
            /* `P05-02`(1). THE FOUR MONEY FIGURES AND THEIR PER-BUCKET SERIES, accumulated by
               `OrderChartMoneySeries` rather than by twelve statements in the loop below. The
               basis is unchanged to the cent -- see that class's docblock, and
               `tests/Feature/Reports/OrderChartMoneyCharacterisationTest` for the pins. */
            $money = OrderChartMoneySeries::summingOrders($reportMoney, $appliedCoupon);

            $monthLists = Order::newSales()->whereDate('order_date', '>=', $form_date)
                ->whereDate('order_date', '<=', $to_date)->where('store_id', OperatorStoreSelection::reportStoreId());
            $monthLists = $monthLists->get();

            foreach ($monthLists as $monthLists_date) {
                $data[] = date('y-n-j', strtotime($monthLists_date->order_date));
                $data_month[] = date('Y-m-d', strtotime($monthLists_date->order_date));
            }
            if (!empty($data) && is_array($data)) {
                $List = array_values(array_unique($data));
                $monthList_data = $List;
                $List_month = array_values(array_unique($data_month));
                $monthList = $List_month;
            } else {
                $List = [];
                $monthList_data = [];
                $data_month[] = date('y-n-j');
                $List_month = array_values(array_unique($data_month));
                $monthList = $List_month;
            }

            foreach ($orders as $order) {
                $day = date('y-n-j', strtotime((string) $order->order_date));
                $userTotalArray[$day][] = date('y-n-j', strtotime($order->order_date));

                /* `P05-05`. THE MONEY IS NARROWED TO THE STORE'S CURRENCY AND THE ORDER COUNT
                   BELOW IS NOT: a count has no denomination, so narrowing it would under-report
                   how much the store sold -- a different and worse defect than adding two
                   currencies together. `OrderChartMoneySeries::accumulate()` makes that decision
                   exactly once per order, because `accepts()` tallies what it refuses. */
                $money->accumulate($order, $day);
                /* GAP-1438 residual (ii): one count per order, beside the money tally above. */
                $itemIntegrity->observe($order);

                $OrderTotalArray[$day][] = 1;
                $products = OrderProductLines::of($order);
                foreach ($products as $product) {
                    $totalProductQuantity = intval($product['qty'] ?? 0);
                    $PurchasedItemTotal += $totalProductQuantity;
                    $PurchasedProductItemTotal += $totalProductQuantity;
                }
            }

            /* `P05-02`(1). THE FOUR SUMMARY FIGURES THE CARD PRINTS, read from the accumulator
               instead of being added up by four statements inside the loop above. */
            $TotalgrossSale = $money->totalGross();
            $TotalNetSale = $money->totalNet();
            $TotalCouponAmount = $money->totalCoupon();
            $TotalShippingCharge = $money->totalShipping();

            if (!empty($data) && is_array($data)) {
                foreach ($monthList_data as $month) {
                    $GrossSaleTotal[] = $money->gross($month);
                    $NetSaleTotal[] = $money->net($month);
                    $ShippingTotal[] = $money->shipping($month);
                    $CouponTotal[] = $money->coupon($month);

                    $averageGrossSales[] = $money->averageGross($month);
                    $averageNetSales[] = $money->averageNet($month);
                }
            } else {
                $month = date('y-n-j');
                $GrossSaleTotal[] = $money->gross($month);
                $NetSaleTotal[] = $money->net($month);
                $ShippingTotal[] = $money->shipping($month);
                $CouponTotal[] = $money->coupon($month);

                $averageGrossSales[] = $money->averageGross($month);
                $averageNetSales[] = $money->averageNet($month);
            }
        }

        $html = '';
        [$periodLabel] = $this->chartPeriodLabels($request);

        /*
         * P5-R7-B. THE LEDGER TILE IS COMPUTED ONCE AND GOES TO BOTH PLACES.
         *
         * It used to be computed INSIDE the `view(...)` argument list, so it reached the browser's
         * HTML and nothing else. The export replays the SESSION, so "Payments received" -- the
         * ledger figure ANA-005 put on this screen, and the largest thing these reports have to
         * say about money -- could not reach the downloaded file at all. A merchant reading the
         * page saw what customers paid; the spreadsheet had only what they were asked to pay.
         *
         * Hoisting it also stops the tile being computed twice if a later edit adds a second
         * reader: `salesCollectionTile()` runs the ledger query through `FinanceLedgerFigures`.
         */
        $collection = $this->salesCollectionTile($request, $periodLabel);

        $html = view('reports.order_bar_chart_data', compact(
            'TotalOrder', 'PurchasedProductItemTotal', 'TotalgrossSale', 'currency',
            'TotalNetSale', 'TotalCouponAmount', 'TotalShippingCharge', 'periodLabel'
        ) + [
            'collection' => $collection,
            /*
             * `P05-05`. THE DISCLOSURE TRAVELS WITH THE FIGURES.
             *
             * A figure that silently EXCLUDES money is the mirror of one that silently adds
             * incommensurable units: the merchant sees a smaller number and has no way to learn
             * why. `_sales_stats` appends this to the four money tiles' own hints, so the sentence
             * sits beside the figure it qualifies rather than somewhere else on the page, and it is
             * '' when there is nothing to disclose.
             */
            'moneyNote' => $reportMoney->note(),
            /* GAP-1438 residual (ii): the item-count disclosure beside the money one, '' when clean. */
            'itemCountNote' => $itemIntegrity->note(),
            'labels' => $monthList ?? [],
            'grossSeries' => $GrossSaleTotal ?? [],
            'netSeries' => $NetSaleTotal ?? [],
            'orderSeries' => $TotalOrderCount ?? [],
            'itemSeries' => $PurchasedItemTotal ?? [],
        ])->render();

        $return['html'] = $html;

        $return['TotalOrderCount'] = $TotalOrderCount;
        $return['NetSaleTotal'] = $NetSaleTotal;
        $return['AverageNetSales'] = $averageNetSales;
        $return['GrossSaleTotal'] = $GrossSaleTotal;
        $return['AverageGrossSales'] = $averageGrossSales;
        $return['PurchasedItemTotal'] = $PurchasedItemTotal;
        $return['ShippingTotal'] = $ShippingTotal;
        $return['CouponTotal'] = $CouponTotal;
        $return['monthList'] = $monthList;
        /* `P05-05`. THE EXPORT REPLAYS THE SESSION, so the currency disclosure has to be IN it --
           Phase 05's rule is that a downloaded file carries the same caveats as the screen it came
           from, and a file whose money column silently excludes a currency is the clearest case of
           that rule there is. `order_report_export()` and `order_bar_report_export()` append it to
           the disclosure cell they already build from `ReportFigureNote`. */
        $return['currencyNote'] = $reportMoney->note();
        /* GAP-1438 residual (ii): the export replays this, so the item-count caveat travels with it. */
        $return['itemCountNote'] = $itemIntegrity->note();
        /* The export replays this, so the ledger figure has to be IN it. Null stays null:
           `salesCollectionTile()` answers null for "the question cannot be asked" -- no
           store chosen, or a window the report cannot express -- and that is not zero.

           THE STORE IS RECORDED BESIDE IT (review finding 1). `changeStore()` moves
           `users.current_store` and clears no session key, so a merchant who owns two stores can
           seed this for store A, switch to B and export -- and the export handler trusts the
           session completely. Same-tenant, so misattribution rather than disclosure, but a file
           the merchant believes is B's carrying A's money is still wrong. Scoped to the figure
           this slice added; the nine order-derived series have the same shape and are a separate
           disposition. */
        $return['collection'] = $collection;
        $return['collection_store_id'] = OperatorStoreSelection::reportStoreId();

        Session::put('order_bar_chart_report', $return);

        return response()->json($return);
    }

    public function StockReport(Request $request)
    {
        $stock_active_tab = session()->get('stock_active_tab');

        if (empty($stock_active_tab)) {
            $stock_active_tab = 'pills-low-stock-tab';
        }

        return view('reports.stock_report', compact('stock_active_tab'));
    }


    public function OrderSaleProductReport(Request $request)
    {
        $store_id = getStoreById(OperatorStoreSelection::reportStoreId());
        $products = Product::where('store_id', OperatorStoreSelection::reportStoreId())->pluck('name', 'id');
        return view('reports.sale_by_product', compact('products'));
    }


    /**
     * SALES BY PRODUCT — order value and units per period.
     *
     * P5-R7-A REWROTE THE ARITHMETIC OF ALL FIVE PERIOD ARMS. What they did before:
     *
     *   - `$totalNetSales += (float) ($product['final_price']);` with no reference to
     *     `orders.currency_code` anywhere in the handler, so a store that had taken 25 EUR and
     *     90 USD was shown `115.00` behind one symbol -- not a quantity of either currency.
     *     `DimensionPeriodRevenue` carries the rule and ANA-TOP's reasoning for it: the store's
     *     own currency is totalled, unrecorded-currency orders are folded in and disclosed,
     *     other currencies are LISTED and never added.
     *   - Looped `Order::where(...)->get()` ONCE PER SELECTED PRODUCT PER DAY. A store with 80
     *     products over a 31-day month issued 2,480 queries to draw one chart; it is now one
     *     query per arm plus one scoped product lookup.
     *   - Read `$request->selectedProducts` straight into the loop. GAP-223(b) put every
     *     category and brand selection through `reportSelectionWithinCurrentStore()` and this
     *     handler was not in that change, so naming another tenant's product id in the query
     *     string counted that product's money into this report. CLAUDE.md's standing rule is
     *     that a predicate built from caller-supplied input is not a tenant check.
     *   - Diverged between arms over an EMPTY selection: `this-month`, `last-month` and `year`
     *     defaulted to the store's own products, while `seven-day` and the date range summed
     *     EVERY line of every order with no product filter at all -- so the same screen gave
     *     different totals for overlapping windows depending on which button was pressed. All
     *     five now resolve the selection once, before the branch.
     *
     * THE TWO `selectRaw` CONSTRUCTS ARE GONE, AND THAT IS WHY THIS HANDLER IS NOW TESTABLE.
     * `last-month` and the date-range arm each carried `DATE(order_date), MONTH(order_date)` in a
     * `selectRaw`; SQLite implements neither, so under the suite both answered HTTP 500 before any
     * arithmetic ran -- CLAUDE.md's standing warning about this controller, and the reason two of
     * its five arms had never been driven by a test. Nothing read `month`, and `DATE` is replaced
     * by reading `order_date` in PHP, so all five arms are now reachable and all five are driven.
     */
    public function order_product_reports(Request $request)
    {
        $store_id = getStoreById(OperatorStoreSelection::reportStoreId());
        $reportStoreId = (int) OperatorStoreSelection::reportStoreId();
        /*
         * F6 (independent review). NO SYMBOL AT ALL WHEN NO STORE IS SELECTED.
         *
         * `GetValueByName('CURRENCY')` with no store id resolves `getCurrentStore() ?: getRouteStoreId()`,
         * and `helper.php:873-874` hard-codes the literal 1 for `type == 'super admin'` with an empty
         * `current_store`. So for a storeless operator `$reportStoreId` is 0 while the symbol would be
         * STORE 1's -- another merchant's setting, against a figure that is not theirs.
         *
         * It is not printed today: `configuredCodeFor(0)` refuses by its own guard, so
         * `$figureCurrencyIsConfigured` is false and the view takes the `MoneyText::amount()` branch.
         * But that control is a ternary in a Blade two files away from this value, and anyone
         * simplifying it back to `$currency . number_format(...)` re-opens the leak. Passing 0 to the
         * helper does NOT help -- `!empty(0)` is false, so it falls back to `getCurrentStore()` again.
         */
        $currency = $reportStoreId === 0 ? '' : Utility::GetValueByName('CURRENCY');

        /*
         * ONE SELECTION FOR ALL FIVE ARMS, narrowed to this store before any of them runs.
         *
         * `empty()` AND NOT `??`, for the reason P5-3h recorded on the brand handler:
         * `reportSelectionWithinCurrentStore()` returns its argument UNCHANGED when that argument
         * is empty, so `''` and `[]` both have to reach the default. When the caller DID name ids
         * and none of them is ours the guard returns an empty COLLECTION, which `empty()` is
         * false for -- so the report stays empty rather than silently widening to every product
         * the store owns. That is the fail-closed direction and it is deliberate.
         */
        $selectedProducts = $this->reportSelectionWithinCurrentStore(Product::class, $request->selectedProducts);

        if (empty($selectedProducts)) {
            $selectedProducts = Product::where('store_id', $reportStoreId)->pluck('id');
        }

        /* `flatten()` FIRST -- F5 (independent review). A query string can nest arrays
           (`selectedProducts[][]=5`), and `(int) ['5']` is 1 with NO warning in PHP 8, so a nested
           value silently became "product id 1". Only the operator can still reach this, because
           `reportSelectionWithinCurrentStore()` already flattens for every other principal -- and
           it documents this exact hazard eight lines from where it does so. */
        $productIds = collect($selectedProducts)
            ->flatten()
            ->map(static fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($request->chart_data == 'last-month') {
            /* `CalendarPeriod::lastMonth()` and not `Carbon::now()->subMonth()`: GAP-223(a)
               measured the latter producing 31 labels headed "February" on 31 March. */
            $period = CalendarPeriod::lastMonth();
            $bucketCount = (int) $period['days'];

            $orders = Order::where('store_id', $reportStoreId)
                ->whereYear('order_date', date('Y', strtotime($period['from'])))
                ->whereMonth('order_date', date('m', strtotime($period['from'])))
                ->get();

            $revenue = DimensionPeriodRevenue::forOrders(
                $reportStoreId,
                DimensionPeriodRevenue::PRODUCT,
                $orders,
                $bucketCount,
                fn ($order) => (int) date('j', strtotime((string) $order->order_date)) - 1
            );

            $monthList = $month = $this->getLastMonthDatesFormatted();
        } elseif ($request->chart_data == 'this-month') {
            /* `date('t')` AND NOT `cal_days_in_month()` -- F1 (independent review). The latter
               needs PHP's `calendar` extension, which `composer.json` does not require and CI's
               explicit extension list does not install; the official `php:8.3-*` images do not
               enable it. It was pre-existing and appeared TWICE in this handler (the review called
               it new, which is wrong -- `git show HEAD` has two), so this removes the dependency
               from the file rather than introducing one. `date('t')` is the idiom this controller
               already uses at :638. */
            $bucketCount = (int) date('t');

            $orders = Order::where('store_id', $reportStoreId)
                ->whereYear('order_date', (int) date('Y'))
                ->whereMonth('order_date', (int) date('n'))
                ->get();

            $revenue = DimensionPeriodRevenue::forOrders(
                $reportStoreId,
                DimensionPeriodRevenue::PRODUCT,
                $orders,
                $bucketCount,
                fn ($order) => (int) date('j', strtotime((string) $order->order_date)) - 1
            );

            $monthList = $month = $this->getCurrentMonthDates();
        } elseif ($request->chart_data == 'seven-day') {
            $bucketCount = 7;
            $monthList = [];
            $dayKeys = [];

            /* Labels run OLDEST FIRST -- index 0 is six days ago -- and the bucket index must run
               the same way. The brand seven-day arm shipped a chart whose money was one week out
               of step with its own labels because the two ran in opposite directions; the day key
               list is what keeps them aligned here rather than arithmetic that can be inverted. */
            for ($i = 6; $i >= 0; $i--) {
                $day = date('Y-m-d', strtotime("-$i days"));
                $dayKeys[$day] = count($dayKeys);
                $monthList[] = date('d-M', strtotime($day));
            }

            $orders = Order::where('store_id', $reportStoreId)
                ->whereBetween('order_date', [
                    date('Y-m-d 00:00:00', strtotime('-6 days')),
                    date('Y-m-d 23:59:59'),
                ])
                ->get();

            $revenue = DimensionPeriodRevenue::forOrders(
                $reportStoreId,
                DimensionPeriodRevenue::PRODUCT,
                $orders,
                $bucketCount,
                fn ($order) => $dayKeys[date('Y-m-d', strtotime((string) $order->order_date))] ?? null
            );

            $month = $monthList;
        } elseif ($request->chart_data == 'year') {
            $bucketCount = 12;

            /* `whereYear` replaces the old pair of string bounds per month. Those were
               `date('Y-m-01')` and `date('Y-m-t')` -- DATE strings compared against a `dateTime`
               column with `<=`, so an order placed after 00:00:00 on the last day of any month
               fell outside its own month. That is the GAP-223(a) boundary shape, and it was live
               on twelve bounds here. */
            $orders = Order::where('store_id', $reportStoreId)
                ->whereYear('order_date', (int) date('Y'))
                ->get();

            $revenue = DimensionPeriodRevenue::forOrders(
                $reportStoreId,
                DimensionPeriodRevenue::PRODUCT,
                $orders,
                $bucketCount,
                fn ($order) => (int) date('n', strtotime((string) $order->order_date)) - 1
            );

            $monthList = $month = $this->yearMonth();
        } else {
            /*
             * GAP-1431. F2's NOTE IS KEPT BELOW BECAUSE ITS FIX IS WHAT HID THIS ARM FROM THE
             * SWEEP THAT REPAIRED THE OTHER FIVE.
             *
             * F2 (independent review) correctly replaced `(string) $request->Date` here with
             * `input()` plus an `is_string()` test, which closes the array-shaped 500. What it
             * could not close -- because it was not the defect under review -- is the empty
             * string that guard produces: `strtotime('')` is `false`, `date('Y-m-d', false)` is
             * **1 January 1970**, and `chartPeriodLabels()` meanwhile labels the same card
             * "Today (<d M Y>)". So this arm answered 200 with a card named for today over a
             * window in 1970.
             *
             * AND IT SURVIVED GAP-1431's FIRST PASS FOR THE SAME REASON THE CAST SURVIVED THE
             * CENSUS BEFORE IT: that pass searched for `strtotime($request->Date)` and rewired
             * the five arms that spelled it that way. This one had already been rewritten to
             * `$request->input('Date')`, so it matched nothing and kept the half of the defect
             * F2 had not been asked about -- a five-route list being a dangerous-spellings list
             * wearing a safe-set costume, one layer deeper than the citation it replaced.
             * Measured 2026-12-17 on the live route: `monthList` was `["1-jan"]` with no query
             * and `["17-dec"]` with today spelled out, while the TABLE COUNT was 1 in both -- so
             * the instrument that caught the other five is blind here, and the census below
             * (`CalendarPeriodIsTheOnlyDateReaderTest`) is keyed on the SAFE set for that reason.
             */
            $pickedWindow = CalendarPeriod::pickedDays($request->input('Date'));
            $from_date = $pickedWindow['from'];
            $to_date = $pickedWindow['to'];

            $monthList = [];
            $dayKeys = [];

            $interval = new \DateInterval('P1D');
            $startDate = new \DateTime($from_date);
            $endDate = new \DateTime($to_date);
            $periodDays = new \DatePeriod($startDate, $interval, $endDate->modify('+1 day'));

            foreach ($periodDays as $date) {
                $dayKeys[$date->format('Y-m-d')] = count($dayKeys);
                $monthList[] = strtolower($date->format('j-M'));
            }

            $bucketCount = max(1, count($dayKeys));

            /* `whereDate` on both ends, so the last day of the range includes its own afternoon --
               the same boundary the year arm above was losing. */
            $orders = Order::where('store_id', $reportStoreId)
                ->whereDate('order_date', '>=', $from_date)
                ->whereDate('order_date', '<=', $to_date)
                ->get();

            $revenue = DimensionPeriodRevenue::forOrders(
                $reportStoreId,
                DimensionPeriodRevenue::PRODUCT,
                $orders,
                $bucketCount,
                fn ($order) => $dayKeys[date('Y-m-d', strtotime((string) $order->order_date))] ?? null
            );

            $month = $monthList;
        }

        /*
         * THE FIGURES ARE DERIVED IN EXACTLY ONE PLACE, which is what stops the five arms drifting
         * apart again -- every defect above existed in some arms and not others.
         */
        $NetSaleTotal = $revenue->aggregateSeries($productIds);
        $PurchasedItemTotal = $revenue->aggregateQuantitySeries($productIds);
        $Totalsale = $revenue->aggregateTotal($productIds);
        $PurchasedItem = $revenue->aggregateQuantityTotal($productIds);

        $figureCaveat = $revenue->aggregateCaveat($productIds);
        $figureCurrency = $revenue->primaryCurrency();
        $figureCurrencyIsConfigured = $revenue->primaryCurrencyIsConfigured();

        [$periodLabel] = $this->chartPeriodLabels($request);

        $html = view('reports.order_product_chart', compact(
            'currency',
            'Totalsale',
            'PurchasedItem',
            'periodLabel',
            'figureCaveat',
            'figureCurrency',
            'figureCurrencyIsConfigured'
        ) + [
            'labels' => $monthList ?? [],
            'netSeries' => $NetSaleTotal ?? [],
            'itemSeries' => $PurchasedItemTotal ?? [],
        ])->render();

        $return['html'] = $html;

        $return['NetSaleTotal'] = $NetSaleTotal;
        $return['PurchasedItemTotal'] = $PurchasedItemTotal;
        $return['monthList'] = $monthList;

        /* The export replays the session, so the disclosure has to be IN the session -- otherwise
           the spreadsheet a merchant downloads is less honest than the page it came from. */
        $return['figureCaveat'] = $figureCaveat;
        $return['figureCurrency'] = $figureCurrency;
        $return['figureCurrencyIsConfigured'] = $figureCurrencyIsConfigured;

        Session::put('product_order_report', $return);

        return response()->json($return);
    }

    public function product_order_export(Request $request)
    {

        $requests_data = Session::get('product_order_report') ?? [];
        $return['monthList'] = $requests_data['monthList'] ?? [];
        $return['NetSaleTotal'] = $requests_data['NetSaleTotal'] ?? [];
        $return['PurchasedItemTotal'] = $requests_data['PurchasedItemTotal'] ?? [];

        /*
         * P05-15 / ANA-007. THE FILE CARRIES THE SCREEN'S DISCLOSURE, FROM THE SCREEN'S OWN SOURCE.
         *
         * Phase 05's rule is that an export carries the same caveats as the screen and that one
         * which drops a caveat is a defect. Before this, all five of these exports handed the
         * merchant a bare money column: nothing said the figure is not payments received and not
         * profit, and nothing said it is held at limited precision.
         *
         * `ReportFigureNote` is the SAME method the screen's `:hint` calls, so the two cannot
         * drift -- there is one sentence, already resolved by `__()` in this request's locale, so
         * an Arabic session exports Arabic. Read its docblock for why FLOAT_PRECISION is the only
         * caveat here and why no payment-status wording was invented.
         *
         * P05-15(4). `productRowHint()` AND NOT `orderValueHint()`: this file writes one money
         * column AND a COUNT, and its screen carries a hint on each. The money hint alone dropped
         * the count's qualifier -- "units ordered, not delivered or paid for" -- which is the
         * point (4) that row measured. The category and brand files keep `orderValueHint()`
         * because their screens have no units tile, and a file must not state a sentence its
         * screen does not show either.
         */
        $return['figureNote'] = ReportFigureNote::withDenomination(ReportFigureNote::productRowHint(), $requests_data);

        /*
         * P5-R7-A. THE CURRENCY DISCLOSURE TOO, and it is a different caveat from the note above.
         *
         * `figureNote` says what KIND of figure this is (order value, not payments received, held
         * at limited precision). It says nothing about WHICH CURRENCY the column is counted in,
         * or that money in other currencies exists and was deliberately left out of it -- and
         * this screen's series now excludes foreign-currency orders rather than adding them, so
         * a file without that sentence understates the store's trade without saying so.
         *
         * Replayed from the session the screen wrote, like every other value here, so the file
         * and the page cannot disagree: `figureCaveat` is the string the screen's own `:hint`
         * rendered.
         */
        $return['figureCaveat'] = $requests_data['figureCaveat'] ?? '';
        $return['figureCurrency'] = $requests_data['figureCurrency'] ?? '';
        $return['figureCurrencyIsConfigured'] = $requests_data['figureCurrencyIsConfigured'] ?? true;

        return response()->json($return);
    }

    public function OrderSaleCategoryReport(Request $request)
    {
        $store_id = getStoreById(OperatorStoreSelection::reportStoreId());
        $MainCategoryList = Category::where('status', 1)->where('store_id', OperatorStoreSelection::reportStoreId())->pluck('name', 'id');
        return view('reports.sale_by_category', compact('MainCategoryList'));
    }

    public function order_category_reports(Request $request)
    {
        $store_id = getStoreById(OperatorStoreSelection::reportStoreId());
        $currency = Utility::GetValueByName('CURRENCY');
        if ($request->chart_data == 'last-month') {
            $selectedCategory = $this->reportSelectionWithinCurrentStore(Category::class, $request->selectedCategory);
            $year = date('Y');
            $monthList = $this->yearMonth();
            $NetSaleTotal = [];

            $firstDayOfPreviousMonth = date('Y-m-d', strtotime('first day of last month'));
            $lastDayOfPreviousMonth = date('Y-m-d', strtotime('last day of last month'));
            $daysInPreviousMonth = date('j', strtotime('last day of last month'));

            if (empty($selectedCategory)) {
                /* Scoped in SQL, not in PHP — see the note at the first of these. */
                $selectedCategory = Category::where('store_id', OperatorStoreSelection::reportStoreId())->pluck('id');
            }

            $categoryNetSales = [];

            foreach ($selectedCategory as $categoryId) {
                $category = Category::find($categoryId);
                if ($category) {
                    $categoryNetSales[$category->name] = array_fill(0, $daysInPreviousMonth, 0);
                }
            }

            /*
             * ANA-TOP part 4, review finding 6. THIS ARM REPORTED ZERO FOR EVERY CATEGORY IN
             * JANUARY, and it is the GAP-223(a) shape the brand twin was already fixed for.
             * `$year` is `date('Y')` -- the CURRENT year -- while the bounds are the PREVIOUS
             * month, so every January the two predicates contradict each other and no row
             * matches. The brand arm derives both from `$firstDayOfPreviousMonth`; this now does
             * the same, which is the already-approved remedy rather than a new rule.
             *
             * `whereMonth` replaces the `whereBetween` for the same reason it does on the brand
             * side: the bounds were date STRINGS compared against a `dateTime` column, so an
             * order placed after 00:00:00 on the last day of the month fell outside the upper
             * bound. Found by the review of this slice; the test case for `category, last-month`
             * would have gone red every January and become an undeclared Feature failure.
             */
            $orders = Order::where('store_id', OperatorStoreSelection::reportStoreId())
                ->whereYear('order_date', date('Y', strtotime($firstDayOfPreviousMonth)))
                ->whereMonth('order_date', date('m', strtotime($firstDayOfPreviousMonth)))
                ->get();
            $NetSalesofcategory = [];
            /* ANA-TOP part 4, the last-month arm. Same shape and same remedy as the
               this-month arm below; `DimensionPeriodRevenue` carries the reasoning. */
            $revenue = DimensionPeriodRevenue::forOrders(
                (int) OperatorStoreSelection::reportStoreId(),
                DimensionPeriodRevenue::CATEGORY,
                $orders,
                (int) $daysInPreviousMonth,
                fn ($order) => (int) date('j', strtotime((string) $order->order_date)) - 1
            );

            $seriesIds = [];

            foreach ($selectedCategory as $categoryId) {
                $category = Category::find($categoryId);
                if (!$category) {
                    continue;
                }

                $seriesIds[] = (int) $categoryId;
                $categoryNetSales[$category->name] = $revenue->series((int) $categoryId);
                $NetSalesofcategory[$category->name] = $revenue->total((int) $categoryId);
                $figureCaveats[$category->name] = $revenue->caveat((int) $categoryId);
            }

            $figureCurrency = $revenue->primaryCurrency();
            $figureCurrencyIsConfigured = $revenue->primaryCurrencyIsConfigured();

            /* ANA-TOP part 4, review finding 2. THIS ARM WAS THE ONE THAT KEPT THE OLD
               AGGREGATE: it collected `$seriesIds` and then never used them, summing the
               name-keyed array with its own `array_map` instead. So the assurance written in the
               brand year arm -- that the aggregate is computed in exactly one place, which is
               what stops the D-42.3 double coming back -- did not hold here. It does now. */
            foreach ($selectedCategory as $categoryId) {
                $category = Category::find($categoryId);

                if ($category && isset($categoryNetSales[$category->name])) {
                    $NetSaleTotal[] = [
                        'name' => $category->name,
                        'data' => $categoryNetSales[$category->name],
                    ];
                }
            }

            $allCategoriesTotal = $revenue->aggregateSeries($seriesIds);
            if (!$request->selectedCategory) {
                $NetSaleTotal[] = [
                    'name' => 'All Categories',
                    'data' => $allCategoriesTotal,
                ];
            }
            $monthList = $month = $this->getLastMonthDatesFormatted();
        } elseif ($request->chart_data == 'this-month') {
            $selectedCategory = $this->reportSelectionWithinCurrentStore(Category::class, $request->selectedCategory);
            $year = date('Y');
            $monthList = $this->yearMonth();
            $NetSaleTotal = [];

            $daysInCurrentMonth = date('j', strtotime('last day of this month'));

            if (empty($selectedCategory)) {
                /* Scoped in SQL, not in PHP — see the note at the first of these. */
                $selectedCategory = Category::where('store_id', OperatorStoreSelection::reportStoreId())->pluck('id');
            }

            $categoryNetSales = [];

            foreach ($selectedCategory as $categoryId) {
                $category = Category::find($categoryId);
                if ($category) {
                    $categoryNetSales[$category->name] = array_fill(0, $daysInCurrentMonth, 0);
                }
            }

            $orders = Order::where('store_id', OperatorStoreSelection::reportStoreId())
                ->whereYear('order_date', $year)
                ->whereMonth('order_date', date('m'))
                ->get();

            /*
             * ANA-TOP part 4. THE ACCUMULATION MOVED OUT, AND THE THREE DEFECTS WENT WITH IT.
             *
             * What stood here was `+= (float) ($product['final_price'])` with no reference to
             * `orders.currency_code`, so a store that had taken 25 EUR and 90 USD was shown
             * `115.00` behind one symbol -- a number that is not a quantity of any currency. It
             * also called `Product::find()` once per ORDER LINE inside a triple-nested loop, and
             * `Product` registers no `StoreScope`, so a line naming another tenant's product was
             * attributed by that FOREIGN catalogue's `category_id`.
             *
             * `DimensionPeriodRevenue` carries the rule the dashboard card already follows and
             * resolves every product in ONE scoped query. Its docblock states why this is not
             * simply a call to `TopSellersByRevenue`: that windows on `created_at` and these
             * handlers window on `order_date`, so the rule is shared and the window is not.
             */
            $revenue = DimensionPeriodRevenue::forOrders(
                (int) OperatorStoreSelection::reportStoreId(),
                DimensionPeriodRevenue::CATEGORY,
                $orders,
                (int) $daysInCurrentMonth,
                fn ($order) => (int) date('j', strtotime((string) $order->order_date)) - 1
            );

            $NetSalesofcategory = [];
            $seriesIds = [];

            foreach ($selectedCategory as $categoryId) {
                $category = Category::find($categoryId);
                if (!$category) {
                    continue;
                }

                $seriesIds[] = (int) $categoryId;
                $categoryNetSales[$category->name] = $revenue->series((int) $categoryId);
                $NetSalesofcategory[$category->name] = $revenue->total((int) $categoryId);
                $figureCaveats[$category->name] = $revenue->caveat((int) $categoryId);

                $NetSaleTotal[] = [
                    'name' => $category->name,
                    'data' => $categoryNetSales[$category->name],
                ];
            }

            $allCategoriesTotal = $revenue->aggregateSeries($seriesIds);

            if (!$request->selectedCategory) {
                $NetSaleTotal[] = [
                    'name' => 'All Categories',
                    'data' => $allCategoriesTotal,
                ];
                /* ANA-TOP part 4, review finding 3. NO `All Categories` TILE IS SET HERE, and
                   the first draft of this arm set one. The category handler has never shipped an
                   aggregate money tile in ANY of its five arms -- the `git diff` confirms the
                   key appears only as an addition, so none was lost -- and adding one in a
                   single arm gave this screen a figure the other four periods do not show. The
                   brand handler is different and keeps its own: it HAS always written
                   `$NetSalesofbrand['All Brands']`, in every arm, so preserving that is
                   fidelity rather than inconsistency. A new tile on four category screens is a
                   product change, not a currency fix. */
            }

            $figureCurrency = $revenue->primaryCurrency();
            $figureCurrencyIsConfigured = $revenue->primaryCurrencyIsConfigured();

            $monthList = $month = $this->getCurrentMonthDates();
        } elseif ($request->chart_data == 'seven-day') {
            $selectedCategory = $this->reportSelectionWithinCurrentStore(Category::class, $request->selectedCategory);
            $year = date('Y');
            $NetSaleTotal = [];
            $currentDate = date('Y-m-d');
            $sevenDaysAgo = date('Y-m-d', strtotime('-7 days'));

            $monthList = [];
            for ($i = 0; $i < 7; $i++) {
                $monthList[] = date('d-M', strtotime("-$i days", strtotime($currentDate)));
            }

            if (empty($selectedCategory)) {
                $selectedCategory = Category::where('store_id', OperatorStoreSelection::reportStoreId())
                    
                    ->pluck('id');
            }

            $categoryNetSales = [];

            foreach ($selectedCategory as $categoryId) {
                $category = Category::find($categoryId);
                if ($category) {
                    $categoryNetSales[$category->name] = array_fill(0, 7, 0);
                }
            }

            $orders = Order::where('store_id', OperatorStoreSelection::reportStoreId())
                ->whereDate('order_date', '>=', $sevenDaysAgo)
                ->get();

            /*
             * ANA-TOP part 4, the seven-day arm.
             *
             * `date_diff(...)->days` IS ABSOLUTE, so a future `order_date` within a week also
             * produced a bucket index in range -- the `>= 0` half of the shipped guard could
             * never fire. That behaviour is PRESERVED rather than quietly tightened: the
             * accumulator drops an index outside `[0, bucketCount)` exactly as the old `< 7`
             * check did, and whether a future-dated order belongs in a "last seven days" report
             * is a question about the data, not about currency. Recorded, not changed.
             */
            $revenue = DimensionPeriodRevenue::forOrders(
                (int) OperatorStoreSelection::reportStoreId(),
                DimensionPeriodRevenue::CATEGORY,
                $orders,
                7,
                fn ($order) => date_diff(
                    date_create($currentDate),
                    date_create(date('Y-m-d', strtotime((string) $order->order_date)))
                )->days
            );

            $NetSalesofcategory = [];
            $seriesIds = [];

            foreach ($selectedCategory as $categoryId) {
                $category = Category::find($categoryId);
                if (!$category) {
                    continue;
                }

                $seriesIds[] = (int) $categoryId;
                $categoryNetSales[$category->name] = $revenue->series((int) $categoryId);
                $NetSalesofcategory[$category->name] = $revenue->total((int) $categoryId);
                $figureCaveats[$category->name] = $revenue->caveat((int) $categoryId);

                $NetSaleTotal[] = [
                    'name' => $category->name,
                    'data' => $categoryNetSales[$category->name],
                ];
            }

            $allCategoriesTotal = $revenue->aggregateSeries($seriesIds);

            if (!$request->selectedCategory) {
                $NetSaleTotal[] = [
                    'name' => 'All Categories',
                    'data' => $allCategoriesTotal,
                ];
            }

            $figureCurrency = $revenue->primaryCurrency();
            $figureCurrencyIsConfigured = $revenue->primaryCurrencyIsConfigured();
        } elseif ($request->chart_data == 'year') {

            $selectedCategory = $this->reportSelectionWithinCurrentStore(Category::class, $request->selectedCategory);
            $year = date('Y');
            $monthList = $this->yearMonth();
            $NetSaleTotal = [];
            $NetSalesofcategory = [];

            $totalNetSalesAllCategories = array_fill(0, count($monthList), 0);

            if (empty($selectedCategory)) {
                /* Scoped in SQL, not in PHP — see the note at the first of these. */
                $selectedCategory = Category::where('store_id', OperatorStoreSelection::reportStoreId())->pluck('id');
            }

            $categoryNetSales = [];

            foreach ($selectedCategory as $categoryId) {
                $category = Category::find($categoryId);
                if ($category) {
                    $categoryNetSales[$category->name] = array_fill(0, count($monthList), 0);
                }
            }

            $orders = Order::where('store_id', OperatorStoreSelection::reportStoreId())
                ->whereYear('order_date', $year)
                ->get();

            /*
             * ANA-TOP part 4, the year arm -- and the only one of the eight whose LOOPS were
             * inverted: month outside, category inside, re-walking every order of the year once
             * per month per category and comparing `date('Y-m')` to the month it was currently
             * on. For a store with 12 categories and a year of orders that is 144 passes over
             * the whole collection, each with a `Product::find()` per line.
             *
             * The bucket is just the order's month: `$monthList` is indexed 0..11 against months
             * 1..12 -- the shipped comparison was `date('Y-m', $year . '-' . ($index + 1))`, so
             * index 0 IS January. The orders query already restricts to `$year`, which is what
             * makes `date('n') - 1` sufficient and the string comparison redundant.
             */
            $revenue = DimensionPeriodRevenue::forOrders(
                (int) OperatorStoreSelection::reportStoreId(),
                DimensionPeriodRevenue::CATEGORY,
                $orders,
                count($monthList),
                fn ($order) => (int) date('n', strtotime((string) $order->order_date)) - 1
            );

            $seriesIds = [];

            foreach ($selectedCategory as $categoryId) {
                $category = Category::find($categoryId);
                if (!$category) {
                    continue;
                }

                $seriesIds[] = (int) $categoryId;
                $categoryNetSales[$category->name] = $revenue->series((int) $categoryId);
                $NetSalesofcategory[$category->name] = $revenue->total((int) $categoryId);
                $figureCaveats[$category->name] = $revenue->caveat((int) $categoryId);

                $NetSaleTotal[] = [
                    'name' => $category->name,
                    'data' => $categoryNetSales[$category->name],
                ];
            }

            $totalNetSalesAllCategories = $revenue->aggregateSeries($seriesIds);

            if (!$request->selectedCategory) {
                $NetSaleTotal[] = [
                    'name' => 'All Categories',
                    'data' => $totalNetSalesAllCategories,
                ];
            }

            $figureCurrency = $revenue->primaryCurrency();
            $figureCurrencyIsConfigured = $revenue->primaryCurrencyIsConfigured();
        } else {
            /*
             * GAP-1431. ONE CALL FOR THE BOUNDS AND THE LABEL. This arm used to be a bare
             * `date('Y-m-d', strtotime($request->Date))` pair, which carried three defects:
             * `strtotime(array)` is a PHP 8 TypeError (HTTP 500 on all five routes that read
             * `Date`), a range of more than two parts assigned variable names the query below
             * does not read (HTTP 500 on three of the five -- the 3-versus-2 split is what
             * proved the cause), and an absent or unparseable value gave `date('Y-m-d', false)`,
             * a window on 1 January 1970, under a card labelled "Today". All three measured
             * 2026-12-17 against the live routes. `CalendarPeriod::pickedDays()` carries the
             * full account and is the same expression `chartPeriodLabels()` names the window
             * with, so the two cannot disagree again.
             */
            $pickedWindow = CalendarPeriod::pickedDays($request->input('Date'));
            $from_date = $pickedWindow['from'];
            $to_date = $pickedWindow['to'];

            $selectedCategory = $this->reportSelectionWithinCurrentStore(Category::class, $request->selectedCategory);
            $year = date('Y');
            $NetSaleTotal = [];

            $startDate = new \DateTime($from_date);
            $endDate = new \DateTime($to_date);
            /*
             * P5-3c -- `DatePeriod`'s end is EXCLUSIVE, so without this the category report drops
             * the last day of a custom range and, for a SINGLE-DAY selection, yields ZERO days:
             * measured, `DatePeriod('2026-03-05', P1D, '2026-03-05')` iterates nothing, so
             * `$monthList` is empty, `array_fill(0, 0, 0)` gives empty series and the
             * `array_search($orderDate, $monthList)` below fails for every order. A merchant
             * asking for one day got an empty report rather than one day's sales.
             *
             * The product report (:1804) and the brand report (:2726) already did this; only the
             * category report did not, which is why its series were one day short of theirs on
             * the same range. Written the brand report's way on purpose, so the three now read
             * alike.
             */
            $endDate->modify('+1 day'); // Include the end date

            $interval = new \DateInterval('P1D');
            $period = new \DatePeriod($startDate, $interval, $endDate);

            $monthList = [];

            foreach ($period as $date) {
                $monthList[] = $date->format('d-M');
            }

            if (empty($selectedCategory)) {
                $selectedCategory = Category::where('store_id', OperatorStoreSelection::reportStoreId())
                    
                    ->pluck('id');
            }

            $categoryNetSales = [];

            foreach ($selectedCategory as $categoryId) {
                $category = Category::find($categoryId);
                if ($category) {
                    $categoryNetSales[$category->name] = array_fill(0, count($monthList), 0);
                }
            }

            $orders = Order::where('store_id', OperatorStoreSelection::reportStoreId())
                ->whereDate('order_date', '>=', $from_date)
                ->whereDate('order_date', '<=', $to_date)
                ->get();

            /*
             * ANA-TOP part 4, the custom-range arm.
             *
             * The bucket index is `array_search($orderDate, $monthList)` where `$orderDate` is
             * `d-M` -- a LABEL LOOKUP, not arithmetic, and that is kept exactly. `$monthList`
             * holds one entry per day of the chosen range, so an order whose formatted date is
             * not in the list has no bucket; `array_search` returns false and the accumulator
             * drops it, which is what the shipped `!== false` guard did.
             */
            $revenue = DimensionPeriodRevenue::forOrders(
                (int) OperatorStoreSelection::reportStoreId(),
                DimensionPeriodRevenue::CATEGORY,
                $orders,
                count($monthList),
                function ($order) use ($monthList) {
                    $index = array_search(date('d-M', strtotime((string) $order->order_date)), $monthList);

                    return $index === false ? null : (int) $index;
                }
            );

            $NetSalesofcategory = [];
            $seriesIds = [];

            foreach ($selectedCategory as $categoryId) {
                $category = Category::find($categoryId);
                if (!$category) {
                    continue;
                }

                $seriesIds[] = (int) $categoryId;
                $categoryNetSales[$category->name] = $revenue->series((int) $categoryId);
                $NetSalesofcategory[$category->name] = $revenue->total((int) $categoryId);
                $figureCaveats[$category->name] = $revenue->caveat((int) $categoryId);

                $NetSaleTotal[] = [
                    'name' => $category->name,
                    'data' => $categoryNetSales[$category->name],
                ];
            }

            $allCategoriesTotal = $revenue->aggregateSeries($seriesIds);

            if (!$request->selectedCategory) {
                $NetSaleTotal[] = [
                    'name' => 'All Categories',
                    'data' => $allCategoriesTotal,
                ];
            }

            $figureCurrency = $revenue->primaryCurrency();
            $figureCurrencyIsConfigured = $revenue->primaryCurrencyIsConfigured();
        }
        $html = '';
        [$periodLabel] = $this->chartPeriodLabels($request);

        /* D-42.3. THE CHART'S ACCESSIBLE TABLE GETS THE PER-PERIOD MONEY TOTAL, NOT THE APEXCHARTS
           SERIES LIST. `$NetSaleTotal` is `[['name' => 'Shirts', 'data' => [...]], ...]` -- one entry
           per CATEGORY against `$monthList`, which is one entry per PERIOD -- so a numeric chart
           component cannot read it: `intval()` of a non-empty array is 1, and every row of that table
           read `1` whatever the money was (MEASURED on /category-order-reports). `<x-ss.bar-chart>` now
           refuses the shape and shows its empty state instead of a false amount, and this line is what
           gives it the real figures.
           NOTHING IS CALCULATED HERE. Each of the five period branches ALREADY sums the per-category
           series into a per-period total and then never passes it; only the NAME differs -- `year` calls
           it `$totalNetSalesAllCategories` and the other four `$allCategoriesTotal` (measured, not
           assumed). This resolves whichever one the branch that ran defined. Exactly one branch runs per
           request, so the chain cannot pick up a stale value. `$return['NetSaleTotal']` below is
           deliberately UNCHANGED: the browser's ApexCharts series and anything reading this response
           see precisely what they saw before. */
        $netSeries = $allCategoriesTotal ?? ($totalNetSalesAllCategories ?? []);

        /* ANA-TOP part 4. Defaults for the branches not yet converted, so a branch that still
           runs the old arithmetic renders exactly as it did rather than erroring on a missing
           variable. Each converted branch sets all three. */
        $html = view('reports.order_category_chart', compact('currency', 'NetSalesofcategory', 'periodLabel')
            + [
                'labels' => $monthList ?? [],
                'netSeries' => $netSeries,
                'figureCaveats' => $figureCaveats ?? [],
                'figureCurrency' => $figureCurrency ?? '',
                'figureCurrencyIsConfigured' => $figureCurrencyIsConfigured ?? true,
            ])->render();

        $return['html'] = $html;

        $return['NetSaleTotal'] = $NetSaleTotal;
        $return['monthList'] = $monthList;

        /* ANA-TOP part 4. THE EXPORT REPLAYS THE SESSION, so the currency disclosure has to be
           IN it -- an export that drops a caveat the screen carries is a defect by Phase 05's
           own rule, and before this the file said nothing about the second currency its own
           figure excludes. */
        $return['figureCaveats'] = $figureCaveats ?? [];
        $return['figureCurrency'] = $figureCurrency ?? '';
        $return['figureCurrencyIsConfigured'] = $figureCurrencyIsConfigured ?? true;

        Session::put('category_order_report', $return);

        return response()->json($return);
    }

    public function category_order_export(Request $request)
    {
        $requests_data = Session::get('category_order_report') ?? [];
        $return['monthList'] = $requests_data['monthList'] ?? [];
        $return['NetSaleTotal'] = $requests_data['NetSaleTotal'] ?? [];

        /*
         * P05-15 / ANA-007. THE FILE CARRIES THE SCREEN'S DISCLOSURE, FROM THE SCREEN'S OWN SOURCE.
         *
         * Phase 05's rule is that an export carries the same caveats as the screen and that one
         * which drops a caveat is a defect. Before this, all five of these exports handed the
         * merchant a bare money column: nothing said the figure is not payments received and not
         * profit, and nothing said it is held at limited precision.
         *
         * `ReportFigureNote` is the SAME method the screen's `:hint` calls, so the two cannot
         * drift -- there is one sentence, already resolved by `__()` in this request's locale, so
         * an Arabic session exports Arabic. Read its docblock for why FLOAT_PRECISION is the only
         * caveat here and why no payment-status wording was invented.
         */
        $return['figureNote'] = ReportFigureNote::withDenomination(ReportFigureNote::orderValueHint(), $requests_data);

        /* ANA-TOP part 4: and the per-row currency disclosure the screen showed, from the same
           session payload. The review of this slice caught the first version of this comment
           claiming the SPREADSHEET carried it -- it did not: `sale_by_category.blade.php` and
           `sale_by_brand.blade.php` build the CSV from `data.figureNote` alone, so adding the
           keys here reached the payload and stopped. Both blades now resolve the per-row caveat
           for the money column the SAME way the chart's `:hint` does -- `figureCaveats[name]`
           when present, else the shared note -- which is what makes the claim true. One column,
           because the per-row caveat already opens with `orderValueHint()`. */
        $return['figureCaveats'] = $requests_data['figureCaveats'] ?? [];
        $return['figureCurrency'] = $requests_data['figureCurrency'] ?? '';

        return response()->json($return);
    }

    public function OrderDownlodableReport(SalesDownloadableProductDataTable $dataTable, Request $request)
    {
        /*
         * ANA-002 / GAP-221. THE PERIOD IS OPT-IN, as on the three report screens before this
         * one: `AnalyticsPeriod::fromRequest([])` falls through to `last_30_days`, so resolving
         * unconditionally would hide every order older than a month from a report that has always
         * shown all of them.
         *
         * THIS RUNS ON BOTH LEGS. The page render and yajra's AJAX draw are the same route and
         * the same handler, so the window reaches the query either way and the two cannot
         * disagree. The control is a plain GET form: yajra sets the table's `ajax.url` to
         * `url()->full()` AS EVALUATED WHEN THE PAGE RENDERS, so reloading with `?ss_period=...`
         * makes the draw carry the same query string. A client-side fill would have left the draw
         * requesting the UNFILTERED url -- the page would look filtered and the rows would not be.
         */
        $period = \App\Support\Analytics\ReportSavedPeriod::periodFor(
            \App\Support\Analytics\ReportSavedPeriod::DOWNLOADABLE, $request
        );

        return $dataTable->forPeriod($period)->render('reports.downloadable_product_report', [
            'periodOptions' => \App\Support\Analytics\AnalyticsPeriod::options(),
            'periodKey' => $period === null ? '' : $period->key(),
            'periodFrom' => $period === null ? '' : $period->from()->toDateString(),
            'periodTo' => $period === null ? '' : $period->to()->toDateString(),
            'periodToday' => \Carbon\CarbonImmutable::now()->toDateString(),
            'periodClamped' => $period === null ? null : $period->clampNote(),
        ] + \App\Support\Analytics\ReportSavedPeriod::viewData(\App\Support\Analytics\ReportSavedPeriod::DOWNLOADABLE));
    }

    public function OrderSaleBrandReport(Request $request)
    {
        $store_id = getStoreById(OperatorStoreSelection::reportStoreId());
        $MainCategoryList = ProductBrand::where('status', 1)->where('store_id', OperatorStoreSelection::reportStoreId())->pluck('name', 'id');

        return view('reports.sale_by_brand', compact('MainCategoryList'));
    }

    public function order_brand_reports(Request $request)
    {
        $store_id = getStoreById(OperatorStoreSelection::reportStoreId());
        $currency = Utility::GetValueByName('CURRENCY');
        $selectedBrand = $this->reportSelectionWithinCurrentStore(ProductBrand::class, $request->selectedBrand);
        $year = date('Y');
        $monthList = $this->yearMonth();
        $NetSaleTotal = [];
        $NetSalesofbrand = []; // Initialize the variable here

        if ($request->chart_data == 'last-month') {
            /*
             * GAP-223(a). TWO separate `strtotime('-1 month')` calls, both overflowing, and a day count
             * derived from the second -- so on an overflow day all three named the CURRENT month. One
             * derivation now, and `days` arrives WITH the bounds instead of being re-derived from them.
             */
            $period = CalendarPeriod::lastMonth();
            $firstDayOfPreviousMonth = $period['from'];
            $lastDayOfPreviousMonth = $period['to'];
            $daysInPreviousMonth = $period['days'];

            /*
             * P5-3h -- `empty()` AND NOT `??`, matching the three sibling branches.
             *
             * `??` fires only on NULL, and `reportSelectionWithinCurrentStore()` returns its
             * argument UNCHANGED when the argument is empty (:3751) -- so an empty selection
             * reached the loop below instead of the default. Measured:
             *
             *   selectedBrand = ''   `??` does not fire, and `foreach ('')` is not iterable
             *                        -> PHP error on a merchant admin route
             *   selectedBrand = []   `??` does not fire, `foreach ([])` iterates nothing
             *                        -> a silently EMPTY report
             *
             * Both are reachable: `$('#brand_id').val()` on a multi-select returns null when
             * nothing is selected, and the AJAX layer can deliver that as '' .
             *
             * The year, seven-day and custom-range branches already used `empty()` and defaulted
             * correctly, so the same cleared selection behaved differently depending on which
             * period button the merchant had pressed. That divergence between sibling branches is
             * the third defect this file has produced from exactly that shape.
             */
            if (empty($selectedBrand)) {
                $selectedBrand = ProductBrand::where('store_id', OperatorStoreSelection::reportStoreId())
                    ->pluck('id');
            }

            $brandNetSales = [];

            foreach ($selectedBrand as $brandId) {
                $brand = ProductBrand::find($brandId);
                if ($brand) {
                    $brandNetSales[$brand->name] = array_fill(0, $daysInPreviousMonth, 0);
                }
            }

            $orders = Order::where('store_id', OperatorStoreSelection::reportStoreId())
                ->whereYear('order_date', date('Y', strtotime($firstDayOfPreviousMonth)))
                ->whereMonth('order_date', date('m', strtotime($firstDayOfPreviousMonth)))
                ->get();

            /* ANA-TOP part 4, the brand last-month arm. Same shape and same remedy as the
               category arm; `DimensionPeriodRevenue` carries the reasoning once. */
            $revenue = DimensionPeriodRevenue::forOrders(
                (int) OperatorStoreSelection::reportStoreId(),
                DimensionPeriodRevenue::BRAND,
                $orders,
                (int) $daysInPreviousMonth,
                fn ($order) => (int) date('j', strtotime((string) $order->order_date)) - 1
            );

            $seriesIds = [];

            foreach ($selectedBrand as $brandId) {
                $brand = ProductBrand::find($brandId);
                if (!$brand) {
                    continue;
                }

                $seriesIds[] = (int) $brandId;
                $brandNetSales[$brand->name] = $revenue->series((int) $brandId);
                $NetSalesofbrand[$brand->name] = $revenue->total((int) $brandId);
                $figureCaveats[$brand->name] = $revenue->caveat((int) $brandId);

                $NetSaleTotal[] = [
                    'name' => $brand->name,
                    'data' => $brandNetSales[$brand->name],
                ];
            }

            $allBrandsTotal = $revenue->aggregateSeries($seriesIds);

            if (!$request->selectedBrand) {
                $NetSaleTotal[] = [
                    'name' => 'All Brands',
                    'data' => $allBrandsTotal,
                ];
            }

            $allBrandsSum = round(array_sum($allBrandsTotal), 2);
            $NetSalesofbrand['All Brands'] = $allBrandsSum > 0 ? $allBrandsSum : null;
            $figureCaveats['All Brands'] = $revenue->aggregateCaveat($seriesIds);

            $figureCurrency = $revenue->primaryCurrency();
            $figureCurrencyIsConfigured = $revenue->primaryCurrencyIsConfigured();
            $monthList = $month = $this->getLastMonthDatesFormatted();
        } elseif ($request->chart_data == 'this-month') {
            $firstDayOfCurrentMonth = date('Y-m-01');
            $lastDayOfCurrentMonth = date('Y-m-t');
            $daysInPreviousMonth = date('j', strtotime($lastDayOfCurrentMonth));

            /*
             * P5-3h -- `empty()` AND NOT `??`, matching the three sibling branches.
             *
             * `??` fires only on NULL, and `reportSelectionWithinCurrentStore()` returns its
             * argument UNCHANGED when the argument is empty (:3751) -- so an empty selection
             * reached the loop below instead of the default. Measured:
             *
             *   selectedBrand = ''   `??` does not fire, and `foreach ('')` is not iterable
             *                        -> PHP error on a merchant admin route
             *   selectedBrand = []   `??` does not fire, `foreach ([])` iterates nothing
             *                        -> a silently EMPTY report
             *
             * Both are reachable: `$('#brand_id').val()` on a multi-select returns null when
             * nothing is selected, and the AJAX layer can deliver that as '' .
             *
             * The year, seven-day and custom-range branches already used `empty()` and defaulted
             * correctly, so the same cleared selection behaved differently depending on which
             * period button the merchant had pressed. That divergence between sibling branches is
             * the third defect this file has produced from exactly that shape.
             */
            if (empty($selectedBrand)) {
                $selectedBrand = ProductBrand::where('store_id', OperatorStoreSelection::reportStoreId())
                    ->pluck('id');
            }

            $brandNetSales = [];

            foreach ($selectedBrand as $brandId) {
                $brand = ProductBrand::find($brandId);
                if ($brand) {
                    $brandNetSales[$brand->name] = array_fill(0, $daysInPreviousMonth, 0);
                }
            }

            $orders = Order::where('store_id', OperatorStoreSelection::reportStoreId())
                ->whereYear('order_date', date('Y'))
                ->whereMonth('order_date', date('m'))
                ->get();

            /*
             * ANA-TOP part 4, the brand twin of the category branch above. Same three defects --
             * a cross-currency `+=`, a `Product::find()` per order line through a model that
             * registers no StoreScope, and an eighth copy of both -- and the same remedy.
             * `DimensionPeriodRevenue`'s docblock carries the reasoning once.
             *
             * `$daysInPreviousMonth` IS THE CURRENT MONTH'S DAY COUNT IN THIS BRANCH: read its
             * assignment, `date('j', strtotime($lastDayOfCurrentMonth))`. A misleading name, not
             * a bug, and left alone -- renaming it would touch the branches that share it and is
             * not what this slice is for.
             */
            $revenue = DimensionPeriodRevenue::forOrders(
                (int) OperatorStoreSelection::reportStoreId(),
                DimensionPeriodRevenue::BRAND,
                $orders,
                (int) $daysInPreviousMonth,
                fn ($order) => (int) date('j', strtotime((string) $order->order_date)) - 1
            );

            $seriesIds = [];

            foreach ($selectedBrand as $brandId) {
                $brand = ProductBrand::find($brandId);
                if (!$brand) {
                    continue;
                }

                $seriesIds[] = (int) $brandId;
                $brandNetSales[$brand->name] = $revenue->series((int) $brandId);
                $NetSalesofbrand[$brand->name] = $revenue->total((int) $brandId);
                $figureCaveats[$brand->name] = $revenue->caveat((int) $brandId);

                $NetSaleTotal[] = [
                    'name' => $brand->name,
                    'data' => $brandNetSales[$brand->name],
                ];
            }

            $allBrandsTotal = $revenue->aggregateSeries($seriesIds);

            if (!$request->selectedBrand) {
                $NetSaleTotal[] = [
                    'name' => 'All Brands',
                    'data' => $allBrandsTotal,
                ];
            }

            /* `All Brands` is set whether or not the SERIES row is added, because the shipped
               behaviour put the aggregate in the tile list either way. Null rather than 0.00 when
               nothing was earned in the store's own currency: 0.00 reads as "no sales". */
            $allBrandsSum = round(array_sum($allBrandsTotal), 2);
            $NetSalesofbrand['All Brands'] = $allBrandsSum > 0 ? $allBrandsSum : null;
            $figureCaveats['All Brands'] = $revenue->aggregateCaveat($seriesIds);

            $figureCurrency = $revenue->primaryCurrency();
            $figureCurrencyIsConfigured = $revenue->primaryCurrencyIsConfigured();
            $monthList = $month = $this->getCurrentMonthDates();
        } elseif ($request->chart_data == 'year') {
            $selectedBrand = $this->reportSelectionWithinCurrentStore(ProductBrand::class, $request->selectedBrand);
            $year = date('Y');
            $monthList = $this->yearMonth(); // Assuming this method returns an array of month names or month start dates
            $NetSaleTotal = [];
            $NetSalesOfBrand = [];
            $totalNetSalesAllBrands = array_fill(0, count($monthList), 0);

            if (empty($selectedBrand)) {
                $selectedBrand = ProductBrand::where('store_id', OperatorStoreSelection::reportStoreId())
                    
                    ->pluck('id');
            }

            $brandNetSales = [];

            foreach ($selectedBrand as $brandId) {
                $brand = ProductBrand::find($brandId);
                if ($brand) {
                    $brandNetSales[$brand->name] = array_fill(0, count($monthList), 0);
                }
            }

            $orders = Order::where('store_id', OperatorStoreSelection::reportStoreId())
                ->whereYear('order_date', $year)
                ->get();

            /*
             * ANA-TOP part 4, the brand year arm -- the last of the eight, and the one with the
             * most history in it. Two things it used to do are KEPT AS DECISIONS, not lost:
             *
             * 1. THE LOOPS WERE INVERTED: month outside, brand inside, re-walking every order of
             *    the year once per month per brand with a `Product::find()` per line. The bucket
             *    is just the order's month -- `$monthList` is indexed 0..11 against months 1..12,
             *    which is what the shipped `date('Y-m', $year . '-' . ($index + 1))` comparison
             *    expressed -- and the orders query already restricts to `$year`.
             *
             * 2. D-42.3: `$totalNetSalesAllBrands[$index] += $totalNetSales;` STOOD INSIDE THAT
             *    LOOP AND MADE "All Brands" EXACTLY DOUBLE, because the loop after it already
             *    array_mapped every brand's series onto the same accumulator. Measured on
             *    /brand-order-reports?chart_data=year with ONE order worth 1234.56: the aggregate
             *    read 2,469.12. This arm was the only one of the five with both adds. The
             *    aggregate is now computed in exactly one place, `aggregateSeries()`, so the
             *    double cannot come back by someone re-adding a line here.
             *
             * ALSO GONE WITH IT: `$NetSalesOfBrand` (capital O), a second variable one character
             * different from `$NetSalesofbrand`, written here and read NOWHERE -- the view reads
             * the lowercase one. It is removed rather than carried forward, because the whole
             * reason it was harmless is that nothing consumed it.
             */
            $revenue = DimensionPeriodRevenue::forOrders(
                (int) OperatorStoreSelection::reportStoreId(),
                DimensionPeriodRevenue::BRAND,
                $orders,
                count($monthList),
                fn ($order) => (int) date('n', strtotime((string) $order->order_date)) - 1
            );

            $seriesIds = [];

            foreach ($selectedBrand as $brandId) {
                $brand = ProductBrand::find($brandId);
                if (!$brand) {
                    continue;
                }

                $seriesIds[] = (int) $brandId;
                $brandNetSales[$brand->name] = $revenue->series((int) $brandId);
                $NetSalesofbrand[$brand->name] = $revenue->total((int) $brandId);
                $figureCaveats[$brand->name] = $revenue->caveat((int) $brandId);

                $NetSaleTotal[] = [
                    'name' => $brand->name,
                    'data' => $brandNetSales[$brand->name],
                ];
            }

            $totalNetSalesAllBrands = $revenue->aggregateSeries($seriesIds);

            if (!$request->selectedBrand) {
                $NetSaleTotal[] = [
                    'name' => 'All Brands',
                    'data' => $totalNetSalesAllBrands,
                ];
            }

            $allBrandsSum = round(array_sum($totalNetSalesAllBrands), 2);
            $NetSalesofbrand['All Brands'] = $allBrandsSum > 0 ? $allBrandsSum : null;
            $figureCaveats['All Brands'] = $revenue->aggregateCaveat($seriesIds);

            $figureCurrency = $revenue->primaryCurrency();
            $figureCurrencyIsConfigured = $revenue->primaryCurrencyIsConfigured();
        } elseif ($request->chart_data == 'seven-day') {
            $selectedBrand = $this->reportSelectionWithinCurrentStore(ProductBrand::class, $request->selectedBrand);
            $currentDate = date('Y-m-d');
            $sevenDaysAgo = date('Y-m-d', strtotime('-7 days'));

            // Generate a list of the last 7 days
            $dayList = [];
            for ($i = 6; $i >= 0; $i--) {
                $dayList[] = date('d-M', strtotime("-$i days", strtotime($currentDate)));
            }

            $NetSaleTotal = [];
            $NetSalesOfBrand = [];
            $totalNetSalesAllBrands = array_fill(0, 7, 0);

            if (empty($selectedBrand)) {
                $selectedBrand = ProductBrand::where('store_id', OperatorStoreSelection::reportStoreId())
                    
                    ->pluck('id');
            }

            $brandNetSales = [];

            foreach ($selectedBrand as $brandId) {
                $brand = ProductBrand::find($brandId);
                if ($brand) {
                    $brandNetSales[$brand->name] = array_fill(0, 7, 0);
                }
            }

            $orders = Order::where('store_id', OperatorStoreSelection::reportStoreId())
                ->whereDate('order_date', '>=', $sevenDaysAgo)
                ->get();

            /*
             * ANA-TOP part 4, the brand seven-day arm.
             *
             * `array_reverse` IS PRESERVED on both the per-brand series and the aggregate: the
             * bucket index counts days BACKWARDS from today, and the chart's labels run forwards,
             * so the shipped code reversed at the point of display. Dropping that would silently
             * mirror every merchant's week.
             *
             * AND THE TWO HANDLERS DISAGREE ABOUT WHAT "DAYS AGO" MEANS, measured: the category
             * arm uses `date_diff(...)->days`, an absolute whole number, while this one divided a
             * timestamp difference by 86400 -- a SIGNED float. Past orders give the same answer
             * both ways, so the surfaces agreed on ordinary data; a future-dated order gave the
             * category report a bucket and this one a negative index. The subtraction is kept so
             * this arm's behaviour does not move, with `round()` and the `int` cast made explicit
             * because an array index built from a float is a silent coercion. Which of the two is
             * right is a question about future-dated orders, not about currency: recorded, not
             * resolved.
             */
            $revenue = DimensionPeriodRevenue::forOrders(
                (int) OperatorStoreSelection::reportStoreId(),
                DimensionPeriodRevenue::BRAND,
                $orders,
                7,
                fn ($order) => (int) round(
                    (strtotime($currentDate) - strtotime(date('Y-m-d', strtotime((string) $order->order_date))))
                    / (60 * 60 * 24)
                )
            );

            $seriesIds = [];

            foreach ($selectedBrand as $brandId) {
                $brand = ProductBrand::find($brandId);
                if (!$brand) {
                    continue;
                }

                $seriesIds[] = (int) $brandId;
                $brandNetSales[$brand->name] = $revenue->series((int) $brandId);
                $NetSalesofbrand[$brand->name] = $revenue->total((int) $brandId);
                $figureCaveats[$brand->name] = $revenue->caveat((int) $brandId);

                $NetSaleTotal[] = [
                    'name' => $brand->name,
                    'data' => array_reverse($brandNetSales[$brand->name]),
                ];
            }

            $totalNetSalesAllBrands = $revenue->aggregateSeries($seriesIds);

            if (empty($request->selectedBrand)) {
                $NetSaleTotal[] = [
                    'name' => 'All Brands',
                    'data' => array_reverse($totalNetSalesAllBrands),
                ];
            }

            $allBrandsSum = round(array_sum($totalNetSalesAllBrands), 2);
            $NetSalesofbrand['All Brands'] = $allBrandsSum > 0 ? $allBrandsSum : null;
            $figureCaveats['All Brands'] = $revenue->aggregateCaveat($seriesIds);

            /*
             * ANA-TOP part 4, review finding 1 -- A LIVE, PRE-EXISTING MIRROR, FIXED HERE.
             *
             * `$dayList` is built `for ($i = 6; $i >= 0; $i--)`, so its index 0 is SIX DAYS AGO.
             * The bucket index counts days backwards from today, so bucket 0 is TODAY. This arm
             * reversed at display for the ApexCharts series (both rows above), but `$netSeries`
             * resolves `$allBrandsTotal ?? $totalNetSalesAllBrands` and this arm never set
             * `$allBrandsTotal` -- so the chart's ACCESSIBLE TABLE, which `x-ss.bar-chart`'s own
             * docblock calls the accessible content rather than a fallback, paired today's money
             * with the label for six days ago, and so on across the week.
             *
             * The category seven-day arm does not have this: it builds its labels DESCENDING, so
             * its labels and buckets already agree. Setting the display-ordered aggregate here is
             * the narrowest fix and leaves the four other brand arms untouched.
             */
            $allBrandsTotal = array_reverse($totalNetSalesAllBrands);

            $figureCurrency = $revenue->primaryCurrency();
            $figureCurrencyIsConfigured = $revenue->primaryCurrencyIsConfigured();
            $monthList = $dayList; // Use dayList to represent the last 7 days
        } else {
            /*
             * GAP-1431. ONE CALL FOR THE BOUNDS AND THE LABEL. This arm used to be a bare
             * `date('Y-m-d', strtotime($request->Date))` pair, which carried three defects:
             * `strtotime(array)` is a PHP 8 TypeError (HTTP 500 on all five routes that read
             * `Date`), a range of more than two parts assigned variable names the query below
             * does not read (HTTP 500 on three of the five -- the 3-versus-2 split is what
             * proved the cause), and an absent or unparseable value gave `date('Y-m-d', false)`,
             * a window on 1 January 1970, under a card labelled "Today". All three measured
             * 2026-12-17 against the live routes. `CalendarPeriod::pickedDays()` carries the
             * full account and is the same expression `chartPeriodLabels()` names the window
             * with, so the two cannot disagree again.
             */
            $pickedWindow = CalendarPeriod::pickedDays($request->input('Date'));
            $from_date = $pickedWindow['from'];
            $to_date = $pickedWindow['to'];

            $selectedBrand = $this->reportSelectionWithinCurrentStore(ProductBrand::class, $request->selectedBrand);
            $NetSaleTotal = [];
            $totalNetSalesAllBrands = [];

            $startDate = new \DateTime($from_date);
            $endDate = new \DateTime($to_date);
            $endDate->modify('+1 day'); // Include the end date

            $interval = new \DateInterval('P1D');
            $period = new \DatePeriod($startDate, $interval, $endDate);

            $dayList = [];
            foreach ($period as $date) {
                $dayList[] = $date->format('d-M');
            }

            if (empty($selectedBrand)) {
                $selectedBrand = ProductBrand::where('store_id', OperatorStoreSelection::reportStoreId())
                    
                    ->pluck('id');
            }

            $brandNetSales = [];
            foreach ($selectedBrand as $brandId) {
                $brand = ProductBrand::find($brandId);
                if ($brand) {
                    $brandNetSales[$brand->name] = array_fill(0, count($dayList), 0);
                }
            }

            $orders = Order::where('store_id', OperatorStoreSelection::reportStoreId())
                ->whereDate('order_date', '>=', $from_date)
                ->whereDate('order_date', '<=', $to_date)
                ->get();

            /*
             * ANA-TOP part 4, the brand custom-range arm -- the last of the eight.
             *
             * The bucket index is a LABEL LOOKUP into `$dayList` (`d-M`), kept exactly: an order
             * whose formatted date is not in the list has no bucket, which is what the shipped
             * `!== false` guard did. The aggregate's `?: array_fill(...)` crutch goes with it --
             * the accumulator always returns a full-width numeric series, so there is no longer
             * an empty-array case for `array_map` to trip over.
             */
            $revenue = DimensionPeriodRevenue::forOrders(
                (int) OperatorStoreSelection::reportStoreId(),
                DimensionPeriodRevenue::BRAND,
                $orders,
                count($dayList),
                function ($order) use ($dayList) {
                    $index = array_search(date('d-M', strtotime((string) $order->order_date)), $dayList);

                    return $index === false ? null : (int) $index;
                }
            );

            $seriesIds = [];

            foreach ($selectedBrand as $brandId) {
                $brand = ProductBrand::find($brandId);
                if (!$brand) {
                    continue;
                }

                $seriesIds[] = (int) $brandId;
                $brandNetSales[$brand->name] = $revenue->series((int) $brandId);
                $NetSalesofbrand[$brand->name] = $revenue->total((int) $brandId);
                $figureCaveats[$brand->name] = $revenue->caveat((int) $brandId);

                $NetSaleTotal[] = [
                    'name' => $brand->name,
                    'data' => $brandNetSales[$brand->name],
                ];
            }

            $totalNetSalesAllBrands = $revenue->aggregateSeries($seriesIds);

            if (empty($request->selectedBrand)) {
                $NetSaleTotal[] = [
                    'name' => 'All Brands',
                    'data' => $totalNetSalesAllBrands,
                ];
            }

            $allBrandsSum = round(array_sum($totalNetSalesAllBrands), 2);
            $NetSalesofbrand['All Brands'] = $allBrandsSum > 0 ? $allBrandsSum : null;
            $figureCaveats['All Brands'] = $revenue->aggregateCaveat($seriesIds);

            $figureCurrency = $revenue->primaryCurrency();
            $figureCurrencyIsConfigured = $revenue->primaryCurrencyIsConfigured();
            $monthList = $dayList; // Use dayList to represent the selected date range
        }
        [$periodLabel] = $this->chartPeriodLabels($request);

        /* D-42.3, the same repair as `order_category_reports` and for the same reason: `$NetSaleTotal`
           is a per-BRAND ApexCharts series list, the chart's table is per-PERIOD, and the cast that
           bridged them printed `1`. The per-period total is already computed in all five branches --
           `$allBrandsTotal` in two, `$totalNetSalesAllBrands` in three (measured) -- and was never
           passed. Nothing is calculated here; `$return['NetSaleTotal']` is unchanged. */
        $netSeries = $allBrandsTotal ?? ($totalNetSalesAllBrands ?? []);

        /* ANA-TOP part 4: the same three variables the category chart takes, with the same
           defaults for the branches not yet converted. */
        $html = view('reports.order_brand_chart', compact('currency', 'NetSalesofbrand', 'periodLabel')
            + [
                'labels' => $monthList ?? [],
                'netSeries' => $netSeries,
                'figureCaveats' => $figureCaveats ?? [],
                'figureCurrency' => $figureCurrency ?? '',
                'figureCurrencyIsConfigured' => $figureCurrencyIsConfigured ?? true,
            ])->render();

        $return = [
            'html' => $html,
            'NetSaleTotal' => $NetSaleTotal,
            'monthList' => $monthList,

            /* ANA-TOP part 4. The export replays this payload, so the currency disclosure has to
               be in it -- see the category handler for why. */
            'figureCaveats' => $figureCaveats ?? [],
            'figureCurrency' => $figureCurrency ?? '',
            'figureCurrencyIsConfigured' => $figureCurrencyIsConfigured ?? true,
        ];

        Session::put('brand_order_report', $return);

        return response()->json($return);
    }

    public function brand_order_export(Request $request)
    {
        $requests_data = Session::get('brand_order_report') ?? [];
        $return = [
            'monthList' => $requests_data['monthList'] ?? [],
            'NetSaleTotal' => $requests_data['NetSaleTotal'] ?? []
        ];

        /*
         * P05-15 / ANA-007. THE FILE CARRIES THE SCREEN'S DISCLOSURE, FROM THE SCREEN'S OWN SOURCE.
         *
         * Phase 05's rule is that an export carries the same caveats as the screen and that one
         * which drops a caveat is a defect. Before this, all five of these exports handed the
         * merchant a bare money column: nothing said the figure is not payments received and not
         * profit, and nothing said it is held at limited precision.
         *
         * `ReportFigureNote` is the SAME method the screen's `:hint` calls, so the two cannot
         * drift -- there is one sentence, already resolved by `__()` in this request's locale, so
         * an Arabic session exports Arabic. Read its docblock for why FLOAT_PRECISION is the only
         * caveat here and why no payment-status wording was invented.
         */
        $return['figureNote'] = ReportFigureNote::withDenomination(ReportFigureNote::orderValueHint(), $requests_data);

        /* ANA-TOP part 4: and the per-row currency disclosure the screen showed, from the same
           session payload. The review of this slice caught the first version of this comment
           claiming the SPREADSHEET carried it -- it did not: `sale_by_category.blade.php` and
           `sale_by_brand.blade.php` build the CSV from `data.figureNote` alone, so adding the
           keys here reached the payload and stopped. Both blades now resolve the per-row caveat
           for the money column the SAME way the chart's `:hint` does -- `figureCaveats[name]`
           when present, else the shared note -- which is what makes the claim true. One column,
           because the per-row caveat already opens with `orderValueHint()`. */
        $return['figureCaveats'] = $requests_data['figureCaveats'] ?? [];
        $return['figureCurrency'] = $requests_data['figureCurrency'] ?? '';
        return response()->json($return);
    }

    public function top_product(Request $request)
    {
        /*
         * ANA-002 / GAP-221 -- THE FIFTH AND LAST OF THAT ROW'S UNFILTERED SCREENS.
         *
         * This one read every order the store had ever taken and said so in a hardcoded
         * `periodLabel`, exactly as the four before it did. It was recorded as NOT BUILDABLE with
         * suite evidence because the screen could not be EXECUTED by the suite at all -- see
         * `TopSellersByOrderCount` for the `SUBSTRING_INDEX` blockage that is now gone.
         *
         * OPT-IN, for the reason the other four record: `AnalyticsPeriod::fromRequest([])` falls
         * through to `DEFAULT` (`last_30_days`), so resolving unconditionally would narrow every
         * existing reader's figure to thirty days without anyone asking. With no `ss_period` this
         * screen answers byte-for-byte as before, and a test pins it.
         */
        $period = \App\Support\Analytics\ReportSavedPeriod::periodFor(
            \App\Support\Analytics\ReportSavedPeriod::TOP_FIVE, $request
        );

        $productQuery = Product::where('store_id', OperatorStoreSelection::reportStoreId());

        /*
         * ONE WINDOWED ORDER QUERY FOR ALL FOUR RANKINGS, and that is the whole risk on this
         * screen. Products, categories, brands and payment methods sit under one caption and all
         * four derive from this builder, so a period cannot reach some of them and not others.
         * Windowing one and not another is how a February chart ends up beside an all-time total
         * -- the confusion `showCountryOrderReport()` has now been fixed for twice, through two
         * different doors.
         *
         * `order_date`, not `created_at`: every other screen in this centre windows `order_date`,
         * and the merchant's own order list shows that column under the title "Date".
         *
         * The window JOINS the store predicate, it does not replace it. `Order` is not in
         * `config/tenancy.php`'s `scoped_models`, so nothing else would confine this read.
         */
        $orderQuery = Order::where('store_id', OperatorStoreSelection::reportStoreId())
            ->when($period !== null, fn ($query) => $query->whereBetween('order_date', [$period->from(), $period->to()]));

        [$productNames, $productCounts] = $this->topSellingProducts($orderQuery, $productQuery);

        /*
         * ANA-002 / GAP-221 -- THE TWO RANKINGS NO LONGER NEED `SUBSTRING_INDEX`, AND THAT IS WHY
         * THIS SCREEN CAN BE TESTED AT ALL.
         *
         * Both were a join of `orders.product_id` against a generated series 1..100:
         *
         *     ->on('products.id', '=', DB::raw("SUBSTRING_INDEX(SUBSTRING_INDEX(orders.product_id, ',', numbers.n), ',', -1)"))
         *       ->crossJoin(DB::raw("(SELECT 1 + a.N + b.N * 10 AS n FROM … ) AS numbers"))
         *
         * SQLite has neither function nor need for it, so driving `top-all-reports` in a Feature
         * test answered `General error: 1 no such function: SUBSTRING_INDEX` -- which is how this
         * screen's ranking, limit, tie-break and THREE store predicates came to have no suite
         * coverage of any kind, and why GAP-221 recorded its missing period as unbuildable.
         *
         * `TopSellersByOrderCount` computes the identical metric -- COUNT(DISTINCT orders.id) per
         * dimension name, ranked descending with a name tie-break, limited to five -- in two
         * ordinary queries plus PHP. Its docblock holds the full equivalence argument, the three
         * store predicates it keeps, and the ONE behaviour difference: the old series stopped at
         * the hundredth position of the list, so an order listing more than a hundred products
         * silently omitted the rest from a figure defined as "orders containing one of their
         * products". It reads the whole list.
         *
         * IT IS HANDED THE SAME `$orderQuery` AS THE OTHER CHARTS, not its own. Four rankings on
         * one screen under one caption must count the same orders; deriving the order set twice is
         * how a windowed chart ends up beside an all-time total, which is the confusion
         * `showCountryOrderReport()` has now been fixed for twice.
         */
        $top_sales = TopSellersByOrderCount::compute(
            TopSellersByOrderCount::CATEGORY,
            $orderQuery,
            OperatorStoreSelection::reportStoreId()
        );

        $top_brand_sales = TopSellersByOrderCount::compute(
            TopSellersByOrderCount::BRAND,
            $orderQuery,
            OperatorStoreSelection::reportStoreId()
        );

        $new_orders = (clone $orderQuery)->orderBy('id', 'DESC')->get();

        /*
         * P5-3f -- ONE METHOD WAS BECOMING SEVERAL BARS, and then none of them was ranked.
         *
         * `groupBy('payment_type')` grouped the RAW column with PHP's case-sensitive comparison,
         * while the same method is stored under several spellings -- cash on delivery alone has
         * three in `PaymentVerificationService::COD_PAYMENT_TYPES`, plus casing and whitespace
         * variants from the free-text column. So 'cod' and 'COD' were two separate bars competing
         * for the same five slots, which makes a "top five" wrong rather than merely unordered.
         *
         * Grouped case-insensitively on a trimmed key, and each group is DISPLAYED under the
         * spelling that occurs most often in it -- so the existing `__()` lookups in the view keep
         * working against the catalogue entries they already have, rather than being handed a
         * lower-cased key with no translation.
         *
         * The metric is unchanged and is what the card says: orders, counted once each. An order
         * carries one `payment_type`, so distinct orders and row count are the same thing here.
         */
        $paymentMethods = $new_orders
            ->groupBy(fn ($order) => mb_strtolower(trim((string) $order->payment_type)))
            ->map(function ($orders) {
                $spellings = $orders
                    ->map(fn ($order) => trim((string) $order->payment_type))
                    ->filter(fn ($spelling) => $spelling !== '')
                    ->countBy()
                    ->sortDesc();

                return [
                    'label' => (string) ($spellings->keys()->first() ?? ''),
                    'orders' => $orders->count(),
                ];
            })
            // `sortByDesc()` on an ARRAY key compares BOTH elements descending, so ties on the
            // order count resolved by REVERSE alphabet -- the opposite of the two SQL charts above,
            // whose name tie-break is ascending. Measured with this repository's own Collection:
            // seven methods of one order each kept g,f,e,d,c and dropped a and b. Orders descending,
            // then the label ascending AND CASE-FOLDED.
            //
            // The fold matters: PHP compares bytes, so without it every capital letter sorted before
            // every lower-case one ("Stripe" before "cod"), where the SQL charts' collation is
            // case-insensitive. The two now agree for the names this chart actually sees -- Latin
            // gateway and method names. They can still differ for a non-Latin name, because the
            // database orders by its collation weights and PHP by code point; that residue is
            // recorded rather than claimed away. The fold cannot create a tie of its own: groups are
            // keyed by the lower-cased label, so no two of them fold to the same string.
            ->sort(fn ($a, $b) => [$b['orders'], mb_strtolower($a['label'])] <=> [$a['orders'], mb_strtolower($b['label'])])
            ->take(5)
            ->mapWithKeys(fn ($group) => [$group['label'] => $group['orders']]);
        return view('reports.top_5_reports', [
            'paymentMethods' => $paymentMethods,
            'top_brand_sales' => $top_brand_sales,
            'top_sales' => $top_sales,
            'productNames' => $productNames,
            'productCounts' => $productCounts,
            // The caption follows the window. A true number under a false label is the defect
            // this workstream keeps fixing.
            'periodLabel' => $period === null ? __('All time') : $period->label(),
            'periodOptions' => \App\Support\Analytics\AnalyticsPeriod::options(),
            'periodKey' => $period === null ? '' : $period->key(),
            'periodFrom' => $period === null ? '' : $period->from()->toDateString(),
            'periodTo' => $period === null ? '' : $period->to()->toDateString(),
            'periodToday' => \Carbon\CarbonImmutable::now()->toDateString(),
            'periodClamped' => $period === null ? null : $period->clampNote(),
        ] + \App\Support\Analytics\ReportSavedPeriod::viewData(\App\Support\Analytics\ReportSavedPeriod::TOP_FIVE));
    }

    /**
     * The order-status breakdown.
     *
     * THREE THINGS WERE WRONG, and the first is the one that matters.
     *
     * 1. IT COUNTED SEVEN OF THE NINE STATUSES. The map was a fresh literal `0 => 'Pending' …
     *    6 => 'Shipped'`, while `delivered_status` carries nine values: `ORDER_STATUS_PARTIALLY_PAID`
     *    (7) and `ORDER_STATUS_PRE_ORDER` (8) existed and were simply absent, so for any store
     *    that uses them the pie, the bar and the line each showed a breakdown whose parts did
     *    not sum to the store's order count — and nothing on the screen said so. This is the
     *    same defect `HomeController::getOrderCounts()` already fixed for the dashboard, down to
     *    the `other` catch-all: a value outside 0-8 lands there and stays visible instead of
     *    disappearing. The labels now come from HomeController's constants rather than a second
     *    literal map, so the two cannot drift again.
     *
     * 2. IT STATED NO PERIOD. The query has no date filter at all — it is every order the store
     *    has ever taken — and the screen read as though it were current (PRD-001). It says
     *    "All time" now, because that is what it is.
     *
     * 3. THE LABELS WERE HARDCODED ENGLISH, so an Arabic merchant read English statuses on an
     *    otherwise Arabic page. They go through `__()` now.
     *
     * The wording of status 2 is deliberately `__('Cancel')` and not `__('Cancelled')`, which is
     * the better word: `Order::getDeliveredStatusStringAttribute()` says `Cancel`, and
     * `tests/Feature/ApiContract/OrderStatusTextTest.php` PINS that for the Flutter app. Using
     * the better word here would make the report disagree with the order list and with the app.
     * The wording is a contract question, recorded in the ledger, not this slice's to change.
     */
    /**
     * The five products appearing in the most orders, as two arrays the chart can consume.
     *
     * THE LABELS USED TO BE ATTACHED TO THE WRONG SLICES, and this is extracted so that can be
     * tested: the rest of `top_product()` joins with `SUBSTRING_INDEX`, which SQLite does not
     * have, so the screen cannot be rendered in the suite at all.
     *
     * What was wrong. The ids came out sorted by COUNT DESCENDING; the names then came from
     * `Product::whereIn('id', $ids)->get()->pluck('name')`, which returns rows in whatever order
     * the database gives — id order, in practice — while the counts stayed in count order. The
     * chart paired name[i] with count[j] for two different products, and nothing on the screen
     * could reveal it, because it was a pie in an empty div with no table to check against.
     *
     * Worse, the two arrays could be different LENGTHS: `whereIn` drops an id whose product has
     * been deleted or belongs to another store, while the counts array always had five, so every
     * slice after the gap shifted by one.
     *
     * Both are gone because the name and the count are carried together, keyed by id. The counts
     * are also computed from ONE fetch rather than re-fetching every order inside a loop over
     * five ids — six full table reads for one chart.
     *
     * `$productQuery` is already scoped to the caller's store, which matters: `Product` is NOT in
     * `config/tenancy.php`'s `scoped_models`, so an unscoped `Product::find()` reaches every
     * tenant's catalogue. An id that resolves to no product of this store is skipped rather than
     * named.
     *
     * @return array{0: list<string>, 1: list<int>} [names, counts], index-aligned
     */
    private function topSellingProducts($orderQuery, $productQuery): array
    {
        /*
         * P5-3f -- ONE ORDER COUNTS ONCE PER PRODUCT, which is what the card promises: "The five
         * products appearing in the most orders. Counts orders, not quantity or value."
         *
         * `orders.product_id` is a comma-joined list and TWO of its three writers build it with
         * no de-duplication -- `OrderController::store()` and `Api\DashboardController` both
         * `implode(',', array_column($request->products, 'product_id'))`, while only
         * `PaymentService` applies `array_unique`. So an order containing the same product on two
         * lines contributed 2 to a figure labelled "orders", and merchant-admin and Flutter orders
         * were inflated relative to storefront ones.
         *
         * `unique()` per order makes the count match its own label, and matches the metric the
         * category and brand charts use -- COUNT(DISTINCT orders.id) - so all four charts now rank
         * by the same thing.
         *
         * THE TIE-BREAK IS THE PRODUCT ID, ASCENDING, and an earlier version of this comment said
         * it was the name. It was neither: `countBy()->sortDesc()` keeps first-appearance order on
         * a tie, which follows the database's row order for a query with no ORDER BY, so the fifth
         * place appeared and disappeared between loads. `sortKeys()` first makes the stable sort
         * that follows break ties by id. A NAME tie-break would need the names of every candidate
         * product rather than only the five that survive, which is a wider query than this chart
         * is worth.
         */
        $countsById = (clone $orderQuery)->pluck('product_id')
            ->flatMap(fn ($ids) => collect(explode(',', (string) $ids))
                ->map(fn ($id) => (int) trim($id))
                ->filter(fn ($id) => $id > 0)
                ->unique()
                ->values())
            ->countBy()
            ->sortKeys()
            ->sortDesc()
            ->take(5);

        $namesById = (clone $productQuery)->whereIn('id', $countsById->keys()->all())
            ->pluck('name', 'id');

        $names = [];
        $counts = [];
        foreach ($countsById as $id => $count) {
            if (! isset($namesById[$id])) {
                continue;
            }
            $names[] = (string) $namesById[$id];
            $counts[] = (int) $count;
        }

        return [$names, $counts];
    }

    public function showOrderStatusReport(Request $request)
    {
        /*
         * ANA-002 / GAP-221 -- THE PERIOD, AND WHY IT IS OPT-IN.
         *
         * This screen counted ALL TIME and said so in a hardcoded `periodLabel`, which named the
         * limitation without removing it: a merchant could not ask how many orders were cancelled
         * last month.
         *
         * A PERIOD IS APPLIED ONLY WHEN ONE IS ASKED FOR, and that is deliberate.
         * `AnalyticsPeriod::fromRequest([])` falls through to `DEFAULT` (`last_30_days`), so
         * resolving unconditionally would silently narrow every existing reader's figure to the
         * last 30 days without anyone requesting it -- the same figure, quietly answering a
         * different question. With no `ss_period` in the query string the screen answers exactly
         * as before.
         *
         * IT USES `AnalyticsPeriod` AND NOT THE LEGACY `chart_data` VOCABULARY. Six report
         * screens post `chart_data=last-month|this-month|...` with a `Date` range parsed on
         * `' to '`; `/analytics` posts `ss_period` through `AnalyticsPeriod`, which CLAMPS the
         * span, labels it and yields a comparable baseline. GAP-221 names `AnalyticsPeriod` as
         * the building block and it is the one with tests and a clamp, so this converges on the
         * newer vocabulary rather than inventing a third. The legacy six are what should migrate.
         */
        $period = \App\Support\Analytics\ReportSavedPeriod::periodFor(
            \App\Support\Analytics\ReportSavedPeriod::ORDER_STATUS, $request
        );

        $labels = [
            \App\Http\Controllers\HomeController::ORDER_STATUS_PENDING        => __('Pending'),
            \App\Http\Controllers\HomeController::ORDER_STATUS_DELIVERED      => __('Delivered'),
            \App\Http\Controllers\HomeController::ORDER_STATUS_CANCEL         => __('Cancel'),
            \App\Http\Controllers\HomeController::ORDER_STATUS_RETURN         => __('Return'),
            \App\Http\Controllers\HomeController::ORDER_STATUS_CONFIRMED      => __('Confirmed'),
            \App\Http\Controllers\HomeController::ORDER_STATUS_PICKED_UP      => __('Picked Up'),
            \App\Http\Controllers\HomeController::ORDER_STATUS_SHIPPED        => __('Shipped'),
            \App\Http\Controllers\HomeController::ORDER_STATUS_PARTIALLY_PAID => __('Partially Paid'),
            \App\Http\Controllers\HomeController::ORDER_STATUS_PRE_ORDER      => __('Pre Order'),
        ];

        /*
         * THE AGGREGATION LIVES IN ONE PLACE (`ANA-002`). This screen and the admin-API door
         * ({@see \App\Http\Controllers\Api\OrderStatusAnalyticsApiController}) both read
         * `OrderStatusAnalytics::countsFor()`, so the panel and the admin app cannot disagree
         * about how many orders a store has in each status. The store predicate and the optional
         * window are the reader's; `Order` is in no `config/tenancy.php` `scoped_models` list, so
         * that predicate is the whole tenancy control.
         */
        $aggregate = \App\Support\Analytics\OrderStatusAnalytics::countsFor(
            (int) OperatorStoreSelection::reportStoreId(), $period
        );
        $byStatus = $aggregate['counts'];

        $orderStatusCounts = [];
        foreach ($labels as $value => $label) {
            $orderStatusCounts[$label] = (int) ($byStatus[$value] ?? 0);
        }

        /* Anything outside 0-8. Shown only when it is non-zero, so a healthy store does not
           carry an empty bucket, but never silently dropped. */
        $accounted = array_sum($orderStatusCounts);
        $total = $aggregate['total'];
        if ($total > $accounted) {
            $orderStatusCounts[__('Other')] = $total - $accounted;
        }

        return view('reports.orderStatusReport', [
            'orderStatusCounts' => $orderStatusCounts,
            'orderStatusTotal' => $total,
            // The caption follows the window. A true number under a false label is the defect
            // this workstream keeps fixing.
            'periodLabel' => $period === null ? __('All time') : $period->label(),
            'periodOptions' => \App\Support\Analytics\AnalyticsPeriod::options(),
            'periodKey' => $period === null ? '' : $period->key(),
            'periodFrom' => $period === null ? '' : $period->from()->toDateString(),
            'periodTo' => $period === null ? '' : $period->to()->toDateString(),
            'periodToday' => \Carbon\CarbonImmutable::now()->toDateString(),
            'periodClamped' => $period === null ? null : $period->clampNote(),
        ] + \App\Support\Analytics\ReportSavedPeriod::viewData(\App\Support\Analytics\ReportSavedPeriod::ORDER_STATUS));
    }

    public function showCountryOrderReport(Request $request)
    {
        // Country code mapping (this should ideally come from a more reliable source)
        $countryCodeMap = [
            'Afghanistan' => 'AF',
            'Albania' => 'AL',
            'Algeria' => 'DZ',
            'American Samoa' => 'AS',
            'Andorra' => 'AD',
            'Angola' => 'AO',
            'Anguilla' => 'AI',
            'Antarctica' => 'AQ',
            'Antigua and Barbuda' => 'AG',
            'Argentina' => 'AR',
            'Armenia' => 'AM',
            'Aruba' => 'AW',
            'Australia' => 'AU',
            'Austria' => 'AT',
            'Azerbaijan' => 'AZ',
            'Bahamas' => 'BS',
            'Bahrain' => 'BH',
            'Bangladesh' => 'BD',
            'Barbados' => 'BB',
            'Belarus' => 'BY',
            'Belgium' => 'BE',
            'Belize' => 'BZ',
            'Benin' => 'BJ',
            'Bermuda' => 'BM',
            'Bhutan' => 'BT',
            'Bolivia' => 'BO',
            'Bosnia and Herzegovina' => 'BA',
            'Botswana' => 'BW',
            'Brazil' => 'BR',
            'Brunei Darussalam' => 'BN',
            'Bulgaria' => 'BG',
            'Burkina Faso' => 'BF',
            'Burundi' => 'BI',
            'Cabo Verde' => 'CV',
            'Cambodia' => 'KH',
            'Cameroon' => 'CM',
            'Canada' => 'CA',
            'Cayman Islands' => 'KY',
            'Central African Republic' => 'CF',
            'Chad' => 'TD',
            'Chile' => 'CL',
            'China' => 'CN',
            'Colombia' => 'CO',
            'Comoros' => 'KM',
            'Congo' => 'CG',
            'Congo (Democratic Republic of the)' => 'CD',
            'Cook Islands' => 'CK',
            'Costa Rica' => 'CR',
            'Croatia' => 'HR',
            'Cuba' => 'CU',
            'Curaçao' => 'CW',
            'Cyprus' => 'CY',
            'Czech Republic' => 'CZ',
            'Denmark' => 'DK',
            'Djibouti' => 'DJ',
            'Dominica' => 'DM',
            'Dominican Republic' => 'DO',
            'Ecuador' => 'EC',
            'Egypt' => 'EG',
            'El Salvador' => 'SV',
            'Equatorial Guinea' => 'GQ',
            'Eritrea' => 'ER',
            'Estonia' => 'EE',
            'Eswatini' => 'SZ',
            'Ethiopia' => 'ET',
            'Fiji' => 'FJ',
            'Finland' => 'FI',
            'France' => 'FR',
            'Gabon' => 'GA',
            'Gambia' => 'GM',
            'Georgia' => 'GE',
            'Germany' => 'DE',
            'Ghana' => 'GH',
            'Greece' => 'GR',
            'Greenland' => 'GL',
            'Grenada' => 'GD',
            'Guam' => 'GU',
            'Guatemala' => 'GT',
            'Guernsey' => 'GG',
            'Guinea' => 'GN',
            'Guinea-Bissau' => 'GW',
            'Guyana' => 'GY',
            'Haiti' => 'HT',
            'Honduras' => 'HN',
            'Hong Kong' => 'HK',
            'Hungary' => 'HU',
            'Iceland' => 'IS',
            'India' => 'IN',
            'Indonesia' => 'ID',
            'Iran' => 'IR',
            'Iraq' => 'IQ',
            'Ireland' => 'IE',
            'Isle of Man' => 'IM',
            'Israel' => 'IL',
            'Italy' => 'IT',
            'Jamaica' => 'JM',
            'Japan' => 'JP',
            'Jersey' => 'JE',
            'Jordan' => 'JO',
            'Kazakhstan' => 'KZ',
            'Kenya' => 'KE',
            'Kiribati' => 'KI',
            'Korea (North)' => 'KP',
            'Korea (South)' => 'KR',
            'Kuwait' => 'KW',
            'Kyrgyzstan' => 'KG',
            'Laos' => 'LA',
            'Latvia' => 'LV',
            'Lebanon' => 'LB',
            'Lesotho' => 'LS',
            'Liberia' => 'LR',
            'Libya' => 'LY',
            'Liechtenstein' => 'LI',
            'Lithuania' => 'LT',
            'Luxembourg' => 'LU',
            'Macao' => 'MO',
            'Madagascar' => 'MG',
            'Malawi' => 'MW',
            'Malaysia' => 'MY',
            'Maldives' => 'MV',
            'Mali' => 'ML',
            'Malta' => 'MT',
            'Marshall Islands' => 'MH',
            'Mauritania' => 'MR',
            'Mauritius' => 'MU',
            'Mexico' => 'MX',
            'Micronesia' => 'FM',
            'Moldova' => 'MD',
            'Monaco' => 'MC',
            'Mongolia' => 'MN',
            'Montenegro' => 'ME',
            'Morocco' => 'MA',
            'Mozambique' => 'MZ',
            'Myanmar' => 'MM',
            'Namibia' => 'NA',
            'Nauru' => 'NR',
            'Nepal' => 'NP',
            'Netherlands' => 'NL',
            'New Zealand' => 'NZ',
            'Nicaragua' => 'NI',
            'Niger' => 'NE',
            'Nigeria' => 'NG',
            'North Macedonia' => 'MK',
            'Norway' => 'NO',
            'Oman' => 'OM',
            'Pakistan' => 'PK',
            'Palau' => 'PW',
            'Palestine' => 'PS',
            'Panama' => 'PA',
            'Papua New Guinea' => 'PG',
            'Paraguay' => 'PY',
            'Peru' => 'PE',
            'Philippines' => 'PH',
            'Poland' => 'PL',
            'Portugal' => 'PT',
            'Qatar' => 'QA',
            'Romania' => 'RO',
            'Russia' => 'RU',
            'Rwanda' => 'RW',
            'Saint Kitts and Nevis' => 'KN',
            'Saint Lucia' => 'LC',
            'Saint Vincent and the Grenadines' => 'VC',
            'Samoa' => 'WS',
            'San Marino' => 'SM',
            'Sao Tome and Principe' => 'ST',
            'Saudi Arabia' => 'SA',
            'Senegal' => 'SN',
            'Serbia' => 'RS',
            'Seychelles' => 'SC',
            'Sierra Leone' => 'SL',
            'Singapore' => 'SG',
            'Slovakia' => 'SK',
            'Slovenia' => 'SI',
            'Solomon Islands' => 'SB',
            'Somalia' => 'SO',
            'South Africa' => 'ZA',
            'South Sudan' => 'SS',
            'Spain' => 'ES',
            'Sri Lanka' => 'LK',
            'Sudan' => 'SD',
            'Suriname' => 'SR',
            'Sweden' => 'SE',
            'Switzerland' => 'CH',
            'Syria' => 'SY',
            'Taiwan' => 'TW',
            'Tajikistan' => 'TJ',
            'Tanzania' => 'TZ',
            'Thailand' => 'TH',
            'Timor-Leste' => 'TL',
            'Togo' => 'TG',
            'Tonga' => 'TO',
            'Trinidad and Tobago' => 'TT',
            'Tunisia' => 'TN',
            'Turkey' => 'TR',
            'Turkmenistan' => 'TM',
            'Tuvalu' => 'TV',
            'Uganda' => 'UG',
            'Ukraine' => 'UA',
            'United Arab Emirates' => 'AE',
            'United Kingdom' => 'GB',
            'United States of America' => 'US',
            'Uruguay' => 'UY',
            'Uzbekistan' => 'UZ',
            'Vanuatu' => 'VU',
            'Venezuela' => 'VE',
            'Vietnam' => 'VN',
            'Yemen' => 'YE',
            'Zambia' => 'ZM',
            'Zimbabwe' => 'ZW',
        ];

        /* ANA-002 / GAP-221. THE PERIOD IS OPT-IN. `AnalyticsPeriod::fromRequest([])` falls
           through to `last_30_days`, so resolving one unconditionally would silently narrow
           every existing reader's figure to the last thirty days without anyone asking. With no
           `ss_period` in the query string this screen answers exactly as it did before. The
           reasoning, and why this converges on `AnalyticsPeriod` rather than the legacy
           `chart_data` vocabulary the six already-filtered report screens use, is on
           showOrderStatusReport(). */
        $period = \App\Support\Analytics\ReportSavedPeriod::periodFor(
            \App\Support\Analytics\ReportSavedPeriod::ORDER_COUNTRY, $request
        );

        $billingData = \DB::table('order_billing_details')
            ->join('countries', 'order_billing_details.country', '=', 'countries.id')
            ->join('orders', 'order_billing_details.order_id', '=', 'orders.id')->where('orders.store_id', OperatorStoreSelection::reportStoreId())
            // The window JOINS the store predicate, it does not replace it. `Order` is not in
            // `config/tenancy.php`'s `scoped_models`, so nothing else would confine this.
            ->when($period !== null, fn ($query) => $query->whereBetween('orders.order_date', [$period->from(), $period->to()]))
            ->select('countries.name as country_name', \DB::raw('COUNT(order_billing_details.id) as total_orders'))
            ->groupBy('countries.name')
            ->get();

        /* THE SAME WINDOW ON BOTH QUERIES, AND THAT IS THE WHOLE RISK ON THIS SCREEN. `$total`
           comes off a separate count from the join above, and the footer prints the two
           TOGETHER: "Orders with a billing country: X of Y total orders". Windowing the join
           and not the count would put a February chart under an all-time total and tell the
           merchant their orders had lost their billing country -- the exact confusion this
           screen was fixed for once already, reintroduced through a different door. */
        $total = Order::where('store_id', OperatorStoreSelection::reportStoreId())
            ->when($period !== null, fn ($query) => $query->whereBetween('order_date', [$period->from(), $period->to()]))
            ->count();

        /* TWO NUMBERS THAT COUNT DIFFERENT THINGS USED TO SIT SIDE BY SIDE WITH NO EXPLANATION.
           `$total` is every order the store has taken. `$billingData` counts only orders that
           have a billing-detail row whose country resolves — so the per-country figures sum to
           something at or below `$total`, and the card showed "Total Order Is: N" beside a chart
           that did not add up to N. A merchant reading that concludes either the chart is broken
           or their orders are missing. Both numbers are now named for what they are, and the
           difference is stated rather than left to be inferred. */
        $withCountry = (int) $billingData->sum('total_orders');

        $formattedData = [];
        $unmapped = 0;
        foreach ($billingData as $data) {
            $countryCode = $countryCodeMap[$data->country_name] ?? null;
            if ($countryCode) {
                $formattedData[$countryCode] = ['pageviews' => $data->total_orders];
                continue;
            }

            /* A country the hardcoded map does not know used to be dropped with no `else` at
               all, so its orders vanished from the map and from any sum taken off it. It is
               counted here instead: the map still cannot draw it, but the reader is told it
               exists. */
            $unmapped += (int) $data->total_orders;
        }

        return view('reports.order_country_Report', [
            'total' => $total,
            'withCountry' => $withCountry,
            'unmapped' => $unmapped,
            'billingData' => $billingData,
            'formattedData' => $formattedData,
            // The caption follows the window. A true number under a false label is the defect
            // this workstream keeps fixing.
            'periodLabel' => $period === null ? __('All time') : $period->label(),
            'periodOptions' => \App\Support\Analytics\AnalyticsPeriod::options(),
            'periodKey' => $period === null ? '' : $period->key(),
            'periodFrom' => $period === null ? '' : $period->from()->toDateString(),
            'periodTo' => $period === null ? '' : $period->to()->toDateString(),
            'periodToday' => \Carbon\CarbonImmutable::now()->toDateString(),
            'periodClamped' => $period === null ? null : $period->clampNote(),
        ] + \App\Support\Analytics\ReportSavedPeriod::viewData(\App\Support\Analytics\ReportSavedPeriod::ORDER_COUNTRY));
    }

    /*
     * P2-05-3. THE STOCK BADGE A REPORT ROW SHOWS, derived from the one shared rule.
     * ============================================================================
     *
     * MEASURED on the live report before this existed. The status column -- header
     * "Stock status" -- was EMPTY on the low-stock and most-stocked tabs for every row, and the
     * out-of-stock tab showed a raw Bootstrap `bg-light-danger` pill. The other two were blank
     * because the partials gated on `stock_order_status` being one of four values and the products
     * carry NULL; had it read `allow`, the LOW-STOCK report would have shown a badge reading
     * **"In stock"** on every low row. Either way the column answered a different question from
     * the tab it sits in.
     *
     * `stock_order_status` is the merchant's BACKORDER POLICY (allow / not_allow), not a stock
     * level. Reading it as a level is the same category error as the two predicates this slice
     * already corrected: the setting means one thing and the screen said another.
     *
     * So the state is computed HERE, once, by `ProductDataTable::trackedStockState()` -- the same
     * function the product list's badge and the list's own filter use -- and handed to the view as
     * `stock_state`. The view stays dumb. `stock_status` is left in the payload untouched, because
     * the datatables column definitions still reference it and this slice removes no functionality.
     *
     * `stock_effective_low` repeats the rule in a figure, so the badge's title can state the
     * threshold the verdict was reached against rather than leaving the merchant to infer it --
     * exactly what `ProductDataTable` does for its own badge.
     *
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    private function withStockState(array $row, int $stock, $lowThreshold, int $fallback): array
    {
        $row['stock_state'] = \App\DataTables\ProductDataTable::trackedStockState(
            $stock,
            $lowThreshold,
            $fallback
        );
        $row['stock_effective_low'] = (int) ($lowThreshold ?: 0) ?: $fallback;

        return $row;
    }

    public function getLowStockProducts(Request $request)
    {
        session()->put('stock_active_tab', 'pills-low-stock-tab');

        return datatables()->of($this->lowStockRows())
            ->addColumn('stock_status', function ($product) {
                return view('reports.low_stock_status', compact('product'));
            })->addColumn('action', function ($product) {
                return view('reports.low_stock_action', compact('product'));
            })
            ->rawColumns(['action'])->make(true);
    }

    /**
     * `ANA-003`(c) — THE ROWS, SPLIT OFF THE HTTP HANDLER SO THE FILE AND THE SCREEN CANNOT DISAGREE.
     *
     * This body was the handler's. The server-side CSV export is a SECOND reader of it, and a second
     * copy of the predicate would be a FOURTH answer to "is this product low" -- P2-05-3 exists
     * because there were three (the catalogue said LOW, this report omitted the row, and the
     * out-of-stock report listed it as out, for one row of one table). So there is one body and two
     * callers.
     *
     * WHAT STAYED IN THE HANDLER, deliberately: `session()->put('stock_active_tab', ...)`. The tab
     * the merchant last looked at is a property of VISITING the screen, and an export must not move
     * it -- downloading the out-of-stock file would otherwise leave the page reopening on a tab the
     * merchant did not choose. Nothing else moved: the queries, the thresholds, the predicate and
     * every note below are unchanged, line for line.
     *
     * @return list<array<string, mixed>>
     */
    private function lowStockRows(): array
    {
        $products = Product::where('store_id', OperatorStoreSelection::reportStoreId())
            ->get();

        /*
         * P2-05-3. The fallback threshold, resolved FROM THE SAME STORE AS THE PRODUCTS ABOVE.
         * P1-SEC-26 recorded why the explicit store argument matters and the sibling
         * getOutOfStockProducts() already carries that fix: a no-argument getAdminAllSetting()
         * resolves from the CALLER, and for a staff member it walks up to created_by and reads the
         * OWNER's current_store -- so a staff member whose owner is in another store would judge
         * this store's stock by that other store's threshold. This report had no fallback at all,
         * so it had no such bug to fix; introducing the fallback introduces the hazard, and it is
         * closed in the same line that creates it.
         */
        $lowStockFallback = \App\DataTables\ProductDataTable::stockFallbackThreshold(
            getAdminAllSetting(null, OperatorStoreSelection::reportStoreId())
        );

        $low_stock_products = [];

        foreach ($products as $product) {
            if ($product->variant_product == 0) {
                /*
                 * P2-05-3. ONE RULE, SHARED WITH THE PRODUCT LIST. This was
                 * `$product->product_stock <= $product->low_stock_threshold` -- a direct
                 * comparison with NO FALLBACK -- while the product list treats a per-product
                 * threshold of 0 as UNSET and falls back to the store's out_of_stock_threshold
                 * (ProductDataTable::trackedStockState, shared with the list's own filter so the
                 * badge and the filter cannot disagree).
                 *
                 * MEASURED CONSEQUENCE, with low_stock_threshold = 0, stock = 3 and a store
                 * threshold of 5: the product list said LOW STOCK, this report OMITTED the product
                 * (3 <= 0 is false), and the out-of-stock report LISTED it as out. Three answers
                 * for one row of one table. StockReportPredicateTest drives all three.
                 */
                if ($product->track_stock == 1
                    && \App\DataTables\ProductDataTable::trackedStockState(
                        (int) $product->product_stock,
                        $product->low_stock_threshold,
                        $lowStockFallback
                    ) === 'low') {
                    $low_stock_product = [
                        'product_name' => $product->name,
                        'stock_status' => $product->stock_order_status,
                        'stock' => $product->product_stock,
                        'category' => $product->ProductData->name,
                        'product_id' => $product->id,
                    ];
                    $low_stock_products[] = $this->withStockState(
                        $low_stock_product,
                        (int) $product->product_stock,
                        $product->low_stock_threshold,
                        $lowStockFallback
                    );
                }
            } else {
                $product_stocks = ProductVariant::where('product_id', $product->id)->get();

                foreach ($product_stocks as $stock) {
                    $variationOptions = explode(',', $stock->variation_option);

                    /*
                     * P2-05-3, the variant twin. `manage_stock` in `variation_option` is the
                     * variant's equivalent of the parent's `track_stock`, so it stays; the
                     * comparison moves onto the shared rule with the SAME fallback. The product
                     * list renders "In Variant" for a variant product -- it makes no stock claim
                     * at the parent row and defers to the variant -- so the variant row is the
                     * authority here, judged by the same predicate.
                     */
                    if (in_array('manage_stock', $variationOptions)
                        && \App\DataTables\ProductDataTable::trackedStockState(
                            (int) $stock->stock,
                            $stock->low_stock_threshold,
                            $lowStockFallback
                        ) === 'low') {
                        $low_stock_product = [
                            'product_name' => $product->name . '(' . $stock->variant . ')',
                            'category' => $product->ProductData->name,
                            'product_id' => $product->id,
                        ];
                        if ($stock->stock_order_status == 'allow') {
                            $low_stock_product['stock_status'] = 'in_stock';
                        } elseif ($stock->stock_order_status == 'on_backorder') {
                            $low_stock_product['stock_status'] = 'out of stock';
                        }


                        $low_stock_product['stock'] = $stock->stock;

                        $low_stock_products[] = $this->withStockState(
                            $low_stock_product,
                            (int) $stock->stock,
                            $stock->low_stock_threshold,
                            $lowStockFallback
                        );
                    }
                }
            }
        }

        return $low_stock_products;
    }

    public function getOutOfStockProducts(Request $request)
    {
        session()->put('stock_active_tab', 'pills-out-of-stock-tab');

        return datatables()->of($this->outOfStockRows())->editColumn('stock_status', function ($product) {
            return view('reports.out_stock_status', compact('product'));
        })->addColumn('action', function ($product) {
            return view('reports.out_stock_action', compact('product'));
        })
            ->rawColumns(['action'])->make(true);
    }

    /**
     * `ANA-003`(c) — THE ROWS, SPLIT OFF THE HTTP HANDLER SO THE FILE AND THE SCREEN CANNOT DISAGREE.
     *
     * This body was the handler's. The server-side CSV export is a SECOND reader of it, and a second
     * copy of the predicate would be a FOURTH answer to "is this product low" -- P2-05-3 exists
     * because there were three (the catalogue said LOW, this report omitted the row, and the
     * out-of-stock report listed it as out, for one row of one table). So there is one body and two
     * callers.
     *
     * WHAT STAYED IN THE HANDLER, deliberately: `session()->put('stock_active_tab', ...)`. The tab
     * the merchant last looked at is a property of VISITING the screen, and an export must not move
     * it -- downloading the out-of-stock file would otherwise leave the page reopening on a tab the
     * merchant did not choose. Nothing else moved: the queries, the thresholds, the predicate and
     * every note below are unchanged, line for line.
     *
     * @return list<array<string, mixed>>
     */
    private function outOfStockRows(): array
    {
        $products = Product::where('store_id', OperatorStoreSelection::reportStoreId())
            ->get();
        $out_of_stock_products = [];
        // P1-SEC-26: the THRESHOLD must come from the same store as the PRODUCTS above. A no-argument getAdminAllSetting() resolves it
        // from the caller instead, and for a STAFF member it walks up to created_by and then reads the OWNER's current_store -- so a
        // staff member whose owner is currently in another store judged this store's stock by that other store's threshold.
        $settings = getAdminAllSetting(null, OperatorStoreSelection::reportStoreId());

        /*
         * P2-05-3. The same fallback the product list uses, off the store-scoped settings above --
         * and IT DOES NOT AFFECT THIS REPORT'S VERDICT, which is worth stating so that nobody
         * later "fixes" an out-of-stock complaint by tuning this setting.
         *
         * `trackedStockState()` returns 'out' on `$stock <= 0` alone; the threshold only moves the
         * 'low' boundary. MEASURED: forcing this value to 99 changes nothing -- all five cases in
         * StockReportPredicateTest still pass -- while forcing the LOW report's fallback to 0 fails
         * it. So it is passed for one shared call shape across both reports, not because the out
         * verdict depends on it. The setting is a low-stock fallback; reading it as an
         * out-of-stock LEVEL is exactly the defect this slice removed.
         */
        $outStockFallback = \App\DataTables\ProductDataTable::stockFallbackThreshold($settings);

        foreach ($products as $product) {
            if ($product->variant_product == 0) {
                /*
                 * P2-05-3. THE SAME SHARED RULE, and this leg was wrong in the OPPOSITE direction
                 * to the low-stock report. It used the store's out_of_stock_threshold as the OUT
                 * boundary, so a product with 3 units against a threshold of 5 was reported out of
                 * stock -- while the product list calls a tracked product out only at ZERO and
                 * calls that one LOW. The setting is a LOW-stock fallback in the list's rule, not
                 * an out-of-stock level, and reading it as one is what produced a product listed
                 * simultaneously as low on the catalogue and out in the report.
                 */
                if ($product->track_stock == 1
                    && \App\DataTables\ProductDataTable::trackedStockState(
                        (int) $product->product_stock,
                        $product->low_stock_threshold,
                        $outStockFallback
                    ) === 'out') {
                    $out_of_stock_product = [
                        'product_name' => $product->name,
                        'stock_status' => $product->stock_order_status,
                        'stock' => $product->product_stock,
                        'category' => $product->ProductData->name,
                        'product_id' => $product->id,
                    ];
                    $out_of_stock_products[] = $this->withStockState(
                        $out_of_stock_product,
                        (int) $product->product_stock,
                        $product->low_stock_threshold,
                        $outStockFallback
                    );
                }
            } else {
                $product_stocks = ProductVariant::where('product_id', $product->id)->get();

                foreach ($product_stocks as $stock) {
                    $variationOptions = explode(',', $stock->variation_option);
                    /* P2-05-3, the variant twin of the leg above. Same rule, same fallback. */
                    if (in_array('manage_stock', $variationOptions)
                        && \App\DataTables\ProductDataTable::trackedStockState(
                            (int) $stock->stock,
                            $stock->low_stock_threshold,
                            $outStockFallback
                        ) === 'out') {
                        $out_of_stock_product = [
                            'product_name' => $product->name . '(' . $stock->variant . ')',
                            'stock_status' => $stock->stock_order_status,
                            'stock' => $stock->stock,
                            'category' => $product->ProductData->name,
                            'product_id' => $product->id,
                        ];
                        $out_of_stock_products[] = $this->withStockState(
                            $out_of_stock_product,
                            (int) $stock->stock,
                            $stock->low_stock_threshold,
                            $outStockFallback
                        );
                    }
                }
            }
        }


        return $out_of_stock_products;
    }

    public function getMostStockedProducts(Request $request)
    {
        session()->put('stock_active_tab', 'pills-most-stocked-tab');

        return datatables()->of($this->mostStockedRows())->editColumn('stock_status', function ($product) {
            return view('reports.most_stock_status', compact('product'));
        })->addColumn('action', function ($product) {
            return view('reports.most_stock_action', compact('product'));
        })
            ->rawColumns(['action'])->make(true);
    }

    /**
     * `ANA-003`(c) — THE ROWS, SPLIT OFF THE HTTP HANDLER SO THE FILE AND THE SCREEN CANNOT DISAGREE.
     *
     * This body was the handler's. The server-side CSV export is a SECOND reader of it, and a second
     * copy of the predicate would be a FOURTH answer to "is this product low" -- P2-05-3 exists
     * because there were three (the catalogue said LOW, this report omitted the row, and the
     * out-of-stock report listed it as out, for one row of one table). So there is one body and two
     * callers.
     *
     * WHAT STAYED IN THE HANDLER, deliberately: `session()->put('stock_active_tab', ...)`. The tab
     * the merchant last looked at is a property of VISITING the screen, and an export must not move
     * it -- downloading the out-of-stock file would otherwise leave the page reopening on a tab the
     * merchant did not choose. Nothing else moved: the queries, the thresholds, the predicate and
     * every note below are unchanged, line for line.
     *
     * @return list<array<string, mixed>>
     */
    private function mostStockedRows(): array
    {
        $products = Product::where('store_id', OperatorStoreSelection::reportStoreId())
            ->get();
        $most_stocked_products = [];
        $product_data = [];

        /*
         * P2-05-3. The same fallback the other two tabs and the product list use, resolved from the
         * SAME store as the products -- see getLowStockProducts() for why the explicit store
         * argument is load-bearing (P1-SEC-26).
         *
         * This report's MEMBERSHIP is deliberately NOT changed: it ranks by quantity and takes the
         * top ten, which is a different question from "is this low". Only the status BADGE moves
         * onto the shared rule, because that badge was empty for every row.
         */
        $mostStockedFallback = \App\DataTables\ProductDataTable::stockFallbackThreshold(
            getAdminAllSetting(null, OperatorStoreSelection::reportStoreId())
        );

        foreach ($products as $product) {
            if ($product->variant_product == 0) {
                if ($product->track_stock == 1 && $product->product_stock != 0 && $product->product_stock > 0) {
                    $product_data[] = $this->withStockState([
                        'product_name' => $product->name,
                        'stock_status' => $product->stock_order_status,
                        'stock' => $product->product_stock, // Use product_stock here
                        'category' => $product->ProductData->name,
                        'product_id' => $product->id,
                    ], (int) $product->product_stock, $product->low_stock_threshold, $mostStockedFallback);
                }
            } else {
                $product_stocks = ProductVariant::where('product_id', $product->id)->get();

                foreach ($product_stocks as $stock) {
                    $variationOptions = explode(',', $stock->variation_option);
                    if (in_array('manage_stock', $variationOptions) && $stock->stock != 0 && $stock->stock > 0) {
                        $product_data[] = [
                            'product_name' => $product->name . '(' . $stock->variant . ')',
                            'category' => $product->ProductData->name,
                            'product_id' => $product->id,
                        ];
                        if ($stock->stock_order_status == 'allow') {
                            $product_data[count($product_data) - 1]['stock_status'] = 'in_stock';
                        } elseif ($stock->stock_order_status == 'on_backorder' || $stock->stock_order_status == 'not_allow') {
                            $product_data[count($product_data) - 1]['stock_status'] = 'out_of_stock';
                        }

                        $product_data[count($product_data) - 1]['stock'] = $stock->stock; // Use stock here

                        /*
                         * P2-05-3. Decorated AFTER the index mutations above, not at the push: this
                         * leg builds the row and then adds `stock_status` and `stock` by index, so
                         * decorating at the push would hand the helper a row without its quantity
                         * and the badge's title would read a zero it never measured.
                         */
                        $product_data[count($product_data) - 1] = $this->withStockState(
                            $product_data[count($product_data) - 1],
                            (int) $stock->stock,
                            $stock->low_stock_threshold,
                            $mostStockedFallback
                        );
                    }
                }
            }
        }

        usort($product_data, function ($stocks, $stock_data) {
            return $stock_data['stock'] - $stocks['stock'];
        });

        $most_stocked_products = array_slice($product_data, 0, 10);

        return $most_stocked_products;
    }

    /**
     * `ANA-003`(c) — THE STOCK REPORT AS A FILE. One route, one tab at a time.
     * =============================================================================================
     *
     * WHY THE SCREEN HAD NONE. Measured by grep over `resources/views/reports/`: thirteen report
     * views carry a download control and three carry none -- this one, the delivery-performance
     * report and the finance report. The stock tables' DataTables `buttons` arrays hold reset and
     * reload only. A merchant could read a low-stock list and had no way to take it to a supplier.
     *
     * ONE TAB PER DOWNLOAD, NOT ALL THREE IN ONE FILE. The three tabs answer three DIFFERENT
     * questions over three different populations -- and the third is a top-ten ranking rather than a
     * warning list. Stacking them would produce a file whose rows mean different things depending on
     * which block they sit in, which is the one thing a spreadsheet reader cannot see. Each tab's
     * card therefore carries its own control, exactly as each carries its own table.
     *
     * AN UNKNOWN `tab` IS REFUSED, NOT DEFAULTED. Silently exporting the low-stock list for
     * `?tab=anything` would hand back a file whose first row names a report the merchant did not
     * ask for -- "a true number under a false label", which is the defect the sibling report
     * handlers' notes keep recording. `StockReportCsv::knows()` is an ALLOWLIST of three keys, so an
     * unthought-of spelling is refused by default rather than matched by a denylist.
     *
     * THE ROWS COME FROM THE SCREEN'S OWN BUILDERS -- `lowStockRows()`, `outOfStockRows()`,
     * `mostStockedRows()`, the same methods the three datatable handlers call. Nothing is queried,
     * filtered or re-judged here. The store is resolved inside them by
     * `OperatorStoreSelection::reportStoreId()`, which is also why this handler adds no store
     * refusal of its own: the datatable handlers have none either, so an operator with no store
     * chosen gets an empty table AND an empty file, which agree.
     *
     * THE FILENAME IS A LITERAL FROM THIS FILE AND NEVER THE QUERY STRING -- see `csvDownload()`.
     */
    public function stock_report_export(Request $request)
    {
        $tab = (string) $request->query('tab', '');

        if (! StockReportCsv::knows($tab)) {
            return redirect()->route('reports.stock_report')
                ->with('error', __('That stock report does not exist.'));
        }

        /*
         * THE FILENAME IS TAKEN FROM THE MATCHED ARM, NOT FROM `$tab`. The two hold the same three
         * characters after the allowlist above, so this is belt and braces -- but it means a reader
         * can see that no request byte reaches the header without having to trace the guard.
         */
        [$productRows, $filename] = match ($tab) {
            StockReportCsv::LOW => [$this->lowStockRows(), 'stock-report-low-stock.csv'],
            StockReportCsv::OUT => [$this->outOfStockRows(), 'stock-report-out-of-stock.csv'],
            StockReportCsv::MOST => [$this->mostStockedRows(), 'stock-report-most-stocked.csv'],
        };

        return $this->csvDownload(StockReportCsv::rows($tab, $productRows), $filename);
    }

    /**
     * ONE CSV RESPONSE SHAPE FOR THE THREE EXPORTS `ANA-003`(c) ADDS.
     *
     * `MerchantAnalyticsController::exportCustomReport()` is the precedent and this is its response,
     * verbatim: `FigureCsv::render()` for the bytes (RFC 4180 through PHP's own writer, a UTF-8 BOM
     * so Excel on Windows reads Arabic as Arabic, and the formula guard), `text/csv; charset=UTF-8`,
     * and an `attachment` disposition.
     *
     * A FIXED FILENAME, AND THE GUARD IS WHAT MAKES THAT CHECKABLE. That precedent's note explains
     * the rule -- a merchant-typed name in a `Content-Disposition` header is a header-injection
     * surface and a cross-browser encoding problem at once, and neither is worth solving to save a
     * reader one glance at row 1. Here the rule is ENFORCED rather than observed: a filename that is
     * not lowercase letters, digits and hyphens followed by `.csv` throws, so no future caller can
     * interpolate a product name, a period or a store name into the header by accident. A CR or LF
     * -- the whole of header injection -- cannot pass that pattern.
     *
     * @param  list<list<string>>  $rows
     */
    private function csvDownload(array $rows, string $filename): \Illuminate\Http\Response
    {
        if (preg_match('/^[a-z0-9-]+\.csv$/', $filename) !== 1) {
            throw new \InvalidArgumentException(
                'A report download filename must be a literal of this controller, not caller text.'
            );
        }

        return response(FigureCsv::render($rows), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }
    /**
     * NARROW A REPORT CHART'S CALLER-SUPPLIED ID SELECTION TO THE CURRENT STORE, IN SQL.
     * =============================================================================================
     *
     * WHY THIS EXISTS. `order_category_reports` and `order_brand_reports` take their selection
     * straight off the query string and used to resolve each id with a bare `Category::find()` /
     * `ProductBrand::find()` -- ten such calls per handler. Neither model filters by tenant:
     * `Category` registers `App\Scopes\StoreScope` and carries `BelongsToStore`, but it is absent
     * from `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` short-circuits
     * and the scope adds NO predicate for ANY principal; `ProductBrand` registers no global scope
     * at all. So `find()` reached every tenant's rows and each resolved row's `name` became a
     * chart series name -- in the `NetSaleTotal` JSON, in the rendered stat cards, and in the
     * session `category_order_export` / `brand_order_export` replay. Resolving in SQL against
     * `store_id` closes it: a foreign id does not come back, so there is no name and no series.
     * Covered by `tests/Feature/Security/ReportCategoryBrandTenantScopeTest`.
     *
     * WHAT IT DELIBERATELY DOES NOT DO.
     *
     *   * It does not touch the money. Every period branch keeps its own
     *     `Order::where('store_id', getCurrentStore())` -- which is what kept foreign FIGURES out
     *     of reach throughout, and why this finding is a name disclosure and not a data breach.
     *     This reads the same `getCurrentStore()`, so the two predicates cannot drift apart.
     *   * It does not filter `status`. `find()` ignored it and so does this: the chart is an admin
     *     screen and a merchant may legitimately chart a disabled category of their own. (The two
     *     SELECTOR screens, `OrderSaleCategoryReport` and `OrderSaleBrandReport`, do filter
     *     `status = 1`. That asymmetry is why the leak reached names that are not even public on
     *     the victim's own storefront. Narrowing this read by status as well would not improve it
     *     -- it would only remove a capability from the owner of the row.)
     *   * It does not narrow the PLATFORM OPERATOR. A plain predicate would, and today the
     *     operator may name any tenant's id (and sees zeros, because their order query is still
     *     `getCurrentStore()`-scoped). That capability is worth nothing, but taking it away is an
     *     AUTHORIZATION-POLICY change, which needs owner approval. So the operator keeps the same
     *     exemption `CategoryController::categoryIsOutsideCurrentStore()` already grants, with the
     *     same EXACT-CASE comparison -- which also fails SAFE: a non-canonical `'Super Admin'` is
     *     treated as a merchant and narrowed, never exempted.
     *
     * THE RETURN TYPE IS LOAD-BEARING. DO NOT "SIMPLIFY" IT WITH `->all()`.
     *   * An empty selection comes back UNCHANGED, so each caller's own `empty($selected)` default
     *     still fires. (This note used to add "and, in the brand handler's first two branches, its
     *     `$selected ?? ...`". Those two branches now test `empty($selectedBrand)` instead, so the
     *     parenthesis described a caller shape that no longer exists.) And
     *     the "All Categories" / "All Brands" series -- which are decided from the RAW
     *     `$request->selected*`, untouched here -- behave exactly as before.
     *   * A selection that survives nothing comes back as an EMPTY COLLECTION, and `empty()` on an
     *     object is always false in PHP. That is what preserves today's behaviour for a selection
     *     resolving to no rows: an empty chart, NOT a silent fallback to every row this store owns.
     *     Returning `[]` here would flip that, and a request naming only foreign ids would answer
     *     with the caller's whole catalogue instead of nothing.
     *
     * It is at the END of the class, away from its nine call sites, on purpose:
     * `tests/Feature/Tenancy/RawQueryTenancyInventoryTest` cites a line of this file by number and
     * inserting anything above it would make that citation stale.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $model  Category or ProductBrand
     * @param  mixed  $selected  whatever the request supplied
     * @return mixed  the input unchanged, or a Collection of ids this store really owns
     */
    private function reportSelectionWithinCurrentStore(string $model, $selected)
    {
        // Nothing was selected, so there is nothing to narrow: hand it straight back and let the
        // caller's own default run. Note `empty('0')` is true, which is also how the callers'
        // existing defaults read a `selected*=0`, so that case is unchanged too.
        if (empty($selected)) {
            return $selected;
        }

        $actor = auth()->user();

        if ($actor !== null && $actor->type === \App\Policies\UserPolicy::PLATFORM_ADMIN) {
            return $selected;
        }

        /*
         * GAP-223(b), AND THIS LINE IS A NO-OP FOR THE OPERATOR -- stated because an earlier version
         * of this comment claimed otherwise and the claim was false.
         *
         * The operator bypass twelve lines up returns `$selected` UNNARROWED, so a `'super admin'`
         * never reaches here and the selection was never narrowed to store 1 for them. What this
         * change does is keep the resolver consistent for everyone else, where `getCurrentStore()`
         * already answered null and `empty()` already sent them to the empty collection below. So:
         * behaviour-preserving, one definition instead of two.
         *
         * THE BYPASS ITSELF IS PRE-EXISTING AND LEFT ALONE. It lets an operator name ids from any
         * tenant in a filter, which is a real cross-tenant capability -- but removing it would
         * NARROW an operator who HAS chosen a store, which is not what GAP-223(b) is about and would
         * change a live screen beyond the owner's direction. Recorded, not altered.
         */
        $currentStore = OperatorStoreSelection::reportStoreId();

        // AN UNRESOLVED TENANT IS OUTSIDE, NOT EVERYWHERE. `StoreScope` fails OPEN on a null
        // tenant by design (`null_tenant => 'open'`), and a predicate whose whole job is to hold
        // where the scope adds nothing must not inherit that.
        if (empty($currentStore)) {
            return collect();
        }

        // FILTER_VALIDATE_INT, not is_numeric: is_numeric accepts '5.9' and rejects '5abc', while
        // MySQL coerces '5abc' to row 5 in a `WHERE id = ?` comparison. flatten() because a
        // query string can nest arrays, and a nested array reaching whereIn() is a SQL error.
        $ids = collect($selected)
            ->flatten()
            ->map(static fn ($id) => filter_var($id, FILTER_VALIDATE_INT))
            ->reject(static fn ($id) => $id === false)
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return collect();
        }

        $owned = $model::where('store_id', $currentStore)->whereIn('id', $ids)->pluck('id');

        // Back in the CALLER'S order, not the database's. The callers push one `NetSaleTotal`
        // series per id in iteration order, so returning `$owned` directly would silently
        // re-order the chart legend for a merchant who picked their own categories in any order
        // other than ascending id. intersect() keeps this collection's order, so a legitimate
        // selection comes back byte-identical to what it was before this guard existed.
        return collect($ids)->intersect($owned)->values();
    }

    /**
     * SECTION 04-D, BULLET 10 -- «تقارير أداء لشركات التوصيل من بيانات فعلية».
     * =============================================================================================
     *
     * The merchant's carrier-performance screen. All the reading is in
     * {@see \App\Support\Shipping\CarrierPerformance}, whose docblock carries the whole argument:
     * why there is no on-time rate (the schema records when things HAPPENED and never when they
     * were DUE), why there is no money column, and why both store predicates are written out.
     *
     * APPENDED AT THE END OF THE CLASS DELIBERATELY. Eleven absolute line citations point into this
     * file from documents and tests, and an insertion above any of them is a silent break --
     * `CLAUDE.md` §3 records a 14-line guard breaking eight citations at once and a required CI job
     * finding one of them 35 minutes in. A new method at the end moves nothing.
     *
     * THE GATE IS THE MIDDLEWARE AND NOT A LIMB HERE. `ReportPermission` is attached in this
     * class's constructor and resolves `deliveryPerformanceReport` to `Manage Order Reports`
     * through its own `ACTIONS` map, so the operator-first ordering, the tenant-owner limb and the
     * permission live in one place for all thirty-seven handlers.
     * `ReportAuthorizationTest` asserts that every routed action of this controller is mapped, so
     * adding the route without the map entry fails CI rather than falling back to a different
     * permission.
     *
     * THE STORE COMES FROM `OperatorStoreSelection::reportStoreId()` AND FROM NO REQUEST KEY. A
     * platform operator with no store selected resolves `NO_STORE` (0), which matches no row, so
     * the screen is empty rather than being store 1's -- `getCurrentStore()` answers a literal 1
     * for that principal, and store 1 is a real merchant's.
     */
    public function deliveryPerformanceReport(Request $request)
    {
        $storeId = OperatorStoreSelection::reportStoreId();

        if ($storeId === OperatorStoreSelection::NO_STORE) {
            OperatorStoreSelection::logRefusal('deliveryPerformanceReport');
        }

        /*
         * `AnalyticsPeriod` DIRECTLY, AND NOT `ReportSavedPeriod`. The five screens that carry a
         * SAVED period are rows of `ReportSavedPeriod::SCREENS`, and each row also needs a
         * `SavedViewPolicy` screen permission and a `TableFilterMemory` vocabulary entry -- a
         * separate mechanism with its own authorisation surface, which this slice is not the place
         * to extend. The screen still speaks the `ss_period` vocabulary, so it converges on the
         * newer one rather than inventing a third, and a saved period can be added later by making
         * it a row without changing anything here.
         *
         * A PERIOD IS APPLIED ONLY WHEN ONE IS ASKED FOR. `fromRequest([])` falls through to
         * `last_30_days`, so resolving unconditionally would answer a narrower question than the
         * merchant asked -- the same mistake `showOrderStatusReport` records avoiding.
         */
        $period = $request->filled(\App\Support\Analytics\AnalyticsPeriod::KEY_PERIOD)
            ? \App\Support\Analytics\AnalyticsPeriod::fromRequest($request->query())
            : null;

        $rows = \App\Support\Shipping\CarrierPerformance::forStore($storeId, $period);

        return view('reports.delivery_performance', [
            'carrierRows' => $rows,
            'carrierTotals' => \App\Support\Shipping\CarrierPerformance::totals($rows),
            // The caption follows the window. A true number under a false label is the defect the
            // sibling report screens' docblocks keep recording.
            'periodLabel' => $period === null ? __('All time') : $period->label(),
            'periodOptions' => \App\Support\Analytics\AnalyticsPeriod::options(),
            'periodKey' => $period === null ? '' : $period->key(),
            'periodFrom' => $period === null ? '' : $period->from()->toDateString(),
            'periodTo' => $period === null ? '' : $period->to()->toDateString(),
            'periodToday' => \Carbon\CarbonImmutable::now()->toDateString(),
            'periodClamped' => $period === null ? null : $period->clampNote(),
            /*
             * `ANA-003`(c). WHAT THE DOWNLOAD LINK SENDS. The period as it was ASKED for, so the
             * file is the screen -- `AnalyticsPeriod::asAsked()` carries the measured defect this
             * prevents: a merchant who filtered to a week and pressed Download got thirty days,
             * because the handler resolved a period and the PAGE never sent one.
             */
            'exportQuery' => \App\Support\Analytics\AnalyticsPeriod::asAsked($request),
        ]);
    }

    /**
     * `ANA-003`(c) — THE CARRIER TABLE AS A FILE. The report a merchant most wants off the screen.
     * =============================================================================================
     *
     * SAME STORE, SAME PERIOD, SAME SERVICE, SAME REFUSAL LOG as `deliveryPerformanceReport()` --
     * the four lines above the view call are reproduced exactly, including the `logRefusal()` for an
     * operator with no store chosen and the OPT-IN period. A period applied unconditionally would
     * answer a narrower question than the merchant asked: `AnalyticsPeriod::fromRequest([])` falls
     * through to `last_30_days`, so a bare export would quietly be a 30-day export while the screen
     * beside it showed all time.
     *
     * THE PERIOD LABEL TRAVELS INTO THE FILE, because the caption must follow the window. A true
     * number under a false label is the defect this screen's siblings keep recording, and in a file
     * it is worse: the page is gone and the label is all that is left.
     *
     * `CarrierPerformanceCsv` does the rest and computes nothing -- see its docblock for why every
     * one of the screen's hints becomes a column of its own.
     */
    public function delivery_performance_export(Request $request)
    {
        $storeId = OperatorStoreSelection::reportStoreId();

        if ($storeId === OperatorStoreSelection::NO_STORE) {
            OperatorStoreSelection::logRefusal('delivery_performance_export');
        }

        $period = $request->filled(\App\Support\Analytics\AnalyticsPeriod::KEY_PERIOD)
            ? \App\Support\Analytics\AnalyticsPeriod::fromRequest($request->query())
            : null;

        $rows = \App\Support\Shipping\CarrierPerformance::forStore($storeId, $period);

        return $this->csvDownload(
            CarrierPerformanceCsv::rows(
                $rows,
                \App\Support\Shipping\CarrierPerformance::totals($rows),
                $period === null ? __('All time') : $period->label(),
            ),
            'delivery-performance-report.csv'
        );
    }
}
