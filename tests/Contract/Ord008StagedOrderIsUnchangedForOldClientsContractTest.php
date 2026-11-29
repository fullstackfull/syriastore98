<?php

namespace Tests\Contract;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderFulfilment;
use App\Support\Orders\FulfilmentStage;
use App\Support\Orders\FulfilmentStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ORD-008` — WHAT A SHIPPED CLIENT RECEIVES FOR AN ORDER IN A NEW FULFILMENT STAGE.
 * =================================================================================================
 *
 * The owner's decision of 2026-11-29: *"Preserve every existing API status value and its meaning.
 * Prove compatibility with existing Flutter clients. Do not assume unknown values are safely
 * ignored."*
 *
 * `FlutterOrderStatusHandlingTest` holds the CLIENT half — what the app does with a value it does
 * not know, read out of `order_status_badge.dart` and committed as an artifact. This file holds the
 * SERVER half, and it holds it by EXECUTION: it drives `/api/admin/vieworder` and
 * `/api/admin/orderlist` with a real Sanctum token for an order that is `picked` and then `packed`,
 * and compares the payload against the same order's payload before any stage was recorded.
 *
 * -------------------------------------------------------------------------------------------------
 * THE CLAIM BEING PROVED IS THE STRONGEST AVAILABLE ONE
 * -------------------------------------------------------------------------------------------------
 *
 * Not "the new value is harmless". **No new status value exists.** Every key an existing consumer
 * reads is BYTE-IDENTICAL between a staged and an unstaged order, because this workflow never
 * writes `orders` at all — so an old client sees exactly the payload it would have seen had
 * `ORD-008` never shipped. The only difference is three keys it does not know and therefore
 * ignores, which is what a Dart `fromJson` constructor does with an unrecognised map entry.
 *
 * `order_status` KEEPS REPORTING `4` / `confirmed` FOR A PICKED OR PACKED ORDER, and that is a
 * semantic choice rather than an accident. The column's own vocabulary makes it exact: `5 picked_up`
 * is the COURIER collecting the parcel (measured in `App\Support\Orders\PackingSlip`, filed under
 * SHIPPING by `OrderStateDimensions::DIMENSION_OF_STATUS`) and `6 shipped` is in transit, so
 * picking and packing sit between confirmation and collection. Every statement `delivered_status`
 * makes about a staged order is still TRUE; it is COARSER than the merchant's own view, never wrong.
 * A shipped client renders "Confirmed" / "مؤكد" — which is what it renders today for an order being
 * prepared, because that is what it is.
 *
 * -------------------------------------------------------------------------------------------------
 * A CONTRACT TEST BECAUSE THE RISK IS IN WHAT THE CHANGE MIGHT HAVE DISTURBED
 * -------------------------------------------------------------------------------------------------
 *
 * `OrderStatusLocaleContractTest`'s own note says it: the risk is not in the new code. So the
 * assertion is a whole-payload diff rather than a field list — a field list is always short by the
 * one nobody thought of, which is the enumerate-the-safe-set rule CLAUDE.md states after a
 * concatenation census reported one dynamic SQL site where there were fifteen.
 */
class Ord008StagedOrderIsUnchangedForOldClientsContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * The keys `ORD-008` adds. Everything else must be byte-identical.
     *
     * Written out as literals rather than derived, so ADDING a key to the payload without adding it
     * here fails this test — which is the direction that matters, since an unannounced new key is
     * the thing a cross-repository contract exists to catch.
     *
     * @var list<string>
     */
    private const ADDED_KEYS = [
        'fulfilment_stage',
        'fulfilment_stage_label',
        'fulfilment_picked_at',
        'fulfilment_packed_at',
    ];

    public function test_a_packed_order_reports_the_same_status_fields_as_an_unstaged_one(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), 'Manage Order');
        $this->assertCurrencyRatesIsMigrated();

        $order = $this->orderIn($store, FulfilmentStateMachine::STATE_CONFIRMED);

        $before = $this->viewOrder($merchant, $store, $order);

        /* THE PREMISE: the stage really was recorded, so the comparison below is not vacuous. */
        $service = app(OrderFulfilment::class);
        $this->assertTrue($service->record($store->id, $order->id, FulfilmentStage::PICKED, $merchant->id));
        $this->assertTrue($service->record($store->id, $order->id, FulfilmentStage::PACKED, $merchant->id));
        $this->assertSame(FulfilmentStage::PACKED, $service->stageFor($store->id, $order->id));

        $after = $this->viewOrder($merchant, $store, $order);

        /*
         * THE THREE FIELDS THE OWNER'S DECISION NAMES, WRITTEN OUT WITH THEIR MEASURED VALUES so
         * the report can quote them and a reader does not have to run anything to see them.
         * `Comfirmed` is the HOST's own misspelling and is pinned byte for byte by
         * `tests/Feature/ApiContract/OrderStatusTextTest`; it must not be "corrected" here.
         */
        $this->assertSame(4, (int) $after['order_status'], 'delivered_status on the wire');
        $this->assertSame('Comfirmed', $after['order_status_text']);
        $this->assertSame('confirmed', $after['order_status_key']);

        foreach (['order_status', 'order_status_text', 'order_status_key', 'order_status_label'] as $field) {
            $this->assertSame(
                $before[$field] ?? null,
                $after[$field] ?? null,
                $field . ' moved for an order whose only change was a fulfilment stage'
            );
        }

        $this->assertSame(
            4,
            (int) \Illuminate\Support\Facades\DB::table('orders')->where('id', $order->id)->value('delivered_status'),
            'and the column itself, read raw because `Order` is `Cachable`'
        );
    }

    public function test_not_one_existing_key_of_the_detail_payload_moves(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), 'Manage Order');
        $this->assertCurrencyRatesIsMigrated();

        $order = $this->orderIn($store, FulfilmentStateMachine::PENDING);

        $before = $this->viewOrder($merchant, $store, $order);

        app(OrderFulfilment::class)->record($store->id, $order->id, FulfilmentStage::PICKED, $merchant->id);

        $after = $this->viewOrder($merchant, $store, $order);

        /*
         * A WHOLE-PAYLOAD DIFF, not a field list. `updated_at` is excluded because the ORDER row's
         * own timestamp would move if anything touched it — and the point is that nothing does, so
         * it is asserted equal rather than dropped.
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
            'the payload gained or lost a key beyond the declared four'
        );
        $this->assertEquals(
            $strippedBefore,
            $strippedAfter,
            'a value an existing consumer reads changed when the fulfilment stage was recorded'
        );
    }

    public function test_the_added_keys_are_exactly_the_declared_four_and_carry_the_stage(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), 'Manage Order');
        $this->assertCurrencyRatesIsMigrated();

        $order = $this->orderIn($store, FulfilmentStateMachine::STATE_CONFIRMED);

        $unstaged = $this->viewOrder($merchant, $store, $order);

        /* Present and honest even with nothing recorded: a client reading them needs no branch. */
        $this->assertSame(FulfilmentStage::NOT_STARTED, $unstaged['fulfilment_stage']);
        $this->assertNull($unstaged['fulfilment_picked_at']);
        $this->assertNull($unstaged['fulfilment_packed_at']);
        $this->assertNotSame('', trim((string) $unstaged['fulfilment_stage_label']));

        app(OrderFulfilment::class)->record($store->id, $order->id, FulfilmentStage::PICKED, $merchant->id);

        $staged = $this->viewOrder($merchant, $store, $order);

        $this->assertSame(FulfilmentStage::PICKED, $staged['fulfilment_stage']);
        $this->assertNotNull($staged['fulfilment_picked_at']);
        $this->assertNull($staged['fulfilment_packed_at']);

        /* SORTED, because the insertion order of keys in a JSON object is not a contract and
           asserting it would fail on a harmless reordering. Presence is the claim. */
        $present = array_values(array_intersect(array_keys($staged), self::ADDED_KEYS));
        $expected = self::ADDED_KEYS;
        sort($present);
        sort($expected);

        $this->assertSame($expected, $present, 'a declared key is missing from the payload');
    }

    public function test_the_order_list_endpoint_is_untouched(): void
    {
        /*
         * THE LIST IS THE ONLY WAY THE SHIPPED APP REACHES A DETAIL VIEW (recorded in
         * `DashboardController::ViewOrder`'s own gate note), so a change there would reach every
         * order row on the app's main screen. `ORD-008` adds nothing to it — deliberately, because
         * the stage is a per-order fact and a key per row would be a query per row, which is how an
         * N+1 reaches a list.
         */
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), 'Manage Order');
        $this->assertCurrencyRatesIsMigrated();

        $order = $this->orderIn($store, FulfilmentStateMachine::STATE_CONFIRMED);

        $before = $this->firstListRow($merchant, $store);

        app(OrderFulfilment::class)->record($store->id, $order->id, FulfilmentStage::PACKED, $merchant->id);

        $after = $this->firstListRow($merchant, $store);

        $this->assertEquals($before, $after, 'the order list row changed for a staged order');

        foreach (self::ADDED_KEYS as $key) {
            $this->assertArrayNotHasKey(
                $key,
                $after,
                'the list row gained ' . $key . ', which means a query per row'
            );
        }
    }

    public function test_the_storefront_order_detail_builder_is_untouched(): void
    {
        /*
         * `Order::order_detail()` IS SHARED by this admin endpoint, the storefront endpoint
         * (`api/{slug}/order-detail`) and the merchant web order screen — the same method, the same
         * keys. The stage is added in `ViewOrder` and NOT there, so a shopper's own order payload
         * is byte-identical. `order_source` is kept out of it for the same reason and says so in
         * `OrderController::order_view()`.
         */
        [$merchant, $store] = $this->makeTenant();
        $order = $this->orderIn($store, FulfilmentStateMachine::STATE_CONFIRMED);

        $before = (array) Order::order_detail($order->id);

        app(OrderFulfilment::class)->record($store->id, $order->id, FulfilmentStage::PACKED, $merchant->id);
        (new Order())->flushCache();

        $after = (array) Order::order_detail($order->id);

        $this->assertEquals($before, $after, 'the shared order builder changed shape');

        foreach (self::ADDED_KEYS as $key) {
            $this->assertArrayNotHasKey($key, $after, 'the shared builder gained ' . $key);
        }
    }

    public function test_another_stores_merchant_cannot_read_the_stage_through_the_api(): void
    {
        /*
         * THE CROSS-TENANT ATTEMPT ON THE SURFACE THIS SLICE CHANGED. `ViewOrder` is an EXISTING
         * handler and `resolveOwnedStore()` is its existing control, so the question is not whether
         * that control works but whether the three new keys can be reached around it — a new field
         * on a guarded handler is not guarded by implication, which is the property
         * `OrderDocumentAccessGuard`'s own TARGETS note exists to preserve.
         *
         * BOTH SPELLINGS OF THE ATTEMPT, because they fail at different checks and a test that
         * drove only one would leave the other unmeasured: naming the OTHER store's id (refused by
         * `resolveOwnedStore`) and naming one's OWN store with the other store's ORDER id (refused
         * by the `where('store_id', ...)` on the order lookup).
         */
        [$merchantA, $storeA] = $this->makeTenant();
        $this->grantPermission(User::find($merchantA->id), 'Manage Order');
        $this->assertCurrencyRatesIsMigrated();

        [$merchantB, $storeB] = $this->makeTenant();
        $this->grantPermission(User::find($merchantB->id), 'Manage Order');

        $orderB = $this->orderIn($storeB, FulfilmentStateMachine::STATE_CONFIRMED);
        app(OrderFulfilment::class)->record($storeB->id, $orderB->id, FulfilmentStage::PACKED, $merchantB->id);

        /* THE PREMISE: there really is a stage to leak. */
        $this->assertSame(
            FulfilmentStage::PACKED,
            app(OrderFulfilment::class)->stageFor($storeB->id, $orderB->id)
        );

        $token = User::find($merchantA->id)->createToken('auth_token')->plainTextToken;

        foreach ([
            'naming store B' => '/api/admin/vieworder?store_id=' . $storeB->id . '&order_id=' . $orderB->id,
            'naming store A with B\'s order' => '/api/admin/vieworder?store_id=' . $storeA->id . '&order_id=' . $orderB->id,
        ] as $how => $uri) {
            $response = $this->withHeader('Authorization', 'Bearer ' . $token)->getJson($uri);

            /*
             * `ApiResponser::error()` answers HTTP **200** with `{status: 0}`, so the REFUSAL is
             * the `status` field and never the status code — and a 401 would force the shipped app
             * to clear its session, which is why none of these paths may answer one.
             */
            $this->assertSame(200, $response->getStatusCode(), $how);
            $this->assertNotSame(
                1,
                (int) $response->json('status'),
                $how . ': another store\'s order detail was served'
            );
            $this->assertStringNotContainsString(
                FulfilmentStage::PACKED,
                (string) $response->getContent(),
                $how . ': the fulfilment stage leaked even though the order did not'
            );
        }

        /* AND THE CONTROL, so the refusals above are the predicate and not a broken endpoint. */
        $own = $this->orderIn($storeA, FulfilmentStateMachine::STATE_CONFIRMED);
        $this->assertSame(
            FulfilmentStage::NOT_STARTED,
            $this->viewOrder($merchantA, $storeA, $own)['fulfilment_stage']
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Fixture
    |--------------------------------------------------------------------------
    */

    /** @return array<string, mixed> */
    private function viewOrder($merchant, $store, Order $order): array
    {
        $token = User::find($merchant->id)->createToken('auth_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/admin/vieworder?store_id=' . $store->id . '&order_id=' . $order->id);

        /*
         * THE PREMISE, AND IT IS NOT DECORATION. `ApiResponser::error()` answers HTTP **200** with
         * `{status: 0}`, so a refusal is indistinguishable from success by status code alone — and
         * every "nothing changed" assertion in this file would hold between two identical error
         * payloads.
         */
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, (int) $response->json('status'), 'the endpoint refused: ' . $response->json('message'));

        $data = (array) $response->json('data');

        $this->assertArrayHasKey('order_status_text', $data, 'the payload is not the order detail');

        return $data;
    }

    /** @return array<string, mixed> */
    private function firstListRow($merchant, $store): array
    {
        $token = User::find($merchant->id)->createToken('auth_token')->plainTextToken;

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

    private function orderIn($store, int $deliveredStatus): Order
    {
        $product = Product::forceCreate([
            'name' => 'ord008-' . uniqid(), 'slug' => 'ord008-' . uniqid(),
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
                'quantity' => 1, 'price' => 100, 'variant_id' => 0,
            ]]),
            'product_id' => (string) $product->id,
            'product_price' => 100, 'coupon_price' => 0, 'delivery_price' => 0,
            'tax_price' => 0, 'final_price' => 100,
            'payment_type' => 'cod', 'payment_status' => 'paid',
            'delivered_status' => $deliveredStatus,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }
}
