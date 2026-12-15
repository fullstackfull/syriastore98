<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Support\Security\EnablesWorkdoModules;

/**
 * P1-SEC-102 / P05-09 -- THE TWO STOREFRONT PRICE-QUOTE ENDPOINTS PRICE **ANY TENANT'S** PRODUCT,
 * FOR AN ANONYMOUS CALLER, THROUGH ANY STORE'S SLUG.
 * ============================================================================================
 *
 * Found by the authenticated-route inventory of the three P05-09 modules
 * (`App\Support\Modules\VendoredMarketingRouteInventory`), on the ONE route of BoostSales that the
 * inventory had dispositioned `storefront` on the strength of its slug prefix rather than of its
 * body -- which is the mis-classification this finding corrects, not merely a missing guard.
 * `storefront` in that vocabulary means *"acting inside the tenant the slug resolves to"*. This
 * handler does not:
 *
 *     public function product_price(Request $request, $slug)
 *     {
 *         $product_id = Product::find($request->product_id);          // NO tenant predicate
 *         $store      = Store::where('slug', request()->segment(1))->first();
 *         ...
 *         $subtotal = $request->price + $product_id->sale_price;      // and it is RETURNED
 *
 * `Product` carries `StoreScope` and is **absent from `config/tenancy.php` `scoped_models`**, so
 * `StoreScope::isActiveFor()` short-circuits and the model adds **no predicate for any principal**
 * (CLAUDE.md; the S19 stock drain and GAP-234 are the same column). `$request->price` is the
 * caller's own, so the answer discloses the foreign product's `sale_price` by subtraction -- and
 * with `price = 0` it discloses it outright.
 *
 * MEASURED BEFORE THE GUARD, anonymously, against store A's slug (`POST
 * {storeSlug}/boost-sales-price`):
 *
 *     own product (store A, status 1, sale_price 10)   -> 200 {"subtotal":10,...}
 *     foreign product (store B, status 0, 777.00)      -> 200 {"subtotal":777,...}
 *     an id no product has                             -> 500
 *
 * So there are three findings in one handler and the guard closes all three:
 *
 *   (a) A CROSS-TENANT READ of commercially sensitive pricing. The product used above is
 *       `status = 0` -- not published on any storefront -- so this is not "public data read by an
 *       odd route": it is another merchant's unreleased price, for a caller with no credential.
 *   (b) AN ENUMERATION ORACLE over `products`: a valid id answers 200 and an absent one answers
 *       500, so the whole id space is walkable. After the guard both answer 403, which is the
 *       property the `absent` case below pins -- the two answers must be INDISTINGUISHABLE, not
 *       merely both refusals.
 *   (c) AN ANONYMOUS 500 on a bare guess, which is the log-flooding half of (b).
 *
 * THE TWIN IS COVERED IN THE SAME CHANGE, and that is this repository's own precedent rather than
 * scope creep: `FrequentlyProduct`'s `product_price` is the same handler to the byte (its only
 * difference is reading `product_selected` where BoostSales reads `product_id_selected`), and
 * `ModuleCartWriteGuard` already covers BOTH modules' `product_cartlist` for exactly this reason --
 * *"a guard that covered only the reachable one would make that a silent regression"*.
 *
 * THE CONTROL IS HOST-SIDE: `packages/workdo/` is vendored and is not edited.
 * `App\Http\Middleware\ModuleStorefrontInputGuard` already owns storefront routes whose body names
 * a product, and already carries the exact predicate (`productOfStoreOrAbsent()`, P1-SEC-34); this
 * adds the two route names and the store resolution. The manifest category for both keys becomes
 * `guarded:ModuleStorefrontInputGuard`, which `RouteCensusGateTest` checks against that guard's own
 * `ROUTE_NAMES` -- so a rule claimed here but not on the route is a red build.
 *
 * NOBODY IS EXEMPT, INCLUDING THE PLATFORM OPERATOR. `P1-SEC-68`'s rule is shape before whose: the
 * question this endpoint asks is *"what does this shop charge for this product"*, and a shop cannot
 * answer it for a product it does not sell whoever is asking. An operator wanting another tenant's
 * price has the operator's own screens. The operator case below pins that decision so a later
 * "the operator should be able to do anything" change has to argue with a test.
 *
 * NO REQUEST HERE REACHES THE NETWORK: `tax_id` is left null on every fixture product, which is the
 * one branch of these handlers that would call out (`Cart::getProductTaxAmount`, and through it the
 * tax tables only) -- and nothing in either handler contacts a provider.
 */
