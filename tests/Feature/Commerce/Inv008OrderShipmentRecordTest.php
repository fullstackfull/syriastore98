<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Services\OrderExchange;
use App\Services\OrderFulfilment;
use App\Services\OrderShipments;
use App\Support\Orders\FulfilmentStage;
use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Orders\ShipmentState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `INV-008` — THE RECORDED SHIPMENT: ITS ARITHMETIC, ITS FOUR REFUSALS, AND THE PROPERTY THAT
 * MAKES THE ORDER-LEVEL STATUS UNABLE TO DISAGREE WITH IT.
 *
 * {@see OrderShipments} is the only writer of `order_shipments` and `order_shipment_lines`. These
 * cases pin the properties the owner's ruling of 2026-12-05 names:
 *
 *   1. **Shipment quantities may not exceed legitimate remaining quantities** — and "legitimate"
 *      accounts for cancelled, returned and exchanged units, which is why there are FOUR refusal
 *      cases and not one.
 *   2. **Inventory integrity** — a shipment moves no stock. The units left when the sale was
 *      committed; moving them again is `OrderExchange`'s *"NO DOUBLE INVENTORY MOVEMENT"* and would
 *      bypass `J40`'s inspection gate on the way back.
 *   3. **`orders` is never written**, so every shipped client sees exactly what it would have seen
 *      had this feature never shipped. Asserted on the RAW table because `Order` is `Cachable` and
 *      CLAUDE.md records three measured false readings from a stale cached row.
 *   4. **`ORD-008`'s picked/packed dimension is untouched** and stays a separate additive axis.
 *   5. **The derived order-level status cannot be made to disagree with the rows**, proved the only
 *      way a derived value can be: by writing the rows behind the service's back.
 */
class Inv008OrderShipmentRecordTest extends TestCase
{
    use RefreshDatabase;

    private const STORE_A = 31;
    private const STORE_B = 42;
    private const ACTOR = 9;

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();

