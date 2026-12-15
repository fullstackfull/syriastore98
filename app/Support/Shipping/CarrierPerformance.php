<?php

namespace App\Support\Shipping;

use App\Http\Controllers\HomeController;
use App\Models\Order;
use App\Models\ShippingMethod;
use App\Support\Analytics\AnalyticsPeriod;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

/**
 * SECTION 04-D, BULLET 10 — «تقارير أداء لشركات التوصيل من بيانات فعلية».
 * =================================================================================================
 *
 * "Delivery-company performance reports FROM ACTUAL DATA", recovered with the master plan
 * (`MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md` §04-D, the tenth of ten bullets under the
 * `SHIP-001`…`SHIP-004` / `COD-001`…`COD-004` decision families). The four `SHIP-*` ids carry
 * family-level content only and none of them is this bullet, so there is no owner decision
 * outstanding on it and this class invents none.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS DELIBERATELY DOES NOT COMPUTE
 * -------------------------------------------------------------------------------------------------
 *
 * **THERE IS NO ON-TIME RATE AND THERE CANNOT BE ONE.** Measured against the schema rather than
 * assumed: `orders` carries six record dates — `delivery_date`, `confirmed_date`, `picked_date`,
 * `shipped_date`, `return_date`, `cancel_date` — and **no promised, requested or expected delivery
 * date of any kind**. `App\Support\Orders\DeliveryDataEdit` stamps every one of them with `now()`
 * as the merchant advances the order, so each records when something HAPPENED; nothing in the
 * database records when it was DUE. A punctuality figure would therefore have to invent its own
 * deadline, and "from actual data" is the clause that forbids exactly that. The screen says so in
 * words, and `CarrierPerformanceTest::test_the_reader_offers_no_on_time_or_sla_figure` fails if
 * either a punctuality key appears here or a promised-date column appears on `orders` — the second
 * half so that whoever adds such a column is sent to this paragraph.
 *
 * **AND NO MONEY FIGURE.** A per-carrier revenue or shipping-cost column would be arithmetic over
 * `orders.delivery_price` and `final_price`, which is pricing work this slice is not authorised to
 * do. This reader counts orders and days and nothing else.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY — TWO PREDICATES, FOR TWO DIFFERENT REASONS
 * -------------------------------------------------------------------------------------------------
 *
 * 1. `orders.store_id` is named explicitly on the only query that reads orders. `Order` is NOT in
 *    `config/tenancy.php`'s `scoped_models`, so `StoreScope` adds nothing for any principal and
 *    there is no fallback confinement to inherit. The store id comes from
 *    `OperatorStoreSelection::reportStoreId()` in the handler — the authenticated principal — and
 *    never from request input.
 *
 * 2. `shipping_methods.store_id` is named explicitly when a carrier NAME is resolved, and that one
 *    is less obvious. `orders.delivery_id` is written from the posted `method_id` at nine sites in
 *    `app/` (`$order->delivery_id = $requests_data['method_id'] ?? 0`) and **nothing validates that
 *    the method belongs to the store taking the order**. So a merchant's own order really can hold
 *    an id that names another store's shipping method, and resolving it without the predicate would
 *    print a competitor's method name on this merchant's report. With the predicate the id resolves
 *    to NO name and the row reads "unknown", which is the truthful answer as well as the safe one.
 *
 *    `Order::getReturnDateAttribute()` reads the same id out of a DIFFERENT table
 *    (`Shipping::find($this->delivery_id)` — `shippings`, not `shipping_methods`) with no store
 *    predicate at all. That is a pre-existing defect on a shopper-visible path, reported rather
 *    than changed here: it is not this requirement's row and it alters what a shopper is told.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE ARITHMETIC IS IN PHP
 * -------------------------------------------------------------------------------------------------
 *
 * `DATEDIFF` and `TIMESTAMPDIFF` do not exist on SQLite. A reader that asked the engine for the
 * day counts would answer HTTP 500 in the Feature suite and be measurable only against a real
 * MariaDB — which is precisely how `ReportController` came to hold an 18-site date-boundary bug
 * behind 9,112 green tests (`CLAUDE.md` §1). The durations are computed here, in PHP, so the
 * ordinary suite can hold them; `ChartReportsSuiteReachabilityTest` records the same conversion
 * going the same way for the chart handlers.
 *
 * The day count is taken between CALENDAR DAYS (`startOfDay()` on both sides) because
 * `shipped_date` and `delivery_date` are DATE columns while `order_date` is a DATETIME: an order
 * placed at 23:00 and shipped the day after next is two days later on the calendar and 1.04 days
 * later on the clock, and the calendar is the one the merchant means.
 */