final class StorefrontPriceQuoteTenantScopeTest extends SecurityTestCase
{
    use EnablesWorkdoModules;
    use RefreshDatabase;

    /** The two routes, by name, with the body key each handler reads for its "selected" flag. */
    private const ROUTES = [
        'boost.sales.get.sale.price' => ['uri' => 'boost-sales-price', 'flag' => 'product_id_selected'],
        'get.sale.price' => ['uri' => 'frequently_product_price', 'flag' => 'product_selected'],
    ];

    private const FOREIGN_PRICE = 777.0;
    private const OWN_PRICE = 10.0;

    private User $ownerA;

    private Store $storeA;

    private User $ownerB;

    private Store $storeB;

    private Product $own;

    private Product $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        $failed = $this->enableWorkdoModules(['BoostSales', 'FrequentlyProduct']);

        foreach (array_keys(self::ROUTES) as $name) {
            $this->assertTrue(Route::has($name),
                "PREMISE: the module route `{$name}` is not registered, so every assertion in this file "
                . 'would pass for the wrong reason. Failed migrations: ' . (implode('; ', $failed) ?: 'none'));
        }

        [$this->ownerA, $this->storeA] = $this->makeTenant();
        [$this->ownerB, $this->storeB] = $this->makeTenant();

        // `created_by` is NOT NULL on `products` and is not mass-assignable, so forceCreate.
        $this->own = Product::forceCreate([
            'name' => 'Own Product', 'slug' => 'own-' . bin2hex(random_bytes(4)),
            'store_id' => $this->storeA->id, 'created_by' => $this->ownerA->id,
            'track_stock' => 0, 'sale_price' => self::OWN_PRICE, 'price' => 12.0, 'status' => 1,
        ]);

