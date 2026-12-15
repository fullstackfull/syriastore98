<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Services\OrderShipments;
use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Orders\ShipmentState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-008` — THE **ADMIN API** DOORS THAT RECORD A PARCEL AND MOVE ITS STATE.
 * =================================================================================================
 *
 * The owner's ruling of 2026-12-05 asks for *"the intended merchant-facing workflow and Flutter
 * parity where required by the original plan"*. `MASTER-PRODUCT-PLAN-v1.0-BASE.md` §04-D lists
 * «شحنات جزئية ومستودعات متعددة» and «بيانات تتبع وتكلفة وناقل لكل شحنة عند الحاجة» — partial
 * shipments, and per-parcel carrier and tracking data — and the plan's own phase table gives Flutter
 * as «تكامل تدريجي مع قدرات 03–05 عند الحاجة»: progressive integration with the later phases'
 * capabilities AS NEEDED. It is needed here for the reason owner ruling `J57` states and
 * `P04-COD-01` cites: a web-only door would tell a merchant standing in their warehouse with a phone
 * to record the parcel in an app with nowhere to record it.
 *
 * -------------------------------------------------------------------------------------------------
 * TWO ROUTES, ADDITIVE, BESIDE `update-status` AND NOT INSIDE IT
 * -------------------------------------------------------------------------------------------------
 *
 * `ORD-008`'s precedent in its own words: that handler writes `orders.delivered_status` and its
 * switch stamps dates, restocks a cancellation and reverses a wallet entitlement, while these write
 * `order_shipments` / `order_shipment_lines` and **never touch `orders` at all**. Recording a parcel
 * and moving a parcel are two different writes with two different refusal sets, so they are two
 * routes rather than one with a mode flag.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY REFUSAL IS KEYED ON ITS REASON, AND NEVER A 401
 * -------------------------------------------------------------------------------------------------
 *
 * `ApiResponser::error()` answers HTTP **200** with `{status: 0}`, so on this surface a status code
 * tells almost nothing apart. Each case below keys on the SENTENCE, which is what distinguishes a
 * missing order from an over-ship from an uninstalled migration. And the shipped app force-clears
 * its session on any 401 (`network.dart`'s `case 401:` calls `onUnauthorized()`), so a 401 here
 * would sign a merchant out of the whole app for pressing a button they were not allowed to press:
 * asserted on every refusal that is not the middleware's own missing-token answer.
 *
 * THE THREE PRINCIPALS A `custom.auth` DOOR REALLY ADMITS are all driven — a `Customer` and a
 * `DeliveryBoy` token PASS the middleware while `Auth::user()` (the `web` guard) stays null, and
 * CLAUDE.md is explicit that *a customer-token probe cannot test the trap* on its own.
 */
class Inv008ShipmentApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const RECORD = '/api/admin/orders/shipment';
    private const MOVE = '/api/admin/orders/shipment-state';

    /*
    |--------------------------------------------------------------------------
    | The routes are really there, really guarded, and really additive
    |--------------------------------------------------------------------------
    */

    public function test_both_routes_exist_under_the_admin_prefix_with_the_api_middleware(): void
    {
        /*
         * CLAUDE.md: *later route declarations REPLACE earlier ones for the same method+URI,
         * silently dropping the earlier middleware*, so the route FILE and the dispatcher's table
         * can disagree. This reads the BOOTED table and keys on the ACTION.
         */
        foreach ([
            'api/admin/orders/shipment' => 'recordOrderShipment',
            'api/admin/orders/shipment-state' => 'updateOrderShipmentState',
        ] as $uri => $method) {
            $route = collect(RouteFacade::getRoutes()->getRoutes())->first(
                fn ($candidate) => $candidate->uri() === $uri
            );

            $this->assertNotNull($route, "the admin API has no {$uri} route, so no client can use it");
            $this->assertSame(
                \App\Http\Controllers\Api\DashboardController::class . '@' . $method,
                $route->getActionName()
            );
            $this->assertContains('POST', $route->methods());

            foreach (['custom.auth', 'AdminApiLog'] as $expected) {
                $this->assertContains(
                    $expected,
                    $route->gatherMiddleware(),
                    "{$uri} lost `{$expected}`, which every sibling admin API route carries"
                );
            }
        }
    }

    public function test_an_anonymous_call_is_refused_by_the_middleware_and_writes_nothing(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->orderIn($store);

        $response = $this->postJson(self::RECORD, [
            'order_id' => $order->id,
            'lines' => ['0' => 1],
        ]);

        /*
         * 401 IS CORRECT **HERE AND ONLY HERE**: it is `custom.auth`'s own answer for a missing
         * token on every admin route, and a forced logout is the right response to no token at all.
         * What must never answer 401 is an AUTHORIZATION refusal, which is a valid session being
         * told no.
         */
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(0, DB::table(OrderShipments::TABLE)->count());
    }

    /*
    |--------------------------------------------------------------------------
    | The workflow a merchant can actually perform from the app
    |--------------------------------------------------------------------------
    */

    public function test_the_owning_merchant_records_two_parcels_and_walks_one_to_delivered(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $order = $this->orderIn($store);

        $before = $this->rawOrderRow($order->id);

        $first = $this->asUser($merchant)->postJson(self::RECORD, [
            'order_id' => $order->id,
            'lines' => ['0' => 2],
            'carrier' => 'Syria Post',
            'tracking_number' => 'TRK-1',
        ]);

        $this->assertSame(200, $first->getStatusCode());
        $this->assertSame(1, (int) $first->json('status'), 'refused: ' . $first->json('data.message'));
        $this->assertSame(ShipmentState::DRAFT, $first->json('data.shipment.state'));
        $this->assertSame(ShipmentState::ORDER_PARTIALLY_SHIPPED, $first->json('data.shipment_fulfilment'));
        $this->assertSame(1, (int) $first->json('data.shipment_remaining'));

        $shipmentId = (int) $first->json('data.shipment.id');
        $this->assertGreaterThan(0, $shipmentId);

        /* THE SECOND PARCEL takes the last unit, so the order becomes fully shipped. */
        $second = $this->asUser($merchant)->postJson(self::RECORD, [
            'order_id' => $order->id,
            'lines' => ['0' => 1],
        ]);

        $this->assertSame(1, (int) $second->json('status'), 'refused: ' . $second->json('data.message'));
        $this->assertSame(ShipmentState::ORDER_FULLY_SHIPPED, $second->json('data.shipment_fulfilment'));
        $this->assertSame(0, (int) $second->json('data.shipment_remaining'));

        /* AND THE STATE MOVES, one legal step at a time. */
        foreach ([ShipmentState::DISPATCHED, ShipmentState::DELIVERED] as $target) {
            $moved = $this->asUser($merchant)->postJson(self::MOVE, [
                'order_id' => $order->id,
                'shipment_id' => $shipmentId,
                'state' => $target,
            ]);

            $this->assertSame(200, $moved->getStatusCode());
            $this->assertSame(1, (int) $moved->json('status'), 'refused: ' . $moved->json('data.message'));
            $this->assertSame($target, $moved->json('data.shipment.state'));
            $this->assertNotSame('', trim((string) $moved->json('data.shipment.state_label')));
        }

        /*
         * THE WHOLE COMPATIBILITY ARGUMENT, MEASURED ON THE ROW ITSELF. Two parcels, two state
         * moves, and not one byte of `orders` changed — `updated_at` included. Read through the
         * query builder because `Order` is `Cachable` and CLAUDE.md records three measured false
         * readings from a stale cached row.
         */
        $this->assertEquals(
            $before,
            $this->rawOrderRow($order->id),
            'the order row changed, which is the one thing this workflow must never do'
        );
    }

    public function test_the_response_says_the_order_status_did_not_move(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $order = $this->orderIn($store);

        $body = (array) $this->asUser($merchant)->postJson(self::RECORD, [
            'order_id' => $order->id,
            'lines' => ['0' => 1],
        ])->json('data');

        /*
         * SAID OUT LOUD ON THE WIRE, the position `ORD-008`'s endpoint took: a client that recorded
         * a parcel and was told nothing about the order status is how the two representations get
         * confused for each other — and `delivered_status` is what the shipped app renders its badge
         * from.
         */
        $this->assertSame(FulfilmentStateMachine::STATE_CONFIRMED, (int) $body['order_status']);
        $this->assertSame('confirmed', $body['order_status_key']);
        $this->assertSame(ShipmentState::RECONCILED_AGREES, $body['shipment_reconciliation']);
        $this->assertNotSame('', trim((string) $body['message']));
    }

    public function test_an_over_ship_is_refused_with_its_own_sentence_and_writes_nothing(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $order = $this->orderIn($store);

        $response = $this->asUser($merchant)->postJson(self::RECORD, [
            'order_id' => $order->id,
            'lines' => ['0' => 4],   // the order has 3
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotSame(401, $response->getStatusCode());
        $this->assertSame(0, (int) $response->json('status'));
        $this->assertSame(
            __('That is more than this order has left to ship. Nothing was recorded.'),
            $response->json('data.message'),
            'the over-ship refusal does not carry its own sentence, so the app cannot say why'
        );
        $this->assertSame(0, DB::table(OrderShipments::TABLE)->count());
        $this->assertSame(0, DB::table(OrderShipments::LINES)->count());
    }

    public function test_an_illegal_state_move_is_refused_in_the_machines_own_words(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $order = $this->orderIn($store);

        $shipmentId = (int) $this->asUser($merchant)->postJson(self::RECORD, [
            'order_id' => $order->id,
            'lines' => ['0' => 1],
        ])->json('data.shipment.id');

        $response = $this->asUser($merchant)->postJson(self::MOVE, [
            'order_id' => $order->id,
            'shipment_id' => $shipmentId,
            'state' => ShipmentState::DELIVERED,   // from draft, which is not adjacent
        ]);

        $this->assertSame(0, (int) $response->json('status'));
        $this->assertSame(
            ShipmentState::refusalFor(ShipmentState::DRAFT, ShipmentState::DELIVERED),
            $response->json('data.message'),
            'the API worded the refusal itself instead of using the machine\'s sentence, so the '
            . 'screen and the app can now say different things about one rule'
        );
        $this->assertSame(
            ShipmentState::DRAFT,
            DB::table(OrderShipments::TABLE)->where('id', $shipmentId)->value('state')
        );
    }

    public function test_a_parcel_of_another_order_is_not_found_on_this_one(): void
    {
        /*
         * WITHIN ONE STORE, so nothing leaks — what breaks is the AUDIT TRAIL, which would name the
         * wrong order. The same check the web door carries, and it was found there by reading the
         * handler rather than by a failing test.
         */
        [$merchant, $store] = $this->permittedTenant();
        $orderA = $this->orderIn($store);
        $orderB = $this->orderIn($store);

        $shipmentOfB = (int) $this->asUser($merchant)->postJson(self::RECORD, [
            'order_id' => $orderB->id,
            'lines' => ['0' => 1],
        ])->json('data.shipment.id');

        $response = $this->asUser($merchant)->postJson(self::MOVE, [
            'order_id' => $orderA->id,
            'shipment_id' => $shipmentOfB,
            'state' => ShipmentState::DISPATCHED,
        ]);

        $this->assertSame(0, (int) $response->json('status'));
        $this->assertSame(__('That shipment was not found on this order.'), $response->json('data.message'));
        $this->assertSame(
            ShipmentState::DRAFT,
            DB::table(OrderShipments::TABLE)->where('id', $shipmentOfB)->value('state')
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Who is refused
    |--------------------------------------------------------------------------
    */

    public function test_another_stores_merchant_is_refused_with_403_and_not_a_401(): void
    {
        [, $storeA] = $this->permittedTenant();
        [$merchantB] = $this->permittedTenant();

        $order = $this->orderIn($storeA);

        foreach ([
            self::RECORD => ['order_id' => $order->id, 'lines' => ['0' => 1]],
            self::MOVE => ['order_id' => $order->id, 'shipment_id' => 1, 'state' => ShipmentState::DISPATCHED],
        ] as $uri => $payload) {
            $response = $this->asUser($merchantB)->postJson($uri, $payload);

            $this->assertSame(403, $response->getStatusCode(), $uri);
            $this->assertNotSame(401, $response->getStatusCode(), $uri . ': a 401 force-logs-out the app');
        }

        $this->assertSame(0, DB::table(OrderShipments::TABLE)->count());
    }

    public function test_a_staff_member_without_manage_order_is_refused(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $staff = $this->makeStaff(User::find($merchant->id), ['current_store' => $store->id]);

        $order = $this->orderIn($store);

        $response = $this->asUser(User::find($staff->id))->postJson(self::RECORD, [
            'order_id' => $order->id,
            'lines' => ['0' => 1],
        ]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(0, DB::table(OrderShipments::TABLE)->count());

        /*
         * THE SAME VERDICT AT THE STATE DOOR, and the reason this case can be declared for BOTH
         * `orders/shipment` and `orders/shipment-state` in `AdminApiCensusVerdictCoverageGateTest`.
         * Without this half that declaration would redirect a reader to a case that never sends a
         * request to the door it is vouching for, which is the exemption-in-disguise that gate's
         * own failure message forbids -- and the gate CANNOT catch it, because it checks only that
         * the FILE names the path, not that the named method drives it.
         *
         * THE PARCEL ID IS DELIBERATELY ONE THAT DOES NOT EXIST, and that is what makes the
         * assertion say something: `shipmentGate()` refuses on the policy BEFORE
         * `updateOrderShipmentState` looks a parcel up, and the two refusals have different
         * signatures -- 403 with `status: 'error'` from `orderPermissionDenied()`, against HTTP 200
         * with `status: 0` and "That shipment was not found on this order." from the lookup. So a
         * 403 here proves the permission check ran FIRST. A status code shared by both branches
         * could not have told them apart.
         */
        $move = $this->asUser(User::find($staff->id))->postJson(self::MOVE, [
            'order_id' => $order->id,
            'shipment_id' => 1,
            'state' => ShipmentState::DISPATCHED,
        ]);

        $this->assertSame(403, $move->getStatusCode(),
            'an unpermissioned staff member reached the shipment state machine');
        $this->assertSame(0, DB::table(OrderShipments::TABLE)->count());
    }

    public function test_a_shopper_token_passes_the_middleware_and_is_still_refused(): void
    {
        /*
         * THE MOST PRODUCTIVE PATTERN IN THIS CODEBASE, driven. `custom.auth` logs a `Customer`
         * token's owner into the `customers` guard, so the middleware ADMITS it while `Auth::user()`
         * stays null. A handler reading `auth()->id()` for attribution and asking the policy nothing
         * would have let a shopper of this very store ship its parcels.
         */
        [, $store] = $this->permittedTenant();
        $order = $this->orderIn($store);

        $customer = Customer::forceCreate([
            'first_name' => 'Parcel', 'last_name' => 'Buyer',
            'email' => 'buyer-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'), 'store_id' => $store->id,
        ]);

        $response = $this->withHeader(
            'Authorization',
            'Bearer ' . $customer->createToken('auth_token')->plainTextToken
        )->postJson(self::RECORD, ['order_id' => $order->id, 'lines' => ['0' => 1]]);

        $this->assertNotSame(1, (int) $response->json('status'), 'a shopper recorded a shipment');
        $this->assertNotSame(401, $response->getStatusCode(), 'a 401 force-logs-out the shipped app');
        $this->assertSame(0, DB::table(OrderShipments::TABLE)->count());

        /*
         * AND THE SAME TRAP AT THE STATE DOOR. 403 rather than merely "not success": that status
         * belongs to `orderPermissionDenied()` alone, so it names the principal check in
         * `shipmentGate()` as the thing that refused, not the parcel lookup beneath it.
         */
        $move = $this->withHeader(
            'Authorization',
            'Bearer ' . $customer->createToken('auth_token')->plainTextToken
        )->postJson(self::MOVE, [
            'order_id' => $order->id,
            'shipment_id' => 1,
            'state' => ShipmentState::DISPATCHED,
        ]);

        $this->assertSame(403, $move->getStatusCode(), 'a shopper reached the state machine');
        $this->assertNotSame(401, $move->getStatusCode(), 'a 401 force-logs-out the shipped app');
        $this->assertSame(0, DB::table(OrderShipments::TABLE)->count());
    }

    public function test_a_delivery_driver_token_passes_the_middleware_and_is_still_refused(): void
    {
        /*
         * THE SECOND HALF OF THE SAME TRAP, and it is the one that matters most here: a driver is
         * exactly the principal somebody would expect to be allowed to mark a parcel dispatched, so
         * a handler written from intuition would have admitted them. `OrderPolicy::updateStatus` is
         * type-hinted `User`, so a driver is never its actor — the refusal has to come from this
         * handler establishing that there IS a `User` first.
         */
        [, $store] = $this->permittedTenant();
        $order = $this->orderIn($store);

        $driver = DeliveryBoy::forceCreate([
            'name' => 'Driver', 'email' => 'driver-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'), 'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        $order->deliveryboy_id = $driver->id;
        $order->save();

        $response = $this->withHeader(
            'Authorization',
            'Bearer ' . $driver->createToken('auth_token')->plainTextToken
        )->postJson(self::RECORD, ['order_id' => $order->id, 'lines' => ['0' => 1]]);

        $this->assertNotSame(1, (int) $response->json('status'), 'a driver recorded a shipment');
        $this->assertNotSame(401, $response->getStatusCode());
        $this->assertSame(0, DB::table(OrderShipments::TABLE)->count());

        /*
         * AND AT THE STATE DOOR, which is the one a courier would actually be reaching for: this
         * driver is ASSIGNED to this very order, so nothing about the fixture makes the refusal
         * easy. `custom.auth` logs a `DeliveryBoy` into the `deliveryboy` guard, while
         * `shipmentGate()` reads `\Auth::user()` -- the DEFAULT guard -- so the principal is null
         * and the `instanceof User` check refuses before `Order::find()` runs.
         *
         * `J21CourierReturnDoorCensusTest` counts both of these routes in its driver-reachable safe
         * set and cites THIS case for the reading behind the count, so the citation has to be true
         * of both doors rather than of one.
         */
        $move = $this->withHeader(
            'Authorization',
            'Bearer ' . $driver->createToken('auth_token')->plainTextToken
        )->postJson(self::MOVE, [
            'order_id' => $order->id,
            'shipment_id' => 1,
            'state' => ShipmentState::DISPATCHED,
        ]);

        $this->assertSame(403, $move->getStatusCode(), 'a driver reached the state machine');
        $this->assertNotSame(401, $move->getStatusCode(), 'a 401 force-logs-out the shipped app');
        $this->assertSame(0, DB::table(OrderShipments::TABLE)->count());
    }

    /*
    |--------------------------------------------------------------------------
    | The honest answers
    |--------------------------------------------------------------------------
    */

    public function test_a_missing_order_is_refused_with_the_envelope_its_siblings_use(): void
    {
        [$merchant] = $this->permittedTenant();

        $response = $this->asUser($merchant)->postJson(self::RECORD, [
            'order_id' => 999999,
            'lines' => ['0' => 1],
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, (int) $response->json('status'));
        $this->assertSame(__('Order not found!'), $response->json('data.message'));
    }

    public function test_a_request_with_no_order_id_is_refused_by_the_validator(): void
    {
        [$merchant] = $this->permittedTenant();

        $response = $this->asUser($merchant)->postJson(self::MOVE, ['state' => ShipmentState::DISPATCHED]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, (int) $response->json('status'));
        $this->assertNotSame('', trim((string) $response->json('data.message')));
    }

    public function test_the_door_says_so_when_the_tables_are_not_installed(): void
    {
        /*
         * THE BRANCH EVERY PRODUCTION CALL TAKES TODAY, because the migrations are development and
         * test only until an owner authorises them. It must carry a readable reason rather than a
         * 500 from a missing table.
         */
        [$merchant, $store] = $this->permittedTenant();
        $order = $this->orderIn($store);

        Schema::drop(OrderShipments::LINES);
        Schema::drop(OrderShipments::TABLE);
        $this->assertFalse(OrderShipments::available());

        $response = $this->asUser($merchant)->postJson(self::RECORD, [
            'order_id' => $order->id,
            'lines' => ['0' => 1],
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, (int) $response->json('status'));
        $this->assertSame(
            __('Shipments are not available on this installation yet.'),
            $response->json('data.message')
        );
    }

    public function test_the_parcel_is_filed_under_the_orders_store_and_attributed_to_the_actor(): void
    {
        /*
         * THE P1-SEC-71 SHAPE, PINNED. The platform operator's own `current_store` is their own
         * store while the order belongs to the merchant's. A door taking the store from
         * `getCurrentStore()` — or from request input, which CLAUDE.md records as having produced
         * four separate defects because it only compares the caller's own two values — would file
         * the parcel under a store it is not in, and every later read (keyed on the ORDER's store)
         * would report nothing shipped while the rows existed.
         */
        [, $merchantStore] = $this->makeTenant();
        $operator = $this->operatorWithOwnStore();

        $order = $this->orderIn($merchantStore);

        $response = $this->asUser($operator)->postJson(self::RECORD, [
            'order_id' => $order->id,
            'lines' => ['0' => 1],
        ]);

        $this->assertSame(1, (int) $response->json('status'), 'refused: ' . $response->json('data.message'));

        $row = DB::table(OrderShipments::TABLE)->where('order_id', $order->id)->first();

        $this->assertNotNull($row);
        $this->assertSame((int) $merchantStore->id, (int) $row->store_id, 'filed under the ORDER\'s store');
        $this->assertNotSame((int) $operator->current_store, (int) $row->store_id);
        $this->assertSame((int) $operator->id, (int) $row->recorded_by);

        $line = DB::table(OrderShipments::LINES)->where('shipment_id', $row->id)->first();
        $this->assertSame((int) $merchantStore->id, (int) $line->store_id);
    }

    /**
     * A `store_id` IN THE REQUEST BODY IS IGNORED, NOT OBEYED.
     *
     * ADDED BECAUSE THE MUTATION ROSTER FOUND NOTHING MEASURING IT. The case above proves the
     * parcel is filed under the ORDER's store, but it sends no `store_id` at all — so a handler
     * that read `$request->input('store_id', $order->store_id)` would pass it, the default being
     * the right answer. `mutate-inv008-shipments.py` inserted exactly that line and the suite
     * stayed green.
     *
     * THE DEFECT CLASS IS NAMED IN THIS PROJECT'S OWN INSTRUCTIONS: *"a tenant predicate built
     * from caller-supplied input is not a tenant check — it only compares the caller's own two
     * values"*, recorded as having produced four separate defects. A test that never SENDS the
     * hostile key cannot tell a handler that ignores it from one that happens to default to the
     * same value.
     *
     * THE PRINCIPAL HERE IS THE OPERATOR, deliberately: they are the one caller the policy admits
     * against another store's order, so they are the only principal for whom an obeyed `store_id`
     * would be accepted rather than refused earlier for some other reason.
     */
    public function test_a_store_id_in_the_request_body_does_not_move_the_parcel(): void
    {
        [, $merchantStore] = $this->makeTenant();
        $operator = $this->operatorWithOwnStore();

        $order = $this->orderIn($merchantStore);

        $hostile = (int) $operator->current_store;
        $this->assertNotSame($hostile, (int) $merchantStore->id, 'the premise: the two stores differ');

        $response = $this->asUser($operator)->postJson(self::RECORD, [
            'order_id' => $order->id,
            'lines' => ['0' => 1],
            // THE HOSTILE KEY, named after the column it would move.
            'store_id' => $hostile,
        ]);

        $this->assertSame(1, (int) $response->json('status'), 'refused: ' . $response->json('data.message'));

        $row = DB::table(OrderShipments::TABLE)->where('order_id', $order->id)->first();

        $this->assertNotNull($row);
        $this->assertSame(
            (int) $merchantStore->id,
            (int) $row->store_id,
            'the request body moved the parcel into another store, which is the tenant predicate '
            . 'built from caller input that this codebase has produced four times'
        );

        $line = DB::table(OrderShipments::LINES)->where('shipment_id', $row->id)->first();
        $this->assertSame((int) $merchantStore->id, (int) $line->store_id);

        // AND THE ORDER'S OWN STORE STILL READS IT, which is what the mis-filing would have broken:
        // every later read is keyed on the ORDER's store, so the rows would exist and report
        // nothing shipped.
        $this->assertCount(
            1,
            app(OrderShipments::class)->forOrder((int) $merchantStore->id, (int) $order->id)
        );
    }

    public function test_what_the_api_records_is_what_vieworder_reports(): void
    {
        /*
         * THE TWO HALVES MEET. A client reads the parcels and the remaining units from `vieworder`
         * and writes through these two doors, so if they disagreed about the store a parcel is filed
         * under, a merchant would press a button, get a success, and watch the screen reload
         * unchanged. That is the P1-SEC-71 shape again, this time across two handlers.
         */
        [$merchant, $store] = $this->permittedTenant();
        $this->assertCurrencyRatesIsMigrated();
        $order = $this->orderIn($store);

        $before = $this->viewOrder($merchant, $store, $order);

        $this->assertSame(ShipmentState::ORDER_UNSHIPPED, $before['shipment_fulfilment']);
        $this->assertSame([], $before['shipments'], 'the premise: nothing is recorded yet');
        $this->assertSame(3, (int) ($before['shipment_lines'][0]['remaining'] ?? -1));

        $this->asUser($merchant)->postJson(self::RECORD, [
            'order_id' => $order->id,
            'lines' => ['0' => 2],
            'carrier' => 'Syria Post',
        ])->assertStatus(200);

        $after = $this->viewOrder($merchant, $store, $order);

        $this->assertSame(ShipmentState::ORDER_PARTIALLY_SHIPPED, $after['shipment_fulfilment']);
        $this->assertNotSame('', trim((string) $after['shipment_fulfilment_label']));
        $this->assertCount(1, $after['shipments']);
        $this->assertSame(ShipmentState::DRAFT, $after['shipments'][0]['state']);
        $this->assertSame('Syria Post', $after['shipments'][0]['carrier']);
        $this->assertSame(2, (int) $after['shipments'][0]['lines'][0]['quantity']);
        $this->assertSame(1, (int) $after['shipment_lines'][0]['remaining']);
        $this->assertSame(ShipmentState::RECONCILED_AGREES, $after['shipment_reconciliation']);
    }

    public function test_another_stores_merchant_cannot_read_the_parcels_through_vieworder(): void
    {
        /*
         * A NEW FIELD ON A GUARDED HANDLER IS NOT GUARDED BY IMPLICATION — the property
         * `OrderDocumentAccessGuard`'s own TARGETS note exists to preserve. Both spellings of the
         * attempt, because they fail at different checks.
         */
        [$merchantA, $storeA] = $this->permittedTenant();
        [$merchantB, $storeB] = $this->permittedTenant();
        $this->assertCurrencyRatesIsMigrated();

        $orderB = $this->orderIn($storeB);

        $this->asUser($merchantB)->postJson(self::RECORD, [
            'order_id' => $orderB->id,
            'lines' => ['0' => 1],
            'reference' => 'B-SECRET-1',
        ])->assertStatus(200);

        /* THE PREMISE: there really is a parcel to leak. */
        $this->assertSame(1, DB::table(OrderShipments::TABLE)->where('store_id', $storeB->id)->count());

        foreach ([
            'naming store B' => '/api/admin/vieworder?store_id=' . $storeB->id . '&order_id=' . $orderB->id,
            'naming store A with B\'s order' => '/api/admin/vieworder?store_id=' . $storeA->id . '&order_id=' . $orderB->id,
        ] as $how => $uri) {
            $response = $this->asUser($merchantA)->getJson($uri);

            $this->assertSame(200, $response->getStatusCode(), $how);
            $this->assertNotSame(1, (int) $response->json('status'), $how);
            $this->assertStringNotContainsString(
                'B-SECRET-1',
                (string) $response->getContent(),
                $how . ': the parcel leaked even though the order did not'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Fixture
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: Store} */
    private function permittedTenant(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), 'Manage Order');

        return [User::find($merchant->id), $store];
    }

    private function operatorWithOwnStore(): User
    {
        $operator = $this->makePlatformAdmin();
        $store = $this->makeStore($operator);
        $operator->current_store = $store->id;
        $operator->save();

        return User::find($operator->id);
    }

    private function asUser(User $user)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $user->createToken('auth_token')->plainTextToken
        );
    }

    /** @return array<string, mixed> */
    private function viewOrder(User $merchant, Store $store, Order $order): array
    {
        $response = $this->asUser($merchant)
            ->getJson('/api/admin/vieworder?store_id=' . $store->id . '&order_id=' . $order->id);

        $this->assertSame(
            1,
            (int) $response->json('status'),
            'vieworder refused: ' . $response->json('data.message')
        );

        return (array) $response->json('data');
    }

    /** @return array<string, mixed> */
    private function rawOrderRow($orderId): array
    {
        return (array) DB::table('orders')->where('id', $orderId)->first();
    }

    /** A three-unit order of one line, confirmed, so a partial shipment is possible. */
    private function orderIn(Store $store): Order
    {
        return $this->makeOrder($store, [
            'delivered_status' => FulfilmentStateMachine::STATE_CONFIRMED,
            'payment_status' => 'Paid',
            'product_json' => json_encode([[
                'product_id' => 501,
                'variant_id' => 0,
                'name' => 'Shipped line',
                'quantity' => 3,
                'price' => 100,
            ]]),
        ]);
    }
}
