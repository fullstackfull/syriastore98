<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\Store;
use App\Models\User;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Shipping\CarrierPerformance;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SECTION 04-D, BULLET 10 — «تقارير أداء لشركات التوصيل من بيانات فعلية».
 * =================================================================================================
 *
 * "Delivery-company performance reports FROM ACTUAL DATA." Recovered with the master plan and
 * never tracked as a row of its own; the four `SHIP-*` decision ids cover four of section 04-D's
 * ten bullets and this is not one of them, so there is no owner decision to wait on and nothing
 * here invents one.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT "FROM ACTUAL DATA" RULES OUT, AND IT IS THE POINT OF THIS CLASS
 * -------------------------------------------------------------------------------------------------
 *
 * The obvious carrier metric is an ON-TIME RATE, and this codebase cannot compute one. Measured:
 * `orders` carries six record dates (`delivery_date`, `confirmed_date`, `picked_date`,
 * `shipped_date`, `return_date`, `cancel_date`) and **no promised or requested delivery date at
 * all** — `App\Support\Orders\DeliveryDataEdit` stamps each of them with `now()` as the merchant
 * moves the order along, so every one of them records when something HAPPENED and none records
 * when it was DUE. An on-time rate would therefore have to invent its own deadline, and a figure
 * built on an invented deadline is exactly what this requirement's own wording forbids.
 *
 * So the reader answers what the rows really say — how many orders each carrier took, how many of
 * them were delivered, cancelled and returned, and how long the ones that moved took to move —
 * and {@see test_the_reader_offers_no_on_time_or_sla_figure} pins the absence, so that a later
 * change cannot quietly add an approximated one.
 *
 * NO MONEY FIGURE EITHER, and that is deliberate rather than an oversight: a per-carrier revenue
 * or shipping-cost column is pricing arithmetic over `orders.delivery_price`, and nothing in this
 * slice is authorised to touch a price. The reader counts orders and days.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TENANCY SHAPE, AND THE DEFECT CLASS IT SITS NEXT TO
 * -------------------------------------------------------------------------------------------------
 *
 * `Order` is NOT in `config/tenancy.php`'s `scoped_models`, so nothing confines it for any
 * principal and every query here names `orders.store_id` itself.
 *
 * The carrier NAME is the interesting half. `orders.delivery_id` is written from the posted
 * `method_id` — a `shipping_methods.id` — at nine sites in `app/`, and a merchant's order can
 * therefore hold an id that names ANOTHER store's shipping method (nothing validates the pair at
 * write time; see the report in this lane's hand-off). Resolving that id without a store predicate
 * would print a competitor's method name on this merchant's report. The reader resolves names with
 * `shipping_methods.store_id` named explicitly, so a foreign id resolves to NO name and the row
 * says the carrier is unknown — which is both the truthful answer and the safe one.
 * {@see test_a_delivery_id_naming_another_stores_shipping_method_is_never_named} is the case that
 * reddens if that predicate is dropped.
 */
