<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Services\OrderShipments;
use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Orders\ShipmentState;
use App\Support\Orders\ShopperShipments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `INV-008` — WHAT THE SHOPPER IS TOLD ABOUT THEIR OWN PARCELS.
 *
 * {@see ShopperShipments} is the storefront's only reader of the shipment record, and its figures
 * differ from the merchant's ON PURPOSE: the merchant's bound counts every parcel that COMMITS
 * units (draft included, so two staff cannot ship the same two units) and the shopper is told only
 * what has actually DEPARTED. The worked example in that class's header is
 * `test_a_draft_parcel_is_invisible_and_its_units_are_still_to_come` below, and the pair of figures
 * is asserted in the SAME case so that nothing can "reconcile" them into one without a red test.
 *
 * Everything else here is a withholding: a draft parcel, the reconciliation verdict, the warehouse,
 * the recorder and the internal notes are the merchant's and not the customer's. An absence
 * assertion is worthless without a premise, so every one of them is driven against a record that
 * really carries the withheld value, and `test_the_migrations_created_both_tables` pins the premise
 * CLAUDE.md names first among the ways a test passes for the wrong reason.
 */
class Inv008ShopperShipmentsTest extends TestCase
{
    use RefreshDatabase;

    private const STORE_A = 71;
    private const STORE_B = 72;
    private const ACTOR = 4;

    /* ───────────────────────────────────────────────────────────────────────────── PREMISE */

    public function test_the_migrations_created_both_tables(): void
    {
        /*
         * Without this, every `visible => false` and every absence assertion below holds against no
         * tables at all — `OrderShipments::available()` would answer false and `ShopperShipments`
         * would return its empty answer for every input, which is indistinguishable from the
         * withholdings being correct.
         */
        $this->assertTrue(Schema::hasTable(OrderShipments::TABLE));
        $this->assertTrue(Schema::hasTable(OrderShipments::LINES));
        $this->assertTrue(OrderShipments::available());
    }

    /* ─────────────────────────────────────────────────────────── NOTHING TO SAY, NOTHING SAID */

    public function test_an_order_with_no_shipment_tells_the_shopper_nothing(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $answer = ShopperShipments::forOrder($order);

        $this->assertTrue($answer['available'], 'the premise: the tables are installed');
        $this->assertFalse($answer['visible'], 'every order placed before this feature is in this state');
        $this->assertSame([], $answer['parcels']);
        $this->assertSame(0, $answer['parcel_count']);
    }

    public function test_a_null_order_and_a_storeless_order_answer_the_empty_shape_rather_than_throwing(): void
    {
        foreach ([null, (object) [], (object) ['id' => 5, 'store_id' => 0], (object) ['id' => 0, 'store_id' => 5]] as $i => $notAnOrder) {
            $answer = ShopperShipments::forOrder($notAnOrder);

            $this->assertFalse($answer['visible'], 'case ' . $i);
            $this->assertSame([], $answer['parcels'], 'case ' . $i);
        }
    }

    /* ───────────────────────────────────────────────────── THE DEPARTED / COMMITTED SPLIT */

    public function test_a_draft_parcel_is_invisible_and_its_units_are_still_to_come(): void
    {
        /*
         * THE WORKED EXAMPLE FROM `ShopperShipments`' HEADER, both halves in one case so that
         * collapsing the two counts into one cannot pass. One line of 3 units: one unit dispatched,
         * one unit still a draft on the packing bench.
         */
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED, [
            ['product_id' => 101, 'variant_id' => 0, 'qty' => 3, 'price' => 10, 'final_price' => 10, 'name' => 'Line A'],
        ]);