        // status 0: NOT published on any storefront, so its price is not public data anywhere.
        $this->foreign = Product::forceCreate([
            'name' => 'Unreleased Rival Product', 'slug' => 'rival-' . bin2hex(random_bytes(4)),
            'store_id' => $this->storeB->id, 'created_by' => $this->ownerB->id,
            'track_stock' => 0, 'sale_price' => self::FOREIGN_PRICE, 'price' => 999.0, 'status' => 0,
        ]);
    }

    /**
     * @param  string  $name  a key of self::ROUTES
     */
    private function quote(string $name, Store $throughStore, mixed $productId): \Illuminate\Testing\TestResponse
    {
        return $this->withHeader('Accept', 'application/json')
            ->post($throughStore->slug . '/' . self::ROUTES[$name]['uri'], [
                'product_id' => $productId,
                'price' => 0,
                'tax' => 0,
                self::ROUTES[$name]['flag'] => 0,
            ]);
    }

    private function asAShopper(Customer $customer): self
    {
        $this->actingAs($customer, 'customers');

        // CLAUDE.md: actingAs(..., 'customers') makes `customers` the DEFAULT guard, which hides a
        // handler that reads the default one. Put `web` back so this drives the real shape.
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    private function shopperOf(Store $store, User $owner): Customer
    {
        return Customer::create([
            'name' => 'Shopper ' . bin2hex(random_bytes(3)),
            'email' => 'shopper' . bin2hex(random_bytes(5)) . '@example.test',
            'password' => bcrypt('irrelevant'),
            'store_id' => $store->id,
            'created_by' => $owner->id,
        ]);
    }

    // =================================================================================================
    //  THE POSITIVE CONTROL -- the endpoint must keep working for the thing it is for
    // =================================================================================================

    /**
     * @dataProvider routes
     */
    public function test_an_anonymous_shopper_still_gets_a_quote_for_a_product_the_shop_sells(string $name): void
    {
        $response = $this->quote($name, $this->storeA, $this->own->id);

        $this->assertSame(200, $response->status(),
            "{$name}: the ordinary storefront quote no longer answers. A guard that refuses the "
            . 'product the shop actually sells has broken the feature: ' . substr((string) $response->getContent(), 0, 300));

        $this->assertSame(self::OWN_PRICE, (float) $response->json('subtotal'),
            "{$name}: the quote came back but not with this shop's own price, so the positive control "
            . 'is not measuring the handler.');
    }

    // =================================================================================================
    //  THE FINDING
    // =================================================================================================

    /**
     * @dataProvider routes
     */
    public function test_an_anonymous_caller_cannot_price_another_tenants_product(string $name): void
    {
        $response = $this->quote($name, $this->storeA, $this->foreign->id);

        $this->assertSame(403, $response->status(),
            "{$name}: an anonymous caller priced store B's unpublished product through store A's slug. "
            . 'Answer: ' . substr((string) $response->getContent(), 0, 300));

        $this->assertStringNotContainsString('777', (string) $response->getContent(),
            "{$name}: the refusal still carries the foreign product's sale_price.");
    }

    /**
     * (b): the two refusals must be the SAME answer, or the endpoint is still an existence oracle --
     * which is what it was, 200 for a product that exists against 500 for one that does not.
     *
     * @dataProvider routes
     */
    public function test_an_id_no_product_has_is_refused_the_same_way_as_a_foreign_one(string $name): void
    {
        $absent = $this->quote($name, $this->storeA, 999999);
        $foreign = $this->quote($name, $this->storeA, $this->foreign->id);

        $this->assertSame(403, $absent->status(),
            "{$name}: an id no product has answers " . $absent->status() . ', so the id space is still '
            . 'walkable (and an anonymous caller can still raise a 500 at will).');

        $this->assertSame($foreign->status(), $absent->status(),
            "{$name}: a foreign product and an absent one get different answers, so the endpoint still "
            . 'says which ids exist.');
    }

    /**
     * A SHOPPER IS NOT A LICENCE EITHER, and this is the case a customer-token probe alone would
     * miss: the handler's `auth('customers')` branch reads the price the same way.
     *
     * @dataProvider routes
     */
    public function test_a_shopper_of_the_other_store_cannot_price_their_own_stores_product_through_this_shop(string $name): void
    {
        $shopperOfB = $this->shopperOf($this->storeB, $this->ownerB);

        $response = $this->asAShopper($shopperOfB)->quote($name, $this->storeA, $this->foreign->id);

        $this->assertSame(403, $response->status(),
            "{$name}: a signed-in shopper of store B priced store B's product through store A's slug: "
            . substr((string) $response->getContent(), 0, 300));
    }

    /**
     * @dataProvider routes
     */
    public function test_a_merchant_session_cannot_price_another_tenants_product(string $name): void
    {
        $response = $this->actingAs($this->ownerA->fresh())->quote($name, $this->storeA, $this->foreign->id);

        $this->assertSame(403, $response->status(),
            "{$name}: a signed-in merchant priced another tenant's product: "
            . substr((string) $response->getContent(), 0, 300));
    }

    /**
     * `P1-SEC-68`'s rule, pinned: the SHAPE decides, not whose request it is.
     *
     * @dataProvider routes
     */
    public function test_the_platform_operator_is_not_exempt(string $name): void
    {
        $operator = $this->makePlatformAdmin();

        $response = $this->actingAs($operator->fresh())->quote($name, $this->storeA, $this->foreign->id);

        $this->assertSame(403, $response->status(),
            "{$name}: the operator is exempt from this rule. That is a decision, not an accident -- if it "
            . 'is wanted, change this case and say why. ' . substr((string) $response->getContent(), 0, 300));
    }

    /**
     * THE BOUNDARY OF THIS FIX, PINNED SO IT CANNOT MOVE SILENTLY -- and the reason is MEASURED
     * rather than argued, which is what decided it.
     *
     * The rule is store membership, not publication: a product of the slug's OWN store is quoted
     * even with `status = 0`, so an anonymous caller can still learn an unpublished price of the
     * shop they are browsing, by walking ids within it. That is a visibility question about one
     * tenant's own data and not the cross-tenant one this finding is about, and it is deliberately
     * NOT closed here, because closing it would break the module:
     *
     *   `Workdo\BoostSales\app\Http\Providers\ViewComposer` offers the popup's products as
     *   `Product::whereIn('id', $boost_sale_product_id)->where('store_id', $store->id)
     *   ->where('variant_product', 0)->get()` -- with NO `status` predicate (FrequentlyProduct's
     *   composer is the same). So the module's own popup can display a `status = 0` product, and a
     *   guard demanding `status = 1` would refuse a quote for a product the shop is showing. That is
     *   the live-UI regression `LotterySettingProductOwnershipGuard` had to be corrected for.
     *
     * `ModuleCartWriteGuard`, the already-merged sibling on the cart half of the same two handlers,
     * draws the line in the same place for the same reason. The storefront's own catalogue reads DO
     * carry `where('status', 1)` (`HomeController`, and `CUST-003` records the typeahead case), so
     * the residual is real; it is recorded under `P1-SEC-102` and is a product decision about what a
     * shop's own popup may offer, not a tenancy hole.
     *
     * @dataProvider routes
     */
    public function test_the_rule_is_store_membership_and_not_publication_status(string $name): void
    {
        $unpublishedButOurs = Product::forceCreate([
            'name' => 'Our Own Hidden Product', 'slug' => 'ours-hidden-' . bin2hex(random_bytes(4)),
            'store_id' => $this->storeA->id, 'created_by' => $this->ownerA->id,
            'track_stock' => 0, 'sale_price' => 44.0, 'price' => 50.0, 'status' => 0,
        ]);

        $response = $this->quote($name, $this->storeA, $unpublishedButOurs->id);

        $this->assertSame(200, $response->status(),
            "{$name}: a product of the slug's OWN store is now refused for its `status`. If that is wanted, it is a "
            . "product decision and the module's own view composer must stop offering status-0 products first -- "
            . 'otherwise the popup shows a product the quote endpoint refuses. ' . substr((string) $response->getContent(), 0, 200));

        $this->assertSame(44.0, (float) $response->json('subtotal'),
            "{$name}: the own-store quote answered, but not with that product's price.");
    }

    /**
     * THE GUARD IS REALLY ON THE ROUTE, by both halves of the question
     * `RouteCensusGateTest::test_the_guard_is_really_on_every_route_it_is_supposed_to_protect` asks:
     * the middleware is gathered for the route, and the guard has a rule for it.
     *
     * @dataProvider routes
     */
    public function test_the_guard_is_gathered_for_this_route_and_names_it(string $name): void
    {
        $route = Route::getRoutes()->getByName($name);

        $this->assertNotNull($route, "{$name}: no such route.");

        $this->assertContains(\App\Http\Middleware\ModuleStorefrontInputGuard::class,
            app('router')->gatherRouteMiddleware($route),
            "{$name}: the guard is not in this route's middleware, so the rule below protects nothing.");

        $this->assertContains($name, \App\Http\Middleware\ModuleStorefrontInputGuard::ROUTE_NAMES,
            "{$name}: the guard runs on this route but has no rule for it, which protects nothing either.");
    }

    /** @return array<string,array{0:string}> */
    public static function routes(): array
    {
        $out = [];

        foreach (array_keys(self::ROUTES) as $name) {
            $out[$name] = [$name];
        }

        return $out;
    }
}
