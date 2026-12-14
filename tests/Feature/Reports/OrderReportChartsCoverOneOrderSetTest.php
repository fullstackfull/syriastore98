<?php

namespace Tests\Feature\Reports;

use App\Models\Order;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * EVERY FIGURE AN ORDER-REPORT CHART RETURNS MUST COVER ONE SET OF ORDERS.
 *
 * `ReportController::order_reports_chart()` and `::order_reports_chart_data()`. Both declare in
 * their own docblocks that "EVERY `Order::` QUERY IN THIS METHOD IS NARROWED BY `newSales()`".
 * That was true of their `seven-day` branches alone -- 11 of 11 and 10 of 10 narrowed there --
 * against 15 un-narrowed sites across their other four branches, including the `$orders`
 * collection every money series in those branches is accumulated from. **Of those 15, three were
 * dead code and one -- the seven-day count -- was already narrowed, so "fifteen" is the census
 * figure and not a count of live money sites.** Nothing asserts the 15; what the census below
 * asserts is that every surviving `Order::` entry point is `newSales()`.
 * =================================================================================================
 *
 * This handler feeds ONE screen, `resources/views/reports/bar_chart_order_report.blade.php`, and
 * `TotalOrderCount` is consumed there as one slice of an ApexCharts DONUT --
 * `series: [data.PurchasedItemTotal, data.TotalOrderCount]`, `labels: ['Total Items','Total Order']`.
 * (Cited by that text and not by a line number: CLAUDE.md §3 measured 147 hard-stale citations
 * across 104 test files, and an absolute line key rots on any insertion above it.)
 * A donut takes a flat array of numbers, one per slice, so a SCALAR is the correct shape and this
 * file does not question it. What it pins is the SET that scalar counts.
 *
 * Every other figure in the payload -- the gross-sale, net-sale, shipping and coupon series, and the
 * `PurchasedItemTotal` slice beside it in the same donut -- is produced from the branch's own
 * per-period order set. `TotalOrderCount` was produced by a SEPARATE query in each of the five
 * branches, and those five queries disagreed with that set in four distinct ways. All four are
 * merchant-visible as the same symptom: money on the screen that no order on the screen accounts
 * for, or an order count no money supports.
 *
 *   1. `this-month` asked `whereMonth('order_date', date('m'))` WITH NO YEAR PREDICATE, so the
 *      slice counted the same calendar month of EVERY year the store has traded. A store in its
 *      second December reported twice the orders behind one December's money.
 *   2. `last-month` paired `whereBetween('order_date', [$lastMonth, $lastDayofMonth])` with bounds
 *      `Carbon::parse()`d from `CalendarPeriod::lastMonth()`'s plain `Y-m-d` strings, so the upper
 *      bound is the final day at 00:00:00 and every order placed on the last day of the month
 *      after midnight was counted in the money and not in the orders.
 *   3. `seven-day` asked a ROLLING DATETIME window, `order_date >= now()->subDays(6)` and
 *      `<= now()`, while the loop that builds all seven bars runs seven CALENDAR days. Two
 *      consequences, in opposite directions: an order placed on the earliest of those days before
 *      the current clock time is in the bars and not in the count, and anything stamped later
 *      today is in the bars and not in the count either.
 *   4. `this-month`, `last-month`, `year` and the custom range built `$orders` -- the collection
 *      every money series in those branches is accumulated from -- and `$TotalOrderCount` from an
 *      UN-NARROWED `Order::query()`. `DATA-007` requires both to exclude a reissue and an imported
 *      history, and the method's own docblock claimed "EVERY `Order::` QUERY IN THIS METHOD IS
 *      NARROWED BY `newSales()`". That was true of the `seven-day` branch alone: 11 of 11 narrowed
 *      there, against 10 un-narrowed sites across the other four.
 *
 * WHY THE DATA-007 RATCHET WAS GREEN ON ALL TEN, which is the part worth carrying forward.
 * `HistoricalOrderImportSalesExclusionTest` scans QUERY lines for a money column. In these four
 * branches the money is not summed in SQL -- `$orders` is hydrated and the totals accumulated in
 * PHP (`$TotalgrossSale += (float) $order->final_price`). No `Order::` line names a money column,
 * so the census's money axis sees nothing, and its count axis (added the same day for
 * `Customer::Ordercount()`) does not reach a `count()` written on a builder it does not hold. The
 * site was listed in `AGGREGATION_SITES` with `'sites' => 2` the whole time. A census keyed on how
 * a figure is SPELLED cannot see a figure computed somewhere else.
 *
 * SO THIS FILE DRIVES THE HANDLER AND READS ITS JSON. It asserts the money first in every case, as
 * the premise -- a count assertion alone passes when the window is empty for an unrelated reason,
 * which is the failure mode that let these survive.
 *
 * `LastMonthWindowOverflowTest`'s docblock says the four window derivations inside these handlers
 * "cannot be executed" because of `MONTH(`/`YEAR(` in `selectRaw`. That was true when it was
 * written and is STALE as of 2026-12-01: those constructs are gone and
 * `tests/Feature/Analytics/ChartReportsSuiteReachabilityTest` drives all three handlers on SQLite.
 * This file is built on that reachability.
 */
class OrderReportChartsCoverOneOrderSetTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /**
     * BOTH ORDER-REPORT CHART HANDLERS, because the `DATA-007` half below is symmetric across them
     * and fixing one alone would leave the two screens disagreeing with each other. `order_reports_chart`
     * feeds `reports/order_report.blade.php` -- its per-period series AND its CSV export -- and
     * returns `TotalOrderCount` as a SERIES; `order_reports_chart_data` feeds the donut and returns
     * a SCALAR. `read()` sums `(array)` of whichever it gets, so one assertion covers both shapes.
     */
    private const CHARTS = [
        'order_reports_chart' => '/order-reports-chart',
        'order_reports_chart_data' => '/order-reports-chart-data',
    ];

    private const CHART_DATA = '/order-reports-chart-data';

    /**
     * HOW A STATIC CALL ON THE `Order` MODEL IS RECOGNISED, DEFINED ONCE.
     *
     * Two cases read it -- the census itself and the premise case that proves what it does and does
     * not match -- and a second copy of a pattern is the same hazard as a second copy of a figure:
     * the premise would then vouch for a regex the census does not use. The reasoning for the
     * look-behind is at the call site in
     * {@see test_neither_chart_handler_contains_an_unnarrowed_order_query()}.
     */
    private const ORDER_ENTRY_POINT = '/(?<![A-Za-z0-9_])Order::(\w+)\(/';

    /** @return array{0: \App\Models\User, 1: Store} */
    private function merchantWhoMayRead(): array
    {
        [$merchant, $store] = $this->makeTenant();
        /*
         * `Manage Order Reports`, not `Manage Reports`, and the difference is worth the comment
         * because the shorter name is INERT: `ReportPermission::ACTIONS` maps both of these
         * handlers to `Manage Order Reports`, so the grant this line used to make was for a name
         * the gate never consults. It could not make a 200 assertion vacuous -- a refusal is a 302
         * for a non-ajax `get()` or a 403 for a JSON caller, and `read()` asserts 200 AND both
         * payload keys -- but it misled a reader into thinking the permission was pinned here when
         * what actually admits this principal is `ReportAccess::permits()`'s tenant-owner limb
         * (`makeMerchant()` sets `type => 'admin'`). Copied verbatim from
         * `ChartReportsSuiteReachabilityTest`, so the wrong name is an idiom rather than a slip.
         */
        $this->grantPermission($merchant, 'Manage Order Reports');

        /* AND DEBUG OFF, which that file has and this one had dropped: with it on a 500 renders the
           debug bar instead of the exception, which only degrades the failure message -- but these
           are money assertions and the message is how the next reader finds out why. */
        config(['app.debug' => false]);
        Cache::forget('admin_details');

        return [$merchant, $store];
    }

    private function orderOn(Store $store, string $when, float $final, array $extra = []): Order
    {
        return Order::create(array_merge([
            'product_order_id' => 'BCD-'.strtoupper($this->uniqueFixtureRef()),
            'order_date' => $when,
            'customer_id' => 0,
            'is_guest' => 0,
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
        ], $extra));
    }

    /** @return array{money: float, count: int} */
    private function read($merchant, array $query, string $path = self::CHART_DATA): array
    {
        $response = $this->actingAs($merchant->fresh())
            ->get($path.'?'.http_build_query($query));

        $this->assertSame(200, $response->status(),
            'the handler did not answer 200 for '.json_encode($query));

        $json = $response->json();

        $this->assertIsArray($json, 'the handler did not answer JSON');
        $this->assertArrayHasKey('GrossSaleTotal', $json, 'no gross-sale series in the payload');
        $this->assertArrayHasKey('TotalOrderCount', $json, 'no order count in the payload');

        /* The donut slice is a scalar by design (see the class docblock); `(array)` makes the two
           shapes comparable without asserting which one the handler chose. */
        return [
            'money' => (float) array_sum((array) $json['GrossSaleTotal']),
            'count' => (int) array_sum((array) $json['TotalOrderCount']),
        ];
    }

    // ------------------------------------------------------- 1. the missing year predicate

    public function test_the_this_month_slice_does_not_count_the_same_month_of_a_previous_year(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();

        /* Mid-month at midday, so neither order can straddle a boundary whatever today is. */
        $thisYear = now()->startOfMonth()->addDays(14)->setTime(12, 0);
        $lastYear = (clone $thisYear)->subYearNoOverflow();

        $this->orderOn($store, $thisYear->toDateTimeString(), 250.00);
        $this->orderOn($store, $lastYear->toDateTimeString(), 250.00);

        $read = $this->read($merchant, ['chart_data' => 'this-month']);

        $this->assertSame(250.00, $read['money'],
            'premise: the money series covers THIS year\'s month only, so the count must too');
        $this->assertSame(1, $read['count'],
            'the donut counted the same calendar month of a previous year: `whereMonth()` was '
            .'asked with no `whereYear()`, so a store in its second December reports twice the '
            .'orders behind one December of money');
    }

    // ------------------------------------------------------- 2. the final day after midnight

    public function test_the_last_month_slice_counts_an_order_placed_on_the_final_day_after_midnight(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();

        $finalDay = now()->startOfMonth()->subDay()->setTime(14, 0);

        $this->assertSame(
            now()->startOfMonth()->subMonthNoOverflow()->format('Y-m'),
            $finalDay->format('Y-m'),
            'premise: the fixture really is inside last month'
        );

        $this->orderOn($store, $finalDay->toDateTimeString(), 300.00);

        $read = $this->read($merchant, ['chart_data' => 'last-month']);

        $this->assertSame(300.00, $read['money'],
            'premise: the money series covers the final day of last month');
        $this->assertSame(1, $read['count'],
            'the donut dropped an order placed on the last day of last month at 14:00: its upper '
            .'bound was that day at 00:00:00, parsed from a plain Y-m-d string, so the screen '
            .'showed the money with no order behind it');
    }

    // ------------------------------------------------------- 3. the rolling seven-day window

    /**
     * The order is seeded at the START of the earliest of the seven days the bars cover. The old
     * scalar's lower bound was that day at the CURRENT CLOCK TIME, so it excluded the row while
     * every bar and every money series included it.
     *
     * THE "ONE DEGENERATE INSTANT" THIS PARAGRAPH USED TO DISCLOSE DOES NOT EXIST, and the
     * correction is worth keeping because it ran the safe way round. It said that at exactly
     * midnight the old bound coincides with the fixture, so the old code answers correctly and the
     * case loses its power for one second a day. In fact the old bound is `order_date <= now()` as
     * well, so at that instant it excludes the *other* fixture -- the one seeded at
     * `startOfDay()->addHours(1)`, which is then in the FUTURE -- and the old code answers 1 where
     * the bars show 2. The case is red in all 86,400 seconds. A disclosure that overstates a
     * weakness is the harmless direction, but it still tells the next reader to trust this case
     * less than they should.
     */
    public function test_the_seven_day_slice_counts_an_order_at_the_start_of_the_earliest_day(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();

        $dayOne = now()->subDays(6)->startOfDay();

        $this->assertSame(
            date('Y-m-d', strtotime('-1 week +1 day')),
            $dayOne->toDateString(),
            'premise: this really is the first day the handler\'s own seven-day loop walks'
        );

        $this->orderOn($store, $dayOne->toDateTimeString(), 100.00);
        $this->orderOn($store, now()->startOfDay()->addHours(1)->toDateTimeString(), 100.00);

        $read = $this->read($merchant, ['chart_data' => 'seven-day']);

        $this->assertSame(200.00, $read['money'],
            'premise: both orders are inside the seven calendar days the bars cover');
        $this->assertSame(2, $read['count'],
            'the donut counted a rolling 144-hour window while the seven bars beside it covered '
            .'seven calendar days, so 200.00 of gross sale was reported as one order');
    }

    // ------------------------------------------------------- 4. DATA-007 on the other four branches

    /**
     * A REISSUE copies every economic value onto a second row, so counting both reports one sale
     * twice. `seven-day` already excluded it; these four did not, in the money AND in the count.
     */
    public function test_a_reissue_moves_no_figure_on_any_arm_of_this_screen(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();

        $when = now()->startOfMonth()->addDays(14)->setTime(12, 0);
        $original = $this->orderOn($store, $when->toDateTimeString(), 250.00);
        $this->orderOn($store, $when->toDateTimeString(), 250.00, [
            'replaced_order_id' => $original->id,
        ]);

        /*
         * THE `bool` IS "DOES THIS ARM CONTAIN THE FIXTURE UNCONDITIONALLY", and it is why the
         * positive half below can be asserted at all. Three of these windows cover
         * `startOfMonth()+14` on every day of every month; `seven-day` covers it only for part of
         * each month, so it is the one arm that cannot carry a positive premise and is the stated
         * control.
         *
         * WITHOUT THAT HALF THIS CASE COULD NOT TELL THE FIX FROM THE OPPOSITE ERROR, which is the
         * specific way it was weak until 2026-12-05: sixteen `assertNotSame`es against 500.00 and
         * 2 are ALL satisfied by 0.00 and 0 -- i.e. by a product that excludes BOTH rows of a
         * reissue pair, which is exactly what `Order::onlyNewSales()`'s own docblock warns against
         * (*"THE ORIGINAL IS KEPT. Excluding both rows would report ZERO for a sale the customer
         * really made"*). They were also satisfied by a store predicate selecting nothing and by a
         * window silently emptying. The case did go red on a straight revert, so it was a real
         * regression guard -- but a guard that passes on the opposite defect is half an instrument.
         */
        $arms = [
            'this-month' => [['chart_data' => 'this-month'], true],
            'seven-day' => [['chart_data' => 'seven-day'], false],
            'year' => [['chart_data' => 'year'], true],
            'custom range' => [['Date' => now()->startOfYear()->toDateString().' to '.now()->endOfYear()->toDateString()], true],
        ];

        foreach (self::CHARTS as $handler => $path) {
            foreach ($arms as $label => [$query, $containsTheFixture]) {
                $where = $handler.' / '.$label;
                $read = $this->read($merchant, $query, $path);

                if ($containsTheFixture) {
                    $this->assertSame(250.00, $read['money'],
                        $where.': the ONE real sale is not being reported. This window covers the '
                        .'fixture on every day of every month, so 0.00 means the arm excluded BOTH '
                        .'rows of the reissue pair -- which reports zero for a sale the customer '
                        .'really made -- or that the store predicate or the window selected nothing');
                    $this->assertSame(1, $read['count'],
                        $where.': the ONE real order is not being counted, for one of the same '
                        .'three reasons');
                }

                /* `seven-day` is the control: the fixture is mid-month, so it is inside the last
                   seven days only for part of each month. Its money is 250.00 or 0.00, never
                   500.00 -- which is what makes it a control and not a second subject. */
                $this->assertNotSame(500.00, $read['money'],
                    $where.': the reissue was counted as a second sale, reporting 500.00 of gross '
                    .'merchandise value for one 250.00 order -- the exact figure DATA-007 names');
                $this->assertNotSame(2, $read['count'],
                    $where.': the reissue was counted as a second order');
            }
        }
    }

    // ------------------------------------------------------- the claim, asserted at the source

    /**
     * THE DOCBLOCK CLAIM ITSELF, so it cannot go stale the way it already has.
     *
     * Both methods open with "EVERY `Order::` QUERY IN THIS METHOD IS NARROWED BY `newSales()`".
     * Nothing checked it, and it was false in both for fifteen sites. This is the cheap half of
     * the guard -- the cases above are the half that measures behaviour -- and it is keyed on the
     * METHOD rather than on a line, because a line citation in this file rots on any insertion
     * above it.
     *
     * COMMENT-STRIPPED, because the paragraph this asserts QUOTES the spelling it forbids. An
     * unstripped scan of `ReportController.php` reads the forbidden text out of the very docblock
     * recording that it is gone -- CLAUDE.md records eight instances of that trap, four in one day.
     */
    public function test_neither_chart_handler_contains_an_unnarrowed_order_query(): void
    {
        $bodies = $this->methodBodies('app/Http/Controllers/ReportController.php');

        foreach (array_keys(self::CHARTS) as $method) {
            $this->assertArrayHasKey($method, $bodies,
                $method.' was not found, so this census measures nothing -- it was probably renamed');

            /*
             * THE SAFE SET, NOT A DANGEROUS-SPELLINGS LIST. This asserted `Order::query(` does not
             * occur, which CLAUDE.md §3 says is always short by the one nobody thought of -- and
             * here the unthought-of one is not hypothetical: an older tree of this very handler
             * spells `Order::where('order_date', '>=', $startDate)`, and `Order::whereDate(`,
             * `Order::find(` and `(new Order)->newQuery()` would all have passed too. So collect
             * every static entry point instead and require each to be the narrowed one. An
             * unthought-of spelling now FAILS by default rather than passing by omission.
             *
             * AND THE RECOGNITION AXIS IS THE OTHER HALF, WHICH THIS GOT WRONG UNTIL 2026-12-14.
             * CLAUDE.md §3: *"A SAFE-SET CENSUS HAS TWO AXES AND INVERTING ONLY THE FIRST IS NOT
             * ENOUGH: what counts as SAFE, and how the thing is RECOGNISED."* The safe set was
             * inverted correctly and `Order::` was then matched as a bare substring, so ANY class
             * whose name ends in `Order` was read as the model: `P04-P2-03` introduced
             * `AppliedCouponDiscountPerOrder::make()` into both handlers and this census reported
             * `make` as an un-narrowed entry point on the `orders` table. A FALSE POSITIVE on a
             * figure nobody had touched, which is the costlier direction for a census that names
             * a money defect in its own failure message.
             *
             * THE LOOK-BEHIND EXCLUDES AN IDENTIFIER CHARACTER AND DELIBERATELY NOT A BACKSLASH.
             * `\App\Models\Order::query(` is a real way to reach the model and must still match, so
             * only `[A-Za-z0-9_]` is refused before the name -- which is exactly the set that makes
             * `Order` the tail of a longer class name. Measured in both directions by
             * {@see test_premise_the_order_census_tells_the_model_from_a_class_named_after_it()}.
             */
            preg_match_all(self::ORDER_ENTRY_POINT, $bodies[$method], $entries);

            $this->assertSame(['newSales'], array_values(array_unique($entries[1])),
                $method.'() reaches the orders table by an entry point other than `newSales()`: '
                .implode(', ', array_unique($entries[1])).'. Its own docblock says every `Order::` '
                .'query in it is narrowed, and a figure built from an un-narrowed one counts a '
                .'reissue as a second sale. Narrow it, or correct the docblock.');

            $this->assertGreaterThan(0, count($entries[1]),
                $method.'() reaches the orders table not at all, so the assertion above is '
                .'satisfied by two empty arrays -- the shape CLAUDE.md records as silently '
                .'emptying a set comparison');
        }
    }

    /**
     * THE CENSUS ABOVE TELLS THE `Order` MODEL FROM A CLASS MERELY NAMED AFTER IT — BOTH DIRECTIONS.
     *
     * Added with the correction it guards (`P04-P2-03`, 2026-12-14). A recognition rule that is
     * only ever exercised by the source it happens to be scanning is a rule nobody has measured:
     * this one was wrong for months and said so only when a class ending in `Order` arrived in the
     * handler. So the two halves are asserted directly, on text this test owns.
     *
     * The NEGATIVE half is the one that fired. The POSITIVE half is the one a careless tightening
     * would break: refusing a backslash as well would silently stop matching
     * `\App\Models\Order::query(`, which is a real way to reach the model, and the census would
     * then be green over exactly the query it exists to forbid.
     */
    public function test_premise_the_order_census_tells_the_model_from_a_class_named_after_it(): void
    {
        $matches = static function (string $code): array {
            preg_match_all(self::ORDER_ENTRY_POINT, $code, $found);

            return array_values(array_unique($found[1]));
        };

        /* MATCHED: every spelling that really reaches the model. */
        $this->assertSame(['newSales'], $matches('$orders = Order::newSales();'));
        $this->assertSame(['query'], $matches('$q = \App\Models\Order::query();'));
        $this->assertSame(['where'], $matches("Order::where('order_date', '>=', \$d);"));
        $this->assertSame(['find'], $matches('return Order::find($id);'));

        /* REFUSED: a different class whose name merely ends in `Order`. */
        $this->assertSame([], $matches('$c = AppliedCouponDiscountPerOrder::make();'));
        $this->assertSame([], $matches('ReplacementOrder::first();'));
        $this->assertSame([], $matches('$x = Some_Order::query();'));
    }

    /**
     * Method name => comment-stripped body. A brace walk is deliberately NOT used: CLAUDE.md
     * records a second copy of one truncating 85 methods because `"a{$x}b"` tokenises as
     * `T_CURLY_OPEN`, whose text is `{` but which closes with a plain `}`. These two methods are
     * consecutive top-level declarations, so splitting the stripped source on the declaration
     * line is sufficient and cannot be fooled by a string literal.
     *
     * @return array<string, string>
     */
    private function methodBodies(string $path): array
    {
        $stripped = $this->sourceWithoutComments($path);

        $parts = preg_split(
            '/^    (?:public|private|protected) function (\w+)\(/m',
            $stripped,
            -1,
            PREG_SPLIT_DELIM_CAPTURE
        );

        $bodies = [];

        for ($i = 1; $i < count($parts) - 1; $i += 2) {
            $bodies[$parts[$i]] = $parts[$i + 1];
        }

        return $bodies;
    }

    /** An imported historical order is not a sale this store received. */
    public function test_an_imported_historical_order_moves_no_figure_on_either_year_arm(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();

        $when = now()->startOfYear()->addDays(40)->setTime(12, 0);
        $this->orderOn($store, $when->toDateTimeString(), 250.00);
        $this->orderOn($store, $when->toDateTimeString(), 250.00, [
            'order_source' => Order::SOURCE_IMPORT,
        ]);

        foreach (self::CHARTS as $handler => $path) {
            $read = $this->read($merchant, ['chart_data' => 'year'], $path);

            $this->assertSame(250.00, $read['money'],
                $handler.': an imported history was reported as gross sale on the year arm');
            $this->assertSame(1, $read['count'],
                $handler.': an imported history was counted as an order');
        }
    }
}
