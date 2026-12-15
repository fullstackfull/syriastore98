<?php

namespace Tests\Contract;

use App\Models\Customer;
use App\Models\Plan;
use App\Models\Store;
use App\Services\OrderShipments;
use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Orders\ShipmentState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * THE SHOPPER'S PARCELS ON THE STOREFRONT ORDER PAYLOAD — ADDITIVE, AND NO NEW 401.  `INV-008`.
 * =================================================================================================
 *
 * The owner's ruling of 2026-12-05 requires *"order-line quantities and partial fulfilment"*, and
 * `INV-008` had delivered that to the merchant only — MEASURED: the word `shipment` occurred ZERO
 * times in `Api\ApiController`, in `resources/views/front_end` and in `themes/` before this change.
 * This test is the wire contract of the leg that closes it.
 *
 * `POST api/{slug}/order-detail` -> `Api\ApiController::order_detail` -> `Order::order_detail()` is
 * the storefront's own order read, and the same method is behind `GET api/admin/vieworder` and the
 * merchant's web screen. The keys therefore go ON `order_detail()`, which is what makes the three
 * surfaces agree by construction instead of by three copies of one derivation —
 * `OrderDetailCarriesTheReturnWindowTest`'s own argument, on the same method, for the same reason.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SEVEN KEYS
 * -------------------------------------------------------------------------------------------------
 *
 *   `customer_shipments`                  list of parcels that have DEPARTED
 *   `customer_shipment_count`             int
 *   `customer_shipment_fulfilment`        one of `ShipmentState::ORDER_FULFILMENTS`
 *   `customer_shipment_fulfilment_label`  string, in the caller's locale
 *   `customer_shipment_shipped`           int, units that have actually left
 *   `customer_shipment_remaining`         int
 *   `customer_shipment_lines`             list, per order line
 *
 * **EVERY KEY IS PREFIXED, AND THAT IS A CONTRACT CLAIM RATHER THAN A STYLE ONE.**
 * `Api\DashboardController::ViewOrder()` merges `ShipmentPayload::forOrder()` OVER this array, so a
 * shopper key sharing a name with a merchant one would be silently replaced on the merchant's own
 * endpoint by the committed-basis figure — a different number, computed for a different audience,
 * with no error anywhere.
 * `Inv008ShopperShipmentsTest::test_the_payload_keys_are_prefixed_so_the_merchant_merge_cannot_overwrite_them`
 * asserts the disjointness directly; this file asserts it survives the real route.
 *
 * ADDITIVE ONLY, and the status assertion is the one that matters most here: **the shipped Flutter
 * app forces a logout on ANY 401** (CLAUDE.md) and `ApiResponser::error()` answers HTTP 200 with
 * `{status: 0}` by design, so a new refusal or a new status code on a path a client calls is a
 * user-visible regression and not a tightening.
 */
