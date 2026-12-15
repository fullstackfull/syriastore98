<?php

namespace Tests\Feature\Reports;

use App\Models\Order;
use App\Models\Setting;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Metrics\MetricCaveat;
use App\Support\Reports\CustomReportDefinition;
use App\Support\Reports\CustomReportRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ANA-003`(b) — THE FIGURES OF A MERCHANT-DEFINED REPORT, AGAINST A WINDOW COMPUTED BY HAND.
 * =================================================================================================
 *
 * `P05-03`'s standard, verbatim: *"Every metric must have an explicit definition, source,
 * inclusion/exclusion rules and verification tests."* A report that merely renders is not that —
 * the figures have to be RIGHT, tenant-scoped, and right across a date boundary. So every expected
 * number below was worked out on paper from the fixture and is written as a literal, never derived
 * from the code under test.
 *
 * -------------------------------------------------------------------------------------------------
 * THE WINDOW IS EXPLICIT AND THE STORE IS THIS TEST'S OWN. BOTH ARE SCAR TISSUE.
 * -------------------------------------------------------------------------------------------------
 *
 * `CLAUDE.md` records a harness that seeded its scenario at `startOfMonth() + 3` with an order
 * "yesterday": on the 1st of a month both anchors left the window, and it reported **four failures
 * against correct behaviour** — same commit, same server, clean the day before. So this fixture
 * names **1–31 March 2026** outright. Nothing in it is relative to today, so there is no date on
 * which the arithmetic below means something different, and the only property of "now" it relies on
 * is that the window is in the past (it is, permanently).
 *
 * The store is made by `makeTenant()` and every assertion names its id, so a figure cannot be
 * satisfied by another test's rows. `Order` is NOT in `config/tenancy.php`'s `scoped_models`, so
 * nothing would have narrowed the read for us — which is exactly why `test_another_tenants_orders_
 * are_not_in_this_stores_report` exists and why it seeds a 5,000.00 order in a second store.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIXTURE, AND WHAT EACH ROW IS FOR
 * -------------------------------------------------------------------------------------------------
 *
 *   2026-03-02  100.00 USD  customer 11  2 items   ) the first whole week
 *   2026-03-02   50.00 USD  customer 12  1 item    )
 *   2026-03-05   25.50 (no currency) customer 11  3 items   -> folded in, and disclosed
 *   2026-03-09  200.00 EUR  customer 13  1 item    -> left out of money, counted, code named
 *   2026-03-09   10.00 USD  GUEST        1 item    -> out of the headcount, in the order count
 *   2026-03-10   40.00 USD  customer 11  2 items   -> customer 11 in a SECOND week
 *   2026-03-03  777.00 USD  a reissue (`replaced_order_id`)      -> `DATA-007`, excluded
 *   2026-03-04  666.00 USD  `order_source = import`              -> `DATA-007`, excluded
 *   2026-02-28  999.00 USD  before the window                    -> excluded
 *   2026-04-01  888.00 USD  after the window                     -> excluded
 *
 * Customer 11 ordering in two different weeks is the point of the sixth row: it is what makes the
 * customer COLUMN add up to 4 while the period total is 3, and a report that printed the column's
 * sum at the foot would state that this store has four customers when it has three.
 *
 * `APP_DEBUG` IS OFF, per `CLAUDE.md`.
 */
final class CustomReportArithmeticTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const FROM = '2026-03-01';

    private const TO = '2026-03-31';

    private int $storeId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /** The store, with USD as its configured currency and the ten fixture orders. */
    private function seedStore(): int
    {
        [$merchant, $store] = $this->makeTenant();

        $this->storeId = (int) $store->id;

        Setting::create([
            'name' => 'defult_currancy',
            'value' => 'USD',
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);

        $this->order('2026-03-02 10:00:00', 100.00, 'USD', 11, 2);
        $this->order('2026-03-02 18:00:00', 50.00, 'USD', 12, 1);
        $this->order('2026-03-05 09:00:00', 25.50, null, 11, 3);
        $this->order('2026-03-09 11:00:00', 200.00, 'EUR', 13, 1);
        $this->order('2026-03-09 12:00:00', 10.00, 'USD', 0, 1);
        $this->order('2026-03-10 08:00:00', 40.00, 'USD', 11, 2);

        $this->order('2026-03-03 10:00:00', 777.00, 'USD', 11, 1, ['replaced_order_id' => 999999]);
        $this->order('2026-03-04 10:00:00', 666.00, 'USD', 11, 1, ['order_source' => Order::SOURCE_IMPORT]);
        $this->order('2026-02-28 23:59:00', 999.00, 'USD', 11, 1);
        $this->order('2026-04-01 00:01:00', 888.00, 'USD', 11, 1);

        return $this->storeId;
    }

    private function order(string $placed, float $price, ?string $currency, int $customerId, int $units, array $extra = []): Order
    {
        /*
         * `currency_code` IS PASSED AS `''` FOR THE UNRECORDED CASE AND NOT OMITTED.
         * `Order::booted()`'s `creating` hook stamps `OrderCurrencyStamp::codeFor()` whenever the
         * attribute is `empty()`, so a null here would come back as the store's own code and the
         * "no currency recorded" arm of this fixture would silently not exist. An empty string is
         * also `empty()`, so the hook fires either way — which is why the row is corrected with a
         * builder write afterwards rather than fought with at insert time.
         */
        $order = $this->makeOrder(
            \App\Models\Store::find($this->storeId),
            array_merge([
                'order_date' => $placed,
                'final_price' => $price,
                'customer_id' => $customerId,
                'is_guest' => $customerId > 0 ? 0 : 1,
                'currency_code' => $currency ?? 'USD',
                'product_json' => json_encode([['product_id' => 1, 'qty' => $units]]),
            ], $extra)
        );

        if ($currency === null) {
            /*
             * A RAW BUILDER WRITE, DELIBERATELY, AND IT IS SAFE HERE FOR A STATED REASON.
             * `CLAUDE.md` records that `DB::table()->update()` leaves Eloquent reads serving the
             * pre-write row under `CACHE_STORE=array`. Nothing in this test reads this row through
             * Eloquent — `CustomReportRun` queries `DB::table('orders')` — so the stale-read hazard
             * has no path to the figures, and this is the only way to put a genuinely empty
             * `currency_code` on a row whose model stamps one on creation.
             */
            \Illuminate\Support\Facades\DB::table('orders')
                ->where('id', $order->id)
                ->update(['currency_code' => null]);
        }

        return $order;
    }

    private function period(string $from = self::FROM, string $to = self::TO): AnalyticsPeriod
    {
        $period = AnalyticsPeriod::fromRequest([
            AnalyticsPeriod::KEY_PERIOD => AnalyticsPeriod::CUSTOM,
            AnalyticsPeriod::KEY_FROM => $from,
            AnalyticsPeriod::KEY_TO => $to,
        ]);

        /*
         * THE PREMISE OF EVERY FIGURE BELOW: the window really is the one this test names. A clamp
         * would silently move it, and then every expected literal in this file would be wrong for a
         * reason no failure message would mention.
         */
        $this->assertSame($from, $period->from()->toDateString());
        $this->assertSame($to, $period->to()->toDateString());
        $this->assertNull($period->clampNote());

        return $period;
    }

    private function runReport(string $dimension, array $measures, ?int $state = null, ?AnalyticsPeriod $period = null): CustomReportRun
    {
        $definition = CustomReportDefinition::fromArray([
            'name' => 'Hand-computed',
            'dimension' => $dimension,
            'measures' => $measures,
            'order_state' => $state,
        ]);

        $this->assertNotNull($definition);

        return CustomReportRun::compute(
            $this->storeId,
            'USD',
            $definition,
            $period ?? $this->period()
        );
    }

    /** @return array<string, array<string, float|int|null>> bucket key => its values */
    private function byKey(CustomReportRun $run): array
    {
        $out = [];

        foreach ($run->rows() as $row) {
            $out[$row['key']] = $row['values'];
        }

        return $out;
    }

    /**
     * THE WHOLE ARITHMETIC OF THE FIVE MEASURES, GROUPED BY WEEK, AGAINST FIGURES COMPUTED BY HAND.
     *
     * Week 2026-03-02..08: 100.00 + 50.00 + 25.50 = 175.50 over three orders (58.50 each on
     * average), 2 + 1 + 3 = 6 items, customers {11, 12} = 2.
     * Week 2026-03-09..15: the EUR 200.00 is NOT added, so 10.00 + 40.00 = 50.00 over the TWO
     * orders that contributed (25.00 average) while the order COUNT is 3; 1 + 1 + 2 = 4 items;
     * customers {13, 11} = 2, the guest order contributing none.
     */
    public function test_every_measure_is_the_figure_computed_by_hand_for_its_week(): void
    {
        $this->seedStore();

        $run = $this->runReport(CustomReportDefinition::DIM_WEEK, array_keys(CustomReportDefinition::measures()));

        $rows = $this->byKey($run);

        $this->assertSame(3, $rows['2026-03-02'][CustomReportDefinition::MEASURE_ORDERS]);
        $this->assertSame(175.50, $rows['2026-03-02'][CustomReportDefinition::MEASURE_ORDER_VALUE]);
        $this->assertSame(6, $rows['2026-03-02'][CustomReportDefinition::MEASURE_ITEMS]);
        $this->assertSame(2, $rows['2026-03-02'][CustomReportDefinition::MEASURE_CUSTOMERS]);
        $this->assertSame(58.50, $rows['2026-03-02'][CustomReportDefinition::MEASURE_AOV]);

        $this->assertSame(3, $rows['2026-03-09'][CustomReportDefinition::MEASURE_ORDERS]);
        $this->assertSame(50.00, $rows['2026-03-09'][CustomReportDefinition::MEASURE_ORDER_VALUE]);
        $this->assertSame(4, $rows['2026-03-09'][CustomReportDefinition::MEASURE_ITEMS]);
        $this->assertSame(2, $rows['2026-03-09'][CustomReportDefinition::MEASURE_CUSTOMERS]);
        $this->assertSame(25.00, $rows['2026-03-09'][CustomReportDefinition::MEASURE_AOV]);
    }

    /**
     * THE AVERAGE'S DENOMINATOR IS THE ORDERS THAT CONTRIBUTED, NOT THE ORDERS IN THE ROW.
     *
     * Driven as its own case because it is the one figure where the two plausible implementations
     * both produce a number and only one is right: the second week holds three orders and two of
     * them carried a value, so 50.00 / 2 = 25.00 and NOT 50.00 / 3 = 16.67. A report that divided
     * this store's money by a count including money it refused to add would understate the average
     * by a third, and nothing on the screen would look wrong.
     */
    public function test_the_average_excludes_from_its_denominator_the_orders_it_excluded_from_its_total(): void
    {
        $this->seedStore();

        $rows = $this->byKey($this->runReport(CustomReportDefinition::DIM_WEEK, [
            CustomReportDefinition::MEASURE_ORDERS,
            CustomReportDefinition::MEASURE_ORDER_VALUE,
            CustomReportDefinition::MEASURE_AOV,
        ]));

        $this->assertSame(3, $rows['2026-03-09'][CustomReportDefinition::MEASURE_ORDERS]);
        $this->assertSame(25.00, $rows['2026-03-09'][CustomReportDefinition::MEASURE_AOV]);
        $this->assertNotSame(16.67, $rows['2026-03-09'][CustomReportDefinition::MEASURE_AOV]);
    }

    /**
     * AN AVERAGE WITH NOTHING BEHIND IT IS NULL AND NEVER 0.00.
     *
     * "No order carried a value" and "the average was nothing" are different statements, and the
     * screen prints them differently — `Not available` against a number. A zero here would be a
     * figure a merchant can act on, invented out of an absence.
     */
    public function test_an_empty_week_has_no_average_rather_than_an_average_of_zero(): void
    {
        $this->seedStore();

        $rows = $this->byKey($this->runReport(CustomReportDefinition::DIM_WEEK, [
            CustomReportDefinition::MEASURE_ORDERS,
            CustomReportDefinition::MEASURE_ORDER_VALUE,
            CustomReportDefinition::MEASURE_AOV,
        ]));

        $this->assertSame(0, $rows['2026-03-16'][CustomReportDefinition::MEASURE_ORDERS]);
        $this->assertSame(0.0, $rows['2026-03-16'][CustomReportDefinition::MEASURE_ORDER_VALUE]);
        $this->assertNull($rows['2026-03-16'][CustomReportDefinition::MEASURE_AOV]);
    }

    /**
     * THE TOTALS: two of the five are NOT the column added up, and both are computed over the
     * window.
     *
     * Orders 6; value 100.00 + 50.00 + 25.50 + 10.00 + 40.00 = 225.50 (the EUR 200.00 excluded);
     * items 6 + 4 = 10; customers {11, 12, 13} = **3**, while the column adds to 2 + 2 = **4**;
     * average 225.50 / 5 = 45.10, where 5 is the orders that carried a value.
     */
    public function test_the_totals_are_the_periods_own_and_not_the_columns_sum(): void
    {
        $this->seedStore();

        $run = $this->runReport(CustomReportDefinition::DIM_WEEK, array_keys(CustomReportDefinition::measures()));
        $totals = $run->totals();

        $this->assertSame(6, $totals[CustomReportDefinition::MEASURE_ORDERS]);
        $this->assertSame(225.50, $totals[CustomReportDefinition::MEASURE_ORDER_VALUE]);
        $this->assertSame(10, $totals[CustomReportDefinition::MEASURE_ITEMS]);
        $this->assertSame(45.10, $totals[CustomReportDefinition::MEASURE_AOV]);

        $columnSum = 0;

        foreach ($run->rows() as $row) {
            $columnSum += (int) $row['values'][CustomReportDefinition::MEASURE_CUSTOMERS];
        }

        $this->assertSame(4, $columnSum, 'premise: customer 11 ordered in two different weeks');
        $this->assertSame(
            3,
            $totals[CustomReportDefinition::MEASURE_CUSTOMERS],
            'the customer total is the column added up, so a shopper who ordered twice is counted twice'
        );
    }

    /**
     * EVERY DAY IN THE WINDOW IS A ROW, so a day with no orders is a visible zero.
     *
     * 1–31 March is 31 rows. If the report listed only the days that have orders, this fixture
     * would render FOUR rows and a merchant scanning it would read continuous trading across a
     * month in which the store took orders on four days.
     */
    public function test_a_day_with_no_orders_is_a_zero_row_rather_than_a_missing_one(): void
    {
        $this->seedStore();

        $run = $this->runReport(CustomReportDefinition::DIM_DAY, [CustomReportDefinition::MEASURE_ORDERS]);

        $this->assertCount(31, $run->rows());

        $rows = $this->byKey($run);

        $this->assertSame(2, $rows['2026-03-02'][CustomReportDefinition::MEASURE_ORDERS]);
        $this->assertSame(0, $rows['2026-03-06'][CustomReportDefinition::MEASURE_ORDERS]);
        $this->assertArrayHasKey('2026-03-31', $rows);
        $this->assertSame(0, $rows['2026-03-31'][CustomReportDefinition::MEASURE_ORDERS]);
    }

    /**
     * A ROW THAT IS ONLY PARTLY INSIDE THE WINDOW SAYS SO. THE GROUPED DATE-BOUNDARY DEFECT.
     *
     * 1–31 March grouped by week gives six rows: the first (23 Feb – 1 Mar) and the last
     * (30 Mar – 5 Apr) reach outside the window and the four between them do not. Nothing is
     * arithmetically wrong about a partial row; the misreading is, and it is invisible without this
     * flag — a merchant comparing the first row against the second compares one day against seven.
     */
    public function test_a_week_that_reaches_outside_the_window_is_flagged_and_a_whole_one_is_not(): void
    {
        $this->seedStore();

        $partial = [];

        foreach ($this->runReport(CustomReportDefinition::DIM_WEEK, [CustomReportDefinition::MEASURE_ORDERS])->rows() as $row) {
            $partial[$row['key']] = $row['partial'];
        }

        $this->assertSame([
            '2026-02-23' => true,
            '2026-03-02' => false,
            '2026-03-09' => false,
            '2026-03-16' => false,
            '2026-03-23' => false,
            '2026-03-30' => true,
        ], $partial);
    }

    /** THE SAME PROPERTY FOR MONTHS, where it is the one a merchant is most likely to misread. */
    public function test_a_month_only_partly_inside_the_window_is_flagged(): void
    {
        $this->seedStore();

        $partial = [];

        foreach ($this->runReport(
            CustomReportDefinition::DIM_MONTH,
            [CustomReportDefinition::MEASURE_ORDERS],
            null,
            $this->period('2026-03-15', '2026-04-10')
        )->rows() as $row) {
            $partial[$row['key']] = $row['partial'];
        }

        $this->assertSame(['2026-03' => true, '2026-04' => true], $partial);
    }

    /** AND A WHOLE CALENDAR MONTH ASKED FOR AS A WHOLE MONTH IS NOT FLAGGED. */
    public function test_a_whole_month_window_grouped_by_month_is_not_flagged_as_partial(): void
    {
        $this->seedStore();

        $rows = $this->runReport(CustomReportDefinition::DIM_MONTH, [CustomReportDefinition::MEASURE_ORDERS])->rows();

        $this->assertCount(1, $rows);
        $this->assertSame('2026-03', $rows[0]['key']);
        $this->assertFalse($rows[0]['partial']);
        $this->assertSame(6, $rows[0]['values'][CustomReportDefinition::MEASURE_ORDERS]);
    }

    /**
     * `DATA-007` — A REISSUED DUPLICATE AND AN IMPORTED HISTORICAL ORDER ARE NOT NEW SALES.
     *
     * Both fixture rows sit INSIDE the window and each carries a price larger than everything else
     * put together, so if either were counted the totals above would be wrong by a visible amount
     * rather than subtly. The predicate is `Order::onlyNewSales()`, shared with the dashboard's
     * sales chart and the metric layer — not a copy.
     */
    public function test_a_reissue_and_an_import_are_excluded_from_every_figure(): void
    {
        $this->seedStore();

        $totals = $this->runReport(CustomReportDefinition::DIM_MONTH, [
            CustomReportDefinition::MEASURE_ORDERS,
            CustomReportDefinition::MEASURE_ORDER_VALUE,
        ])->totals();

        $this->assertSame(6, $totals[CustomReportDefinition::MEASURE_ORDERS]);
        $this->assertSame(225.50, $totals[CustomReportDefinition::MEASURE_ORDER_VALUE]);
    }

    /** ORDERS EITHER SIDE OF THE WINDOW ARE OUT, inclusive on both bounds. */
    public function test_the_window_is_inclusive_at_both_ends_and_excludes_what_is_outside_it(): void
    {
        $this->seedStore();

        // 28 February 23:59 and 1 April 00:01 are each one minute outside a day-aligned window.
        $narrow = $this->runReport(
            CustomReportDefinition::DIM_MONTH,
            [CustomReportDefinition::MEASURE_ORDERS],
            null,
            $this->period('2026-03-01', '2026-03-31')
        );

        $this->assertSame(6, $narrow->totals()[CustomReportDefinition::MEASURE_ORDERS]);

        // Widen by one day at each end and both appear, which is what makes the first claim a
        // measurement of the BOUNDS rather than of the rows happening to be absent.
        $wide = $this->runReport(
            CustomReportDefinition::DIM_MONTH,
            [CustomReportDefinition::MEASURE_ORDERS],
            null,
            $this->period('2026-02-28', '2026-04-01')
        );

        $this->assertSame(8, $wide->totals()[CustomReportDefinition::MEASURE_ORDERS]);
    }

    /**
     * TENANCY. `Order` IS IN NO `scoped_models` ALLOWLIST, so nothing but the named predicate
     * narrows this.
     *
     * The second store's single order is 5,000.00 — larger than this store's whole month — so a
     * missing `store_id` would not be a subtle discrepancy, and `null_tenant => 'open'` means the
     * global scope would have added nothing at all.
     */
    public function test_another_tenants_orders_are_not_in_this_stores_report(): void
    {
        $this->seedStore();

        [$other, $otherStore] = $this->makeTenant();

        $this->makeOrder($otherStore, [
            'order_date' => '2026-03-02 10:00:00',
            'final_price' => 5000.00,
            'currency_code' => 'USD',
            'customer_id' => 77,
            'product_json' => json_encode([['product_id' => 1, 'qty' => 9]]),
        ]);

        $totals = $this->runReport(CustomReportDefinition::DIM_MONTH, array_keys(CustomReportDefinition::measures()))->totals();

        $this->assertSame(6, $totals[CustomReportDefinition::MEASURE_ORDERS]);
        $this->assertSame(225.50, $totals[CustomReportDefinition::MEASURE_ORDER_VALUE]);
        $this->assertSame(10, $totals[CustomReportDefinition::MEASURE_ITEMS]);
        $this->assertSame(3, $totals[CustomReportDefinition::MEASURE_CUSTOMERS]);

        $this->assertSame(
            1,
            (int) Order::withoutGlobalScopes()->where('store_id', $otherStore->id)->count(),
            'premise: the other store really does hold the 5,000.00 order this test says it excludes'
        );
    }

    /**
     * THE CURRENCY RULE, AND BOTH OF ITS DISCLOSURES.
     *
     * One order in EUR is left out of the money columns and its code is named; one with no recorded
     * currency is folded into USD and the count is stated. The caveat sentences come from
     * `MetricCaveat`, so this screen cannot word a limitation differently from the analytics tiles.
     */
    public function test_a_foreign_currency_order_is_excluded_and_both_currency_facts_are_disclosed(): void
    {
        $this->seedStore();

        $run = $this->runReport(CustomReportDefinition::DIM_MONTH, [
            CustomReportDefinition::MEASURE_ORDERS,
            CustomReportDefinition::MEASURE_ORDER_VALUE,
        ]);

        $this->assertContains(MetricCaveat::MIXED_CURRENCY, $run->caveats());
        $this->assertContains(MetricCaveat::CURRENCY_UNRECORDED, $run->caveats());

        $notes = implode(' | ', $run->notes());

        $this->assertStringContainsString('EUR', $notes, 'the excluded currency is not named');
        $this->assertStringContainsString(
            __('Orders in another currency (:codes), left out of every money column: :count. Nothing has been converted.', ['codes' => 'EUR', 'count' => 1]),
            $notes
        );
        $this->assertStringContainsString(
            __('Orders with no currency recorded, counted in :currency: :count.', ['currency' => 'USD', 'count' => 1]),
            $notes
        );
    }

    /**
     * A STORE WITH NO FOREIGN AND NO UNRECORDED CURRENCY CARRIES NEITHER CAVEAT.
     *
     * The negative half, and it is the half that makes the positive one worth having: a caveat
     * attached unconditionally says nothing, and `P05-04` records that a caveat which overstates is
     * its own trustworthiness defect.
     */
    public function test_a_single_currency_store_carries_no_currency_caveat_at_all(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $this->storeId = (int) $store->id;

        $this->order('2026-03-02 10:00:00', 100.00, 'USD', 11, 1);

        $run = $this->runReport(CustomReportDefinition::DIM_MONTH, [
            CustomReportDefinition::MEASURE_ORDERS,
            CustomReportDefinition::MEASURE_ORDER_VALUE,
        ]);

        $this->assertSame([], $run->caveats());
        $this->assertSame(100.00, $run->totals()[CustomReportDefinition::MEASURE_ORDER_VALUE]);
    }

    /** A GUEST ORDER COUNTS AS AN ORDER AND NOT AS A CUSTOMER, and the gap is stated. */
    public function test_an_order_with_no_customer_is_counted_as_an_order_and_disclosed(): void
    {
        $this->seedStore();

        $run = $this->runReport(CustomReportDefinition::DIM_MONTH, [
            CustomReportDefinition::MEASURE_ORDERS,
            CustomReportDefinition::MEASURE_CUSTOMERS,
        ]);

        $this->assertSame(6, $run->totals()[CustomReportDefinition::MEASURE_ORDERS]);
        $this->assertSame(3, $run->totals()[CustomReportDefinition::MEASURE_CUSTOMERS]);
        $this->assertContains(MetricCaveat::UNIDENTIFIED_CUSTOMERS_EXCLUDED, $run->caveats());
    }

    /**
     * THE STATE FILTER NARROWS THE ROWS AND THE FILTER NOTE SAYS WHICH.
     *
     * Two of the six in-window orders are moved to Delivered, so a filtered report must show two.
     * `0` (Pending) is driven as well, because a filter of zero that was read as "no filter" would
     * return all six and look like a feature that does nothing.
     */
    public function test_the_order_state_filter_narrows_the_report_including_when_it_is_pending(): void
    {
        $this->seedStore();

        \Illuminate\Support\Facades\DB::table('orders')
            ->where('store_id', $this->storeId)
            ->whereIn('order_date', ['2026-03-02 10:00:00', '2026-03-05 09:00:00'])
            ->update(['delivered_status' => \App\Http\Controllers\HomeController::ORDER_STATUS_DELIVERED]);

        $delivered = $this->runReport(
            CustomReportDefinition::DIM_MONTH,
            [CustomReportDefinition::MEASURE_ORDERS],
            \App\Http\Controllers\HomeController::ORDER_STATUS_DELIVERED
        );

        $this->assertSame(2, $delivered->totals()[CustomReportDefinition::MEASURE_ORDERS]);

        $pending = $this->runReport(
            CustomReportDefinition::DIM_MONTH,
            [CustomReportDefinition::MEASURE_ORDERS],
            \App\Http\Controllers\HomeController::ORDER_STATUS_PENDING
        );

        $this->assertSame(4, $pending->totals()[CustomReportDefinition::MEASURE_ORDERS]);
    }

    /**
     * A CATEGORICAL GROUPING NORMALISES ITS KEY AND KEEPS THE MERCHANT'S OWN SPELLING AS THE LABEL.
     *
     * `cod`, `COD` and ` Cash On Delivery ` are three spellings in this database; the first two are
     * one method and must be one row. Reproduced from `Metric::normalisedPaymentTypeSql()`, which
     * does the same thing in SQL for the same reason.
     */
    public function test_payment_methods_differing_only_in_case_are_one_row(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $this->storeId = (int) $store->id;

        $this->order('2026-03-02 10:00:00', 10.00, 'USD', 11, 1, ['payment_type' => 'COD']);
        $this->order('2026-03-03 10:00:00', 20.00, 'USD', 12, 1, ['payment_type' => ' cod ']);
        $this->order('2026-03-04 10:00:00', 30.00, 'USD', 13, 1, ['payment_type' => 'paypal']);

        $run = $this->runReport(CustomReportDefinition::DIM_PAYMENT, [
            CustomReportDefinition::MEASURE_ORDERS,
            CustomReportDefinition::MEASURE_ORDER_VALUE,
        ]);

        $rows = $run->rows();

        $this->assertCount(2, $rows, 'two spellings of one payment method became two rows');

        $byLabel = [];

        foreach ($rows as $row) {
            $byLabel[strtolower(trim($row['label']))] = $row['values'];
        }

        $this->assertSame(2, $byLabel['cod'][CustomReportDefinition::MEASURE_ORDERS]);
        $this->assertSame(30.00, $byLabel['cod'][CustomReportDefinition::MEASURE_ORDER_VALUE]);
        $this->assertSame(1, $byLabel['paypal'][CustomReportDefinition::MEASURE_ORDERS]);
    }

    /** A CATEGORICAL REPORT IS ORDERED BY ITS FIRST COLUMN, LARGEST FIRST — a breakdown's own order. */
    public function test_a_categorical_report_puts_its_largest_row_first(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $this->storeId = (int) $store->id;

        $this->order('2026-03-02 10:00:00', 10.00, 'USD', 11, 1, ['payment_type' => 'small']);
        $this->order('2026-03-03 10:00:00', 20.00, 'USD', 12, 1, ['payment_type' => 'big']);
        $this->order('2026-03-04 10:00:00', 30.00, 'USD', 13, 1, ['payment_type' => 'big']);

        $rows = $this->runReport(CustomReportDefinition::DIM_PAYMENT, [CustomReportDefinition::MEASURE_ORDERS])->rows();

        $this->assertSame('big', $rows[0]['label']);
        $this->assertSame(2, $rows[0]['values'][CustomReportDefinition::MEASURE_ORDERS]);
    }
}
