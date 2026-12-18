<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\WarehouseController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use App\Services\WarehouseInventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-001` (PLACE CRUD) — THE WAREHOUSE-PLACE WRITE DOORS: THE GATE, THE FIELD RULES, EVERY REFUSAL.
 * =================================================================================================
 *
 * `POST api/admin/warehouses` CREATES a warehouse, `POST api/admin/warehouses/{warehouse}` RENAMES
 * one and `DELETE api/admin/warehouses/{warehouse}` REMOVES one. They are the phone's twin of the web
 * `warehouses` resource ({@see WarehouseController::store()}/`update()`/`destroy()`), and they complete
 * the warehouse write parity: the app already had the read doors and the two STOCK writes (allocate,
 * transfer), but no way to add a second warehouse or rename one.
 *
 * **THESE ARE THE PLACE WRITES, NOT THE STOCK WRITES, AND THAT IS WHY THEY GET A FILE OF THEIR OWN.**
 * Its sibling {@see WarehouseApiWriteDoorTest} drives `allocate`/`transfer`, which move UNITS between
 * places and preserve the sellable total; nothing here touches `products.product_stock`. Deleting a
 * place moves its allocations into the default's derived remainder, so the sellable total is untouched
 * either way — which is the web twin's own invariant, measured there, and re-stated rather than
 * re-derived.
 *
 * **A PRINCIPAL PER LIMB, BECAUSE THE GATE HAS THREE AND THE ORDER IS THE CONTROL.** The gate is
 * {@see WarehouseController::permits()}, the same method the read and stock-write doors call, and the
 * lesson its siblings paid for is carried here: `isAbleTo()` ALONE REFUSES THE PLATFORM OPERATOR, so
 * a test driving only a merchant proves nothing about limb 1, and `MerchantPermissions::names()`
 * answers the WILDCARD for anyone `UserPolicy::isOperator()` accepts, so limb 1 is a short-circuit no
 * test can isolate.
 *
 * **EVERY REFUSAL IS KEYED ON ITS REASON.** `ApiResponser::error()` answers HTTP **200** with
 * `status: 0`, so a gate refusal, a blank name, an over-long field and a locked default are the same
 * envelope and four different facts. Each case asserts the sentence, and the "nothing happened" cases
 * read the `warehouses` table back through `DB::table()` — a refusal that reported itself correctly
 * while writing anyway is the defect a write door exists to avoid.
 *
 * @see \App\Http\Controllers\Api\WarehouseApiController
 * @see \App\Http\Controllers\WarehouseController  the web twin whose gate, field rules and sentences these import
 */
final class WarehousePlaceWriteDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const CREATE_URI = '/api/admin/warehouses';

    /** Laravel resolves `{warehouse}` from the path, so the id is appended by each case. */
    private const PLACE_URI = '/api/admin/warehouses/';

    /** PREMISE: without the tables every refusal asserted below is the UNAVAILABLE one. */
    public function test_the_premise_that_the_dimension_is_installed(): void
    {
        $this->assertTrue(
            WarehouseInventory::available(),
            'the warehouse tables are absent from the test schema, so every case here would be '
            . 'measuring REFUSED_NOT_INSTALLED and nothing else'
        );
    }

    /**
     * PREMISE: each place-write route is declared ONCE and carries both middlewares.
     *
     * A later declaration REPLACES an earlier one for the same method+URI in this codebase and
     * silently drops the earlier middleware, and module route files load from `app->booted()`. The
     * sibling {@see WarehouseApiDoorTest} pins the WHOLE seven-route surface; this premise pins the
     * three new ones specifically, because a duplicate would leave an unauthenticated door that every
     * other case in this file still passes against.
     */
    public function test_the_premise_that_the_three_place_doors_are_declared_once_and_guarded(): void
    {
        $placeMethods = ['storePlace', 'updatePlace', 'destroyPlace'];
        $declared = [];

        foreach (app('router')->getRoutes() as $route) {
            $action = (string) $route->getActionName();

            if (! str_starts_with($action, \App\Http\Controllers\Api\WarehouseApiController::class)) {
                continue;
            }

            if (! in_array($this->method($action), $placeMethods, true)) {
                continue;
            }

            $verb = in_array('DELETE', $route->methods(), true) ? 'DELETE' : 'POST';
            $declared[$verb . ' ' . $route->uri()][] = $route->gatherMiddleware();
        }

        ksort($declared);

        $this->assertSame(
            [
                'DELETE api/admin/warehouses/{warehouse}',
                'POST api/admin/warehouses',
                'POST api/admin/warehouses/{warehouse}',
            ],
            array_keys($declared),
            'the warehouse PLACE write surface is not the three doors this file drives. RENAME is a '
            . 'POST and not a PUT by the admin group\'s own convention; REMOVE is a real DELETE.'
        );

        foreach ($declared as $key => $declarations) {
            $this->assertCount(1, $declarations, $key . ' is declared more than once');
            $this->assertContains('custom.auth', $declarations[0], $key . ' lost custom.auth');
            $this->assertContains('AdminApiLog', $declarations[0], $key . ' lost AdminApiLog');
        }
    }

    // ---- the gate, driven on CREATE -----------------------------------------------------------

    /**
     * EACH LIMB DRIVEN BY THE PRINCIPAL THAT ALONE ADMITS IT.
     *
     * Limb 1 is the `'Super Admin'` spelling: `UserPolicy::isOperator()` lower-cases before comparing
     * so the row IS the operator, while `User::creatorId()` compares `type` case-sensitively so it is
     * NOT its own tenant root and limb 2 cannot admit it. Limb 2 is the tenant root holding no role.
     * Limb 3 is a staff member holding `Manage Products` in this store and nothing else.
     */
    public function test_each_gate_limb_is_driven_by_the_principal_that_alone_admits_it(): void
    {
        [$merchant, $store] = $this->makeTenant();

        /* ---- LIMB 1 ALONE. */
        $operator = User::find($this->makeMerchant(['type' => 'Super Admin'])->id);
        Cache::forget('admin_details');

        $this->assertTrue(
            \App\Policies\UserPolicy::isOperator($operator),
            'premise: this spelling must still read as the operator'
        );
        $this->assertNotSame(
            (int) $operator->id,
            (int) $operator->creatorId(),
            'this spelling is its own tenant root, so limb 2 would admit it and limb 1 would be untested'
        );

        $byOperator = $this->bearer($operator)->postJson(
            self::CREATE_URI . '?store_id=' . $store->id,
            ['name' => 'Operator depot']
        );
        $byOperator->assertStatus(200);
        $this->assertSame(1, $byOperator->json('status'), 'limb 1 no longer admits the operator');

        /* ---- LIMB 2 ALONE: the tenant root, which holds no role at all. */
        $this->assertFalse(
            (bool) $merchant->isAbleTo(WarehouseController::PERMISSION),
            'premise: the tenant root holds no explicit grant, so limb 3 cannot be what admits them'
        );

        $byOwner = $this->bearer($merchant)->postJson(
            self::CREATE_URI . '?store_id=' . $store->id,
            ['name' => 'Owner depot']
        );
        $byOwner->assertStatus(200);
        $this->assertSame(1, $byOwner->json('status'), 'limb 2 no longer admits the tenant root');

        /* ---- LIMB 3 ALONE: staff with the permission in THIS store. */
        $staff = $this->makeStaff($merchant, ['current_store' => $store->id]);
        $this->grantPermission($staff, WarehouseController::PERMISSION);

        $this->assertNotSame(
            (int) $staff->id,
            (int) $staff->creatorId(),
            'premise: staff must not be their own tenant root, or limb 2 would admit them'
        );

        $byStaff = $this->bearer(User::find($staff->id))->postJson(
            self::CREATE_URI . '?store_id=' . $store->id,
            ['name' => 'Staff depot']
        );
        $byStaff->assertStatus(200);
        $this->assertSame(
            1,
            $byStaff->json('status'),
            'limb 3 no longer admits a staff member holding ' . WarehouseController::PERMISSION
        );
    }

    /** Staff WITHOUT the permission: refused by reason on all three doors, with nothing written. */
    public function test_a_staff_member_without_the_product_permission_is_refused_by_reason(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $existing = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);

        $staff = $this->makeStaff($merchant, ['current_store' => $store->id]);

        foreach ($this->allThreeDoors($depot) as $label => [$method, $uri, $body]) {
            $response = $this->bearer(User::find($staff->id))->json(
                $method,
                $uri . '?store_id=' . $store->id,
                $body
            );

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $label . ' admitted ungranted staff');
            $this->assertSame(
                __(WarehouseController::REFUSED_NOT_AUTHORISED),
                $response->json('message'),
                $label . ' refused ungranted staff for some reason other than the permission'
            );
        }

        $this->assertSame(
            2,
            $this->warehouseRows((int) $store->id),
            'a refused call created or removed a warehouse'
        );
    }

    /** A SHOPPER'S TOKEN passes `custom.auth` and is refused by the gate; a DRIVER'S too. */
    public function test_a_shopper_and_a_driver_token_are_refused_by_the_gate(): void
    {
        [, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);

        $customer = Customer::create([
            'name' => 'Shopper',
            'email' => 'shopper-place@example.com',
            'password' => bcrypt('secret'),
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        $driver = DeliveryBoy::create([
            'name' => 'Driver',
            'email' => 'driver-place@example.com',
            'password' => bcrypt('secret'),
            'phone_number' => '0100000000',
            'status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        foreach (['shopper' => $customer, 'driver' => $driver] as $who => $principal) {
            foreach ($this->allThreeDoors($depot) as $label => [$method, $uri, $body]) {
                $response = $this->bearer($principal)->json($method, $uri, $body);

                $response->assertStatus(200);
                $this->assertSame(0, $response->json('status'), "$who on $label was admitted");
                $this->assertSame(
                    __(WarehouseController::REFUSED_NOT_AUTHORISED),
                    $response->json('message'),
                    "$who on $label was refused for a reason other than the gate"
                );
            }
        }

        $this->assertSame(2, $this->warehouseRows((int) $store->id));
    }

    /**
     * NO TOKEN: the middleware answers 401 `Unauthenticated.` and the handler is never reached.
     *
     * Asserted as a 401 and by its sentence rather than as "not 1", because the shipped app force-
     * clears its session on a 401 — so this status is a contract with the client, not an accident.
     */
    public function test_no_token_at_all_is_refused_by_the_middleware(): void
    {
        foreach ([
            ['POST', self::CREATE_URI],
            ['POST', self::PLACE_URI . '1'],
            ['DELETE', self::PLACE_URI . '1'],
        ] as [$method, $uri]) {
            $response = $this->json($method, $uri, ['name' => 'X']);

            $response->assertStatus(401);
            $this->assertSame('Unauthenticated.', $response->json('message'), $method . ' ' . $uri);
        }
    }

    /** An operator who has named no merchant is refused rather than served store 1. */
    public function test_an_operator_naming_no_merchant_is_refused_for_want_of_a_store(): void
    {
        [, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);

        $operator = User::find($this->makeMerchant(['type' => 'super admin'])->id);
        Cache::forget('admin_details');

        foreach ($this->allThreeDoors($depot) as $label => [$method, $uri, $body]) {
            $response = $this->bearer($operator)->json($method, $uri, $body);

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $label . ' served an unnamed store');
            $this->assertSame(
                __(WarehouseController::REFUSED_NO_STORE),
                $response->json('message'),
                $label . ' refused for a reason other than the missing store'
            );
        }

        $this->assertSame(2, $this->warehouseRows((int) $store->id));
    }

    // ---- create -------------------------------------------------------------------------------

    /**
     * THE OWNING MERCHANT CREATES, AND THE FIRST WAREHOUSE IS THE DEFAULT WHETHER ASKED OR NOT.
     *
     * The success envelope carries the post-write LIST (a phone has nowhere to be redirected), and
     * the first warehouse a store has must be its default — the service decides it, because a store
     * with allocations and no default would have nowhere for the derived remainder to live.
     */
    public function test_the_first_warehouse_is_created_as_the_default_and_the_state_is_returned(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $response = $this->bearer($merchant)->postJson(
            self::CREATE_URI . '?store_id=' . $store->id,
            ['name' => 'Aleppo main', 'code' => 'ALP', 'priority' => 5, 'is_active' => true, 'is_default' => false]
        );

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));
        $this->assertSame((int) $store->id, $response->json('data.store_id'));
        $this->assertTrue($response->json('data.installed'));

        $warehouses = $response->json('data.warehouses');
        $this->assertCount(1, $warehouses, 'the created warehouse is not in the returned list');
        $this->assertSame('Aleppo main', $warehouses[0]['name']);
        $this->assertTrue(
            $warehouses[0]['is_default'],
            'the first warehouse was created without being made the default, so the remainder is homeless'
        );
        $this->assertSame(
            (int) $warehouses[0]['id'],
            $response->json('data.default_warehouse_id')
        );

        $this->assertSame(1, $this->warehouseRows((int) $store->id));
    }

    /**
     * A SECOND WAREHOUSE'S `is_default` IS PASSED THROUGH, and promoting it demotes the first.
     *
     * The service owns the "exactly one default" rule inside its own transaction; this asserts the
     * door forwards the flag rather than swallowing it.
     */
    public function test_a_second_warehouse_can_be_created_as_the_new_default(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $first = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'First']);

        $response = $this->bearer($merchant)->postJson(
            self::CREATE_URI . '?store_id=' . $store->id,
            ['name' => 'Second', 'is_default' => true]
        );

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        $byName = collect($response->json('data.warehouses'))->keyBy('name');
        $this->assertFalse($byName['First']['is_default'], 'the old default was not demoted');
        $this->assertTrue($byName['Second']['is_default'], 'the new default was not set');
        $this->assertSame(
            (int) $byName['Second']['id'],
            $response->json('data.default_warehouse_id')
        );
        $this->assertNotSame($first, $response->json('data.default_warehouse_id'));
    }

    /** The field rules: a blank name, an over-long field and a bad priority each get their sentence. */
    public function test_the_field_rules_each_refuse_with_their_own_sentence_and_write_nothing(): void
    {
        [$merchant, $store] = $this->makeTenant();

        foreach ([
            'a blank name' => [
                ['name' => '   '],
                WarehouseController::REFUSED_WAREHOUSE_NAME_REQUIRED,
            ],
            'an array name (the back door past required|string)' => [
                ['name' => ['a', 'b']],
                WarehouseController::REFUSED_WAREHOUSE_NAME_REQUIRED,
            ],
            'an over-long name' => [
                ['name' => str_repeat('x', 256)],
                WarehouseController::REFUSED_WAREHOUSE_FIELD_TOO_LONG,
            ],
            'an over-long code' => [
                ['name' => 'Fine', 'code' => str_repeat('c', 65)],
                WarehouseController::REFUSED_WAREHOUSE_FIELD_TOO_LONG,
            ],
            'a priority above the ceiling' => [
                ['name' => 'Fine', 'priority' => 10000],
                WarehouseController::REFUSED_WAREHOUSE_BAD_PRIORITY,
            ],
            'a negative priority' => [
                ['name' => 'Fine', 'priority' => -1],
                WarehouseController::REFUSED_WAREHOUSE_BAD_PRIORITY,
            ],
            'a non-numeric priority' => [
                ['name' => 'Fine', 'priority' => 'soon'],
                WarehouseController::REFUSED_WAREHOUSE_BAD_PRIORITY,
            ],
        ] as $label => [$body, $expected]) {
            $response = $this->bearer($merchant)->postJson(
                self::CREATE_URI . '?store_id=' . $store->id,
                $body
            );

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $label . ' was accepted');
            $this->assertSame(
                __($expected),
                $response->json('message'),
                $label . ' got the wrong sentence'
            );
        }

        $this->assertSame(0, $this->warehouseRows((int) $store->id), 'a refused create wrote a row');
    }

    // ---- update -------------------------------------------------------------------------------

    /** The owning merchant renames a warehouse and the returned list carries the new name. */
    public function test_the_owning_merchant_renames_a_warehouse(): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Old name']);

        $response = $this->bearer($merchant)->postJson(
            self::PLACE_URI . $depot . '?store_id=' . $store->id,
            ['name' => 'New name', 'priority' => 3, 'is_active' => true]
        );

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        $byName = collect($response->json('data.warehouses'))->pluck('name')->all();
        $this->assertContains('New name', $byName);
        $this->assertNotContains('Old name', $byName);

        $this->assertSame(
            'New name',
            (string) DB::table(WarehouseInventory::WAREHOUSES)->where('id', $depot)->value('name'),
            'the envelope reported a name the table does not hold'
        );
    }

    /** An unchecked "active" box on update takes the warehouse out of service. */
    public function test_an_absent_active_flag_on_update_deactivates_the_warehouse(): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main']);
        $depot = WarehouseInventory::createWarehouse(
            (int) $store->id,
            ['name' => 'Depot', 'is_active' => true]
        );

        $response = $this->bearer($merchant)->postJson(
            self::PLACE_URI . $depot . '?store_id=' . $store->id,
            ['name' => 'Depot'] // no is_active key at all
        );

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));
        $this->assertSame(
            0,
            (int) DB::table(WarehouseInventory::WAREHOUSES)->where('id', $depot)->value('is_active'),
            'an unchecked active box did not take the warehouse out of service'
        );
    }

    /** A foreign or missing id is "not found" before any field is read, and writes nothing. */
    public function test_update_of_a_foreign_or_missing_warehouse_is_not_found(): void
    {
        [$merchant, $myStore] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $myStore->id, ['name' => 'My main']);

        [, $theirStore] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $theirStore->id, ['name' => 'Their main']);
        $theirs = WarehouseInventory::createWarehouse((int) $theirStore->id, ['name' => 'Their depot']);

        foreach ([
            "another tenant's warehouse" => $theirs,
            'a missing id' => 999999,
            'a non-numeric id' => 'abc',
        ] as $label => $id) {
            $response = $this->bearer($merchant)->postJson(
                self::PLACE_URI . $id . '?store_id=' . $myStore->id,
                ['name' => 'Renamed by an outsider']
            );

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $label . ' was renamed');
            $this->assertSame(
                __(WarehouseController::REFUSED_WAREHOUSE_NOT_FOUND),
                $response->json('message'),
                $label . ' was refused for a reason other than not-found'
            );
        }

        $this->assertSame(
            'Their depot',
            (string) DB::table(WarehouseInventory::WAREHOUSES)->where('id', $theirs)->value('name'),
            "an outsider renamed another tenant's warehouse"
        );
    }

    // ---- delete -------------------------------------------------------------------------------

    /** A non-default warehouse is removed and the returned list no longer carries it. */
    public function test_a_non_default_warehouse_is_removed(): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Spare depot']);

        $this->assertSame(2, $this->warehouseRows((int) $store->id), 'premise: two warehouses to start');

        $response = $this->bearer($merchant)->deleteJson(
            self::PLACE_URI . $depot . '?store_id=' . $store->id
        );

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));
        $this->assertSame(
            ['Main'],
            collect($response->json('data.warehouses'))->pluck('name')->all()
        );
        $this->assertSame(1, $this->warehouseRows((int) $store->id));
    }

    /**
     * THE DEFAULT CANNOT BE REMOVED WHILE ANOTHER EXISTS, AND SAYS WHY, WRITING NOTHING.
     *
     * This is the refusal named BEFORE the service call, because `deleteWarehouse()` answers false
     * for both "not yours" and "the default while others exist" — opposite facts.
     */
    public function test_the_default_is_locked_while_another_warehouse_exists(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $default = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main']);
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Spare']);

        $this->assertSame(
            $default,
            WarehouseInventory::defaultWarehouseId((int) $store->id),
            'premise: the first warehouse must be the default'
        );

        $response = $this->bearer($merchant)->deleteJson(
            self::PLACE_URI . $default . '?store_id=' . $store->id
        );

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'), 'the locked default was removed');
        $this->assertSame(
            __(WarehouseController::REFUSED_WAREHOUSE_DEFAULT_LOCKED),
            $response->json('message'),
            'the default was refused for a reason other than its lock'
        );
        $this->assertSame(
            2,
            $this->warehouseRows((int) $store->id),
            'a refused delete removed a warehouse anyway'
        );
    }

    /** The ONLY warehouse — which is the default — can be removed, because nothing is orphaned. */
    public function test_the_last_remaining_default_can_be_removed(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $only = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Only']);

        $response = $this->bearer($merchant)->deleteJson(
            self::PLACE_URI . $only . '?store_id=' . $store->id
        );

        $response->assertStatus(200);
        $this->assertSame(
            1,
            $response->json('status'),
            'the sole warehouse could not be removed, so a store cannot start over'
        );
        $this->assertSame(0, $this->warehouseRows((int) $store->id));
    }

    /** An outsider cannot delete another tenant's warehouse: "not found", and it survives. */
    public function test_delete_of_a_foreign_warehouse_is_not_found(): void
    {
        [$merchant, $myStore] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $myStore->id, ['name' => 'My main']);

        [, $theirStore] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $theirStore->id, ['name' => 'Their main']);
        $theirs = WarehouseInventory::createWarehouse((int) $theirStore->id, ['name' => 'Their depot']);

        $response = $this->bearer($merchant)->deleteJson(
            self::PLACE_URI . $theirs . '?store_id=' . $myStore->id
        );

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            __(WarehouseController::REFUSED_WAREHOUSE_NOT_FOUND),
            $response->json('message')
        );
        $this->assertSame(
            2,
            $this->warehouseRows((int) $theirStore->id),
            "an outsider removed another tenant's warehouse"
        );
    }

    /**
     * NAMING ANOTHER TENANT'S STORE, with `store_id` in the body as well as the query.
     *
     * The defect class `CLAUDE.md` §1 gives four measured instances of is a handler growing its own
     * `store_id` read from request input. `AdminApiStore::forPrincipal()` intersects whatever it is
     * asked for with the stores the principal owns, so an outsider naming a foreign store is refused
     * for want of one of their OWN — not served the foreign store.
     */
    public function test_an_outsider_naming_another_tenants_store_is_refused_for_want_of_a_store(): void
    {
        [, $theirStore] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $theirStore->id, ['name' => 'Their main']);

        $outsider = User::find($this->makeMerchant()->id);

        $response = $this->bearer($outsider)->postJson(
            self::CREATE_URI . '?store_id=' . $theirStore->id,
            ['store_id' => (int) $theirStore->id, 'name' => 'Planted by an outsider']
        );

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'), 'an outsider created in a foreign store');
        $this->assertSame(
            __(WarehouseController::REFUSED_NO_STORE),
            $response->json('message'),
            'the outsider was answered about the foreign store rather than refused for want of one'
        );
        $this->assertSame(
            1,
            $this->warehouseRows((int) $theirStore->id),
            "an outsider's create landed in a store they do not own"
        );
    }

    // ---- helpers ------------------------------------------------------------------------------

    /**
     * One request per door, for the cases whose subject is the GATE rather than the fields.
     *
     * @return array<string,array{0:string,1:string,2:array<string,mixed>}> label => [method, uri, body]
     */
    private function allThreeDoors(int $warehouseId): array
    {
        return [
            'create' => ['POST', self::CREATE_URI, ['name' => 'Gate probe']],
            'rename' => ['POST', self::PLACE_URI . $warehouseId, ['name' => 'Gate probe']],
            'remove' => ['DELETE', self::PLACE_URI . $warehouseId, []],
        ];
    }

    /** Warehouse rows read through `DB::table()`, because a refusal's proof is the table. */
    private function warehouseRows(int $storeId): int
    {
        return (int) DB::table(WarehouseInventory::WAREHOUSES)->where('store_id', $storeId)->count();
    }

    /** The controller method name out of an `App\...\Controller@method` action string. */
    private function method(string $action): string
    {
        $at = strrpos($action, '@');

        return $at === false ? '' : substr($action, $at + 1);
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }
}