final class CarrierPerformance
{
    /**
     * `orders.delivery_id` when no shipping method was chosen.
     *
     * Every writer in `app/` spells it `$requests_data['method_id'] ?? 0` and the column's own
     * default is 0, so this bucket holds real orders. It is a ROW of the report and never dropped:
     * if it were, the per-carrier counts would not sum to the store's order count and nothing on
     * the screen would reveal the gap.
     */
    public const NO_CARRIER = 0;

    /**
     * One row per carrier the store's orders name, busiest first.
     *
     * @param  int  $storeId  from the authenticated principal. `OperatorStoreSelection::NO_STORE`
     *                        (0) matches no row, so an operator who has chosen no store gets an
     *                        empty report rather than store 1's.
     * @param  ?AnalyticsPeriod  $period  null means ALL TIME, which is what the sibling report
     *                                    screens answer when nobody has asked for a window.
     * @return list<array{carrier_id:int,name:?string,orders:int,delivered:int,cancelled:int,returned:int,delivered_share:?float,ship_sample:int,avg_days_to_ship:?float,delivery_sample:int,avg_days_to_deliver:?float,unusable_dates:int}>
     */
    public static function forStore(int $storeId, ?AnalyticsPeriod $period): array
    {
        if ($storeId <= 0) {
            return [];
        }

        /*
         * `toBase()`, AND THAT IS NOT A MICRO-OPTIMISATION. `Order::getDeliveryDateAttribute()`
         * returns NULL unless `delivered_status == '1'`, so a model read of `delivery_date` is
         * masked by an accessor — a reader built on models would silently measure a different
         * population than the one it selected. The base builder hands over the stored columns.
         *
         * The window JOINS the store predicate rather than replacing it, and it filters on
         * `order_date`: "how did my carriers do in November" is a question about the orders placed
         * in November. `AnalyticsPeriod::to()` is an END OF DAY, so an inclusive `whereBetween` is
         * the whole window and not a day short of it.
         */
        $rows = Order::query()
            ->where('orders.store_id', $storeId)
            ->when(
                $period !== null,
                fn ($query) => $query->whereBetween('orders.order_date', [$period->from(), $period->to()])
            )
            ->toBase()
            ->get(['delivery_id', 'delivered_status', 'order_date', 'shipped_date', 'delivery_date']);

        $buckets = [];

        foreach ($rows as $row) {
            $carrierId = (int) $row->delivery_id;

            $buckets[$carrierId] ??= [
                'carrier_id' => $carrierId,
                'orders' => 0,
                'delivered' => 0,
                'cancelled' => 0,
                'returned' => 0,
                'ship_days' => [],
                'delivery_days' => [],
                'unusable_dates' => 0,
            ];

            $bucket = &$buckets[$carrierId];
            $bucket['orders']++;

            $status = (int) $row->delivered_status;

            if ($status === HomeController::ORDER_STATUS_DELIVERED) {
                $bucket['delivered']++;
            } elseif ($status === HomeController::ORDER_STATUS_CANCEL) {
                $bucket['cancelled']++;
            } elseif ($status === HomeController::ORDER_STATUS_RETURN) {
                $bucket['returned']++;
            }

            $unusable = false;

            foreach ([['shipped_date', 'ship_days'], ['delivery_date', 'delivery_days']] as [$column, $into]) {
                $days = self::wholeDays($row->order_date, $row->{$column});

                if ($days === null) {
                    continue;
                }

                /*
                 * A PRESENT BUT BACKWARDS DATE IS REPORTED, NOT AVERAGED AND NOT HIDDEN.
                 *
                 * It really occurs: `DeliveryDataEdit` stamps `now()` in whichever order the
                 * merchant presses the buttons, so an imported or backdated order can carry a
                 * `shipped_date` earlier than its own `order_date`. Letting it into the mean would
                 * drag a carrier's average down by an amount no one could see; dropping it in
                 * silence would make the sample disagree with the order count for no stated
                 * reason. It is excluded from the average and counted on the row.
                 *
                 * A MISSING date is a different fact — a cancelled order has no `shipped_date` at
                 * all — and is not counted here, because there is nothing wrong with it.
                 */
                if ($days < 0) {
                    $unusable = true;

                    continue;
                }

                $bucket[$into][] = $days;
            }

            if ($unusable) {
                $bucket['unusable_dates']++;
            }

            unset($bucket);
        }

        if ($buckets === []) {
            return [];
        }

        $names = self::namesFor($storeId, array_keys($buckets));

        $out = [];

        foreach ($buckets as $carrierId => $bucket) {
            $out[] = [
                'carrier_id' => $carrierId,
                'name' => $names[$carrierId] ?? null,
                'orders' => $bucket['orders'],
                'delivered' => $bucket['delivered'],
                'cancelled' => $bucket['cancelled'],
                'returned' => $bucket['returned'],
                /* Null and not 0.0 when nothing was delivered: "0 %" is a claim about a carrier
                   that has delivered nothing YET, and the counts beside it already say so. */
                'delivered_share' => $bucket['delivered'] === 0
                    ? null
                    : round(100 * $bucket['delivered'] / $bucket['orders'], 1),
                'ship_sample' => count($bucket['ship_days']),
                'avg_days_to_ship' => self::mean($bucket['ship_days']),
                'delivery_sample' => count($bucket['delivery_days']),
                'avg_days_to_deliver' => self::mean($bucket['delivery_days']),
                'unusable_dates' => $bucket['unusable_dates'],
            ];
        }

        /*
         * BUSIEST FIRST, THEN BY ID. A deterministic order is what makes two reads of the same data
         * the same screen; without the tie-break the order of two equally busy carriers would
         * follow whichever order the rows happened to arrive in.
         */
        usort($out, static function (array $a, array $b): int {
            return $b['orders'] <=> $a['orders'] ?: $a['carrier_id'] <=> $b['carrier_id'];
        });

        return $out;
    }

