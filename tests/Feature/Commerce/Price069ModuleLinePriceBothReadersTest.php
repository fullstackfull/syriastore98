<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Facades\ModuleFacade as Module;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use App\Models\AddOnManager;

/**
 * `P4-F069` — THE MODULE-PRICING REWRITE IS ASSERTED IN BOTH BASKET READERS, AND NOWHERE ELSE WAS.
 * =================================================================================================
 *
 * THE FINDING, verbatim: *"`ProductPricing` and `WholesaleProduct` rewrite the cart line price in
 * both readers with zero test coverage."* Its disposition records that the remedy can only be a
 * TEST — the engines are vendored — and that the test must satisfy the premise
 * `PricingModulePremiseTest` establishes, because a module gate answers `redirect()->route(...)` at
 * **HTTP 200** and a status assertion photographs the dashboard as the screen.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO READERS, AND WHY THIS FILE EXISTS RATHER THAN LEANING ON THE SIBLINGS
 * -------------------------------------------------------------------------------------------------
 * The cart line price is rewritten in TWO copy-pasted readers, which the codebase calls twins:
 *
 *   - **`Api\ApiController::cart_list()`** — the SIGNED-IN reader, `POST /api/{slug}/cart-list`.
 *     `Price002WholesaleTierLayerMeasurementTest` and `PricingModulePremiseTest` already drive THIS
 *     reader (wholesale tier, and a `buy_x_get_x` `ProductPricing` rule respectively), so its
 *     coverage is re-asserted here rather than claimed new.
 *
 *   - **`App\Models\Cart::cart_list_cookie()`** — the GUEST reader, reached by a guest through
 *     `POST /{storeSlug}/cart-list-sidebar` (`CartController::cart_list_sidebar()`'s
 *     `auth('customers')->guest()` arm). **No test anywhere drove the module arms of this reader.**
 *     `StorefrontGuestStaleCartLineTest` drives `cart_list_cookie()` but states, by name, that it
 *     exercises *"the NON-MODULE arm — the one that runs when no WorkDo module is loaded, which is
 *     every test run"*. That is precisely the gap `P4-F069` names, and it is this file's reason to
 *     exist.
 *
 * -------------------------------------------------------------------------------------------------
 * THE GUEST READER'S MODULE GATE RESOLVES DIFFERENTLY FROM A DIRECT CALL, SO THE ROUTE IS DRIVEN
 * -------------------------------------------------------------------------------------------------
 * `module_is_active()` has two paths (`app/Helper/helper.php`). On a route carrying `{slug}` or
 * `{storeSlug}` it resolves the store's owner and asks whether `plans.modules` lists the module; with
 * NO such route parameter it falls through to `Auth::check()` / `ActivatedModule()`. A guest has no
 * `Auth::check()`, so calling `cart_list_cookie()` directly from a test body — the way
 * `StorefrontGuestStaleCartLineTest` does — takes the no-slug branch and answers FALSE, and the
 * module arm is never entered. That is exactly why that sibling only ever measured the non-module
 * arm. To reach the module arm as a real guest does, this file drives the HTTP
 * `{storeSlug}/cart-list-sidebar` route, where the route parameter forces the `plans.modules` path —
 * the same switch `tenant()` sets for the signed-in route.
 *
 * -------------------------------------------------------------------------------------------------
 * EACH CASE PROVES THE MODULE ARM FIRED, THEN ASSERTS THE REWRITTEN FIGURE
 * -------------------------------------------------------------------------------------------------
 * The hazard the register row names — *"a module-pricing test built without those premises is worse
 * than none"* — is that the gate is shut, the module arm is skipped, and the test measures the
 * product's OWN arithmetic while reporting it as the module's. Two independent guards against it:
 *
 *   1. **`DB::listen` proves the module's table was queried during the request** (`wholesale_products`
 *      / `product_pricing_rules`). Without the gate open, neither is touched.
 *   2. **The asserted figure is DISTINCT from the non-module figure.** A wholesale tier of 5 x 60.00
 *      = 300.00 is not the 5 x 80.00 = 400.00 the non-module arm would charge; a `ProductPricing`
 *      25.00-off rule over two 100.00 units = 150.00 is not the 200.00 the non-module arm charges.
 *      Each assertion names the non-module figure it is NOT, so a shut gate reddens the case.
 *
 * The module loads by the recipe `PricingModulePremiseTest::test_premise_5_the_module_really_loads_and_that_is_the_recipe` names and
 * `Price002WholesaleTierLayerMeasurementTest` uses: the `add_on_managers` row controls REACHABILITY
 * and `PackageServiceProvider::loadAddons()` controls LOADING, and the module's own migration builds
 * its table because `RefreshDatabase` runs before the addon is loaded. No vendored file is edited by
 * this test; the mutation bite-test in `docs`/the report changes only host reader lines.
 *
 * @see \Tests\Feature\Commerce\PricingModulePremiseTest          the five-leg premise
 * @see \Tests\Feature\Commerce\Price002WholesaleTierLayerMeasurementTest  the loading recipe + signed-in wholesale
 */
final class Price069ModuleLinePriceBothReadersTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const LIST_PRICE = 100.00;

    /*
    |--------------------------------------------------------------------------
    | fixture — modelled on Price002WholesaleTierLayerMeasurementTest
    |--------------------------------------------------------------------------
    */

    /**
     * A merchant, store and plan whose `modules` column is the switch `module_is_active()` reads on
     * a storefront `{slug}` / `{storeSlug}` route.
     *
     * @return array{0: \App\Models\User, 1: \App\Models\Store}
     */
    private function tenant(string $planModules): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'p069-' . uniqid(), 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
            'shipping_method' => 'off', 'modules' => $planModules,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $n => $v) {
            DB::table('settings')->insert(['name' => $n, 'value' => $v, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now()]);
        }
        (new \App\Models\Setting)->flushCache();

        return [$merchant, $store];
    }

    /**
     * Register and load `WholesaleProduct`, exactly as the sibling does: the row is reachability and
     * `loadAddons()` is loading. The module's own migration builds `wholesale_products`.
     */
    private function loadWholesaleProduct(): void
    {
        AddOnManager::create([
            'module' => 'WholesaleProduct', 'name' => 'WholesaleProduct',
            'monthly_price' => 0, 'yearly_price' => 0, 'is_enable' => 1,
            'package_name' => 'wholesale-product',
        ]);
        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        (new \ReflectionMethod($provider, 'loadAddons'))->invoke($provider, ['WholesaleProduct']);

        $migration = require base_path(
            'packages/workdo/WholesaleProduct/src/database/migrations/'
            . '2024_04_19_121859_create_wholesale_products_table.php'
        );
        $migration->up();

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('wholesale_products'),
            'premise: the WholesaleProduct migration built its table, so the tier figure is read '
            . 'through the shipped schema');
        $this->assertTrue(class_exists('Workdo\\WholesaleProduct\\app\\Models\\WholesaleProduct'),
            'premise: the vendored engine class resolved, so the reader can price through it rather '
            . 'than answering HTTP 500');
    }

    /**
     * Register and load `ProductPricing`, the recipe in `PricingModulePremiseTest`'s BOGO case: row,
     * `loadAddons()`, the module's own migration, and the `all_rules_condition` setting without which
     * the engine's outer switch defaults to `none` and NOTHING applies (a fourth wrong-reason path).
     */
    private function loadProductPricing($merchant, $store): void
    {
        AddOnManager::create([
            'module' => 'ProductPricing', 'name' => 'ProductPricing',
            'monthly_price' => 0, 'yearly_price' => 0, 'is_enable' => 1,
            'package_name' => 'product-pricing',
        ]);
        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        (new \ReflectionMethod($provider, 'loadAddons'))->invoke($provider, ['ProductPricing']);

        $migration = require base_path(
            'packages/workdo/ProductPricing/src/database/migrations/'
            . '2024_05_29_065901_create_product_pricing_rules_table.php'
        );
        $migration->up();

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('product_pricing_rules'),
            'premise: the ProductPricing migration built its table');
        $this->assertTrue(class_exists('Workdo\\ProductPricing\\app\\Models\\ProductPricingRule'),
            'premise: the vendored ProductPricingRule class resolved');

        DB::table('settings')->insert([
            'name' => 'all_rules_condition', 'value' => 'apply_first_rule',
            'created_by' => $merchant->id, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\Setting)->flushCache();
    }

    private function product($store, array $overrides = []): Product
    {
        return Product::forceCreate($overrides + [
            'name' => 'p069', 'slug' => 'p069-' . uniqid(),
            'price' => self::LIST_PRICE, 'sale_price' => self::LIST_PRICE,
            'product_stock' => 500, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    /** A quantity-break row, `PRICE-002`'s tier mechanism as the module models it. */
    private function tier(Product $product, $store, int $minQty, int $maxQty, float $perUnit): void
    {
        DB::table('wholesale_products')->insert([
            'product_id' => $product->id, 'min_qty' => $minQty, 'max_qty' => $maxQty,
            'per_product_price' => $perUnit, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A `simple_pricing` fixed-discount rule that disregards all others. */
    private function fixedDiscountRule(Product $product, $merchant, $store, float $discount): void
    {
        DB::table('product_pricing_rules')->insert([
            'pricing_method' => 'simple_pricing',
            'rule_status' => 'apply_this_rule_and_disregard_other_rules',
            'field_json' => json_encode([[
                'discount_type' => 'fixed_discount', 'discount_value' => $discount,
            ]]),
            'product_json' => json_encode([]),
            'conditions' => json_encode([]),
            'created_by' => $merchant->id, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Cache::flush();
    }

    private function shopper($store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'P', 'last_name' => '069', 'email' => 'p069-' . uniqid() . '@e.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);
    }

    /** A signed-in shopper's basket line: keyed on `customer_id`, no cookie. */
    private function signedInBasket($store, Customer $customer, Product $product, int $qty): void
    {
        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => $qty, 'price' => $product->sale_price ?? $product->price,
            'store_id' => $store->id,
        ]);
        (new Cart)->flushCache();
    }

    /** A guest's basket line: `customer_id = 0`, identity is the `cookie_session_id`. */
    private function guestBasket(string $sid, $store, Product $product, int $qty): void
    {
        Cart::forceCreate([
            'customer_id' => 0, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => $qty, 'price' => $product->sale_price ?? $product->price,
            'store_id' => $store->id, 'cookie_session_id' => $sid,
        ]);
        (new Cart)->flushCache();
    }

    /**
     * Drive the SIGNED-IN reader over its real route and return the full data envelope.
     * `ApiResponser::error()` answers 200 with status 0, so the body is checked, not only the code.
     *
     * @return array<string, mixed>
     */
    private function signedInReader($store, Customer $customer): array
    {
        $token = $customer->createToken('p069')->plainTextToken;

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $store->slug . '/cart-list', ['customer_id' => $customer->id]);

        $this->assertSame(200, $response->status(),
            'premise: the signed-in reader answered 200. Body: ' . $response->getContent());

        $data = (array) ($response->json('data') ?? []);
        $this->assertNotSame([], $data, 'premise: the reader returned a data envelope. Body: '
            . $response->getContent());

        return $data;
    }

    /**
     * Drive the GUEST reader over its real route. `CartController::cart_list_sidebar()` does NOT pass
     * the basket through — it returns `status`, `cart_total_product` and `sub_total` (the line
     * figure, `data->final_price`) plus rendered HTML — so this returns that envelope.
     *
     * `withCookie` and NOT `withUnencryptedCookie`, as `StorefrontGuestStaleCartLineTest` measured:
     * the wrong one silently empties the basket and every assertion reads 0.
     *
     * @return array<string, mixed>
     */
    private function guestReaderSidebar($store, string $sid): array
    {
        $response = $this->withCookie('cart', $sid)
            ->post('/' . $store->slug . '/cart-list-sidebar', ['slug' => $store->slug]);

        $this->assertSame(200, $response->status(),
            'premise: the guest sidebar answered 200. Body: ' . $response->getContent());

        return (array) ($response->json() ?? []);
    }

    /*
    |--------------------------------------------------------------------------
    | WholesaleProduct — a quantity tier rewrites the line price
    |--------------------------------------------------------------------------
    */

    public function test_wholesale_tier_rewrites_the_line_price_in_the_signed_in_reader(): void
    {
        [, $store] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct();

        $product = $this->product($store, ['sale_price' => 80.00]);
        $this->tier($product, $store, 5, 100, 60.00);

        $shopper = $this->shopper($store);
        $this->signedInBasket($store, $shopper, $product, 5);

        $engineAnswered = false;
        DB::listen(function ($q) use (&$engineAnswered) {
            if (str_contains($q->sql, 'wholesale_products')) {
                $engineAnswered = true;
            }
        });

        $data = $this->signedInReader($store, $shopper);

        $this->assertTrue($engineAnswered,
            'premise: the price-list engine did not read `wholesale_products`, so the module arm was '
            . 'never entered and this case would be measuring the product\'s own arithmetic');

        $this->assertSame(300.0, round((float) ($data['total_sub_price'] ?? -1), 2), sprintf(
            '5 units x 60.00 tier = 300.00 through the SIGNED-IN reader. 400.00 would be the '
            . 'non-module arm (5 x 80.00 sale price), which means the tier rewrite never reached the '
            . 'line. Payload: %s', json_encode($data)
        ));
    }

    public function test_wholesale_tier_rewrites_the_line_price_in_the_guest_reader(): void
    {
        [, $store] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct();

        $product = $this->product($store, ['sale_price' => 80.00]);
        $this->tier($product, $store, 5, 100, 60.00);

        $sid = 'p069-guest-' . uniqid();
        $this->guestBasket($sid, $store, $product, 5);

        $engineAnswered = false;
        DB::listen(function ($q) use (&$engineAnswered) {
            if (str_contains($q->sql, 'wholesale_products')) {
                $engineAnswered = true;
            }
        });

        $sidebar = $this->guestReaderSidebar($store, $sid);

        $this->assertTrue($engineAnswered,
            'premise: the GUEST reader never read `wholesale_products`. On a `{storeSlug}` route '
            . '`module_is_active()` reads `plans.modules`; if that gate were shut the reader would '
            . 'take the non-module arm and this case would measure the wrong code.');

        $this->assertSame(1, (int) ($sidebar['cart_total_product'] ?? 0),
            'premise: the guest basket priced exactly one line');

        $this->assertSame(300.0, round((float) ($sidebar['sub_total'] ?? -1), 2), sprintf(
            '5 units x 60.00 tier = 300.00 through the GUEST reader (`Cart::cart_list_cookie()`\'s '
            . '`data->final_price`). 400.00 would be the non-module arm (5 x 80.00). This is the '
            . 'reader `P4-F069` names that no test drove. Payload: %s', json_encode($sidebar)
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | ProductPricing — a rule rewrites the line price
    |--------------------------------------------------------------------------
    */

    public function test_product_pricing_rule_rewrites_the_line_price_in_the_signed_in_reader(): void
    {
        [$merchant, $store] = $this->tenant('ProductPricing');
        $this->loadProductPricing($merchant, $store);

        $product = $this->product($store); // price 100, sale_price 100
        $this->fixedDiscountRule($product, $merchant, $store, 25.00);

        $shopper = $this->shopper($store);
        $this->signedInBasket($store, $shopper, $product, 2);

        $engineAnswered = false;
        DB::listen(function ($q) use (&$engineAnswered) {
            if (str_contains($q->sql, 'product_pricing_rules')) {
                $engineAnswered = true;
            }
        });

        $data = $this->signedInReader($store, $shopper);

        $this->assertTrue($engineAnswered,
            'premise: the ProductPricing engine did not read `product_pricing_rules`');

        $line = ($data['product_list'][0] ?? []);
        $this->assertSame(150.0, round((float) ($line['sale_price'] ?? -1), 2), sprintf(
            '2 x 100.00 less a 25.00-per-unit fixed discount = 150.00, written onto the line as '
            . '`sale_price` by `productPricingApply()` in the SIGNED-IN reader. 200.00 means the '
            . 'rewrite never landed. Line: %s', json_encode($line)
        ));
        $this->assertSame(50.0, round((float) ($data['product_discount_price'] ?? -1), 2),
            'the discount the rule recorded is 2 x 25.00 = 50.00');
        $this->assertSame(150.0, round((float) ($data['total_final_price'] ?? -1), 2),
            'the pre-coupon subtotal carries the rewritten line price');
    }

    public function test_product_pricing_rule_rewrites_the_line_price_in_the_guest_reader(): void
    {
        [$merchant, $store] = $this->tenant('ProductPricing');
        $this->loadProductPricing($merchant, $store);

        $product = $this->product($store); // price 100, sale_price 100
        $this->fixedDiscountRule($product, $merchant, $store, 25.00);

        $sid = 'p069-guest-' . uniqid();
        $this->guestBasket($sid, $store, $product, 2);

        $engineAnswered = false;
        DB::listen(function ($q) use (&$engineAnswered) {
            if (str_contains($q->sql, 'product_pricing_rules')) {
                $engineAnswered = true;
            }
        });

        $sidebar = $this->guestReaderSidebar($store, $sid);

        $this->assertTrue($engineAnswered,
            'premise: the GUEST reader never read `product_pricing_rules`, so the ProductPricing arm '
            . 'of `Cart::cart_list_cookie()` was not entered');

        $this->assertSame(1, (int) ($sidebar['cart_total_product'] ?? 0),
            'premise: the guest basket priced exactly one line');

        $this->assertSame(150.0, round((float) ($sidebar['sub_total'] ?? -1), 2), sprintf(
            '2 x 100.00 less 25.00/unit = 150.00 through the GUEST reader. 200.00 would be the '
            . 'non-module arm, which means `productPricingApply()` never rewrote the line. This is '
            . 'the reader `P4-F069` names that no test drove. Payload: %s', json_encode($sidebar)
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | premise — the module is reachable but the suite is otherwise blind to it
    |--------------------------------------------------------------------------
    */

    /**
     * Both named modules exist on disk, which is `Module::has()` true with ZERO activation rows —
     * so a premise keyed on `has()` would read "present" against a suite that reaches none of their
     * code. Stated here so the cases above cannot be read as resting on the filesystem alone.
     */
    public function test_premise_both_modules_are_present_on_disk_but_that_alone_proves_nothing(): void
    {
        $this->assertSame(0, DB::table('add_on_managers')->count(),
            'premise of the premise: the activation table starts empty');

        foreach (['WholesaleProduct', 'ProductPricing'] as $name) {
            $this->assertTrue(Module::has($name),
                "`Module::has('{$name}')` reads the filesystem and is true with no activation row; "
                . 'the cases above open the gate with a plan column AND load the engine, which is '
                . 'what actually reaches the rewrite');
        }
    }
}
