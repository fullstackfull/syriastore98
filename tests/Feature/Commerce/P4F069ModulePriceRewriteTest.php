<?php

namespace Tests\Feature\Commerce;

use App\Models\AddOnManager;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Facades\ModuleFacade as Module;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P4-F069` / `P04-P2-03` — THE VENDORED `ProductPricing` MODULE REWRITES THE CART LINE PRICE IN
 * BOTH BASKET READERS, AND NOTHING EXERCISED IT.
 * =================================================================================================
 *
 * The finding, verbatim: *"`ProductPricing` and `WholesaleProduct` rewrite the cart line price in
 * both readers with zero test coverage."* `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `P04-P2-03`
 * row disposed of it as OPEN on 2026-12-01 and its `Next action` has since read *"`P4-F069`'s
 * arithmetic — a test somebody must write, and the only item left on this row."* This is that test.
 * The module is VENDORED, so the remedy can only ever be coverage: nothing here changes a price.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY IT WAS RECORDED AS OPEN RATHER THAN ATTEMPTED, AND WHAT THAT COSTS THIS FILE
 * -------------------------------------------------------------------------------------------------
 *
 * The row's own words: *"a module-pricing test built without those premises is worse than none: it
 * would report coverage of a price rewrite it never reached."* `ProductPricing` is not in
 * `PackageServiceProvider::register()`'s `$staticAddons`, so it does not load at all unless a test
 * inserts an `add_on_managers` row — and `CLAUDE.md` records that the row controls REACHABILITY
 * separately from loading: `ActivatedModule()` intersects the owner's activations with
 * `Module::getByStatus(1)`, so with that table empty every gate answers
 * `redirect()->route('dashboard')` — **HTTP 200 on the dashboard, which a status assertion
 * photographs as the screen.**
 *
 * FIVE PREMISES HAVE TO HOLD AT ONCE before either reader reaches the vendored method, and a test
 * that satisfies four of them silently exercises the module-ABSENT arm:
 *
 *   1. `Module::has('ProductPricing')` — the provider has to have loaded the package.
 *   2. `$module->isEnabled()` — i.e. the `add_on_managers` row, `is_enable = 1`.
 *   3. `module_is_active()` resolves its store from `request()->route('storeSlug')` or `('slug')`,
 *      so the reader must be driven **over HTTP on a route that carries the slug**. From a test
 *      body with nobody signed in the same helper returns false while the row count, `has`,
 *      `isEnabled` and `getByStatus` all read true — `CLAUDE.md`'s own warning.
 *   4. The STORE OWNER'S PLAN must name the module: both readers re-ask
 *      `strpos($plan->modules, 'ProductPricing') !== false` INSIDE the `module_is_active()` branch,
 *      which is a second, independent gate on the same question.
 *   5. `count($productPricingRules) != 0` and the line's `variant_id` must be 0.
 *
 * Each is asserted as a premise here, and {@see test_with_the_module_absent_both_readers_charge_the_legacy_price}
 * is the control: it shows the SAME fixture charging the untouched price, so a passing arithmetic
 * case cannot be the module-absent arm wearing the module's name.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS PINNED, AND WHAT IS DELIBERATELY NOT
 * -------------------------------------------------------------------------------------------------
 *
 * PINNED: that the rewrite REACHES the charge in both readers, and the figure it produces on one
 * named configuration (`simple_pricing` + `apply_this_rule_and_disregard_other_rules` +
 * `fixed_discount`). Both readers are driven on the same fixture and asserted to agree, which is
 * `J18`'s *"the same basket must produce the same financial result across every supported checkout
 * and payment path"* applied to the one surface a vendored module can break it on.
 *
 * NOT PINNED: the module's other pricing methods (`buy_x_get_y`, quantity tiers, the other
 * `all_rules_condition` arms). Those are vendored behaviour this file does not endorse by
 * measuring, and the finding is about COVERAGE OF THE REWRITE PATH, not about auditing a vendor's
 * discount matrix. Nothing here edits `packages/workdo/`.
 */