    /**
     * The totals of the rows the screen prints.
     *
     * Computed here rather than in Blade so that the sum a merchant checks against their order
     * count is a thing a test can hold.
     *
     * @param  list<array<string,mixed>>  $rows  the output of {@see forStore()}
     * @return array{orders:int,delivered:int,cancelled:int,returned:int,carriers:int}
     */
    public static function totals(array $rows): array
    {
        $totals = ['orders' => 0, 'delivered' => 0, 'cancelled' => 0, 'returned' => 0, 'carriers' => 0];

        foreach ($rows as $row) {
            $totals['orders'] += (int) $row['orders'];
            $totals['delivered'] += (int) $row['delivered'];
            $totals['cancelled'] += (int) $row['cancelled'];
            $totals['returned'] += (int) $row['returned'];
            $totals['carriers']++;
        }

        return $totals;
    }

    /**
     * THE NAME A CARRIER ROW IS GIVEN — THREE DIFFERENT FACTS, AND ONE PLACE THAT SAYS WHICH.
     *
     * `delivery_performance.blade.php` decided this inline, in a three-arm `@if` carrying the
     * reasoning below. `ANA-003`(c)'s server-side export is a SECOND reader, and a file that
     * resolved a carrier differently from the screen would be a file about different carriers --
     * the worst of the drift classes this report's own docblocks keep recording, because the rows
     * would still reconcile on every count column while naming the wrong carrier.
     *
     * The three facts, unchanged from the view:
     *
     *   * A NAMED METHOD of this store. `namesFor()` resolved it against `shipping_methods.store_id`.
     *   * NO METHOD AT ALL. `delivery_id` is 0 and every writer spells it `?? 0`, so this is a real
     *     and common row rather than a data fault, and it is named as such.
     *   * AN ID THAT NAMES NO METHOD OF THIS STORE. It really happens: nothing validates the pair
     *     when the order is written. It is never resolved to a name, because the only row it could
     *     name belongs to ANOTHER MERCHANT -- which is the tenancy reason, not a cosmetic one, and
     *     is why the id is shown bare instead.
     *
     * `__()` HAS ALREADY RUN when this returns, in the request's own locale, exactly as in the
     * view -- so an Arabic session exports Arabic, and the file and the page cannot differ by a
     * translation.
     *
     * @param  array{carrier_id: int, name: ?string}  $row
     */
    public static function displayName(array $row): string
    {
        if (($row['name'] ?? null) !== null) {
            return (string) $row['name'];
        }

        if ((int) ($row['carrier_id'] ?? self::NO_CARRIER) === self::NO_CARRIER) {
            return __('No carrier recorded');
        }

        return __('Unknown carrier (:id)', ['id' => $row['carrier_id']]);
    }

