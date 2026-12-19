<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\WarehouseController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\WarehouseInventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-001` / `INV-003` — THE WAREHOUSE WRITE DOORS: THE GATE, THE COERCIONS, AND EVERY REFUSAL.
 * =================================================================================================
 *
 * `POST api/admin/warehouses/stock/{product}` SETS how many of a product sit in one warehouse;
 * `POST api/admin/warehouses/transfer/{product}` MOVES a quantity between two of them. Both are new,
 * and they are the first warehouse WRITES this API has carried — the read doors shipped earlier the
 * same day with a docblock saying these never would.
 *
 * **WHAT THIS FILE CAN AND CANNOT MEASURE, SAID FIRST BECAUSE IT DECIDES WHAT THE CASES ARE WORTH.**
 * The suite is SQLite `:memory:`, where `lockForUpdate()` compiles to NOTHING and writers serialise
 * at the database level, so **no case here can fail for a concurrency defect**. That is not a hole in
 * these doors: they implement no concurrency: they call {@see WarehouseInventory::allocate()} and
 * {@see WarehouseInventory::transfer()}, whose row locks, conditional decrements and derived-remainder
 * invariant are measured on a real engine by `tests/Support/Security/bin/verify-warehouse-allocation-on-mysql.php`
 * (18 checks / 0 failures) and `verify-warehouse-transfer-on-mysql.php` (16 checks / 0 failed), both
 * re-run on MariaDB 10.11.14 the day these doors were written. What THIS file measures is everything
 * the doors themselves add: a three-limb gate, a store resolution, four coercions and nine sentences.
 *
 * **A PRINCIPAL PER LIMB, BECAUSE THE GATE HAS THREE AND THE ORDER IS THE CONTROL.** Its sibling
 * {@see WarehouseApiDoorTest} records what that cost to learn on the read doors, and the lesson is
 * carried here rather than re-derived: `isAbleTo()` ALONE REFUSES THE PLATFORM OPERATOR, so a test
 * driving only a merchant proves nothing about limb 1, and `MerchantPermissions::names()` answers
 * `[WILDCARD]` for anyone `UserPolicy::isOperator()` accepts, so limb 1 is a short-circuit that no
 * test can isolate — measured by deleting it and finding every case still green.
 *
 * **EVERY REFUSAL IS KEYED ON ITS REASON.** `ApiResponser::error()` answers HTTP **200** with
 * `status: 0`, so a gate refusal, an unparseable figure, a foreign warehouse and a figure above the
 * total are the same envelope and four different facts — and on a WRITE door the difference between
 * them is the difference between "you may not" and "your shelf is full". Each case asserts the
 * `outcome` constant as well as the sentence wherever the service produced one.
 *
 * **AND NOTHING MOVED IS ASSERTED AGAINST THE TABLE, NOT AGAINST THE ENVELOPE.** A refusal that
 * reported itself correctly while writing anyway is the defect a write door exists to avoid, so the
 * refusal cases read `product_warehouse_stock` back through `DB::table()`.
 *
 * @see \App\Http\Controllers\Api\WarehouseApiController
 * @see \App\Http\Controllers\WarehouseController  the web twin whose gate and sentences these import
 */
final class WarehouseApiWriteDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Laravel resolves `{product}` from the path, so the id is appended by each case. */
    private const ALLOCATE_URI = '/api/admin/warehouses/stock/';

    private const TRANSFER_URI = '/api/admin/warehouses/transfer/';

    /** PREMISE: without the two tables every refusal asserted below is the UNAVAILABLE one. */
    public function test_the_premise_that_the_dimension_is_installed(): void
    {
        $this->assertTrue(
            WarehouseInventory::available(),
            'the warehouse tables are absent from the test schema, so every case in this file would '
            . 'be measuring REFUSED_UNAVAILABLE and nothing else'
        );
    }

    /**
     * PREMISE: each write route is declared ONCE and carries both middlewares.
     *
     * A later declaration REPLACES an earlier one for the same method+URI in this codebase and
     * silently drops the earlier middleware, so a duplicate would leave an unauthenticated door that
     * every other case in this file still passes against.
     */
    public function test_the_premise_that_both_write_doors_are_declared_once_and_guarded(): void
    {
        /*
         * SCOPED TO THE TWO STOCK DOORS BY THEIR CONTROLLER METHODS, NOT BY A URI PREFIX.
         *
         * `str_starts_with('api/admin/warehouses')` was enough while the only warehouse POSTs were
         * the two STOCK moves. On 2026-12-18 the PLACE-CRUD doors (`POST warehouses`,
         * `POST warehouses/{warehouse}`, `DELETE warehouses/{warehouse}`) landed under that same
         * prefix, and they belong to {@see WarehousePlaceWriteDoorTest}, not here — this file drives
         * `allocate` and `transfer`. Keying on the action method pins exactly the two this file is
         * about; the whole seven-route surface is pinned by {@see WarehouseApiDoorTest}.
         */
        $declared = [];

        foreach (app('router')->getRoutes() as $route) {
            if (! in_array('POST', $route->methods(), true)) {
                continue;
            }

            $action = (string) $route->getActionName();
            $isStockDoor = str_ends_with($action, '@allocate') || str_ends_with($action, '@transfer');

            if (! $isStockDoor
                || ! str_starts_with($action, \App\Http\Controllers\Api\WarehouseApiController::class)) {
                continue;
            }

            $declared[$route->uri()][] = $route->gatherMiddleware();
        }

        ksort($declared);

        $this->assertSame(
            ['api/admin/warehouses/stock/{product}', 'api/admin/warehouses/transfer/{product}'],
            array_keys($declared),
            'the warehouse STOCK write surface is not the two doors this file drives (allocate, '
            . 'transfer). The PLACE-CRUD doors are driven by WarehousePlaceWriteDoorTest.'
        );

        foreach ($declared as $uri => $declarations) {
            $this->assertCount(1, $declarations, $uri . ' is declared more than once');
            $this->assertContains('custom.auth', $declarations[0], $uri . ' lost custom.auth');
            $this->assertContains('AdminApiLog', $declarations[0], $uri . ' lost AdminApiLog');
        }
    }

    // ---- the gate ---------------------------------------------------------------------------

    /**
     * EACH LIMB DRIVEN BY THE PRINCIPAL THAT ALONE ADMITS IT, on BOTH write doors.
     *
     * Limb 1 is the `'Super Admin'` spelling: `UserPolicy::isOperator()` lower-cases before comparing
     * so the row IS the operator, while `User::creatorId()` compares `type` with a case-SENSITIVE
     * `==` so it is NOT its own tenant root and limb 2 cannot admit it. Limb 3 is a staff member
     * holding `Manage Products` in this store and nothing else.
     */
    public function test_each_gate_limb_is_driven_by_the_principal_that_alone_admits_it(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $default = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $other = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Homs depot']);
        $product = $this->makeProduct($store, 'Olive soap', 100);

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
            'this spelling is its own tenant root, so limb 2 would admit it and limb 1 would again be '
            . 'untested'
        );

        $byOperator = $this->bearer($operator)->postJson(
            self::ALLOCATE_URI . $product->id . '?store_id=' . $store->id,
            ['warehouse_id' => $depot, 'quantity' => 10]
        );

        $byOperator->assertStatus(200);
        $this->assertSame(1, $byOperator->json('status'), 'limb 1 no longer admits the operator');

        /* ---- LIMB 2 ALONE: the tenant root, which holds no role at all. */
        $this->assertFalse(
            (bool) $merchant->isAbleTo(WarehouseController::PERMISSION),
            'premise: the tenant root holds no explicit grant, so limb 3 cannot be what admits them'
        );

        $byOwner = $this->bearer($merchant)->postJson(
            self::TRANSFER_URI . $product->id . '?store_id=' . $store->id,
            ['from_warehouse_id' => $depot, 'to_warehouse_id' => $other, 'quantity' => 4]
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

        foreach ([
            self::ALLOCATE_URI . $product->id => ['warehouse_id' => $depot, 'quantity' => 6],
            self::TRANSFER_URI . $product->id => [
                'from_warehouse_id' => $depot,
                'to_warehouse_id' => $other,
                'quantity' => 1,
            ],
        ] as $uri => $body) {
            $response = $this->bearer(User::find($staff->id))
                ->postJson($uri . '?store_id=' . $store->id, $body);

            $response->assertStatus(200);
            $this->assertSame(
                1,
                $response->json('status'),
                'limb 3 no longer admits a staff member holding ' . WarehouseController::PERMISSION
                . ' on ' . $uri
            );
        }

        $this->assertSame($default, WarehouseInventory::defaultWarehouseId((int) $store->id));
    }

    /** Staff WITHOUT the permission: refused by reason, on both doors, with nothing written. */
    public function test_a_staff_member_without_the_product_permission_is_refused_by_reason(): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $product = $this->makeProduct($store, 'Olive soap', 100);

        $staff = $this->makeStaff($merchant, ['current_store' => $store->id]);

        foreach ($this->bothDoors($product, $depot, $depot) as $uri => $body) {
            $response = $this->bearer(User::find($staff->id))
                ->postJson($uri . '?store_id=' . $store->id, $body);

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $uri . ' admitted ungranted staff');
            $this->assertSame(
                __(WarehouseController::REFUSED_NOT_AUTHORISED),
                $response->json('message'),
                $uri . ' refused ungranted staff for some reason other than the permission'
            );
        }

        $this->assertSame(0, $this->allocationRows((int) $store->id), 'a refused call wrote a row');
    }

    /**
     * A SHOPPER'S TOKEN PASSES `custom.auth` AND IS REFUSED BY THE GATE.
     *
     * It is logged into `customers`, so `auth('web')` stays null — the shape that produced thirty-one
     * measured defects here. A customer token takes the SAFE branch of that shape, which is why the
     * driver case below exists as well.
     */
    public function test_a_shoppers_token_is_refused_by_the_gate_on_both_write_doors(): void
    {
        [, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $product = $this->makeProduct($store, 'Olive soap', 100);

        $customer = Customer::create([
            'name' => 'Shopper',
            'email' => 'shopper-write@example.com',
            'password' => bcrypt('secret'),
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        foreach ($this->bothDoors($product, $depot, $depot) as $uri => $body) {
            $response = $this->bearer($customer)->postJson($uri, $body);

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $uri . ' admitted a shopper');
            $this->assertSame(
                __(WarehouseController::REFUSED_NOT_AUTHORISED),
                $response->json('message'),
                $uri . ' refused a shopper for a reason other than the gate'
            );
        }

        $this->assertSame(0, $this->allocationRows((int) $store->id));
    }

    /** A DRIVER'S TOKEN, which is the probe a customer token cannot be. */
    public function test_a_drivers_token_is_refused_the_same_way(): void
    {
        [, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $product = $this->makeProduct($store, 'Olive soap', 100);

        $driver = DeliveryBoy::create([
            'name' => 'Driver',
            'email' => 'driver-write@example.com',
            'password' => bcrypt('secret'),
            'phone_number' => '0100000000',
            'status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        foreach ($this->bothDoors($product, $depot, $depot) as $uri => $body) {
            $response = $this->bearer($driver)->postJson($uri, $body);

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $uri . ' admitted a driver');
            $this->assertSame(
                __(WarehouseController::REFUSED_NOT_AUTHORISED),
                $response->json('message'),
                $uri . ' refused a driver for a reason other than the gate'
            );
        }

        $this->assertSame(0, $this->allocationRows((int) $store->id));
    }

    /**
     * NO TOKEN: the middleware answers 401 `Unauthenticated.` and the handler is never reached.
     *
     * Asserted as a 401 and by its sentence rather than as "not 1", because the shipped app force-
     * clears its session on a 401 — so this status is a contract with the client, not an accident.
     */
    public function test_no_token_at_all_is_refused_by_the_middleware(): void
    {
        foreach ([self::ALLOCATE_URI . '1', self::TRANSFER_URI . '1'] as $uri) {
            $response = $this->postJson($uri, ['warehouse_id' => 1, 'quantity' => 1]);

            $response->assertStatus(401);
            $this->assertSame('Unauthenticated.', $response->json('message'), $uri);
        }
    }

    /** An operator who has named no merchant is refused rather than served store 1. */
    public function test_an_operator_naming_no_merchant_is_refused_for_want_of_a_store(): void
    {
        [, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $product = $this->makeProduct($store, 'Olive soap', 100);

        $operator = User::find($this->makeMerchant(['type' => 'super admin'])->id);
        Cache::forget('admin_details');

        foreach ($this->bothDoors($product, $depot, $depot) as $uri => $body) {
            $response = $this->bearer($operator)->postJson($uri, $body);

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $uri . ' served an unnamed store');
            $this->assertSame(
                __(WarehouseController::REFUSED_NO_STORE),
                $response->json('message'),
                $uri . ' refused for a reason other than the missing store'
            );
        }

        $this->assertSame(0, $this->allocationRows((int) $store->id));
    }

    // ---- the coercions ----------------------------------------------------------------------

    /**
     * `quantity = 0` CLEARS AN ALLOCATION AND IS A SUCCESS.
     *
     * **THIS IS THE CASE THAT WOULD HAVE CAUGHT THE WRONG COERCION.** `AdminApiStore::integer()` —
     * which an independent review correctly put on the READ doors — answers null for `<= 0`, so a
     * merchant emptying a shelf would have been told *"that is not a figure"*. The write doors parse
     * with `FILTER_VALIDATE_INT` instead, exactly as the web twin does.
     */
    public function test_a_quantity_of_zero_clears_the_allocation_rather_than_being_no_figure(): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $product = $this->makeProduct($store, 'Olive soap', 100);

        $set = $this->bearer($merchant)->postJson(
            self::ALLOCATE_URI . $product->id . '?store_id=' . $store->id,
            ['warehouse_id' => $depot, 'quantity' => 12]
        );
        $set->assertStatus(200);
        $this->assertSame(1, $set->json('status'));
        $this->assertSame(1, $this->allocationRows((int) $store->id), 'premise: a row must exist to clear');

        $cleared = $this->bearer($merchant)->postJson(
            self::ALLOCATE_URI . $product->id . '?store_id=' . $store->id,
            ['warehouse_id' => $depot, 'quantity' => 0]
        );

        $cleared->assertStatus(200);
        $this->assertSame(
            1,
            $cleared->json('status'),
            'a quantity of zero was read as no figure, so a merchant cannot empty a shelf'
        );
        $this->assertSame(
            0,
            $this->allocationRows((int) $store->id),
            'zero was accepted and the row survived, so the shelf still claims to hold units'
        );
    }

    /**
     * A NEGATIVE QUANTITY GETS THE SERVICE'S OWN SENTENCE, NOT THE PARSE REFUSAL.
     *
     * The distinction is the whole reason these doors do not use the read doors' coercion: `-1` IS a
     * figure, and the honest answer is about warehouses holding fewer than zero units rather than
     * about the value not being a number.
     */
    public function test_a_negative_quantity_is_refused_as_a_quantity_and_not_as_a_non_figure(): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $product = $this->makeProduct($store, 'Olive soap', 100);

        $response = $this->bearer($merchant)->postJson(
            self::ALLOCATE_URI . $product->id . '?store_id=' . $store->id,
            ['warehouse_id' => $depot, 'quantity' => -1]
        );

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            WarehouseInventory::REFUSED_NEGATIVE,
            $response->json('data.outcome'),
            'a negative figure was turned into a parse refusal, which says the wrong thing'
        );
        $this->assertSame(
            __('A warehouse cannot hold fewer than zero units.'),
            $response->json('message')
        );
        $this->assertSame(0, $this->allocationRows((int) $store->id));
    }

    /**
     * `'5abc'`, `'5.9'` AND AN ARRAY ARE ALL REFUSED AS NON-FIGURES.
     *
     * `is_numeric` accepts `'5.9'`, and MySQL coerces `'5abc'` to row 5 in a `WHERE id = ?`
     * comparison — the tenancy skill §4 — so the strict parse is a tenancy control and not tidiness.
     * The array is the JSON body's own hazard: `warehouse_id: [1]` reaching a query builder is an
     * error, not a refusal.
     */
    public function test_an_unparseable_figure_is_refused_before_the_service_is_reached(): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $product = $this->makeProduct($store, 'Olive soap', 100);

        foreach ([
            'trailing letters' => ['warehouse_id' => '5abc', 'quantity' => 1],
            'a decimal' => ['warehouse_id' => $depot, 'quantity' => '5.9'],
            'an array' => ['warehouse_id' => [$depot], 'quantity' => 1],
            'a boolean' => ['warehouse_id' => $depot, 'quantity' => true],
        ] as $label => $body) {
            $response = $this->bearer($merchant)->postJson(
                self::ALLOCATE_URI . $product->id . '?store_id=' . $store->id,
                $body
            );

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $label . ' was accepted');
            $this->assertSame(
                __(WarehouseController::REFUSED_UNPARSEABLE_FIGURE),
                $response->json('message'),
                $label . ' reached the service instead of being refused as a non-figure'
            );
        }

        /* A ZERO ID IS A FIGURE AND IS NOT A WAREHOUSE, AND THE TWO REFUSALS ARE THE POINT.
           `strictInt()` accepts 0 deliberately -- a `quantity` of 0 clears an allocation -- so a
           `warehouse_id` of 0 PARSES, and must then be refused by OWNERSHIP rather than by the
           coercion. Asserting the parse sentence is ABSENT is the half that earns this: it is what
           would change if `strictInt()` were ever "tidied" into `AdminApiStore::integer()`, whose
           contract refuses `<= 0` and would answer here with the wrong sentence while still
           refusing the write -- a mutation the four rows above cannot see, because every one of
           them is refused by BOTH readings. */
        $zero = $this->bearer($merchant)->postJson(
            self::ALLOCATE_URI . $product->id . '?store_id=' . $store->id,
            ['warehouse_id' => 0, 'quantity' => 1]
        );

        $zero->assertStatus(200);
        $this->assertSame(0, $zero->json('status'));
        $this->assertSame(
            WarehouseInventory::REFUSED_FOREIGN_WAREHOUSE,
            $zero->json('data.outcome'),
            'a warehouse_id of 0 was refused as a NON-FIGURE rather than as a warehouse nobody owns'
        );
        $this->assertNotSame(
            __(WarehouseController::REFUSED_UNPARSEABLE_FIGURE),
            $zero->json('message'),
            'a zero id took the coercion path, so `quantity: 0` is one tidy-up away from the same'
        );

        $this->assertSame(0, $this->allocationRows((int) $store->id));
    }

    /**
     * A NEGATIVE `variant_id` IS REFUSED RATHER THAN SILENTLY BECOMING THE PRODUCT'S OWN DIMENSION.
     *
     * The service does `max(0, $variantId)`, so passing `-1` on would write the PRODUCT's figure and
     * report success — a figure landing somewhere the merchant did not ask for. This is the one
     * judgement the doors make about a value, and both make it.
     */
    public function test_a_negative_variant_is_refused_on_both_doors(): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $other = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Homs depot']);
        $product = $this->makeProduct($store, 'Olive soap', 100);

        $allocate = $this->bearer($merchant)->postJson(
            self::ALLOCATE_URI . $product->id . '?store_id=' . $store->id,
            ['warehouse_id' => $depot, 'quantity' => 5, 'variant_id' => -1]
        );
        $allocate->assertStatus(200);
        $this->assertSame(0, $allocate->json('status'));
        $this->assertSame(
            __(WarehouseController::REFUSED_UNPARSEABLE_VARIANT),
            $allocate->json('message')
        );

        $transfer = $this->bearer($merchant)->postJson(
            self::TRANSFER_URI . $product->id . '?store_id=' . $store->id,
            [
                'from_warehouse_id' => $depot,
                'to_warehouse_id' => $other,
                'quantity' => 5,
                'variant_id' => -1,
            ]
        );
        $transfer->assertStatus(200);
        $this->assertSame(0, $transfer->json('status'));
        $this->assertSame(
            __(WarehouseController::REFUSED_UNPARSEABLE_MOVE_VARIANT),
            $transfer->json('message')
        );

        $this->assertSame(
            0,
            $this->allocationRows((int) $store->id),
            'a negative variant was written as the product itself'
        );
    }

    // ---- allocate: the service's refusals, each with its own sentence --------------------------

    /** The owning merchant SETS a figure and the envelope carries the post-write state. */
    public function test_the_owning_merchant_allocates_and_is_told_the_new_state(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $default = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $product = $this->makeProduct($store, 'Olive soap', 100);

        $response = $this->bearer($merchant)->postJson(
            self::ALLOCATE_URI . $product->id . '?store_id=' . $store->id,
            ['warehouse_id' => $depot, 'quantity' => 30]
        );

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));
        $this->assertSame((int) $store->id, $response->json('data.store_id'));
        $this->assertTrue($response->json('data.installed'));
        $this->assertSame((int) $product->id, $response->json('data.product_id'));
        $this->assertSame(WarehouseInventory::NO_VARIANT, $response->json('data.variant_id'));
        $this->assertSame(100, $response->json('data.total'), 'the authoritative total moved');
        $this->assertSame($default, $response->json('data.default_warehouse_id'));

        /*
         * THE BREAKDOWN IS THE SERVICE'S OWN ARRAY AND THE DEFAULT HOLDS THE REMAINDER. 30 named,
         * 70 derived — and the sum is the total, which is the invariant the whole dimension rests
         * on and the one a row FOR the default would break.
         */
        $breakdown = collect($response->json('data.breakdown'))->keyBy('warehouse_id');
        $this->assertSame(30, $breakdown[$depot]['quantity']);
        $this->assertSame(70, $breakdown[$default]['quantity']);
        $this->assertSame(
            100,
            array_sum(array_column($response->json('data.breakdown'), 'quantity')),
            'the breakdown no longer sums to the authoritative total'
        );

        $this->assertSame(
            30,
            (int) DB::table(WarehouseInventory::ALLOCATIONS)
                ->where('store_id', $store->id)
                ->where('warehouse_id', $depot)
                ->where('product_id', $product->id)
                ->value('quantity'),
            'the envelope reported a figure the table does not hold'
        );
    }

    /** The DEFAULT warehouse cannot be set by hand, and says why. */
    public function test_allocating_to_the_default_warehouse_is_refused_with_its_own_sentence(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $default = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $product = $this->makeProduct($store, 'Olive soap', 100);

        $response = $this->bearer($merchant)->postJson(
            self::ALLOCATE_URI . $product->id . '?store_id=' . $store->id,
            ['warehouse_id' => $default, 'quantity' => 30]
        );

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            WarehouseInventory::REFUSED_DEFAULT_WAREHOUSE,
            $response->json('data.outcome')
        );
        $this->assertSame(
            __('The default warehouse holds whatever is left over, so its figure cannot be set by hand.'),
            $response->json('message')
        );
        $this->assertSame(0, $this->allocationRows((int) $store->id));
    }

    /** A figure above the product's own stock is refused as that, not as a bad figure. */
    public function test_a_figure_beyond_the_authoritative_total_is_refused(): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $product = $this->makeProduct($store, 'Olive soap', 10);

        $response = $this->bearer($merchant)->postJson(
            self::ALLOCATE_URI . $product->id . '?store_id=' . $store->id,
            ['warehouse_id' => $depot, 'quantity' => 11]
        );

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(WarehouseInventory::REFUSED_BEYOND_TOTAL, $response->json('data.outcome'));
        $this->assertSame(
            __('That would put more units at your warehouses than this product holds.'),
            $response->json('message')
        );
        $this->assertSame(0, $this->allocationRows((int) $store->id));
    }

    /**
     * ANOTHER TENANT'S WAREHOUSE AND ANOTHER TENANT'S PRODUCT ARE BOTH REFUSED, AND NEITHER REFUSAL
     * SAYS WHETHER THE ROW EXISTS.
     *
     * The ids here are real rows of a real other store, so this is the cross-tenant case and not a
     * missing-row case — the two are the same refusal by design, which is what keeps the door from
     * being an existence oracle.
     */
    public function test_another_tenants_warehouse_and_product_are_refused(): void
    {
        [$merchant, $myStore] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $myStore->id, ['name' => 'Main store']);
        $mine = WarehouseInventory::createWarehouse((int) $myStore->id, ['name' => 'Aleppo depot']);
        $myProduct = $this->makeProduct($myStore, 'Olive soap', 100);

        [, $theirStore] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $theirStore->id, ['name' => 'Their main']);
        $theirs = WarehouseInventory::createWarehouse((int) $theirStore->id, ['name' => 'Their depot']);
        $theirProduct = $this->makeProduct($theirStore, 'Their soap', 100);

        $foreignWarehouse = $this->bearer($merchant)->postJson(
            self::ALLOCATE_URI . $myProduct->id . '?store_id=' . $myStore->id,
            ['warehouse_id' => $theirs, 'quantity' => 5]
        );
        $foreignWarehouse->assertStatus(200);
        $this->assertSame(0, $foreignWarehouse->json('status'));
        $this->assertSame(
            WarehouseInventory::REFUSED_FOREIGN_WAREHOUSE,
            $foreignWarehouse->json('data.outcome')
        );
        $this->assertSame(__('Warehouse not found.'), $foreignWarehouse->json('message'));

        $foreignProduct = $this->bearer($merchant)->postJson(
            self::ALLOCATE_URI . $theirProduct->id . '?store_id=' . $myStore->id,
            ['warehouse_id' => $mine, 'quantity' => 5]
        );
        $foreignProduct->assertStatus(200);
        $this->assertSame(0, $foreignProduct->json('status'));
        $this->assertSame(
            WarehouseInventory::REFUSED_FOREIGN_PRODUCT,
            $foreignProduct->json('data.outcome')
        );
        $this->assertSame(__('Product not found.'), $foreignProduct->json('message'));

        $this->assertSame(
            0,
            $this->allocationRows((int) $myStore->id) + $this->allocationRows((int) $theirStore->id),
            'a cross-tenant write landed somewhere'
        );
    }

    /**
     * NAMING ANOTHER TENANT'S STORE, WITH `store_id` IN THE BODY AS WELL AS THE QUERY.
     *
     * The two cases above drive a foreign WAREHOUSE and a foreign PRODUCT; this one drives the
     * foreign STORE, which is a different limb and was asserted on the READ door only. It is worth
     * a write case of its own for the reason `CLAUDE.md` §1 gives four measured instances of: the
     * defect class is a handler growing its OWN `store_id` read from request input, and a mutation
     * of that kind inside this controller would survive every other case in this file.
     *
     * ~~THE BODY COPY IS THE HALF THAT IS ASSERTED NOWHERE ELSE... posting BOTH is the shape that
     * tells a reader which one the server believed.~~ **WRITTEN, THEN REFUTED BY ITS OWN MUTATION
     * THE SAME HOUR, AND KEPT BECAUSE THE REFUTATION IS THE USEFUL PART.** Mutating
     * `AdminApiStore::forPrincipal()` to `query('store_id') ?? input('store_id')` left ALL 22 cases
     * green: the query value is present here, so `??` never falls through and posting both cannot
     * discriminate between the two sources at all. A probe that distinguishes them needs the query
     * ABSENT and the body present. The posted copy stays because it documents an inert field, not
     * because it proves anything.
     *
     * AND THE BODY IS INERT FOR A SECOND, STRONGER REASON WORTH STATING: `forPrincipal()`
     * INTERSECTS whatever it is asked for with the stores the principal owns, so reading the body
     * instead of the query could not cross a tenant boundary either way -- at most it would change
     * WHICH of the caller's own stores is used.
     *
     * WHAT THIS CASE REALLY CATCHES, MEASURED: replace that intersection with a bare
     * `DB::table('stores')->where('id', $asked)` and this is the ONLY case of the 22 that goes red
     * -- the other 21 stay green, because every one of them names a store its own principal owns.
     * That is the whole reason the case exists.
     */
    public function test_a_merchant_naming_another_tenants_store_is_refused_on_both_write_doors(): void
    {
        [, $theirStore] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $theirStore->id, ['name' => 'Their main']);
        $theirs = WarehouseInventory::createWarehouse((int) $theirStore->id, ['name' => 'Their depot']);
        $theirProduct = $this->makeProduct($theirStore, 'Their soap', 100);

        [$outsider, $ownStore] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $ownStore->id, ['name' => 'My main']);

        foreach ([
            self::ALLOCATE_URI => [
                'store_id' => (int) $theirStore->id,
                'warehouse_id' => $theirs,
                'quantity' => 5,
            ],
            self::TRANSFER_URI => [
                'store_id' => (int) $theirStore->id,
                'from_warehouse_id' => $theirs,
                'to_warehouse_id' => $theirs,
                'quantity' => 5,
            ],
        ] as $uri => $body) {
            $response = $this->bearer($outsider)->postJson(
                $uri . $theirProduct->id . '?store_id=' . $theirStore->id,
                $body
            );

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $uri . ' accepted a foreign store');
            $this->assertSame(
                __(WarehouseController::REFUSED_NO_STORE),
                $response->json('message'),
                $uri . ' answered about the foreign store instead of refusing for want of one'
            );
        }

        $this->assertSame(
            0,
            $this->allocationRows((int) $theirStore->id) + $this->allocationRows((int) $ownStore->id),
            "an outsider's write landed in a store they do not own"
        );
    }

    // ---- transfer ------------------------------------------------------------------------------

    /** A MOVE between two named warehouses preserves the total and reports both ends. */
    public function test_a_transfer_moves_the_units_and_preserves_the_total(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $default = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $from = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $to = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Homs depot']);
        $product = $this->makeProduct($store, 'Olive soap', 100);

        WarehouseInventory::allocate((int) $store->id, $from, (int) $product->id, 0, 40);

        $response = $this->bearer($merchant)->postJson(
            self::TRANSFER_URI . $product->id . '?store_id=' . $store->id,
            ['from_warehouse_id' => $from, 'to_warehouse_id' => $to, 'quantity' => 15]
        );

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        $breakdown = collect($response->json('data.breakdown'))->keyBy('warehouse_id');
        $this->assertSame(25, $breakdown[$from]['quantity'], 'the source did not fall by the move');
        $this->assertSame(15, $breakdown[$to]['quantity'], 'the destination did not rise by the move');
        $this->assertSame(60, $breakdown[$default]['quantity'], 'the derived remainder moved');
        $this->assertSame(
            100,
            array_sum(array_column($response->json('data.breakdown'), 'quantity')),
            'a move changed how many units exist'
        );
        $this->assertSame(
            100,
            (int) Product::withoutGlobalScopes()->find($product->id)->product_stock,
            'a move touched the authoritative stock figure, which is a business rule and not bookkeeping'
        );
    }

    /**
     * THE ASYMMETRY WITH `allocate()`: THE DEFAULT IS A LEGITIMATE SOURCE FOR A MOVE.
     *
     * `allocate()` refuses it because a stored row for the default would sit inside the sum that
     * derives its figure; a MOVE needs no row of its own, because the remainder falls on its own as
     * the explicit side rises. Driving this is what stops a later reader "fixing" the inconsistency.
     */
    public function test_a_transfer_out_of_the_default_warehouse_is_allowed(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $default = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $to = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $product = $this->makeProduct($store, 'Olive soap', 100);

        $response = $this->bearer($merchant)->postJson(
            self::TRANSFER_URI . $product->id . '?store_id=' . $store->id,
            ['from_warehouse_id' => $default, 'to_warehouse_id' => $to, 'quantity' => 20]
        );

        $response->assertStatus(200);
        $this->assertSame(
            1,
            $response->json('status'),
            'the default was refused as a SOURCE, which is allocate()\'s rule applied where it does '
            . 'not belong'
        );

        $breakdown = collect($response->json('data.breakdown'))->keyBy('warehouse_id');
        $this->assertSame(20, $breakdown[$to]['quantity']);
        $this->assertSame(80, $breakdown[$default]['quantity']);
    }

    /** A move of more than the source holds: refused as THAT, and nothing moved. */
    public function test_a_move_beyond_what_the_source_holds_is_refused_as_that(): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $from = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $to = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Homs depot']);
        $product = $this->makeProduct($store, 'Olive soap', 100);

        WarehouseInventory::allocate((int) $store->id, $from, (int) $product->id, 0, 7);

        $response = $this->bearer($merchant)->postJson(
            self::TRANSFER_URI . $product->id . '?store_id=' . $store->id,
            ['from_warehouse_id' => $from, 'to_warehouse_id' => $to, 'quantity' => 10]
        );

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            WarehouseInventory::REFUSED_BEYOND_HELD,
            $response->json('data.outcome'),
            'the depot the merchant picked was reported as the product total being wrong'
        );
        $this->assertSame(
            __('That warehouse does not hold that many of this product right now.'),
            $response->json('message')
        );

        $this->assertSame(
            7,
            (int) DB::table(WarehouseInventory::ALLOCATIONS)
                ->where('store_id', $store->id)
                ->where('warehouse_id', $from)
                ->value('quantity'),
            'a refused move took units off the source anyway'
        );
        $this->assertNull(
            DB::table(WarehouseInventory::ALLOCATIONS)
                ->where('store_id', $store->id)
                ->where('warehouse_id', $to)
                ->value('quantity'),
            'a refused move put units at the destination anyway'
        );
    }

    /** A move to the same warehouse is refused rather than swallowed as a no-op. */
    public function test_a_move_to_the_same_warehouse_is_refused(): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $depot = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $product = $this->makeProduct($store, 'Olive soap', 100);

        WarehouseInventory::allocate((int) $store->id, $depot, (int) $product->id, 0, 9);

        $response = $this->bearer($merchant)->postJson(
            self::TRANSFER_URI . $product->id . '?store_id=' . $store->id,
            ['from_warehouse_id' => $depot, 'to_warehouse_id' => $depot, 'quantity' => 1]
        );

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            WarehouseInventory::REFUSED_SAME_WAREHOUSE,
            $response->json('data.outcome')
        );
        $this->assertSame(
            __('Those are the same warehouse, so there is nothing to move.'),
            $response->json('message')
        );
        $this->assertSame(
            9,
            (int) DB::table(WarehouseInventory::ALLOCATIONS)
                ->where('store_id', $store->id)
                ->where('warehouse_id', $depot)
                ->value('quantity')
        );
    }

    /** A move onto ANOTHER TENANT'S warehouse is refused, and the source keeps its units. */
    public function test_a_move_onto_another_tenants_warehouse_is_refused(): void
    {
        [$merchant, $myStore] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $myStore->id, ['name' => 'Main store']);
        $from = WarehouseInventory::createWarehouse((int) $myStore->id, ['name' => 'Aleppo depot']);
        $product = $this->makeProduct($myStore, 'Olive soap', 100);
        WarehouseInventory::allocate((int) $myStore->id, $from, (int) $product->id, 0, 20);

        [, $theirStore] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $theirStore->id, ['name' => 'Their main']);
        $theirs = WarehouseInventory::createWarehouse((int) $theirStore->id, ['name' => 'Their depot']);

        $response = $this->bearer($merchant)->postJson(
            self::TRANSFER_URI . $product->id . '?store_id=' . $myStore->id,
            ['from_warehouse_id' => $from, 'to_warehouse_id' => $theirs, 'quantity' => 5]
        );

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            WarehouseInventory::REFUSED_FOREIGN_WAREHOUSE,
            $response->json('data.outcome')
        );
        $this->assertSame(
            20,
            (int) DB::table(WarehouseInventory::ALLOCATIONS)
                ->where('store_id', $myStore->id)
                ->where('warehouse_id', $from)
                ->value('quantity'),
            'units left this tenant for another one'
        );
        $this->assertSame(
            0,
            $this->allocationRows((int) $theirStore->id),
            'a row landed in the other tenant\'s dimension'
        );
    }

    // ---- helpers ---------------------------------------------------------------------------

    /**
     * One body per door, for the cases whose subject is the GATE rather than the figures.
     *
     * @return array<string,array<string,mixed>> uri (without the query string) => body
     */
    private function bothDoors(Product $product, int $from, int $to): array
    {
        return [
            self::ALLOCATE_URI . $product->id => ['warehouse_id' => $from, 'quantity' => 1],
            self::TRANSFER_URI . $product->id => [
                'from_warehouse_id' => $from,
                'to_warehouse_id' => $to,
                'quantity' => 1,
            ],
        ];
    }

    /** Allocation rows read through `DB::table()`, because a refusal's proof is the table. */
    private function allocationRows(int $storeId): int
    {
        return (int) DB::table(WarehouseInventory::ALLOCATIONS)->where('store_id', $storeId)->count();
    }

    private function makeProduct(Store $store, string $name, int $stock): Product
    {
        $product = new Product();
        $product->name = $name;
        $product->slug = \Illuminate\Support\Str::slug($name) . '-' . $store->id;
        $product->track_stock = 1;
        $product->stock_order_status = 'not_allow';
        $product->product_stock = $stock;
        $product->low_stock_threshold = 0;
        $product->price = 10;
        $product->sale_price = 0;
        $product->variant_product = 0;
        $product->status = 1;
        $product->store_id = $store->id;
        $product->created_by = $store->created_by;
        $product->save();

        return $product;
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }
}
