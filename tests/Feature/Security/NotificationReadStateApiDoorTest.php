<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\MerchantNotificationController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Store;
use App\Models\StoreNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;

/**
 * `P02-K12` — THE TWO ADMIN-API DOORS THAT WRITE A MERCHANT'S NOTIFICATION READ STATE.
 * =================================================================================================
 *
 * The shipped Flutter admin app's `markAsRead` / `markAllAsRead` mutated an in-memory list and a
 * `Prefs` set of "tapped" ids and **made no request at all**, so every reading a merchant did was
 * destroyed by the next refresh, a second device never saw it, and the web bell never moved —
 * while `store_notifications.is_read` was already on that app's wire and already written by the web
 * panel. These two routes are where the write goes.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS BEING TESTED IS AN ADAPTER, SO THE CASES ARE ABOUT THE SEAM AND ABOUT THE ROWS
 * -------------------------------------------------------------------------------------------------
 *
 * The handlers are `MerchantNotificationController::apiMarkRead` / `::apiMarkAllRead`, which parse
 * one body key and delegate to the reviewed web writers. Nothing in them re-decides who may write
 * what — so every case below asserts the **stored row** through `DB::table()` as well as the
 * answer, because "the response said no" and "nothing was written" are different facts and only the
 * second one is the control. (`StoreNotification` is one of the models that is NOT `Cachable`, so an
 * Eloquent read here would not have been serving a cached row — asserted raw anyway, because the
 * question is about the table.)
 *
 * -------------------------------------------------------------------------------------------------
 * NEVER 401 FOR AN AUTHENTICATED PRINCIPAL, AND THE ONE PLACE 401 IS RIGHT
 * -------------------------------------------------------------------------------------------------
 *
 * The shipped app force-clears its session on any 401 (`network.dart`'s `case 401:` calls
 * `onUnauthorized()`), so a 401 for a merchant who may not mark a notification would sign them out
 * of the whole app mid-task. Every refusal case below asserts `assertNotSame(401, …)`. The one 401
 * that is correct is `custom.auth`'s own, for a request carrying NO token — which is a token that
 * is not there, and a forced logout is the right answer to it.
 *
 * -------------------------------------------------------------------------------------------------
 * THE THREE PRINCIPALS A `custom.auth` DOOR REALLY ADMITS
 * -------------------------------------------------------------------------------------------------
 *
 * `custom.auth` logs a token's owner into whichever guard matches the TOKENABLE CLASS —
 * `Customer`→`customers`, `User`→`web`, `DeliveryBoy`→`deliveryboy`. So a shopper's token and a
 * driver's token both PASS the middleware while `auth()->user()` (the `web` guard, which these
 * handlers read) stays null, and *a customer-token probe cannot test the trap on its own*. Both are
 * driven here beside the merchant.
 *
 * AND BECAUSE `ApiResponser::error()` ANSWERS HTTP **200**, A STATUS CODE CANNOT TELL ADMISSION
 * FROM REFUSAL on this surface. Each case keys on `status` and on the stored row, never on 200.
 */
class NotificationReadStateApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const MARK_ONE = '/api/admin/notification/mark-as-read';

    private const MARK_ALL = '/api/admin/notification/mark-all-as-read';

    /*
    |--------------------------------------------------------------------------
    | The routes are really there, and they did not take the courier's away
    |--------------------------------------------------------------------------
    */

    public function test_both_routes_exist_under_the_admin_prefix_and_carry_the_api_middleware(): void
    {
        foreach ([
            'api/admin/notification/mark-as-read' => 'apiMarkRead',
            'api/admin/notification/mark-all-as-read' => 'apiMarkAllRead',
        ] as $uri => $method) {
            /*
             * READ FROM THE BOOTED ROUTER AND KEYED ON THE ACTION, not on the route file as text:
             * a later declaration of the same method+URI REPLACES the earlier one, so the file and
             * the dispatcher's table can disagree about both the handler and the middleware.
             */
            $route = collect(RouteFacade::getRoutes()->getRoutes())
                ->first(fn ($candidate) => $candidate->uri() === $uri && in_array('POST', $candidate->methods(), true));

            $this->assertNotNull($route, $uri . ' is not a POST route, so the app has nowhere to '
                . 'write read state and every assertion below would be satisfied by a 404');

            $this->assertSame(
                MerchantNotificationController::class . '@' . $method,
                $route->getActionName()
            );

            foreach (['custom.auth', 'AdminApiLog'] as $expected) {
                $this->assertContains($expected, $route->gatherMiddleware(),
                    $uri . ' lost `' . $expected . '`, which every sibling admin API route carries');
            }
        }
    }

    /**
     * THE PLURAL PATHS STILL BELONG TO THE COURIER APP, WHICH IS WHY THESE TWO ARE SINGULAR.
     *
     * `notifications/mark-as-read` (POST) and `notifications/mark-all-as-read` (**GET**) were
     * already declared in the same group against `DeliveryBoyNotificationController` — the courier
     * app's own read state, on a different table. A later declaration of the same method+URI
     * replaces the earlier one and silently drops its middleware, so re-declaring either plural
     * path would have taken the courier's route away with nothing to say so. This is the case that
     * would catch a later "tidy-up" that pluralises these two.
     */
    public function test_the_courier_apps_plural_routes_are_untouched(): void
    {
        $expected = [
            'api/admin/notifications/mark-as-read' => ['POST', 'markAsRead'],
            'api/admin/notifications/mark-all-as-read' => ['GET', 'markAllAsRead'],
        ];

        foreach ($expected as $uri => [$verb, $method]) {
            $route = collect(RouteFacade::getRoutes()->getRoutes())
                ->first(fn ($candidate) => $candidate->uri() === $uri && in_array($verb, $candidate->methods(), true));

            $this->assertNotNull($route, $uri . ' (' . $verb . ') is gone — the courier app calls it');

            $this->assertSame(
                \App\Http\Controllers\DeliveryBoyNotificationController::class . '@' . $method,
                $route->getActionName(),
                $uri . ' no longer points at the courier controller, which is what a pluralised '
                . 'merchant route would do to it'
            );
        }
    }

    public function test_an_anonymous_call_is_refused_by_the_middleware_and_writes_nothing(): void
    {
        [, $store] = $this->permittedTenant();
        $notification = $this->notificationIn($store);

        $response = $this->postJson(self::MARK_ONE, [
            'store_id' => (string) $store->id,
            'notification_id' => $notification->id,
        ]);

        /* 401 is correct HERE AND ONLY HERE: `custom.auth`'s answer for a token that is not there,
           unchanged by this slice. */
        $this->assertSame(401, $response->getStatusCode());
        $this->assertFalse($this->isRead($notification->id));

        $this->assertSame(401, $this->postJson(self::MARK_ALL, [
            'store_id' => (string) $store->id,
        ])->getStatusCode());
        $this->assertFalse($this->isRead($notification->id));
    }

    /*
    |--------------------------------------------------------------------------
    | The positive control: the workflow a merchant can actually perform
    |--------------------------------------------------------------------------
    */

    public function test_the_owning_merchant_marks_one_notification_read_and_the_count_falls(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $first = $this->notificationIn($store);
        $second = $this->notificationIn($store);

        $response = $this->asUser($merchant)->postJson(self::MARK_ONE, [
            'store_id' => (string) $store->id,
            'notification_id' => $first->id,
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, (int) $response->json('status'),
            'the owning merchant was refused: ' . (string) $response->json('data.message'));

        /* THE FIGURE, not merely its presence: two unread, one marked, one left. A handler that
           answered a constant would pass a presence assertion. */
        $this->assertSame(1, $response->json('data.unread_count'));

        $this->assertTrue($this->isRead($first->id), 'the row was not written');
        $this->assertFalse($this->isRead($second->id), 'a row nobody named was written too');
    }

    public function test_the_owning_merchant_marks_every_notification_read_in_one_call(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $first = $this->notificationIn($store);
        $second = $this->notificationIn($store);

        $response = $this->asUser($merchant)->postJson(self::MARK_ALL, [
            'store_id' => (string) $store->id,
        ]);

        $this->assertSame(1, (int) $response->json('status'),
            'mark-all refused: ' . (string) $response->json('data.message'));
        $this->assertSame(0, $response->json('data.unread_count'));

        $this->assertTrue($this->isRead($first->id));
        $this->assertTrue($this->isRead($second->id));
    }

    /**
     * THE ENVELOPE DOES NOT DEPEND ON THE CLIENT SENDING `Accept: application/json`.
     *
     * `marked()` answers a REDIRECT unless `expectsJson()`, because the web notification list posts
     * a real `<form>` and must work with no JavaScript. `apiMarkRead()` therefore delegates a
     * request that asks for JSON. Without that, a token-bearing client that omits the header gets a
     * 302 with no count in it — and Laravel's own `post()` helper sends no Accept header, which is
     * exactly what this case uses, so the mutation of removing that line is killed here.
     */
    public function test_the_answer_is_the_api_envelope_even_without_an_accept_header(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $notification = $this->notificationIn($store);

        $response = $this->asUser($merchant)->post(self::MARK_ONE, [
            'store_id' => (string) $store->id,
            'notification_id' => $notification->id,
        ]);

        $this->assertSame(200, $response->getStatusCode(),
            'a client with no Accept header was redirected instead of answered');
        $this->assertSame(1, (int) $response->json('status'));
        $this->assertSame(0, $response->json('data.unread_count'));
        $this->assertTrue($this->isRead($notification->id));
    }

    /*
    |--------------------------------------------------------------------------
    | The verdict: an unpermissioned staff member of the owning store
    |--------------------------------------------------------------------------
    */

    public function test_a_staff_member_without_the_notifications_permission_is_refused(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $notification = $this->notificationIn($store);
        $staff = $this->makeStaff($merchant, ['current_store' => $store->id]);

        $this->assertFalse(
            User::withoutGlobalScopes()->find($staff->id)->isAbleTo('Manage Order'),
            'the premise: this principal holds NOTHING, so the refusal is the permission limb'
        );

        $response = $this->asUser(User::findOrFail($staff->id))->postJson(self::MARK_ONE, [
            'store_id' => (string) $store->id,
            'notification_id' => $notification->id,
        ]);

        $this->assertNotSame(1, (int) $response->json('status'),
            'a staff member holding no order permission marked an order notification read');
        $this->assertNotSame(401, $response->getStatusCode(), 'a 401 force-logs-out the shipped app');
        $this->assertFalse($this->isRead($notification->id));

        /* And mark-all from the same principal writes nothing either — a mass write is the one
           that cannot be undone, because there is no mark-unread anywhere. */
        $this->asUser(User::findOrFail($staff->id))->postJson(self::MARK_ALL, [
            'store_id' => (string) $store->id,
        ]);

        $this->assertFalse($this->isRead($notification->id));
    }

    /**
     * THE WRITE IS SCOPED BY THE SAME PREDICATE AS THE READ — a type this caller may not READ
     * cannot be MARKED either.
     *
     * This is the fact that makes the adapter safe to be thin, and it is measurable only with a
     * principal who may read ONE type and not another: `metric_threshold_breached` is gated on
     * `Manage Reports` and `order_created` on `Manage Order`, so a holder of the first can mark the
     * first and not the second. A gate copied into the adapter "per screen" would have admitted
     * both, and no single-permission test could have told the difference.
     */
    public function test_a_notification_of_an_unreadable_type_cannot_be_marked_while_a_readable_one_can(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::findOrFail($merchant->id), 'Manage Reports');
        $merchant = User::findOrFail($merchant->id);

        $order = $this->notificationIn($store, 'order_created');
        $metric = $this->notificationIn($store, 'metric_threshold_breached');

        $refused = $this->asUser($merchant)->postJson(self::MARK_ONE, [
            'store_id' => (string) $store->id,
            'notification_id' => $order->id,
        ]);

        $this->assertNotSame(1, (int) $refused->json('status'),
            'a `Manage Reports` holder marked an ORDER notification, whose message carries a price');
        $this->assertNotSame(401, $refused->getStatusCode());
        $this->assertFalse($this->isRead($order->id));

        /* THE CONTROL that makes the refusal above about the TYPE and not about the principal:
           the same caller, the same route, a notification they may read. */
        $admitted = $this->asUser($merchant)->postJson(self::MARK_ONE, [
            'store_id' => (string) $store->id,
            'notification_id' => $metric->id,
        ]);

        $this->assertSame(1, (int) $admitted->json('status'),
            'the premise failed: this caller cannot mark the type they ARE permitted, so the '
            . 'refusal above proves nothing about types: ' . (string) $admitted->json('data.message'));
        $this->assertTrue($this->isRead($metric->id));

        /* And mark-all touches only the readable type. */
        $this->notificationIn($store, 'metric_threshold_breached');
        $this->asUser($merchant)->postJson(self::MARK_ALL, ['store_id' => (string) $store->id]);

        $this->assertFalse($this->isRead($order->id),
            'mark-all marked a type this caller may not read');
    }

    /*
    |--------------------------------------------------------------------------
    | The tenancy control
    |--------------------------------------------------------------------------
    */

    public function test_another_stores_merchant_is_refused_and_the_row_is_untouched(): void
    {
        [, $storeA] = $this->permittedTenant();
        $notification = $this->notificationIn($storeA);

        [$merchantB] = $this->permittedTenant();

        $this->assertTrue(
            User::withoutGlobalScopes()->find($merchantB->id)->isAbleTo('Manage Order'),
            'the premise: merchant B HOLDS the permission, so the refusal can only be about the store'
        );

        $response = $this->asUser($merchantB)->postJson(self::MARK_ONE, [
            'store_id' => (string) $storeA->id,
            'notification_id' => $notification->id,
        ]);

        $this->assertNotSame(1, (int) $response->json('status'),
            'another store\'s merchant marked this store\'s notification read');
        $this->assertNotSame(401, $response->getStatusCode(), 'a 401 force-logs-out the shipped app');
        $this->assertFalse($this->isRead($notification->id));
    }

    /**
     * `store_id` IN THE BODY IS A SELECTOR AND NOTHING WIDENS ON IT.
     *
     * CLAUDE.md records four defects from predicates built out of caller-supplied input. The store
     * these handlers write is resolved from the authenticated principal, so posting another store's
     * id cannot reach that store's rows — and posting one's OWN id is inert too, which is the half
     * that proves the key is not read at all rather than merely validated.
     */
    public function test_the_posted_store_id_is_inert_in_both_directions(): void
    {
        [$merchantA, $storeA] = $this->permittedTenant();
        [, $storeB] = $this->permittedTenant();

        $mine = $this->notificationIn($storeA);
        $theirs = $this->notificationIn($storeB);

        /* A: naming store B while marking store B's row — refused, because the PRINCIPAL is on
           store A. */
        $this->asUser($merchantA)->postJson(self::MARK_ONE, [
            'store_id' => (string) $storeB->id,
            'notification_id' => $theirs->id,
        ]);

        $this->assertFalse($this->isRead($theirs->id),
            'a posted store_id selected another tenant\'s row');

        /* B: naming store B while marking their OWN row — admitted, because the posted value is
           not read. A handler that validated it would refuse here, which would be a new refusal
           for a client that is already coherent with itself. */
        $response = $this->asUser($merchantA)->postJson(self::MARK_ONE, [
            'store_id' => (string) $storeB->id,
            'notification_id' => $mine->id,
        ]);

        $this->assertSame(1, (int) $response->json('status'),
            'the posted store_id changed the answer for the caller\'s own row: '
            . (string) $response->json('data.message'));
        $this->assertTrue($this->isRead($mine->id));

        /* C: no `store_id` at all — the key is optional because it is never read. */
        $also = $this->notificationIn($storeA);

        $this->assertSame(1, (int) $this->asUser($merchantA)->postJson(self::MARK_ONE, [
            'notification_id' => $also->id,
        ])->json('status'));
        $this->assertTrue($this->isRead($also->id));
    }

    /*
    |--------------------------------------------------------------------------
    | The two other principals `custom.auth` admits
    |--------------------------------------------------------------------------
    */

    public function test_a_shopper_token_passes_the_middleware_and_is_still_refused(): void
    {
        [, $store] = $this->permittedTenant();
        $notification = $this->notificationIn($store);

        $customer = Customer::forceCreate([
            'first_name' => 'Read', 'last_name' => 'State',
            'email' => 'shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'), 'store_id' => $store->id,
        ]);

        $token = 'Bearer ' . $customer->createToken('auth_token')->plainTextToken;

        $response = $this->withHeader('Authorization', $token)->postJson(self::MARK_ONE, [
            'store_id' => (string) $store->id,
            'notification_id' => $notification->id,
        ]);

        $this->assertNotSame(1, (int) $response->json('status'),
            'a shopper\'s token marked a merchant\'s notification read');
        $this->assertNotSame(401, $response->getStatusCode(), 'a 401 force-logs-out the shipped app');
        $this->assertSame(403, $response->getStatusCode(),
            'the refusal is the no-`User`-on-the-web-guard limb, which answers 403');
        $this->assertFalse($this->isRead($notification->id));

        $this->withHeader('Authorization', $token)->postJson(self::MARK_ALL, [
            'store_id' => (string) $store->id,
        ]);

        $this->assertFalse($this->isRead($notification->id));
    }

    public function test_a_delivery_driver_token_passes_the_middleware_and_is_still_refused(): void
    {
        /* CLAUDE.md is explicit that *a customer-token probe cannot test the trap* on its own: a
           `DeliveryBoy` lands in the `deliveryboy` guard, and these handlers read `auth()->user()`
           — the `web` guard — so the refusal has to come from there being no `User` at all. */
        [, $store] = $this->permittedTenant();
        $notification = $this->notificationIn($store);

        $driver = DeliveryBoy::forceCreate([
            'name' => 'Driver',
            'email' => 'driver-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => $store->id,
            /* `delivery_boys.created_by` is NOT NULL with no model default. */
            'created_by' => $store->created_by,
        ]);

        $token = 'Bearer ' . $driver->createToken('auth_token')->plainTextToken;

        $response = $this->withHeader('Authorization', $token)->postJson(self::MARK_ONE, [
            'store_id' => (string) $store->id,
            'notification_id' => $notification->id,
        ]);

        $this->assertNotSame(1, (int) $response->json('status'),
            'a driver\'s token marked a merchant\'s notification read');
        $this->assertNotSame(401, $response->getStatusCode());
        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse($this->isRead($notification->id));

        $this->withHeader('Authorization', $token)->postJson(self::MARK_ALL, [
            'store_id' => (string) $store->id,
        ]);

        $this->assertFalse($this->isRead($notification->id));
    }

    /*
    |--------------------------------------------------------------------------
    | The operator, whose mass write is the one that could not be undone
    |--------------------------------------------------------------------------
    */

    /**
     * THE OPERATOR'S MARK-ALL IS CONFINED TO THE STORE THEY ARE LOOKING AT.
     *
     * `scope()` deliberately omits the store predicate for the platform operator, because reading
     * across stores is their contract. A WRITE is a different contract: without `markAllRead()`'s
     * own limb, one POST by a `super admin` flipped `is_read` on EVERY tenant's rows at once, with
     * no mark-unread anywhere to undo it. The second store here is what makes that measurable.
     */
    public function test_the_operators_mark_all_does_not_reach_another_tenants_rows(): void
    {
        [, $storeB] = $this->permittedTenant();
        $theirs = $this->notificationIn($storeB);

        $operator = $this->makePlatformAdmin();
        $storeA = $this->makeStore($operator);
        $operator->current_store = $storeA->id;
        $operator->save();
        $operator = User::findOrFail($operator->id);

        $ours = $this->notificationIn($storeA);

        $response = $this->asUser($operator)->postJson(self::MARK_ALL, [
            'store_id' => (string) $storeA->id,
        ]);

        $this->assertSame(1, (int) $response->json('status'),
            'the operator was refused, so this case measures a refusal rather than the limb: '
            . (string) $response->json('data.message'));

        $this->assertTrue($this->isRead($ours->id),
            'the premise: the operator\'s own store WAS marked, so the untouched row below is the '
            . 'store predicate and not a write that failed entirely');
        $this->assertFalse($this->isRead($theirs->id),
            'ONE POST BY THE OPERATOR CLEARED ANOTHER TENANT\'S BADGE, and there is no mark-unread '
            . 'anywhere to undo it');
    }

    /**
     * AN OPERATOR WHO IS NOT LOOKING AT A STORE MARKS NOTHING, which is the honest answer:
     * `getCurrentStore()` answers the literal **1** for a `super admin` whose `current_store` is
     * empty, so confining the write through it would silently mass-mark whichever tenant happens to
     * be store 1. `markAllRead()` reads `$user->current_store` directly for exactly this.
     */
    public function test_an_operator_with_no_current_store_marks_nothing(): void
    {
        [, $store] = $this->permittedTenant();
        $notification = $this->notificationIn($store);

        $operator = $this->makePlatformAdmin(['current_store' => null]);

        $response = $this->asUser(User::findOrFail($operator->id))->postJson(self::MARK_ALL, [
            'store_id' => (string) $store->id,
        ]);

        $this->assertNotSame(401, $response->getStatusCode());
        $this->assertFalse($this->isRead($notification->id),
            'an operator with no current store marked a tenant\'s rows read');
    }

    /*
    |--------------------------------------------------------------------------
    | The identifier is parsed strictly, and an absent row is a 404
    |--------------------------------------------------------------------------
    */

    /**
     * `filter_var(FILTER_VALIDATE_INT)` AND NOT `is_numeric`, driven rather than read.
     *
     * `is_numeric` accepts `'5.9'` and rejects `'5abc'`, while MySQL coerces `'5abc'` to row 5 in a
     * `WHERE id = ?` comparison — so the lax parse would have marked a row whose id the caller
     * never sent. The row is created FIRST so that a coercion would have something to hit; a case
     * with no such row passes whether the parse is strict or not.
     */
    public function test_a_notification_id_that_is_not_an_integer_is_refused_and_coerces_nothing(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $notification = $this->notificationIn($store);

        foreach ([$notification->id . 'abc', '  ', '1.9', 0, -1, ['a'], null] as $hostile) {
            $response = $this->asUser($merchant)->postJson(self::MARK_ONE, [
                'store_id' => (string) $store->id,
                'notification_id' => $hostile,
            ]);

            $this->assertSame(404, $response->getStatusCode(),
                'an id of ' . var_export($hostile, true) . ' was not refused as a missing row');
            $this->assertSame(0, (int) $response->json('status'));
            $this->assertNotSame(401, $response->getStatusCode());
        }

        $this->assertFalse($this->isRead($notification->id),
            'a non-integer id was coerced onto a real row');

        /* THE CONTROL: the same caller and route with the integer id really do work, so the seven
           refusals above are about the parse and not about a door that refuses everything. */
        $this->assertSame(1, (int) $this->asUser($merchant)->postJson(self::MARK_ONE, [
            'store_id' => (string) $store->id,
            'notification_id' => $notification->id,
        ])->json('status'));
        $this->assertTrue($this->isRead($notification->id));
    }

    public function test_an_absent_row_is_a_404_and_not_a_claim_that_it_was_marked(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $this->notificationIn($store);

        $absent = (int) DB::table('store_notifications')->max('id') + 1000;

        $response = $this->asUser($merchant)->postJson(self::MARK_ONE, [
            'store_id' => (string) $store->id,
            'notification_id' => $absent,
        ]);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(0, (int) $response->json('status'));
        $this->assertNotSame(401, $response->getStatusCode());

        /* NO `unread_count` ON A REFUSAL. The client reads an absent count as "keep what you have";
           a `0` sent to mean "unknown" would clear a merchant's badge. */
        $this->assertNull($response->json('data.unread_count'),
            'a refusal carried a count, which the client would adopt as the truth');
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: Store} a merchant holding `Manage Order`, and their store */
    private function permittedTenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        /* Laratrust, not spatie: `permissions_as_gates` is false, so a Gate grant is invisible to
           `isAbleTo()` and `grantPermission()` makes the real row, role and assignment. */
        $this->grantPermission(User::findOrFail($merchant->id), 'Manage Order');

        return [User::findOrFail($merchant->id), $store];
    }

    private function notificationIn(Store $store, string $type = 'order_created'): StoreNotification
    {
        return StoreNotification::forceCreate([
            'store_id' => $store->id,
            'type' => $type,
            'title' => 'SS-P02-K12 ' . $type,
            'message' => 'SS-P02-K12 message for ' . $type,
            'is_read' => false,
        ]);
    }

    /** Read raw: the question is about the table, never about an instance. */
    private function isRead($notificationId): bool
    {
        return (bool) DB::table('store_notifications')->where('id', $notificationId)->value('is_read');
    }

    private function asUser(User $user)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $user->createToken('auth_token')->plainTextToken
        );
    }
}
