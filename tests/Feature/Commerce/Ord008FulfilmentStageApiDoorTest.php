<?php

namespace Tests\Feature\Commerce;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Services\OrderFulfilment;
use App\Services\WarehouseInventory;
use App\Support\Orders\FulfilmentStage;
use App\Support\Orders\FulfilmentStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ORD-008` — THE **ADMIN API** DOOR THAT MOVES AN ORDER THROUGH THE PICKED AND PACKED STAGES.
 * =================================================================================================
 *
 * The owner's decision of 2026-11-30, verbatim: *"Authorize an additive, backward-compatible admin
 * API endpoint for updating picked and packed fulfilment stages. Complete the Flutter-side workflow,
 * not merely the endpoint. Enforce tenant isolation, merchant permissions, valid transitions, audit
 * attribution and compatibility with existing clients."*
 *
 * `OrderController::order_fulfilment_stage()` is the WEB door and needs a session, so the shipped
 * Flutter admin app could read a stage (`vieworder` carries four keys for it) and could not move
 * one. This is the write half for a token-bearing client, and it is the same service, the same
 * transition machine and the same ability — a second state machine or a new permission name would
 * be two decisions where the product has one.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY REFUSAL IS KEYED ON ITS REASON, NOT ON A STATUS CODE
 * -------------------------------------------------------------------------------------------------
 *
 * `ApiResponser::error()` answers HTTP **200** with `{status: 0}`, so on this surface a status code
 * tells almost nothing apart: a missing order, an unavailable table and all four transition refusals
 * are the same 200. CLAUDE.md records that *a refusal asserted without its reason* is satisfied by a
 * crash, by an earlier rule, or by a gate that refuses everything — so each case below keys on the
 * SENTENCE, which is what distinguishes them:
 *
 *     `status: 0`, `data.message` = one of four FulfilmentStage sentences   the transition rules
 *     `status: 0`, `data.message` = 'Order not found!'                      the missing row
 *     `status: 0`, `data.message` = the not-installed sentence              no migration
 *     HTTP 403, `status: 'error'`                                           `OrderPolicy::updateStatus`
 *     HTTP 500                                                              a write that did not land
 *
 * **AND NEVER A 401, ON ANY PATH.** The shipped app force-clears its session on any 401
 * (`network.dart`'s `case 401:` calls `onUnauthorized()`), so a 401 here would sign a merchant out
 * of the whole app for pressing a button they were not allowed to press. Asserted on every refusal.
 *
 * -------------------------------------------------------------------------------------------------
 * THE THREE PRINCIPALS A `custom.auth` DOOR REALLY ADMITS
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: *`custom.auth` logs a token's owner into whichever guard matches the TOKENABLE
 * CLASS* — `Customer`→`customers`, `User`→`web`, `DeliveryBoy`→`deliveryboy`. So a shopper's token
 * and a driver's token both PASS the middleware while `Auth::user()` (the `web` guard) stays null,
 * and *a customer-token probe cannot test the trap* on its own. All three are driven here, because a
 * handler that read its principal as `auth()->id()` without first establishing that there IS a
 * `User` would have attributed a stage change to nobody and authorised it against nothing.
 */
class Ord008FulfilmentStageApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/api/admin/orders/fulfilment-stage';

    /*
    |--------------------------------------------------------------------------
    | The route is really there, really guarded, and really additive
    |--------------------------------------------------------------------------
    */

    public function test_the_route_exists_under_the_admin_prefix_and_carries_the_api_middleware(): void
    {
        /*
         * CLAUDE.md: *later route declarations REPLACE earlier ones for the same method+URI,
         * silently dropping the earlier middleware*, so the route FILE and the dispatcher's table
         * can disagree. This reads the booted table, and it reads the ACTION rather than the URI.
         */
        $route = collect(RouteFacade::getRoutes()->getRoutes())->first(
            fn ($candidate) => $candidate->uri() === 'api/admin/orders/fulfilment-stage'
        );

        $this->assertNotNull(
            $route,
            'the admin API has no fulfilment-stage route, so no client can move a stage'
        );
        $this->assertSame(
            \App\Http\Controllers\Api\DashboardController::class . '@updateFulfilmentStage',
            $route->getActionName()
        );
        $this->assertContains('POST', $route->methods());

        $middleware = $route->gatherMiddleware();

        foreach (['custom.auth', 'AdminApiLog'] as $expected) {
            $this->assertContains(
                $expected,
                $middleware,
                'the door lost `' . $expected . '`, which every sibling admin API route carries'
            );
        }
    }

    public function test_an_anonymous_call_is_refused_by_the_middleware_and_writes_nothing(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->orderIn($store, FulfilmentStateMachine::PENDING);

        $response = $this->postJson(self::URI, [
            'order_id' => $order->id,
            'stage' => FulfilmentStage::PICKED,
        ]);

        /*
         * 401 IS CORRECT **HERE AND ONLY HERE**: it is `custom.auth`'s own answer for a missing
         * token on every admin route, unchanged by this slice, and the app's forced logout is the
         * right response to a token that is not there. What must never answer 401 is the
         * AUTHORIZATION refusal below, which is a valid session being told no.
         */
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(0, DB::table(OrderFulfilment::TABLE)->count());
    }

    /*
    |--------------------------------------------------------------------------
    | The workflow a merchant can actually perform over the API
    |--------------------------------------------------------------------------
    */

    public function test_the_owning_merchant_walks_an_order_forward_and_back(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $order = $this->orderIn($store, FulfilmentStateMachine::STATE_CONFIRMED);

        $before = $this->rawOrderRow($order->id);

        foreach ([
            FulfilmentStage::PICKED,
            FulfilmentStage::PACKED,
            FulfilmentStage::PICKED,
            FulfilmentStage::NOT_STARTED,
        ] as $step) {
            $response = $this->asUser($merchant)->postJson(self::URI, [
                'order_id' => $order->id,
                'stage' => $step,
            ]);

            $this->assertSame(200, $response->getStatusCode(), 'the step to ' . $step);
            $this->assertSame(
                1,
                (int) $response->json('status'),
                'the step to ' . $step . ' was refused: ' . $response->json('data.message')
            );
            $this->assertSame($step, $response->json('data.fulfilment_stage'));
            $this->assertSame(
                $step,
                app(OrderFulfilment::class)->stageFor($store->id, $order->id),
                'the door reports a stage the store of record does not hold'
            );
        }

        /*
         * THE WHOLE COMPATIBILITY ARGUMENT, MEASURED ON THE ROW ITSELF. Four stage changes and not
         * one byte of `orders` moved — `updated_at` included, so nothing so much as touched it.
         * Read through the query builder because `Order` is `Cachable` and CLAUDE.md records three
         * measured false readings from a stale cached row.
         */
        $this->assertEquals(
            $before,
            $this->rawOrderRow($order->id),
            'the order row changed, which is the one thing this workflow must never do'
        );
    }

    public function test_the_response_tells_the_client_the_order_status_is_unchanged(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $order = $this->orderIn($store, FulfilmentStateMachine::STATE_CONFIRMED);

        $body = $this->asUser($merchant)->postJson(self::URI, [
            'order_id' => $order->id,
            'stage' => FulfilmentStage::PICKED,
        ])->json('data');

        /*
         * SAID OUT LOUD ON THE WIRE. A client that moved a stage and was told nothing about the
         * order status is how the two representations get confused for each other — and
         * `delivered_status` is exactly what the shipped app renders its badge from.
         */
        $this->assertSame(FulfilmentStateMachine::STATE_CONFIRMED, (int) $body['order_status']);
        $this->assertSame('confirmed', $body['order_status_key']);
        $this->assertSame(FulfilmentStage::PICKED, $body['fulfilment_stage']);
        $this->assertNotSame('', trim((string) $body['fulfilment_stage_label']));
        $this->assertNotNull($body['fulfilment_picked_at']);
        $this->assertNull($body['fulfilment_packed_at']);
        $this->assertNotSame('', trim((string) $body['message']));
    }

    public function test_the_stage_the_api_records_is_the_stage_vieworder_reports(): void
    {
        /*
         * THE TWO HALVES MEET. The read side shipped with `ORD-008` and the write side is this
         * slice; a client reads `fulfilment_stage` from `vieworder` and writes it here, so if the
         * two disagreed about the store a stage is filed under, the merchant would press a button,
         * get a success, and watch the screen reload unchanged. That is the P1-SEC-71 shape.
         */
        [$merchant, $store] = $this->permittedTenant();
        $this->assertCurrencyRatesIsMigrated();
        $order = $this->orderIn($store, FulfilmentStateMachine::STATE_CONFIRMED);

        $this->assertSame(
            FulfilmentStage::NOT_STARTED,
            $this->viewOrder($merchant, $store, $order)['fulfilment_stage'],
            'the premise: nothing is recorded yet'
        );

        $this->asUser($merchant)->postJson(self::URI, [
            'order_id' => $order->id,
            'stage' => FulfilmentStage::PICKED,
        ])->assertStatus(200);

        $detail = $this->viewOrder($merchant, $store, $order);

        $this->assertSame(FulfilmentStage::PICKED, $detail['fulfilment_stage']);
        $this->assertNotNull($detail['fulfilment_picked_at']);
        $this->assertNull($detail['fulfilment_packed_at']);
    }

    public function test_the_actor_and_the_orders_store_are_what_is_recorded(): void
    {
        /*
         * THE P1-SEC-71 SHAPE, PINNED. The operator's own `current_store` is their own store while
         * the order belongs to the merchant's. A door that took the store from `getCurrentStore()`
         * — or worse from request input, which CLAUDE.md records as having produced four separate
         * defects because it only compares the caller's own two values — would file this stage
         * under a store the parcel is not in, and every later read (keyed on the ORDER's store)
         * would report "not started" while the row existed.
         */
        [, $merchantStore] = $this->makeTenant();
        $operator = $this->operatorWithOwnStore();

        $order = $this->orderIn($merchantStore, FulfilmentStateMachine::PENDING);

        $this->asUser($operator)->postJson(self::URI, [
            'order_id' => $order->id,
            'stage' => FulfilmentStage::PICKED,
        ])->assertStatus(200);

        $row = DB::table(OrderFulfilment::TABLE)->where('order_id', $order->id)->first();

        $this->assertNotNull($row);
        $this->assertSame((int) $merchantStore->id, (int) $row->store_id, 'filed under the ORDER\'s store');
        $this->assertNotSame(
            (int) $operator->current_store,
            (int) $row->store_id,
            'the premise: the caller\'s own store is NOT the order\'s store'
        );
        $this->assertSame((int) $operator->id, (int) $row->recorded_by);

        /*
         * AND THE AUDIT ROW'S OWN `store_id` COLUMN, not only the payload this handler writes.
         * `AuditLog::record()` takes it from `AuditAttribution::storeFor($subject, $acting)`, which
         * exists because `getCurrentStore()` fabricates a hardcoded `1` for the platform operator --
         * so every operator action used to be filed under store 1 whoever it was taken against.
         * This is the case that would catch that returning.
         */
        $entry = AuditLog::query()->where('action', 'order.fulfilment_stage')->latest('id')->first();

        $this->assertNotNull($entry);
        $this->assertSame(
            (int) $merchantStore->id,
            (int) $entry->store_id,
            'the audit trail filed an operator\'s action under the operator\'s own store'
        );
    }

    public function test_the_stage_the_rules_are_applied_to_is_read_from_the_orders_store(): void
    {
        /*
         * THE OTHER HALF OF THE SAME QUESTION, and the web door's own suite records that a mutant
         * survived the case above without it: with the WRITE using the order's store, a wrong READ
         * merely answers `not_started`, which is what the other store's order looks like anyway.
         *
         * So this case gives the order a stage FIRST. The operator's own store is not the order's,
         * and the order is already `picked`: from the order's store the next step is `packed` and
         * is permitted, while from the caller's store the stage reads `not_started` and `packed` is
         * two steps away — refused as not adjacent. One request tells the two reads apart.
         */
        [, $merchantStore] = $this->makeTenant();
        $operator = $this->operatorWithOwnStore();
        $order = $this->orderIn($merchantStore, FulfilmentStateMachine::PENDING);

        $this->asUser($operator)->postJson(self::URI, [
            'order_id' => $order->id, 'stage' => FulfilmentStage::PICKED,
        ])->assertStatus(200);

        $response = $this->asUser($operator)->postJson(self::URI, [
            'order_id' => $order->id, 'stage' => FulfilmentStage::PACKED,
        ]);

        $this->assertSame(
            1,
            (int) $response->json('status'),
            'advancing the order from `picked` to `packed` was refused with "'
            . $response->json('data.message') . '", which means the from-stage was read from the '
            . 'CALLER\'s store and answered `not_started`'
        );
        $this->assertSame(
            FulfilmentStage::PACKED,
            app(OrderFulfilment::class)->stageFor($merchantStore->id, $order->id)
        );

        /*
         * AND THE UNDO, ON THE SAME MISMATCHED PAIR, BECAUSE THE DELETE IS A THIRD CALL SITE AND
         * THE FORWARD CASES CANNOT SEE IT: a clear against the wrong store deletes nothing, the
         * post-state read still says `packed`, and the door answers 500.
         */
        $this->asUser($operator)->postJson(self::URI, [
            'order_id' => $order->id, 'stage' => FulfilmentStage::PICKED,
        ])->assertStatus(200);
        $this->asUser($operator)->postJson(self::URI, [
            'order_id' => $order->id, 'stage' => FulfilmentStage::NOT_STARTED,
        ])->assertStatus(200);

        $this->assertSame(
            0,
            DB::table(OrderFulfilment::TABLE)->count(),
            'the row is gone, from the ORDER\'s store'
        );
    }

    public function test_the_move_is_written_to_the_audit_log_with_both_stages(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $order = $this->orderIn($store, FulfilmentStateMachine::PENDING);

        $this->asUser($merchant)->postJson(self::URI, [
            'order_id' => $order->id, 'stage' => FulfilmentStage::PICKED,
        ])->assertStatus(200);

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
        $this->assertSame((int) $store->id, $new['store_id'] ?? null);
        $this->assertSame((int) $merchant->id, (int) $entry->user_id);
    }

    public function test_a_writer_that_claims_success_without_writing_is_not_believed(): void
    {
        /*
         * WHY THE DOOR RE-READS THE STORE OF RECORD INSTEAD OF TRUSTING THE WRITER'S BOOLEAN. The
         * service's write path catches `\Throwable` and its delete path answers false for a row
         * that had already gone, so "the writer said yes" and "the record says yes" are genuinely
         * different claims, and only the second is the one a merchant needs. A stub that reports
         * success and stores nothing is exactly that divergence.
         */
        [$merchant, $store] = $this->permittedTenant();
        $order = $this->orderIn($store, FulfilmentStateMachine::PENDING);

        $this->app->instance(OrderFulfilment::class, new class extends OrderFulfilment
        {
            public function record($storeId, $orderId, $stage, $actorId = null, $warehouseId = null): bool
            {
                return true;
            }
        });

        $response = $this->asUser($merchant)->postJson(self::URI, [
            'order_id' => $order->id, 'stage' => FulfilmentStage::PICKED,
        ]);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertNotSame(1, (int) $response->json('status'));
        $this->assertSame(
            FulfilmentStage::NOT_STARTED,
            $response->json('data.fulfilment_stage'),
            'and the client is told where the order really is, not where it was asked to go'
        );
        $this->assertSame(
            0,
            DB::table(OrderFulfilment::TABLE)->count(),
            'the premise: the stub really did store nothing'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Permission and tenant
    |--------------------------------------------------------------------------
    */

    public function test_another_stores_merchant_is_refused_and_the_stage_is_untouched(): void
    {
        [$merchantA, $storeA] = $this->permittedTenant();
        $order = $this->orderIn($storeA, FulfilmentStateMachine::PENDING);

        $this->asUser($merchantA)->postJson(self::URI, [
            'order_id' => $order->id, 'stage' => FulfilmentStage::PICKED,
        ])->assertStatus(200);

        [$merchantB] = $this->permittedTenant();

        $this->assertTrue(
            User::withoutGlobalScopes()->find($merchantB->id)->isAbleTo('Manage Order'),
            'the premise: merchant B HOLDS the permission, so the refusal can only be about ownership'
        );

        $response = $this->asUser($merchantB)->postJson(self::URI, [
            'order_id' => $order->id, 'stage' => FulfilmentStage::NOT_STARTED,
        ]);

        $this->assertSame(403, $response->getStatusCode(), 'another store\'s merchant was admitted');
        $this->assertNotSame(401, $response->getStatusCode(), 'a 401 force-logs-out the shipped app');
        $this->assertSame(
            FulfilmentStage::PICKED,
            app(OrderFulfilment::class)->stageFor($storeA->id, $order->id),
            'store A\'s pick was undone by store B'
        );
    }

    public function test_a_staff_member_holding_no_permission_is_refused(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $staff = $this->makeStaff($merchant, ['current_store' => $store->id]);
        $order = $this->orderIn($store, FulfilmentStateMachine::PENDING);

        $this->assertFalse(
            User::withoutGlobalScopes()->find($staff->id)->isAbleTo('Manage Order'),
            'the premise: this principal holds NOTHING, so the refusal is the permission limb'
        );

        $response = $this->asUser(User::find($staff->id))->postJson(self::URI, [
            'order_id' => $order->id, 'stage' => FulfilmentStage::PICKED,
        ]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNotSame(401, $response->getStatusCode());
        $this->assertSame(0, DB::table(OrderFulfilment::TABLE)->count());
    }

    public function test_the_platform_operator_is_admitted(): void
    {
        /*
         * CLAUDE.md: `isAbleTo()` alone REFUSES the platform operator, so a gate that did not test
         * operator status FIRST would lock them out of the support workflow. `OrderPolicy::allow()`
         * does, and this is the case that would catch a reordering.
         */
        [, $store] = $this->makeTenant();
        $operator = $this->operatorWithOwnStore();
        $order = $this->orderIn($store, FulfilmentStateMachine::PENDING);

        $this->asUser($operator)->postJson(self::URI, [
            'order_id' => $order->id, 'stage' => FulfilmentStage::PICKED,
        ])->assertStatus(200);

        $this->assertSame(
            FulfilmentStage::PICKED,
            app(OrderFulfilment::class)->stageFor($store->id, $order->id)
        );
    }

    public function test_a_shopper_token_passes_the_middleware_and_is_still_refused(): void
    {
        /*
         * THE MOST PRODUCTIVE PATTERN IN THIS CODEBASE, driven. `custom.auth` logs a `Customer`
         * token's owner into the `customers` guard, so the middleware ADMITS it while
         * `Auth::user()` — the `web` guard — stays null. A handler that read `auth()->id()` for
         * attribution and asked the policy nothing (or asked it about a null actor) would have let
         * a shopper of this very store move its fulfilment stages.
         */
        [, $store] = $this->permittedTenant();
        $order = $this->orderIn($store, FulfilmentStateMachine::PENDING);

        $customer = Customer::forceCreate([
            'first_name' => 'Parcel', 'last_name' => 'Buyer',
            'email' => 'buyer-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'), 'store_id' => $store->id,
        ]);

        $response = $this->withHeader(
            'Authorization',
            'Bearer ' . $customer->createToken('auth_token')->plainTextToken
        )->postJson(self::URI, ['order_id' => $order->id, 'stage' => FulfilmentStage::PICKED]);

        $this->assertNotSame(
            1,
            (int) $response->json('status'),
            'a shopper\'s token moved a merchant\'s fulfilment stage'
        );
        $this->assertNotSame(401, $response->getStatusCode(), 'a 401 force-logs-out the shipped app');
        $this->assertSame(0, DB::table(OrderFulfilment::TABLE)->count());
    }

    public function test_a_delivery_driver_token_passes_the_middleware_and_is_still_refused(): void
    {
        /*
         * THE SECOND HALF OF THE SAME TRAP, and CLAUDE.md is explicit that *a customer-token probe
         * cannot test the trap* on its own. A `DeliveryBoy` lands in the `deliveryboy` guard, and
         * `OrderPolicy::updateStatus` is type-hinted `User`, so a driver is never its actor — the
         * refusal has to come from this handler establishing that there IS a `User` first.
         */
        [, $store] = $this->permittedTenant();
        $order = $this->orderIn($store, FulfilmentStateMachine::PENDING);

        $driver = DeliveryBoy::forceCreate([
            'name' => 'Driver', 'email' => 'driver-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'), 'store_id' => $store->id,
            /* `delivery_boys.created_by` is NOT NULL and the model has no default, measured as a
               constraint violation rather than guessed at. */
            'created_by' => $store->created_by,
        ]);

        $order->deliveryboy_id = $driver->id;
        $order->save();

        $response = $this->withHeader(
            'Authorization',
            'Bearer ' . $driver->createToken('auth_token')->plainTextToken
        )->postJson(self::URI, ['order_id' => $order->id, 'stage' => FulfilmentStage::PICKED]);

        $this->assertNotSame(
            1,
            (int) $response->json('status'),
            'a driver\'s token moved a fulfilment stage'
        );
        $this->assertNotSame(401, $response->getStatusCode());
        $this->assertSame(0, DB::table(OrderFulfilment::TABLE)->count());
    }

    /*
    |--------------------------------------------------------------------------
    | Illegitimate transitions, each refused for its own reason
    |--------------------------------------------------------------------------
    */

    public function test_a_skipped_stage_is_refused_with_the_sequence_sentence(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $order = $this->orderIn($store, FulfilmentStateMachine::PENDING);

        $response = $this->asUser($merchant)->postJson(self::URI, [
            'order_id' => $order->id, 'stage' => FulfilmentStage::PACKED,
        ]);

        $this->assertSame(200, $response->getStatusCode(), 'the admin API refuses at HTTP 200');
        $this->assertSame(0, (int) $response->json('status'));
        $this->assertSame(
            FulfilmentStage::MESSAGE_NOT_ADJACENT,
            $response->json('data.message'),
            'keyed on the SENTENCE: `status: 0` alone is also what an unknown stage, an already-at '
            . 'stage, a missing order and an uninstalled table produce, and those are different facts'
        );
        $this->assertSame(FulfilmentStage::NOT_STARTED, $response->json('data.fulfilment_stage'));
        $this->assertSame(0, DB::table(OrderFulfilment::TABLE)->count());
    }

    public function test_a_stage_change_on_a_settled_order_is_refused_with_the_closed_sentence(): void
    {
        [$merchant, $store] = $this->permittedTenant();

        foreach (FulfilmentStateMachine::FORWARD_ONLY as $settled) {
            $order = $this->orderIn($store, $settled);

            $response = $this->asUser($merchant)->postJson(self::URI, [
                'order_id' => $order->id, 'stage' => FulfilmentStage::PICKED,
            ]);

            $this->assertSame(
                FulfilmentStage::MESSAGE_ORDER_SETTLED,
                $response->json('data.message'),
                'delivered_status ' . $settled . ' must be refused as closed'
            );
        }

        $this->assertSame(0, DB::table(OrderFulfilment::TABLE)->count());
    }

    public function test_an_unknown_stage_is_refused_with_the_vocabulary_sentence(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $order = $this->orderIn($store, FulfilmentStateMachine::PENDING);

        foreach ([
            'capitalised' => 'Picked',
            'a near miss' => 'picking',
            'a delivered_status word' => 'shipped',
            'empty' => '',
            'an array' => ['picked'],
            'a number' => 5,
        ] as $how => $junk) {
            $response = $this->asUser($merchant)->postJson(self::URI, [
                'order_id' => $order->id, 'stage' => $junk,
            ]);

            $this->assertSame(
                FulfilmentStage::MESSAGE_UNKNOWN_STAGE,
                $response->json('data.message'),
                $how . ' must be refused as unrecognised, by the machine and not by a validator '
                . 'rule that would be a second copy of the vocabulary'
            );
        }

        /* AND THE KEY ABSENT ALTOGETHER, which is the same fact and a different request shape. */
        $this->assertSame(
            FulfilmentStage::MESSAGE_UNKNOWN_STAGE,
            $this->asUser($merchant)->postJson(self::URI, ['order_id' => $order->id])
                ->json('data.message')
        );

        $this->assertSame(0, DB::table(OrderFulfilment::TABLE)->count());
    }

    public function test_repeating_the_stage_the_order_is_already_in_is_refused_by_name(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $order = $this->orderIn($store, FulfilmentStateMachine::PENDING);

        $this->asUser($merchant)->postJson(self::URI, [
            'order_id' => $order->id, 'stage' => FulfilmentStage::PICKED,
        ])->assertStatus(200);

        $response = $this->asUser($merchant)->postJson(self::URI, [
            'order_id' => $order->id, 'stage' => FulfilmentStage::PICKED,
        ]);

        $this->assertSame(
            FulfilmentStage::MESSAGE_ALREADY_AT_STAGE,
            $response->json('data.message')
        );
        $this->assertSame(
            1,
            DB::table(OrderFulfilment::TABLE)->count(),
            'and the row it already had is still the only one'
        );
    }

    public function test_a_missing_order_is_a_not_found_and_not_a_refusal(): void
    {
        /*
         * KEYED ON THE REASON. A 403 here would mean the policy had been handed a null order, and a
         * transition sentence would mean the rules had been asked about an order that does not
         * exist. The sentence is the only thing that tells those three apart on this surface,
         * because all of them are HTTP 200 with `status: 0`.
         */
        [$merchant] = $this->permittedTenant();

        $response = $this->asUser($merchant)->postJson(self::URI, [
            'order_id' => 999999, 'stage' => FulfilmentStage::PICKED,
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, (int) $response->json('status'));
        $this->assertSame('Order not found!', $response->json('data.message'));
    }

    /**
     * `GAP-393` — THE EXISTENCE ORACLE MUST NOT BE OPEN TO A PRINCIPAL THE TRADE DOES NOT COVER.
     *
     * Raised by the independent authorization review of this very endpoint. The case below
     * (`::test_the_two_refusals_are_told_apart_on_purpose`) pins a DELIBERATE trade for a `User`:
     * a merchant learns that a foreign order exists, because folding the two refusals together
     * would tell a store's own staff member that their employer's order does not exist. That
     * argument is sound and is kept.
     *
     * **IT ONLY APPLIES TO A `User`.** A shopper or a driver is refused for EVERY existing order
     * whatever its tenant, so there is no honesty benefit to buy with the disclosure — they paid
     * the cost with none of the benefit. And the cost is not hypothetical: `POST api/{slug}/register`
     * is declared with `['APILog']` and no auth, and ends in `createToken('auth_token',
     * ['storefront'])`. Abilities are decorative here (CLAUDE.md: `CheckAbilities` is imported in
     * `routes/api.php` and never used), so two unauthenticated requests mint a token that passes
     * `custom.auth` on an `api/admin` route. The route carries no `throttle`, so walking
     * `order_id` 1..N was free.
     *
     * So the principal-class limb now runs BEFORE the row is looked up. The merchant-facing
     * semantics are untouched — this is an ORDERING change, not a change to what a `User` is told.
     */
    public function test_a_shopper_cannot_tell_an_existing_order_from_an_absent_one(): void
    {
        [, $store] = $this->permittedTenant();
        $order = $this->orderIn($store, FulfilmentStateMachine::PENDING);

        $customer = Customer::forceCreate([
            'first_name' => 'Probe', 'last_name' => 'Walker',
            'email' => 'probe-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'), 'store_id' => $store->id,
        ]);
        $token = 'Bearer ' . $customer->createToken('auth_token')->plainTextToken;

        $existing = $this->withHeader('Authorization', $token)
            ->postJson(self::URI, ['order_id' => $order->id, 'stage' => FulfilmentStage::PICKED]);
        $absent = $this->withHeader('Authorization', $token)
            ->postJson(self::URI, ['order_id' => 999999, 'stage' => FulfilmentStage::PICKED]);

        $this->assertSame(
            $existing->getStatusCode(),
            $absent->getStatusCode(),
            'a shopper token is told apart an order that EXISTS (' . $existing->getStatusCode()
            . ') from one that does not (' . $absent->getStatusCode() . '), so walking order_id '
            . 'enumerates the platform. The merchant-side trade does not cover this principal.'
        );
        $this->assertSame(
            (string) $existing->getContent(),
            (string) $absent->getContent(),
            'the two answers differ in their BODY, which leaks the same fact the status was made '
            . 'not to leak'
        );
        $this->assertNotSame(401, $existing->getStatusCode(), 'a 401 force-logs-out the shipped app');
        $this->assertSame(0, DB::table(OrderFulfilment::TABLE)->count());
    }

    /** The same, for the other half of the tokenable trap. A customer probe alone proves nothing. */
    public function test_a_driver_cannot_tell_an_existing_order_from_an_absent_one(): void
    {
        [, $store] = $this->permittedTenant();
        $order = $this->orderIn($store, FulfilmentStateMachine::PENDING);

        $driver = DeliveryBoy::forceCreate([
            'name' => 'Probe Driver',
            'email' => 'driver-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'), 'store_id' => $store->id,
            /* NOT NULL with no model default -- the sibling case measured this as a constraint
               violation rather than guessing, and the same fixture is reused here. */
            'created_by' => $store->created_by,
        ]);
        $token = 'Bearer ' . $driver->createToken('auth_token')->plainTextToken;

        $existing = $this->withHeader('Authorization', $token)
            ->postJson(self::URI, ['order_id' => $order->id, 'stage' => FulfilmentStage::PICKED]);
        $absent = $this->withHeader('Authorization', $token)
            ->postJson(self::URI, ['order_id' => 999999, 'stage' => FulfilmentStage::PICKED]);

        $this->assertSame($existing->getStatusCode(), $absent->getStatusCode(),
            'a driver token enumerates the platform by order_id');
        $this->assertSame((string) $existing->getContent(), (string) $absent->getContent());
        $this->assertSame(0, DB::table(OrderFulfilment::TABLE)->count());
    }

    public function test_the_two_refusals_are_told_apart_on_purpose(): void
    {
        /*
         * THE EXISTENCE QUESTION, PINNED RATHER THAN QUIETLY DECIDED.
         *
         * A foreign order that EXISTS answers 403; an id that exists nowhere answers the not-found
         * envelope. So this door does tell a caller which `orders.id` values exist, and the
         * handler's own comment states the trade in full rather than claiming otherwise: what
         * leaks is a count of opaque sequential integers, folding the two together would tell a
         * store's own staff member that their employer's order does not exist, and the web twin
         * behaves identically.
         *
         * THIS CASE EXISTS SO THAT CHANGING IT IS A DECISION. Both halves are asserted, so a later
         * change in either direction fails here and whoever makes it has to read the reasoning.
         */
        [$merchantA] = $this->permittedTenant();
        [, $storeB] = $this->makeTenant();

        $foreign = $this->orderIn($storeB, FulfilmentStateMachine::PENDING);

        $existing = $this->asUser($merchantA)->postJson(self::URI, [
            'order_id' => $foreign->id, 'stage' => FulfilmentStage::PICKED,
        ]);
        $absent = $this->asUser($merchantA)->postJson(self::URI, [
            'order_id' => 999999, 'stage' => FulfilmentStage::PICKED,
        ]);

        $this->assertSame(403, $existing->getStatusCode(), 'a foreign order that exists');
        $this->assertSame(200, $absent->getStatusCode(), 'an id that exists nowhere');
        $this->assertSame('Order not found!', $absent->json('data.message'));

        /* Neither is a 401, which is the one answer that would log a merchant out of the app. */
        $this->assertNotSame(401, $existing->getStatusCode());
        $this->assertNotSame(401, $absent->getStatusCode());

        /* AND NEITHER REVEALS ANYTHING ELSE about the order it refused. */
        $this->assertStringNotContainsString(
            (string) $storeB->id,
            (string) $existing->getContent(),
            'the refusal named the order\'s store'
        );
    }

    public function test_a_non_numeric_order_id_is_refused_by_the_validator_and_not_by_coercion(): void
    {
        /*
         * KEYED ON THE VALIDATOR'S OWN SENTENCE, and the first draft was not — it asserted only
         * `status: 0` and "not the stage sentence", which a handler with NO `integer` rule also
         * satisfies: `Order::find('all')` answers null on SQLite and the request falls through to
         * "Order not found!". MEASURED: a mutant replacing the rule with `nullable` SURVIVED that
         * draft. It is not a cosmetic difference — `OrderFulfilment::orderKey()`'s own docblock
         * records that **MySQL coerces `'5abc'` to row 5** in a `WHERE id = ?` comparison, and
         * production is MySQL while this suite is SQLite, so the only place the difference can be
         * caught is the sentence.
         */
        [$merchant] = $this->permittedTenant();

        foreach (['all', '5abc', 0, -1] as $junk) {
            $response = $this->asUser($merchant)->postJson(self::URI, [
                'order_id' => $junk, 'stage' => FulfilmentStage::PICKED,
            ]);

            $this->assertSame(0, (int) $response->json('status'), var_export($junk, true));
            $this->assertNotSame(401, $response->getStatusCode());
            $this->assertNotSame(
                'Order not found!',
                $response->json('data.message'),
                var_export($junk, true) . ' reached the order lookup, so no `integer|min:1` rule '
                . 'stopped it — and on MySQL a value like `5abc` coerces to row 5 there'
            );
            $this->assertNotSame(
                FulfilmentStage::MESSAGE_UNKNOWN_STAGE,
                $response->json('data.message'),
                'a malformed order id must not be reported as a stage-vocabulary problem'
            );
        }
    }

    public function test_the_attribution_is_the_authenticated_principal_and_never_request_input(): void
    {
        /*
         * MEASURED GAP, not a hypothetical: a mutant taking `recorded_by` from
         * `$request->input('recorded_by', $actor->id)` SURVIVED the whole first draft of this file,
         * because no case sent the field. `recorded_by` is the audit trail of who picked a parcel,
         * so a caller able to name it could sign another member of staff's name to their own work.
         */
        [$merchant, $store] = $this->permittedTenant();
        [, $foreignStore] = $this->makeTenant();
        $someoneElse = $this->makeStaff($merchant, ['current_store' => $store->id]);
        $order = $this->orderIn($store, FulfilmentStateMachine::PENDING);

        $this->asUser($merchant)->postJson(self::URI, [
            'order_id' => $order->id,
            'stage' => FulfilmentStage::PICKED,
            'recorded_by' => $someoneElse->id,
            'actor_id' => $someoneElse->id,
            'user_id' => $someoneElse->id,
            /*
             * `GAP-393` — AND `store_id`, WHICH THE SAME REVIEW FOUND THIS CASE DID NOT SEND.
             *
             * The handler's own docblock claims "no `store_id` is accepted at all", and that claim
             * was pinned by NOTHING: the two store-derivation cases catch a mutant that swaps in
             * `getCurrentStore()`, but they cannot catch one reading
             * `$request->input('store_id', $order->store_id)`, because its default is the right
             * answer and no case sent the key. **This is the identical shape to the `recorded_by`
             * gap recorded above** — a field nobody sends is a field no mutant has to survive —
             * found twice in one file, which is why the key is sent here with ANOTHER STORE'S id
             * rather than a plausible one.
             */
            'store_id' => $foreignStore->id,
        ])->assertStatus(200);

        $this->assertSame(
            (int) $merchant->id,
            (int) DB::table(OrderFulfilment::TABLE)->where('order_id', $order->id)->value('recorded_by'),
            'the stage was attributed to whoever the request named rather than to the caller'
        );
        $this->assertNotSame(
            (int) $someoneElse->id,
            (int) $merchant->id,
            'the premise: the two principals really are different people'
        );

        $this->assertSame(
            (int) $store->id,
            (int) DB::table(OrderFulfilment::TABLE)->where('order_id', $order->id)->value('store_id'),
            'the stage row was filed under a store the CALLER named rather than the order\'s own'
        );
        $this->assertSame(
            (int) $store->id,
            (int) DB::table('audit_logs')->orderByDesc('id')->value('store_id'),
            'the audit row was filed under a store the CALLER named rather than the order\'s own'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | The warehouse the goods came off
    |--------------------------------------------------------------------------
    */

    public function test_a_warehouse_named_on_the_pick_is_checked_against_the_orders_store(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        [, $otherStore] = $this->makeTenant();
        $order = $this->orderIn($store, FulfilmentStateMachine::PENDING);

        $mine = WarehouseInventory::createWarehouse($store->id, ['name' => 'Bay 1', 'is_default' => 0]);
        $foreign = WarehouseInventory::createWarehouse($otherStore->id, ['name' => 'Bay 9', 'is_default' => 0]);

        $this->asUser($merchant)->postJson(self::URI, [
            'order_id' => $order->id, 'stage' => FulfilmentStage::PICKED, 'warehouse_id' => $foreign,
        ])->assertStatus(200);

        $this->assertNull(
            DB::table(OrderFulfilment::TABLE)->where('order_id', $order->id)->value('warehouse_id'),
            'a warehouse belonging to another store must not be attributed to this pick, and the '
            . 'question is asked of the ORDER\'s store rather than of anything the caller supplied'
        );

        $this->asUser($merchant)->postJson(self::URI, [
            'order_id' => $order->id, 'stage' => FulfilmentStage::PACKED,
        ])->assertStatus(200);
        $this->asUser($merchant)->postJson(self::URI, [
            'order_id' => $order->id, 'stage' => FulfilmentStage::PICKED, 'warehouse_id' => $mine,
        ])->assertStatus(200);

        $this->assertSame(
            (int) $mine,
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

    private function orderIn(Store $store, $deliveredStatus): Order
    {
        return $this->makeOrder($store, [
            'delivered_status' => $deliveredStatus,
            'payment_status' => 'Paid',
        ]);
    }
}
