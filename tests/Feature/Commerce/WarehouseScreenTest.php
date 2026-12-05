<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Services\WarehouseInventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P04-P4-02` / `INV-001` — THE MERCHANT'S DOOR ONTO THE WAREHOUSE DIMENSION.
 * =================================================================================================
 *
 * WHAT THIS SLICE IS AND WHAT IT IS NOT. `App\Services\WarehouseInventory` already carried the whole
 * engine, tested by `Tests\Unit\Commerce\WarehouseDimensionTest`, and
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` recorded the remaining gap in one sentence: *"a merchant
 * cannot create a warehouse through the product. No route, API handler or Flutter contract surface
 * is touched."* This file drives the route, the controller and the three screens that close that,
 * and **nothing below them** — every mutation goes through the service, so no assertion here is
 * about arithmetic the service's own suite already pins.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DOOR IS DRIVEN BEFORE THE FORMS, AND IN FOUR PRINCIPALS RATHER THAN ONE.
 *
 * `permissions_as_gates => false`, so `@can()` and `$user->can()` are ALWAYS false here (measured,
 * CLAUDE.md §1); Laratrust has no super-admin bypass, so `isAbleTo()` ALONE REFUSES the platform
 * operator; and a merchant created before a permission name existed holds no role at all, so a
 * permission-only check locks them out of their own stock locations — the exact lockout this
 * repository has already paid for once, when six finance names were gated on while none was seeded.
 * So the ordering is operator, then tenant owner, then the named permission, and all four principals
 * are driven.
 *
 * `Manage Products` IS THE GATE AND IT IS SEEDED, which is asserted as a premise below rather than
 * claimed here: `SecurityTestCase::grantPermission()` does `Permission::firstOrCreate()`, so a
 * permission-admits case would pass for a name that exists nowhere in `Utility::addNewData()` while
 * production refused everybody.
 *
 * -------------------------------------------------------------------------------------------------
 * THE HANDLER IS ALSO CALLED DIRECTLY, AND THAT IS NOT BELT-AND-BRACES.
 *
 * CLAUDE.md §1: **a handler-level check behind an `abort()`ing middleware is INVISIBLE to an HTTP
 * test** — the middleware answers 403 and the handler never runs, so the route refuses whether or
 * not the handler checks anything, and `PlanController::planDisable` ADMITTED a `Customer` typed
 * `super admin` behind a gate whose HTTP tests were green (`GAP-307`). These routes carry no
 * permission middleware *today*, so the handler's own check is the whole control — which is exactly
 * the state in which somebody later adds middleware and the HTTP cases stop measuring anything.
 * {@see test_the_handler_refuses_a_foreign_warehouse_when_called_directly} is what survives that.
 *
 * -------------------------------------------------------------------------------------------------
 * NO `store_id` IS A PARAMETER ON ANY ROUTE, AND ONE IS POSTED ANYWAY TO PROVE IT IS IGNORED.
 *
 * CLAUDE.md names a tenant predicate built from caller-supplied input as this repository's most
 * productive defect class — four separate defects — so the hostile cases send the other tenant's
 * `store_id` in the body as well as their warehouse id in the URL.
 *
 * AND THE ABSENCE ASSERTIONS GO THROUGH RAW `DB::table()`. Neither `warehouses` nor
 * `product_warehouse_stock` has an Eloquent model at all (see the service's header), so there is no
 * global scope to strip — but `Product` is read here too, and CLAUDE.md records a cart test that
 * reported a store-B row deleted while the raw table still held it. Every "it is gone" / "it is
 * unchanged" assertion below reads the table.
 */
final class WarehouseScreenTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const URI = '/warehouses';

    private const PERMISSION = 'Manage Products';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /** PREMISE: without the two tables every absence asserted below is vacuous. */
    public function test_the_premise_that_the_dimension_is_installed(): void
    {
        $this->assertTrue(
            WarehouseInventory::available(),
            'PREMISE: `warehouses` and `product_warehouse_stock` must exist under the suite.'
        );
    }

    /**
     * PREMISE: EVERY WAREHOUSE ROUTE IS DECLARED ONCE AND CARRIES THE GROUP'S MIDDLEWARE.
     *
     * Two documented traps in one assertion, and neither is visible in a diff:
     *
     *   - **A later declaration REPLACES an earlier one for the same method+URI**, silently dropping
     *     the earlier middleware — `RouteCollection` keys on method+domain+uri, and module route
     *     files load from `app->booted()`, i.e. AFTER `routes/web.php`. So a module that declares
     *     `GET warehouses` would take the slot and this group's `auth` would disappear with it.
     *   - A route's protection is a property of the GROUP it sits in, and `test_a_signed_out_
     *     visitor_cannot_open_it` is the only case that depends on it. That case asserts a redirect,
     *     which an unauthenticated route whose handler happened to redirect would also produce.
     *
     * Keyed on `$route->getActionName()` rather than on the uri, because the tenancy skill's §7
     * records four completeness claims that missed what they covered by keying on spelling.
     */
    public function test_the_premise_that_every_warehouse_route_is_declared_once_and_guarded(): void
    {
        $seen = [];

        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            if (! str_starts_with((string) $route->getActionName(), \App\Http\Controllers\WarehouseController::class)) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }

                $key = $method . ' ' . $route->uri();

                $this->assertArrayNotHasKey(
                    $key,
                    $seen,
                    $key . ' is declared more than once, so whichever declaration lost the slot had '
                    . 'its middleware silently dropped'
                );

                $seen[$key] = $route->gatherMiddleware();
            }
        }

        /* SEVEN, AND THE FIGURE IS THE RATCHET WORKING ON ITS AUTHOR. This read 6 on the first
           run -- index, store, stock, allocate, edit, update, destroy is seven, and `routes/web.php`
           and the traceability row both said "six routes" too. Nothing else would have noticed: a
           miscount here does not fail any other test, it just quietly stops one route from being
           checked for its middleware. Corrected in all three places. */
        /* EIGHT since `INV-003` (2026-12-05): `POST warehouses/transfer/{product}` is the MOVE
           beside the SET, and the figure is restated here rather than counted because the whole
           point of this premise is that a route silently disappearing from the group would
           otherwise fail nothing. `WarehouseTransferTest` drives the new one. */
        $this->assertCount(
            8,
            $seen,
            'the eight warehouse routes were not all found, so this premise measures nothing: ' . implode(', ', array_keys($seen))
        );

        foreach ($seen as $key => $middleware) {
            foreach (['auth', 'xss', 'verified'] as $required) {
                $this->assertContains(
                    $required,
                    $middleware,
                    $key . ' does not carry `' . $required . '`, so it is not in the merchant group '
                    . 'and the signed-out case proves nothing about it'
                );
            }
        }
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The door
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_signed_out_visitor_cannot_open_it(): void
    {
        $response = $this->get(self::URI);

        $this->assertTrue($response->isRedirect(), 'the warehouse screen was served to a guest');
        $this->assertNotSame(
            401,
            $response->status(),
            'a 401 forces a logout in the shipped Flutter client; this codebase redirects or answers 403'
        );
    }

    public function test_a_staff_member_without_the_permission_is_refused(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $staff = $this->makeStaff($merchant);
        $staff->current_store = $store->id;
        $staff->save();

        $this->assertFalse(
            $staff->fresh()->isAbleTo(self::PERMISSION),
            'Premise: the staff member holds no product permission.'
        );

        $response = $this->actingAs($staff->fresh())->get(self::URI);

        $this->assertTrue(
            $this->refused($response),
            'a staff member who may not manage products read this store\'s stock locations'
        );
        $this->assertNotSame(404, $response->status(), 'the route does not exist, so this proves nothing');
    }

    public function test_the_tenant_owner_is_admitted_without_a_role(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $this->assertFalse(
            $merchant->fresh()->isAbleTo(self::PERMISSION),
            'Premise: the owner holds no product role, so this case tests the owner limb.'
        );

        $this->actingAs($this->merchantOn($store, $merchant))->get(self::URI)->assertOk();
    }

    /**
     * THE WORD "SEEDED" IS TESTED, NOT ASSERTED IN PROSE.
     *
     * `grantPermission()` creates the row on demand, so without this premise the case below would
     * be green for a permission name that cannot exist in production — where a name absent from
     * `Utility::addNewData()` evaluates FALSE for everybody, the tenant owner included.
     */
    public function test_the_seeded_permission_admits_a_staff_member(): void
    {
        $seed = $this->sourceWithoutComments(app_path('Models/Utility.php'));

        $this->assertTrue(
            str_contains($seed, '"' . self::PERMISSION . '",')
            || str_contains($seed, "'" . self::PERMISSION . "',"),
            'premise: `' . self::PERMISSION . '` must be in the application\'s seeded permission '
            . 'list. If it is not, this test still passes (grantPermission creates the row on '
            . 'demand) while production locks everybody out of the screen, the tenant owner included.'
        );

        [$merchant, $store] = $this->makeTenant();
        $holder = $this->makeStaff($merchant);
        $this->grantPermission($holder, self::PERMISSION);
        $holder->current_store = $store->id;
        $holder->save();

        $this->actingAs($holder->fresh())->get(self::URI)->assertOk();
    }

    /** GAP-223(b). An operator with nothing selected must not be handed store 1's warehouses. */
    public function test_an_operator_who_has_selected_no_store_is_refused(): void
    {
        $operator = $this->makePlatformAdmin(['current_store' => null]);

        $response = $this->actingAs($operator)->get(self::URI);

        $this->assertTrue(
            $this->refused($response),
            'the platform operator was shown a store\'s warehouses with no store selected; '
            . '`getCurrentStore()` answers the hardcoded literal 1 for a super admin'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Create, edit, delete — the happy paths
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_merchant_creates_their_first_warehouse_and_it_is_the_default(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $response = $this->actingAs($this->merchantOn($store, $merchant))->post(self::URI, [
            'name' => 'Damascus depot',
            'code' => 'DAM',
            'address' => 'Mazzeh',
            'priority' => 2,
            'is_active' => 1,
        ]);

        $this->assertTrue($response->isRedirect(), 'the create did not redirect');

        $row = DB::table('warehouses')->where('store_id', $store->id)->first();

        $this->assertNotNull($row, 'no warehouse row was written');
        $this->assertSame('Damascus depot', $row->name);
        $this->assertSame('DAM', $row->code);
        $this->assertSame(2, (int) $row->priority);

        /* `INV-001`: THE FIRST WAREHOUSE A STORE CREATES IS ITS DEFAULT whether the form asked or
           not — the service decides it, and the form above deliberately sends no `is_default`, so
           a screen that quietly set the flag itself would be indistinguishable from the service
           doing its job. The assertion is on the service's own answer. */
        $this->assertSame(
            (int) $row->id,
            WarehouseInventory::defaultWarehouseId($store->id),
            'the store\'s first warehouse is not its default, so the derived remainder has nowhere '
            . 'to live and the one invariant this dimension rests on is broken'
        );
    }

    public function test_a_warehouse_without_a_name_is_refused_and_nothing_is_written(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $response = $this->actingAs($this->merchantOn($store, $merchant))
            ->post(self::URI, ['name' => '   ']);

        $this->assertTrue($this->refused($response), 'a nameless warehouse was accepted');
        $this->assertSame(
            0,
            DB::table('warehouses')->where('store_id', $store->id)->count(),
            'a nameless warehouse row was written'
        );
    }

    public function test_a_merchant_edits_their_own_warehouse(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $id = WarehouseInventory::createWarehouse($store->id, ['name' => 'Aleppo']);

        $this->actingAs($this->merchantOn($store, $merchant))
            ->get(self::URI . '/' . $id . '/edit')
            ->assertOk()
            ->assertSee('Aleppo', false);

        $response = $this->actingAs($this->merchantOn($store, $merchant))->put(self::URI . '/' . $id, [
            'name' => 'Aleppo north',
            'code' => 'ALN',
            'priority' => 5,
            'address' => 'Jamiliya',
        ]);

        $this->assertTrue($response->isRedirect());

        $row = DB::table('warehouses')->where('id', $id)->first();

        $this->assertSame('Aleppo north', $row->name);
        $this->assertSame('ALN', $row->code);
        $this->assertSame(5, (int) $row->priority);
        $this->assertSame((int) $store->id, (int) $row->store_id, 'the edit moved the row to another store');
    }

    /**
     * AN UNCHECKED CHECKBOX POSTS NOTHING, so `is_active` has to be read as "absent means off" for
     * the screen to be able to deactivate a location at all. Driven in both directions, because a
     * handler that only ever read a present key would look correct on the activating leg.
     */
    public function test_a_warehouse_can_be_taken_out_of_service_and_put_back(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $id = WarehouseInventory::createWarehouse($store->id, ['name' => 'Homs', 'is_active' => 1]);

        $this->actingAs($this->merchantOn($store, $merchant))
            ->put(self::URI . '/' . $id, ['name' => 'Homs']);

        $this->assertSame(
            0,
            (int) DB::table('warehouses')->where('id', $id)->value('is_active'),
            'an unchecked box left the warehouse active, so a location cannot be taken out of service'
        );

        $this->actingAs($this->merchantOn($store, $merchant))
            ->put(self::URI . '/' . $id, ['name' => 'Homs', 'is_active' => 1]);

        $this->assertSame(
            1,
            (int) DB::table('warehouses')->where('id', $id)->value('is_active'),
            'the warehouse could not be put back into service'
        );
    }

    /** `INV-001`: moving the default demotes the previous holder rather than producing two. */
    public function test_making_another_warehouse_the_default_moves_the_flag(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $first = WarehouseInventory::createWarehouse($store->id, ['name' => 'First']);
        $second = WarehouseInventory::createWarehouse($store->id, ['name' => 'Second']);

        $this->assertSame($first, WarehouseInventory::defaultWarehouseId($store->id), 'premise');

        $this->actingAs($this->merchantOn($store, $merchant))
            ->put(self::URI . '/' . $second, ['name' => 'Second', 'is_default' => 1]);

        $this->assertSame($second, WarehouseInventory::defaultWarehouseId($store->id));
        $this->assertSame(
            1,
            (int) DB::table('warehouses')->where('store_id', $store->id)->where('is_default', 1)->count(),
            'the store now has two default warehouses'
        );
    }

    public function test_a_merchant_deletes_their_own_warehouse(): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse($store->id, ['name' => 'Keep']);
        $going = WarehouseInventory::createWarehouse($store->id, ['name' => 'Going']);

        $response = $this->actingAs($this->merchantOn($store, $merchant))
            ->delete(self::URI . '/' . $going);

        $this->assertTrue($response->isRedirect());
        $this->assertSame(
            0,
            DB::table('warehouses')->where('id', $going)->count(),
            'the warehouse row survived its own delete'
        );
    }

    /**
     * THE LAST DEFAULT CANNOT BE DELETED WHILE ANOTHER WAREHOUSE EXISTS — the service's rule, and
     * the refusal is asserted WITH ITS REASON rather than as "something went wrong": a 302 from a
     * missing row and a 302 from this rule are the same status and opposite facts (CLAUDE.md §1).
     */
    public function test_the_default_warehouse_cannot_be_deleted_while_another_exists(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $default = WarehouseInventory::createWarehouse($store->id, ['name' => 'Default']);
        WarehouseInventory::createWarehouse($store->id, ['name' => 'Other']);

        $this->actingAs($this->merchantOn($store, $merchant))->delete(self::URI . '/' . $default);

        $this->assertSame(
            1,
            DB::table('warehouses')->where('id', $default)->count(),
            'the default warehouse was deleted and the derived remainder has nowhere to live'
        );
        $this->assertStringContainsString(
            'default',
            strtolower((string) session('error')),
            'the refusal did not say that it was the default warehouse that could not be removed, '
            . 'so this assertion is satisfied by any refusal at all'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * One tenant against another, on every route
     * ---------------------------------------------------------------------------------------------
     */

    public function test_another_stores_warehouses_are_not_listed(): void
    {
        [$merchant, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        WarehouseInventory::createWarehouse($theirs->id, ['name' => 'Their depot']);
        WarehouseInventory::createWarehouse($mine->id, ['name' => 'My depot']);

        $response = $this->actingAs($this->merchantOn($mine, $merchant))->get(self::URI);

        $response->assertOk();
        $response->assertSee('My depot', false);
        $response->assertDontSee('Their depot', false);
    }

    public function test_another_stores_warehouse_cannot_be_opened_for_editing(): void
    {
        [$merchant, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        $foreign = WarehouseInventory::createWarehouse($theirs->id, ['name' => 'Their depot']);

        $response = $this->actingAs($this->merchantOn($mine, $merchant))
            ->get(self::URI . '/' . $foreign . '/edit');

        $this->assertTrue($this->refused($response), 'another store\'s warehouse opened for editing');
        $response->assertDontSee('Their depot', false);
        $this->assertNotSame(404, $response->status(), 'the edit route does not exist');
    }

    public function test_another_stores_warehouse_cannot_be_edited(): void
    {
        [$merchant, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        $foreign = WarehouseInventory::createWarehouse($theirs->id, ['name' => 'Their depot']);

        $response = $this->actingAs($this->merchantOn($mine, $merchant))->put(
            self::URI . '/' . $foreign,
            // The other tenant's store id in the body too: a predicate built from request input is
            // not a tenant check, and this is where that would show.
            ['name' => 'Mine now', 'store_id' => $theirs->id, 'is_default' => 1]
        );

        $this->assertTrue($this->refused($response), 'another store\'s warehouse was edited');

        $row = DB::table('warehouses')->where('id', $foreign)->first();

        $this->assertSame('Their depot', $row->name, 'another store\'s warehouse was renamed');
        $this->assertSame((int) $theirs->id, (int) $row->store_id, 'the row changed tenant');
    }

    public function test_another_stores_warehouse_cannot_be_deleted(): void
    {
        [$merchant, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        $foreign = WarehouseInventory::createWarehouse($theirs->id, ['name' => 'Their depot']);

        $response = $this->actingAs($this->merchantOn($mine, $merchant))
            ->delete(self::URI . '/' . $foreign);

        $this->assertTrue($this->refused($response), 'another store\'s warehouse was deleted');
        $this->assertSame(
            1,
            DB::table('warehouses')->where('id', $foreign)->count(),
            'another store\'s warehouse row is gone'
        );
    }

    /**
     * THE SAME QUESTION, ASKED OF THE HANDLER ITSELF, AND `edit()` IS THE ONE THAT MEASURES IT.
     *
     * See the class docblock for why a direct call is needed at all. Which handler to call is the
     * part that took measuring: `update()` and `destroy()` end in
     * `WarehouseInventory::updateWarehouse()` / `deleteWarehouse()`, and BOTH of those ask
     * `ownsWarehouse()` for themselves — so a direct call on either is refused by the service even
     * with every check in this controller deleted, and it would therefore have measured the
     * service's guard while appearing to measure the handler's. `edit()` writes nothing and the
     * service has no gate on a render, so the controller's own resolution is the WHOLE control
     * there. Driven after the mutation run showed exactly that masking
     * (`tests/Support/bin/mutate-p04-p4-02-warehouse-ui.py`, mutations 04-07).
     *
     * `update()` is called too, as the defence-in-depth leg: it must refuse, and the reason it
     * refuses is recorded in the mutation script rather than claimed here.
     */
    public function test_the_handler_refuses_a_foreign_warehouse_when_called_directly(): void
    {
        [$merchant, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        $foreign = WarehouseInventory::createWarehouse($theirs->id, ['name' => 'Their depot']);

        $this->actingAs($this->merchantOn($mine, $merchant));

        /* The default guard is `web` for a merchant, so nothing has to be put back here — but
           `auth()->user()` is asserted as a premise, because a handler that resolved nobody would
           refuse for the wrong reason and this case would read as a pass. */
        $this->assertNotNull(auth()->user(), 'premise: the merchant is the principal');

        $controller = app(\App\Http\Controllers\WarehouseController::class);

        /* THE READ. A rendered `View` and a `RedirectResponse` are different classes, so "it
           refused" is asserted on the TYPE rather than on a status an exception handler might also
           produce. */
        $read = $controller->edit(
            \Illuminate\Http\Request::create(self::URI . '/' . $foreign . '/edit', 'GET'),
            (string) $foreign
        );

        $this->assertInstanceOf(
            \Illuminate\Http\RedirectResponse::class,
            $read,
            'the handler itself rendered the edit screen for a warehouse belonging to another tenant'
        );

        /* THE WRITE, as the defence-in-depth leg. */
        $written = $controller->update(
            \Illuminate\Http\Request::create(self::URI . '/' . $foreign, 'PUT', ['name' => 'Mine now']),
            (string) $foreign
        );

        $this->assertTrue(
            $written->isRedirect(),
            'the handler itself did not refuse a write to another tenant\'s warehouse'
        );
        $this->assertSame(
            'Their depot',
            DB::table('warehouses')->where('id', $foreign)->value('name'),
            'the handler renamed another tenant\'s warehouse when called directly'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The breakdown screen, and the one invariant
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * Σ(breakdown) === `products.product_stock`, READ OFF THE RENDERED PAGE.
     *
     * The service's own suite proves the arithmetic. What this proves is that the SCREEN prints the
     * breakdown the service computes rather than a figure of its own — which is the only way a
     * second inventory engine could arrive through a view, and `ARCH-002` / `EX-002` forbid one.
     * The default's figure is deliberately NOT stored anywhere, so a screen that printed a stored
     * number would be printing something that does not exist.
     */
    public function test_the_breakdown_screen_sums_to_the_authoritative_total(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $named = WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $second = WarehouseInventory::createWarehouse($store->id, ['name' => 'Second depot']);

        $product = $this->product($store, 'Olive soap', 100);

        $this->assertSame(
            WarehouseInventory::ALLOCATED,
            WarehouseInventory::allocate($store->id, $second, (int) $product->id, 0, 30),
            'premise: the allocation the breakdown is about was refused'
        );

        $breakdown = WarehouseInventory::breakdownFor($store->id, (int) $product->id);

        $this->assertSame(
            100,
            array_sum(array_column($breakdown, 'quantity')),
            'premise: the service\'s own breakdown does not sum to the total, so nothing the screen '
            . 'prints could'
        );

        $response = $this->actingAs($this->merchantOn($store, $merchant))->get(self::URI . '/stock');

        $response->assertOk();

        $html = (string) $response->getContent();

        $this->assertStringContainsString('Olive soap', $html, 'the product is not on the breakdown screen');
        $this->assertStringContainsString('Second depot', $html, 'the named warehouse is not on the screen');
        $this->assertStringContainsString('Default depot', $html, 'the default warehouse is not on the screen');

        /* THE FIGURES THEMSELVES, in the markup the screen renders them into: 70 at the default
           (the remainder, 100 - 30) and 30 at the named one. A test that only asserted the total
           would pass against a screen that printed the total three times. The id is in the
           attribute so the assertion cannot be satisfied by the figure appearing anywhere on a page
           that also prints prices, counts and a paginator. */
        $this->assertStringContainsString(
            'data-ss-warehouse-quantity="' . $named . '">70<',
            $html,
            'the default warehouse\'s derived remainder is not printed as 70'
        );
        $this->assertStringContainsString(
            'data-ss-warehouse-quantity="' . $second . '">30<',
            $html,
            'the named warehouse\'s allocation is not printed as 30'
        );
    }

    public function test_another_stores_product_is_not_on_the_breakdown_screen(): void
    {
        [$merchant, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        WarehouseInventory::createWarehouse($mine->id, ['name' => 'My depot']);
        $this->product($theirs, 'Their secret product', 5);
        $this->product($mine, 'My product', 5);

        $response = $this->actingAs($this->merchantOn($mine, $merchant))->get(self::URI . '/stock');

        $response->assertOk();
        $response->assertSee('My product', false);

        /* `Product` carries a `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`, so
           the scope adds NO predicate for any principal (CLAUDE.md) -- `Product::find()` reaches
           every tenant's catalogue, which is the live cross-tenant stock drain of S19. The screen's
           own `where('store_id', ...)` is the whole control. */
        $response->assertDontSee('Their secret product', false);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Allocation — the merchant types a figure into a box that already shows one
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_merchant_allocates_units_to_a_named_warehouse(): void
    {
        [$merchant, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $named = WarehouseInventory::createWarehouse($store->id, ['name' => 'Second depot']);

        $product = $this->product($store, 'Laurel soap', 40);

        $response = $this->actingAs($this->merchantOn($store, $merchant))->post(
            self::URI . '/stock/' . $product->id,
            ['warehouse_id' => $named, 'quantity' => 12]
        );

        $this->assertTrue($response->isRedirect());
        $this->assertSame(
            12,
            (int) DB::table('product_warehouse_stock')
                ->where('warehouse_id', $named)
                ->where('product_id', $product->id)
                ->value('quantity'),
            'the allocation was not written'
        );

        /* THE SELLABLE TOTAL IS UNTOUCHED. Nothing on this screen may move `product_stock`: it is
           the only figure `ProductStockService`'s oversell predicate names, and moving it from a
           bookkeeping screen is how a stock business rule changes by accident. */
        $this->assertSame(
            40,
            (int) DB::table('products')->where('id', $product->id)->value('product_stock'),
            'allocating units changed the authoritative sellable total'
        );
    }

    /**
     * EACH REFUSAL IS ASSERTED WITH ITS OWN REASON, because the service gives them separate
     * outcomes precisely so a caller can tell them apart — and a refusal asserted without its
     * reason is satisfied by any refusal, including a crash or a validator firing first.
     */
    public function test_allocating_beyond_the_total_is_refused_with_its_reason(): void
    {
        [$merchant, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $named = WarehouseInventory::createWarehouse($store->id, ['name' => 'Second depot']);

        $product = $this->product($store, 'Pistachios', 10);

        $this->actingAs($this->merchantOn($store, $merchant))->post(
            self::URI . '/stock/' . $product->id,
            ['warehouse_id' => $named, 'quantity' => 11]
        );

        $this->assertSame(
            0,
            DB::table('product_warehouse_stock')->where('product_id', $product->id)->count(),
            'an allocation above the authoritative total was written'
        );
        $this->assertStringContainsString(
            'more units',
            strtolower((string) session('error')),
            'the refusal did not say that the figure exceeds what the product holds'
        );
    }

    public function test_allocating_to_the_default_warehouse_is_refused_with_its_reason(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $default = WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $product = $this->product($store, 'Figs', 10);

        $this->actingAs($this->merchantOn($store, $merchant))->post(
            self::URI . '/stock/' . $product->id,
            ['warehouse_id' => $default, 'quantity' => 4]
        );

        $this->assertSame(
            0,
            DB::table('product_warehouse_stock')->where('product_id', $product->id)->count(),
            'a row was written FOR the default warehouse, whose figure is the derived remainder -- '
            . 'the breakdown would then sum to total minus that row'
        );
        $this->assertStringContainsString(
            'left over',
            strtolower((string) session('error')),
            'the refusal did not explain that the default warehouse holds what is left over'
        );
    }

    /**
     * THE FOREIGN WAREHOUSE IS DELIBERATELY NOT THE OTHER TENANT'S DEFAULT, and the first version
     * of this case got that wrong in a way that would have read as a pass forever.
     *
     * `createWarehouse()` makes a store's FIRST warehouse its default unasked, so a fixture that
     * creates one warehouse for the other tenant and aims at it is aiming at their DEFAULT — and
     * `allocate()` refuses a figure for any default with `REFUSED_DEFAULT_WAREHOUSE`. The case
     * would then have been green with the cross-tenant rule deleted, because a different rule
     * fired. That is CLAUDE.md's "the test cannot tell the two readings apart", so the other tenant
     * gets a default AND a named warehouse and the named one is the target — and the REASON is
     * asserted, because the two refusals are different facts.
     */
    public function test_another_stores_warehouse_cannot_receive_an_allocation(): void
    {
        [$merchant, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        WarehouseInventory::createWarehouse($mine->id, ['name' => 'My default']);
        WarehouseInventory::createWarehouse($theirs->id, ['name' => 'Their default']);
        $foreign = WarehouseInventory::createWarehouse($theirs->id, ['name' => 'Their depot']);

        $this->assertNotSame(
            $foreign,
            WarehouseInventory::defaultWarehouseId($theirs->id),
            'premise: the target must NOT be the other tenant\'s default, or the default rule '
            . 'refuses and this case cannot see the cross-tenant rule at all'
        );

        $product = $this->product($mine, 'Mine', 10);

        $response = $this->actingAs($this->merchantOn($mine, $merchant))->post(
            self::URI . '/stock/' . $product->id,
            ['warehouse_id' => $foreign, 'quantity' => 5, 'store_id' => $theirs->id]
        );

        $this->assertTrue($this->refused($response), 'an allocation reached another tenant\'s warehouse');
        $this->assertStringContainsString(
            'warehouse not found',
            strtolower((string) session('error')),
            'the refusal did not name the warehouse as the thing that was not found, so a '
            . 'different rule may have fired'
        );
        $this->assertSame(
            0,
            DB::table('product_warehouse_stock')->where('warehouse_id', $foreign)->count(),
            'a row was written against another tenant\'s warehouse'
        );
    }

    public function test_another_stores_product_cannot_be_allocated(): void
    {
        [$merchant, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        WarehouseInventory::createWarehouse($mine->id, ['name' => 'My default']);
        $named = WarehouseInventory::createWarehouse($mine->id, ['name' => 'My depot']);

        $foreignProduct = $this->product($theirs, 'Their product', 10);

        $response = $this->actingAs($this->merchantOn($mine, $merchant))->post(
            self::URI . '/stock/' . $foreignProduct->id,
            ['warehouse_id' => $named, 'quantity' => 5]
        );

        $this->assertTrue($this->refused($response), 'another tenant\'s product was allocated');
        $this->assertStringContainsString(
            'product not found',
            strtolower((string) session('error')),
            'the refusal did not name the PRODUCT as the thing that was not found; the warehouse '
            . 'here is the merchant\'s own, so any other reason means a different rule fired'
        );
        $this->assertSame(
            0,
            DB::table('product_warehouse_stock')->where('product_id', $foreignProduct->id)->count(),
            'an allocation row names another tenant\'s product'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Fixtures and shared predicates
     * ---------------------------------------------------------------------------------------------
     */

    private function refused($response): bool
    {
        return $response->status() === 403 || ($response->isRedirect() && session()->has('error'));
    }

    private function merchantOn($store, $merchant)
    {
        $merchant->current_store = $store->id;
        $merchant->save();

        return $merchant->fresh();
    }

    /**
     * A SIMPLE PRODUCT (`variant_product = 0`), written through Eloquent.
     *
     * `Product` is `Cachable`: a raw `DB::table('products')->insert()` would leave a later Eloquent
     * read serving nothing, and CLAUDE.md records three measured false readings from that shape
     * under `CACHE_STORE=array`.
     */
    private function product($store, string $name, int $stock): Product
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

        return $product->fresh();
    }
}
