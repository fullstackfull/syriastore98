<?php

namespace Tests\Feature\Reports;

use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Setting;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P05-02` (1) — WHAT THE TWO SALES CHARTS ANSWER, PINNED TO THE CENT BEFORE THE ARITHMETIC MOVED.
 * =================================================================================================
 *
 * `ReportController::order_reports_chart()` and `::order_reports_chart_data()` held **thirty**
 * inline `+= (float)` money accumulations, fifteen in each, spread over five period arms apiece.
 * `P05-02`'s fifth clause is *"No controller computes money inline"*, and closing it means moving
 * those additions out of the controller — which is a change to WHERE the arithmetic happens and
 * must not become a change to WHAT it computes. A money figure's basis is owner territory
 * (CLAUDE.md §2), and the `P05-02` row records a relocation onto `GrossMerchandiseValue`'s DEFAULT
 * basis as exactly such a change, because that basis excludes cancellations and these charts do not.
 *
 * THIS FILE IS THE INSTRUMENT THAT TELLS THE TWO APART. It was written and proved GREEN against the
 * unmodified handlers, then re-run unchanged against the relocated ones; every literal below is a
 * measurement of the pre-refactor code, not an intention. If a later change moves a figure by one
 * cent, a case here names the arm, the handler and the bucket.
 *
 * WHAT IS PINNED, AND WHY THESE ORDERS. One fixture set per arm, each carrying the five populations
 * whose treatment is the whole question:
 *
 *   * AN ORDINARY SALE (120.50 / 10.00 delivery / 5.50 tax, coupon applied 7.25).
 *   * A CANCELLED ORDER (40.25, `delivered_status` = 2) — **counted in full**, on the same day as
 *     the ordinary sale so the bucket is a SUM of the two rather than either one. That inclusion is
 *     this screen's declared basis, not a defect this lane may fix: `P05-02` records the overstatement
 *     against the ledger tile beside it as owner decision `D1`/`D2`.
 *   * A REFUNDED ORDER (80.00, `delivered_status` = 3, with an approved `OrderRefund` of 30.00) —
 *     also **counted in full**: no predicate in either handler reads a refund. Same disposition.
 *   * A ZERO-TOTAL ORDER — a bucket that EXISTS with the value 0, which is not the same wire value
 *     as a bucket that is absent, and the two are told apart below.
 *   * A SECOND STORE'S ORDER at 4,242.42, an amount nothing else in the fixture could produce, so a
 *     tenancy regression would be unmistakable rather than plausible.
 *   * TWO WINDOW BOUNDARIES — one order at 00:00:00 on the first day and one at 23:45:00 on the
 *     last, plus one a minute outside each end. A fixture whose rows all sit mid-window cannot tell
 *     an inclusive endpoint from an exclusive one, and the late time is the only row that proves
 *     the day bucket is read off `order_date` rather than a truncated date.
 *
 * THE SIX RENDERED TILES ARE PINNED TOO, not only the JSON series. Four of the thirty accumulations
 * per arm feed `$TotalgrossSale`, `$TotalNetSale`, `$TotalCouponAmount` and `$TotalShippingCharge`,
 * which reach the browser ONLY inside the rendered `html` — a test that read the JSON alone would
 * leave the summary figures, the ones a merchant reconciles against, entirely unpinned.
 *
 * TWO ARMS ARE PINNED BY INDEX RATHER THAN AS A WHOLE ARRAY, deliberately. `this-month` and
 * `last-month` return one bucket per day of a month whose LENGTH depends on when the suite runs, so
 * a whole-array literal would be a calendar assertion wearing a money assertion's clothes —
 * CLAUDE.md records a harness that read 4 failures against correct behaviour for exactly that. The
 * content is still pinned completely: every seeded bucket by value, and every other bucket asserted
 * to be `0`.
 *
 * `assertSame` THROUGHOUT, AND THE TYPES ARE PART OF THE CLAIM. `json_encode()` renders a whole
 * float as `80`, which decodes as `int`, so these literals record the WIRE values the browser and
 * the Flutter client receive rather than PHP's internal types.
 */
final class OrderChartMoneyCharacterisationTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Both handlers: the thirty accumulations were fifteen in each. */
    private const CHARTS = [
        'order_reports_chart' => '/order-reports-chart',
        'order_reports_chart_data' => '/order-reports-chart-data',
    ];

    /** `HomeController::ORDER_STATUS_CANCEL`, quoted rather than imported for the same reason. */
    private const CANCELLED = 2;

    private const RETURNED = 3;

    /** A FIXED range, so this arm is deterministic whatever day the suite runs on. */
    private const RANGE = '2026-03-01 to 2026-03-31';

    /** @return array{0: \App\Models\User, 1: Store} */
    private function merchantWhoMayRead(): array
    {
        [$merchant, $store] = $this->makeTenant();

        /* `Manage Order Reports` is what `ReportPermission::ACTIONS` maps both handlers to;
           `Manage Reports` is the fail-closed fallback and would be inert here. */
        $this->grantPermission($merchant, 'Manage Order Reports');

        /* Without this row `ReportCurrencyNarrowing` has nothing to narrow TO, so every money
           figure below would be measuring the un-narrowed path instead of the shipped one. */
        Setting::create([
            'name' => 'defult_currancy',
            'value' => 'USD',
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);

        /* A 500 would render the debug bar instead of the exception, and these are money
           assertions: the message is how the next reader finds out why. */
        config(['app.debug' => false]);
        Cache::forget('admin_details');

        return [$merchant, $store];
    }

    private function orderOn(Store $store, string $when, float $final, float $delivery, float $tax, array $extra = []): Order
    {
        return Order::create(array_merge([
            'product_order_id' => 'OCC-'.strtoupper($this->uniqueFixtureRef()),
            /* `order_date`, not `created_at`: every series in this centre windows `order_date`. */
            'order_date' => $when,
            'customer_id' => 0,
            'is_guest' => 0,
            'product_json' => json_encode([['id' => 1, 'qty' => 2, 'price' => $final]]),
            'product_id' => '1',
            'product_price' => $final,
            /* The LINE-LEVEL component, deliberately NOT the figure the charts read: `P04-P2-03`
               re-pointed them onto `order_coupon_details`, and leaving this non-zero would let a
               regression back onto `orders.coupon_price` pass unnoticed. */
            'coupon_price' => 99.99,
            'delivery_price' => $delivery,
            'tax_price' => $tax,
            'final_price' => $final,
            'payment_type' => 'cod',
            'payment_status' => 'Paid',
            'delivered_status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ], $extra));
    }

    /** The authoritative applied discount `AppliedCouponDiscountPerOrder` reads. */
    private function couponOn(Order $order, float $applied): Order
    {
        DB::table('order_coupon_details')->insert([
            'order_id' => $order->id,
            'product_order_id' => $order->product_order_id,
            'coupon_id' => 1,
            /* Two bases, two different numbers, so one assertion separates them. */
            'coupon_discount_amount' => 1.00,
            'applied_discount_amount' => $applied,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $order;
    }

    /**
     * The five populations, on the four dates the caller names.
     *
     * @param  array{plain: string, cancelled: string, refunded: string, zero: string}  $dates
     */
    private function seedCanonicalSet(Store $store, array $dates): void
    {
        $this->couponOn($this->orderOn($store, $dates['plain'], 120.50, 10.00, 5.50), 7.25);

        $this->couponOn(
            $this->orderOn($store, $dates['cancelled'], 40.25, 4.00, 1.25, ['delivered_status' => self::CANCELLED]),
            2.50
        );

        $refunded = $this->orderOn($store, $dates['refunded'], 80.00, 6.00, 4.00, ['delivered_status' => self::RETURNED]);
        OrderRefund::create([
            'order_id' => $refunded->id,
            'refund_status' => 'Approved',
            'refund_reason' => 'Other',
            'refund_amount' => 30.00,
            'store_id' => $store->id,
        ]);

        $this->orderOn($store, $dates['zero'], 0.00, 0.00, 0.00);

        /* ANOTHER TENANT, at an amount nothing else here can produce. */
        [, $otherStore] = $this->makeTenant();
        $this->couponOn($this->orderOn($otherStore, $dates['plain'], 4242.42, 42.42, 4.24), 424.24);
    }

    /** @return array<string, mixed> */
    private function chartJson($merchant, string $path, array $query): array
    {
        $response = $this->actingAs($merchant->fresh())->get($path.'?'.http_build_query($query));

        $this->assertSame(200, $response->status(), $path.' did not answer 200.');

        return (array) $response->json();
    }

    /**
     * The figures as the page renders them: the contents of every `ss-stat__value` span.
     *
     * @return list<string>
     */
    private function tileValues(string $html): array
    {
        preg_match_all('#<span class="ss-stat__value"[^>]*>(.*?)</span>#s', $html, $matches);

        return array_values(array_filter(array_map(
            static fn ($value) => trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5)),
            $matches[1] ?? []
        ), static fn ($value) => $value !== ''));
    }

    /**
     * Every bucket of one series, by index: the named ones by value, every other one `0`.
     *
     * @param  array<int, int|float>  $seeded
     */
    private function assertBuckets(string $label, array $actual, array $seeded, int $length): void
    {
        $this->assertCount($length, $actual, $label.': the number of buckets moved.');

        foreach ($actual as $index => $value) {
            $this->assertSame($seeded[$index] ?? 0, $value, sprintf(
                '%s: bucket %d answered %s where the pre-refactor handler answered %s.',
                $label, $index, json_encode($value), json_encode($seeded[$index] ?? 0)
            ));
        }
    }

    // ----------------------------------------------------------------- the premise

    /**
     * THE FIXTURE REALLY REACHES THE HANDLER.
     *
     * Every literal below is worthless if the orders are outside the window, the permission is
     * wrong or the store is not the one the handler resolves: each of those answers 200 with every
     * series zero, and a characterisation test full of zeroes passes against anything.
     */
    public function test_the_premise_that_the_fixture_reaches_the_handler_at_all(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $this->seedCanonicalSet($store, [
            'plain' => '2026-03-05 10:00:00',
            'cancelled' => '2026-03-05 11:00:00',
            'refunded' => '2026-03-12 09:30:00',
            'zero' => '2026-03-20 08:00:00',
        ]);

        foreach (self::CHARTS as $name => $path) {
            $json = $this->chartJson($merchant, $path, ['Date' => self::RANGE]);

            $this->assertGreaterThan(0, (float) array_sum((array) $json['GrossSaleTotal']),
                $name.' answered an all-zero gross series, so the fixture never reached it.');
            $this->assertNotSame('', (string) ($json['html'] ?? ''),
                $name.' rendered no html, so the six summary tiles are unpinned.');
            $this->assertCount(7, $this->tileValues((string) $json['html']),
                $name.' did not render the seven stat values this file pins.');
        }
    }

    // ----------------------------------------------------------------- the custom range

    /**
     * THE CUSTOM-RANGE ARM, PINNED WHOLE. One bucket per distinct day that holds a new sale, in the
     * order the handler discovers them — which is insertion order and not calendar order, a quirk
     * this file records rather than corrects.
     */
    public function test_the_custom_range_arm_answers_the_pinned_series_and_tiles_from_both_handlers(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $this->seedCanonicalSet($store, [
            'plain' => '2026-03-05 10:00:00',
            'cancelled' => '2026-03-05 11:00:00',
            'refunded' => '2026-03-12 09:30:00',
            'zero' => '2026-03-20 08:00:00',
        ]);

        /* THE WINDOW'S OWN EDGES, and one minute outside each. */
        $this->orderOn($store, '2026-03-01 00:00:00', 11.11, 1.00, 0.11);
        $this->orderOn($store, '2026-03-31 23:45:00', 22.22, 2.00, 0.22);
        $this->orderOn($store, '2026-02-28 23:59:00', 9999.01, 0.00, 0.00);
        $this->orderOn($store, '2026-04-01 00:00:01', 9999.02, 0.00, 0.00);

        foreach (self::CHARTS as $name => $path) {
            $json = $this->chartJson($merchant, $path, ['Date' => self::RANGE]);

            $this->assertSame(
                ['2026-03-05', '2026-03-12', '2026-03-20', '2026-03-01', '2026-03-31'],
                $json['monthList'],
                $name.': the X axis moved.'
            );

            /* 120.50 + 40.25 cancelled on one day; 80.00 refunded; 0.00; then the two edges. */
            $this->assertSame([160.75, 80, 0, 11.11, 22.22], $json['GrossSaleTotal'], $name.': gross');
            $this->assertSame([140, 70, 0, 10, 20], $json['NetSaleTotal'], $name.': net');
            $this->assertSame([14, 6, 0, 1, 2], $json['ShippingTotal'], $name.': shipping');
            $this->assertSame([9.75, 0, 0, 0, 0], $json['CouponTotal'], $name.': coupon');
            $this->assertSame([80.375, 80, 0, 11.11, 22.22], $json['AverageGrossSales'], $name.': average gross');
            $this->assertSame([70, 70, 0, 10, 20], $json['AverageNetSales'], $name.': average net');

            $this->assertSame(
                ['$274.08', '$240', '6', '12', '$23', '9.75'],
                $this->moneyTiles($json),
                $name.': the rendered summary tiles moved.'
            );
        }
    }

    /**
     * THE SIX FIGURES A MERCHANT READS AT THE TOP OF THE CARD, in the partial's own order, with the
     * currency symbol as it renders and the ledger tile dropped (it is the metric layer's already
     * and no accumulation feeds it).
     *
     * @return list<string>
     */
    private function moneyTiles(array $json): array
    {
        $tiles = $this->tileValues((string) ($json['html'] ?? ''));

        /* Index 5 is `Payments received`, a `FinanceLedgerFigures` figure wrapped in the locale's
           own bidi isolates; it is not one of the thirty accumulations. The coupon tile that
           follows it is, so it is kept, with the symbol stripped for the same reason. */
        unset($tiles[5]);

        return array_values(array_map(
            static fn (string $value, int $index): string => $index === 6 ? ltrim($value, '$') : $value,
            $tiles,
            array_keys($tiles)
        ));
    }

    // ----------------------------------------------------------------- the year arm

    /** THE `year` ARM, PINNED WHOLE: twelve month buckets of the current year, whatever today is. */
    public function test_the_year_arm_answers_the_pinned_twelve_month_series_from_both_handlers(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $year = date('Y');

        $this->seedCanonicalSet($store, [
            'plain' => $year.'-02-10 10:00:00',
            'cancelled' => $year.'-02-20 11:00:00',
            'refunded' => $year.'-05-15 09:30:00',
            'zero' => $year.'-11-30 08:00:00',
        ]);

        $this->orderOn($store, $year.'-01-01 00:00:00', 11.11, 1.00, 0.11);
        $this->orderOn($store, $year.'-12-31 23:45:00', 22.22, 2.00, 0.22);
        $this->orderOn($store, ((int) $year - 1).'-12-31 23:59:00', 9999.01, 0.00, 0.00);

        foreach (self::CHARTS as $name => $path) {
            $json = $this->chartJson($merchant, $path, ['chart_data' => 'year']);

            /* February holds the ordinary sale AND the cancelled one, on different days, so this
               arm also proves the two reach one MONTH bucket. */
            $this->assertSame([11.11, 160.75, 0, 0, 80, 0, 0, 0, 0, 0, 0, 22.22],
                $json['GrossSaleTotal'], $name.': gross');
            $this->assertSame([10, 140, 0, 0, 70, 0, 0, 0, 0, 0, 0, 20],
                $json['NetSaleTotal'], $name.': net');
            $this->assertSame([1, 14, 0, 0, 6, 0, 0, 0, 0, 0, 0, 2],
                $json['ShippingTotal'], $name.': shipping');
            $this->assertSame([0, 9.75, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0],
                $json['CouponTotal'], $name.': coupon');
            $this->assertSame([11.11, 80.375, 0, 0, 80, 0, 0, 0, 0, 0, 0, 22.22],
                $json['AverageGrossSales'], $name.': average gross');
            $this->assertSame([10, 70, 0, 0, 70, 0, 0, 0, 0, 0, 0, 20],
                $json['AverageNetSales'], $name.': average net');

            $this->assertSame(['$274.08', '$240', '6', '12', '$23', '9.75'],
                $this->moneyTiles($json), $name.': the rendered summary tiles moved.');
        }
    }

    // ----------------------------------------------------------------- the seven-day arm

    /**
     * THE `seven-day` ARM, PINNED WHOLE — the one arm whose money was NOT accumulated from a
     * hydrated collection until `P05-05`, and the only one that totals per BUCKET and then adds the
     * buckets up. Seven buckets ending today, so the literal is deterministic.
     */
    public function test_the_seven_day_arm_answers_the_pinned_seven_bucket_series_from_both_handlers(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();

        $this->seedCanonicalSet($store, [
            'plain' => now()->subDays(5)->setTime(10, 0)->toDateTimeString(),
            'cancelled' => now()->subDays(5)->setTime(11, 0)->toDateTimeString(),
            'refunded' => now()->subDays(3)->setTime(9, 30)->toDateTimeString(),
            'zero' => now()->subDays(1)->setTime(8, 0)->toDateTimeString(),
        ]);

        $this->orderOn($store, now()->subDays(6)->setTime(0, 0)->toDateTimeString(), 11.11, 1.00, 0.11);
        $this->orderOn($store, now()->setTime(23, 45)->toDateTimeString(), 22.22, 2.00, 0.22);
        $this->orderOn($store, now()->subDays(7)->setTime(23, 59)->toDateTimeString(), 9999.01, 0.00, 0.00);

        foreach (self::CHARTS as $name => $path) {
            $json = $this->chartJson($merchant, $path, ['chart_data' => 'seven-day']);

            $this->assertSame([11.11, 160.75, 0, 80, 0, 0, 22.22], $json['GrossSaleTotal'], $name.': gross');
            $this->assertSame([10, 140, 0, 70, 0, 0, 20], $json['NetSaleTotal'], $name.': net');
            $this->assertSame([1, 14, 0, 6, 0, 0, 2], $json['ShippingTotal'], $name.': shipping');
            $this->assertSame([0, 9.75, 0, 0, 0, 0, 0], $json['CouponTotal'], $name.': coupon');
            $this->assertSame([11.11, 80.375, 0, 80, 0, 0, 22.22], $json['AverageGrossSales'], $name.': average gross');
            $this->assertSame([10, 70, 0, 70, 0, 0, 20], $json['AverageNetSales'], $name.': average net');

            $this->assertSame(['$274.08', '$240', '6', '12', '$23', '9.75'],
                $this->moneyTiles($json), $name.': the rendered summary tiles moved.');
        }
    }

    // ----------------------------------------------------------------- the two month arms

    /** THE `this-month` ARM: one bucket per day of the current month. */
    public function test_the_this_month_arm_answers_the_pinned_day_buckets_from_both_handlers(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $month = date('Y-m');

        $this->seedCanonicalSet($store, [
            'plain' => $month.'-07 10:00:00',
            'cancelled' => $month.'-07 11:00:00',
            'refunded' => $month.'-14 09:30:00',
            'zero' => $month.'-21 08:00:00',
        ]);

        $this->assertDayBuckets($merchant, ['chart_data' => 'this-month'],
            (int) \Carbon\Carbon::now()->daysInMonth);
    }

    /** THE `last-month` ARM: the same shape over the previous month's own length. */
    public function test_the_last_month_arm_answers_the_pinned_day_buckets_from_both_handlers(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $month = \Carbon\Carbon::now()->subMonthNoOverflow()->format('Y-m');

        $this->seedCanonicalSet($store, [
            'plain' => $month.'-07 10:00:00',
            'cancelled' => $month.'-07 11:00:00',
            'refunded' => $month.'-14 09:30:00',
            'zero' => $month.'-21 08:00:00',
        ]);

        $this->assertDayBuckets($merchant, ['chart_data' => 'last-month'],
            (int) \Carbon\Carbon::now()->subMonthNoOverflow()->daysInMonth);
    }

    /**
     * The two day-bucketed arms share one expectation: the 7th, 14th and 21st carry the fixture and
     * every other day of the month is `0`.
     */
    private function assertDayBuckets($merchant, array $query, int $daysInMonth): void
    {
        foreach (self::CHARTS as $name => $path) {
            $json = $this->chartJson($merchant, $path, $query);
            $label = $name.' '.json_encode($query);

            $this->assertBuckets($label.': gross', $json['GrossSaleTotal'],
                [6 => 160.75, 13 => 80, 20 => 0], $daysInMonth);
            $this->assertBuckets($label.': net', $json['NetSaleTotal'],
                [6 => 140, 13 => 70, 20 => 0], $daysInMonth);
            $this->assertBuckets($label.': shipping', $json['ShippingTotal'],
                [6 => 14, 13 => 6, 20 => 0], $daysInMonth);
            $this->assertBuckets($label.': coupon', $json['CouponTotal'],
                [6 => 9.75, 13 => 0, 20 => 0], $daysInMonth);
            $this->assertBuckets($label.': average gross', $json['AverageGrossSales'],
                [6 => 80.375, 13 => 80, 20 => 0], $daysInMonth);
            $this->assertBuckets($label.': average net', $json['AverageNetSales'],
                [6 => 70, 13 => 70, 20 => 0], $daysInMonth);

            $this->assertSame(['$240.75', '$210', '4', '8', '$20', '9.75'],
                $this->moneyTiles($json), $label.': the rendered summary tiles moved.');
        }
    }

    // ----------------------------------------------------------------- what the basis IS

    /**
     * THE INCLUSION QUESTION, STATED AS A FIGURE RATHER THAN LEFT IN THE LITERALS ABOVE.
     *
     * The cancelled order and the refunded order are both counted in full, and this case says so in
     * one arithmetic step so that a later "tidy-up" onto a basis that excludes either cannot read as
     * a refactor. `P05-02` records the resulting overstatement against the ledger tile beside it as
     * owner decision `D1`/`D2`; this lane moved the arithmetic and changed no basis.
     */
    public function test_a_cancelled_and_a_refunded_order_are_both_counted_in_full(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $this->seedCanonicalSet($store, [
            'plain' => '2026-03-05 10:00:00',
            'cancelled' => '2026-03-06 11:00:00',
            'refunded' => '2026-03-07 09:30:00',
            'zero' => '2026-03-08 08:00:00',
        ]);

        foreach (self::CHARTS as $name => $path) {
            $json = $this->chartJson($merchant, $path, ['Date' => self::RANGE]);

            $this->assertSame([120.5, 40.25, 80, 0], $json['GrossSaleTotal'], sprintf(
                '%s: the four populations no longer contribute 120.50, 40.25 (CANCELLED), 80.00 '
                .'(REFUNDED) and 0.00. If a cancellation or a refund has started being excluded, '
                .'that is a change of declared basis and belongs to the owner (D1/D2), not to a '
                .'refactor — see the P05-02 row.', $name
            ));

            $this->assertSame('$240.75', $this->moneyTiles($json)[0], sprintf(
                '%s: the gross tile is no longer the sum of all four, cancellation and refund '
                .'included.', $name
            ));
        }
    }

    /**
     * ANOTHER TENANT'S ORDER MOVES NO FIGURE ON EITHER HANDLER.
     *
     * `Order` is NOT in `config/tenancy.php`'s `scoped_models` — CLAUDE.md's table says so in terms
     * — so nothing but each query's own `where('store_id', ...)` keeps these series apart, and a
     * relocation that dropped one would be a cross-tenant money leak rather than a wrong total.
     */
    public function test_a_second_stores_order_moves_no_figure_on_either_handler(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $this->seedCanonicalSet($store, [
            'plain' => '2026-03-05 10:00:00',
            'cancelled' => '2026-03-05 11:00:00',
            'refunded' => '2026-03-12 09:30:00',
            'zero' => '2026-03-20 08:00:00',
        ]);

        foreach (self::CHARTS as $name => $path) {
            $json = $this->chartJson($merchant, $path, ['Date' => self::RANGE]);
            $html = (string) ($json['html'] ?? '');

            $this->assertSame(240.75, round((float) array_sum((array) $json['GrossSaleTotal']), 2),
                $name.': the gross series holds money from outside this tenant.');
            $this->assertStringNotContainsString('4242.42', $html,
                $name.': another store\'s order value reached the rendered card.');
            $this->assertStringNotContainsString('424.24', $html,
                $name.': another store\'s coupon discount reached the rendered card.');
        }
    }
}
