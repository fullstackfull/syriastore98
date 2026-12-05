<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderShipmentController;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderShipments;
use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Orders\ShipmentState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

/**
 * `INV-008` — THE MERCHANT DISPATCH DOOR: WHO MAY RECORD A PARCEL, AND THE JOURNEY END TO END.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * DRIVEN THROUGH THE HANDLER AND NOT ONLY THE ROUTE, AND THAT IS NOT A SHORTCUT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * CLAUDE.md: *A HANDLER-LEVEL CHECK BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE TO AN HTTP
 * TEST* — the middleware answers first and the handler is never reached, so the route refuses
 * whether or not the handler checks anything. `PlanController::planDisable` ADMITTED a `Customer`
 * typed `super admin` behind a gate whose HTTP tests were green (`GAP-307`), twice independently.
 * The authorization here is `$actor->can('updateStatus', $order)` **inside** the handler, so these
 * cases call the handler.
 *
 * **AND EVERY REFUSAL IS KEYED ON ITS REASON.** Both handlers answer `redirect()->back()`, so a
 * missing order, a refused caller and an over-ship are the same HTTP 302 and opposite facts —
 * CLAUDE.md's rule, and the measured cost of breaking it. Each case asserts the flashed SENTENCE.
 */
class Inv008ShipmentDoorTest extends TestCase
{
    use RefreshDatabase;

    private const STORE_A = 61;
    private const STORE_B = 62;

