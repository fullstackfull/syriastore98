<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderController;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderFulfilment;
use App\Services\WarehouseInventory;
use App\Support\Orders\FulfilmentStage;
use App\Support\Orders\FulfilmentStateMachine;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

/**
 * `ORD-008` — THE MERCHANT DOOR THAT MOVES AN ORDER THROUGH THE PICKED AND PACKED STAGES.
 *
 * The owner's decision ends *"Do not close ORD-008 merely because the new status values exist"*, and
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s own `ORD-008` row warns that the packing DOCUMENT
 * *"must not be read as closing the workflow"*. This is the workflow: a merchant actually moves an
 * order, and every move is guarded on permission AND tenant.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * DRIVEN THROUGH THE HANDLER, NOT ONLY THE ROUTE, AND THAT IS NOT A SHORTCUT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * CLAUDE.md: *A HANDLER-LEVEL CHECK BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE TO AN HTTP
 * TEST* — the middleware answers 403 and the handler is never reached, so the route returns 403
 * whether or not the handler checks anything. `PlanController::planDisable` ADMITTED a `Customer`
 * typed `super admin` behind a gate whose HTTP tests were green (`GAP-307`), twice independently on
 * 2026-11-26. The authorization here is `$this->authorize('updateStatus', $order)` **inside** the
 * handler, so these cases call the handler, and every refusal is keyed on its REASON:
 *
 *     AuthorizationException   only `OrderPolicy` raises it           (permission or tenant)
 *     422 + the sentence       only `FulfilmentStage` produces it     (an illegal transition)
 *     404                      only the missing-row branch produces it
 *
 * A status code alone could not tell the second from the third, and CLAUDE.md records that a 302
 * from a missing row and a 302 from a gate are the same status and opposite facts.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * A REAL MERCHANT, NOT THE OPERATOR, FOR THE OWNERSHIP CASE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `OrderPolicy::allow()` tests `isPlatformAdmin` FIRST and returns true, so an operator principal
 * short-circuits before ownership is asked — a suite that drove only the operator would prove
 * nothing about `sameStore()`. Both merchants here are `type = admin` and BOTH hold `Manage Order`
 * through the shared global `admin` role that `Utility::addNewData()` really grants, so the
 * cross-store refusal is the OWNERSHIP limb and not the permission limb. The operator is driven
 * separately because CLAUDE.md's standing fact is that `isAbleTo()` alone REFUSES the platform
 * operator, and a merchant holding NO permission is driven too, because a gate that refuses
 * everybody passes every hostile case and breaks the product.
 */