final class P4F069ModulePriceRewriteTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const LIST_PRICE = 100.00;

    private const SALE_PRICE = 80.00;

    /** The vendored rule's `fixed_discount` value, per unit. */
    private const RULE_DISCOUNT = 15.00;

    /* ------------------------------------------------------------------ fixture */

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
    private function tenant(string $planModules = 'ProductPricing'): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'f069-' . uniqid(), 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
            'shipping_method' => 'off', 'modules' => $planModules,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        /* `all_rules_condition` is the setting the vendored method switches on; without it the
           method's own `?? 'none'` default reaches no arm and the rule is inert while every other
           premise holds. The stock settings are the cart readers' own. */
        $settings = [
            'all_rules_condition' => 'apply_first_rule',
            'stock_management' => 'on',
            'out_of_stock_threshold' => '0',
            'notification' => '[]',
        ];

        foreach ($settings as $name => $value) {
            DB::table('settings')->insert(['name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now()]);
        }
        (new \App\Models\Setting)->flushCache();

        return [$merchant, $store];
    }

    /**
     * Load and ENABLE the vendored module, which is premises 1 and 2.
     *
     * `Cache::flush()` before `loadAddons()`: `Module::find()` is `Cache::rememberForever`, so a
     * row inserted after something has already asked changes nothing anything reads — the trap
     * `CLAUDE.md` records for `satisfyUpdaterGate()`.
     */
    private function loadProductPricing(): void
    {
        AddOnManager::create([
            'module' => 'ProductPricing', 'name' => 'ProductPricing',
            'monthly_price' => 0, 'yearly_price' => 0, 'is_enable' => 1,
            'package_name' => 'product-pricing',
        ]);
        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->invoke($provider, ['ProductPricing']);

        $migration = require base_path(
            'packages/workdo/ProductPricing/src/database/migrations/'
            . '2024_05_29_065901_create_product_pricing_rules_table.php'
        );
        $migration->up();
    }

    private function product($store): Product
    {
        return Product::forceCreate([
            'name' => 'f069', 'slug' => 'f069-' . uniqid(),
            'price' => self::LIST_PRICE, 'sale_price' => self::SALE_PRICE,
            'product_stock' => 500, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    /**
     * The ONE named configuration this file measures: a simple-pricing rule that disregards the
     * others and takes a fixed amount off each unit.
     *
     * `product_json` and `conditions` are left empty on purpose — both are filters that can only
     * TURN THE RULE OFF (`$product_json_check` / `$condition_json_check`), so an empty pair is the
     * configuration in which the rewrite is reached, which is what the finding is about.
     */
    private function pricingRule($store, string $discountType = 'fixed_discount'): void
    {
        DB::table('product_pricing_rules')->insert([
            'pricing_method' => 'simple_pricing',
            'quantity_type' => null,
            'field_json' => json_encode([[
                'discount_type' => $discountType,
                'discount_value' => self::RULE_DISCOUNT,
            ]]),
            'product_json' => '',
            'product_get_json' => '',
            'conditions' => '',
            'rule_status' => 'apply_this_rule_and_disregard_other_rules',
            'created_by' => $store->created_by,
            'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function shopperWithBasket($store, Product $product, int $qty = 1): Customer
    {
        $shopper = Customer::forceCreate([
            'first_name' => 'F', 'last_name' => '069', 'email' => 'f069-' . uniqid() . '@e.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        Cart::forceCreate([
            'customer_id' => $shopper->id,
            'product_id' => $product->id, 'variant_id' => 0, 'qty' => $qty,
            'price' => self::SALE_PRICE, 'store_id' => $store->id,
        ]);

        return $shopper;
    }

    /** The APP reader: `Api\ApiController::cart_list()`, over the route that carries the slug. */
    private function appReader($store, Customer $shopper): array
    {
        $token = $shopper->createToken('f069')->plainTextToken;

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $store->slug . '/cart-list', ['customer_id' => $shopper->id]);

        $this->assertSame(200, $response->status(),
            'premise: the app cart reader answered ' . $response->status() . '. Body: '
            . $response->getContent());

        $envelope = (array) ($response->json('data') ?? []);
        $line = (array) (($response->json('data.product_list') ?? [])[0] ?? []);

        $this->assertNotSame([], $line,
            'premise: the app reader returned no cart line. Body: ' . $response->getContent());

        return ['envelope' => $envelope, 'line' => $line];
    }

    /**
     * The WEB reader: `Cart::cart_list_cookie()`, reached through the storefront sidebar route on
     * its GUEST arm — `CartController::cart_list_sidebar()` branches on
     * `auth('customers')->guest()`, and the cookie arm is the one that reaches `Cart.php`'s copy of
     * the `ProductPricing` branch. The signed-in arm delegates to `Api\ApiController::cart_list()`,
     * i.e. the reader the case above already drives, so driving it here would measure one reader
     * twice and report it as two.
     *
     * THE FIGURE IS READ OUT OF THE RENDERED HTML, and that is the route's only answer: this
     * handler sets `$return['sub_total'] = 0` and never fills it, publishing the money solely
     * inside `$return['html']`. The hidden `#subtotal` input is not decoration — it is the value
     * the storefront's own JavaScript reads as the basket subtotal — so it is the charge-facing
     * figure, not a label. Asserted with a tight pattern and a premise that it was found at all,
     * because a regex that matches nothing would otherwise read as 0.00.
     */
    private function webReaderSubtotal($store, Product $product): float
    {
        /* THE GUEST ARM HAS TO BE THE GUEST ARM, and a preceding API call in the same case puts a
           customer in the `customers` guard: `custom.auth` logs a token's owner into the guard
           matching its tokenable class, and that login outlives the request inside one test. With
           it still in place `product_cartlist()` takes its `customer_id` branch, queues no `cart`
           cookie at all, and the sidebar then delegates to the API reader -- i.e. this method would
           silently measure the OTHER reader twice. Measured: that is exactly what happened on the
           first run. */
        auth('customers')->logout();

        $this->assertTrue(auth('customers')->guest(),
            'premise: a customer is still signed in, so the sidebar would take the signed-in arm '
            . 'and this method would measure the app reader a second time rather than the web one.');

        $add = $this->post('/' . $store->slug . '/product_cart', [
            'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
        ]);

        $this->assertSame(200, $add->status(),
            'premise: the storefront cart endpoint answered ' . $add->status() . '.');

        $cookie = $add->getCookie('cart')?->getValue();

        $this->assertIsString($cookie,
            'premise: the cart endpoint minted no `cart` cookie, so there is no guest basket and '
            . 'the sidebar would take the signed-in arm.');

        /* A FORM POST, NOT `postJson`, AND THAT IS NOT A STYLE CHOICE -- it is a fifth cookie
           hypothesis beyond the four `CommerceJourneyTest`'s `GAP-345` note records. Laravel's
           `json()` helper prepares cookies with `prepareCookiesForJsonRequest()`, which merges the
           default cookies RAW; only `prepareCookiesForRequest()` encrypts them and prepends the
           `CookieValuePrefix` that `EncryptCookies` validates. So `postJson()->withCookie('cart')`
           sends a value the middleware DISCARDS -- indistinguishable from an empty basket, which is
           exactly what this measured on its first run: `cart_total_product: 0` beside a `carts` row
           whose `cookie_session_id` was the very value being sent. */
        $response = $this->withCookie('cart', $cookie)
            ->post('/' . $store->slug . '/cart-list-sidebar', []);

        $this->assertSame(200, $response->status(),
            'premise: the storefront sidebar reader answered ' . $response->status() . '. Body: '
            . $response->getContent());

        $this->assertSame(1, (int) ($response->json('cart_total_product') ?? 0),
            'premise: the guest basket read back EMPTY, so any figure below would be 0.00 for want '
            . 'of a basket rather than for want of the module. Body: ' . $response->getContent());

        /* `checkout_html_2` and not `html`: this handler sets `$return['sub_total'] = 0` and never
           fills it, and of its three rendered fragments only the checkout one carries the hidden
           `#subtotal` input -- the value the storefront's own script reads as the basket subtotal,
           i.e. the charge-facing figure rather than a label. Measured, not guessed: the sidebar
           fragment prints a formatted string and no input at all. */
        $html = (string) ($response->json('checkout_html_2') ?? '');

        $this->assertMatchesRegularExpression('~id="subtotal"~', $html,
            'premise: the sidebar markup carries no `#subtotal` input, so the figure this case '
            . 'reads does not exist and a 0.00 would be the regex failing rather than the price. '
            . 'Body: ' . $response->getContent());

        preg_match('~value="([0-9.]+)"\s+id="subtotal"~', $html, $m);

        $this->assertNotEmpty($m, 'premise: the `#subtotal` input carries no numeric value.');

        return (float) $m[1];
    }

    /* ------------------------------------------------------------------ premises */

    /**
     * PREMISES 1, 2, 4 AND 5, each asserted separately, because four of the five can hold while
     * the fifth silently sends the reader down the module-absent arm.
     */
    public function test_premise_every_gate_the_rewrite_sits_behind_is_satisfied(): void
    {
        [$merchant, $store] = $this->tenant();
        $this->loadProductPricing();
        $product = $this->product($store);
        $this->pricingRule($store);

        $this->assertTrue(Module::has('ProductPricing'),
            'premise 1: the package did not load, so no reader can reach the vendored method and '
            . 'every arithmetic assertion in this file would be measuring the host engine.');
        $this->assertTrue(Module::find('ProductPricing')->isEnabled(),
            'premise 2: the `add_on_managers` row does not enable the module.');

        $plan = DB::table('plans')->where('id', $merchant->fresh()->plan_id)->first();
        $this->assertNotNull($plan, 'premise 4: the store owner has no plan row.');
        $this->assertNotFalse(strpos((string) $plan->modules, 'ProductPricing'),
            'premise 4: the plan does not name the module, and BOTH readers re-ask this inside the '
            . '`module_is_active()` branch -- a second, independent gate on the same question.');

        $this->assertSame(1, DB::table('product_pricing_rules')->where('store_id', $store->id)->count(),
            'premise 5: no rule row, and both readers check `count($productPricingRules) != 0`.');
        $this->assertSame(0, (int) $product->variant_product,
            'premise 5: the arm is reached only for a line whose `variant_id` is 0.');
    }

    /* ------------------------------------------------------------------ the rewrite */

    /**
     * THE APP READER'S ARITHMETIC. `Api\ApiController::cart_list()` publishes the rewritten figure
     * as the line's `sale_price`, which is what the shipped Flutter app renders and what the order
     * writer freezes into `orders.product_json`.
     */
    public function test_the_app_reader_charges_the_modules_rewritten_price(): void
    {
        [, $store] = $this->tenant();
        $this->loadProductPricing();
        $product = $this->product($store);
        $this->pricingRule($store);
        $shopper = $this->shopperWithBasket($store, $product);

        $read = $this->appReader($store, $shopper);
        $line = $read['line'];

        $this->assertSame(self::SALE_PRICE - self::RULE_DISCOUNT, (float) $read['envelope']['final_price'],
            'the vendored `ProductPricing` rule did not reach the CHARGE. `data.final_price` is '
            . 'what the shopper owes for the basket, so this is the assertion the finding is '
            . 'about -- either the rewrite is no longer applied, or one of the five premises '
            . 'stopped holding, and the premise case says which.');
        $this->assertSame(self::SALE_PRICE - self::RULE_DISCOUNT, (float) $read['envelope']['sub_total'],
            'the basket subtotal did not move with the rule.');
        $this->assertSame(self::RULE_DISCOUNT, (float) $read['envelope']['product_discount_price'],
            'the module\'s discount is not reported as the basket\'s product discount.');

        /* MEASURED AND PINNED AS AN OBSERVATION, NOT ALLEGED AS A DEFECT: inside ONE envelope the
           module's figure reaches the totals and the LINE's own `final_price` stays at the
           pre-module price, while the line's `sale_price` -- a key this arm stamps and no other
           code path emits -- carries the rewritten one. On this fixture: totals 65.00, line
           `final_price` 80.00, line `sale_price` 65.00. Whether that is intended (a per-unit vs
           line distinction) or a display defect is a question about VENDORED behaviour, and this
           file's charter is coverage of the rewrite, not an audit of the vendor's envelope. It is
           recorded here so the next reader starts from the measurement instead of from the first
           key they happen to read. */
        $this->assertSame(self::SALE_PRICE, (float) $line['final_price'],
            'the LINE\'s own `final_price` now moves with the module too. That is a CHANGE in the '
            . 'vendored envelope -- re-measure which key each client reads before adjusting this.');

        /* AND THE SIGNATURE, measured rather than assumed: a cart line carries NO `sale_price` key
           at all until this branch adds one (`$cart_array['product_list'][$key]['sale_price']`).
           Its presence is therefore something only the module's arm emits -- a stronger reachability
           proof than a figure, which could coincide. The module-absent cases assert the converse. */
        $this->assertArrayHasKey('sale_price', $line,
            'the module arm no longer stamps its own `sale_price` key, so the figure above cannot '
            . 'be attributed to the module even when it is right.');
    }

    /**
     * THE WEB READER'S ARITHMETIC, on the SAME fixture, and the two are asserted to AGREE.
     *
     * `J18`: *"the same basket must produce the same financial result across every supported
     * checkout and payment path."* Two independent copies of this branch exist (`Cart.php` and
     * `Api\ApiController`), which is exactly the shape `GAP-346` measured diverging once already.
     */
    public function test_the_web_reader_charges_the_same_rewritten_price_as_the_app_reader(): void
    {
        [, $store] = $this->tenant();
        $this->loadProductPricing();
        $product = $this->product($store);
        $this->pricingRule($store);
        $shopper = $this->shopperWithBasket($store, $product);

        $app = $this->appReader($store, $shopper);
        $web = $this->webReaderSubtotal($store, $product);

        $this->assertSame((float) $app['envelope']['final_price'], $web,
            'the two basket readers answer DIFFERENT prices for one basket of one unit under the '
            . 'same vendored rule, which is `J18`\'s divergence arriving through a module rather '
            . 'than through the host engine.');
        $this->assertSame(self::SALE_PRICE - self::RULE_DISCOUNT, $web,
            'the web reader did not apply the vendored rule.');
    }

    /* ------------------------------------------------------------------ the control */

    /**
     * THE CONTROL, and the reason this file is worth anything.
     *
     * The SAME fixture with no `add_on_managers` row charges the untouched price in both readers.
     * Without this case, an arithmetic assertion that happened to equal the legacy figure would
     * pass while never reaching the module — the fourth of the four ways a test passes for the
     * wrong reason in this codebase, and the one the `P04-P2-03` row named when it recorded this
     * finding as open rather than attempting it.
     */
    public function test_with_the_module_absent_both_readers_charge_the_legacy_price(): void
    {
        [, $store] = $this->tenant();
        /* Deliberately NOT loadProductPricing(). The rule table is created anyway, so the only
           difference from the cases above is the module itself. */
        $migration = require base_path(
            'packages/workdo/ProductPricing/src/database/migrations/'
            . '2024_05_29_065901_create_product_pricing_rules_table.php'
        );
        $migration->up();

        $product = $this->product($store);
        $this->pricingRule($store);
        $shopper = $this->shopperWithBasket($store, $product);

        $app = $this->appReader($store, $shopper);
        $web = $this->webReaderSubtotal($store, $product);

        $this->assertSame(self::SALE_PRICE, (float) $app['envelope']['final_price'],
            'with the module absent the app reader still moved the price, so the arithmetic cases '
            . 'above are not measuring the module.');
        $this->assertArrayNotHasKey('sale_price', $app['line'],
            'the module-absent line carries the key only the module\'s arm stamps, so the '
            . 'signature assertion in the arithmetic case proves nothing.');
        $this->assertSame(self::SALE_PRICE, $web,
            'with the module absent the web reader still moved the price.');
    }

    /**
     * AND THE PLAN STRING IS LOAD-BEARING ON ITS OWN. The module can be loaded and enabled while
     * the store owner's plan does not name it — a real state, since a merchant's plan is what they
     * bought — and both readers then leave the price alone.
     *
     * This separates premise 4 from premises 1 and 2, which a single "module on / module off"
     * control cannot: it is the gate a reader would delete as redundant beside `module_is_active()`.
     */
    public function test_a_plan_that_does_not_name_the_module_leaves_the_price_alone(): void
    {
        [, $store] = $this->tenant('');
        $this->loadProductPricing();
        $product = $this->product($store);
        $this->pricingRule($store);
        $shopper = $this->shopperWithBasket($store, $product);

        $this->assertTrue(Module::has('ProductPricing'),
            'premise: the module IS loaded in this case -- the plan string is the only thing '
            . 'withheld.');

        $read = $this->appReader($store, $shopper);
        $line = $read['line'];

        $this->assertSame(self::SALE_PRICE, (float) $read['envelope']['final_price'],
            'a store whose plan does not include `ProductPricing` was charged the module\'s '
            . 'rewritten price.');
        $this->assertArrayNotHasKey('sale_price', $line,
            'the module\'s arm was entered despite the plan not naming it -- the plan string is '
            . 'the gate, and this is the key only that arm stamps.');
    }
}