final class CarrierPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    protected function setUp(): void
    {
        parent::setUp();

        [, $this->storeA] = $this->merchantWithStore('alpha');
        [, $this->storeB] = $this->merchantWithStore('beta');
    }

    /** @return array{0: User, 1: Store} */
    private function merchantWithStore(string $slug): array
    {
        $merchant = User::forceCreate([
            'name' => 'Merchant ' . $slug,
            'email' => $slug . '@example.test',
            'password' => bcrypt('secret'),
            'type' => 'admin',
            'language' => 'en',
            'created_by' => 1,
            'is_active' => 1,
            'email_verified_at' => now(),
        ]);

        $store = Store::forceCreate([
            'name' => 'Store ' . $slug,
            'email' => 'store-' . $slug . '@example.test',
            'slug' => $slug,
            'theme_id' => 'stylique',
            'created_by' => $merchant->id,
            'is_active' => 1,
            'default_language' => 'en',
        ]);

        return [$merchant->fresh(), $store];
    }

    /**
     * A shipping method of this store, with the zone it needs.
     *
     * `shipping_methods.zone_id` carries a real foreign key to `shipping_zones`, so a fixture
     * passing 0 is refused by the engine ("FOREIGN KEY constraint failed") rather than quietly
     * stored — measured while writing this class. The zone belongs to the same store, which is
     * what the product's own create path does.
     */
    private function carrier(Store $store, string $name): ShippingMethod
    {
        $zone = ShippingZone::forceCreate([
            'zone_name' => $name . ' zone ' . $store->id,
            'shipping_method' => $name,
            'store_id' => $store->id,
        ]);

        return ShippingMethod::forceCreate([
            'method_name' => $name,
            'zone_id' => $zone->id,
            'cost' => '0',
            'calculation_type' => 'fixed',
            'store_id' => $store->id,
        ]);
    }

    /**
     * One order. The dates are passed as strings because `orders.delivery_date` and its five
     * siblings are DATE columns and `order_date` is a DATETIME — the reader has to cope with that
     * mixture and the fixture should not hide it behind Carbon objects.
     */
    private function order(
        Store $store,
        int $carrierId,
        int $status,
        string $orderDate,
        ?string $shippedDate = null,
        ?string $deliveryDate = null
    ): Order {
        return Order::forceCreate([
            'product_order_id' => 'ORD-' . $store->id . '-' . $carrierId . '-' . uniqid(),
            'order_date' => $orderDate,
            'customer_id' => 0,
            'is_guest' => 1,
            'product_json' => '[]',
            'final_price' => 100,
            'payment_type' => 'cod',
            'delivery_id' => $carrierId,
            'delivered_status' => $status,
            'shipped_date' => $shippedDate,
            'delivery_date' => $deliveryDate,
            'store_id' => $store->id,
        ]);
    }

    /** The row for one carrier, or null. */
    private function rowFor(array $rows, int $carrierId): ?array
    {
        foreach ($rows as $row) {
            if ($row['carrier_id'] === $carrierId) {
                return $row;
            }
        }

        return null;
    }

    // ---------------------------------------------------------------------------------------------
    // tenancy
    // ---------------------------------------------------------------------------------------------

    /**
     * ANOTHER STORE'S ORDERS ARE NOT IN THIS STORE'S REPORT.
     *
     * The positive control matters as much as the refusal: both stores use a carrier with the SAME
     * NAME, so a reader that dropped the `orders.store_id` predicate would merge them into one row
     * of two orders and look perfectly plausible.
     */
    #[Test]
    public function test_another_stores_orders_are_never_counted(): void
    {
        $mine = $this->carrier($this->storeA, 'Fast Post');
        $theirs = $this->carrier($this->storeB, 'Fast Post');

        $this->order($this->storeA, $mine->id, 1, '2026-11-02 10:00:00', '2026-11-03', '2026-11-05');
        $this->order($this->storeB, $theirs->id, 1, '2026-11-02 10:00:00', '2026-11-03', '2026-11-05');

        $rows = CarrierPerformance::forStore($this->storeA->id, null);

        $this->assertCount(1, $rows, 'store A has exactly one carrier with any order');
        $this->assertSame($mine->id, $rows[0]['carrier_id']);
        $this->assertSame(1, $rows[0]['orders'], "store B's order must not be in store A's count");

        // Positive control: the same reader DOES see store B's order for store B.
        $theirRows = CarrierPerformance::forStore($this->storeB->id, null);
        $this->assertCount(1, $theirRows);
        $this->assertSame($theirs->id, $theirRows[0]['carrier_id']);
        $this->assertSame(1, $theirRows[0]['orders']);
    }

    /**
     * A `delivery_id` NAMING ANOTHER STORE'S SHIPPING METHOD RESOLVES TO NO NAME.
     *
     * Nothing validates the pair at write time, so this row really can exist. The order itself is
     * this store's and must still be counted — dropping it would under-report the merchant's own
     * volume — but the NAME must not be the other store's.
     */
    #[Test]
    public function test_a_delivery_id_naming_another_stores_shipping_method_is_never_named(): void
    {
        $foreign = $this->carrier($this->storeB, 'Competitor Courier');

        $this->order($this->storeA, $foreign->id, 1, '2026-11-02 10:00:00', '2026-11-03', '2026-11-04');

        $rows = CarrierPerformance::forStore($this->storeA->id, null);

        $this->assertCount(1, $rows);
        $this->assertSame($foreign->id, $rows[0]['carrier_id'], 'the order is still the merchant\'s own');
        $this->assertSame(1, $rows[0]['orders']);
        $this->assertNull($rows[0]['name'], 'another store\'s method name must never be printed here');

        // Positive control: the identical id DOES resolve for the store that owns the method.
        $this->order($this->storeB, $foreign->id, 1, '2026-11-02 10:00:00', '2026-11-03', '2026-11-04');
        $theirs = CarrierPerformance::forStore($this->storeB->id, null);
        $this->assertSame('Competitor Courier', $theirs[0]['name']);
    }

    /**
     * A STORE THAT RESOLVES TO NOTHING GETS NOTHING, NOT EVERYTHING.
     *
     * `OperatorStoreSelection::NO_STORE` is 0 and `orders.store_id` is a positive auto-increment,
     * so the correct answer is an empty report. The premise asserts there ARE orders to miss.
     */
    #[Test]
    public function test_the_no_store_sentinel_selects_nothing(): void
    {
        $mine = $this->carrier($this->storeA, 'Fast Post');
        $this->order($this->storeA, $mine->id, 1, '2026-11-02 10:00:00', '2026-11-03', '2026-11-04');

        $this->assertNotSame([], CarrierPerformance::forStore($this->storeA->id, null), 'premise');
        $this->assertSame([], CarrierPerformance::forStore(0, null));
    }

    // ---------------------------------------------------------------------------------------------
    // what the figures are
    // ---------------------------------------------------------------------------------------------

    /** The four counts are the four statuses `HomeController` defines, and nothing else. */
    #[Test]
    public function test_the_counts_are_the_orders_delivered_cancelled_and_returned(): void
    {
        $carrier = $this->carrier($this->storeA, 'Fast Post');

        $this->order($this->storeA, $carrier->id, 1, '2026-11-01 09:00:00', '2026-11-02', '2026-11-03');
        $this->order($this->storeA, $carrier->id, 1, '2026-11-01 09:00:00', '2026-11-02', '2026-11-04');
        $this->order($this->storeA, $carrier->id, 2, '2026-11-01 09:00:00');
        $this->order($this->storeA, $carrier->id, 3, '2026-11-01 09:00:00', '2026-11-02', '2026-11-03');
        $this->order($this->storeA, $carrier->id, 0, '2026-11-01 09:00:00');

        $row = $this->rowFor(CarrierPerformance::forStore($this->storeA->id, null), $carrier->id);

        $this->assertNotNull($row);
        $this->assertSame(5, $row['orders']);
        $this->assertSame(2, $row['delivered']);
        $this->assertSame(1, $row['cancelled']);
        $this->assertSame(1, $row['returned']);
        $this->assertSame(40.0, $row['delivered_share'], '2 of 5');
    }

    /**
     * AN ORDER WITH NO CARRIER IS ITS OWN ROW AND IS NOT SILENTLY DROPPED.
     *
     * `orders.delivery_id` defaults to 0 and every writer in `app/` spells it
     * `$requests_data['method_id'] ?? 0`, so an order placed without a shipping method really
     * carries 0. Dropping those rows would make the per-carrier counts fail to sum to the store's
     * own order count, which is the defect the sibling status report's docblock records paying for.
     */
    #[Test]
    public function test_orders_with_no_carrier_are_their_own_row(): void
    {
        $carrier = $this->carrier($this->storeA, 'Fast Post');

        $this->order($this->storeA, $carrier->id, 1, '2026-11-01 09:00:00', '2026-11-02', '2026-11-03');
        $this->order($this->storeA, CarrierPerformance::NO_CARRIER, 1, '2026-11-01 09:00:00', '2026-11-02', '2026-11-03');

        $rows = CarrierPerformance::forStore($this->storeA->id, null);

        $this->assertCount(2, $rows);

        $none = $this->rowFor($rows, CarrierPerformance::NO_CARRIER);
        $this->assertNotNull($none, 'the no-carrier bucket exists');
        $this->assertSame(1, $none['orders']);
        $this->assertNull($none['name']);

        $this->assertSame(2, CarrierPerformance::totals($rows)['orders'], 'the rows sum to the store\'s orders');
    }

    /**
     * THE DURATIONS ARE DAYS, MEASURED IN PHP AND NOT IN SQL.
     *
     * `DATEDIFF` and `TIMESTAMPDIFF` do not exist on SQLite, so a reader that computed these in
     * the engine would answer HTTP 500 in the Feature suite and be testable only against a real
     * MariaDB — which is how `ReportController` came to hold 3,660 lines with an 18-site date
     * boundary bug behind 9,112 green tests (`CLAUDE.md` §1). The arithmetic is deliberately in
     * PHP so that this very test can hold it.
     */
    #[Test]
    public function test_the_durations_are_whole_days_from_the_order_date(): void
    {
        $carrier = $this->carrier($this->storeA, 'Fast Post');

        /* order -> shipped: 1 day and 3 days; order -> delivered: 4 days and 6 days. */
        $this->order($this->storeA, $carrier->id, 1, '2026-11-01 09:00:00', '2026-11-02', '2026-11-05');
        $this->order($this->storeA, $carrier->id, 1, '2026-11-01 23:00:00', '2026-11-04', '2026-11-07');

        $row = $this->rowFor(CarrierPerformance::forStore($this->storeA->id, null), $carrier->id);

        $this->assertSame(2, $row['ship_sample']);
        $this->assertSame(2.0, $row['avg_days_to_ship']);
        $this->assertSame(2, $row['delivery_sample']);
        $this->assertSame(5.0, $row['avg_days_to_deliver']);
        $this->assertSame(0, $row['unusable_dates']);
    }

    /**
     * A MISSING OR BACKWARDS DATE IS COUNTED AND EXCLUDED, NEVER AVERAGED IN.
     *
     * Both really occur. A cancelled order has no `shipped_date` at all, and `DeliveryDataEdit`
     * stamps `now()` whichever order the merchant clicks the buttons in, so an order whose
     * `order_date` was backdated by an import can carry a `shipped_date` BEFORE it. A negative
     * duration in the mean would silently drag a carrier's average down, and a mean over a sample
     * the screen does not state is a figure a merchant cannot check.
     */
    #[Test]
    public function test_a_missing_or_backwards_date_is_excluded_and_counted(): void
    {
        $carrier = $this->carrier($this->storeA, 'Fast Post');

        $this->order($this->storeA, $carrier->id, 1, '2026-11-10 09:00:00', '2026-11-12', '2026-11-14');
        $this->order($this->storeA, $carrier->id, 2, '2026-11-10 09:00:00');                               // no dates
        $this->order($this->storeA, $carrier->id, 1, '2026-11-10 09:00:00', '2026-11-08', '2026-11-14');   // shipped BEFORE ordered

        $row = $this->rowFor(CarrierPerformance::forStore($this->storeA->id, null), $carrier->id);

        $this->assertSame(3, $row['orders']);
        $this->assertSame(1, $row['ship_sample'], 'only the one usable pair');
        $this->assertSame(2.0, $row['avg_days_to_ship']);
        $this->assertSame(2, $row['delivery_sample'], 'both delivered orders have a forward delivery date');
        $this->assertSame(4.0, $row['avg_days_to_deliver']);
        $this->assertSame(1, $row['unusable_dates'], 'the backwards shipped_date is reported, not hidden');
    }

    /** With no usable pair at all the average is null — never 0, which reads as "same day". */
    #[Test]
    public function test_an_average_over_no_sample_is_null_and_not_zero(): void
    {
        $carrier = $this->carrier($this->storeA, 'Fast Post');
        $this->order($this->storeA, $carrier->id, 0, '2026-11-10 09:00:00');

        $row = $this->rowFor(CarrierPerformance::forStore($this->storeA->id, null), $carrier->id);

        $this->assertSame(1, $row['orders']);
        $this->assertSame(0, $row['ship_sample']);
        $this->assertNull($row['avg_days_to_ship']);
        $this->assertNull($row['avg_days_to_deliver']);
        $this->assertNull($row['delivered_share'], 'no delivered order and no share to state');
    }

    // ---------------------------------------------------------------------------------------------
    // the window
    // ---------------------------------------------------------------------------------------------

    /**
     * THE PERIOD JOINS THE STORE PREDICATE, IT DOES NOT REPLACE IT, and it filters on the order's
     * own date rather than on any of the six record dates — "how did my carriers do in November"
     * is a question about the orders placed in November.
     */
    #[Test]
    public function test_the_period_narrows_the_orders_and_keeps_the_store_predicate(): void
    {
        $carrier = $this->carrier($this->storeA, 'Fast Post');
        $foreign = $this->carrier($this->storeB, 'Fast Post');

        $this->order($this->storeA, $carrier->id, 1, '2026-11-15 09:00:00', '2026-11-16', '2026-11-18');
        $this->order($this->storeA, $carrier->id, 1, '2026-10-15 09:00:00', '2026-10-16', '2026-10-18');
        $this->order($this->storeB, $foreign->id, 1, '2026-11-15 09:00:00', '2026-11-16', '2026-11-18');

        /* `custom()` is private, so the window comes through the public door the screen uses.
           `$now` is passed explicitly: the clamp in `AnalyticsPeriod::custom()` refuses a bound
           after today, and a fixture dated in a fixed month would otherwise start failing on a
           real calendar -- the date-dependent-harness trap `CLAUDE.md` §3 records costing a
           money-path run four red checks against correct behaviour. */
        $november = AnalyticsPeriod::fromRequest([
            AnalyticsPeriod::KEY_PERIOD => 'custom',
            AnalyticsPeriod::KEY_FROM => '2026-11-01',
            AnalyticsPeriod::KEY_TO => '2026-11-30',
        ], CarbonImmutable::parse('2026-11-30 12:00:00'));

        $this->assertSame(
            2,
            $this->rowFor(CarrierPerformance::forStore($this->storeA->id, null), $carrier->id)['orders'],
            'premise: all time sees both of this store\'s orders'
        );

        $row = $this->rowFor(CarrierPerformance::forStore($this->storeA->id, $november), $carrier->id);

        $this->assertSame(1, $row['orders'], 'October is outside the window');

        /* And the window did not loosen the store predicate: store B's November order, which the
           window DOES admit, is still only in store B's report. */
        $this->assertSame(
            1,
            $this->rowFor(CarrierPerformance::forStore($this->storeB->id, $november), $foreign->id)['orders'],
            'premise: store B has a November order for the window to admit'
        );
        $this->assertSame(1, CarrierPerformance::totals(CarrierPerformance::forStore($this->storeA->id, $november))['orders']);
    }

    // ---------------------------------------------------------------------------------------------
    // ordering, totals and the absence that is the requirement
    // ---------------------------------------------------------------------------------------------

    /** Busiest first, then by id, so the screen is stable between two reads of the same data. */
    #[Test]
    public function test_the_rows_are_ordered_by_volume_then_by_id(): void
    {
        $quiet = $this->carrier($this->storeA, 'Quiet Courier');
        $busy = $this->carrier($this->storeA, 'Busy Courier');

        $this->order($this->storeA, $quiet->id, 1, '2026-11-01 09:00:00', '2026-11-02', '2026-11-03');
        $this->order($this->storeA, $busy->id, 1, '2026-11-01 09:00:00', '2026-11-02', '2026-11-03');
        $this->order($this->storeA, $busy->id, 1, '2026-11-01 09:00:00', '2026-11-02', '2026-11-03');

        $rows = CarrierPerformance::forStore($this->storeA->id, null);

        $this->assertSame([$busy->id, $quiet->id], array_column($rows, 'carrier_id'));
    }

    /** The totals are the sum of the rows the screen prints, computed once rather than in Blade. */
    #[Test]
    public function test_the_totals_sum_the_rows_the_screen_shows(): void
    {
        $one = $this->carrier($this->storeA, 'One');
        $two = $this->carrier($this->storeA, 'Two');

        $this->order($this->storeA, $one->id, 1, '2026-11-01 09:00:00', '2026-11-02', '2026-11-03');
        $this->order($this->storeA, $one->id, 2, '2026-11-01 09:00:00');
        $this->order($this->storeA, $two->id, 3, '2026-11-01 09:00:00', '2026-11-02', '2026-11-03');

        $totals = CarrierPerformance::totals(CarrierPerformance::forStore($this->storeA->id, null));

        $this->assertSame(3, $totals['orders']);
        $this->assertSame(1, $totals['delivered']);
        $this->assertSame(1, $totals['cancelled']);
        $this->assertSame(1, $totals['returned']);
        $this->assertSame(2, $totals['carriers']);
    }

    /**
     * THE ABSENCE IS PART OF THE DELIVERABLE: no on-time rate, no SLA, no promised date.
     *
     * Asserted two ways, because either alone is weak. The KEY SET says the reader offers no such
     * figure, and the SCHEMA says why it cannot — if a promised-date column is ever added, the
     * second half fails and whoever added it reads this docblock.
     */
    #[Test]
    public function test_the_reader_offers_no_on_time_or_sla_figure(): void
    {
        $carrier = $this->carrier($this->storeA, 'Fast Post');
        $this->order($this->storeA, $carrier->id, 1, '2026-11-01 09:00:00', '2026-11-02', '2026-11-03');

        $keys = array_keys(CarrierPerformance::forStore($this->storeA->id, null)[0]);

        foreach ($keys as $key) {
            $this->assertDoesNotMatchRegularExpression(
                '/on_time|ontime|sla|promis|due|late/i',
                $key,
                'the reader must not offer a punctuality figure: this schema records when things '
                . 'happened and never when they were due'
            );
        }

        foreach (['promised_date', 'promised_delivery_date', 'due_date', 'expected_delivery_date', 'sla_days'] as $column) {
            $this->assertFalse(
                \Illuminate\Support\Facades\Schema::hasColumn('orders', $column),
                "`orders.{$column}` exists now, so a real on-time rate has become possible and "
                . 'this requirement should be revisited rather than left at counts and durations'
            );
        }
    }
}
