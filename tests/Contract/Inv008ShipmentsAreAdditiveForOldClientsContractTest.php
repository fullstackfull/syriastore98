<?php

namespace Tests\Contract;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderShipments;
use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Orders\ShipmentState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-008` — WHAT A SHIPPED CLIENT RECEIVES FOR AN ORDER THAT NOW HAS RECORDED PARCELS.
 * =================================================================================================
 *
 * The owner's ruling of 2026-12-05 ends *"Preserve existing ORD-008 functionality. Use the existing
 * fulfilment architecture. Do not create a parallel order engine."*, and `CLAUDE.md` §2's second
 * standing principle is *"Preserve Flutter and Lynomia Chat compatibility, including their API
 * contracts, and existing WorkDo functionality."*
 *
 * -------------------------------------------------------------------------------------------------
 * THE CLAIM BEING PROVED IS THE STRONGEST AVAILABLE ONE
 * -------------------------------------------------------------------------------------------------
 *
 * Not *"the new keys are harmless"*. **No existing key changes and no new status value exists.**
 * Every key an existing consumer reads is BYTE-IDENTICAL between an order with two parcels against
 * it and the same order with none, because this workflow never writes `orders` at all — so an old
 * client sees exactly the payload it would have seen had `INV-008` never shipped. The only
 * difference is the keys of ADDED_KEYS, which it does not know and therefore ignores — which is what
 * a Dart `fromJson` constructor does with an unrecognised map entry. (That sentence said *"six
 * keys"* against a list of seven, and then of fourteen once the storefront leg landed; a count
 * duplicated beside the list it describes is the hazard `CLAUDE.md` records eleven instances of, so
 * it now names the list.)
 *
 * `order_status` KEEPS REPORTING WHAT THE COLUMN HOLDS for an order whose parcels are out, and that
 * is a semantic choice rather than an accident: `delivered_status` is the ORDER's state and a parcel
 * is a parcel's. Where the two disagree — nine other doors write that column and what it should mean
 * once parcels exist is open question `H4`, the owner's — the payload carries
 * `shipment_reconciliation` saying so, and nothing is repaired.
 *
 * -------------------------------------------------------------------------------------------------
 * A WHOLE-PAYLOAD DIFF AND NOT A FIELD LIST
 * -------------------------------------------------------------------------------------------------
 *
 * `OrderStatusLocaleContractTest`'s note says it: the risk is not in the new code. A field list is
 * always short by the one nobody thought of — CLAUDE.md's enumerate-the-safe-set rule, stated after
 * a concatenation census reported one dynamic SQL site where there were fifteen. So the comparison is
 * the whole map minus the declared six.
 */
class Inv008ShipmentsAreAdditiveForOldClientsContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * The keys `INV-008` adds to the order DETAIL payload. Everything else must be byte-identical.
     *
     * Written out as literals rather than derived, so ADDING a key to the payload without adding it
     * here fails this test — the direction that matters, since an unannounced new key is the thing a
     * cross-repository contract exists to catch.
     *
     * @var list<string>
     */
    private const ADDED_KEYS = [
        'shipments',
        'shipment_fulfilment',
        'shipment_fulfilment_label',
        'shipment_remaining',
        'shipment_lines',
        'shipment_reconciliation',
        'shipment_reconciliation_label',

        /*
         * THE SHOPPER'S SEVEN, added when `INV-008`'s storefront leg landed
         * (`App\Support\Orders\ShopperShipments`). They belong in THIS list and not in an
         * exemption of their own: this constant is *"the keys `INV-008` adds to the order DETAIL
         * payload"*, and these are added by `Order::order_detail()` for the same requirement.
         *
         * DECLARED RATHER THAN WORKED AROUND, AND THE TEST FOUND THEM. The run before this edit was
         * RED on `assertEquals($strippedBefore, $strippedAfter)` with the diff naming
         * `customer_shipment_lines`' `shipped` moving 0 -> 2 — which is the file's own stated
         * purpose working, because these keys DO move when a parcel is dispatched and the list is
         * written as literals precisely so that a new key cannot arrive unannounced. The property
         * the case asserts is unchanged and undiminished: every other key of the payload is still
         * compared whole, in both directions.
         */
        ...self::SHOPPER_KEYS,
    ];

    /**
     * The MERCHANT's half — added by `ViewOrder` and absent from the shared builder.
     *
     * @var list<string>
     */
    private const MERCHANT_KEYS = [
        'shipments',
        'shipment_fulfilment',
        'shipment_fulfilment_label',
        'shipment_remaining',
        'shipment_lines',
        'shipment_reconciliation',
        'shipment_reconciliation_label',
    ];

    /**
     * The SHOPPER's half — added by `Order::order_detail()` itself, so it reaches the storefront API
     * and the storefront web order screen as well as this endpoint.
     *
     * @var list<string>
     */
    private const SHOPPER_KEYS = [
        'customer_shipments',
        'customer_shipment_count',
        'customer_shipment_fulfilment',
        'customer_shipment_fulfilment_label',
        'customer_shipment_shipped',
        'customer_shipment_remaining',
        'customer_shipment_lines',
    ];

    public function test_not_one_existing_key_of_the_detail_payload_moves(): void
    {
        [$merchant, $store] = $this->permitted();
        $order = $this->orderIn(FulfilmentStateMachine::STATE_CONFIRMED, $store);

        $before = $this->viewOrder($merchant, $store, $order);

        /* THE PREMISE: two parcels really are recorded, so the comparison below is not vacuous. */
        $shipments = app(OrderShipments::class);
        $first = $shipments->record($store->id, $order->id, ['lines' => ['0' => 2]], $merchant->id);
        $second = $shipments->record($store->id, $order->id, ['lines' => ['0' => 1]], $merchant->id);

        $this->assertSame(OrderShipments::RECORDED, $first['outcome']);
        $this->assertSame(OrderShipments::RECORDED, $second['outcome']);
        $this->assertSame(
            OrderShipments::MOVED,
            $shipments->transition($store->id, $first['shipment_id'], ShipmentState::DISPATCHED, $merchant->id)['outcome']
        );

        $after = $this->viewOrder($merchant, $store, $order);

        /*
         * `updated_at` IS ASSERTED EQUAL RATHER THAN DROPPED. The order row's own timestamp would
         * move if anything touched it — and the point is that nothing does.
         */
        $this->assertSame(
            $before['updated_at'] ?? null,
            $after['updated_at'] ?? null,
            'the order row was touched, which is the one thing this workflow must never do'
        );

        $strippedBefore = array_diff_key($before, array_flip(self::ADDED_KEYS));
        $strippedAfter = array_diff_key($after, array_flip(self::ADDED_KEYS));

        $this->assertSame(
            array_keys($strippedBefore),
            array_keys($strippedAfter),
            'the payload gained or lost a key beyond the declared set'
        );
        $this->assertEquals(
            $strippedBefore,
            $strippedAfter,
            'a value an existing consumer reads changed when a parcel was recorded'
        );

        /* AND THE COLUMN ITSELF, read raw because `Order` is `Cachable`. */
        $this->assertSame(
            FulfilmentStateMachine::STATE_CONFIRMED,
            (int) DB::table('orders')->where('id', $order->id)->value('delivered_status'),
            'delivered_status moved for an order whose only change was a recorded parcel'
        );
    }

    public function test_the_added_keys_are_exactly_the_declared_set_and_are_honest_when_empty(): void
    {
        [$merchant, $store] = $this->permitted();
        $order = $this->orderIn(FulfilmentStateMachine::STATE_CONFIRMED, $store);

        $unshipped = $this->viewOrder($merchant, $store, $order);

        /* PRESENT AND HONEST WITH NOTHING RECORDED, so a client reading them needs no branch. */
        $this->assertSame([], $unshipped['shipments']);
        $this->assertSame(ShipmentState::ORDER_UNSHIPPED, $unshipped['shipment_fulfilment']);
        $this->assertSame(3, (int) $unshipped['shipment_remaining']);
        $this->assertSame(ShipmentState::RECONCILED_AGREES, $unshipped['shipment_reconciliation']);
        $this->assertNotSame('', trim((string) $unshipped['shipment_fulfilment_label']));
        $this->assertNotSame('', trim((string) $unshipped['shipment_reconciliation_label']));

        /*
         * `shipment_lines` IS A JSON **ARRAY** AND NOT AN OBJECT, and that is a contract claim
         * rather than a detail: `remainingFor()` keys its lines by the order's own `product_json`
         * key, and `json_encode` of a map keyed `'0','1'` emits an array while one keyed `'0','2'`
         * — which is what a partially returned order produces — emits an OBJECT. A client would
         * then receive two different JSON types from one endpoint depending on the order's history,
         * and a Dart `List<dynamic>` cast would throw on the second. The key travels as `line_key`
         * INSIDE each entry, which is what a write sends back.
         */
        $this->assertArrayHasKey(0, $unshipped['shipment_lines']);
        $this->assertSame('0', $unshipped['shipment_lines'][0]['line_key']);
        $this->assertSame(
            array_keys($unshipped['shipment_lines']),
            range(0, count($unshipped['shipment_lines']) - 1),
            'shipment_lines is keyed by something other than 0..n, so it serialises as an object'
        );

        app(OrderShipments::class)->record($store->id, $order->id, ['lines' => ['0' => 1]], $merchant->id);

        $shipped = $this->viewOrder($merchant, $store, $order);

        $this->assertCount(1, $shipped['shipments']);
        $this->assertSame(ShipmentState::ORDER_PARTIALLY_SHIPPED, $shipped['shipment_fulfilment']);
        $this->assertSame(2, (int) $shipped['shipment_remaining']);

        /* SORTED, because the insertion order of keys in a JSON object is not a contract. */
        $present = array_values(array_intersect(array_keys($shipped), self::ADDED_KEYS));
        $expected = self::ADDED_KEYS;
        sort($present);
        sort($expected);

        $this->assertSame($expected, $present, 'a declared key is missing from the payload');
    }

    /**
     * `shipment_lines` IS A JSON ARRAY EVEN WHEN THE ORDER'S OWN LINE KEYS HAVE A GAP.
     *
     * ADDED BECAUSE THE MUTATION ROSTER FOUND THE EXISTING ASSERTION TOOTHLESS. The case above
     * checks `array_keys(...) === range(0, n-1)`, which is the right assertion — but its fixture is
     * a one-line order whose only key is `'0'`, so removing `array_values()` from
     * `ShipmentPayload::forOrder()` changed NOTHING and the contract gate stayed green.
     *
     * THE GAP IS NOT HYPOTHETICAL AND IS THE WHOLE REASON THE KEY TRAVELS INSIDE THE ENTRY.
     * `remainingFor()` keys its lines by the order's own `product_json` key, and `product_json` is
     * decoded with `json_decode($json, true)`: a JSON **object** yields whatever keys it holds, and
     * a storefront order whose middle line was removed, or a hand-built order, or any future door
     * that writes an object rather than a list, produces `'0'` and `'2'`.
     *
     * `json_encode` THEN EMITS AN OBJECT RATHER THAN AN ARRAY, so one endpoint would answer with
     * two different JSON TYPES depending on an order's history. The shipped Flutter app casts
     * `json['shipment_lines'] as List`, which throws on the second — and the failure would arrive
     * only for merchants whose orders have gaps, which is the worst possible distribution for a
     * bug: invisible in testing, and concentrated on the busiest stores.
     */
    public function test_the_shipment_lines_stay_a_list_when_the_order_s_keys_have_a_gap(): void
    {
        [$merchant, $store] = $this->permitted();
        $order = $this->orderIn(FulfilmentStateMachine::STATE_CONFIRMED, $store);

        $lines = json_decode($order->product_json, true);
        $first = $lines[0];

        /*
         * THE GAP, WRITTEN DIRECTLY: an OBJECT keyed '0' and '2'. `json_encode` of this is
         * `{"0":{...},"2":{...}}`, which is exactly what the decoder will hand back.
         */
        $order->forceFill(['product_json' => json_encode([
            '0' => $first,
            '2' => ['product_id' => $first['product_id'], 'name' => 'Second line',
                    'quantity' => 2, 'price' => 100, 'variant_id' => 0],
        ])])->save();

        $payload = $this->viewOrder($merchant, $store, $order);

        // PREMISE: the service really did key its lines '0' and '2', so this case is measuring the
        // shape it claims to. Without it a re-keying inside the service would make the assertion
        // below pass for the wrong reason.
        $remaining = app(OrderShipments::class)->remainingFor($store->id, $order->id);

        /*
         * INTEGERS, NOT STRINGS, AND THAT IS PHP RATHER THAN A CHOICE: an array key that LOOKS like
         * a decimal integer is coerced to one, so `json_decode($json, true)` of `{"0":…,"2":…}`
         * yields keys `0` and `2`. It is still not a list — the gap is what decides how
         * `json_encode` serialises it — and `ShipmentPayload` casts each `line_key` back to a
         * string on the wire so the Dart model sees one type whatever the order's history.
         */
        $this->assertSame([0, 2], array_keys($remaining['lines']));

        $this->assertSame(
            range(0, 1),
            array_keys($payload['shipment_lines']),
            'shipment_lines carries the order\'s own keys, so json_encode emits an OBJECT for this '
            . 'order and an ARRAY for a whole one — two JSON types from one endpoint'
        );

        // AND THE KEY IS STILL THERE, inside the entries, which is what a write posts back.
        $this->assertSame('0', $payload['shipment_lines'][0]['line_key']);
        $this->assertSame('2', $payload['shipment_lines'][1]['line_key']);

        /*
         * THE SERIALISED BYTES, not only the PHP array. `array_keys() === range()` is necessary and
         * not sufficient for what a client receives: this asserts the JSON itself opens with `[`.
         */
        $encoded = json_encode($payload['shipment_lines']);
        $this->assertStringStartsWith('[', (string) $encoded);
        $this->assertStringNotContainsString('{"0":', (string) $encoded);
    }

    public function test_the_order_list_endpoint_is_untouched(): void
    {
        /*
         * THE LIST IS THE ONLY WAY THE SHIPPED APP REACHES A DETAIL VIEW, so a change there would
         * reach every row on the app's main screen. `INV-008` adds nothing to it — deliberately,
         * `ORD-008`'s reason: the parcels are a per-order fact and a key per row would be two
         * queries per row, which is how an N+1 reaches a list.
         */
        [$merchant, $store] = $this->permitted();
        $order = $this->orderIn(FulfilmentStateMachine::STATE_CONFIRMED, $store);

        $before = $this->firstListRow($merchant, $store);

        app(OrderShipments::class)->record($store->id, $order->id, ['lines' => ['0' => 2]], $merchant->id);

        $after = $this->firstListRow($merchant, $store);

        $this->assertEquals($before, $after, 'the order list row changed for an order with a parcel');

        foreach (self::ADDED_KEYS as $key) {
            $this->assertArrayNotHasKey($key, $after, 'the list row gained ' . $key);
        }
    }

    /**
     * THE SHARED BUILDER CARRIES THE SHOPPER'S PARCELS AND NONE OF THE MERCHANT'S INTERNALS.
     *
     * **REWRITTEN, AND THE OLD CASE'S REASONING IS WHY IT HAD TO BE.** It asserted that
     * `Order::order_detail()` gains NOTHING when a parcel is recorded, on the stated ground that
     * *"a buyer has no business reading which warehouse a parcel left or what the merchant wrote in
     * its notes"* — which is true, and which is not the same claim as "a buyer has no business
     * knowing a parcel went out". The owner's ruling of 2026-12-05 requires partial fulfilment to be
     * visible to the person waiting for the box, and `App\Support\Orders\ShopperShipments` is that
     * leg; the register was searched first for a ruling the other way and there is none.
     *
     * So the WITHHOLDING half is kept verbatim and made stronger — it is now asserted against a
     * parcel that really has departed, where the old fixture's parcel was a `draft` and therefore
     * invisible for a second, unrelated reason — and the "gains nothing" half is replaced by the
     * contract that is actually wanted. The declared keys are compared BOTH ways, so this case now
     * fails if the shopper's keys disappear as well as if the merchant's internals arrive.
     */
    public function test_the_shared_order_detail_builder_shows_the_shopper_their_parcels_and_nothing_internal(): void
    {
        /*
         * `Order::order_detail()` IS SHARED by this admin endpoint, the storefront endpoint
         * (`api/{slug}/order-detail`) and the merchant web order screen — the same method, the same
         * keys. The merchant's own `shipment*` keys are added in `ViewOrder` and NOT there, which is
         * what keeps the warehouse, the notes and the reconciliation verdict off a shopper's
         * payload.
         */
        [$merchant, $store] = $this->permitted();
        $order = $this->orderIn(FulfilmentStateMachine::STATE_CONFIRMED, $store);

        $before = (array) Order::order_detail($order->id);

        /* THE SHOPPER'S KEYS ARE THERE BEFORE ANY PARCEL EXISTS, so a client needs no branch. */
        foreach (self::SHOPPER_KEYS as $key) {
            $this->assertArrayHasKey($key, $before, 'the shared builder has no ' . $key);
        }
        $this->assertSame([], $before['customer_shipments']);

        /* A DRAFT CHANGES NOTHING AT ALL — a parcel on the packing bench has not left, and telling
           the customer it has would be a statement about the world that is not true yet. */
        $draft = app(OrderShipments::class)->record(
            $store->id,
            $order->id,
            ['lines' => ['0' => 1], 'reference' => 'BENCH-1', 'notes' => 'still packing'],
            $merchant->id
        );
        $this->assertSame(OrderShipments::RECORDED, $draft['outcome'], json_encode($draft));
        (new Order())->flushCache();

        $this->assertEquals($before, (array) Order::order_detail($order->id),
            'a DRAFT parcel moved the shared payload; only a departure may');

        /* NOW IT DEPARTS. */
        $departed = app(OrderShipments::class)->record(
            $store->id,
            $order->id,
            ['lines' => ['0' => 1], 'reference' => 'MERCHANT-ONLY-1', 'notes' => 'left with the neighbour'],
            $merchant->id
        );
        $this->assertSame(OrderShipments::RECORDED, $departed['outcome'], json_encode($departed));
        $this->assertSame(
            OrderShipments::MOVED,
            app(OrderShipments::class)->transition($store->id, $departed['shipment_id'], ShipmentState::DISPATCHED, $merchant->id)['outcome']
        );
        (new Order())->flushCache();

        $after = (array) Order::order_detail($order->id);

        /* THE SHOPPER SEES THE PARCEL. */
        $this->assertCount(1, $after['customer_shipments'], 'the departed parcel is not on the shopper payload');
        $this->assertSame('MERCHANT-ONLY-1', $after['customer_shipments'][0]['reference']);
        $this->assertSame(1, (int) $after['customer_shipment_shipped']);
        $this->assertSame(2, (int) $after['customer_shipment_remaining'], 'the draft still holds no departure');

        /* AND NOTHING OF THE MERCHANT'S. The premise for the notes assertion is the fixture above:
           the record really does carry that text, read raw because `Order` is `Cachable`. */
        $this->assertSame(
            'left with the neighbour',
            DB::table(OrderShipments::TABLE)->where('reference', 'MERCHANT-ONLY-1')->value('notes')
        );
        $encoded = json_encode($after);
        $this->assertStringNotContainsString('left with the neighbour', $encoded);
        $this->assertStringNotContainsString('still packing', $encoded);
        $this->assertStringNotContainsString('BENCH-1', $encoded, 'the draft parcel reached the shopper');
        $this->assertStringNotContainsString('reconcil', $encoded);

        foreach (self::MERCHANT_KEYS as $key) {
            $this->assertArrayNotHasKey($key, $after, 'the shared builder gained the merchant key ' . $key);
        }
    }

    public function test_the_status_vocabulary_on_the_wire_did_not_grow(): void
    {
        /*
         * `order_status_badge.dart`'s `getOrderLabel` renders `'status_unrecognised'.tr` for a
         * `delivered_status` outside 0..8 — which is `ORD-008`'s whole reason for an additive table
         * rather than values 9 and 10, and it holds here for the same reason. A parcel's own state
         * travels under its OWN key, `shipment.state`, which no existing client reads.
         */
        [$merchant, $store] = $this->permitted();
        $order = $this->orderIn(FulfilmentStateMachine::STATE_CONFIRMED, $store);

        app(OrderShipments::class)->record($store->id, $order->id, ['lines' => ['0' => 3]], $merchant->id);

        $payload = $this->viewOrder($merchant, $store, $order);

        $this->assertSame(FulfilmentStateMachine::STATE_CONFIRMED, (int) $payload['order_status']);
        $this->assertSame('confirmed', $payload['order_status_key']);
        $this->assertSame('Comfirmed', $payload['order_status_text'], 'the HOST\'s own misspelling, pinned elsewhere byte for byte');

        $this->assertContains(
            (int) $payload['order_status'],
            range(0, 8),
            'a status value outside the vocabulary a shipped client knows reached the wire'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Fixture
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: \App\Models\Store} */
    private function permitted(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), 'Manage Order');
        $this->assertCurrencyRatesIsMigrated();

        return [User::find($merchant->id), $store];
    }

    /** @return array<string, mixed> */
    private function viewOrder(User $merchant, $store, Order $order): array
    {
        $token = $merchant->createToken('auth_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/admin/vieworder?store_id=' . $store->id . '&order_id=' . $order->id);

        /*
         * THE PREMISE, AND IT IS NOT DECORATION. `ApiResponser::error()` answers HTTP **200** with
         * `{status: 0}`, so a refusal is indistinguishable from success by status code alone — and
         * every "nothing changed" assertion in this file would hold between two identical error
         * payloads.
         */
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, (int) $response->json('status'), 'refused: ' . $response->json('data.message'));

        $data = (array) $response->json('data');

        $this->assertArrayHasKey('order_status_text', $data, 'the payload is not the order detail');

        return $data;
    }

    /** @return array<string, mixed> */
    private function firstListRow(User $merchant, $store): array
    {
        $token = $merchant->createToken('auth_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/admin/orderlist?store_id=' . $store->id);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, (int) $response->json('status'), 'the list refused');

        $data = $response->json('data');
        $rows = $data['orders'] ?? ($data['data'] ?? $data);

        $this->assertIsArray($rows);
        $this->assertNotEmpty($rows, 'the list returned no rows, so the comparison is vacuous');

        return (array) reset($rows);
    }

    /** A three-unit order of one real product line. */
    private function orderIn(int $deliveredStatus, $store): Order
    {
        $product = Product::forceCreate([
            'name' => 'inv008-' . uniqid(), 'slug' => 'inv008-' . uniqid(),
            'product_stock' => 10, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 100, 'sale_price' => 100, 'stock_status' => 'in_stock',
            'status' => 1, 'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        return Order::create([
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'order_date' => now(),
            'customer_id' => 0,
            'is_guest' => 1,
            'product_json' => json_encode([[
                'product_id' => $product->id, 'name' => $product->name,
                'quantity' => 3, 'price' => 100, 'variant_id' => 0,
            ]]),
            'product_id' => (string) $product->id,
            'product_price' => 300, 'coupon_price' => 0, 'delivery_price' => 0,
            'tax_price' => 0, 'final_price' => 300,
            'payment_type' => 'cod', 'payment_status' => 'paid',
            'delivered_status' => $deliveredStatus,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }
}
