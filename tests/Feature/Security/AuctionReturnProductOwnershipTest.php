<?php

namespace Tests\Feature\Security;

use App\Models\AddOnManager;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * S39-3 / P1-INV-16 (#61) — `App\Http\Middleware\AuctionReturnProductOwnershipGuard`.
 * =================================================================================================
 *
 * The guard answers one question `ModuleOrderMutationGuard` says in its own docblock it cannot:
 * whose is the PRODUCT the return restocks. `AuctionProductOrder::product_return()` resolves that row
 * from `$request->product_id` — `Product::find($product_id)` and
 * `ProductVariant::where('product_id', $product_id)->where('id', $variant_id)` — and `Product` is
 * absent from `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` short-circuits
 * and neither lookup carries a predicate for any principal.
 *
 * ------------------------------------------------------------------------------------------------
 * HOW A REFUSAL IS TOLD FROM A FAULT HERE, BECAUSE THE ROUTE PRODUCES BOTH.
 *
 * Two guards answer 403 on this uri and the vendored handler answers 500 for its own reasons
 * (`AuctionReturnRestockLatencyTest` measures all three of them). A status assertion alone therefore
 * cannot say which control answered, which is CLAUDE.md's "same status, opposite facts". Three
 * discriminators are used instead and each case says which it rests on:
 *
 *   1. THE BODY. This guard answers `This product is not from this store.`;
 *      `ModuleOrderMutationGuard` answers `Forbidden.`. Different strings, so a test cannot report
 *      the order limb's refusal as this one's.
 *   2. THE LOGGED REASON. This guard logs one line per refusal naming WHICH question failed, and the
 *      hostile cases read it. "Refused" without its reason is also what a crash or an earlier rule
 *      produces, which is a measured way a test passes for the wrong reason.
 *   3. `withoutExceptionHandling()` FOR THE POSITIVE CONTROL. With it on, a guard refusal is still a
 *      403 RESPONSE while the handler's fault is a THROWN `ErrorException` — two different types, so
 *      "the request reached the vendored handler" is proved by a signature nothing else emits. That
 *      is the positive control the skill demands: a plan gate cannot admit one request and refuse
 *      another, so only an ownership rule can produce the pair this file asserts.
 *
 * ------------------------------------------------------------------------------------------------
 * THE PREMISE TEST IS NOT A FORMALITY. No WorkDo module loads in any test run unless the test
 * inserts an `add_on_managers` row, so the rest of the suite is structurally blind to this route: it
 * is not in its route table at all. The module is enabled through the PRODUCTION loader, and its
 * migrations are invoked directly because `SecurityTestCase::satisfyUpdaterGate()` makes the migrator
 * a no-op that exits 0.
 *
 * ------------------------------------------------------------------------------------------------
 * REMOVAL CHECKS, measured by deleting each control alone, re-running this file and
 * `ModuleOrderMutationGuardTest`, then restoring the file byte-for-byte:
 *
 *   R1  the bootstrap/app.php registration ................. 5 fail
 *   R2  the store comparison (`storeMatches` limb) ......... 4 fail
 *   R3  the strict id parse (`usableId` limb) .............. 1 fail
 *   R4  the non-scalar refusal ............................. 1 fail
 *   R5  the inertness early return ......................... 1 fail
 *   R6  the `no row` pass-through .......................... 1 fail
 *   R7  the operator pass-through .......................... 1 fail
 *
 * The anonymous limb is NOT isolated by anything here and says so rather than being counted:
 * `ModuleOrderMutationGuard` is registered BEFORE this guard and refuses an anonymous caller on this
 * uri, so no request can reach this guard's null check. It is kept because that ordering is a
 * property of `bootstrap/app.php`, not of the guard — and the ordering itself IS asserted below.
 */
class AuctionReturnProductOwnershipTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = 'auction-order-return';

    private const GUARD = \App\Http\Middleware\AuctionReturnProductOwnershipGuard::class;

    private const ROW_GUARD = \App\Http\Middleware\ModuleOrderMutationGuard::class;

    /** The message only THIS guard answers with. */
    private const REFUSAL = 'This product is not from this store.';

    /** Exactly what production does: the row, then the provider's own loader. */
    private function enableModule(): void
    {
        AddOnManager::create([
            'module' => 'AuctionProduct',
            'name' => 'Auction Product',
            'monthly_price' => 0,
            'yearly_price' => 0,
            'is_enable' => 1,
            'package_name' => 'auction-product',
        ]);

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->setAccessible(true);
        $loadAddons->invoke($provider, ['AuctionProduct']);
    }

    private function migrateModuleTables(): void
    {
        $files = glob(base_path('packages/workdo/AuctionProduct/src/database/migrations/*.php')) ?: [];

        $this->assertNotEmpty($files, 'The AuctionProduct migration directory is empty.');

        foreach ($files as $file) {
            $migration = require $file;
            $migration->up();
        }

        $this->assertTrue(Schema::hasTable('auction_product_orders'),
            'Without this table every auction request answers from the ROW guard\'s fail-closed limb '
            . 'and nothing here measures the product limb.');
    }

    /**
     * A merchant whose own order the ROW guard admits, so only the product limb can refuse.
     *
     * The permission is granted DELIBERATELY: with it missing, `ModuleOrderMutationGuard` refuses
     * first and every hostile case below would be green with this guard deleted.
     *
     * @return array{0: User, 1: Store}
     */
    private function entitledMerchant(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Auction Product Order');

        return [$merchant->fresh(), $store];
    }

    /** RAW INSERT: `products.created_by` is NOT NULL and absent from `Product::$fillable`. */
    private function makeProduct(Store $store, int $stock, string $name): Product
    {
        $id = (int) DB::table('products')->insertGetId([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $this->uniqueFixtureRef(),
            'price' => 100,
            'sale_price' => 0,
            'status' => 1,
            'product_stock' => $stock,
            'track_stock' => 1,
            'stock_order_status' => 'not_allow',
            'low_stock_threshold' => 0,
            'variant_product' => 0,
            'product_type' => 'auction',
            'store_id' => $store->id,
            'created_by' => (int) $store->created_by,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Product::find($id);
    }

    private function makeVariant(Store $store, Product $product, int $stock): int
    {
        return (int) DB::table('product_variants')->insertGetId([
            'product_id' => $product->id,
            'variant' => 'S-Red',
            'sku' => 'SKU-' . $this->uniqueFixtureRef(),
            'price' => 10,
            'stock' => $stock,
            'variation_price' => 10,
            'low_stock_threshold' => 0,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * A delivered auction order of `$store` whose stored line names `$lineProduct`/`$lineVariant`.
     *
     * The LIST shape is used on purpose for the hostile cases: it is what a loop-shape fix produces,
     * and `AuctionReturnRestockLatencyTest` measures that it arms the cross-tenant variant restock.
     * Guarding the shape that is dead today and not the shape the fix produces would be a control
     * that proves nothing.
     */
    private function deliveredAuctionOrder(Store $store, int $lineProduct, int $lineVariant): int
    {
        return (int) DB::table('auction_product_orders')->insertGetId([
            'store_id' => $store->id,
            'product_id' => $lineProduct,
            'product_json' => (string) json_encode([[
                'product_id' => $lineProduct,
                'variant_id' => $lineVariant,
                'qty' => 5,
                'final_price' => 10,
                'return' => '',
            ]]),
            'delivered_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** ALWAYS raw: `Product` is `Cachable` and an Eloquent read can serve a mutated instance. */
    private function stockOf(int $productId): int
    {
        return (int) DB::table('products')->where('id', $productId)->value('product_stock');
    }

    private function variantStockOf(int $variantId): int
    {
        return (int) DB::table('product_variants')->where('id', $variantId)->value('stock');
    }

    /** @return array<string,mixed> */
    private function orderRow(int $id): array
    {
        $row = DB::table('auction_product_orders')->where('id', $id)->first();
        $this->assertNotNull($row, "The auction order row {$id} vanished.");

        return (array) $row;
    }

    private function assertRefusedByThisGuard(\Illuminate\Testing\TestResponse $response, string $reason): void
    {
        $body = (string) $response->getContent();

        $this->assertSame(403, $response->status(), 'Body: ' . substr($body, 0, 300));
        $this->assertStringContainsString(__(self::REFUSAL), $body,
            'The 403 did not come from AuctionReturnProductOwnershipGuard. ModuleOrderMutationGuard '
            . 'answers `Forbidden.` on this same uri, so a 403 alone does not say which refused. '
            . 'Body: ' . substr($body, 0, 300));

        Log::shouldHaveReceived('warning')
            ->withArgs(function (string $message, array $context = []) use ($reason): bool {
                return $message === 'auction return product ownership refused'
                    && ($context['reason'] ?? null) === $reason
                    && ($context['uri'] ?? null) === self::URI;
            })
            ->once();
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    /**
     * THE SUITE'S BLINDNESS, MEASURED. With no module row the uri is in no route table, so nothing
     * the rest of the suite does could have exercised it.
     */
    public function test_without_the_module_the_route_does_not_exist(): void
    {
        $posts = Route::getRoutes()->getRoutesByMethod()['POST'] ?? [];

        $this->assertArrayNotHasKey(self::URI, $posts,
            'POST ' . self::URI . ' is registered with no module enabled. That changes the premise '
            . 'of this whole file.');
    }

    /**
     * THE ROUTE EXISTS, CARRIES BOTH GUARDS, AND THE ROW GUARD RUNS FIRST.
     *
     * The ORDER is load-bearing and is asserted rather than assumed: this guard's refusal reasons are
     * only reachable by a caller already authorised for the order, which is what lets every hostile
     * case below attribute its 403 correctly, and what makes the anonymous limb honestly
     * uncoverable rather than quietly counted.
     */
    public function test_the_route_carries_both_guards_with_the_row_guard_first(): void
    {
        $this->enableModule();

        $posts = Route::getRoutes()->getRoutesByMethod()['POST'] ?? [];
        $this->assertArrayHasKey(self::URI, $posts, 'POST ' . self::URI . ' did not register.');

        $middleware = app('router')->gatherRouteMiddleware($posts[self::URI]);

        $this->assertContains(self::GUARD, $middleware,
            self::URI . ' does not carry AuctionReturnProductOwnershipGuard. Stack: ['
            . implode(', ', $middleware) . ']');
        $this->assertContains(self::ROW_GUARD, $middleware,
            self::URI . ' no longer carries ModuleOrderMutationGuard, so the order and permission '
            . 'questions are not being asked at all. Stack: [' . implode(', ', $middleware) . ']');

        $this->assertLessThan(
            array_search(self::GUARD, $middleware, true),
            array_search(self::ROW_GUARD, $middleware, true),
            'ModuleOrderMutationGuard no longer runs BEFORE AuctionReturnProductOwnershipGuard. '
            . 'With the order reversed, this guard answers first and its refusal becomes reachable '
            . 'by an unauthorised caller -- which makes every refusal-reason assertion in this file '
            . 'ambiguous. Stack: [' . implode(', ', $middleware) . ']'
        );
    }

    /**
     * THE GUARD'S TARGET IS A REAL REGISTERED ROUTE, so an upstream rename cannot leave it silently
     * inert -- the vacuity `ModuleResourceOwnershipGuard` exists with its own version of.
     */
    public function test_the_target_is_a_real_registered_route(): void
    {
        $this->enableModule();

        $uri = (new \ReflectionClass(self::GUARD))->getConstant('TARGET_URI');

        $this->assertSame(self::URI, $uri, 'The guard no longer targets the uri this file drives.');

        $this->assertArrayHasKey($uri, Route::getRoutes()->getRoutesByMethod()['POST'] ?? [],
            "The guard targets `{$uri}`, which is registered by nothing. Either the module renamed "
            . 'it -- in which case the guard is now inert on a live route -- or the entry should go.');

        /*
         * AND THE OTHER DIRECTION, WHICH THE ASSERTION ABOVE DOES NOT COVER: NOT ONE URI MORE.
         * Raised by an independent review on 2026-12-16. A uri the guard names catches an upstream
         * RENAME; it does not catch an upstream ADDITION of a second uri onto the same action, and
         * the handler is what has to be governed, not the path. `ModuleOrderMutationGuard`'s own
         * `TARGETS` docblock cites exactly that against itself for `OrderDocumentAccessGuard`'s
         * `order/{order}` entry, so this is a recorded class and not a hypothetical. Keyed on
         * `getActionName()`, which is the repository's convention for the same reason
         * (`RequiresTwoPersonApproval`). Today the set is exactly one; this says so.
         */
        $action = \Workdo\AuctionProduct\app\Http\Controllers\AuctionOrdersController::class
            . '@order_return';

        $reaching = [];
        foreach (Route::getRoutes() as $route) {
            if ($route->getActionName() === $action) {
                $reaching[] = $route->uri();
            }
        }

        $reaching = array_values(array_unique($reaching));
        sort($reaching);

        $this->assertSame([$uri], $reaching,
            'The set of uris reaching ' . $action . ' is no longer exactly [' . $uri . ']. If the '
            . 'module added a second path onto the same action, the guard is keyed on the uri and '
            . 'does not cover it -- govern the action, or add the uri to TARGET_URI deliberately. '
            . 'Found: ' . json_encode($reaching));
    }

    // =============================================================================================
    //  THE POSITIVE CONTROL -- the pair only an ownership rule can produce
    // =============================================================================================

    /**
     * THE SAME MERCHANT, ROUTE AND VERB REACH THE VENDORED HANDLER FOR THEIR OWN PRODUCT.
     *
     * This is the discriminator the whole file rests on. A plan gate or a permission limb refuses per
     * principal and per route and cannot admit this request while refusing the next one; only an
     * ownership rule can. With `withoutExceptionHandling()` the two outcomes have different TYPES --
     * a refusal is a 403 response, reaching the handler is a thrown `ErrorException` -- so this
     * asserts arrival by a signature nothing else on the route emits.
     *
     * WHICH FAULT, AND WHY THAT ONE IS THE RIGHT SIGNATURE. The stored line is own-store and
     * `variant_id = 0`, so the non-variant branch runs and does NOT fault -- `$product['qty']` on the
     * shadowed `Product` model is a plain null attribute read, which is S39-3 defect 3 being a silent
     * no-op rather than a crash. The request then reaches `product_return()`'s money tail and dies on
     * `auction_product_orders.return_price`, a column the module's migration does not declare
     * (`AuctionReturnRestockLatencyTest` asserts that separately). The failing UPDATE names
     * `tax_price`, `return_price` and `final_price` on that table, which is a statement no other code
     * path in the application emits -- so it proves arrival at the last statement of the vendored
     * method, not merely arrival somewhere.
     */
    public function test_a_merchants_own_product_reaches_the_vendored_handler(): void
    {
        $this->enableModule();
        $this->migrateModuleTables();

        [$merchant, $store] = $this->entitledMerchant();
        $own = $this->makeProduct($store, 7, 'Own Chair');
        $orderId = $this->deliveredAuctionOrder($store, $own->id, 0);

        $this->withoutExceptionHandling();

        $thrown = null;

        try {
            $this->actingAs($merchant)->postJson('/' . self::URI, [
                'order_id' => $orderId,
                'product_id' => $own->id,
                'variant_id' => 0,
            ]);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown,
            'The request did not reach AuctionProductOrder::product_return(). Either a guard refused '
            . 'a merchant acting on their OWN order and OWN product -- which is a false denial and '
            . 'the thing this control exists to catch -- or the vendored handler has been fixed, in '
            . 'which case re-read AuctionReturnRestockLatencyTest before trusting anything here.');

        $this->assertStringContainsString('return_price', $thrown->getMessage(),
            'The request reached something, but not AuctionProductOrder::product_return()\'s money '
            . 'tail. That tail\'s UPDATE of `auction_product_orders` naming return_price is the '
            . 'signature this control is keyed on, because nothing else in the application emits it. '
            . 'Fault was ' . get_class($thrown) . ': ' . $thrown->getMessage());
        $this->assertStringContainsString('auction_product_orders', $thrown->getMessage(),
            'The fault names return_price but not the auction order table, so it is not the tail '
            . 'this control identifies arrival by. Fault was ' . get_class($thrown) . ': '
            . $thrown->getMessage());
    }

    // =============================================================================================
    //  THE HOSTILE CASES
    // =============================================================================================

    /**
     * A MERCHANT CANNOT RESTOCK ANOTHER STORE'S PRODUCT THROUGH THEIR OWN AUCTION ORDER.
     *
     * The headline. The order is the caller's, the permission is held, and the stored line names the
     * victim's product -- i.e. every limb of `ModuleOrderMutationGuard` passes and the loop-shape fix
     * has notionally landed. Only the product limb refuses this.
     */
    public function test_a_merchant_cannot_restock_another_stores_product(): void
    {
        $this->enableModule();
        $this->migrateModuleTables();

        [$merchant, $storeA] = $this->entitledMerchant();
        [, $storeB] = $this->makeTenant();

        $victim = $this->makeProduct($storeB, 3, 'Victim Chair');
        $orderId = $this->deliveredAuctionOrder($storeA, $victim->id, 0);
        $before = $this->orderRow($orderId);

        Log::spy();

        $response = $this->actingAs($merchant)->postJson('/' . self::URI, [
            'order_id' => $orderId,
            'product_id' => $victim->id,
            'variant_id' => 0,
        ]);

        $this->assertRefusedByThisGuard($response, 'product outside store');

        $this->assertSame(3, $this->stockOf($victim->id),
            'Another store\'s product_stock moved.');
        $this->assertSame($before, $this->orderRow($orderId),
            'The order row changed, so the request reached the handler and left a half-written '
            . 'state -- the line flag lands on its own save() before the money tail throws.');
    }

    /**
     * NOR THROUGH THE VARIANT PATH, WHICH IS THE ONE THAT DOES A REAL STOCK WRITE.
     *
     * `AuctionReturnRestockLatencyTest::test_a_loop_shape_fix_alone_arms_the_cross_tenant_variant_restock`
     * drives this exact request directly against the model and measures the victim's variant stock
     * going 4 -> 9 and committing. This is that request at the door.
     */
    public function test_a_merchant_cannot_restock_another_stores_variant(): void
    {
        $this->enableModule();
        $this->migrateModuleTables();

        [$merchant, $storeA] = $this->entitledMerchant();
        [, $storeB] = $this->makeTenant();

        $victim = $this->makeProduct($storeB, 3, 'Victim Chair');
        $victimVariant = $this->makeVariant($storeB, $victim, 4);
        $orderId = $this->deliveredAuctionOrder($storeA, $victim->id, $victimVariant);

        Log::spy();

        $response = $this->actingAs($merchant)->postJson('/' . self::URI, [
            'order_id' => $orderId,
            'product_id' => $victim->id,
            'variant_id' => $victimVariant,
        ]);

        $this->assertRefusedByThisGuard($response, 'product outside store');

        $this->assertSame(4, $this->variantStockOf($victimVariant),
            'Another store\'s product_variants.stock moved. That is S39-3 defect 1 as a live '
            . 'cross-tenant write on the path that performs a real stock update.');
        $this->assertSame(3, $this->stockOf($victim->id));
    }

    /**
     * A PRESENT-BUT-UNUSABLE PRODUCT ID IS REFUSED, NOT PASSED THROUGH.
     *
     * S39-5's corrected rule, which this route's sibling guard shipped WITHOUT: `'5abc'` fails
     * `filter_var(FILTER_VALIDATE_INT)` while MySQL coerces it to row 5 in a `WHERE id = ?`
     * comparison. Falling through would leave the engine to decide which row the handler reaches, and
     * the guard would have authorised nothing.
     *
     * **SQLITE CANNOT SHOW THE ATTACK**, only the refusal: under INTEGER affinity `'5abc'` matches no
     * row, so the hostile request no-ops here with or without the control. The proof that it does not
     * no-op on a real engine is
     * `tests/Support/Security/bin/verify-module-order-mutation-id-coercion-on-mysql.php`
     * (MySQL 8.0.46: `'5abc'` and `'5 OR 1=1'` both resolve to row 5). What this case asserts is that
     * the guard answers before the question can be put to the engine at all.
     */
    public function test_a_present_but_unusable_product_id_is_refused(): void
    {
        $this->enableModule();
        $this->migrateModuleTables();

        [$merchant, $storeA] = $this->entitledMerchant();
        [, $storeB] = $this->makeTenant();

        $victim = $this->makeProduct($storeB, 3, 'Victim Chair');
        $orderId = $this->deliveredAuctionOrder($storeA, $victim->id, 0);

        Log::spy();

        $response = $this->actingAs($merchant)->postJson('/' . self::URI, [
            'order_id' => $orderId,
            'product_id' => $victim->id . 'abc',
            'variant_id' => 0,
        ]);

        $this->assertRefusedByThisGuard($response, 'unusable product');
        $this->assertSame(3, $this->stockOf($victim->id));
    }

    /**
     * A NON-SCALAR PRODUCT ID IS REFUSED. `Product::find([...])` is `findMany()`, which answers a
     * COLLECTION whose rows may span tenants; `ProductVariant::where('product_id', [...])` is a SQL
     * error. Neither is a product the caller owns.
     */
    public function test_an_array_product_id_is_refused(): void
    {
        $this->enableModule();
        $this->migrateModuleTables();

        [$merchant, $storeA] = $this->entitledMerchant();
        [, $storeB] = $this->makeTenant();

        $victim = $this->makeProduct($storeB, 3, 'Victim Chair');
        $orderId = $this->deliveredAuctionOrder($storeA, $victim->id, 0);

        Log::spy();

        $response = $this->actingAs($merchant)->postJson('/' . self::URI, [
            'order_id' => $orderId,
            'product_id' => [$victim->id],
            'variant_id' => 0,
        ]);

        $this->assertRefusedByThisGuard($response, 'unusable product');
        $this->assertSame(3, $this->stockOf($victim->id));
    }

    // =============================================================================================
    //  WHAT THE GUARD DELIBERATELY DOES NOT REFUSE
    // =============================================================================================

    /**
     * THE CALLER'S OWN PRODUCT WITH ANOTHER STORE'S VARIANT ID IS ADMITTED, AND NOTHING MOVES.
     *
     * This is why the guard has NO `product_variants` limb, and it is a measurement rather than an
     * omission: the vendored lookup keys on BOTH ids, so
     * `where('product_id', own)->where('id', foreign_variant)` matches no row. A variant limb could
     * never disagree with the product limb above it, and a check that cannot fail a test is a trap
     * rather than depth.
     *
     * Driven over HTTP to prove the GUARD admits it, and the stock assertions prove the HANDLER moves
     * nothing -- the two halves of the claim, measured separately.
     */
    public function test_the_callers_own_product_with_a_foreign_variant_is_admitted_and_moves_nothing(): void
    {
        $this->enableModule();
        $this->migrateModuleTables();

        [$merchant, $storeA] = $this->entitledMerchant();
        [, $storeB] = $this->makeTenant();

        $own = $this->makeProduct($storeA, 7, 'Own Chair');
        $victim = $this->makeProduct($storeB, 3, 'Victim Chair');
        $victimVariant = $this->makeVariant($storeB, $victim, 4);

        $orderId = $this->deliveredAuctionOrder($storeA, $own->id, $victimVariant);

        $response = $this->actingAs($merchant)->postJson('/' . self::URI, [
            'order_id' => $orderId,
            'product_id' => $own->id,
            'variant_id' => $victimVariant,
        ]);

        $this->assertNotSame(403, $response->status(),
            'The guard refused the caller\'s OWN product. If a product_variants limb was added, '
            . 'read this test\'s docblock: it refuses a request the handler cannot act on anyway, '
            . 'and the first false denial it produces will be a real merchant returning a real line. '
            . 'Body: ' . substr((string) $response->getContent(), 0, 300));

        $this->assertSame(4, $this->variantStockOf($victimVariant),
            'Another store\'s variant stock moved through the caller\'s own product id. The vendored '
            . 'lookup no longer keys the variant on product_id, so the guard\'s product limb no '
            . 'longer covers the variant path and a product_variants limb IS now needed.');
        $this->assertSame(3, $this->stockOf($victim->id));
        $this->assertSame(7, $this->stockOf($own->id));
    }

    /**
     * A PRODUCT ID WITH NO ROW IS ADMITTED. DELIBERATE, AND THE TRADE-OFF IS IN THE GUARD'S DOCBLOCK.
     *
     * The shared predicate's second limb would refuse this ("every requested value must be accounted
     * for by a row the caller owns"), and that limb is NOT used here: `products` has no `SoftDeletes`,
     * so a line whose product row was later deleted is a real state, and refusing it would block a
     * genuine return. The handler's own `if (! empty($product))` skips the restock, so there is
     * nothing to own and nothing to protect.
     *
     * Asserted so the choice cannot change silently in either direction.
     */
    public function test_a_product_id_with_no_row_is_admitted(): void
    {
        $this->enableModule();
        $this->migrateModuleTables();

        [$merchant, $storeA] = $this->entitledMerchant();
        $own = $this->makeProduct($storeA, 7, 'Own Chair');

        $missing = ((int) DB::table('products')->max('id')) + 500;
        $this->assertNull(DB::table('products')->where('id', $missing)->first(),
            'Premise: this id names no products row.');

        $orderId = $this->deliveredAuctionOrder($storeA, $missing, 0);

        $response = $this->actingAs($merchant)->postJson('/' . self::URI, [
            'order_id' => $orderId,
            'product_id' => $missing,
            'variant_id' => 0,
        ]);

        $this->assertNotSame(403, $response->status(),
            'The guard now refuses a product id with no row. That is the stricter value limb '
            . 'arriving: it only ever denies more, but what it denies here is a genuine return of a '
            . 'line whose product has been deleted. If that is wanted, say so in the guard docblock '
            . 'and change this test deliberately. Body: '
            . substr((string) $response->getContent(), 0, 300));

        $this->assertSame(7, $this->stockOf($own->id));
    }

    /**
     * AN ABSENT PRODUCT ID IS ADMITTED: the handler writes nothing from it, so there is nothing to
     * authorise, and a guard that answered here would replace the handler's own answer with a
     * permission error. That is the live, shipped-UI defect
     * `LotterySettingProductOwnershipGuard`'s docblock records.
     */
    public function test_an_absent_product_id_is_admitted(): void
    {
        $this->enableModule();
        $this->migrateModuleTables();

        [$merchant, $storeA] = $this->entitledMerchant();
        $own = $this->makeProduct($storeA, 7, 'Own Chair');
        $orderId = $this->deliveredAuctionOrder($storeA, $own->id, 0);

        $response = $this->actingAs($merchant)->postJson('/' . self::URI, [
            'order_id' => $orderId,
            'variant_id' => 0,
        ]);

        $this->assertNotSame(403, $response->status(),
            'The guard refused a request that names no product at all. Body: '
            . substr((string) $response->getContent(), 0, 300));

        /*
         * AND A SECOND DISCRIMINATOR, ADDED 2026-12-16 ON AN INDEPENDENT REVIEW'S FINDING. The
         * assertion above was this case's ONLY one, and `assertNotSame(403, ...)` is satisfied by a
         * 404 on an unregistered route, a 302 from any earlier gate, or any other failure anywhere
         * -- so it could pass while proving nothing about THIS guard. It was a weak assertion, not a
         * false one, because the premise cases pin the route and the middleware order; this makes it
         * stand on its own. The route is reached and no stock moves: the handler writes nothing from
         * a key that is not there, which is the whole reason the guard says nothing.
         */
        $this->assertNotSame(404, $response->status(),
            'The route answered 404, so this case proved nothing about the guard -- it never ran. '
            . 'Body: ' . substr((string) $response->getContent(), 0, 300));
        $this->assertNotSame(302, $response->status(),
            'The request was redirected, so an earlier gate answered and the guard never ran. A '
            . '302 from a gate and a 302 from a missing row are the same status and opposite '
            . 'facts. Body: ' . substr((string) $response->getContent(), 0, 300));

        $this->assertSame(7, $this->stockOf($own->id),
            'The caller\'s own stock moved on a request that named no product. Nothing in the '
            . 'handler reads a key that is absent, so a movement here means the loop found an id '
            . 'somewhere else -- which is the premise the guard\'s "nothing named" branch rests on.');
    }

    /**
     * THE PLATFORM OPERATOR IS WAVED THROUGH, matching `ModuleOrderMutationGuard` on this same uri.
     *
     * Two guards on one route disagreeing about one principal is drift; and the handler itself checks
     * nothing, so refusing here would be a departure rather than a tightening. The operator already
     * reaches every store's auction order through the row guard, so this limb adds nothing for them
     * and takes nothing away.
     *
     * `makePlatformAdmin()` ALONE, without `grantOperatorGlobalRole()`: this guard's operator limb is
     * a string comparison on `users.type`, so the role is irrelevant, and granting it would also grant
     * about a hundred names to the global `admin` role and change what the merchant cases mean.
     */
    public function test_the_platform_operator_is_not_refused_by_the_product_limb(): void
    {
        $this->enableModule();
        $this->migrateModuleTables();

        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $operator = $this->makePlatformAdmin();
        Cache::forget('admin_details');

        $victim = $this->makeProduct($storeB, 3, 'Victim Chair');
        $orderId = $this->deliveredAuctionOrder($storeA, $victim->id, 0);

        $response = $this->actingAs($operator)->postJson('/' . self::URI, [
            'order_id' => $orderId,
            'product_id' => $victim->id,
            'variant_id' => 0,
        ]);

        $this->assertNotSame(403, $response->status(),
            'The platform operator is refused on a route ModuleOrderMutationGuard admits them to. '
            . 'Two guards on one uri now disagree about one principal. Body: '
            . substr((string) $response->getContent(), 0, 300));
    }

    /**
     * THE GUARD IS INERT ON EVERY OTHER ROUTE, including the sibling auction mutations that take the
     * same request keys.
     *
     * `auction-order-assign` carries `order_id` and this guard's own target key would be read off it
     * too if the uri check were dropped -- and that handler restocks nothing, so refusing it would be
     * a false denial on a working path. Keyed on this guard's own refusal body, so the ROW guard's
     * answer cannot be mistaken for inertness.
     */
    public function test_the_guard_is_inert_on_a_sibling_auction_route(): void
    {
        $this->enableModule();
        $this->migrateModuleTables();

        [$merchant, $storeA] = $this->entitledMerchant();
        [, $storeB] = $this->makeTenant();

        $victim = $this->makeProduct($storeB, 3, 'Victim Chair');
        $orderId = $this->deliveredAuctionOrder($storeA, $victim->id, 0);

        $response = $this->actingAs($merchant)->postJson('/auction-order-assign', [
            'order_id' => $orderId,
            'product_id' => $victim->id,
            'delivery_boy' => 4242,
        ]);

        $this->assertStringNotContainsString(__(self::REFUSAL), (string) $response->getContent(),
            'AuctionReturnProductOwnershipGuard answered on auction-order-assign. It is scoped to '
            . 'one uri because that is the only handler whose restock reads product_id; answering '
            . 'elsewhere is a false denial on a path it was never measured against.');
    }

    /**
     * THE PERMISSION LIMB IS NOT DUPLICATED, AND THE ROW GUARD STILL CARRIES IT.
     *
     * A second copy could never disagree with the first, which is a trap rather than depth -- but
     * that argument only holds while the first copy exists. Asserted on the row guard's own TARGETS
     * entry, so a change there is visible from here.
     */
    public function test_the_row_guard_still_enforces_the_auction_order_permission(): void
    {
        $targets = (new \ReflectionClass(self::ROW_GUARD))->getConstant('TARGETS');

        $this->assertArrayHasKey(self::URI, $targets,
            'ModuleOrderMutationGuard no longer targets ' . self::URI . ', so neither the order\'s '
            . 'ownership nor the permission is being asked about and this guard is the only control '
            . 'on the route. Re-read both docblocks.');

        $this->assertSame('Manage Auction Product Order', $targets[self::URI]['permission'] ?? null,
            'The permission the row guard requires on this uri changed. AuctionReturnProductOwnership'
            . 'Guard deliberately carries no permission limb of its own on the grounds that this one '
            . 'exists.');

        $this->assertSame('auction_product_orders', $targets[self::URI]['table'] ?? null);

        // And the permission row is a real one the module seeds, so the limb is enforceable rather
        // than silently skipped -- the existence-conditional rule in ComparesRowOwnership.
        $seeder = (string) file_get_contents(base_path(
            'packages/workdo/AuctionProduct/src/database/seeders/PermissionTableSeeder.php'
        ));
        $this->assertStringContainsString('Manage Auction Product Order', $seeder,
            'The module no longer seeds `Manage Auction Product Order`, so the row guard\'s '
            . 'permission limb degrades to ownership only. That is not a hole -- see S39-4 -- but it '
            . 'changes what the hostile cases here are isolating.');
    }

    /** The guard is registered on the `web` group, which is the only vehicle that survives the module load order. */
    public function test_the_guard_is_registered_on_the_web_group(): void
    {
        $this->assertStringContainsString(
            "appendToGroup('web', \\App\\Http\\Middleware\\AuctionReturnProductOwnershipGuard::class)",
            (string) file_get_contents(base_path('bootstrap/app.php')),
            'The guard is not appended to the `web` group. A route re-declaration in routes/web.php '
            . 'would NOT work: module route files are required from app->booted(), after '
            . 'routes/web.php, and RouteCollection keys on method+domain+uri -- so the module\'s '
            . 'declaration wins the slot and the middleware silently disappears.'
        );
    }

    /** It uses the SHARED ownership predicate rather than its own copy of it. */
    public function test_the_guard_uses_the_shared_ownership_predicate(): void
    {
        $source = (string) file_get_contents(base_path('app/Http/Middleware/AuctionReturnProductOwnershipGuard.php'));

        $this->assertStringContainsString('use ComparesRowOwnership;', $source,
            'The guard no longer uses the shared ownership trait, so it now carries its own copy of '
            . 'the predicate and the two can drift. Both of this family\'s earlier copies shipped '
            . 'with a defect found by review rather than by test.');

        $this->assertStringNotContainsString('DB::table(', $source,
            'The guard took a raw read of its own. The one place that read belongs is the trait, '
            . 'which tests/Feature/Tenancy/OwnedPathRawQueryInventoryTest already ratchets; a second '
            . 'site is a new unratcheted raw query in a tenancy-critical file.');
    }
}