        $dispatched = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-GONE', 'lines' => ['0' => 1],
        ], self::ACTOR);
        $this->assertSame(OrderShipments::RECORDED, $dispatched['outcome'], json_encode($dispatched));
        $this->assertSame(
            OrderShipments::MOVED,
            $this->service()->transition(self::STORE_A, $dispatched['shipment_id'], ShipmentState::DISPATCHED, self::ACTOR)['outcome']
        );

        $draft = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-BENCH', 'lines' => ['0' => 1],
        ], self::ACTOR);
        $this->assertSame(OrderShipments::RECORDED, $draft['outcome'], json_encode($draft));

        $merchant = $this->service()->remainingFor(self::STORE_A, $order->id);
        $shopper = ShopperShipments::forOrder($order->fresh());

        // The merchant's bound: the draft HOLDS its unit, so only one unit of headroom is left.
        $this->assertSame(3, $merchant['shippable']);
        $this->assertSame(2, $merchant['shipped'], 'the draft commits its unit for the merchant');
        $this->assertSame(1, $merchant['remaining']);

        // The shopper's answer: one unit has actually left, so two are still to come.
        $this->assertSame(3, $shopper['shippable']);
        $this->assertSame(1, $shopper['shipped'], 'the draft has not left, so the shopper is not told it has');
        $this->assertSame(2, $shopper['remaining']);

        // ... and the draft parcel itself is not on the shopper's page at all.
        $this->assertSame(1, $shopper['parcel_count']);
        $this->assertSame(['SHP-GONE'], array_column($shopper['parcels'], 'reference'));

        // Both sides still use the ONE published vocabulary for the order-level reading.
        $this->assertSame(ShipmentState::ORDER_PARTIALLY_SHIPPED, $merchant['fulfilment']);
        $this->assertSame(ShipmentState::ORDER_PARTIALLY_SHIPPED, $shopper['fulfilment']);
        $this->assertContains($shopper['fulfilment'], ShipmentState::ORDER_FULFILMENTS);
    }

    public function test_the_shopper_sees_both_parcels_of_a_two_parcel_order_and_each_ones_lines(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        foreach ([['SHP-1', ['0' => 2]], ['SHP-2', ['0' => 1, '1' => 2]]] as [$reference, $lines]) {
            $recorded = $this->service()->record(self::STORE_A, $order->id, [
                'reference' => $reference, 'carrier' => 'Syria Post', 'tracking_number' => 'TRK-' . $reference, 'lines' => $lines,
            ], self::ACTOR);
            $this->assertSame(OrderShipments::RECORDED, $recorded['outcome'], json_encode($recorded));
            $this->service()->transition(self::STORE_A, $recorded['shipment_id'], ShipmentState::DISPATCHED, self::ACTOR);
        }

        $answer = ShopperShipments::forOrder($order->fresh());

        $this->assertTrue($answer['visible']);
        $this->assertSame(2, $answer['parcel_count'], 'the owner ruling: the shopper sees BOTH shipments');
        $this->assertSame(['SHP-1', 'SHP-2'], array_column($answer['parcels'], 'reference'));
        $this->assertSame(5, $answer['shipped']);
        $this->assertSame(0, $answer['remaining']);
        $this->assertSame(ShipmentState::ORDER_FULLY_SHIPPED, $answer['fulfilment']);

        // The second parcel carries BOTH lines, each with its own quantity.
        $this->assertSame(
            [['0', 1], ['1', 2]],
            array_map(
                fn (array $item) => [$item['line_key'], $item['quantity']],
                $answer['parcels'][1]['items']
            )
        );

        // PER LINE, which is the half an order-level figure cannot express.
        $byLine = [];
        foreach ($answer['lines'] as $line) {
            $byLine[$line['line_key']] = [$line['shipped'], $line['remaining'], $line['name']];
        }
        $this->assertSame([3, 0, 'Line A'], $byLine['0']);
        $this->assertSame([2, 0, 'Line B'], $byLine['1']);
    }

    public function test_a_part_shipped_order_leaves_its_remainder_open_on_the_line_that_has_it(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $recorded = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-PART', 'lines' => ['0' => 2],
        ], self::ACTOR);
        $this->service()->transition(self::STORE_A, $recorded['shipment_id'], ShipmentState::DISPATCHED, self::ACTOR);

        $answer = ShopperShipments::forOrder($order->fresh());

        $this->assertSame(2, $answer['shipped']);
        $this->assertSame(3, $answer['remaining'], 'one of Line A plus both of Line B');

        $byLine = [];
        foreach ($answer['lines'] as $line) {
            $byLine[$line['line_key']] = [$line['shipped'], $line['remaining']];
        }
        $this->assertSame([2, 1], $byLine['0']);
        $this->assertSame([0, 2], $byLine['1'], 'the untouched line is still entirely to come');
    }

    /* ──────────────────────────────────────────────────────── A PARCEL CANCELLED IN FLIGHT */

    public function test_a_parcel_cancelled_after_it_departed_is_still_shown_and_its_units_come_back(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $recorded = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-LOST', 'tracking_number' => 'TRK-LOST', 'lines' => ['0' => 2],
        ], self::ACTOR);
        $this->service()->transition(self::STORE_A, $recorded['shipment_id'], ShipmentState::DISPATCHED, self::ACTOR);
        $this->assertSame(
            OrderShipments::MOVED,
            $this->service()->transition(self::STORE_A, $recorded['shipment_id'], ShipmentState::CANCELLED, self::ACTOR)['outcome']
        );

        $answer = ShopperShipments::forOrder($order->fresh());

        $this->assertSame(1, $answer['parcel_count'], 'the shopper has already seen this tracking number');
        $this->assertSame(ShipmentState::CANCELLED, $answer['parcels'][0]['state']);
        $this->assertTrue($answer['parcels'][0]['cancelled_in_flight']);
        $this->assertSame('TRK-LOST', $answer['parcels'][0]['tracking_number']);

        // ITS UNITS ARE NOT SHIPPED. `commitsUnits()` releases a cancelled parcel's units for the
        // merchant's bound, and the shopper's count must agree or the customer stays short for ever.
        $this->assertSame(0, $answer['shipped']);
        $this->assertSame(5, $answer['remaining']);
        $this->assertSame(ShipmentState::ORDER_UNSHIPPED, $answer['fulfilment']);
    }

    public function test_a_parcel_cancelled_from_draft_was_never_seen_and_is_not_shown(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $recorded = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-NEVER', 'lines' => ['0' => 2],
        ], self::ACTOR);
        $this->service()->transition(self::STORE_A, $recorded['shipment_id'], ShipmentState::CANCELLED, self::ACTOR);

        // THE PREMISE: the row really is cancelled and really has no dispatch stamp, so the case is
        // measuring the rule and not an unwritten row.
        $row = DB::table(OrderShipments::TABLE)->where('reference', 'SHP-NEVER')->first();
        $this->assertSame(ShipmentState::CANCELLED, $row->state);
        $this->assertNull($row->dispatched_at);

        $this->assertFalse(ShopperShipments::forOrder($order->fresh())['visible']);
    }

    /* ─────────────────────────────────────────────────────────────── WHAT IS WITHHELD */

    public function test_the_warehouse_the_notes_the_recorder_and_the_row_id_never_reach_the_shopper(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $recorded = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-INTERNAL',
            'notes' => 'left with the neighbour, back of the shop',
            'lines' => ['0' => 1],
        ], self::ACTOR);
        $this->service()->transition(self::STORE_A, $recorded['shipment_id'], ShipmentState::DISPATCHED, self::ACTOR);

        /*
         * THE WAREHOUSE IS WRITTEN RAW AND NOT POSTED, because `OrderShipments::record()` routes it
         * through `warehouseOfThisStore()`, which drops an id that is not this store's — so a posted
         * `1234` is stored as NULL and the premise below would be satisfied by the door's own
         * refusal rather than by this class's withholding. Found by the first run of this case
         * failing on exactly that, which is the reason the premise is asserted at all.
         */
        DB::table(OrderShipments::TABLE)->where('reference', 'SHP-INTERNAL')->update(['warehouse_id' => 1234]);

        // THE PREMISE, without which every absence below is satisfied by an unwritten column.
        $row = DB::table(OrderShipments::TABLE)->where('reference', 'SHP-INTERNAL')->first();
        $this->assertSame(1234, (int) $row->warehouse_id);
        $this->assertSame('left with the neighbour, back of the shop', $row->notes);
        $this->assertSame(self::ACTOR, (int) $row->recorded_by);

        $parcel = ShopperShipments::forOrder($order->fresh())['parcels'][0];

        foreach (['warehouse_id', 'notes', 'recorded_by', 'id'] as $withheld) {
            $this->assertArrayNotHasKey($withheld, $parcel, $withheld . ' is the merchant\'s, not the customer\'s');
        }

        $encoded = json_encode($parcel);
        $this->assertStringNotContainsString('1234', $encoded);
        $this->assertStringNotContainsString('neighbour', $encoded);
    }

    public function test_the_reconciliation_verdict_is_withheld_even_when_the_two_records_disagree(): void
    {
        /*
         * `delivered_status = 1` (delivered) with units still unshipped is
         * `RECONCILED_DELIVERED_WITH_REMAINDER` — a real divergence the merchant's card prints and
         * `OrderShipments` logs. The shopper is not told the platform's two records disagree.
         */
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $recorded = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-DIVERGE', 'lines' => ['0' => 1],
        ], self::ACTOR);
        $this->service()->transition(self::STORE_A, $recorded['shipment_id'], ShipmentState::DISPATCHED, self::ACTOR);

        DB::table('orders')->where('id', $order->id)->update(['delivered_status' => FulfilmentStateMachine::STATE_DELIVERED]);
        $fresh = Order::withoutGlobalScopes()->find($order->id);

        // THE PREMISE: the divergence really is there.
        $merchant = $this->service()->remainingFor(self::STORE_A, $order->id);
        $this->assertTrue($merchant['diverges'], 'the fixture must really diverge or this case proves nothing');
        $this->assertSame(ShipmentState::RECONCILED_DELIVERED_WITH_REMAINDER, $merchant['reconciliation']);

        $answer = ShopperShipments::forOrder($fresh);

        $this->assertArrayNotHasKey('reconciliation', $answer);
        $this->assertArrayNotHasKey('diverges', $answer);
        $this->assertStringNotContainsString('reconcil', json_encode($answer));
        $this->assertTrue($answer['visible'], 'the parcel is still shown — only the verdict is withheld');
    }

    /* ─────────────────────────────────────────────────────────────────────────── TENANCY */

    public function test_another_tenants_parcels_are_not_on_this_orders_answer(): void
    {
        /*
         * `order_shipments` has no model and is in no `scoped_models` list, so nothing filters it
         * for free: every predicate is `OrderShipments`' own. Two orders with the SAME id are not
         * arrangeable here, so the case asserts the stronger property — a store-B parcel against a
         * store-B order is invisible from a store-A read of the same order id, and the ids come off
         * the ORDER ROW rather than from any caller value.
         */
        $orderA = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);
        $orderB = $this->makeOrder(self::STORE_B, FulfilmentStateMachine::STATE_CONFIRMED);

        $recorded = $this->service()->record(self::STORE_B, $orderB->id, [
            'reference' => 'SHP-B', 'lines' => ['0' => 1],
        ], self::ACTOR);
        $this->assertSame(OrderShipments::RECORDED, $recorded['outcome'], json_encode($recorded));
        $this->service()->transition(self::STORE_B, $recorded['shipment_id'], ShipmentState::DISPATCHED, self::ACTOR);

        // THE PREMISE: store B really can see its own parcel, so the absence below is the predicate
        // and not an unwritten row.
        $this->assertSame(['SHP-B'], array_column(ShopperShipments::forOrder($orderB->fresh())['parcels'], 'reference'));

        $this->assertFalse(ShopperShipments::forOrder($orderA->fresh())['visible']);

        // AND THE ROW REALLY IS THERE, read raw because `Order` is `Cachable` and CLAUDE.md records
        // three measured false readings from a stale cached row.
        $this->assertSame(1, DB::table(OrderShipments::TABLE)->where('store_id', self::STORE_B)->count());
    }

    public function test_an_order_row_with_no_store_cannot_borrow_another_tenants_parcels(): void
    {
        /*
         * `null_tenant => 'open'` (CLAUDE.md): when no tenant resolves, the global scope adds NO
         * predicate — so "the store could not be read" must refuse rather than widen. Driven against
         * a store-B order that really does have a departed parcel, with the SAME id presented on a
         * row carrying no store: a reader that substituted any store id at all for the missing one
         * would hand store B's parcel to it. A mutant putting `?: self::STORE_B` on the store read
         * SURVIVED the first version of this file, which is why this case exists.
         */
        $orderB = $this->makeOrder(self::STORE_B, FulfilmentStateMachine::STATE_CONFIRMED);

        $recorded = $this->service()->record(self::STORE_B, $orderB->id, [
            'reference' => 'SHP-BORROW', 'lines' => ['0' => 1],
        ], self::ACTOR);
        $this->service()->transition(self::STORE_B, $recorded['shipment_id'], ShipmentState::DISPATCHED, self::ACTOR);

        // THE PREMISE: store B really can see it, so the absence below is the refusal and not an
        // unwritten row.
        $this->assertSame(['SHP-BORROW'], array_column(ShopperShipments::forOrder($orderB->fresh())['parcels'], 'reference'));

        foreach ([null, 0, '', 'nonsense'] as $i => $noStore) {
            $answer = ShopperShipments::forOrder((object) ['id' => $orderB->id, 'store_id' => $noStore]);

            $this->assertFalse($answer['visible'], 'case ' . $i);
            $this->assertSame([], $answer['parcels'], 'case ' . $i);
            $this->assertSame(0, $answer['shipped'], 'case ' . $i);
        }
    }

    /* ────────────────────────────────────────────────────────────── THE API PAYLOAD SHAPE */

    public function test_the_payload_keys_are_prefixed_so_the_merchant_merge_cannot_overwrite_them(): void
    {
        /*
         * `Api\DashboardController::ViewOrder()` does
         * `array_merge((array) $order, ShipmentPayload::forOrder(...))`, so a shopper key sharing a
         * name with a merchant one would be SILENTLY replaced by the committed-basis figure on the
         * merchant's own endpoint. This case is the only thing standing between that and a
         * rename.
         */
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $payload = ShopperShipments::payloadFor($order);

        $merchantKeys = array_keys(\App\Support\Api\ShipmentPayload::forOrder(
            $this->service()->remainingFor(self::STORE_A, $order->id),
            $this->service()->forOrder(self::STORE_A, $order->id)
        ));

        $this->assertSame([], array_intersect(array_keys($payload), $merchantKeys));

        foreach (array_keys($payload) as $key) {
            $this->assertStringStartsWith('customer_shipment', $key);
        }

        $this->assertSame([
            'customer_shipments',
            'customer_shipment_count',
            'customer_shipment_fulfilment',
            'customer_shipment_fulfilment_label',
            'customer_shipment_shipped',
            'customer_shipment_remaining',
            'customer_shipment_lines',
        ], array_keys($payload));
    }

    public function test_the_payload_is_a_json_array_and_never_an_object_whichever_lines_shipped(): void
    {
        /*
         * `json_encode` of an array keyed `'0'`,`'1'` emits an ARRAY and one keyed `'0'`,`'2'` emits
         * an OBJECT, so a client would receive two different JSON types from the same endpoint
         * depending on which lines a shopper had returned. Driven on a THREE-line order with only
         * the middle one left out, which is the shape that produces the object.
         */
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED, [
            ['product_id' => 1, 'variant_id' => 0, 'qty' => 1, 'price' => 1, 'final_price' => 1, 'name' => 'A'],
            ['product_id' => 2, 'variant_id' => 0, 'qty' => 1, 'price' => 1, 'final_price' => 1, 'name' => 'B'],
            ['product_id' => 3, 'variant_id' => 0, 'qty' => 1, 'price' => 1, 'final_price' => 1, 'name' => 'C'],
        ]);

        $recorded = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-SKIP', 'lines' => ['0' => 1, '2' => 1],
        ], self::ACTOR);
        $this->assertSame(OrderShipments::RECORDED, $recorded['outcome'], json_encode($recorded));
        $this->service()->transition(self::STORE_A, $recorded['shipment_id'], ShipmentState::DISPATCHED, self::ACTOR);

        $encoded = json_encode(ShopperShipments::payloadFor($order->fresh()));

        $this->assertStringContainsString('"customer_shipment_lines":[', $encoded, 'a list, not an object');
        $this->assertStringContainsString('"customer_shipments":[', $encoded);
        $this->assertStringContainsString('"items":[', $encoded);
    }

    public function test_the_payload_is_typed_and_honest_when_nothing_has_been_recorded(): void
    {
        /*
         * `remaining` IS THE WHOLE ORDER HERE AND NOT ZERO, which the first run of this case caught
         * me asserting the other way round. Nothing has shipped, so five units really are still to
         * come, and a client branches on `customer_shipments` / `customer_shipment_count` — the
         * emptiness — rather than on the remainder. Zeroing it would be a false statement about a
         * five-unit order, and the storefront prints nothing in this state anyway
         * (`visible => false`). The one state in which every figure IS zero is an UNREADABLE record,
         * which is the next case.
         */
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $payload = ShopperShipments::payloadFor($order);

        $this->assertSame([], $payload['customer_shipments']);
        $this->assertSame(0, $payload['customer_shipment_count']);
        $this->assertSame(0, $payload['customer_shipment_shipped']);
        $this->assertSame(5, $payload['customer_shipment_remaining'], 'nothing has shipped, so all five are still to come');
        $this->assertSame(ShipmentState::ORDER_UNSHIPPED, $payload['customer_shipment_fulfilment']);
        $this->assertIsString($payload['customer_shipment_fulfilment_label']);
        $this->assertIsArray($payload['customer_shipment_lines']);
        $this->assertCount(2, $payload['customer_shipment_lines']);
    }

    public function test_an_unreadable_order_record_is_silent_on_the_storefront(): void
    {
        /*
         * `OrderShipments` fails CLOSED for the merchant — it reports `unreadable` and hands back no
         * headroom, because a wrong answer there lets units ship twice. The storefront's posture is
         * the opposite and deliberately so: the only consequence here is what the customer reads,
         * and *"we cannot read your shipments"* is worse for them than the order status line they
         * already have. An order whose `product_json` is not a readable line list is the shape.
         */
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);
        DB::table('orders')->where('id', $order->id)->update(['product_json' => 'not json at all']);
        $fresh = Order::withoutGlobalScopes()->find($order->id);

        // THE PREMISE: the merchant's reader really does report it unreadable.
        $merchant = $this->service()->remainingFor(self::STORE_A, $order->id);
        $this->assertFalse($merchant['readable']);

        $answer = ShopperShipments::forOrder($fresh);

        $this->assertTrue($answer['available'], 'the tables are installed — that is a different fact');
        $this->assertFalse($answer['readable']);
        $this->assertFalse($answer['visible'], 'the shopper is told nothing rather than told it broke');
        $this->assertSame(0, $answer['remaining']);
    }

    public function test_a_parcel_state_label_is_translated_in_the_requested_locale_and_the_state_is_not(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $recorded = $this->service()->record(self::STORE_A, $order->id, [
            'reference' => 'SHP-AR', 'lines' => ['0' => 1],
        ], self::ACTOR);
        $this->service()->transition(self::STORE_A, $recorded['shipment_id'], ShipmentState::DISPATCHED, self::ACTOR);

        $arabic = ShopperShipments::payloadFor($order->fresh(), 'ar')['customer_shipments'][0];

        $this->assertSame(ShipmentState::DISPATCHED, $arabic['state'], 'the machine value is never translated');
        $this->assertSame(trans('Dispatched', [], 'ar'), $arabic['state_label']);
        $this->assertNotSame('', $arabic['state_label']);
        $this->assertArrayNotHasKey('state_phrase', $arabic, 'the untranslated phrase does not go on the wire');

        $english = ShopperShipments::payloadFor($order->fresh(), 'en')['customer_shipments'][0];
        $this->assertSame(trans('Dispatched', [], 'en'), $english['state_label']);
    }

    /* ───────────────────────────────────────────────────────────────────────── HELPERS */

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
}