        parent::tearDown();
    }

    /* ───────────────────────────────────────────────────────────────────────────── PREMISE */

    public function test_the_migrations_created_both_tables_and_their_columns(): void
    {
        /*
         * THE PREMISE, and it is not ceremony: `available()` answers false where the tables are
         * absent and every method then returns its empty answer, so EVERY absence assertion below
         * would hold vacuously against no tables at all. CLAUDE.md names that as one of the four
         * measured ways a test passes for the wrong reason.
         */
        $this->assertTrue(Schema::hasTable(OrderShipments::TABLE));
        $this->assertTrue(Schema::hasTable(OrderShipments::LINES));
        $this->assertTrue(OrderShipments::available());

        foreach ([
            'store_id', 'order_id', 'reference', 'carrier', 'tracking_number',
            'state', 'warehouse_id', 'dispatched_at', 'delivered_at', 'cancelled_at',
            'recorded_by', 'notes',
        ] as $column) {
            $this->assertTrue(
                Schema::hasColumn(OrderShipments::TABLE, $column),
                OrderShipments::TABLE . ' has no ' . $column . ' column'
            );
        }

        foreach (['shipment_id', 'store_id', 'order_id', 'line_key', 'product_id', 'variant_id', 'quantity'] as $column) {
            $this->assertTrue(
                Schema::hasColumn(OrderShipments::LINES, $column),
                OrderShipments::LINES . ' has no ' . $column . ' column'
            );
        }
    }

    /* ──────────────────────────────────────────────────────── THE PARTIAL SHIPMENT ITSELF */

    public function test_an_order_with_no_shipment_is_unshipped_and_every_unit_remains(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $remaining = $this->service()->remainingFor(self::STORE_A, $order->id);

        $this->assertSame(ShipmentState::ORDER_UNSHIPPED, $remaining['fulfilment']);
        $this->assertSame(5, $remaining['shippable']);
        $this->assertSame(0, $remaining['shipped']);
        $this->assertSame(5, $remaining['remaining']);
        $this->assertSame(3, $remaining['lines']['0']['remaining']);
        $this->assertSame(2, $remaining['lines']['1']['remaining']);
    }

    public function test_a_shipment_covering_part_of_one_line_leaves_the_order_partially_shipped(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $outcome = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-1',
            'carrier' => 'Syria Post',
            'lines' => ['0' => 2],
        ], self::ACTOR);

        $this->assertSame(OrderShipments::RECORDED, $outcome['outcome'], json_encode($outcome));
        $this->assertGreaterThan(0, $outcome['shipment_id']);

        $remaining = $this->service()->remainingFor(self::STORE_A, $order->id);

        $this->assertSame(ShipmentState::ORDER_PARTIALLY_SHIPPED, $remaining['fulfilment']);
        $this->assertSame(2, $remaining['shipped']);
        $this->assertSame(3, $remaining['remaining']);
        $this->assertSame(1, $remaining['lines']['0']['remaining'], 'one unit of the three-unit line is still here');
        $this->assertSame(2, $remaining['lines']['1']['remaining'], 'the other line is untouched');

        // A SECOND shipment finishes the order, which is the whole point of the slice.
        $this->assertSame(OrderShipments::RECORDED, $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-2',
            'lines' => ['0' => 1, '1' => 2],
        ], self::ACTOR)['outcome']);

        $remaining = $this->service()->remainingFor(self::STORE_A, $order->id);

        $this->assertSame(ShipmentState::ORDER_FULLY_SHIPPED, $remaining['fulfilment']);
        $this->assertSame(0, $remaining['remaining']);
        $this->assertCount(2, $this->service()->forOrder(self::STORE_A, $order->id));
    }

    public function test_cancelling_a_shipment_gives_its_units_back_and_a_dispatch_does_not(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $id = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-3',
            'lines' => ['0' => 3],
        ], self::ACTOR)['shipment_id'];

        $this->assertSame(2, $this->service()->remainingFor(self::STORE_A, $order->id)['remaining']);

        // Dispatching holds the units: the parcel is with the courier, not back on the shelf.
        $this->assertSame(
            OrderShipments::MOVED,
            $this->service()->transition(self::STORE_A, $id, ShipmentState::DISPATCHED, self::ACTOR)['outcome']
        );
        $this->assertSame(2, $this->service()->remainingFor(self::STORE_A, $order->id)['remaining']);

        // Cancelling releases them.
        $this->assertSame(
            OrderShipments::MOVED,
            $this->service()->transition(self::STORE_A, $id, ShipmentState::CANCELLED, self::ACTOR)['outcome']
        );

        $remaining = $this->service()->remainingFor(self::STORE_A, $order->id);
        $this->assertSame(5, $remaining['remaining']);
        $this->assertSame(ShipmentState::ORDER_UNSHIPPED, $remaining['fulfilment']);
    }

    /* ───────────────────────────────────── THE FOUR OVER-SHIP REFUSALS THE RULING NAMES */

    public function test_over_shipping_beyond_the_ordered_quantity_is_refused(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $outcome = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-OVER-1',
            'lines' => ['0' => 4],
        ], self::ACTOR);

        $this->assertSame(OrderShipments::REFUSED_EXCEEDS_REMAINING, $outcome['outcome']);
        $this->assertSame(3, $outcome['lines']['0']['remaining'] ?? null);

        $this->assertSame(
            0,
            DB::table(OrderShipments::TABLE)->where('order_id', $order->id)->count(),
            'NOTHING is written: a refusal is whole, so a four-line request with one bad line '
            . 'records none of them'
        );
        $this->assertSame(0, DB::table(OrderShipments::LINES)->where('order_id', $order->id)->count());
    }

    public function test_over_shipping_on_a_cancelled_order_is_refused(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CANCELLED);

        $outcome = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-OVER-2',
            'lines' => ['0' => 1],
        ], self::ACTOR);

        $this->assertSame(OrderShipments::REFUSED_ORDER_CLOSED, $outcome['outcome']);
        $this->assertSame(0, DB::table(OrderShipments::TABLE)->where('order_id', $order->id)->count());

        // AND THE REMAINING FIGURE AGREES WITH THE REFUSAL rather than being a second opinion: a
        // cancelled order has nothing to ship, which is why the refusal is possible at all.
        $remaining = $this->service()->remainingFor(self::STORE_A, $order->id);
        $this->assertSame(0, $remaining['shippable']);
        $this->assertSame(ShipmentState::ORDER_NOTHING_TO_SHIP, $remaining['fulfilment']);
    }

    public function test_over_shipping_beyond_what_a_return_left_is_refused(): void
    {
        /*
         * A PARTIAL RETURN, in the shape the shipped return doors really write: `refunded_qty`
         * banks the units a refund request took off the line and `qty` keeps the rest
         * (`Order::creditableReturnQty()`'s own docblock describes that shape). Two of the three
         * units came back, so one may be shipped and two may not.
         */
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED, [
            ['product_id' => 101, 'variant_id' => 0, 'qty' => 1, 'refunded_qty' => 2, 'name' => 'Line A'],
            ['product_id' => 202, 'variant_id' => 0, 'qty' => 2, 'name' => 'Line B'],
        ]);

        $remaining = $this->service()->remainingFor(self::STORE_A, $order->id);
        $this->assertSame(3, $remaining['lines']['0']['ordered'], 'three were ordered');
        $this->assertSame(1, $remaining['lines']['0']['shippable'], 'two of them came back');

        $outcome = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-OVER-3',
            'lines' => ['0' => 2],
        ], self::ACTOR);

        $this->assertSame(OrderShipments::REFUSED_EXCEEDS_REMAINING, $outcome['outcome']);
        $this->assertSame(1, $outcome['lines']['0']['remaining']);

        // One unit IS shippable, so the refusal is about the quantity and not about the line.
        $this->assertSame(OrderShipments::RECORDED, $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-OVER-3b',
            'lines' => ['0' => 1],
        ], self::ACTOR)['outcome']);

        /*
         * AND A WHOLLY RETURNED LINE (`return = 1`) HAS NOTHING SHIPPABLE AT ALL. The two shapes
         * are different: this one keeps `qty` and flags it, the one above moves units into
         * `refunded_qty`, and `OrderExchange::returnedUnitsOnLine()` reads both.
         */
        $flagged = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED, [
            ['product_id' => 101, 'variant_id' => 0, 'qty' => 4, 'return' => 1, 'name' => 'Line A'],
        ]);

        $this->assertSame(0, $this->service()->remainingFor(self::STORE_A, $flagged->id)['shippable']);
        $this->assertSame(
            OrderShipments::REFUSED_EXCEEDS_REMAINING,
            $this->service()->record(self::STORE_A, $flagged->id, [
                'reference' => 'SHP-OVER-3c',
                'lines' => ['0' => 1],
            ], self::ACTOR)['outcome']
        );
    }

    public function test_over_shipping_beyond_what_an_exchange_left_is_refused(): void
    {
        /*
         * AN EXCHANGE AGAINST A PARTIALLY RETURNED LINE. `OrderExchange::record()` bounds `units`
         * by what the line records as returned, so exchanged units are a SUBSET of returned units
         * and are never additional — which is why the withdrawal is `max(returned, exchanged)` and
         * not a sum. Here the exchange claims MORE than the return banked, the shape only a
         * hand-written row or a future door can produce, and the larger figure must win.
         */
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED, [
            ['product_id' => 101, 'variant_id' => 0, 'qty' => 4, 'refunded_qty' => 1, 'name' => 'Line A'],
        ]);

        $this->assertSame(4, $this->service()->remainingFor(self::STORE_A, $order->id)['shippable']);

        $this->recordExchange(self::STORE_A, $order->id, 101, 0, 3);

        $remaining = $this->service()->remainingFor(self::STORE_A, $order->id);
        $this->assertSame(5, $remaining['lines']['0']['ordered']);
        $this->assertSame(
            2,
            $remaining['lines']['0']['shippable'],
            'five ordered, three withdrawn by the exchange (which exceeds the one the return '
            . 'banked), so two remain'
        );

        $outcome = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-OVER-4',
            'lines' => ['0' => 3],
        ], self::ACTOR);

        $this->assertSame(OrderShipments::REFUSED_EXCEEDS_REMAINING, $outcome['outcome']);
        $this->assertSame(2, $outcome['lines']['0']['remaining']);

        $this->assertSame(OrderShipments::RECORDED, $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-OVER-4b',
            'lines' => ['0' => 2],
        ], self::ACTOR)['outcome']);

        // AND THE EXCHANGE OF ANOTHER STORE'S ORDER DOES NOT REDUCE THIS ONE'S HEADROOM.
        $other = $this->makeOrder(self::STORE_B, FulfilmentStateMachine::STATE_CONFIRMED, [
            ['product_id' => 101, 'variant_id' => 0, 'qty' => 5, 'name' => 'Line A'],
        ]);
        $this->assertSame(5, $this->service()->remainingFor(self::STORE_B, $other->id)['shippable']);
    }

    /**
     * THE WITHDRAWAL IS `max(returned, exchanged)` AND NOT THEIR SUM, MEASURED WHERE THE TWO DIFFER.
     *
     * ADDED BECAUSE THE MUTATION ROSTER FOUND NOTHING MEASURING IT. `mutate-inv008-shipments.py`
     * changed `max($returned, $swapped)` to `$returned + $swapped` and the whole suite stayed
     * GREEN — every existing case has a return OR an exchange, never both, and where one of them
     * is zero the sum and the max are the same number. The decision is defended in a thirty-line
     * docblock on `lineFigures()` and nothing asserted it.
     *
     * WHY IT MATTERS, IN THE DIRECTION THAT BITES: `OrderExchange::record()` bounds its units by
     * what the line records as RETURNED, so an exchanged unit is a SUBSET of a returned one and is
     * never an additional withdrawal. Summing them therefore double-counts the same physical unit
     * and REFUSES A SHIPMENT THE MERCHANT IS ENTITLED TO MAKE — the quiet direction, because a
     * merchant reads *"that is more than this order has left to ship"* about an order that does
     * have it left, believes the system, and ships nothing. Over-shipping is loud; this is not.
     */
    public function test_a_return_and_an_exchange_of_the_same_units_withdraw_them_once(): void
    {
        /*
         * FOUR UNITS, of which TWO were returned (banked into `refunded_qty`) and those same two
         * then exchanged. `max(2, 2) = 2`, so two units remain shippable; `2 + 2 = 4` would leave
         * ZERO and refuse everything.
         */
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED, [
            ['product_id' => 101, 'variant_id' => 0, 'qty' => 2, 'refunded_qty' => 2, 'name' => 'Line A'],
        ]);

        $this->recordExchange(self::STORE_A, $order->id, 101, 0, 2);

        $remaining = $this->service()->remainingFor(self::STORE_A, $order->id);

        $this->assertSame(4, $remaining['lines']['0']['ordered'], 'four were ordered');
        $this->assertSame(
            2,
            $remaining['lines']['0']['withdrawn'],
            'the return and the exchange name the SAME two units, so they are withdrawn once. A '
            . 'sum would say four and leave nothing shippable on an order that has two left.'
        );
        $this->assertSame(2, $remaining['lines']['0']['shippable']);
        $this->assertSame(2, $remaining['lines']['0']['remaining']);

        // AND THE SHIPMENT THE MERCHANT IS ENTITLED TO MAKE IS ACCEPTED.
        $this->assertSame(OrderShipments::RECORDED, $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-MAX-1',
            'lines' => ['0' => 2],
        ], self::ACTOR)['outcome']);

        // The third is still refused, so the bound did not simply disappear.
        $this->assertSame(
            OrderShipments::REFUSED_EXCEEDS_REMAINING,
            $this->service()->record(self::STORE_A, $order->id, [
                'reference' => 'SHP-MAX-2',
                'lines' => ['0' => 1],
            ], self::ACTOR)['outcome']
        );
    }

    /**
     * A DRAFT PARCEL COMMITS ITS UNITS AND RAISES NO DIVERGENCE.
     *
     * ADDED BECAUSE THE ROSTER FOUND NOTHING MEASURING IT EITHER. Putting `DRAFT` into
     * `ShipmentState::DEPARTED` survived every test: the unit suite calls `reconcile()` with the
     * departed count as an ARGUMENT, so the constant only matters inside
     * `OrderShipments::committedUnits()`, which no case was reading through.
     *
     * THE TWO FACTS ARE DIFFERENT AND BOTH ARE ASSERTED HERE. A draft parcel is a packed box on a
     * bench: its units are COMMITTED, so a second parcel may not take them — but it has not gone
     * anywhere, so an order whose status has not moved AGREES with it. Reporting that as a
     * divergence would put a notice on the happy path of every merchant who packs before
     * dispatching, which is the ordinary workflow, and a notice that fires on the happy path is one
     * nobody reads by the second week.
     */
    public function test_a_draft_parcel_commits_its_units_without_moving_the_order(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED, [
            ['product_id' => 101, 'variant_id' => 0, 'qty' => 3, 'name' => 'Line A'],
        ]);

        $this->assertSame(OrderShipments::RECORDED, $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-DRAFT-1',
            'lines' => ['0' => 2],
        ], self::ACTOR)['outcome']);

        $answer = $this->service()->remainingFor(self::STORE_A, $order->id);

        // COMMITTED: two of the three are spoken for.
        $this->assertSame(1, $answer['lines']['0']['remaining']);
        $this->assertSame(2, $answer['lines']['0']['shipped']);
        $this->assertSame(ShipmentState::ORDER_PARTIALLY_SHIPPED, $answer['fulfilment']);

        // AND NOT DEPARTED: one live parcel, zero departed, and therefore no divergence.
        $this->assertSame(1, $answer['live_shipments']);
        $this->assertSame(0, $answer['departed_shipments']);
        $this->assertSame(ShipmentState::RECONCILED_AGREES, $answer['reconciliation']);
        $this->assertFalse($answer['diverges']);

        /*
         * DISPATCH IT AND THE SAME ORDER NOW DIVERGES — the positive control, without which the
         * assertion above would pass against a reconciliation that never reports anything.
         */
        $parcel = DB::table(OrderShipments::TABLE)->where('reference', 'SHP-DRAFT-1')->first();

        $this->assertSame(OrderShipments::MOVED, $this->service()->transition(
            self::STORE_A,
            $parcel->id,
            ShipmentState::DISPATCHED,
            self::ACTOR
        )['outcome']);

        $after = $this->service()->remainingFor(self::STORE_A, $order->id);

        $this->assertSame(1, $after['departed_shipments']);
        $this->assertSame(ShipmentState::RECONCILED_STATUS_UNMOVED, $after['reconciliation']);
        $this->assertTrue($after['diverges']);
    }

    /* ─────────────────────────────── THE PROPERTY THE RULING'S SHARPEST CLAUSE ASKS FOR */

    public function test_the_order_level_status_cannot_be_made_to_disagree_with_the_shipment_rows(): void
    {
        /*
         * THE ONLY WAY TO PROVE A DERIVED VALUE: go round the service and write the rows by hand,
         * then assert the answer still follows them. If the order-level status were STORED anywhere
         * this case would fail, because the stored copy would not have moved — and that is exactly
         * the disagreement the owner's ruling forbids.
         */
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-D1',
            'lines' => ['0' => 3, '1' => 2],
        ], self::ACTOR);

        $this->assertSame(
            ShipmentState::ORDER_FULLY_SHIPPED,
            $this->service()->remainingFor(self::STORE_A, $order->id)['fulfilment']
        );

        /* (a) A RAW CANCELLATION OF THE SHIPMENT ROW — no service call, no model event. */
        DB::table(OrderShipments::TABLE)
            ->where('store_id', self::STORE_A)
            ->where('order_id', $order->id)
            ->update(['state' => ShipmentState::CANCELLED]);

        $this->assertSame(
            ShipmentState::ORDER_UNSHIPPED,
            $this->service()->remainingFor(self::STORE_A, $order->id)['fulfilment'],
            'the derived status followed a raw write, so there is no stored copy to drift'
        );

        /* (b) A RAW LINE ROW NOBODY'S SERVICE CREATED. */
        DB::table(OrderShipments::TABLE)
            ->where('store_id', self::STORE_A)
            ->where('order_id', $order->id)
            ->update(['state' => ShipmentState::DISPATCHED]);
        DB::table(OrderShipments::LINES)
            ->where('store_id', self::STORE_A)
            ->where('order_id', $order->id)
            ->where('line_key', '0')
            ->update(['quantity' => 1]);

        $derived = $this->service()->remainingFor(self::STORE_A, $order->id);
        $this->assertSame(ShipmentState::ORDER_PARTIALLY_SHIPPED, $derived['fulfilment']);
        $this->assertSame(3, $derived['shipped']);
        $this->assertSame(2, $derived['remaining']);

        /*
         * (c) **AND NO COLUMN ANYWHERE STORES IT.** The structural half of the claim: a reader can
         * check the arithmetic, but only an inventory of the schema can show there is no second
         * place for it to live. Every vocabulary value of the derived status is searched for across
         * every column name of every table — a column called `fulfilment_state` holding
         * `partially_shipped` is exactly what this slice must not have created.
         */
        foreach ([OrderShipments::TABLE, OrderShipments::LINES, 'orders'] as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                $this->assertNotContains(
                    $column,
                    ['fulfilment', 'fulfilment_state', 'shipment_state', 'shipped_quantity', 'shipped_qty', 'remaining_quantity'],
                    $table . '.' . $column . ' looks like a stored copy of a DERIVED answer'
                );
            }
        }
    }

    public function test_the_reconciliation_reports_a_divergence_with_delivered_status_rather_than_repairing_it(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_SHIPPED);

        /*
         * `delivered_status = 6 shipped` and not one shipment recorded. This is the disagreement
         * the owner's decision package warned the "record them" option introduces, and the answer
         * is that it is NAMED rather than silent — and that nothing is written to fix it, because
         * choosing which side is authoritative is open question `H4` and the owner's.
         */
        $remaining = $this->service()->remainingFor(self::STORE_A, $order->id);

        $this->assertSame(ShipmentState::ORDER_UNSHIPPED, $remaining['fulfilment']);
        $this->assertSame(ShipmentState::RECONCILED_STATUS_CLAIMS_DISPATCH, $remaining['reconciliation']);
        $this->assertTrue($remaining['diverges']);

        $this->assertSame(
            (string) FulfilmentStateMachine::STATE_SHIPPED,
            (string) DB::table('orders')->where('id', $order->id)->value('delivered_status'),
            'the reconciliation CLASSIFIES and repairs nothing'
        );

        // Recording the shipment resolves it, which is the merchant's own remedy.
        $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-R1',
            'lines' => ['0' => 3, '1' => 2],
        ], self::ACTOR);

        $after = $this->service()->remainingFor(self::STORE_A, $order->id);
        $this->assertSame(ShipmentState::RECONCILED_AGREES, $after['reconciliation']);
        $this->assertFalse($after['diverges']);
    }

    /* ──────────────────────────────────────────────── WHAT A SHIPMENT MUST NOT TOUCH */

    public function test_recording_a_shipment_writes_no_column_of_orders(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        /* READ FROM THE RAW TABLE: `Order` is `Cachable` and CLAUDE.md records three measured
           false readings from a stale cached row. */
        $before = (array) DB::table('orders')->where('id', $order->id)->first();

        $id = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-N1',
            'lines' => ['0' => 3],
        ], self::ACTOR)['shipment_id'];

        $this->service()->transition(self::STORE_A, $id, ShipmentState::DISPATCHED, self::ACTOR);
        $this->service()->transition(self::STORE_A, $id, ShipmentState::DELIVERED, self::ACTOR);

        $this->assertSame(
            $before,
            (array) DB::table('orders')->where('id', $order->id)->first(),
            'not delivered_status, not a date, not a column at all -- every shipped client sees '
            . 'exactly what it would have seen had this feature never shipped'
        );
    }

    public function test_recording_a_shipment_moves_no_stock(): void
    {
        /*
         * `OrderExchange` section 6, *"NO DOUBLE INVENTORY MOVEMENT"*. The units left the shelf
         * when the sale was committed -- `ProductStockService`'s conditional decrement, recorded by
         * `StockMovement::REASON_ORDER_PLACE` -- so a shipment is a record of a parcel leaving the
         * premises and not a second stock event. Crediting or debiting here would also bypass
         * `J40`'s inspection gate on the way back.
         */
        $product = DB::table('products')->insertGetId([
            'name' => 'Shipment stock control',
            'store_id' => self::STORE_A,
            'product_stock' => 40,
            'track_stock' => 'on',
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED, [
            ['product_id' => $product, 'variant_id' => 0, 'qty' => 3, 'name' => 'Line A'],
        ]);

        $movementsBefore = Schema::hasTable('stock_movements')
            ? DB::table('stock_movements')->count()
            : null;

        $id = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-S1',
            'lines' => ['0' => 3],
        ], self::ACTOR)['shipment_id'];

        $this->service()->transition(self::STORE_A, $id, ShipmentState::DISPATCHED, self::ACTOR);
        $this->service()->transition(self::STORE_A, $id, ShipmentState::CANCELLED, self::ACTOR);

        $this->assertSame(
            40,
            (int) DB::table('products')->where('id', $product)->value('product_stock'),
            'a dispatch does not debit and a cancellation does not credit'
        );

        if ($movementsBefore !== null) {
            $this->assertSame($movementsBefore, DB::table('stock_movements')->count());
        }
    }

    public function test_recording_a_shipment_leaves_the_ord008_stage_untouched(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        \Illuminate\Support\Carbon::setTestNow('2026-12-05 08:00:00');
        app(OrderFulfilment::class)->record(self::STORE_A, $order->id, FulfilmentStage::PACKED, self::ACTOR);

        $stage = (array) DB::table(OrderFulfilment::TABLE)->where('order_id', $order->id)->first();

        \Illuminate\Support\Carbon::setTestNow('2026-12-05 10:00:00');
        $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-O1',
            'lines' => ['0' => 3, '1' => 2],
        ], self::ACTOR);

        $this->assertSame(
            $stage,
            (array) DB::table(OrderFulfilment::TABLE)->where('order_id', $order->id)->first(),
            'picking/packing and shipping are two additive dimensions; neither writes the other'
        );

        // And the converse: a packed order with no shipment is unshipped, so neither dimension is
        // the other's precondition.
        $unshipped = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);
        app(OrderFulfilment::class)->record(self::STORE_A, $unshipped->id, FulfilmentStage::PACKED, self::ACTOR);

        $this->assertSame(
            ShipmentState::ORDER_UNSHIPPED,
            $this->service()->remainingFor(self::STORE_A, $unshipped->id)['fulfilment']
        );
    }

    /* ───────────────────────────────────────────────────────────────────────── TENANCY */

    public function test_another_store_can_neither_read_nor_move_nor_add_to_this_stores_shipment(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $id = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-T1',
            'lines' => ['0' => 3],
        ], self::ACTOR)['shipment_id'];

        /*
         * NEITHER TABLE HAS AN ELOQUENT MODEL and neither is in `config/tenancy.php`'s
         * `scoped_models`, so NOTHING supplies a tenant predicate for free -- and with
         * `null_tenant => 'open'` an unresolved scope adds none either. Every statement in the
         * service writes `store_id` itself, and these are the cases that say so.
         */
        $this->assertSame([], $this->service()->forOrder(self::STORE_B, $order->id));
        $this->assertNull($this->service()->shipmentFor(self::STORE_B, $id));
        $this->assertNotNull($this->service()->shipmentFor(self::STORE_A, $id));

        $this->assertSame(
            OrderShipments::REFUSED_NOT_FOUND,
            $this->service()->transition(self::STORE_B, $id, ShipmentState::DISPATCHED, self::ACTOR)['outcome']
        );
        $this->assertSame(
            ShipmentState::DRAFT,
            DB::table(OrderShipments::TABLE)->where('id', $id)->value('state')
        );

        $this->assertSame(
            OrderShipments::REFUSED_NOT_FOUND,
            $this->service()->record(self::STORE_B, $order->id, [
                'reference' => 'SHP-T2',
                'lines' => ['0' => 1],
            ], self::ACTOR)['outcome'],
            'store B cannot record a shipment against store A\'s order'
        );

        // Store B's own remaining figure for store A's order is empty rather than store A's.
        $this->assertSame(0, $this->service()->remainingFor(self::STORE_B, $order->id)['shippable']);
    }

    public function test_a_shipment_reference_is_unique_within_a_store_and_free_across_stores(): void
    {
        $a = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);
        $b = $this->makeOrder(self::STORE_B, FulfilmentStateMachine::STATE_CONFIRMED);

        $this->assertSame(OrderShipments::RECORDED, $this->service()->record(self::STORE_A, $a->id, [
            'reference' => 'SAME-REF',
            'lines' => ['0' => 1],
        ], self::ACTOR)['outcome']);

        $this->assertSame(
            OrderShipments::REFUSED_DUPLICATE_REFERENCE,
            $this->service()->record(self::STORE_A, $a->id, [
                'reference' => 'SAME-REF',
                'lines' => ['0' => 1],
            ], self::ACTOR)['outcome']
        );

        // Another store's identical reference is NOT a collision: the unique key is (store, ref).
        $this->assertSame(OrderShipments::RECORDED, $this->service()->record(self::STORE_B, $b->id, [
            'reference' => 'SAME-REF',
            'lines' => ['0' => 1],
        ], self::ACTOR)['outcome']);
    }

    public function test_the_refusals_that_are_about_the_request_rather_than_the_quantity(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        // No line selected at all.
        $this->assertSame(
            OrderShipments::REFUSED_NO_LINES,
            $this->service()->record(self::STORE_A, $order->id, ['reference' => 'X1', 'lines' => []], self::ACTOR)['outcome']
        );

        // A line key this order does not have.
        $this->assertSame(
            OrderShipments::REFUSED_LINE_NOT_ON_ORDER,
            $this->service()->record(self::STORE_A, $order->id, ['reference' => 'X2', 'lines' => ['9' => 1]], self::ACTOR)['outcome']
        );

        // A quantity that is not a positive whole number. `'1.5'` is the one `is_numeric` accepts
        // and MySQL would coerce, which is why the parse is `FILTER_VALIDATE_INT`.
        foreach ([0, -1, '1.5', 'two', null] as $quantity) {
            $this->assertSame(
                OrderShipments::REFUSED_QUANTITY_NOT_POSITIVE,
                $this->service()->record(self::STORE_A, $order->id, [
                    'reference' => 'X3',
                    'lines' => ['0' => $quantity],
                ], self::ACTOR)['outcome'],
                'quantity ' . var_export($quantity, true) . ' was accepted'
            );
        }

        // An order that does not exist.
        $this->assertSame(
            OrderShipments::REFUSED_NOT_FOUND,
            $this->service()->record(self::STORE_A, 999999, ['reference' => 'X4', 'lines' => ['0' => 1]], self::ACTOR)['outcome']
        );

        // A POS order, whose lines carry no `product_id` at all.
        $pos = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED, [
            ['name' => 'Walk-in', 'quantity' => 2, 'price' => 5],
        ]);
        $this->assertSame(
            OrderShipments::REFUSED_UNREADABLE_LINES,
            $this->service()->record(self::STORE_A, $pos->id, ['reference' => 'X5', 'lines' => ['0' => 1]], self::ACTOR)['outcome']
        );
    }

    /* ─────────────────────────────────────────────────────────────────────── FIXTURES */

    private function service(): OrderShipments
    {
        return app(OrderShipments::class);
    }

    /** @param  array<int, array<string, mixed>>|null  $lines */
    private function makeOrder(int $storeId, $deliveredStatus, ?array $lines = null): Order
    {
        $lines ??= [
            ['product_id' => 101, 'variant_id' => 0, 'qty' => 3, 'price' => 10, 'final_price' => 10, 'name' => 'Line A'],
            ['product_id' => 202, 'variant_id' => 5, 'qty' => 2, 'price' => 20, 'final_price' => 20, 'name' => 'Line B'],
        ];

        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . uniqid('', false),
            'order_date' => now(),
            'customer_id' => 1,
            'product_json' => json_encode($lines),
            'product_id' => '101',
            'final_price' => 70, 'product_price' => 70, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'cod',
            'payment_status' => 'Paid', 'delivered_status' => $deliveredStatus,
            'store_id' => $storeId,
        ]);
        $order->save();

        return $order;
    }

    /** A raw `order_exchanges` row — the engine's own door needs a delivered order and a rail. */
    private function recordExchange(int $storeId, int $orderId, int $productId, int $variantId, int $units): void
    {
        DB::table(OrderExchange::TABLE)->insert([
            'store_id' => $storeId,
            'original_order_id' => $orderId,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'replacement_product_id' => $productId,
            'replacement_variant_id' => $variantId,
            'units' => $units,
            'original_refundable' => 10,
            'replacement_price' => 10,
            'difference' => 0,
            'direction' => OrderExchange::DIRECTION_EVEN,
            'settlement_state' => OrderExchange::SETTLEMENT_NOT_REQUIRED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