class Ord008FulfilmentStageDoorTest extends TestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const STORE_B = 22;

    private const MERCHANT_A = 7;
    private const MERCHANT_B = 8;
    private const OPERATOR = 9;
    private const UNPERMITTED_STAFF = 10;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        $this->seedPrincipals();
    }

    protected function tearDown(): void
    {
        Auth::logout();
        Cache::flush();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | The route is really there, really named, and really guarded
    |--------------------------------------------------------------------------
    */

    public function test_the_route_exists_and_carries_the_panel_middleware(): void
    {
        /*
         * CLAUDE.md: *a later declaration REPLACES an earlier one for the same method+uri, silently
         * dropping the earlier middleware*, so the route FILES and the dispatcher's table disagree.
         * This reads the booted table, and it reads the ACTION rather than the uri — the skill's
         * rule that a census keyed on spelling is always short by one.
         */
        $route = RouteFacade::getRoutes()->getByName('order.fulfilment.stage');

        $this->assertNotNull($route, 'the door has no named route, so no screen can post to it');
        $this->assertSame(
            OrderController::class . '@order_fulfilment_stage',
            $route->getActionName()
        );
        $this->assertContains('POST', $route->methods());

        $middleware = $route->gatherMiddleware();

        foreach (['web', 'auth', 'themelanguage'] as $expected) {
            $this->assertContains(
                $expected,
                $middleware,
                'the door lost `' . $expected . '`, which its sibling order doors carry'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The workflow a merchant can actually perform
    |--------------------------------------------------------------------------
    */

    public function test_the_owning_merchant_walks_an_order_forward_and_back(): void
    {
        $this->actAs(self::MERCHANT_A);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        foreach ([
            FulfilmentStage::PICKED,
            FulfilmentStage::PACKED,
            FulfilmentStage::PICKED,
            FulfilmentStage::NOT_STARTED,
        ] as $step) {
            $response = $this->callDoor($order, $step);
            $body = $response->getData(true);

            $this->assertSame(200, $response->status(), 'the step to ' . $step . ' was refused');
            $this->assertSame('success', $body['status']);
            $this->assertSame($step, $body['stage']);
            $this->assertSame(
                $step,
                app(OrderFulfilment::class)->stageFor(self::STORE_A, $order->id),
                'the door reports a stage the store of record does not hold'
            );
        }

        $this->assertSame(
            FulfilmentStateMachine::STATE_CONFIRMED,
            (int) DB::table('orders')->where('id', $order->id)->value('delivered_status'),
            'FOUR stage changes and the order status has not moved once. Read from the raw table '
            . 'because `Order` is `Cachable`.'
        );
    }

    public function test_the_response_tells_the_merchant_the_order_status_is_unchanged(): void
    {
        /*
         * THE SEMANTIC CLAIM, ON THE WIRE. The whole additive design rests on `delivered_status`
         * staying where it is, so the door says what it is rather than leaving a merchant to infer
         * that their "Confirmed" badge is stale. A screen that moved a stage and showed nothing
         * about the order status is how the two representations get confused for each other.
         */
        $this->actAs(self::MERCHANT_A);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $body = $this->callDoor($order, FulfilmentStage::PICKED)->getData(true);

        $this->assertSame(FulfilmentStateMachine::STATE_CONFIRMED, (int) $body['order_status']);
        $this->assertSame('confirmed', $body['order_status_key']);
        $this->assertNotSame('', trim((string) $body['stage_label']));
        $this->assertNotSame('', trim((string) $body['message']));
    }

    public function test_the_actor_and_the_orders_store_are_what_is_recorded(): void
    {
        /*
         * THE P1-SEC-71 SHAPE, PINNED. The operator's own `current_store` is store A while the
         * order belongs to store B. A door that took the store from `getCurrentStore()` — or worse
         * from request input, which CLAUDE.md records as having produced four separate defects
         * because it only compares the caller's own two values — would file this stage under a
         * store the parcel is not in, and every later read (keyed on the ORDER's store) would
         * report "not started" while the row existed.
         */
        $this->actAs(self::OPERATOR);
        $order = $this->makeOrder(self::STORE_B, FulfilmentStateMachine::PENDING);

        $this->assertSame(
            self::STORE_A,
            (int) getCurrentStore(),
            'the premise: the operator\'s own current store is NOT the order\'s store'
        );

        $this->assertSame(200, $this->callDoor($order, FulfilmentStage::PICKED)->status());

        $row = DB::table(OrderFulfilment::TABLE)->where('order_id', $order->id)->first();

        $this->assertNotNull($row);
        $this->assertSame(self::STORE_B, (int) $row->store_id, 'filed under the ORDER\'s store');
        $this->assertSame(self::OPERATOR, (int) $row->recorded_by);
    }

    public function test_the_stage_the_rules_are_applied_to_is_read_from_the_orders_store(): void
    {
        /*
         * THE OTHER HALF OF THE SAME QUESTION, AND A MUTANT SURVIVED THE CASE ABOVE WITHOUT IT.
         * MEASURED: replacing the handler's `stageFor($order->store_id, ...)` with
         * `stageFor(getCurrentStore(), ...)` left every assertion above green, because the WRITE
         * still used the order's store and the wrong read merely answered `not_started` — which is
         * what store B's order looked like from store A anyway, since the fixture there had no row.
         *
         * So this case gives the order a stage FIRST. The operator's own `current_store` is store A
         * and the order is store B's and already `picked`, so the two reads disagree: from the
         * order's store the next step is `packed` and is permitted, while from the caller's store
         * the stage reads `not_started` and `packed` is two steps away — refused as not adjacent.
         * One request tells the two apart.
         */
        $this->actAs(self::OPERATOR);
        $order = $this->makeOrder(self::STORE_B, FulfilmentStateMachine::PENDING);

        $this->assertSame(200, $this->callDoor($order, FulfilmentStage::PICKED)->status());

        $this->assertNotSame(
            self::STORE_B,
            (int) getCurrentStore(),
            'the premise: the caller\'s store and the order\'s store must differ, or this case '
            . 'cannot tell the two reads apart'
        );

        $response = $this->callDoor($order, FulfilmentStage::PACKED);

        $this->assertSame(
            200,
            $response->status(),
            'advancing a store-B order from `picked` to `packed` was refused, which means the '
            . 'from-stage was read from the CALLER\'s store and answered `not_started`'
        );
        $this->assertSame(
            FulfilmentStage::PACKED,
            app(OrderFulfilment::class)->stageFor(self::STORE_B, $order->id)
        );

        /*
         * AND THE UNDO, ON THE SAME MISMATCHED PAIR, BECAUSE THE DELETE IS A THIRD CALL SITE AND
         * THE FORWARD CASES CANNOT SEE IT. MEASURED: a mutant giving `clear()` the CALLER's store
         * survived `test_the_owning_merchant_walks_an_order_forward_and_back` outright, because
         * there the merchant's `current_store` and the order's store are the same number —
         * CLAUDE.md's trap 15, where four wrong-folder mutants survived a fixture whose store id,
         * owner id and route store were all `1`. Here they differ, so a clear against the wrong
         * store deletes nothing, the post-state read still says `packed`, and the door answers 500.
         */
        $this->assertSame(200, $this->callDoor($order, FulfilmentStage::PICKED)->status());
        $this->assertSame(200, $this->callDoor($order, FulfilmentStage::NOT_STARTED)->status());
        $this->assertSame(
            0,
            DB::table(OrderFulfilment::TABLE)->count(),
            'the row is gone, from the ORDER\'s store'
        );
    }

    public function test_a_writer_that_claims_success_without_writing_is_not_believed(): void
    {
        /*
         * WHY THE DOOR RE-READS THE STORE OF RECORD INSTEAD OF TRUSTING THE WRITER'S BOOLEAN.
         *
         * MEASURED: a mutant replacing the post-state read with `$landed = $to` SURVIVED every
         * other case in this file, because on the happy path the write really does land and the two
         * answers agree. CLAUDE.md's skill note 12(d) is explicit that *a check that can never
         * disagree with the one before it is a trap, not depth: it cannot fail a test* — so either
         * the check earns a case that can fail, or it should not be there.
         *
         * It earns one. The service's write path catches `\Throwable` and the delete path answers
         * false for a row that had already gone, so "the writer said yes" and "the record says yes"
         * are genuinely different claims, and only the second is the one a merchant needs. A stub
         * that reports success and stores nothing is exactly that divergence, and the door must
         * answer 500 rather than telling a merchant a parcel is packed when the record disagrees.
         */
        $this->actAs(self::MERCHANT_A);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);

        $this->app->instance(OrderFulfilment::class, new class extends OrderFulfilment
        {
            public function record($storeId, $orderId, $stage, $actorId = null, $warehouseId = null, $notes = null): bool
            {
                return true;
            }
        });

        $response = $this->callDoor($order, FulfilmentStage::PICKED);

        $this->assertSame(500, $response->status());
        $this->assertSame(
            FulfilmentStage::NOT_STARTED,
            $response->getData(true)['stage'],
            'and the merchant is told where the order really is, not where it was asked to go'
        );
        $this->assertSame(
            0,
            DB::table(OrderFulfilment::TABLE)->count(),
            'the premise: the stub really did store nothing'
        );
    }

    public function test_the_move_is_written_to_the_audit_log_with_both_stages(): void
    {
        $this->actAs(self::MERCHANT_A);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);

        $this->callDoor($order, FulfilmentStage::PICKED);

        $entry = AuditLog::query()->where('action', 'order.fulfilment_stage')->latest('id')->first();

        $this->assertNotNull(
            $entry,
            'the trail of who changed a stage and when is `AuditLog`\'s — the same split '
            . '`order_return_inspections` made, and the reason the table itself keeps no history'
        );

        $new = is_array($entry->new_values) ? $entry->new_values : json_decode((string) $entry->new_values, true);
        $old = is_array($entry->old_values) ? $entry->old_values : json_decode((string) $entry->old_values, true);

        $this->assertSame(FulfilmentStage::PICKED, $new['stage'] ?? null);
        $this->assertSame(FulfilmentStage::NOT_STARTED, $old['stage'] ?? null);
    }

    /*
    |--------------------------------------------------------------------------
    | Permission and tenant
    |--------------------------------------------------------------------------
    */

    public function test_another_stores_merchant_is_refused_by_the_policy_and_writes_nothing(): void
    {
        $this->actAs(self::MERCHANT_A);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);

        $this->actAs(self::MERCHANT_B);
        $this->assertTrue(
            User::withoutGlobalScopes()->find(self::MERCHANT_B)->isAbleTo('Manage Order'),
            'the premise: merchant B HOLDS the permission, so a refusal can only be about ownership'
        );

        try {
            $this->callDoor($order, FulfilmentStage::PICKED);
            $this->fail('another store\'s merchant moved this order\'s fulfilment stage');
        } catch (AuthorizationException $refusedByThePolicy) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, DB::table(OrderFulfilment::TABLE)->count(), 'and nothing was written');
    }

    public function test_a_merchants_own_order_is_invisible_to_a_foreign_stage_read(): void
    {
        /*
         * THE CROSS-TENANT ATTEMPT ON THE READ SIDE OF THE SAME ROUTE. `Order::find()` has no
         * tenant predicate — `Order` is not in `config/tenancy.php`'s `scoped_models` — so the
         * handler reaches every tenant's orders and the policy is the ONLY control. This drives the
         * other half: merchant B names store A's order id, the policy refuses, and the stage store
         * A recorded is still exactly where store A left it.
         */
        $this->actAs(self::MERCHANT_A);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);
        $this->callDoor($order, FulfilmentStage::PICKED);

        $this->actAs(self::MERCHANT_B);

        try {
            $this->callDoor($order, FulfilmentStage::NOT_STARTED);
            $this->fail('another store\'s merchant undid this order\'s pick');
        } catch (AuthorizationException $refusedByThePolicy) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(
            FulfilmentStage::PICKED,
            app(OrderFulfilment::class)->stageFor(self::STORE_A, $order->id)
        );
    }

    public function test_a_staff_member_holding_no_permission_is_refused(): void
    {
        $this->actAs(self::UNPERMITTED_STAFF);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);

        $this->assertFalse(
            User::withoutGlobalScopes()->find(self::UNPERMITTED_STAFF)->isAbleTo('Manage Order'),
            'the premise: this principal holds NOTHING, so the refusal is the permission limb'
        );

        try {
            $this->callDoor($order, FulfilmentStage::PICKED);
            $this->fail('a principal holding no order permission moved a fulfilment stage');
        } catch (AuthorizationException $refusedByThePolicy) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, DB::table(OrderFulfilment::TABLE)->count());
    }

    public function test_the_platform_operator_is_admitted(): void
    {
        /*
         * CLAUDE.md: `isAbleTo()` alone REFUSES the platform operator, so a check that did not test
         * operator status FIRST would lock them out of the support workflow. `OrderPolicy::allow()`
         * does, and this is the case that would catch a reordering.
         */
        $this->actAs(self::OPERATOR);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);

        $this->assertSame(200, $this->callDoor($order, FulfilmentStage::PICKED)->status());
    }

    /*
    |--------------------------------------------------------------------------
    | Illegitimate transitions, each refused for its own reason
    |--------------------------------------------------------------------------
    */

    public function test_a_skipped_stage_is_refused_with_the_sequence_sentence(): void
    {
        $this->actAs(self::MERCHANT_A);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);

        $response = $this->callDoor($order, FulfilmentStage::PACKED);

        $this->assertSame(422, $response->status());
        $this->assertSame(
            FulfilmentStage::MESSAGE_NOT_ADJACENT,
            $response->getData(true)['message'],
            'keyed on the SENTENCE: a 422 alone is also what an unknown stage and an already-at '
            . 'stage produce, and those are different facts'
        );
        $this->assertSame(0, DB::table(OrderFulfilment::TABLE)->count());
    }

    public function test_a_stage_change_on_a_settled_order_is_refused_with_the_closed_sentence(): void
    {
        $this->actAs(self::MERCHANT_A);

        foreach (FulfilmentStateMachine::FORWARD_ONLY as $settled) {
            $order = $this->makeOrder(self::STORE_A, $settled);
            $response = $this->callDoor($order, FulfilmentStage::PICKED);

            $this->assertSame(422, $response->status(), 'status ' . $settled);
            $this->assertSame(
                FulfilmentStage::MESSAGE_ORDER_SETTLED,
                $response->getData(true)['message'],
                'delivered_status ' . $settled . ' must be refused as closed'
            );
        }

        $this->assertSame(0, DB::table(OrderFulfilment::TABLE)->count());
    }

    public function test_an_unknown_stage_is_refused_with_the_vocabulary_sentence(): void
    {
        $this->actAs(self::MERCHANT_A);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);

        foreach (['Picked', 'picking', 'shipped', '', ['picked']] as $junk) {
            $response = $this->callDoor($order, $junk);

            $this->assertSame(422, $response->status(), var_export($junk, true));
            $this->assertSame(
                FulfilmentStage::MESSAGE_UNKNOWN_STAGE,
                $response->getData(true)['message'],
                var_export($junk, true) . ' must be refused as unrecognised'
            );
        }

        $this->assertSame(0, DB::table(OrderFulfilment::TABLE)->count());
    }

    public function test_repeating_the_stage_the_order_is_already_in_is_refused_by_name(): void
    {
        $this->actAs(self::MERCHANT_A);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);

        $this->callDoor($order, FulfilmentStage::PICKED);
        $response = $this->callDoor($order, FulfilmentStage::PICKED);

        $this->assertSame(422, $response->status());
        $this->assertSame(
            FulfilmentStage::MESSAGE_ALREADY_AT_STAGE,
            $response->getData(true)['message']
        );
    }

    public function test_a_missing_order_is_a_not_found_and_not_a_refusal(): void
    {
        /*
         * KEYED ON THE REASON. A 403 here would mean the policy had been handed a null order, and
         * a 422 would mean the transition rules had been asked about an order that does not exist.
         */
        $this->actAs(self::MERCHANT_A);

        $request = Request::create('/order-fulfilment-stage', 'POST', [
            'id' => 999999, 'stage' => FulfilmentStage::PICKED,
        ]);
        $request->setLaravelSession(app('session.store'));

        $this->assertSame(404, (new OrderController())->order_fulfilment_stage($request)->status());
    }

    /*
    |--------------------------------------------------------------------------
    | The warehouse the goods came off
    |--------------------------------------------------------------------------
    */

    public function test_a_warehouse_named_on_the_pick_is_checked_against_the_orders_store(): void
    {
        $this->actAs(self::MERCHANT_A);
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);

        $mine = WarehouseInventory::createWarehouse(self::STORE_A, ['name' => 'Bay 1', 'is_default' => 0]);
        $foreign = WarehouseInventory::createWarehouse(self::STORE_B, ['name' => 'Bay 9', 'is_default' => 0]);

        $this->callDoor($order, FulfilmentStage::PICKED, ['warehouse_id' => $foreign]);
        $this->assertNull(
            DB::table(OrderFulfilment::TABLE)->where('order_id', $order->id)->value('warehouse_id'),
            'a warehouse belonging to another store must not be attributed to this pick, and the '
            . 'question is asked of the ORDER\'s store rather than of anything the caller supplied'
        );

        $this->callDoor($order, FulfilmentStage::PACKED);
        $this->callDoor($order, FulfilmentStage::PICKED, ['warehouse_id' => $mine]);
        $this->assertSame(
            $mine,
            (int) DB::table(OrderFulfilment::TABLE)->where('order_id', $order->id)->value('warehouse_id'),
            'and the control: this store\'s own warehouse IS recorded, so the refusal above is the '
            . 'ownership question and not a column nothing ever writes'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Fixture
    |--------------------------------------------------------------------------
    */

    /** @param array<string, mixed> $extra */
    private function callDoor(Order $order, $stage, array $extra = [])
    {
        $request = Request::create('/order-fulfilment-stage', 'POST', array_merge([
            'id' => $order->id,
            'stage' => $stage,
        ], $extra));
        $request->setLaravelSession(app('session.store'));

        return (new OrderController())->order_fulfilment_stage($request);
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
                'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::MERCHANT_B, 'name' => 'Merchant B', 'email' => 'b@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_B,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'op@example.test',
                'type' => \App\Policies\UserPolicy::PLATFORM_ADMIN, 'password' => bcrypt('secret'),
                'current_store' => self::STORE_A, 'created_by' => null,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::UNPERMITTED_STAFF, 'name' => 'Packer', 'email' => 'packer@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        DB::table('roles')->insert([
            'id' => 3, 'name' => 'admin', 'display_name' => 'admin', 'guard_name' => 'web',
            'store_id' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permissions')->insert([
            'id' => 4, 'name' => 'Manage Order', 'display_name' => 'Manage Order',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permission_role')->insert(['permission_id' => 4, 'role_id' => 3]);
        DB::table('role_user')->insert([
            ['role_id' => 3, 'user_id' => self::MERCHANT_A, 'user_type' => User::class],
            ['role_id' => 3, 'user_id' => self::MERCHANT_B, 'user_type' => User::class],
        ]);

        DB::table('customers')->insert([
            'id' => 1, 'first_name' => 'Parcel', 'last_name' => 'Buyer',
            'email' => 'buyer@example.test', 'store_id' => self::STORE_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function makeOrder(int $storeId, $deliveredStatus): Order
    {
        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . uniqid('', false),
            'order_date' => now(),
            'customer_id' => 1,
            'product_json' => json_encode([[
                'product_id' => 1, 'variant_id' => 0, 'qty' => 1,
                'price' => 10, 'final_price' => 10, 'name' => 'Line',
            ]]),
            'product_id' => '1',
            'final_price' => 10, 'product_price' => 10, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'cod',
            'payment_status' => 'Paid', 'delivered_status' => $deliveredStatus,
            'store_id' => $storeId,
        ]);
        $order->save();

        return $order;
    }
}