    private const MERCHANT_A = 701;
    private const MERCHANT_B = 702;
    private const OPERATOR = 703;
    private const UNPERMITTED_STAFF = 704;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedPrincipals();
    }

    /* ─────────────────────────────────────────────────────────────────── THE ROUTE PREMISE */

    public function test_both_doors_are_declared_with_the_middleware_their_siblings_carry(): void
    {
        /*
         * READ FROM THE BOOTED ROUTE TABLE AND KEYED ON THE ACTION. CLAUDE.md: *later route
         * declarations REPLACE earlier ones for the same method+URI, silently dropping the earlier
         * middleware*, so the route files and the dispatcher's table can disagree — and a census
         * keyed on a URI's spelling is always short by one.
         */
        foreach ([
            'order.shipment.store' => OrderShipmentController::class . '@store',
            'order.shipment.state' => OrderShipmentController::class . '@transition',
        ] as $name => $action) {
            $route = RouteFacade::getRoutes()->getByName($name);

            $this->assertNotNull($route, $name . ' has no named route, so no screen can post to it');
            $this->assertSame($action, $route->getActionName());
            $this->assertContains('POST', $route->methods());

            foreach (['web', 'auth', 'themelanguage'] as $expected) {
                $this->assertContains(
                    $expected,
                    $route->gatherMiddleware(),
                    $name . ' lost `' . $expected . '`, which its sibling order doors carry'
                );
            }
        }
    }

    /* ────────────────────────────────────────────────── THE JOURNEY, END TO END, AS A MERCHANT */

    public function test_the_owning_merchant_ships_an_order_in_two_parcels_and_the_order_follows(): void
    {
        $this->actAs(self::MERCHANT_A);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        /* (1) Two of the three-unit line go out. */
        $this->assertFlash(
            'success',
            'Shipment SH-' . $order->id . '-1 recorded.',
            $this->callStore($order, ['0' => 2])
        );

        $answer = app(OrderShipments::class)->remainingFor(self::STORE_A, $order->id);
        $this->assertSame(ShipmentState::ORDER_PARTIALLY_SHIPPED, $answer['fulfilment']);
        $this->assertSame(3, $answer['remaining']);

        /* (2) The merchant hands it to the courier, then the courier delivers it. */
        $shipment = app(OrderShipments::class)->forOrder(self::STORE_A, $order->id)[0];

        $this->assertFlash('success', null, $this->callTransition($order, $shipment->id, ShipmentState::DISPATCHED));
        $this->assertFlash('success', null, $this->callTransition($order, $shipment->id, ShipmentState::DELIVERED));

        $this->assertSame(
            ShipmentState::DELIVERED,
            DB::table(OrderShipments::TABLE)->where('id', $shipment->id)->value('state')
        );

        /* (3) The rest goes out in a second parcel and the order reads fully shipped. */
        $this->assertFlash('success', null, $this->callStore($order, ['0' => 1, '1' => 2], ['reference' => 'WAYBILL-77']));

        $answer = app(OrderShipments::class)->remainingFor(self::STORE_A, $order->id);
        $this->assertSame(ShipmentState::ORDER_FULLY_SHIPPED, $answer['fulfilment']);
        $this->assertSame(0, $answer['remaining']);

        /* (4) AND THE ORDER ITSELF NEVER MOVED. Read raw: `Order` is `Cachable`. */
        $this->assertSame(
            FulfilmentStateMachine::STATE_CONFIRMED,
            (int) DB::table('orders')->where('id', $order->id)->value('delivered_status'),
            'two parcels, three state moves, and `delivered_status` has not moved once'
        );
    }

    public function test_the_platform_operator_may_record_a_shipment_on_another_stores_order(): void
    {
        /*
         * THE OPERATOR LIMB, AND IT IS FIRST IN THE POLICY FOR A MEASURED REASON. `OrderPolicy::allow()`
         * records that running `isAbleTo()` ahead of the platform-admin check *"locked the operator
         * out of updatePaymentStatus, updateStatus, assign and delete entirely"*, because on a
         * database built from source no role holds `Manage Order`. This operator holds NO role, which
         * is what makes the case able to fail.
         */
        $this->actAs(self::OPERATOR);
        $order = $this->makeOrder(self::STORE_B, FulfilmentStateMachine::STATE_CONFIRMED);

        $this->assertFlash('success', null, $this->callStore($order, ['0' => 1]));

        $this->assertSame(
            self::STORE_B,
            (int) DB::table(OrderShipments::TABLE)->where('order_id', $order->id)->value('store_id'),
            'the parcel is stamped with the ORDER\'s store and not the operator\'s own, which is '
            . 'what `getCurrentStore()` would have given'
        );
    }

    /* ────────────────────────────────────────────────────────────── WHO IS REFUSED, AND WHY */

    public function test_another_stores_merchant_is_refused_in_both_directions(): void
    {
        $orderA = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);
        $orderB = $this->makeOrder(self::STORE_B, FulfilmentStateMachine::STATE_CONFIRMED);

        $this->actAs(self::MERCHANT_B);
        $this->assertFlash('error', 'Permission denied.', $this->callStore($orderA, ['0' => 1]));

        $this->actAs(self::MERCHANT_A);
        $this->assertFlash('error', 'Permission denied.', $this->callStore($orderB, ['0' => 1]));

        $this->assertSame(
            0,
            DB::table(OrderShipments::TABLE)->count(),
            'neither attempt recorded anything'
        );
    }

    public function test_a_staff_member_holding_no_permission_is_refused(): void
    {
        $this->actAs(self::UNPERMITTED_STAFF);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $this->assertFlash('error', 'Permission denied.', $this->callStore($order, ['0' => 1]));
        $this->assertSame(0, DB::table(OrderShipments::TABLE)->count());
    }

    public function test_a_missing_order_is_refused_with_its_own_sentence(): void
    {
        $this->actAs(self::MERCHANT_A);

        $request = Request::create('/order-shipment/999999', 'POST', ['shipment_lines' => ['0' => 1]]);
        $request->setRouteResolver(function () {
            $route = new \Illuminate\Routing\Route('POST', 'order-shipment/{id}', []);
            $route->parameters = ['id' => 999999];

            return $route;
        });

        $this->assertFlash('error', 'Order Not Found.', app(OrderShipmentController::class)->store($request));
    }

    public function test_the_order_id_is_taken_from_the_segment_and_a_posted_id_cannot_displace_it(): void
    {
        /*
         * `P1-ORD-04`, MEASURED ON `order-status-change`: `Request::__get` reads `all()` before the
         * route parameters, so a posted `id` WINS over the URL segment and *"a POST to
         * /order-status-change/<own id> carrying `id=<victim id>` acted on the victim"*. Both
         * handlers read `$request->route('id')`; this is the case that says so.
         */
        $this->actAs(self::MERCHANT_A);

        $mine = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);
        $victim = $this->makeOrder(self::STORE_B, FulfilmentStateMachine::STATE_CONFIRMED);

        $this->assertFlash('success', null, $this->callStore($mine, ['0' => 1], ['id' => $victim->id]));

        $this->assertSame(
            0,
            DB::table(OrderShipments::TABLE)->where('order_id', $victim->id)->count(),
            'the posted id displaced the segment'
        );
        $this->assertSame(1, DB::table(OrderShipments::TABLE)->where('order_id', $mine->id)->count());
    }

    public function test_each_refusal_the_service_can_return_reaches_the_merchant_as_its_own_sentence(): void
    {
        $this->actAs(self::MERCHANT_A);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        // No line chosen. The screen posts every line, so a blank form reaches `REFUSED_NO_LINES`.
        $this->assertFlash(
            'error',
            'Choose at least one line and how many units of it are in the parcel.',
            $this->callStore($order, ['0' => '', '1' => 0])
        );

        // Over-ship.
        $this->assertFlash(
            'error',
            'That is more than this order has left to ship. Nothing was recorded.',
            $this->callStore($order, ['0' => 9])
        );

        // A line that is not on the order.
        $this->assertFlash(
            'error',
            'One of the lines you chose is not on this order.',
            $this->callStore($order, ['7' => 1])
        );

        // A fractional quantity. `is_numeric('1.5')` is true, which is why the parse is
        // `FILTER_VALIDATE_INT`.
        $this->assertFlash(
            'error',
            'A parcel\'s quantity must be a whole number of one or more.',
            $this->callStore($order, ['0' => '1.5'])
        );

        // A duplicate reference in the same store.
        $this->callStore($order, ['0' => 1], ['reference' => 'TAKEN']);
        $this->assertFlash(
            'error',
            'A shipment with that reference already exists in this store.',
            $this->callStore($order, ['0' => 1], ['reference' => 'TAKEN'])
        );

        // A closed order.
        $closed = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CANCELLED);
        $this->assertFlash(
            'error',
            'This order is closed, so nothing of it can be shipped.',
            $this->callStore($closed, ['0' => 1])
        );

        // A POS order, whose lines carry no `product_id`.
        $pos = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED, [
            ['name' => 'Walk-in', 'quantity' => 1, 'price' => 5],
        ]);
        $this->assertFlash(
            'error',
            'This order\'s lines cannot be shipped item by item.',
            $this->callStore($pos, ['0' => 1])
        );
    }

    public function test_an_illegal_state_move_is_refused_with_the_machines_own_sentence(): void
    {
        $this->actAs(self::MERCHANT_A);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);
        $this->callStore($order, ['0' => 1]);
        $shipment = app(OrderShipments::class)->forOrder(self::STORE_A, $order->id)[0];

        /*
         * THE SERVICE'S OWN `message` WINS over the controller's table, because
         * `ShipmentState::refusalFor()` already words the four transition refusals through `__()` —
         * and a second copy of a refusal vocabulary is how a screen starts saying something the
         * door does not, in English on an Arabic page.
         */
        $this->assertFlash(
            'error',
            'A shipment cannot go from Draft to Delivered.',
            $this->callTransition($order, $shipment->id, ShipmentState::DELIVERED)
        );

        $this->assertFlash(
            'error',
            'That is not a shipment state this platform records.',
            $this->callTransition($order, $shipment->id, 'posted')
        );

        $this->assertSame(
            ShipmentState::DRAFT,
            DB::table(OrderShipments::TABLE)->where('id', $shipment->id)->value('state')
        );
    }

    public function test_a_parcel_of_this_store_but_of_another_order_is_refused(): void
    {
        /*
         * FOUND BY READING THE HANDLER RATHER THAN BY A FAILING TEST. `shipmentFor()` is scoped to
         * the STORE, which is the tenancy control and is not the whole question: within one store a
         * merchant could post order A's id with order B's parcel, pass the policy on A, and move B's
         * parcel — both theirs, so nothing leaks, but the audit trail would name the wrong order.
         */
        $this->actAs(self::MERCHANT_A);

        $orderOne = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);
        $orderTwo = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $this->callStore($orderTwo, ['0' => 1]);
        $parcelOfTwo = app(OrderShipments::class)->forOrder(self::STORE_A, $orderTwo->id)[0];

        $this->assertFlash(
            'error',
            'That shipment was not found on this order.',
            $this->callTransition($orderOne, $parcelOfTwo->id, ShipmentState::DISPATCHED)
        );

        $this->assertSame(
            ShipmentState::DRAFT,
            DB::table(OrderShipments::TABLE)->where('id', $parcelOfTwo->id)->value('state')
        );
    }

    public function test_another_stores_parcel_id_is_not_found_rather_than_moved(): void
    {
        $this->actAs(self::MERCHANT_B);
        $orderB = $this->makeOrder(self::STORE_B, FulfilmentStateMachine::STATE_CONFIRMED);
        $this->callStore($orderB, ['0' => 1]);
        $parcelB = app(OrderShipments::class)->forOrder(self::STORE_B, $orderB->id)[0];

        $this->actAs(self::MERCHANT_A);
        $orderA = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $this->assertFlash(
            'error',
            'That shipment was not found on this order.',
            $this->callTransition($orderA, $parcelB->id, ShipmentState::DISPATCHED)
        );

        $this->assertSame(
            ShipmentState::DRAFT,
            DB::table(OrderShipments::TABLE)->where('id', $parcelB->id)->value('state')
        );
    }

    public function test_the_door_says_so_rather_than_failing_when_the_tables_are_not_installed(): void
    {
        /*
         * PRODUCTION, until an owner authorises the migrations. The honest sentence rather than a
         * 500 from a missing table, which is `OrderFulfilment::available()`'s posture and
         * `WarehouseInventory`'s.
         */
        \Illuminate\Support\Facades\Schema::drop(OrderShipments::LINES);
        \Illuminate\Support\Facades\Schema::drop(OrderShipments::TABLE);

        $this->actAs(self::MERCHANT_A);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $this->assertFalse(OrderShipments::available());
        $this->assertFlash(
            'error',
            'Shipments are not available on this installation yet.',
            $this->callStore($order, ['0' => 1])
        );
    }

    public function test_every_outcome_the_service_can_return_has_a_merchant_facing_sentence(): void
    {
        /*
         * THE SET, IN BOTH DIRECTIONS, so a new outcome cannot reach a merchant as the generic
         * "Something was wrong." The controller's table is private, so this reads it by reflection
         * rather than by a second copy of the list — a second copy is the duplicated-figure hazard
         * CLAUDE.md records eleven instances of.
         */
        $reflected = new \ReflectionMethod(OrderShipmentController::class, 'sentenceFor');
        $reflected->setAccessible(true);

        $outcomes = [];

        foreach ((new \ReflectionClass(OrderShipments::class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'REFUSED_')) {
                $outcomes[$name] = $value;
            }
        }

        $this->assertNotSame([], $outcomes, 'the service declares no refusals, so this asserts nothing');

        $controller = app(OrderShipmentController::class);

        foreach ($outcomes as $name => $value) {
            $sentence = $reflected->invoke($controller, ['outcome' => $value, 'message' => null]);

            $this->assertNotSame(
                __('Something was wrong.'),
                $sentence,
                $name . ' has no merchant-facing sentence of its own'
            );
        }
    }

    /* ─────────────────────────────────────────────────────────────────────────── FIXTURES */

    /** @param  array<string, mixed>  $lines */
    private function callStore(Order $order, array $lines, array $extra = [])
    {
        $request = Request::create(
            '/order-shipment/' . $order->id,
            'POST',
            array_merge(['shipment_lines' => $lines], $extra)
        );

        $request->setRouteResolver(function () use ($order) {
            $route = new \Illuminate\Routing\Route('POST', 'order-shipment/{id}', []);
            $route->parameters = ['id' => $order->id];

            return $route;
        });

        return app(OrderShipmentController::class)->store($request);
    }

    private function callTransition(Order $order, $shipmentId, $state)
    {
        $request = Request::create(
            '/order-shipment/' . $order->id . '/state/' . $shipmentId,
            'POST',
            ['state' => $state]
        );

        $request->setRouteResolver(function () use ($order, $shipmentId) {
            $route = new \Illuminate\Routing\Route('POST', 'order-shipment/{id}/state/{shipment}', []);
            $route->parameters = ['id' => $order->id, 'shipment' => $shipmentId];

            return $route;
        });

        return app(OrderShipmentController::class)->transition($request);
    }

    /** The flash key AND, where given, the sentence — never the status code alone. */
    private function assertFlash(string $key, ?string $sentence, $response): void
    {
        $session = $response->getSession();

        $this->assertTrue(
            $session->has($key),
            'expected a `' . $key . '` flash; the session carries: '
            . json_encode(array_intersect_key($session->all(), ['success' => 1, 'error' => 1]))
        );

        if ($sentence !== null) {
            $this->assertSame($sentence, $session->get($key));
        }
    }

    private function actAs(int $userId): void
    {
        Auth::logout();
        Auth::login(User::withoutGlobalScopes()->find($userId));
        (new User())->flushCache();
    }

    private function seedPrincipals(): void
    {
        DB::table('users')->insert([
            [
                'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'sa@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::MERCHANT_B, 'name' => 'Merchant B', 'email' => 'sb@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_B,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'sop@example.test',
                'type' => \App\Policies\UserPolicy::PLATFORM_ADMIN, 'password' => bcrypt('secret'),
                'current_store' => self::STORE_A, 'created_by' => null,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::UNPERMITTED_STAFF, 'name' => 'Packer', 'email' => 'spk@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        DB::table('roles')->insert([
            'id' => 13, 'name' => 'admin', 'display_name' => 'admin', 'guard_name' => 'web',
            'store_id' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permissions')->insert([
            'id' => 14, 'name' => 'Manage Order', 'display_name' => 'Manage Order',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permission_role')->insert(['permission_id' => 14, 'role_id' => 13]);
        DB::table('role_user')->insert([
            ['role_id' => 13, 'user_id' => self::MERCHANT_A, 'user_type' => User::class],
            ['role_id' => 13, 'user_id' => self::MERCHANT_B, 'user_type' => User::class],
        ]);

        DB::table('customers')->insert([
            'id' => 1, 'first_name' => 'Parcel', 'last_name' => 'Buyer',
            'email' => 'sbuyer@example.test', 'store_id' => self::STORE_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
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
