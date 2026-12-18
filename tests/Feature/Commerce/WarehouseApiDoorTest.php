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
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-001` / `INV-002` — THE WAREHOUSE READ DOORS' GATE, LIMB BY LIMB.
 * =================================================================================================
 *
 * `GET api/admin/warehouses` and `GET api/admin/warehouses/stock` are new, and they are the first
 * warehouse routes this API has ever carried: the web panel has had the whole surface since
 * `INV-001` while `routes/api.php` had none of it.
 *
 * **A PRINCIPAL PER LIMB, BECAUSE THE GATE HAS THREE AND THE ORDER IS THE CONTROL.**
 * {@see WarehouseController::permits()} answers operator, then tenant root, then
 * `MerchantPermissions::allows('Manage Products', $storeId)` — and `isAbleTo()` ALONE REFUSES THE
 * PLATFORM OPERATOR, so a test driving only a merchant proves nothing about the first limb and one
 * driving only the operator proves nothing about the third.
 *
 * **AND EVERY REFUSAL IS KEYED ON ITS REASON, NEVER ON ITS STATUS.** `ApiResponser::error()` answers
 * HTTP **200** with `status: 0`, so a gate refusal, an unselected store and an uninstalled dimension
 * are the SAME envelope and three different facts. A `status: 0` assertion alone would pass whichever
 * of them happened — including one that had nothing to do with authorization.
 *
 * **`custom.auth` IS NOT THE GATE.** It logs a token's owner into the guard matching the TOKENABLE
 * CLASS, so a `Customer`'s and a `DeliveryBoy`'s token both PASS it while `auth('web')` stays null.
 * A customer-token probe CANNOT test the trap on its own — it takes the safe branch — so a driver's
 * token is driven too.
 *
 * @see \App\Http\Controllers\Api\WarehouseApiController
 * @see \App\Http\Controllers\WarehouseController  the web twin whose gate this door calls
 */
final class WarehouseApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const LIST_URI = '/api/admin/warehouses';

    private const STOCK_URI = '/api/admin/warehouses/stock';

    /** PREMISE: without the two tables every absence asserted below is vacuous. */
    public function test_the_premise_that_the_dimension_is_installed(): void
    {
        $this->assertTrue(
            WarehouseInventory::available(),
            'PREMISE: `warehouses` and `product_warehouse_stock` must exist under the suite, or the '
            . 'whole of this file measures the not-installed refusal instead of the gate.'
        );
    }

    /**
     * PREMISE: EVERY ROUTE OF THIS CONTROLLER IS DECLARED ONCE, IN THE ADMIN GROUP, WITH ITS
     * MIDDLEWARE -- FOUR SINCE 2026-12-15, AND THE METHOD NAME STILL SAYS "BOTH" ON PURPOSE.
     *
     * The name is cited by a comment further down this file and renaming it would leave that
     * citation pointing at nothing, which is the stale-key hazard `CLAUDE.md` §3 spends a paragraph
     * on -- so the COUNT lives in the assertion, where it is measured, rather than in the name,
     * where nothing checks it. The assertion gained the two write URIs; the middleware checks in
     * the loop already covered them, because the loop is keyed on the CONTROLLER and not on a list
     * of paths. That is why this premise caught the change at all.
     *
     * A later declaration REPLACES an earlier one for the same method+URI in this codebase and
     * silently drops the earlier middleware, and module route files load from `app->booted()` — so a
     * module declaring `GET warehouses` would take the slot and `custom.auth` would leave with it.
     * Keyed on the ACTION rather than on the uri, because four completeness claims in this project
     * have missed what they covered by keying on spelling.
     */
    public function test_the_premise_that_both_doors_are_declared_once_and_guarded(): void
    {
        $seen = [];

        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            $action = (string) $route->getActionName();

            if (! str_starts_with($action, \App\Http\Controllers\Api\WarehouseApiController::class)) {
                continue;
            }

            $seen[] = $route->uri() . ' [' . implode(',', $route->methods()) . ']';

            $this->assertContains('custom.auth', $route->gatherMiddleware(), $action
                . ' does not carry `custom.auth`, so it would be reachable with no token at all.');
            $this->assertContains('AdminApiLog', $route->gatherMiddleware(), $action
                . ' does not carry `AdminApiLog`, so it is outside the owner\'s allowlisted logging.');
        }

        sort($seen);

        $this->assertSame([
            'api/admin/warehouses [GET,HEAD]',
            'api/admin/warehouses [POST]',
            'api/admin/warehouses/stock [GET,HEAD]',
            'api/admin/warehouses/stock/{product} [POST]',
            'api/admin/warehouses/transfer/{product} [POST]',
            'api/admin/warehouses/{warehouse} [DELETE]',
            'api/admin/warehouses/{warehouse} [POST]',
        ], $seen, 'the warehouse API surface changed. The two STOCK POSTs (`warehouses/stock/{product}` '
            . 'and `warehouses/transfer/{product}`) are `INV-001`\'s allocation SET and `INV-003`\'s MOVE, '
            . 'declared 2026-12-15 and driven by `WarehouseApiWriteDoorTest`; they move units BETWEEN '
            . 'places and preserve the sellable total. The three PLACE writes (`POST warehouses`, '
            . '`POST warehouses/{warehouse}`, `DELETE warehouses/{warehouse}`) are the CRUD of the places '
            . 'themselves, declared 2026-12-18 and driven by `WarehousePlaceWriteDoorTest`, the phone\'s '
            . 'twin of the web `warehouses` resource. ~~READ ONLY is a decision, not an oversight: a POST '
            . 'here would be a stock write whose concurrency guarantees SQLite cannot measure.~~ THAT '
            . 'SENTENCE WAS MINE AND WAS WRONG, and this is the FIFTH place it was written and the '
            . 'only ASSERTED one: a write door implements no concurrency, it calls the same '
            . '`WarehouseInventory` mutators the web panel has called since `INV-001`, and the two '
            . 'MariaDB harnesses the sentence treats as unavailable were already in this repository '
            . '(18/0 and 16/0 on 10.11.14, re-run before the doors were declared). `RENAME IS A POST, '
            . 'NOT A PUT`, which is the admin group\'s own convention (see `routes/api.php`); the web '
            . 'resource uses PUT. What this premise pins is the whole of it: the surface is exactly these '
            . 'seven, each declared once, each carrying both middlewares.');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * THE THREE PRINCIPALS
     * ---------------------------------------------------------------------------------------------
     */

    /** THE VERDICT LIMB: a real member of the owning store holding no product permission. */
    public function test_a_staff_member_without_the_product_permission_is_refused_by_reason(): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);

        $staff = $this->makeStaff($merchant, ['current_store' => $store->id]);
        Cache::forget('admin_details');

        foreach ([self::LIST_URI, self::STOCK_URI] as $uri) {
            $response = $this->bearer($staff)->getJson($uri . '?store_id=' . $store->id);

            /* NOT A 401 ON ANY PATH: the shipped app force-clears its session on one, so a staff
               member opening a screen they may not see would be logged out of everything. */
            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $uri);

            /* KEYED ON THE REASON. `No store is selected.` is also a `status: 0` and would mean the
               fixture was wrong rather than the gate right. */
            $this->assertSame(
                WarehouseController::REFUSED_NOT_AUTHORISED,
                $response->json('message'),
                $uri . ' refused for a reason that is not the permission.'
            );

            /* AND NOTHING LEAKED WITH THE REFUSAL. */
            $this->assertNull($response->json('data.warehouses'), $uri);
        }
    }

    /**
     * EACH LIMB OF THE THREE-LIMB GATE, PINNED BY THE PRINCIPAL THAT ALONE ADMITS IT.
     *
     * **THIS CASE WAS ADDED AFTER THE FACT, BY AN INDEPENDENT REVIEW OF THE FIRST FOURTEEN, AND THE
     * REVIEW WAS RIGHT: TWENTY-SEVEN GREEN CASES MEASURED ONE LIMB OF THREE.** Both other principals
     * were admitted by limb 2 before the limb their case named was reached:
     *
     *   - `makePlatformAdmin()` writes the canonical lowercase `super admin`, and `User::creatorId()`
     *     answers the user's OWN id for that spelling, so limb 2 admitted the operator and limb 1 was
     *     never evaluated.
     *
     * **AND THE MUTATION RUN THEN REFUTED HALF OF THAT REVIEW, WHICH IS WHY THE RESULT IS WRITTEN
     * HERE RATHER THAN THE EXPECTATION.** Deleting limb 1 outright leaves all fifteen cases GREEN,
     * and no test can do better, because **`MerchantPermissions::names()` HAS ITS OWN OPERATOR LIMB**
     * — it returns `[WILDCARD]` for any principal `UserPolicy::isOperator()` accepts — so limb 3
     * admits the operator too and limb 1 is a short-circuit rather than a distinct authorization
     * decision. A case that claimed to pin limb 1 would be claiming to measure a behavioural
     * difference that does not exist. What IS pinned below is that the `'Super Admin'` SPELLING is
     * admitted at all: limb 2 refuses it (case-sensitive `==`), so if the operator wildcard ever
     * left `names()`, that merchant-facing lockout would land here. Forcing limb 3 to refuse is
     * caught, by this case and by this case alone — 1 failed, 14 passed.
     *
     * The reviewer's reasoning about `creatorId()`'s spellings was exactly right; only the
     * consequence was wrong, and it was wrong in the safe direction. Recorded in full because
     * *"I ran the mutation and it survived for a reason"* is a different fact from *"nobody ran it"*.
     *   - `makeMerchant()` writes `admin`, for which `creatorId()` does the same, so limb 2 admitted
     *     the merchant and `MerchantPermissions::allows()` was never reached in the ADMITTING
     *     direction. The only case that reached limb 3 at all expects a REFUSAL, so a change making
     *     that limb always-false would have left every case green: merchants and the operator still
     *     get in by limbs 2 and 1, and the staff member is still refused — for the wrong reason.
     *
     * This is defect shape #8 from `.claude/skills/store-syria-laravel-tenancy/`, and it is not
     * hypothetical here: `Mkt005SegmentTierApiDoorTest`'s operator case records a mutation that
     * DELETED the operator limb outright and survived 31 green cases, two days before this door was
     * written. **A three-limb gate needs a principal per limb or two of the three are unasserted
     * while the suite reads green**, and that sentence is in this file's own class docblock — the
     * trap arrived in the file that warns about it.
     *
     * LIMB 2 IS NOT RE-DRIVEN HERE. {@see test_the_owning_merchant_is_served_their_warehouses_and_the_breakdown()}
     * is exactly that principal and asserts the whole payload; a second copy would be the duplicated
     * figure this project keeps deleting rather than updating.
     */
    public function test_each_gate_limb_is_driven_by_the_principal_that_alone_admits_it(): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);

        /*
         * ---- LIMB 1 ALONE: the `'Super Admin'` spelling.
         *
         * `UserPolicy::isOperator()` lower-cases before comparing, so this row IS the platform
         * operator; `creatorId()` compares `type` with a case-SENSITIVE `==`, so it is NOT its own
         * tenant root and limb 2 cannot admit it; and it holds no role, so limb 3 cannot either.
         * The spelling is not a contrivance — `users.type` is `utf8mb4_unicode_ci`, which folds case,
         * so such a row is the operator to every SQL predicate in the product.
         */
        $operator = User::find($this->makeMerchant(['type' => 'Super Admin'])->id);
        Cache::forget('admin_details');

        $this->assertTrue(
            \App\Policies\UserPolicy::isOperator($operator),
            'premise: this spelling must still read as the operator, or the case below proves nothing'
        );
        $this->assertNotSame(
            (int) $operator->id,
            (int) $operator->creatorId(),
            'this spelling is its own tenant root, so limb 2 would admit it and limb 1 would again '
            . 'be untested — which is exactly how the operator case above read for a day'
        );
        /*
         * `isAbleTo()` ALONE REFUSES THE OPERATOR — there is no super-admin bypass in Laratrust here
         * — so this assertion is true and says nothing about limb 3. The limb calls
         * `MerchantPermissions::allows()`, which asks a DIFFERENT question: `names()` answers
         * `[WILDCARD]` for an operator. Both are asserted so the next reader cannot mistake the
         * first for the second, which is the mistake the docblock above records.
         */
        $this->assertFalse(
            (bool) $operator->isAbleTo(WarehouseController::PERMISSION),
            'premise: this principal holds no role, so a bare isAbleTo() must refuse it'
        );
        $this->assertTrue(
            \App\Services\MerchantPermissions::allows(
                $operator,
                WarehouseController::PERMISSION,
                (int) $store->id
            ),
            'premise, and the reason limb 1 cannot be isolated: names() returns the wildcard for an '
            . 'operator, so limb 3 admits them as well. If this ever answers false, limb 1 becomes '
            . 'the only thing admitting a Super Admin-spelled operator and the mutation above '
            . 'becomes catchable.'
        );

        $byOperator = $this->bearer($operator)
            ->getJson(self::LIST_URI . '?store_id=' . $store->id);

        $byOperator->assertStatus(200);
        $this->assertSame(1, $byOperator->json('status'), 'limb 1 no longer admits the operator');
        $this->assertSame(
            ['Main store', 'Aleppo depot'],
            array_column((array) $byOperator->json('data.warehouses'), 'name')
        );

        /*
         * ---- LIMB 3 ALONE: permitted staff of the owning store.
         *
         * `created_by` is their employer, so `creatorId()` is not their own id and limb 2 cannot
         * admit them; they are not an operator either. This is also the ONLY case on this surface
         * that pins the STORE ARGUMENT handed to `permits()`: `MerchantPermissions::allows()` is
         * store-scoped, so a door passing `0` or the wrong store would refuse this principal while
         * every other case stayed green. That ordering — store resolved BEFORE the permission, the
         * opposite of `Api\OrderPickListApiController::index()` — is the decision this door exists
         * to get right, and until now nothing asserted it in the admitting direction.
         */
        $staff = $this->makeStaff($merchant, ['current_store' => $store->id]);
        $this->grantPermission($staff, WarehouseController::PERMISSION);
        Cache::forget('admin_details');

        $this->assertFalse(
            \App\Policies\UserPolicy::isOperator($staff),
            'premise: limb 1 must not admit the staff member'
        );
        $this->assertNotSame(
            (int) $staff->id,
            (int) $staff->creatorId(),
            'the staff fixture is its own tenant root, so limb 2 would admit it and limb 3 would '
            . 'again be untested'
        );

        foreach ([self::LIST_URI, self::STOCK_URI] as $uri) {
            $byStaff = $this->bearer($staff)->getJson($uri . '?store_id=' . $store->id);

            $byStaff->assertStatus(200);
            $this->assertSame(
                1,
                $byStaff->json('status'),
                $uri . ' refused a staff member who holds ' . WarehouseController::PERMISSION
                . ' — either limb 3 stopped admitting, or the store id reaching permits() is not the '
                . 'one AdminApiStore resolved'
            );
        }
    }

    /** THE POSITIVE CONTROL: without it, "nobody got in" passes for a gate. */
    public function test_the_owning_merchant_is_served_their_warehouses_and_the_breakdown(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), WarehouseController::PERMISSION);
        Cache::forget('admin_details');

        /*
         * TWO WAREHOUSES, AND THE ORDER MATTERS. The FIRST one a store creates becomes its DEFAULT,
         * and the default's figure is the DERIVED REMAINDER of everything the named warehouses hold
         * — so the service REFUSES an allocation against it. This fixture allocated against a single
         * warehouse at first and read 10 where it expected 6: the allocation had been refused
         * `REFUSED_DEFAULT_WAREHOUSE` and the figure was the remainder, which is the door reporting
         * correctly and the test misunderstanding the domain.
         */
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $named = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $product = $this->makeProduct($store, 'Aleppo Soap', 10);

        /* THE OUTCOME IS ASSERTED, so a refused allocation can never again read as a wrong figure. */
        $this->assertSame(
            WarehouseInventory::ALLOCATED,
            WarehouseInventory::allocate((int) $store->id, $named, (int) $product->id, WarehouseInventory::NO_VARIANT, 6)
        );

        $list = $this->bearer(User::find($merchant->id))
            ->getJson(self::LIST_URI . '?store_id=' . $store->id);

        $list->assertStatus(200);
        $this->assertSame(1, $list->json('status'));
        $this->assertSame(
            ['Main store', 'Aleppo depot'],
            collect($list->json('data.warehouses'))->pluck('name')->all(),
            'the list is in the service\'s automatic-selection order (`priority`, then `id`), which '
            . 'is the order the sourcing engine itself walks and is therefore not cosmetic.'
        );
        $this->assertTrue($list->json('data.installed'));

        $stock = $this->bearer(User::find($merchant->id))
            ->getJson(self::STOCK_URI . '?store_id=' . $store->id);

        $stock->assertStatus(200);
        $this->assertSame(1, $stock->json('status'));
        $this->assertSame('Aleppo Soap', $stock->json('data.products.0.name'));

        /* THE FIGURES ARE THE SERVICE'S, NOT THIS DOOR'S: the authoritative total beside the
           warehouse's own figure, so the app can show a merchant that the parts add up. */
        $this->assertSame(10, $stock->json('data.products.0.total'));

        $rows = collect($stock->json('data.products.0.breakdown'))->keyBy('warehouse_id');
        $this->assertSame(6, (int) $rows[$named]['quantity']);
    }

    /** THE TENANCY LIMB: another tenant's rows are absent from both doors. */
    public function test_another_tenants_warehouse_and_product_are_absent_from_both_doors(): void
    {
        [$mine, $myStore] = $this->makeTenant();
        $this->grantPermission(User::find($mine->id), WarehouseController::PERMISSION);

        $other = $this->makeMerchant();
        $theirStore = $this->makeStore($other);
        Cache::forget('admin_details');

        WarehouseInventory::createWarehouse((int) $theirStore->id, ['name' => 'Their secret depot']);
        WarehouseInventory::createWarehouse((int) $myStore->id, ['name' => 'My depot']);
        $theirProduct = $this->makeProduct($theirStore, 'Their secret product', 4);
        $this->makeProduct($myStore, 'My product', 4);

        $list = $this->bearer(User::find($mine->id))
            ->getJson(self::LIST_URI . '?store_id=' . $myStore->id);

        $names = collect($list->json('data.warehouses'))->pluck('name')->all();
        $this->assertSame(['My depot'], $names);

        $stock = $this->bearer(User::find($mine->id))
            ->getJson(self::STOCK_URI . '?store_id=' . $myStore->id);

        $products = collect($stock->json('data.products'))->pluck('name')->all();
        $this->assertSame(['My product'], $products);

        /*
         * AND THE `product_id` FILTER CANNOT REACH ACROSS EITHER. `Product` carries a `StoreScope`
         * and is NOT in `scoped_models`, so the scope adds NO predicate for any principal —
         * `Product::find()` reaches every tenant's catalogue, which is the live cross-tenant stock
         * drain of S19. The handler's own `where('store_id', ...)` is the whole control, and naming
         * the foreign id must yield an EMPTY page rather than that product.
         */
        $filtered = $this->bearer(User::find($mine->id))->getJson(
            self::STOCK_URI . '?store_id=' . $myStore->id . '&product_id=' . $theirProduct->id
        );

        $this->assertSame(1, $filtered->json('status'));
        $this->assertSame([], $filtered->json('data.products'));
        $filtered->assertDontSee('Their secret product', false);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The token-boundary cases, which a customer-token probe cannot reach on its own
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_shoppers_token_passes_the_middleware_and_is_refused_by_the_gate(): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);

        $customer = Customer::forceCreate([
            'first_name' => 'Warehouse',
            'last_name' => 'Shopper',
            'email' => 'warehouseshopper' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
        ]);

        foreach ([self::LIST_URI, self::STOCK_URI] as $uri) {
            $response = $this->bearer($customer)->getJson($uri . '?store_id=' . $store->id);

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $uri);
            $this->assertSame(
                WarehouseController::REFUSED_NOT_AUTHORISED,
                $response->json('message'),
                $uri . ': a `Customer` is not a Laratrust subject and `isAbleTo()` on one is a FATAL, '
                . 'so the `instanceof User` guard must refuse before any permission is asked.'
            );
        }
    }

    public function test_a_drivers_token_is_refused_the_same_way(): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);

        $driver = DeliveryBoy::withoutGlobalScopes()->create([
            'name' => 'Warehouse Driver',
            'email' => 'warehousedriver' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);

        /* BOTH DOORS. This drove the list alone until a review noted the asymmetry with the shopper
           case above; a gate is per-route, so one route proving nothing about the other is the whole
           reason `test_the_premise_that_both_doors_are_declared_once_and_guarded` exists. */
        foreach ([self::LIST_URI, self::STOCK_URI] as $uri) {
            $response = $this->bearer($driver)->getJson($uri . '?store_id=' . $store->id);

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $uri);
            $this->assertSame(
                WarehouseController::REFUSED_NOT_AUTHORISED,
                $response->json('message'),
                $uri
            );
        }
    }

    public function test_no_token_at_all_is_refused_by_the_middleware(): void
    {
        foreach ([self::LIST_URI, self::STOCK_URI] as $uri) {
            $response = $this->getJson($uri);

            /*
             * `custom.auth`'s own refusal, not the handler's — the handler is never reached, which is
             * the point of asserting it separately from the gate above.
             *
             * KEYED ON THE REASON, AND THIS CASE READ `assertNotSame(1, status)` ALONE UNTIL AN
             * INDEPENDENT REVIEW REFUSED IT. That is satisfied by a 404 from a withdrawn route, by a
             * 500, and by a refusal from any layer at all — the vacuous shape this file's own docblock
             * forbids. `CustomAuth::unauthenticated()` answers HTTP 401 with `Unauthenticated.`, so
             * both are asserted and the case now also pins THE ONE PLACE ON THIS SURFACE WHERE A 401
             * IS CORRECT: the shipped app force-clears its session on a 401, which is why every
             * refusal BELOW the middleware is a 200, and why this one must stay above it.
             */
            $response->assertStatus(401);
            $this->assertSame(0, $response->json('status'), $uri);
            $this->assertSame('Unauthenticated.', $response->json('message'), $uri);
        }
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The operator, and the store that must come from the principal
     * ---------------------------------------------------------------------------------------------
     */

    public function test_an_operator_naming_a_merchant_is_served_that_merchants_warehouses(): void
    {
        $operator = $this->makePlatformAdmin();

        [$merchant, $store] = $this->makeTenant();
        Cache::forget('admin_details');

        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);

        $response = $this->bearer($operator)->getJson(self::LIST_URI . '?store_id=' . $store->id);

        $response->assertStatus(200);
        /*
         * THE OPERATOR IS SERVED, AND THIS COMMENT CLAIMED MORE THAN THE CASE MEASURES UNTIL AN
         * INDEPENDENT REVIEW REFUSED IT. It read *"THE FIRST LIMB, AND ONLY THE OPERATOR REACHES
         * IT"*. It does not: `makePlatformAdmin()` writes the canonical lowercase `super admin`, for
         * which `User::creatorId()` returns the user's OWN id, so **limb 2 — the tenant-root limb —
         * admits this principal by itself** and a mutation deleting limb 1 would leave this case
         * green. The journey assertion is still worth keeping (an operator naming a merchant IS
         * served that merchant's warehouses, which is the product behaviour); what it is not is a
         * test of the operator limb. {@see test_each_gate_limb_is_driven_by_the_principal_that_alone_admits_it()}
         * is, and the same mistake was measured on the sibling door two days earlier --
         * `Mkt005SegmentTierApiDoorTest`'s operator case records a mutation that deleted the limb
         * outright and survived 31 green cases.
         */
        $this->assertSame(1, $response->json('status'));
        $this->assertSame('Aleppo depot', $response->json('data.warehouses.0.name'));
    }

    public function test_an_operator_naming_no_merchant_is_refused_rather_than_served_store_one(): void
    {
        $operator = $this->makePlatformAdmin();

        /* A DECOY BURNING ID 1. The web twin reads `OperatorStoreSelection::reportStoreId()`, whose
           fall-back can resolve a real merchant's tenant; `AdminApiStore` resolves NOTHING for an
           operator who names no store, which is the narrower answer and the one asserted here. */
        $decoy = $this->makeMerchant();
        $decoyStore = $this->makeStore($decoy);
        WarehouseInventory::createWarehouse((int) $decoyStore->id, ['name' => 'Decoy depot']);
        Cache::forget('admin_details');

        $response = $this->bearer($operator)->getJson(self::LIST_URI);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(WarehouseController::REFUSED_NO_STORE, $response->json('message'));
        $response->assertDontSee('Decoy depot', false);
    }

    public function test_a_merchant_naming_another_tenants_store_id_is_refused_for_want_of_a_store(): void
    {
        [$mine] = $this->makeTenant();
        $this->grantPermission(User::find($mine->id), WarehouseController::PERMISSION);

        $other = $this->makeMerchant();
        $theirStore = $this->makeStore($other);
        WarehouseInventory::createWarehouse((int) $theirStore->id, ['name' => 'Their depot']);
        Cache::forget('admin_details');

        $response = $this->bearer(User::find($mine->id))
            ->getJson(self::LIST_URI . '?store_id=' . $theirStore->id);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        /*
         * `No store is selected.` AND NOT `Permission denied.`, which is the honest reason: the id
         * never resolved to a store this principal owns, so there was no store in which to ask the
         * permission. A predicate built from caller input is not a tenant check — `AdminApiStore`
         * intersects the asked id with the principal's OWN stores, which is why this is a refusal
         * and not a served foreign tenant.
         */
        $this->assertSame(WarehouseController::REFUSED_NO_STORE, $response->json('message'));
        $response->assertDontSee('Their depot', false);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The payload's own facts
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_variant_product_carries_each_variants_own_breakdown(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), WarehouseController::PERMISSION);
        Cache::forget('admin_details');

        /* The default first, then the one a figure can be saved against — see the owner leg. */
        WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $named = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Aleppo depot']);
        $product = $this->makeProduct($store, 'Aleppo Soap', 10);
        $product->variant_product = 1;
        $product->save();

        $variantId = \Illuminate\Support\Facades\DB::table('product_variants')->insertGetId([
            'product_id' => $product->id,
            'store_id' => $store->id,
            'variant' => 'Large / Olive',
            'sku' => 'SKU-LO',
            'price' => 10,
            'stock' => 4,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(
            WarehouseInventory::ALLOCATED,
            WarehouseInventory::allocate((int) $store->id, $named, (int) $product->id, (int) $variantId, 3)
        );

        $response = $this->bearer(User::find($merchant->id))
            ->getJson(self::STOCK_URI . '?store_id=' . $store->id);

        $this->assertTrue($response->json('data.products.0.variant_product'));

        /*
         * A VARIANT SELLS FROM ITS OWN STOCK, sourced from a `product_warehouse_stock` row keyed on
         * `variant_id` and not from the product's row. The web screen printed the PRODUCT's
         * breakdown beside a sentence saying otherwise until `P04-P4-02` gap (c), so a variant sale
         * moved a figure the merchant had never been offered. Asserted on a variant whose figure
         * DIFFERS from the product's, so the case cannot pass by coincidence.
         */
        $this->assertSame('Large / Olive', $response->json('data.products.0.variants.0.label'));
        $this->assertSame(4, $response->json('data.products.0.variants.0.stock'));

        $rows = collect($response->json('data.products.0.variants.0.breakdown'))->keyBy('warehouse_id');
        $this->assertSame(3, (int) $rows[$named]['quantity']);
    }

    public function test_a_store_with_no_warehouses_is_an_empty_list_and_not_a_refusal(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), WarehouseController::PERMISSION);
        Cache::forget('admin_details');

        $response = $this->bearer(User::find($merchant->id))
            ->getJson(self::LIST_URI . '?store_id=' . $store->id);

        /* INSTALLED AND CONFIGURED NONE IS NOT THE SAME FACT AS NOT INSTALLED, and this is the half
           that must be a SUCCESS: nothing failed, the merchant simply has no warehouses. The app
           prints the web screen's own sentence for it. */
        $this->assertSame(1, $response->json('status'));
        $this->assertSame([], $response->json('data.warehouses'));
        $this->assertTrue($response->json('data.installed'));
        $this->assertNull($response->json('data.default_warehouse_id'));
    }

    /**
     * THE TWO SCREENS AND THE CONSTANT CARRY ONE SENTENCE.
     *
     * The not-installed sentence has no site in the web CONTROLLER — each screen prints it from its
     * own Blade, where the dimension's absence is a rendering decision rather than a refusal. The API
     * door has no Blade, so the sentence lives on the controller as a constant, and this is what
     * stops the three from drifting into three descriptions of one state.
     */
    public function test_the_not_installed_sentence_is_the_same_on_all_three_surfaces(): void
    {
        foreach ([
            'resources/views/warehouses/index.blade.php',
            'resources/views/warehouses/stock.blade.php',
        ] as $relative) {
            $source = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $relative);

            $this->assertStringContainsString(
                WarehouseController::REFUSED_NOT_INSTALLED,
                $source,
                $relative . ' no longer carries the sentence `WarehouseApiController` refuses with, '
                . 'so the browser and the phone now describe one installation two ways.'
            );
        }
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