class OrderDetailCarriesTheShopperShipmentsTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private const ADDED = [
        'customer_shipments',
        'customer_shipment_count',
        'customer_shipment_fulfilment',
        'customer_shipment_fulfilment_label',
        'customer_shipment_shipped',
        'customer_shipment_remaining',
        'customer_shipment_lines',
    ];

    public function test_the_storefront_payload_carries_the_parcels_and_still_answers_200(): void
    {
        [$store, $shopper, $order] = $this->shopperWithAnOrder();

        $shipments = app(OrderShipments::class);

        $first = $shipments->record($store->id, $order->id, ['reference' => 'SHOP-1', 'carrier' => 'Syria Post', 'tracking_number' => 'TRK-1', 'lines' => ['0' => 2]], $store->created_by);
        $this->assertSame(OrderShipments::RECORDED, $first['outcome'], json_encode($first));
        $this->assertSame(
            OrderShipments::MOVED,
            $shipments->transition($store->id, $first['shipment_id'], ShipmentState::DISPATCHED, $store->created_by)['outcome']
        );

        $second = $shipments->record($store->id, $order->id, ['reference' => 'SHOP-2', 'lines' => ['0' => 1]], $store->created_by);
        $this->assertSame(OrderShipments::RECORDED, $second['outcome'], json_encode($second));
        $this->assertSame(
            OrderShipments::MOVED,
            $shipments->transition($store->id, $second['shipment_id'], ShipmentState::DISPATCHED, $store->created_by)['outcome']
        );

        $response = $this->orderDetail($store, $shopper, $order);

        /*
         * NO NEW 401 AND NO NEW STATUS CODE. The shipped app force-logs-out on any 401, so this
         * assertion is about every merchant's session and not about a number.
         */
        $this->assertSame(200, $response->getStatusCode(),
            'order-detail answered ' . $response->getStatusCode() . '. Body: '
            . substr((string) $response->getContent(), 0, 300));
        $this->assertSame(1, $response->json('status'),
            'order-detail answered {status: 0}: ' . json_encode($response->json('message')));

        $payload = (array) $response->json('data');

        /* THE PREMISE: this really is the order detail payload. `order_id` is the key
           `order_detail()` publishes the reference under. */
        $this->assertArrayHasKey('order_id', $payload,
            'the payload carries no order reference, so the keys below may not be the order detail');

        foreach (self::ADDED as $key) {
            $this->assertArrayHasKey($key, $payload, sprintf(
                'the storefront order payload has no `%s`. The storefront page, this endpoint and '
                . 'the merchant screen all read `Order::order_detail()`; a key on one and not the '
                . 'other is how two surfaces come to disagree about a shopper\'s parcels.', $key
            ));
        }

        $this->assertCount(2, $payload['customer_shipments'], 'the owner ruling: the shopper sees BOTH shipments');
        $this->assertSame(['SHOP-1', 'SHOP-2'], array_column($payload['customer_shipments'], 'reference'));
        $this->assertSame(3, (int) $payload['customer_shipment_shipped']);
        $this->assertSame(0, (int) $payload['customer_shipment_remaining']);
        $this->assertSame(ShipmentState::ORDER_FULLY_SHIPPED, $payload['customer_shipment_fulfilment']);
        $this->assertContains($payload['customer_shipment_fulfilment'], ShipmentState::ORDER_FULFILMENTS,
            'a fulfilment value outside the published vocabulary reached a client');
        $this->assertNotSame('', trim((string) $payload['customer_shipment_fulfilment_label']));

        /* THE WITHHOLDINGS, on the wire rather than in the service's return value. */
        $body = (string) $response->getContent();
        foreach (['warehouse_id', 'recorded_by', 'reconcil'] as $internal) {
            $this->assertStringNotContainsString($internal, $body,
                $internal . ' reached a shopper over the storefront API');
        }
    }

    public function test_the_payload_shape_does_not_move_when_a_parcel_is_recorded(): void
    {
        /*
         * THE STRONGER CLAIM: a client can be written against this payload BEFORE any merchant has
         * recorded a parcel, and recording one changes no key — only values the client already has
         * to handle. The weaker version (keys appear once parcels exist) is a shape no test running
         * against a fully migrated database could ever have seen go wrong, which is the correction
         * `OrderDetailCarriesTheReturnWindowTest` records making to itself.
         */
        [$store, $shopper, $order] = $this->shopperWithAnOrder();

        $before = array_keys((array) $this->orderDetail($store, $shopper, $order)->json('data'));

        $this->assertGreaterThan(10, count($before),
            'the payload yielded almost no keys, so comparing it against anything is vacuous. Found: '
            . implode(', ', $before));

        foreach (self::ADDED as $key) {
            $this->assertContains($key, $before, "`{$key}` is missing before any parcel exists.");
        }

        $recorded = app(OrderShipments::class)->record($store->id, $order->id, ['lines' => ['0' => 1]], $store->created_by);
        $this->assertSame(OrderShipments::RECORDED, $recorded['outcome'], json_encode($recorded));
        app(OrderShipments::class)->transition($store->id, $recorded['shipment_id'], ShipmentState::DISPATCHED, $store->created_by);

        $after = $this->orderDetail($store, $shopper, $order);

        $this->assertSame(200, $after->getStatusCode());
        $this->assertSame(1, $after->json('status'));
        $this->assertSame($before, array_keys((array) $after->json('data')),
            'the payload gained or lost a key when a parcel was recorded');
    }

    public function test_a_shopper_who_is_not_the_owner_still_gets_the_endpoints_own_refusal_and_no_parcels(): void
    {
        /*
         * THE ORDER OF THE TWO CONTROLS. `resolveViewableOrder()` refuses before the payload is
         * built, so the parcels are not an existence oracle on another shopper's order — and the
         * refusal is the endpoint's OWN envelope (HTTP 200, `status: 0`) rather than a 401, which is
         * what keeps the shipped app signed in.
         */
        [$store, $shopper, $order] = $this->shopperWithAnOrder();

        $recorded = app(OrderShipments::class)->record($store->id, $order->id, ['reference' => 'NOT-YOURS-1', 'lines' => ['0' => 1]], $store->created_by);
        app(OrderShipments::class)->transition($store->id, $recorded['shipment_id'], ShipmentState::DISPATCHED, $store->created_by);

        /* THE PREMISE: the owner really can see it, so the absence below is the refusal. */
        $mine = $this->orderDetail($store, $shopper, $order);
        $this->assertSame(1, $mine->json('status'));
        $this->assertStringContainsString('NOT-YOURS-1', (string) $mine->getContent());

        $stranger = $this->makeCustomer($store->id);

        $response = $this->orderDetail($store, $stranger, $order);

        $this->assertSame(200, $response->getStatusCode(), 'never a 401: the shipped app logs out on one');
        $this->assertSame(0, $response->json('status'));
        $this->assertStringNotContainsString('NOT-YOURS-1', (string) $response->getContent());
    }

    /* ─────────────────────────────────────────────────────────────────────── FIXTURES */

    /** @return array{0: Store, 1: Customer, 2: \App\Models\Order} */
    private function shopperWithAnOrder(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $plan = Plan::forceCreate([
            'name' => 'Shipments Plan ' . uniqid(),
            'price' => 0, 'duration' => 'Unlimited', 'max_stores' => -1,
            'max_products' => -1, 'max_users' => -1, 'themes' => '[]', 'storage_limit' => '-1',
        ]);
        $merchant->plan_id = $plan->id;
        $merchant->save();

        $shopper = $this->makeCustomer($store->id);

        $order = $this->makeOrder($store, [
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'delivered_status' => FulfilmentStateMachine::STATE_CONFIRMED,
            'product_json' => json_encode([[
                'product_id' => 101, 'variant_id' => 0, 'qty' => 3,
                'price' => 10, 'final_price' => 10, 'name' => 'Line A',
            ]]),
        ]);

        return [$store, $shopper, $order];
    }

    private function makeCustomer(int $storeId): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => 'Parcels',
            'email' => 'parcels' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $storeId,
            'status' => 1,
        ]);
    }

    private function orderDetail(Store $store, Customer $shopper, $order)
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $shopper->createToken('storefront')->plainTextToken,
            'Accept' => 'application/json',
        ])->postJson('/api/' . $store->slug . '/order-detail', ['order_id' => $order->id]);
    }
}
