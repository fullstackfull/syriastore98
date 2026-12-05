<?php

namespace Tests\Feature\Security;

use App\Models\AddOnManager;
use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\StripsSourceComments;

/**
 * P1-INV-06 / #32 -- the two vendored "frequently bought together" cart writers.
 *
 * THE DEFECT, REPRODUCED BY EXECUTION with only the `bootstrap/app.php` registration line removed
 * (the removal checks at the bottom of this file re-run each of these):
 *
 *   POST /{A-slug}/boost-sales-cart         product_ids[]=<B's product> enable_product[]=<same>
 *   POST /{A-slug}/frequently_product_cart  product_ids[]=<B's product> enable_product[]=<same>
 *     -> 200 {"status":1,"message":"successfull","data":{"message":"Products added successfully."}}
 *        carts  store_id = 2 (A)   product_id = 1 (B's)   price = 999 (B's catalogue price)
 *        -- the same result from BOTH routes, which is why one guard covers both.
 *
 *   POST /{A-slug}/<either>  product_ids[]=999999 enable_product[]=999999   -> 500, no row
 *   POST /{A-slug}/<either>  enable_product[]=<own product>, no product_ids -> 500, no row
 *
 * THE TWO 500s ARE WHY THE LIVENESS CONTROL BELOW IS NOT OPTIONAL. A test asserting only "no cart
 * row was written" would pass against the UNFIXED handler on both of those shapes. The assertions
 * here are on the REFUSAL -- a 403 the guard alone produces -- not on the absence of a row.
 *
 * `Product` carries no `StoreScope` AND is absent from `config/tenancy.php`'s `scoped_models`, so
 * `Product::find()` adds no predicate for any principal. Both routes sit in a `['web']`-only group
 * -- no `Authenticate`, no `EnsureCustomerAuthenticated`, no `PlanModuleCheck` -- so the whole
 * thing is anonymous. The fix is `App\Http\Middleware\ModuleCartWriteGuard`, appended to the `web`
 * group and keyed on the lowercased controller action.
 *
 * WHAT THIS SUITE PINS THAT IS NOT THE HEADLINE:
 *
 *   THE ROUTES DO NOT EXIST UNTIL THE MODULES ARE ENABLED. No WorkDo module loads in any test run
 *   unless an `add_on_managers` row exists, so a suite that merely posted to the uri would 404 and
 *   every "no cart row was written" assertion would pass vacuously. `test_the_premise_*` asserts
 *   the absence first and the suite enables the modules through the production loader.
 *
 *   THE GUARD'S KEYS ARE LIVE. `test_the_premise_the_two_routes_resolve_to_the_guarded_actions`
 *   reads the resolved route table and asserts the lowercased action names are exactly the two
 *   `TARGETS` keys. Without it an upstream rename -- or this project's own typo -- makes the guard
 *   inert and every negative test below passes for the wrong reason.
 *
 *   A 403 IS NOT A LIVENESS CHECK ON ITS OWN. The positive tests assert that a legitimate request
 *   still writes its row, because a guard that refused everything would satisfy every negative
 *   assertion here. That is the first of the four vacuous-pass traps the project skill names, and
 *   it bit for real on this endpoint: with `product_ids` absent the UNGUARDED handler 500s
 *   (`in_array($x, null)` is a TypeError on PHP 8), so "no row was written" held either way.
 *
 *   ROWS ARE READ THROUGH `DB::table()`. `Product` is `Cachable`; an Eloquent read can serve a
 *   mutated in-memory instance, which produced a false reproduction once already in this project.
 */
class ModuleCartWriteGuardTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** The two lowercased action names the guard keys on. */
    private const ACTIONS = [
        'boost-sales-cart' => 'workdo\boostsales\app\http\controllers\boostsalescontroller@product_cartlist',
        'frequently_product_cart' => 'workdo\frequentlyproduct\app\http\controllers\frequentlyproductcontroller@product_cartlist',
    ];

    private function enableModules(): void
    {
        foreach ([['BoostSales', 'Boost Sales', 'boost-sales'], ['FrequentlyProduct', 'Frequently Product', 'frequently-product']] as [$module, $name, $package]) {
            AddOnManager::create([
                'module' => $module,
                'name' => $name,
                'monthly_price' => 0,
                'yearly_price' => 0,
                'is_enable' => 1,
                'package_name' => $package,
            ]);
        }

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->invoke($provider, ['BoostSales', 'FrequentlyProduct']);
    }

    /** @return array{0: User, 1: Store, 2: int} merchant, store, their own product id */
    private function storeWithProduct(string $label, float $price = 25.0): array
    {
        [$owner, $store] = $this->makeTenant();

        $productId = (int) DB::table('products')->insertGetId([
            'name' => $label,
            'slug' => 'product-' . $store->id . '-' . uniqid(),
            'store_id' => $store->id,
            'created_by' => $owner->id,
            'price' => $price,
            'track_stock' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$owner, $store, $productId];
    }

    /**
     * AN OWNED VARIANT, because the customer branch REFUSES `variant_id => 0`.
     *
     * Measured while fixing the two positive controls: posting `variant_id => 0` as a signed-in
     * shopper answers HTTP 200 with
     * `{"status":0,...,"Please Select a variant in a product."}` and writes NOTHING -- the
     * handler's own validation, not the guard. So `variant_id => 0` cannot carry a control that
     * claims a shopper "can still cart"; it only shows they were not refused. With a real variant
     * this store owns, the same request answers `{"status":1,...,"Products added successfully."}`
     * and writes one row -- measured, both directions.
     *
     * The guard accepts it because `noMatchedRowOutsideStore('product_variants', ...)` finds no
     * row outside the store, which is the predicate under test on the legitimate side.
     */
    private function ownedVariant(Store $store, int $productId): int
    {
        return (int) DB::table('product_variants')->insertGetId([
            'product_id' => $productId,
            'variant' => 'Red',
            'sku' => 'sku-' . uniqid(),
            'price' => 25.0,
            'stock' => 10,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** The two uris, so every negative case is driven through BOTH handlers rather than one. */
    private function uris(Store $store): array
    {
        return [
            'boost-sales' => '/' . $store->slug . '/boost-sales-cart',
            'frequently-product' => '/' . $store->slug . '/frequently_product_cart',
        ];
    }

    private function ajax(string $uri, array $body)
    {
        return $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->post($uri, $body);
    }

    // =====================================================================================
    //  PREMISE. Without these the whole file is vacuous.
    // =====================================================================================

    public function test_the_premise_neither_route_exists_until_its_module_is_enabled(): void
    {
        $this->assertFalse(Route::has('boost.sales.cart.product.data'),
            'The BoostSales cart route exists before the addon was enabled, so this suite would not be testing the real surface.');
        $this->assertFalse(Route::has('cart.product-data'),
            'The FrequentlyProduct cart route exists before the addon was enabled.');

        $this->enableModules();

        $this->assertTrue(Route::has('boost.sales.cart.product.data'));
        $this->assertTrue(Route::has('cart.product-data'));
    }

    /**
     * The guard keys on `strtolower($route->getActionName())`. If either name drifts the guard
     * goes inert and every negative test below passes because nothing is reachable rather than
     * because something is refused.
     */
    public function test_the_premise_the_two_routes_resolve_to_the_guarded_actions(): void
    {
        $this->enableModules();

        $guarded = (new \ReflectionClassConstant(\App\Http\Middleware\ModuleCartWriteGuard::class, 'TARGETS'))->getValue();

        foreach (self::ACTIONS as $uriFragment => $expected) {
            $route = collect(Route::getRoutes()->getRoutes())
                ->first(fn ($r) => str_contains($r->uri(), $uriFragment) && in_array('POST', $r->methods(), true));

            $this->assertNotNull($route, "No POST route matching '{$uriFragment}' resolved.");
            $this->assertSame($expected, strtolower($route->getActionName()),
                "The resolved action for '{$uriFragment}' is not the name the guard keys on.");
            $this->assertArrayHasKey($expected, $guarded,
                "'{$expected}' resolves but is not in ModuleCartWriteGuard::TARGETS.");
            // gatherMiddleware() returns DECLARED names unexpanded -- `['web']` here -- which is
            // the same property that makes the registration survive `route:cache`. So the two
            // halves are asserted separately: the route is in the group, and the group holds the
            // guard. Asserting the class directly would fail for a route that really is guarded.
            $this->assertContains('web', $route->gatherMiddleware(),
                "'{$uriFragment}' is not in the `web` group, so the appended guard never runs on it.");
            $this->assertContains(\App\Http\Middleware\ModuleCartWriteGuard::class,
                app(\Illuminate\Routing\Router::class)->getMiddlewareGroups()['web'] ?? [],
                'The guard is not appended to the `web` group.');
        }

        $this->assertCount(count(self::ACTIONS), $guarded,
            'TARGETS holds an entry this premise test does not cover.');
    }

    /**
     * THE LIVENESS CONTROL. A guard that refused every request would satisfy every negative test
     * in this file, and the unguarded handler 500s on one of the shapes below, so "no row" is not
     * evidence on its own.
     */
    public function test_a_legitimate_add_to_cart_still_writes_its_row(): void
    {
        $this->enableModules();
        [, $store, $productId] = $this->storeWithProduct('Own product', 25.0);

        foreach ($this->uris($store) as $label => $uri) {
            DB::table('carts')->delete();

            // `variant_id` IS POSTED, and it has to be: `carts.variant_id` is NOT NULL while the
            // guest branch passes `$request->variant_id` straight through, so a request that
            // omits it is a QueryException -- measured, with the guard registration removed. That
            // is a pre-existing handler defect outside this package's scope (the shipped form
            // always sends the field); it is recorded here because a positive fixture that
            // omitted it would look like the guard had broken the endpoint. `0` is the form's own
            // "no variant" value and the column's default.
            $response = $this->ajax($uri, [
                'product_ids' => [$productId],
                'enable_product' => [$productId],
                'variant_id' => 0,
            ]);

            $this->assertNotSame(403, $response->getStatusCode(), "{$label}: the guard refused a legitimate request.");
            $this->assertNotSame(404, $response->getStatusCode(), "{$label}: the route did not resolve.");
            $this->assertNotSame(500, $response->getStatusCode(), "{$label}: the handler failed.");

            $row = DB::table('carts')->first();
            $this->assertNotNull($row, "{$label}: a legitimate add-to-cart wrote no row, so every negative assertion here is vacuous.");
            $this->assertSame($productId, (int) $row->product_id, "{$label}: the wrong product was carted.");
            $this->assertSame((int) $store->id, (int) $row->store_id);
        }
    }

    // =====================================================================================
    //  THE DEFECT
    // =====================================================================================

    /** 1. CROSS-TENANT: another store's product, carted under this store at that store's price. */
    public function test_another_stores_product_cannot_be_carted(): void
    {
        $this->enableModules();
        [, $victimStore, $victimProduct] = $this->storeWithProduct('Victim product', 999.0);
        [, $attackerStore] = $this->storeWithProduct('Attacker product', 1.0);

        $this->assertNotSame($victimStore->id, $attackerStore->id, 'Fixture premise: two distinct stores.');

        foreach ($this->uris($attackerStore) as $label => $uri) {
            DB::table('carts')->delete();

            $response = $this->ajax($uri, [
                'product_ids' => [$victimProduct],
                'enable_product' => [$victimProduct],
            ]);

            $this->assertSame(403, $response->getStatusCode(), "{$label}: a foreign product was accepted.");
            $this->assertSame(0, DB::table('carts')->count(), "{$label}: a cart row referencing another store's product was written.");
        }
    }

    /** The same, hidden among the caller's own products: ALL, not ANY, and the whole call refused. */
    public function test_a_foreign_product_mixed_with_an_owned_one_refuses_the_whole_request(): void
    {
        $this->enableModules();
        [, $victimStore, $victimProduct] = $this->storeWithProduct('Victim product', 999.0);
        [, $attackerStore, $ownProduct] = $this->storeWithProduct('Attacker product', 1.0);
        $this->assertNotSame($victimStore->id, $attackerStore->id);

        foreach ($this->uris($attackerStore) as $label => $uri) {
            DB::table('carts')->delete();

            $response = $this->ajax($uri, [
                'product_ids' => [$ownProduct, $victimProduct],
                'enable_product' => [$ownProduct],
            ]);

            $this->assertSame(403, $response->getStatusCode(), "{$label}: a mixed list was accepted.");
            $this->assertSame(0, DB::table('carts')->count(),
                "{$label}: the request was filtered rather than refused -- the handler re-reads the raw input, so a narrowed list authorises a subset while the handler acts on the whole of it.");
        }
    }

    /**
     * 2. An id matching no product. MEASURED as a 500 from both handlers (the guest branch has no
     * `if (!$product)`, so `$product->final_price` reads a property on null), which is exactly
     * why this asserts the 403 and not merely the absence of a row.
     */
    public function test_a_product_that_does_not_exist_is_refused_rather_than_a_server_error(): void
    {
        $this->enableModules();
        [, $store] = $this->storeWithProduct('Own product', 25.0);

        foreach ($this->uris($store) as $label => $uri) {
            DB::table('carts')->delete();

            $response = $this->ajax($uri, [
                'product_ids' => [999999],
                'enable_product' => [999999],
            ]);

            $this->assertSame(403, $response->getStatusCode(),
                "{$label}: a nonexistent product was not refused. Without the guard this is a 500, so the "
                . 'refusal -- not the empty table -- is the evidence.');
            $this->assertSame(0, DB::table('carts')->count(), "{$label}: a cart row was written for a product that does not exist.");
        }
    }

    /** 3. A NEGATIVE QUANTITY writes a negative line price -- a credit against the rest of the basket. */
    public function test_a_non_positive_or_fractional_quantity_is_refused(): void
    {
        $this->enableModules();
        [, $store, $productId] = $this->storeWithProduct('Own product', 25.0);

        foreach ($this->uris($store) as $label => $uri) {
            foreach (['-3', '0', '1.5', 'abc'] as $qty) {
                DB::table('carts')->delete();

                $response = $this->ajax($uri, [
                    'product_ids' => [$productId],
                    'enable_product' => [$productId],
                    'qty' => $qty,
                ]);

                $this->assertSame(403, $response->getStatusCode(), "{$label}: qty '{$qty}' was accepted.");
                $this->assertSame(0, DB::table('carts')->count(), "{$label}: qty '{$qty}' wrote a cart row.");
            }
        }
    }

    /** 4. `in_array($x, null)` is a TypeError on PHP 8, so this was a 500 and not a refusal. */
    public function test_a_missing_product_ids_list_is_refused_rather_than_a_server_error(): void
    {
        $this->enableModules();
        [, $store, $productId] = $this->storeWithProduct('Own product', 25.0);

        foreach ($this->uris($store) as $label => $uri) {
            DB::table('carts')->delete();

            $response = $this->ajax($uri, ['enable_product' => [$productId]]);

            $this->assertSame(403, $response->getStatusCode(), "{$label}: expected a refusal, got " . $response->getStatusCode());
            $this->assertSame(0, DB::table('carts')->count());
        }
    }

    /** The variant is a SECOND unscoped read, and the customer branch prices the line from it. */
    public function test_another_stores_product_variant_cannot_be_used(): void
    {
        $this->enableModules();
        [, $victimStore, $victimProduct] = $this->storeWithProduct('Victim product', 999.0);
        [, $attackerStore, $ownProduct] = $this->storeWithProduct('Attacker product', 1.0);

        $foreignVariant = (int) DB::table('product_variants')->insertGetId([
            'product_id' => $victimProduct,
            'store_id' => $victimStore->id,
            'variant' => 'Large',
            'sku' => 'SKU-' . uniqid(),
            'price' => 999.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($this->uris($attackerStore) as $label => $uri) {
            foreach (['variant_id', 'attribute_id'] as $key) {
                DB::table('carts')->delete();

                $response = $this->ajax($uri, [
                    'product_ids' => [$ownProduct],
                    'enable_product' => [$ownProduct],
                    $key => $foreignVariant,
                ]);

                $this->assertSame(403, $response->getStatusCode(), "{$label}/{$key}: a foreign variant was accepted.");
                $this->assertSame(0, DB::table('carts')->count(), "{$label}/{$key}: a cart row was written against another store's variant.");
            }
        }
    }

    /** An unknown slug: the handlers do `getStore($slug)->id` with no null guard, writing store_id NULL. */
    public function test_an_unknown_store_slug_is_refused(): void
    {
        $this->enableModules();
        [, $store, $productId] = $this->storeWithProduct('Own product', 25.0);

        foreach (['boost-sales-cart', 'frequently_product_cart'] as $path) {
            DB::table('carts')->delete();

            $response = $this->ajax('/no-such-store-' . uniqid() . '/' . $path, [
                'product_ids' => [$productId],
                'enable_product' => [$productId],
            ]);

            $this->assertSame(403, $response->getStatusCode(), "{$path}: an unknown slug was accepted.");
            $this->assertSame(0, DB::table('carts')->count(), "{$path}: a cart row with a NULL store_id was written.");
        }
    }

    /**
     * A SIGNED-IN SHOPPER TAKES THE OTHER BRANCH, and it is the branch with the `qty` multiplier
     * and the variant pricing -- so driving only the anonymous one would leave half the handler
     * unexercised. The project skill records this as the pattern that produced the most defects:
     * a test that drives one principal proves nothing about the other.
     */
    public function test_a_signed_in_shopper_cannot_cart_another_stores_product_either(): void
    {
        $this->enableModules();
        [, $victimStore, $victimProduct] = $this->storeWithProduct('Victim product', 999.0);
        [, $attackerStore] = $this->storeWithProduct('Attacker product', 1.0);
        $this->assertNotSame($victimStore->id, $attackerStore->id);

        $shopper = Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper' . uniqid() . '@example.test',
            'password' => bcrypt('secret-not-a-real-password'), 'store_id' => $attackerStore->id, 'status' => 1,
        ]);

        foreach ($this->uris($attackerStore) as $label => $uri) {
            DB::table('carts')->delete();

            // The customer branch reads `substr($str, strpos($str, '_') + 1)`, so the shipped form
            // posts a prefixed value. Driving the raw form here as well would exercise the
            // first-character-drop reading, which the guard deliberately does not validate -- see
            // the guard's docblock.
            $response = $this->actingAs($shopper, 'customers')->withHeaders([
                'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json',
            ])->post($uri, [
                'product_ids' => [$victimProduct],
                'enable_product' => ['product_' . $victimProduct],
            ]);

            $this->assertSame(403, $response->getStatusCode(), "{$label}: a signed-in shopper carted a foreign product.");
            $this->assertSame(0, DB::table('carts')->count(), "{$label}: a cart row referencing another store's product was written.");
        }
    }

    /**
     * Nothing chosen is the handler's own validation message, not an authorization failure.
     *
     * AND THIS CASE PASSES OVER A 500 ON ONE LEG, which is stated rather than hidden. Measured
     * 2026-12-01: with nothing chosen and nobody signed in, `frequently_product_cart` answers its
     * own 'Choose items to buy together.', while `boost-sales-cart` answers **HTTP 500** -- the
     * anonymous `else` arm reads `->id` on null. `assertNotSame(403, ...)` is satisfied by both,
     * so for boost-sales this case proves only "not an authorization failure", which is all it
     * claims in its name.
     *
     * NOT ASSERTED AWAY, and not faked green. The 500 is a vendored handler's own fault on a path
     * carrying no selection to validate, `packages/workdo/` must not be edited, and the guard
     * deliberately passes an empty selection through because answering 403 to a mis-click is the
     * live UI defect `LotterySettingProductOwnershipGuard` was corrected for. So the frequently-
     * product leg now asserts the handler's own message POSITIVELY -- an assertion a crash cannot
     * satisfy -- and the boost-sales leg keeps the weaker claim with the reason recorded here.
     */
    public function test_an_empty_selection_is_left_to_the_handlers_own_message(): void
    {
        $this->enableModules();
        [, $store, $productId] = $this->storeWithProduct('Own product', 25.0);

        foreach ($this->uris($store) as $label => $uri) {
            $response = $this->ajax($uri, ['product_ids' => [$productId]]);

            $this->assertNotSame(403, $response->getStatusCode(),
                "{$label}: an empty selection was answered as an authorization failure. Telling a shopper "
                . "'permission denied' for a mis-click is the live UI defect LotterySettingProductOwnershipGuard was corrected for.");

            if ($label === 'frequently-product') {
                $this->assertSame(200, $response->getStatusCode(),
                    "{$label}: the handler's own validation message was expected, so a non-200 "
                    . 'means the request did not reach it.');

                $this->assertSame(
                    0,
                    (int) (($response->json()['status']) ?? -1),
                    "{$label}: the handler answered something other than its own `status: 0` "
                    . 'validation envelope for an empty selection.'
                );
            }
        }
    }

    /**
     * `P4-F003`'S TWIN, AND THE CASE SHAPE THAT WAS MISSING RATHER THAN THE CONTROL.
     * =============================================================================================
     *
     * `test_a_signed_in_shopper_cannot_cart_another_stores_product_either` above drives a shopper
     * OF THE SLUG STORE carting a FOREIGN PRODUCT — so it exercises the product predicate while
     * signed in, not the principal. The opposite arrangement was never driven: a shopper of store
     * B posting store A's slug with **store A's own product**. Every product in that request
     * belongs to the slug store, so the guard's product and variant checks all pass, and the row
     * is written into store A under store B's `customer_id`.
     *
     * That is `P4-F003` exactly, one directory over: cross-tenant ATTRIBUTION rather than
     * disclosure — an order in store A from a customer who does not exist in store A. The
     * first-party writer `CartController::product_cartlist` was fixed for it; these two module
     * handlers reach the same `carts` table through a different door.
     *
     * THE RULE IS `ApiController::resolveStoreCustomer()`'s, not a new one: refuse when the
     * customer's `store_id` is set and differs. A NULL `store_id` is tolerated, for that helper's
     * own stated reason — the legacy-row count is a measurement still owed, so narrowing it here
     * would be a different decision taken quietly.
     *
     * DRIVEN ON BOTH ROUTES, and that matters more than it looks: the guard's own docblock records,
     * measured, that **BoostSales has no reachable customer branch** at all (its braces mis-nest,
     * so a signed-in customer gets an empty HTTP 200 and no row). So the twin is live on
     * `frequently_product_cart` only — but the GUARD runs ahead of both and must refuse both,
     * because the day that brace is fixed is the day the second door opens.
     */
    public function test_a_shopper_of_another_store_cannot_cart_this_stores_own_product(): void
    {
        $this->enableModules();
        [, $slugStore, $slugProduct] = $this->storeWithProduct('Slug store product', 50.0);
        [, $otherStore] = $this->storeWithProduct('Other store product', 1.0);
        $this->assertNotSame($slugStore->id, $otherStore->id);

        $foreigner = Customer::forceCreate([
            'first_name' => 'For', 'last_name' => 'Eigner', 'email' => 'foreign' . uniqid() . '@example.test',
            'password' => bcrypt('secret-not-a-real-password'), 'store_id' => $otherStore->id, 'status' => 1,
        ]);

        $this->assertNotSame((int) $slugStore->id, (int) $foreigner->store_id,
            'premise: the shopper must belong to a DIFFERENT store from the slug being posted.');

        foreach ($this->uris($slugStore) as $label => $uri) {
            DB::table('carts')->delete();

            $response = $this->actingAs($foreigner, 'customers')->withHeaders([
                'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json',
            ])->post($uri, [
                'product_ids' => [$slugProduct],
                'enable_product' => ['product_' . $slugProduct],
            ]);

            $this->assertSame(403, $response->getStatusCode(), sprintf(
                '%s: a shopper of store %d posted store %d\'s slug with that store\'s OWN product '
                . 'and was not refused. Every product predicate in the guard passes, because the '
                . 'product really does belong to the slug store — what is missing is the '
                . 'comparison between the PRINCIPAL and the slug store. Status: %d',
                $label,
                $foreigner->store_id,
                $slugStore->id,
                $response->getStatusCode()
            ));

            $this->assertSame(0, (int) DB::table('carts')->count(), sprintf(
                '%s: a `carts` row was written into store %d carrying store %d\'s customer id.',
                $label,
                $slugStore->id,
                $foreigner->store_id
            ));

            /*
             * THE WORDING IS ASSERTED, NOT JUST THE STATUS, and this became necessary the moment
             * `deny()` gained its `?? 'Permission denied.'` fallback. Before the fallback, a
             * reason with no row in `MESSAGES` was an undefined key and an HTTP 500, so the status
             * assertion above caught a missing row. With the fallback it degrades to a correct
             * 403 carrying a generic message -- which is the point of the fallback, and which
             * would have made the "remove the customer-store message row" mutation survive.
             *
             * It also guards the narrowed anti-oracle property: the refusal must not say WHICH
             * limb refused, and 'Permission denied.' is distinguishable from the products wording
             * that a foreign or nonexistent product returns. A generic fallback here would tell a
             * caller "this was about your account", which is the fact the shared wording hides.
             */
            $this->assertSame(
                __('These products are not available in this store.'),
                /* `message`, top level -- `deny()`'s envelope is
                   `['status' => 0, 'message' => ..., 'data' => []]`. My first version read
                   `data.message`, which is the shape `CartController`'s refusals use for the
                   storefront JS; this guard's is not that one, and assuming it cost a red run. */
                $response->json()['message'] ?? null,
                sprintf(
                    '%s: the refusal did not carry the shared products wording, so it names which '
                    . 'limb refused. Either the `customer-store` row is missing from `MESSAGES` '
                    . '(now masked by the `?? \'Permission denied.\'` fallback) or the wording '
                    . 'was made distinct.',
                    $label
                )
            );
        }
    }

    /**
     * POSITIVE CONTROL: the slug store's own shopper must still be able to cart — AND THE FIRST
     * VERSION OF THIS CONTROL ASSERTED "NOT 403" AGAINST A 500.
     *
     * It posted no `variant_id`. `carts.variant_id` is `integer DEFAULT 0` **NOT NULL**, so the
     * customer branch assigns null and the insert raises — a QueryException, which this file
     * already records as measured for the guest branch, which is why the liveness case posts
     * `variant_id => 0`. These two new controls dropped it. They were adequate ratchets for the
     * widening mutations, because a 500 is not a 403 either, but they did NOT establish what
     * their names promise: that this shopper can still cart.
     *
     * SO THE CONTROL POSTS AN OWNED VARIANT AND ASSERTS THE ROW, which is the only assertion a
     * crash cannot satisfy. **Not `variant_id => 0`** — an earlier version of this sentence said
     * so and was wrong by the time it was written: `0` is refused by the handler's own
     * "Please Select a variant in a product." and writes nothing, which `ownedVariant()`'s own
     * docblock measures a few hundred lines above. The fix for a vacuous control cannot be
     * another value that proves nothing.
     *
     * Found by independent review, and kept honest by the mutation
     * `own-shopper control: post variant_id 0 instead of an owned variant` in
     * `tests/Support/bin/mutate-p4f003-module-twin.py`, which restores exactly that vacuous form
     * and shows the row assertion fail.
     *
     * THE ROW IS ASSERTED ON THE FREQUENTLY-PRODUCT LEG ONLY, and that is not a convenience:
     * BoostSales has no reachable customer branch, so a signed-in customer gets an empty HTTP 200
     * and writes nothing there by construction. Asserting a row on that leg would fail for a
     * reason unrelated to this control.
     */
    public function test_this_stores_own_shopper_can_still_cart(): void
    {
        $this->enableModules();
        [, $store, $productId] = $this->storeWithProduct('Own product', 25.0);

        $shopper = Customer::forceCreate([
            'first_name' => 'Own', 'last_name' => 'Shopper', 'email' => 'own' . uniqid() . '@example.test',
            'password' => bcrypt('secret-not-a-real-password'), 'store_id' => $store->id, 'status' => 1,
        ]);

        foreach ($this->uris($store) as $label => $uri) {
            DB::table('carts')->delete();

            $response = $this->actingAs($shopper, 'customers')->withHeaders([
                'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json',
            ])->post($uri, [
                'product_ids' => [$productId],
                'enable_product' => ['product_' . $productId],
                'variant_id' => $this->ownedVariant($store, (int) $productId),
                'qty' => 1,
            ]);

            $this->assertNotSame(403, $response->getStatusCode(), sprintf(
                '%s: the slug store\'s OWN shopper was refused. Without this control, a guard that '
                . 'refuses every signed-in customer passes the case above.',
                $label
            ));

            $this->assertNotSame(500, $response->getStatusCode(), sprintf(
                '%s: the request raised. "Not 403" is satisfied by a crash, so a control has to '
                . 'rule one out explicitly.',
                $label
            ));

            if ($label === 'frequently-product') {
                $this->assertSame(1, (int) DB::table('carts')->count(), sprintf(
                    '%s: no cart row was written, so this does not show that the slug store\'s own '
                    . 'shopper can still cart — only that they were not refused.',
                    $label
                ));
            }
        }
    }

    /** A LEGACY customer with no store is tolerated, for `resolveStoreCustomer()`'s own reason. */
    public function test_a_shopper_with_no_store_is_not_refused(): void
    {
        $this->enableModules();
        [, $store, $productId] = $this->storeWithProduct('Own product', 25.0);

        $legacy = Customer::forceCreate([
            'first_name' => 'Legacy', 'last_name' => 'Shopper', 'email' => 'legacy' . uniqid() . '@example.test',
            'password' => bcrypt('secret-not-a-real-password'), 'store_id' => null, 'status' => 1,
        ]);

        $this->assertNull($legacy->store_id, 'premise: this customer row carries no store.');

        $response = $this->actingAs($legacy, 'customers')->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json',
        ])->post($this->uris($store)['frequently-product'], [
            'product_ids' => [$productId],
            'enable_product' => ['product_' . $productId],
            /* An OWNED variant, not `0`. `carts.variant_id` is `integer DEFAULT 0` NOT NULL, so
               omitting the key makes the customer branch assign null and the insert raise -- and
               `0` is refused by the handler's own "Please Select a variant in a product."
               validation, writing nothing. Either way the case would assert "not 403" against a
               response that proves nothing. Measured; see `ownedVariant()`. */
            'variant_id' => $this->ownedVariant($store, (int) $productId),
            'qty' => 1,
        ]);

        $this->assertNotSame(403, $response->getStatusCode(),
            'a customer row with a NULL `store_id` was refused, which narrows a tolerance '
            . '`resolveStoreCustomer()` keeps on purpose because the legacy-row count is a '
            . 'measurement still owed.');

        $this->assertSame(1, (int) DB::table('carts')->count(),
            'the legacy shopper was not refused but wrote nothing, so this case does not show the '
            . 'tolerance works -- only that it did not answer 403.');
    }

    /**
     * THE UNKNOWN SLUG ON THE EMPTY-SELECTION PATH, which the slug case above does not reach.
     *
     * `handle()` returns `$next($request)` for an empty selection BEFORE it resolves the store, so
     * `test_an_unknown_store_slug_is_refused` only covers the path where something was chosen.
     * With nothing chosen and a slug no store owns, the request reaches the handler, which does
     * `getStore($slug)->id` with no null guard. The handlers are vendored and must not be edited,
     * so the guard is the only place this can be answered.
     *
     * Asserting NOT-500 rather than 403: an empty selection is a mis-click, and answering
     * "permission denied" to one is the UI defect `LotterySettingProductOwnershipGuard` was
     * corrected for. What must not happen is a server error.
     */
    public function test_an_unknown_slug_with_an_empty_selection_is_not_a_server_error(): void
    {
        $this->enableModules();
        [, $store] = $this->storeWithProduct('Own product', 25.0);

        $unknown = '/no-such-store-' . uniqid() . '/frequently_product_cart';

        $this->assertNull(Store::where('slug', ltrim(dirname($unknown), '/'))->first(),
            'premise: no store owns this slug.');

        $response = $this->ajax($unknown, ['product_ids' => [], 'enable_product' => []]);

        $this->assertNotSame(500, $response->getStatusCode(), sprintf(
            'an unknown slug with nothing selected met a server error: the guard returns early for '
            . 'an empty selection before it resolves the store, so the vendored handler reaches '
            . '`getStore($slug)->id` on null. Status: %d',
            $response->getStatusCode()
        ));
    }

    /** The guard must be inert everywhere else: it is appended to the whole `web` group. */
    public function test_the_guard_is_inert_on_an_unrelated_storefront_route(): void
    {
        $this->enableModules();
        [, $store] = $this->storeWithProduct('Own product', 25.0);

        $response = $this->get('/' . $store->slug . '/login');

        $this->assertNotSame(403, $response->getStatusCode(),
            'The guard refused an unrelated storefront route, so it is not keyed on the action after all.');
    }

    // =====================================================================================
    //  TWO BYPASSES OF THIS GUARD, found by the independent read-only review AFTER it was
    //  green, and both REPRODUCED before being fixed. They are in this file rather than in a
    //  follow-up because a guard's own suite is where its bypasses belong.
    // =====================================================================================

    /**
     * F1 -- A JSON BOOLEAN IN `product_ids` DEFEATED THE WHOLE PRODUCT CHECK. LIVE, measured:
     *
     *   POST /{A-slug}/frequently_product_cart   (JSON)
     *   {"product_ids":[true],"enable_product":["<B's product id>"],"variant_id":0}
     *     -> 200, carts store_id=1 (A)  product_id=2 (B's)  price=999 (B's catalogue price)
     *
     * from BOTH routes. The two sides disagreed about what `true` means: the shared predicate
     * stringifies each member, `(string) true` is `'1'`, so the guard asked about product 1 --
     * which the slug's own store owns -- and allowed it; the handler's gate is
     * `in_array($product_id, $product_ids)`, loose, and on PHP 8 a bool on either side forces a
     * bool comparison, so `"42" == true` is TRUE and every truthy id passed.
     *
     * THE FIXTURE DEPENDS ON STORE A OWNING `products.id = 1`, which is why the attacker's store
     * is created FIRST here and the order is asserted rather than assumed. That is also the
     * bypass's own precondition: the attacker picks the slug, so they pick the store that owns
     * product 1.
     *
     * ONLY A JSON CALLER CAN DO THIS -- form-encoded input is always strings -- which is why the
     * first round of measurements on this guard, which posted forms, showed it working.
     */
    public function test_a_json_boolean_in_product_ids_cannot_cart_another_stores_product(): void
    {
        $this->enableModules();
        [, $attackerStore, $ownProduct] = $this->storeWithProduct('Attacker product', 1.0);
        [, $victimStore, $victimProduct] = $this->storeWithProduct('Victim product', 999.0);

        $this->assertSame(1, $ownProduct,
            'Fixture premise: the attacker must own products.id = 1, because (string) true is \'1\' '
            . 'and that is the row the guard was tricked into asking about.');
        $this->assertNotSame($victimStore->id, $attackerStore->id);

        foreach ($this->uris($attackerStore) as $label => $uri) {
            DB::table('carts')->delete();

            $response = $this->postJson($uri, [
                'product_ids' => [true],
                'enable_product' => [(string) $victimProduct],
                'variant_id' => 0,
            ]);

            $this->assertSame(403, $response->getStatusCode(), "{$label}: a JSON boolean member was accepted.");
            $this->assertSame(0, DB::table('carts')->count(),
                "{$label}: a cart row referencing another store's product was written through the boolean bypass.");
        }
    }

    /** The same hole in its quieter form: a member the shared predicate could not read was DROPPED, not refused. */
    public function test_a_non_scalar_member_of_product_ids_is_refused_rather_than_skipped(): void
    {
        $this->enableModules();
        [, $store, $ownProduct] = $this->storeWithProduct('Own product', 25.0);

        foreach ($this->uris($store) as $label => $uri) {
            foreach ([[999999], null, false, 1.5] as $i => $bad) {
                DB::table('carts')->delete();

                $response = $this->postJson($uri, [
                    'product_ids' => [$ownProduct, $bad],
                    'enable_product' => [(string) $ownProduct],
                    'variant_id' => 0,
                ]);

                $this->assertSame(403, $response->getStatusCode(),
                    "{$label}: member #{$i} was dropped rather than refused. Dropping a value you cannot read "
                    . 'authorises a subset while the handler acts on the whole list.');
            }
        }
    }

    /**
     * THE F2a ASYMMETRY, FIXED FOR TWO KEYS OUT OF FIVE — and this file's own sentence convicted it.
     * =============================================================================================
     *
     * `enable_product` and `product_ids` were moved onto `$request->all()` because the handlers
     * read them through `Request::__get`, and `all()` is
     * `array_replace_recursive($this->input(), $this->allFiles())` — a FILE is in `all()` and is
     * NOT in `input()`. **`variant_id`, `attribute_id` and `qty` were left on `input()`**, and the
     * handlers read those through `Request::__get` too. So a multipart POST with a file part named
     * `variant_id`, `attribute_id` or `qty` and no text field of that name handed the guard `null`
     * and its variant-ownership and quantity checks were **skipped**, not failed.
     *
     * The docblock above says *"a control that is skipped is not a control, and the next change to
     * either handler decides whether it becomes one"* — which was true of three keys the same
     * change left behind. Found by independent review.
     *
     * DRIVEN, NOT REASONED, because that is F2a's whole history: the reasoned answer was wrong and
     * the measurement won. These cases assert the REFUSAL, so they fail both if the guard skips
     * (today) and if it crashes.
     */
    public function test_a_file_named_variant_id_does_not_skip_the_variant_check(): void
    {
        $this->enableModules();
        [, $victimStore, $victimProduct] = $this->storeWithProduct('Victim product', 999.0);
        [, $attackerStore, $ownProduct] = $this->storeWithProduct('Attacker product', 1.0);
        $this->assertNotSame($victimStore->id, $attackerStore->id);

        foreach (['variant_id', 'attribute_id'] as $key) {
            foreach ($this->uris($attackerStore) as $label => $uri) {
                DB::table('carts')->delete();

                $response = $this->call('POST', $uri,
                    [
                        'product_ids' => [(string) $ownProduct],
                        'enable_product' => ['product_' . $ownProduct],
                        'qty' => '1',
                    ],
                    [],
                    [$key => \Illuminate\Http\UploadedFile::fake()->create('x.txt', 1)],
                    $this->transformHeadersToServerVars(['Accept' => 'application/json'])
                );

                /* THE ROW FIRST, because it is the material fact and the status is the control.
                   A skipped check that still writes is a larger finding than one that raises. */
                $this->assertSame(0, (int) DB::table('carts')->count(), sprintf(
                    '%s: a file-valued `%s` WROTE A CART ROW. That is larger than a skipped check: '
                    . 'the handler bound a file object through to a write. Status was %d.',
                    $label,
                    $key,
                    $response->getStatusCode()
                ));

                $this->assertSame(403, $response->getStatusCode(), sprintf(
                    '%s: a file-valued `%s` was read through `input()`, which does not see files, '
                    . 'so the variant-ownership check was SKIPPED rather than failed while the '
                    . 'handler sees an UploadedFile. Status: %d',
                    $label,
                    $key,
                    $response->getStatusCode()
                ));
            }
        }
    }

    /** The same hole on `qty`, which is the one that prices the row. */
    public function test_a_file_named_qty_does_not_skip_the_quantity_check(): void
    {
        $this->enableModules();
        [, $store, $ownProduct] = $this->storeWithProduct('Own product', 25.0);

        foreach ($this->uris($store) as $label => $uri) {
            DB::table('carts')->delete();

            $response = $this->call('POST', $uri,
                [
                    'product_ids' => [(string) $ownProduct],
                    'enable_product' => ['product_' . $ownProduct],
                    'variant_id' => '0',
                ],
                [],
                ['qty' => \Illuminate\Http\UploadedFile::fake()->create('x.txt', 1)],
                $this->transformHeadersToServerVars(['Accept' => 'application/json'])
            );

            $this->assertSame(0, (int) DB::table('carts')->count(), sprintf(
                '%s: a file-valued `qty` WROTE A CART ROW — the handler priced it with '
                . '`floatval($request->qty)` on an UploadedFile. Status was %d.',
                $label,
                $response->getStatusCode()
            ));

            $this->assertSame(403, $response->getStatusCode(), sprintf(
                '%s: a file-valued `qty` was read through `input()`, so the quantity check was '
                . 'SKIPPED. Both handlers then do `floatval($request->qty)` on an UploadedFile to '
                . 'price the row. Status: %d',
                $label,
                $response->getStatusCode()
            ));
        }
    }

    /**
     * F2a -- THE GUARD READ `input()`; THE HANDLERS READ `all()`. A FILE SKIPPED IT ENTIRELY.
     *
     * `all()` is `array_replace_recursive($this->input(), $this->allFiles())`, so a file is in
     * `all()` and NOT in `input()`. A multipart POST with a file field named `enable_product[0]`
     * and no text field of that name gave the guard null, took the empty-selection early return,
     * and ran NO check at all while the handler saw a truthy array.
     *
     * MEASURED BEFORE THE FIX: 200, and NO cart row -- the handler then uses the UploadedFile as
     * a product id and finds nothing. So this was a bypassed control rather than a live
     * cross-tenant write, and this test asserts the CONTROL (a 403), not the empty table, because
     * the empty table held either way. That is the first of the four vacuous-pass traps.
     */
    public function test_a_file_named_enable_product_does_not_skip_the_guard(): void
    {
        $this->enableModules();
        [, $victimStore, $victimProduct] = $this->storeWithProduct('Victim product', 999.0);
        [, $attackerStore] = $this->storeWithProduct('Attacker product', 1.0);
        $this->assertNotSame($victimStore->id, $attackerStore->id);

        foreach ($this->uris($attackerStore) as $label => $uri) {
            DB::table('carts')->delete();

            $response = $this->call('POST', $uri,
                ['product_ids' => [(string) $victimProduct]],
                [],
                ['enable_product' => [\Illuminate\Http\UploadedFile::fake()->create('x.txt', 1)]],
                $this->transformHeadersToServerVars(['Accept' => 'application/json'])
            );

            $this->assertSame(403, $response->getStatusCode(),
                "{$label}: a file-valued enable_product skipped the guard entirely -- no product check, "
                . 'no store check, no quantity check.');
            $this->assertSame(0, DB::table('carts')->count());
        }
    }

    /**
     * F3 -- WHAT THE TWO HANDLERS ACTUALLY DO, pinned because the guard's first docblock said
     * they "differ only in their success strings" and called that a measurement. It was not.
     *
     * MEASURED: BoostSales' braces mis-nest -- `:63`'s `if (! auth('customers')->user()) {` has no
     * `else`, and `:108`'s `} else {` closes the extra `if ($enable_product) {` wrapper at `:66`
     * that FrequentlyProduct does not have. So a signed-in customer on `boost-sales-cart` gets an
     * EMPTY 200 and no row, and the same request to `frequently_product_cart` reaches the
     * customer branch.
     *
     * This test exists so the correction cannot quietly rot back: it is the evidence for two
     * statements in the guard's docblock, and for the fact that BoostSales' cross-tenant write is
     * live on the GUEST branch only.
     */
    public function test_boost_sales_has_no_reachable_customer_branch_and_frequently_product_does(): void
    {
        $this->enableModules();
        [, $store, $productId] = $this->storeWithProduct('Own product', 25.0);

        $shopper = Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper' . uniqid() . '@example.test',
            'password' => bcrypt('secret-not-a-real-password'), 'store_id' => $store->id, 'status' => 1,
        ]);

        $uris = $this->uris($store);

        $boost = $this->actingAs($shopper, 'customers')
            ->postJson($uris['boost-sales'], ['product_ids' => [$productId], 'enable_product' => ['x_' . $productId], 'variant_id' => 0, 'qty' => 1]);

        $this->assertSame('', trim($boost->getContent()),
            'BoostSales answered a signed-in customer with a body, so its customer branch IS reachable and the '
            . "guard's docblock -- which says it is not -- must be re-measured.");

        $frequently = $this->actingAs($shopper, 'customers')
            ->postJson($uris['frequently-product'], ['product_ids' => [$productId], 'enable_product' => ['x_' . $productId], 'variant_id' => 0, 'qty' => 1]);

        $this->assertNotSame('', trim($frequently->getContent()),
            'FrequentlyProduct answered nothing, so the asymmetry this test records is gone.');
    }

    /**
     * EVERY `deny()` REASON HAS A WORDING, AND EVERY WORDING IS USED — a source census, because
     * the `?? 'Permission denied.'` fallback took away the detector that used to cover this.
     * =============================================================================================
     *
     * Before the fallback, a `deny()` reason with no row in `MESSAGES` was an undefined key and
     * `__(null)` — an HTTP **500**, which four existing `assertSame(403, …)` cases caught by
     * accident. With the fallback it degrades to a correct 403 and **every test stays green**,
     * while a mis-clicking shopper is told *"Permission denied."* for a missing quantity. The
     * security property is untouched; the **UI** property was traded away for four of the five
     * reasons — `'store'`, `'products'`, `'variant'`, `'qty'` — because only `'customer-store'`
     * has a wording assertion. That is exactly the live defect the `MESSAGES` comment cites
     * `LotterySettingProductOwnershipGuard` for.
     *
     * A CENSUS RATHER THAN FOUR MORE HTTP ASSERTIONS, for a reason worth stating: four cases would
     * cover four reasons and would not cover the sixth reason somebody adds next year. This
     * covers every reason that exists and every reason that will exist, and it fails in **both**
     * directions — a `deny()` with no row, and a row no `deny()` uses (a wording that can never
     * be shown is dead, and usually means a reason was renamed on one side only).
     *
     * COMMENTS ARE STRIPPED, AND THIS IS THE WORST VARIANT OF THAT TRAP RATHER THAN THE ORDINARY
     * ONE. The guard's own prose contains the literals `deny('variant')` and `deny('qty')`, and
     * **both name reasons that already have rows** — so an unstripped census gives the same answer
     * today, passes, and silently starts measuring prose. It would then break, or worse stop
     * catching a real omission, on a future comment edit that has nothing to do with the table.
     * Measured both ways while writing this: stripped and unstripped currently yield the identical
     * five reasons, which is precisely why the unstripped version is dangerous rather than wrong
     * — it would pass today and nobody would learn otherwise until a prose edit.
     *
     * AND THE STRIP IS PROVED LOAD-BEARING BY MEASUREMENT, not by argument. The mutant
     * `census: a row reachable only from PROSE` adds a `MESSAGES` row whose reason appears only
     * inside a comment. Run against this census as written: **CAUGHT**. Run against the same
     * census with `sourceWithoutComments()` swapped for `file_get_contents()`: **SURVIVED, 1
     * passed** — green over a wording no `deny()` can ever reach. That pair is the only shape that
     * proves a strip does work; an earlier version of that mutant renamed a row and left a comment
     * naming the old reason, and it failed with OR without stripping, so it measured nothing.
     */
    public function test_every_deny_reason_has_a_message_and_every_message_is_used(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Middleware/ModuleCartWriteGuard.php');

        preg_match_all('/deny\(\s*\'([a-z-]+)\'\s*\)/', $source, $calls);
        $used = array_values(array_unique($calls[1]));

        /* The table's own literal keys, read from the const block rather than from the class, so
           a renamed constant cannot make this census silently measure nothing. */
        $tableAt = strpos($source, 'private const MESSAGES = [');
        $this->assertNotFalse($tableAt, 'the MESSAGES table has been renamed or removed');

        $table = substr($source, $tableAt, strpos($source, '];', $tableAt) - $tableAt);
        preg_match_all('/\'([a-z-]+)\'\s*=>/', $table, $rows);
        $declared = array_values(array_unique($rows[1]));

        /* PREMISES. A census that finds nothing passes, and that is the shape that makes a ratchet
           decoration — so both populations are asserted non-trivial before they are compared. */
        $this->assertGreaterThanOrEqual(5, count($used),
            'the census found fewer `deny()` calls than the guard has reasons, so the parse has '
            . 'drifted from the source and every comparison below is vacuous');

        $this->assertGreaterThanOrEqual(5, count($declared),
            'the census read fewer rows than the MESSAGES table holds, so the table slice is wrong');

        $missing = array_values(array_diff($used, $declared));

        $this->assertSame([], $missing, sprintf(
            'these `deny()` reasons have no row in `MESSAGES`: %s. Each now falls through to the '
            . '`?? \'Permission denied.\'` fallback — a correct 403 with the wrong words, which no '
            . 'status or row assertion can see. Telling a shopper "Permission denied." for an '
            . 'ordinary input mistake is the defect that table\'s own comment cites '
            . '`LotterySettingProductOwnershipGuard` for.',
            implode(', ', $missing)
        ));

        $unused = array_values(array_diff($declared, $used));

        $this->assertSame([], $unused, sprintf(
            'these `MESSAGES` rows are never shown, because no `deny()` names them: %s. A wording '
            . 'that cannot be reached is dead, and the usual cause is a reason renamed on one side '
            . 'only — which also leaves the other side falling through to the fallback.',
            implode(', ', $unused)
        ));
    }
}
