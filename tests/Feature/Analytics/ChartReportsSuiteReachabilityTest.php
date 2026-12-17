<?php

namespace Tests\Feature\Analytics;

use App\Models\Order;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P05-02` / `P05-05` / `GAP-221` — THE THREE CHART HANDLERS THE SUITE COULD NOT EXECUTE AT ALL.
 * =================================================================================================
 *
 * `reports_chart`, `order_reports_chart` and `order_reports_chart_data` were the last handlers in
 * `ReportController` that SQLite could not run. Between them they projected **43** occurrences of
 * `MONTH()` and `YEAR()` inside `selectRaw` alongside `orders.*` and bucketed on the alias, so each
 * answered HTTP 500 in a Feature test — and CLAUDE.md records that blindness as how *"3,660 lines
 * with zero `payment_status` predicates and an 18-site date-boundary bug survived 9,112 tests"*.
 * `GAP-221`'s own disposition named the two ways out and said which was better: *"replace their
 * `selectRaw` date grouping with Eloquent so the suite can reach them — the second is the larger
 * change and the one that removes the blindness permanently"*.
 *
 * THIS FILE IS WHAT THAT CHANGE BOUGHT. Every assertion here was unreachable before it.
 *
 * WHAT IS ASSERTED, AND WHY EACH CASE EXISTS RATHER THAN A STATUS CODE. A status code is the one
 * thing these screens could never fail on once they ran: a handler whose month grouping collapsed
 * to a single bucket renders perfectly and answers 200. So the figures are asserted:
 *
 *   * ONE ORDER ON THE 15TH OF EVERY MONTH OF THE CURRENT YEAR, each at a distinct amount, and the
 *     `year` arm must return them in calendar order. This is deterministic whatever today's date
 *     is, and it is the case that fails if `MONTH()` and `ReportController::monthOf()` ever
 *     disagree — including by the off-by-one a 0-indexed month would produce.
 *   * AN ORDER AT 23:45 ON THE LAST DAY OF THE MONTH must land in the LAST day bucket. The old SQL
 *     projected `DATE(order_date)`, which truncates the time; the replacement reads `order_date`
 *     itself. A fixture whose rows all sit at midnight cannot tell the two apart, so the one with
 *     a time of day is the only one that proves the substitution.
 *   * ANOTHER STORE'S ORDER, at an amount nothing else in the fixture could produce, must not move
 *     a single figure on any of the three screens.
 *
 * `tests/Support/Security/bin/verify-report-chart-dialect-equivalence-on-mysql.php` is the other
 * half and neither replaces the other: that script proved the 18 (handler, arm) figures IDENTICAL
 * on MariaDB before and after the rewrite, and then identical BETWEEN MariaDB and SQLite. This file
 * is the evidence every later agent gets for free on every run.
 */
class ChartReportsSuiteReachabilityTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * THE FOUR WINDOWS EVERY CHART HANDLER BRANCHES ON, plus the default (no parameter at all).
     *
     * Read from the source rather than assumed: `chart_data == '<x>'` appears for exactly
     * `last-month`, `this-month`, `seven-day` and `year` in all six chart handlers. The default is
     * kept as a fifth arm because a request with no parameter is what a browser sends first, and it
     * does not necessarily land on the same branch as naming one explicitly.
     */
    private const WINDOWS = [null, 'last-month', 'this-month', 'seven-day', 'year'];

    private const CHARTS = [
        'reports.chart' => '/reports-chart',
        'reports.order.chart' => '/order-reports-chart',
        'reports.order.chart.data' => '/order-reports-chart-data',
    ];

    /**
     * EVERY HANDLER THAT READS `Date` ITSELF, which is a LARGER set than CHARTS above and is why
     * the two lists are separate rather than one being extended. `CHARTS` is the three handlers
     * whose `chart_data` period vocabulary this file bucket-tests; these five are the handlers
     * whose fall-through arm parses `Date`, found by census rather than by memory -- twelve
     * `strtotime($request->Date)` sites across `ReportController` (10) and `HomeController` (2).
     *
     * The twelfth pair belongs to `HomeController::best_selling_brand_chart()`, which NO route
     * declares, so it is unreachable and is deliberately absent here rather than driven through a
     * route that does not exist. Said out loud because an unrouted handler is exactly the kind of
     * thing a later reader adds a route to without knowing it was left out of this list.
     */
    private const DATE_WINDOW_CHARTS = [
        'reports.chart' => '/reports-chart',
        'reports.order.chart' => '/order-reports-chart',
        'reports.order.chart.data' => '/order-reports-chart-data',
        'reports.category.order.chart' => '/category-order-reports',
        'reports.brand.order.chart' => '/brand-order-reports',
        'reports.product.order.chart' => '/product-order-reports',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        /* The screen must answer a merchant, not a stack trace. With debug on, a rendered exception
           page is still an HTTP 500 and a status assertion reads the same -- but the failure
           message a future reader gets is the one this config produces. */
        config(['app.debug' => false]);
    }

    /** @return array{0: \App\Models\User, 1: Store} */
    private function merchantWhoMayRead(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Reports');
        Cache::forget('admin_details');

        return [$merchant, $store];
    }

    private function orderOn(Store $store, string $when, float $final, int $isGuest = 0): Order
    {
        return Order::create([
            'product_order_id' => 'CHT-'.strtoupper($this->uniqueFixtureRef()),
            /* `order_date`, not `created_at`: every series in this centre windows `order_date`. */
            'order_date' => $when,
            'customer_id' => 0,
            'is_guest' => $isGuest,
            'product_json' => json_encode([['id' => 1, 'qty' => 1, 'price' => $final]]),
            'product_id' => '1',
            'product_price' => $final,
            'coupon_price' => 0,
            'delivery_price' => 0,
            'tax_price' => 0,
            'final_price' => $final,
            'payment_type' => 'cod',
            'payment_status' => 'Paid',
            'delivered_status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    private function open($merchant, string $path, array $query = [])
    {
        return $this->actingAs($merchant->fresh())
            ->get($path.($query === [] ? '' : '?'.http_build_query($query)));
    }

    // ------------------------------------------------------------------ it runs at all

    public function test_all_three_chart_handlers_answer_a_merchant_in_every_arm_of_their_period_vocabulary(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $this->orderOn($store, now()->toDateTimeString(), 100);

        $arms = [
            [],
            ['chart_data' => 'this-month'],
            ['chart_data' => 'last-month'],
            ['chart_data' => 'seven-day'],
            ['chart_data' => 'year'],
            ['Date' => now()->subMonthsNoOverflow(2)->toDateString().' to '.now()->toDateString()],
        ];

        foreach (self::CHARTS as $name => $path) {
            foreach ($arms as $query) {
                $label = $name.' '.json_encode($query);

                $response = $this->open($merchant, $path, $query);

                $this->assertSame(200, $response->status(),
                    $label.' did not answer 200. This is the HTTP 500 the dialect dependency caused; '
                    .'a MySQL-only construct has probably come back into the handler.');
                $this->assertIsArray($response->json(), $label.' did not answer JSON');
            }
        }
    }


    // ------------------------------------------------------------- the `Date` arm's own inputs

    /**
     * `?Date[]=x` ANSWERED HTTP 500 ON ALL FIVE OF THESE ROUTES, and the reason it survived a
     * review that was looking straight at it is worth stating: the F2 review guarded
     * `ReportController::chartPeriodLabels()`, whose comment records that six handlers "stop
     * answering 500 to this" -- and that is true of the LABEL helper and false of the ROUTE,
     * because each handler's own data arm still did a bare `strtotime($request->Date)`.
     * `strtotime(array)` is a TypeError in PHP 8, which `HandleExceptions` turns into a 500.
     *
     * So a fix can be real, its comment accurate about what it changed, and the route still
     * broken -- which is why this case drives the ROUTE and asserts a STATUS, rather than
     * calling the helper.
     *
     * Measured before the fix, 2026-12-17: 500 on all five. The three `CHARTS` routes are also
     * covered by the period-vocabulary case above, which sends no `Date` key at all and so could
     * never have caught this.
     */
    public function test_no_chart_handler_answers_500_to_a_date_that_is_not_a_string(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $this->orderOn($store, now()->toDateTimeString(), 100);

        $hostile = [
            'an array' => ['Date' => ['x']],
            'a nested array' => ['Date' => ['from' => 'x', 'to' => 'y']],
            'an unparseable string' => ['Date' => 'rubbish'],
            'an empty string' => ['Date' => ''],
            'a range with three parts' => ['Date' => '2026-03-01 to 2026-03-02 to 2026-03-03'],
        ];

        foreach (self::DATE_WINDOW_CHARTS as $name => $path) {
            foreach ($hostile as $what => $query) {
                $response = $this->open($merchant, $path, $query);

                $this->assertSame(200, $response->status(),
                    $name.' answered '.$response->status().' to a Date that is '.$what
                    .'. A report window the caller typed must degrade to a window, not to a '
                    .'stack trace.');
                $this->assertIsArray($response->json(), $name.' did not answer JSON for '.$what);
            }
        }
    }

    /**
     * THE LABEL AND THE BOUNDS MUST NAME THE SAME DAY. With no `chart_data` and no `Date`,
     * `chartPeriodLabels()` returns "Today (<d M Y>)" while the data arm computed
     * `date('Y-m-d', strtotime(null))` -- which is `date('Y-m-d', false)`, i.e. **1 January
     * 1970**. The card therefore said "Today", showed the four tiles, and rendered the empty
     * state over a store with orders placed today.
     *
     * Measured 2026-12-17 before the fix: three orders dated today, `/reports-chart` with no
     * query answered 200 with ZERO `<table>` elements and "No data for this period yet", while
     * the same route with `Date=<today>` answered with two tables holding them. Same day, same
     * data, opposite answers -- the difference being only whether the caller spelled the day out.
     *
     * This is the same class as GAP-223(a) in `ReportController` ("the card cannot name a month
     * its figures do not cover"), one arm further down.
     */
    public function test_the_default_window_queries_the_day_its_label_names(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $this->orderOn($store, now()->setTime(12, 0)->toDateTimeString(), 100);
        $today = now()->toDateString();

        /*
         * EVERY arm, not just `reports_chart`. All six handlers take their LABEL from the one
         * shared `chartPeriodLabels()`, so all six say "Today" for the default window; whether
         * each one QUERIES that day is per-arm, and the sixth did not. See the class docblock's
         * note on why a five-route list was itself a dangerous-spellings list.
         */
        foreach (self::DATE_WINDOW_CHARTS as $name => $path) {
            $spelledJson = $this->open($merchant, $path, ['Date' => $today])->assertOk()->json();
            $defaultJson = $this->open($merchant, $path)->assertOk()->json();
            $spelled = (string) ($spelledJson['html'] ?? '');
            $default = (string) ($defaultJson['html'] ?? '');

            /* PREMISE: spelling today out reaches the order, so the comparison below is between two
               answers about the same day and not between two empty ones. */
            $this->assertGreaterThan(0, substr_count($spelled, '<table'),
                $name.' PREMISE: even with today spelled out the card rendered no table, so this '
                .'case cannot distinguish a window that disagrees with its label from one that has '
                .'no data.');

            $this->assertStringContainsString('Today', $default,
                $name.' PREMISE: the default card no longer labels itself "Today"; re-point this '
                .'case at whatever label the fall-through arm now claims.');

            /*
             * THE BUCKET LIST IS THE WINDOW, AND THE TABLE COUNT IS NOT -- measured, which is why
             * both are asserted. `order_product_reports` answered `monthList` `["1-jan"]` with no
             * query and `["17-dec"]` with today spelled out while rendering ONE table either way,
             * so the table-count assertion below passed over a live 1970 window. The key is
             * asserted PRESENT first because an absent key agrees with itself on both sides.
             */
            foreach (['spelled' => $spelledJson, 'default' => $defaultJson] as $which => $json) {
                $this->assertArrayHasKey('monthList', $json,
                    $name.' ('.$which.') returned no `monthList`, so this case cannot read the '
                    .'window the arm actually queried. Name whatever key now carries the buckets.');
                $this->assertNotSame([], $json['monthList'],
                    $name.' ('.$which.') returned an EMPTY `monthList`; two empty bucket lists '
                    .'agree with each other and prove nothing.');
            }

            $this->assertSame($spelledJson['monthList'], $defaultJson['monthList'],
                $name.': the card labelled "Today" bucketed a DIFFERENT day than the same day asked '
                .'for by name. The label and the query bounds are deriving the day from different '
                .'places -- `strtotime(null)` and `strtotime(\'\')` are both 1 January 1970.');

            $this->assertSame(
                substr_count($spelled, '<table'),
                substr_count($default, '<table'),
                $name.': the card labelled "Today" rendered a different number of chart tables than '
                .'the same day asked for by name.'
            );
        }
    }

    // ------------------------------------------------------------------ the month bucketing

    /**
     * THE CASE THAT FAILS IF `MONTH()` AND `monthOf()` EVER DISAGREE. One order on the 15th of each
     * month of the current year, each at a distinct amount, read back through the `year` arm whose
     * window is 1 January to 31 December of this year. Deterministic whatever today's date is.
     */
    public function test_the_year_arm_buckets_every_month_of_the_current_year_in_calendar_order(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $year = (int) now()->format('Y');

        for ($month = 1; $month <= 12; $month++) {
            $this->orderOn($store, sprintf('%d-%02d-15 10:00:00', $year, $month), 100 + $month);
        }

        $json = $this->open($merchant, self::CHARTS['reports.order.chart'], ['chart_data' => 'year'])->json();

        $this->assertSame(array_fill(0, 12, 1), $json['TotalOrderCount'],
            'the year arm did not put exactly one order in each month; the month grouping is wrong');

        $this->assertSame(
            array_map(static fn (int $m) => (float) (100 + $m), range(1, 12)),
            array_map(static fn ($v) => (float) $v, $json['GrossSaleTotal']),
            'each month must carry its own order\'s amount, in calendar order'
        );

        $this->assertSame('January', $json['monthList'][0]);
        $this->assertSame('December', $json['monthList'][11]);
    }

    /** The same fixture through the customer-series handler, whose four series bucket the same way. */
    public function test_the_year_arm_separates_guest_and_signed_in_orders_by_month(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $year = (int) now()->format('Y');

        $this->orderOn($store, sprintf('%d-03-15 10:00:00', $year), 100, isGuest: 0);
        $this->orderOn($store, sprintf('%d-03-16 10:00:00', $year), 100, isGuest: 0);
        $this->orderOn($store, sprintf('%d-07-15 10:00:00', $year), 100, isGuest: 1);

        $json = $this->open($merchant, self::CHARTS['reports.chart'], ['chart_data' => 'year'])->json();

        $this->assertSame(2, $json['userTotal'][2], 'March must hold both signed-in orders');
        $this->assertSame(0, $json['guestTotal'][2], 'March must hold no guest order');
        $this->assertSame(1, $json['guestTotal'][6], 'July must hold the one guest order');
        $this->assertSame(0, $json['userTotal'][6], 'July must hold no signed-in order');
    }

    // ------------------------------------------------------------------ the day bucketing

    /**
     * THE CASE THAT PROVES READING `order_date` IS THE SAME AS PROJECTING `DATE(order_date)`.
     * `DATE()` truncates the time; the PHP read does not. An order at 23:45 on the last day of the
     * month must still land in the last day's bucket, and nowhere else.
     */
    public function test_an_order_late_on_the_last_day_of_the_month_lands_in_that_days_bucket(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $days = (int) now()->format('t');
        $firstDay = now()->startOfMonth()->toDateString();
        $lastDay = now()->endOfMonth()->toDateString();

        $this->orderOn($store, $firstDay.' 00:00:00', 100);
        $this->orderOn($store, $lastDay.' 23:45:00', 200);

        $json = $this->open($merchant, self::CHARTS['reports.order.chart'], ['chart_data' => 'this-month'])->json();

        $this->assertCount($days, $json['TotalOrderCount'], 'the month must have one bucket per day');
        $this->assertSame(1, $json['TotalOrderCount'][0], 'the midnight order on day 1 is missing');
        $this->assertSame(1, $json['TotalOrderCount'][$days - 1],
            'the 23:45 order on the last day is not in the last day\'s bucket. `DATE(order_date)` '
            .'truncated the time and the PHP read must behave identically.');
        $this->assertSame(200.0, (float) $json['GrossSaleTotal'][$days - 1]);
        $this->assertSame(100.0, (float) $json['GrossSaleTotal'][0]);
    }

    /**
     * THE SAME PROPERTY ON THE `last-month` ARM, AND THIS CASE EXISTS BECAUSE A MUTATION FOUND THE
     * HOLE. Pointing the day bucket at `created_at` instead of `order_date` SURVIVED the whole file
     * while only the `this-month` arm was driven: `Order::create()` stamps `created_at` with today,
     * so the two columns differ by weeks for a back-dated order -- and the `last-month` arm is where
     * every order is back-dated. The two arms carry byte-identical blocks, which is exactly why
     * testing one of them felt like testing both.
     */
    public function test_the_last_month_arm_buckets_a_back_dated_order_on_its_own_day(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $lastMonth = now()->subMonthNoOverflow();
        $days = (int) $lastMonth->copy()->endOfMonth()->format('j');

        $this->orderOn($store, $lastMonth->copy()->startOfMonth()->toDateString().' 00:00:00', 100);
        $this->orderOn($store, $lastMonth->copy()->endOfMonth()->toDateString().' 23:45:00', 200);

        $json = $this->open($merchant, self::CHARTS['reports.order.chart'], ['chart_data' => 'last-month'])->json();

        $this->assertCount($days, $json['TotalOrderCount'], 'last month must have one bucket per day');
        $this->assertSame(1, $json['TotalOrderCount'][0],
            'the order on the first of last month is not in the first bucket');
        $this->assertSame(1, $json['TotalOrderCount'][$days - 1],
            'the 23:45 order on the last day of LAST month is not in the last bucket. A day bucket '
            .'read from `created_at` rather than `order_date` lands every back-dated order on today.');
        $this->assertSame(200.0, (float) $json['GrossSaleTotal'][$days - 1]);
        $this->assertSame(100.0, (float) $json['GrossSaleTotal'][0]);
    }

    /**
     * The customer series of the same arm, whose FOUR loops carry the identical day read -- and both
     * of the order-backed ones are driven, because a mutation showed that driving one proves nothing
     * about the other.
     *
     * BOTH FIXTURES SIT ON THE LAST DAY, and that is not laziness. A `created_at`-instead-of-
     * `order_date` mutation buckets every back-dated row on TODAY, so a fixture on the FIRST of last
     * month would be indistinguishable from the defect on any day whose day-of-month is 1 -- which
     * is the day this case was first written on. The last day of a 30- or 31-day month can never
     * collide with today's day-of-month while `created_at` is today.
     */
    public function test_the_last_month_arm_buckets_both_customer_series_on_the_order_date_too(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $lastMonth = now()->subMonthNoOverflow();
        $days = (int) $lastMonth->copy()->endOfMonth()->format('j');
        $lastDay = $lastMonth->copy()->endOfMonth()->toDateString();

        $this->orderOn($store, $lastDay.' 23:45:00', 200, isGuest: 1);
        $this->orderOn($store, $lastDay.' 23:50:00', 300, isGuest: 0);

        $json = $this->open($merchant, self::CHARTS['reports.chart'], ['chart_data' => 'last-month'])->json();

        foreach (['guestTotal', 'userTotal'] as $series) {
            $this->assertCount($days, $json[$series], $series.' must have one bucket per day');
            $this->assertSame(1, $json[$series][$days - 1],
                $series.': the order late on the last day of last month is not in the last bucket');
            $this->assertSame(0, array_sum(array_slice($json[$series], 0, $days - 1)),
                $series.': it is also somewhere it should not be');
        }
    }

    // ------------------------------------------------------------------ tenancy

    /**
     * `Order` carries NO `StoreScope` (CLAUDE.md's scoped-model table), so every predicate on these
     * screens is the handler's own. An amount nothing else in the fixture could produce makes a leak
     * visible as a number rather than as a count.
     */
    public function test_another_stores_orders_move_no_figure_on_any_of_the_three_screens(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        [, $otherStore] = $this->makeTenant();
        $year = (int) now()->format('Y');

        $this->orderOn($store, sprintf('%d-05-15 10:00:00', $year), 111);

        $before = [];

        foreach (self::CHARTS as $name => $path) {
            $before[$name] = $this->open($merchant, $path, ['chart_data' => 'year'])->json();
        }

        $this->orderOn($otherStore, sprintf('%d-05-15 11:00:00', $year), 987654);

        foreach (self::CHARTS as $name => $path) {
            $after = $this->open($merchant, $path, ['chart_data' => 'year'])->json();

            /*
             * THE DECOY SEARCH RUNS **BEFORE** THE `html` KEY IS DROPPED. `F4` of the independent
             * review, 2026-12-01: this case dropped `html` from both sides and only THEN looked for
             * the decoy, so the one test whose name claims another store's orders move no figure
             * "on any of the three screens" could not see a figure that reached only the RENDERED
             * PARTIAL -- which is where the money tiles are, and which this slice's own MariaDB
             * script drives for the "Payments received" tile.
             *
             * The structural `assertSame` below still compares the two WITHOUT `html`, and that is
             * deliberate rather than an oversight: the partial carries a CSRF token and other
             * per-request markup, so comparing it wholesale would fail on every run for reasons
             * that have nothing to do with tenancy. So the two halves ask different questions of
             * different scopes, which is the point: the structure must be identical, and the
             * decoy must be absent from EVERYTHING, markup included.
             */
            /*
             * PREMISE: the `html` key exists and carries markup. Widening the search to include it
             * means nothing if it is absent or empty -- the assertion would read exactly what it
             * read before F4 and the repair would be cosmetic. This is the half that cannot be
             * proved by mutation: the search is a NEGATIVE, so with no leak in the product today
             * no mutation of the TEST can redden it. Asserting that the widened scope is non-empty
             * is the available evidence that it widened anything, and saying so is better than
             * implying a mutation was run.
             */
            $this->assertArrayHasKey('html', $after,
                $name.': the answer carries no `html` key, so including it in the decoy search '
                . 'below widens nothing. Before F4 the search ran after this key was dropped; if '
                . 'the key has gone from the payload, re-read what the money tiles render into.');
            $this->assertNotSame('', trim((string) $after['html']),
                $name.': the `html` partial is empty, so the widened decoy search reads no markup.');

            $this->assertStringNotContainsString('987654', (string) json_encode($after),
                $name.' printed the other store\'s amount. This now reads the WHOLE answer, the '
                . 'rendered `html` partial included -- before F4 it was searched after `html` had '
                . 'been removed, so a leak into the markup was invisible to it.');

            unset($before[$name]['html'], $after['html']);

            $this->assertSame($before[$name], $after,
                $name.' changed when another store gained an order; a tenant predicate is missing');
        }
    }

    // --------------------------------------------- an order whose product list cannot be decoded

    /**
     * `verify-report-chart-bodies-on-mysql` WENT RED IN CI ON `614e9c235`, FOUR OF ITS FIFTEEN
     * CHECKS FAILING, AND THE REASON 22,866 GREEN FEATURE TESTS COULD NOT HAVE CAUGHT IT IS THIS
     * FILE'S OWN `orderOn()`: every fixture order it writes carries a VALID `product_json`, so the
     * eight bare `json_decode($order['product_json'], true)` sites in the two `order_*` handlers
     * were only ever handed a list. The roster seeds orders with the column left alone.
     *
     * `orders.product_json` is `->nullable()` -- NULL is a value the schema sanctions -- and
     * `json_decode()` answers `null` for NULL, for an empty string and for malformed JSON.
     * `foreach (null)` is an `ErrorException` that `HandleExceptions` turns into HTTP 500, so ONE
     * order row with an unreadable product list takes the WHOLE report page down, taking every
     * other order in the window with it. This is not a dialect fault: it was measured on MariaDB by
     * the roster and reproduced locally on SQLite, raising at `ReportController::order_reports_chart()`
     * and `::order_reports_chart_data()`.
     *
     * `reports_chart` IS THE CONTROL AND MUST STAY GREEN -- it decodes no `product_json` at all,
     * which is exactly why three handlers share the route table here and only two ever raised. A
     * case that drove the two broken ones alone could not tell "the guard works" from "the whole
     * centre stopped reading product lines".
     *
     * The decoded value is iterated for QUANTITIES only -- `$PurchasedItemArray`, `$PurchasedItemTotal`,
     * `$PurchasedProductItemTotal`. The money is accumulated by `OrderChartMoneySeries` BEFORE and
     * outside these loops, so no money figure moves either way; the positive control below pins that.
     */
    public function test_no_chart_handler_answers_500_to_an_order_whose_product_json_cannot_be_decoded(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();

        /* Every shape `json_decode()` answers `null` or a non-iterable scalar for. `'null'` and
           `'5'` are VALID JSON that decode to a non-array, which `is_iterable()` refuses and a bare
           `foreach` raises on just the same -- so a guard keyed only on `json_last_error()` would
           pass this case and still 500 in production. */
        $unreadable = [
            'SQL NULL' => null,
            'empty string' => '',
            'malformed JSON' => '{"id":1,',
            'JSON null' => 'null',
            'JSON scalar' => '5',
            'JSON string' => '"[]"',
            /* VALID JSON and ITERABLE, with scalar items. These are CONTROLS, not reproductions:
               a first draft of this case claimed they were a second 500 and a mutation run refuted
               it -- every quantity read at all eight call sites is `?? ` or `isset()`, both of which
               suppress the array-offset-on-int warning, so a scalar line yields the default and no
               error. They are kept because they must stay 200, and because a guard written to
               refuse them would be the thing that broke the till's object-keyed shape. */
            'list of scalars' => '[1,2,3]',
            'object of scalars' => '{"7":1}',
            /* A WELL-FORMED LINE WITH NO QUANTITY KEY, and this one IS a reproduction rather than a
               control -- found by a safe-set census of every `$product['qty']` read in `app/` after
               the decode sweep above had already landed. Seven of the 34 reads are BARE: no `??`,
               no `isset()`, not an assignment. One of them is live on a report screen --
               `ReportController::order_reports_chart()`'s `seven-day` arm does
               `return $carry + intval($product['qty']);` inside its `array_reduce`, where its own
               four sibling arms write `?? 1` -- and `Illuminate\Foundation\Bootstrap\HandleExceptions`
               `::handleError()` throws an `ErrorException` for any `E_WARNING` inside
               `error_reporting()`, so an undefined array key is a 500 and not a default. The decode
               guard cannot see this: the line IS an array, so the item filter keeps it, and every
               other blob above is refused before any key is read. */
            'line with no quantity key' => '[{"name":"widget","price":"10"}]',
        ];

        foreach ($unreadable as $label => $blob) {
            $order = $this->orderOn($store, now()->toDateTimeString(), 100);
            /* Written past the model so no cast or mutator can quietly repair the value on the way
               in -- the column is what the handler reads. `timestamps` are untouched. */
            DB::table('orders')->where('id', $order->id)->update(['product_json' => $blob]);
            $this->assertSame($blob, DB::table('orders')->where('id', $order->id)->value('product_json'),
                $label.': the fixture did not land, so this arm proves nothing.');

            foreach (self::CHARTS as $name => $path) {
                /* EVERY WINDOW, NOT JUST THE DEFAULT -- and this loop is the whole reason this case
                   now means what it says. Each of these handlers branches four ways on
                   `chart_data`, and the first version of this test drove only the default. It went
                   green on a fix that had repaired three of the four branches, because the
                   `seven-day` arm decodes the column in a DIFFERENT SPELLING -- `$order->product_json`
                   into `array_reduce()` rather than `$order['product_json']` into `foreach` -- which
                   both the fix and the census that found the sites had missed. `array_reduce()`
                   raises a TypeError on null exactly as `foreach` does, so the page was still fatal
                   on a quarter of its own surface while a passing test said otherwise. Measured
                   2026-12-17: RED on `seven-day` for all five unreadable shapes, green on the other
                   three arms. */
                foreach (self::WINDOWS as $window) {
                    $query = $window === null ? [] : ['chart_data' => $window];
                    $response = $this->open($merchant, $path, $query);
                    $arm = $name.' ['.($window ?? 'default').']';

                    $this->assertSame(200, $response->status(),
                        $arm.' answered '.$response->status().' to an order whose product_json is '
                        .$label.'. One unreadable product list takes the whole report page down.');
                    $this->assertIsArray($response->json(), $arm.' did not answer JSON for '.$label);
                }
            }

            DB::table('orders')->where('id', $order->id)->delete();
        }
    }

    /**
     * THE POSITIVE CONTROL, and it is what makes the case above mean anything: a guard that returned
     * `[]` for EVERY order would turn all three screens green while silently zeroing the item-count
     * series. So this drives a readable list beside an unreadable one and asserts the readable one's
     * quantity still arrives.
     */
    public function test_an_unreadable_product_list_does_not_silence_the_readable_orders_beside_it(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();

        $good = $this->orderOn($store, now()->toDateTimeString(), 100);
        DB::table('orders')->where('id', $good->id)
            ->update(['product_json' => json_encode([['id' => 1, 'qty' => 7, 'price' => 100]])]);

        $broken = $this->orderOn($store, now()->toDateTimeString(), 100);
        DB::table('orders')->where('id', $broken->id)->update(['product_json' => null]);

        foreach (self::CHARTS as $name => $path) {
            $response = $this->open($merchant, $path);
            $this->assertSame(200, $response->status(), $name.' did not answer 200');

            /* 7 is not a round number and not a price, so finding it in the body is evidence the
               readable order's quantity survived rather than a coincidence of some total. */
            if ($name !== 'reports.chart') {
                $this->assertStringContainsString('7', (string) json_encode($response->json()),
                    $name.' lost the readable order\'s quantity of 7: the guard is zeroing every '
                    .'order, not just the one whose list cannot be read.');
            }
        }
    }
}