    /**
     * This store's own method names, keyed by id.
     *
     * `shipping_methods.store_id` is named explicitly — see the class docblock for why an order's
     * `delivery_id` cannot be trusted to belong to the store that took the order. An id outside
     * this map resolves to no name, which is what the screen then says.
     *
     * @param  list<int>  $ids
     * @return array<int,string>
     */
    private static function namesFor(int $storeId, array $ids): array
    {
        $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > self::NO_CARRIER));

        if ($ids === []) {
            return [];
        }

        $names = [];

        foreach (
            ShippingMethod::query()
                ->where('shipping_methods.store_id', $storeId)
                ->whereIn('shipping_methods.id', $ids)
                ->get(['id', 'method_name']) as $method
        ) {
            $names[(int) $method->id] = (string) $method->method_name;
        }

        return $names;
    }

    /**
     * Whole calendar days from `$from` to `$to`, or null when either is absent or unparseable.
     *
     * SIGNED on purpose: the caller distinguishes "missing" (null) from "ran backwards"
     * (negative), and those are different facts about the data.
     */
    private static function wholeDays(mixed $from, mixed $to): ?int
    {
        if ($from === null || $to === null || $from === '' || $to === '') {
            return null;
        }

        /*
         * A ZERO DATE IS NOT A DATE. MySQL's `0000-00-00` reaches PHP as a string Carbon will
         * happily parse into year zero, and the resulting day count is six figures wide. The
         * database really holds such values on legacy rows.
         */
        if (is_string($from) && str_starts_with($from, '0000-00-00')) {
            return null;
        }

        if (is_string($to) && str_starts_with($to, '0000-00-00')) {
            return null;
        }

        try {
            $start = CarbonImmutable::parse($from)->startOfDay();
            $end = CarbonImmutable::parse($to)->startOfDay();
        } catch (InvalidFormatException) {
            return null;
        }

        return (int) $start->diffInDays($end, false);
    }

    /**
     * The mean, to one decimal, or null over an empty sample.
     *
     * Null rather than 0: a 0 in a "days to deliver" column reads as "same day", which is the
     * opposite of "we have nothing to go on".
     *
     * @param  list<int>  $days
     */
    private static function mean(array $days): ?float
    {
        if ($days === []) {
            return null;
        }

        return round(array_sum($days) / count($days), 1);
    }
}
