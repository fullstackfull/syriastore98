<?php

namespace Tests\Feature\Commerce;

use App\Models\AddOnManager;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\FlashSale;
use App\Models\Product;
use App\Services\Commerce\PriceExplanation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `J17` — A STORED `0` IN `sale_price` MEANS "NO SALE PRICE", AND BOTH ROUTES ARE CLOSED.
 * =================================================================================================
 *
 * THE OWNER'S DECISION, 2026-11-29, verbatim:
 *
 *   **J17 — Approve "Treat 0 as absent, guard both routes."**
 *   A stored `0` in `sale_price` means "no sale price". Close BOTH routes. Since the vendored
 *   module must not be edited, guard it host-side so no `packages/workdo/` file changes.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS WRONG, AND WHY `0` IS THE ORDINARY STATE RATHER THAN AN EDGE CASE
 * -------------------------------------------------------------------------------------------------
 * `products.sale_price` is `float NOT NULL DEFAULT 0`, so a NULL is unreachable — the insert fails.
 * The product writer stores `$request->sale_price ?? 0`, so **every product whose merchant left the
 * field blank carries `0`**, and `empty(0)` is TRUE. Three readings of that `0` priced a product at
 * nothing:
 *
 *   ROUTE ONE   `Product::ProductPrice()`'s flash-sale arm took its base from
 *               `$product->sale_price` — NOT from the `$price` its own `!empty()` guard had just
 *               resolved — so `0 - 10.00` clamped to `0.00` (flat) and `0 - 0 x 10/100` was
 *               `0.00` (percentage). `GAP-310`.
 *
 *   ROUTE TWO   with `WholesaleProduct` active the cart readers ask that module instead, and its
 *               no-tier arm is `$product_price = $product->sale_price;` **unguarded**. So a blank
 *               sale price charged `0.00` with **no flash sale, no tier row and no coupon** — the
 *               trigger is simply that the module is on. `GAP-346`.
 *
 *   ROUTE THREE found by measurement while implementing this decision and NOT in the decision's
 *               own text. `FlashSale::saleDiscount()` read
 *               `$product->sale_price ?? $product->final_price ?? 0`, whose `??` fires on NULL
 *               alone and therefore **can never reach its second operand** — the same dead
 *               fall-through `StoreInventoryValuation` records for the finance figure. The live
 *               caller is `ProductController::product_price()`, the storefront product-detail
 *               price endpoint, with the wholesale module OFF: it answered `final_price 0.00` for a
 *               100.00 product **with no flash sale at all**, because the `0` it passes in is
 *               returned unchanged when no sale matches.
 *
 * -------------------------------------------------------------------------------------------------
 * THE BOUND THIS FILE KEEPS: THE OTHER DIRECTION IS HALF THE CASES
 * -------------------------------------------------------------------------------------------------
 * A guard that stops a GENUINE sale price applying would be a worse defect than the one it fixes —
 * a silent price rise on every product actually on sale. So every "0 is absent" case below has a
 * non-zero twin asserting the shipped figure is unchanged, including the two figures `J18` is still
 * being decided against: the flash sale compounding on an 80.00 sale price (72.00) and the
 * wholesale engine discarding the flash sale (80.00). **Neither moves here.** This change takes no
 * position on stacking order, which discounts may combine, or which engine should govern.
 *
 * @see \App\Support\Commerce\SalePriceBase            the predicate the decision is expressed in
 * @see \App\Support\Commerce\WholesaleLinePrice       route two's host-side seam over the module
 * @see \Tests\Feature\Commerce\Gap187DiscountStackMeasurementTest  route one, inverted by this change
 * @see \Tests\Feature\Commerce\Price002WholesaleTierLayerMeasurementTest  route two, inverted by this change
 */
final class J17ZeroSalePriceIsAbsentTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const LIST_PRICE = 100.00;

    private const SALE_PRICE = 80.00;

    /*
    |--------------------------------------------------------------------------
    | fixture
    |--------------------------------------------------------------------------
    */

    /**
     * A merchant, a store and a plan whose `modules` column is what `module_is_active()` reads on a
     * storefront route carrying `{slug}` — it resolves the store's owner, reads `plans.modules` and
     * ignores `ActivatedModule()` entirely. So the plan column is the switch every case drives.
     *
     * @return array{0: \App\Models\User, 1: \App\Models\Store}
     */
    private function tenant(string $planModules = ''): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'j17-' . uniqid(), 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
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
     * Register AND load `WholesaleProduct`, then create its table from the module's own migration.
     *
     * Two separate mechanisms, as `CLAUDE.md` records: the `add_on_managers` row controls
     * *reachability* and `loadAddons()` controls whether the provider and the class are *loaded*. A
     * test that inserts only the row gets a module `module_is_active()` admits and whose class is
     * missing — which is why `test_premise_the_wholesale_module_is_really_active` asserts both.
     */
    private function loadWholesaleProduct($merchant = null): void
    {
        AddOnManager::create([
            'module' => 'WholesaleProduct', 'name' => 'WholesaleProduct',
            'monthly_price' => 0, 'yearly_price' => 0, 'is_enable' => 1,
            'package_name' => 'wholesale-product',
        ]);

        // BOTH switches, because `module_is_active()` reads a DIFFERENT one depending on the route.
        // On a storefront route carrying `{slug}` it reads `plans.modules`; with NO slug — which is
        // every direct call from a test body, and the merchant panel — it falls through to
        // `ActivatedModule()`, which intersects `Module::getByStatus(1)` with the owner's
        // `userActiveModule` rows. **A fixture that set only the plan column cost a real false
        // reading in this very file:** the price-explanation case below reconciled happily while
        // the engine resolved as `product_price`, so it was measuring the HOST engine and stayed
        // green through a revert of the seam it was supposed to be pinning. Caught by
        // revert-and-redden, not by review.
        if ($merchant !== null) {
            \App\Models\userActiveModule::create([
                'user_id' => $merchant->id, 'module' => 'WholesaleProduct',
            ]);
        }

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->invoke($provider, ['WholesaleProduct']);

        $migration = require base_path(
            'packages/workdo/WholesaleProduct/src/database/migrations/'
            . '2024_04_19_121859_create_wholesale_products_table.php'
        );
        $migration->up();
    }

    private function product($store, array $overrides = []): Product
    {
        return Product::forceCreate($overrides + [
            'name' => 'j17', 'slug' => 'j17-' . uniqid(),
            'price' => self::LIST_PRICE, 'sale_price' => self::SALE_PRICE,
            'product_stock' => 500, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    private function flashSale($store, Product $product, string $type, float $amount): void
    {
        FlashSale::forceCreate([
            'name' => 'j17-sale', 'sale_product' => json_encode([(string) $product->id]),
            'discount_type' => $type, 'discount_amount' => $amount, 'is_active' => 1,
            'start_date' => now()->subDay()->toDateString(), 'start_time' => '00:00:00',
            'end_date' => now()->addDay()->toDateString(), 'end_time' => '23:59:59',
            'created_by' => $store->created_by, 'store_id' => $store->id,
        ]);
        (new FlashSale)->flushCache();
    }

    /** A quantity-break row — `PRICE-002`'s tier mechanism, as the module models it. */
    private function tier(Product $product, $store, int $minQty, int $maxQty, float $perUnit): void
    {
        DB::table('wholesale_products')->insert([
            'product_id' => $product->id, 'min_qty' => $minQty, 'max_qty' => $maxQty,
            'per_product_price' => $perUnit, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A variant row, because the engine's variant arm reads these columns and never `sale_price`. */
    private function variant(Product $product, $store, string $name, float $price): \App\Models\ProductVariant
    {
        return \App\Models\ProductVariant::forceCreate([
            'product_id' => $product->id, 'variant' => $name, 'sku' => 'j17-' . uniqid(),
            'price' => $price, 'variation_price' => $price, 'stock' => 50,
            'stock_order_status' => 'allow', 'variation_option' => '',
            'stock_status' => 'in_stock', 'store_id' => $store->id,
        ]);
    }

    private function shopper($store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'J', 'last_name' => '17', 'email' => 'j17-' . uniqid() . '@e.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);
    }

    private function basket($store, Customer $customer, Product $product, int $qty = 1): void
    {
        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => $qty, 'price' => $product->sale_price ?? $product->price,
            'store_id' => $store->id,
        ]);
        (new Cart)->flushCache();
    }

    /** @return array<string, mixed> */
    private function cartList($store, Customer $customer): array
    {
        $token = $customer->createToken('j17')->plainTextToken;

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $store->slug . '/cart-list', ['customer_id' => $customer->id]);

        $this->assertSame(200, $response->status(),
            'premise: the cart reader answered 200. Every figure below is vacuous on a 500 — and '
            . 'ApiResponser::error() answers 200 with status 0, so the body is checked too. Body: '
            . $response->getContent());

        $data = (array) ($response->json('data') ?? []);

        $this->assertNotSame([], $data, 'premise: the reader returned a data envelope. Body: '
            . $response->getContent());

        return $data;
    }

    /**
     * Route three's surface: the storefront product-detail price endpoint, `POST {slug}/product_price`.
     *
     * Public (its group carries `ActiveTheme` and `themelanguage` only), so no principal is needed
     * — which is itself why the figure matters: this is the price a shopper is shown before the
     * basket exists.
     *
     * @return array<string, mixed>
     */
    private function productPriceEndpoint($store, Product $product, int $qty = 1): array
    {
        $response = $this->postJson('/' . $store->slug . '/product_price', [
            'product_id' => $product->id, 'qty' => $qty, 'varint' => '',
        ]);

        $this->assertSame(200, $response->status(),
            'premise: the product-detail price endpoint answered 200. Body: ' . $response->getContent());

        return (array) $response->json();
    }

    /*
    |--------------------------------------------------------------------------
    | premises
    |--------------------------------------------------------------------------
    */

    /**
     * THE PREMISE THAT MAKES EVERY FIXTURE BELOW ORDINARY RATHER THAN CONTRIVED.
     *
     * If the writer stopped storing `0` for a blank sale price, `sale_price = 0` would no longer be
     * the default catalogue state and this whole file would be measuring a state no merchant can
     * reach. Asserted in both directions: the column still refuses NULL, and the writer still
     * writes `0`.
     */
    public function test_premise_a_blank_sale_price_is_still_stored_as_zero_by_the_product_writer(): void
    {
        $writer = $this->sourceWithoutComments('app/Http/Controllers/ProductController.php');

        $this->assertStringContainsString('$request->sale_price ?? 0', $writer,
            'premise: a blank sale price is still stored as 0. If that changed, the J17 guard is '
            . 'still correct but this file is measuring a state no merchant reaches, and the '
            . 'severity of the original finding changes with it.');

        [, $store] = $this->tenant();

        $threw = false;

        try {
            $this->product($store, ['sale_price' => null]);
        } catch (\Throwable $e) {
            $threw = true;
        }

        $this->assertTrue($threw,
            'premise: `products.sale_price` still refuses NULL, so `0` remains the only reachable '
            . 'spelling of "blank". GAP-310 corrected itself on exactly this and the correction '
            . 'made the defect wider.');
    }

    /**
     * THE PREMISE ROUTE TWO CANNOT BE MEASURED WITHOUT, and a status code is not it.
     *
     * A merchant whose module gate refuses answers `redirect()->route('dashboard')`, which is HTTP
     * 200 on a different screen, so the landed path is asserted rather than the code. Here the
     * question is narrower and has three parts, all three needed: `module_is_active()` admits the
     * module on this storefront, the module's CLASS is loaded (the `add_on_managers` row alone does
     * not load it), and its table exists. Without all three, every route-two figure below would be
     * measuring the host engine while claiming to measure the module's.
     */
    public function test_premise_the_wholesale_module_is_really_active_for_the_route_two_cases(): void
    {
        [, $store] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct();

        $product = $this->product($store, ['sale_price' => 0]);
        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product);

        // `module_is_active()` resolves its principal from `Auth::check()` first and answers false
        // from a test body with nobody signed in, so it is asserted on the storefront ROUTE, where
        // it reads the store owner's plan — by the engine the cart reader itself resolves.
        $this->assertSame(PriceExplanation::ENGINE_WHOLESALE, $this->engineOnTheRoute($store, $shopper),
            'premise: the cart reader really reaches the price-list engine for this store. If this '
            . 'says `product_price`, every route-two figure in this file is measuring the HOST '
            . 'engine and proves nothing about the module.');

        $this->assertTrue(class_exists(\Workdo\WholesaleProduct\app\Models\WholesaleProduct::class),
            'premise: the module CLASS is loaded. An `add_on_managers` row controls reachability '
            . 'and `loadAddons()` controls loading; a row without a load is a module '
            . '`module_is_active()` admits and whose class is missing.');

        $this->assertTrue(Schema::hasTable('wholesale_products'),
            'premise: the module\'s own migration created its table, so the tier cases read the '
            . 'shipped schema rather than a hand-copied one.');
    }

    /**
     * Which engine the cart reader reaches, asked ON the storefront route so that
     * `module_is_active()` resolves the same principal the reader resolves.
     */
    private function engineOnTheRoute($store, Customer $customer): string
    {
        $token = $customer->createToken('j17-engine')->plainTextToken;
        $engine = null;

        \Illuminate\Support\Facades\Route::post('/j17-engine/{slug}', function () use (&$engine) {
            $engine = PriceExplanation::engineFor();

            return response()->json(['engine' => $engine]);
        })->middleware(['api', \App\Http\Middleware\CustomAuth::class]);

        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/j17-engine/' . $store->slug);

        return (string) $engine;
    }

    /*
    |--------------------------------------------------------------------------
    | ROUTE ONE — Product::ProductPrice()'s flash-sale arm
    |--------------------------------------------------------------------------
    */

    /**
     * ROUTE ONE, BOTH DISCOUNT TYPES. They reached `0.00` by different arithmetic and only one met
     * the floor, so both are driven:
     *
     *     before   flat         0 - 10.00          = -10.00  -> max(,0) -> 0.00
     *     before   percentage   0 - (0 x 10/100)   =   0.00
     *     after    flat       100.00 - 10.00       =  90.00
     *     after    percentage 100.00 - 10.00       =  90.00   (10% of the 100.00 list price)
     *
     * The base is now the one `ProductPrice()`'s OWN guard at its `empty($price)` arm already
     * resolves — `!empty(sale_price) ? sale_price : price` — lifted to the two sites that lacked
     * it. Nothing is reordered and no stacking rule is introduced.
     */
    public function test_route_one_a_flash_sale_on_a_blank_sale_price_now_discounts_the_list_price(): void
    {
        [, $store] = $this->tenant();

        foreach (['flat' => 10.0, 'percentage' => 10.0] as $type => $amount) {
            $product = $this->product($store, ['price' => self::LIST_PRICE, 'sale_price' => 0]);

            $this->assertSame(self::LIST_PRICE,
                round((float) Product::ProductPrice($store->slug, $product->id), 2),
                "premise ({$type}): with no flash sale the reader already fell back to `price`.");

            $this->flashSale($store, $product, $type, $amount);

            $this->assertSame(90.00, round((float) Product::ProductPrice($store->slug, $product->id), 2),
                sprintf('J17 (%s): a blank (0) sale price must be read as ABSENT, so the flash '
                    . 'sale is taken off the 100.00 list price and the shopper pays 90.00. 0.00 '
                    . 'means the guard is gone and GAP-310 is live again.', $type));
        }
    }

    /** THE SAME FIGURE IN THE BASKET, because that is the cash a COD driver collects at the door. */
    public function test_route_one_the_basket_total_for_a_blank_sale_price_is_no_longer_zero(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store, ['price' => self::LIST_PRICE, 'sale_price' => 0]);
        $this->flashSale($store, $product, 'flat', 10.0);

        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product);

        $data = $this->cartList($store, $shopper);

        $this->assertSame(90.0, round((float) ($data['total_sub_price'] ?? -1), 2), sprintf(
            'J17: the basket must charge 90.00 — 10.00 off the 100.00 list price. 0.00 is the '
            . 'GAP-310 figure and means a COD driver collects nothing. Payload: %s', json_encode($data)));

        $this->assertSame(0.0, round((float) ($data['total_coupon_price'] ?? -1), 2),
            'and no coupon was involved, so 90.00 is the flash-sale base and not a discount.');
    }

    /**
     * THE OTHER DIRECTION FOR ROUTE ONE, AND THE FIGURE `J18` IS STILL BEING DECIDED AGAINST.
     *
     * A GENUINE 80.00 sale price with a 10% flash sale charges 72.00 — the flash sale compounding
     * on the sale price. That compounding is `GAP-311` / `J18` and is NOT this change's business:
     * if this case moves, J17 has taken a stacking position it was not given.
     */
    public function test_route_one_a_genuine_sale_price_still_applies_and_still_compounds(): void
    {
        [, $store] = $this->tenant();

        $plain = $this->product($store);
        $this->assertSame(self::SALE_PRICE, round((float) Product::ProductPrice($store->slug, $plain->id), 2),
            'a genuine 80.00 sale price with no flash sale still charges 80.00. 100.00 would mean '
            . 'the J17 guard is reading a non-zero sale price as absent, which is a silent price '
            . 'RISE on every product actually on sale — a worse defect than the one J17 fixes.');

        $discounted = $this->product($store);
        $this->flashSale($store, $discounted, 'percentage', 10.0);

        $this->assertSame(72.00, round((float) Product::ProductPrice($store->slug, $discounted->id), 2),
            'unchanged by J17: 72.00 is 10% off the 80.00 sale price. 90.00 (10% off list) would '
            . 'mean this change picked a flash-sale base, which is J18 and is undecided.');
    }

    /*
    |--------------------------------------------------------------------------
    | ROUTE TWO — the wholesale price-list engine, guarded host-side
    |--------------------------------------------------------------------------
    */

    /**
     * ROUTE TWO, THE ONE THAT NEEDS NO FLASH SALE.
     *
     *     before   module on, sale_price 0, no tier, no flash sale, no coupon   ->   0.00
     *     after    the same row                                                 -> 100.00
     *
     * 100.00 is also what the module-OFF reader has always charged for this row
     * (`Price002WholesaleTierLayerMeasurementTest`'s control), so closing route two also closes
     * the 100%-of-price divergence between the two engines on this input. It does not close
     * `PRICE-001` generally — the flash-sale divergence is `J18`'s and is asserted unchanged below.
     */
    public function test_route_two_a_blank_sale_price_is_no_longer_free_under_the_wholesale_engine(): void
    {
        [, $store] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct();

        $product = $this->product($store, ['sale_price' => 0]);

        $this->assertSame(0.0, round((float) $product->sale_price, 2),
            'premise: the reachable blank state is the literal 0, not NULL.');

        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product);

        $data = $this->cartList($store, $shopper);

        $this->assertSame('100.00', (string) ($data['total_sub_price'] ?? ''), sprintf(
            'J17 route two: 100.00 — the list price — for a product with NO flash sale, NO tier '
            . 'row and NO coupon. 0.00 is the GAP-346 figure and means the host-side guard over '
            . 'the vendored engine is gone. Payload: %s', json_encode($data)));
    }

    /**
     * THE OTHER DIRECTION FOR ROUTE TWO, IN THREE PARTS, because each is a different way the guard
     * could overreach:
     *
     *   (a) a GENUINE sale price under the module still charges the sale price;
     *   (b) a matching tier still REPLACES it — the tier arm never read `sale_price` and must not
     *       start;
     *   (c) the module still DISCARDS a flash sale (80.00, not 72.00). That discarding is
     *       `GAP-346` / `J18` and must not move here.
     */
    public function test_route_two_a_genuine_sale_price_and_a_tier_are_unchanged_and_the_flash_sale_now_applies(): void
    {
        [, $store] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct();

        $genuine = $this->product($store);
        $shopperA = $this->shopper($store);
        $this->basket($store, $shopperA, $genuine);

        $this->assertSame('80.00', (string) ($this->cartList($store, $shopperA)['total_sub_price'] ?? ''),
            '(a) a genuine 80.00 sale price still governs under the price-list engine. 100.00 '
            . 'would mean the J17 guard is reading a real sale price as absent.');

        $tiered = $this->product($store);
        $this->tier($tiered, $store, 5, 10, 60.00);
        $shopperB = $this->shopper($store);
        $this->basket($store, $shopperB, $tiered, 5);

        $this->assertSame('300.00', (string) ($this->cartList($store, $shopperB)['total_sub_price'] ?? ''),
            '(b) 5 units at the 60.00 tier = 300.00. The tier arm reads `per_product_price` and '
            . 'never `sale_price`, so J17 must leave it exactly where it was.');

        $flashed = $this->product($store);
        $this->flashSale($store, $flashed, 'percentage', 10.0);
        $shopperC = $this->shopper($store);
        $this->basket($store, $shopperC, $flashed);

        /*
         * (c) MOVED, AND NOT BY `J17`. This pinned 80.00 and said in as many words: *"Which engine
         * should govern is GAP-346 / J18 and is undecided; 72.00 here would mean J17 answered
         * it."* `J18` has since answered it -- APPROVED 2026-12-03, requiring the same basket to
         * produce the same financial result on every path and naming `GAP-346` to be completed
         * consistently -- so the figure is now the control's 72.00. `J17` still did not answer it:
         * the change is in `WholesaleLinePrice::line()` under `J18`, and this case is updated
         * because the decision it was waiting for arrived, not because this file's own change
         * reached it.
         */
        $this->assertSame('72.00', (string) ($this->cartList($store, $shopperC)['total_sub_price'] ?? ''),
            '(c) GAP-346 under J18: with no matching tier the price-list layer does not apply, so '
            . 'the campaign governs and the charge is the control\'s 72.00. 80.00 means the '
            . 'module is discarding the merchant\'s flash sale again.');
    }

    /**
     * THE NO-DRIFT PIN FOR ROUTE TWO'S SEAM, and the reason reproducing the module's own step is
     * safe rather than a second copy waiting to diverge.
     *
     * The guard cannot change the vendored file, and the module re-finds its own product from
     * `$data['product_id']` — so an in-memory normalisation of the model the host passes in would
     * be discarded. The seam therefore computes the corrected line the way the module does, with
     * the host's OWN `Tax::TaxCount()`. This case pins that against the module's real output:
     *
     *     seam( price 100.00, sale_price 0 )   ===   module( price 100.00, sale_price 100.00 )
     *
     * key by key. Two rows that must be priced identically once `0` means absent, one answered by
     * the host seam and one by the vendored engine untouched. If the module's non-variant arm ever
     * changes, this reddens instead of the seam quietly charging the old arithmetic.
     */
    public function test_route_two_the_seam_answers_exactly_what_the_module_answers_for_an_equivalent_row(): void
    {
        [, $store] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct();

        $absent = $this->product($store, ['price' => self::LIST_PRICE, 'sale_price' => 0]);
        $explicit = $this->product($store, ['price' => self::LIST_PRICE, 'sale_price' => self::LIST_PRICE]);

        $throughSeam = \App\Support\Commerce\WholesaleLinePrice::line(
            $absent, ['product_id' => $absent->id, 'qty' => 3, 'varint' => ''], $store);

        $throughModule = \Workdo\WholesaleProduct\app\Models\WholesaleProduct::Wholesale_Product_price(
            $explicit, ['product_id' => $explicit->id, 'qty' => 3, 'varint' => ''], $store);

        unset($throughSeam['final_price_text'], $throughModule['final_price_text']);

        $this->assertSame($throughModule, $throughSeam,
            'the seam\'s corrected line must equal the vendored engine\'s own answer for the row '
            . 'that is already explicitly priced at 100.00. A difference here is the seam drifting '
            . 'from the engine it stands in front of — fix the seam, do not relax this.');

        $this->assertSame(300.00, round((float) $throughSeam['final_price'], 2),
            'and the figure itself: 3 x 100.00. The engine returns a LINE total, not a unit price.');
    }

    /**
     * THE TWO CASES THAT CLOSED THE TWO SURVIVING MUTANTS, and both are OVERCHARGE / UNDERCHARGE
     * rather than theory — which is why a surviving mutant is worth chasing to an input instead of
     * being argued away.
     *
     * The seam returns the engine's own answer untouched unless the line is non-variant, tierless
     * AND has no sale price. Two of those three conditions had no case that could fail:
     *
     *   (a) `tierMatches()` forced to FALSE survived every test, because the only tier case in this
     *       file gave the product a GENUINE 80.00 sale price, and the sale-price arm returns early
     *       before the tier is ever consulted. The disagreeing input is a tier on a product whose
     *       sale price is BLANK: with the tier check working the 60.00 tier governs (5 x 60.00 =
     *       300.00); with it broken the seam overwrites the tier with the list price and the
     *       shopper is **overcharged 200.00** on one line.
     *
     *   (b) the `variant_product !== 0` guard forced off survived, because there was no variant
     *       case at all. The disagreeing input is a variant product with a blank `sale_price`: with
     *       the guard the engine's variant arm governs (the option's own 120.00); without it the
     *       seam relines the whole line at the parent's 100.00 list price and the shopper is
     *       **undercharged 20.00**. `sale_price` is not in the engine's variant arm at any point,
     *       so J17 must not reach it.
     */
    public function test_the_seam_leaves_a_tier_and_a_variant_line_to_the_engine_even_when_the_sale_price_is_blank(): void
    {
        [, $store] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct();

        // (a) a matching tier on a product whose sale price is blank.
        $tiered = $this->product($store, ['price' => self::LIST_PRICE, 'sale_price' => 0]);
        $this->tier($tiered, $store, 5, 10, 60.00);

        $tierAnswer = \App\Support\Commerce\WholesaleLinePrice::line(
            $tiered, ['product_id' => $tiered->id, 'qty' => 5, 'varint' => ''], $store);

        $this->assertSame(300.00, round((float) $tierAnswer['final_price'], 2),
            '(a) 5 units at the 60.00 tier = 300.00. 500.00 means the seam ignored the tier and '
            . 'relined the line at the 100.00 list price, overcharging by 200.00 — J17 is a '
            . 'fallback for an ABSENT base, never an override of a price the merchant set.');

        // (b) a variant product whose parent sale price is blank.
        $varied = $this->product($store, [
            'price' => self::LIST_PRICE, 'sale_price' => 0, 'variant_product' => 1,
        ]);
        $option = $this->variant($varied, $store, 'large', 120.00);

        $variantAnswer = \App\Support\Commerce\WholesaleLinePrice::line(
            $varied, ['product_id' => $varied->id, 'qty' => 1, 'varint' => 'large'], $store);

        $this->assertSame(120.00, round((float) $variantAnswer['final_price'], 2),
            '(b) the chosen option\'s own 120.00. 100.00 means the seam relined a variant line at '
            . 'the parent\'s list price, undercharging by 20.00. The engine\'s variant arm reads '
            . '`product_variants.price` / `variation_price` and never `sale_price`, so J17 has no '
            . 'business there.');
        $this->assertSame($option->id, (int) $variantAnswer['variant_id'],
            'and the answer is still the ENGINE\'s — it carries the option id, which the seam\'s '
            . 'own non-variant reline hard-codes to 0.');
    }

    /*
    |--------------------------------------------------------------------------
    | ROUTE THREE — FlashSale::saleDiscount() and the product-detail price endpoint
    |--------------------------------------------------------------------------
    */

    /**
     * ROUTE THREE, AND IT IS THE WIDEST OF THE THREE: no flash sale, no module, no basket.
     *
     *     before   module off, sale_price 0, NO flash sale   ->   final_price 0.00
     *     after    the same row                              ->   final_price 100.00
     *
     * `ProductController::product_price()` passes `($product->sale_price ?? $product->final_price)`
     * into `FlashSale::saleDiscount()`. `??` fires on NULL alone and the column is NOT NULL, so the
     * second operand is dead and `0` goes in; with no matching sale, `saleDiscount()` returns its
     * argument unchanged. The storefront therefore showed 0.00 for a 100.00 product in the plainest
     * configuration in the system.
     */
    public function test_route_three_the_product_detail_price_endpoint_no_longer_answers_zero(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store, ['price' => self::LIST_PRICE, 'sale_price' => 0]);

        $answer = $this->productPriceEndpoint($store, $product);

        $this->assertSame('100.00', (string) ($answer['final_price'] ?? ''), sprintf(
            'J17 route three: the product-detail price endpoint must answer 100.00 for a blank '
            . 'sale price with NO flash sale. 0.00 means `FlashSale::saleDiscount()` is reading a '
            . 'stored 0 as a price again. Payload: %s', json_encode($answer)));
    }

    /** ROUTE THREE WITH A FLASH SALE, which is where `saleDiscount()`'s own base is read. */
    public function test_route_three_a_flash_sale_on_a_blank_sale_price_discounts_the_list_price(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store, ['price' => self::LIST_PRICE, 'sale_price' => 0]);
        $this->flashSale($store, $product, 'flat', 10.0);

        $answer = $this->productPriceEndpoint($store, $product);

        $this->assertSame('90.00', (string) ($answer['final_price'] ?? ''), sprintf(
            'J17 route three: 10.00 off the 100.00 list price. 0.00 is `saleDiscount()`\'s own '
            . '`$product->sale_price ?? …` base reading the stored 0. Payload: %s', json_encode($answer)));
    }

    /** THE OTHER DIRECTION FOR ROUTE THREE. */
    public function test_route_three_a_genuine_sale_price_still_governs_the_product_detail_price(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);

        $this->assertSame('80.00', (string) ($this->productPriceEndpoint($store, $product)['final_price'] ?? ''),
            'a genuine 80.00 sale price still governs the product-detail price. 100.00 would be a '
            . 'silent price rise on every product on sale.');

        $flashed = $this->product($store);
        $this->flashSale($store, $flashed, 'flat', 10.0);

        $this->assertSame('70.00', (string) ($this->productPriceEndpoint($store, $flashed)['final_price'] ?? ''),
            'and unchanged by J17: 10.00 off the 80.00 sale price. 90.00 would mean this change '
            . 'moved the flash-sale base, which is J18.');
    }

    /*
    |--------------------------------------------------------------------------
    | the merchant who really meant free
    |--------------------------------------------------------------------------
    */

    /**
     * WHAT NOW HAPPENS TO A MERCHANT WHO INTENDED A FREE PRODUCT.
     *
     * The owner's ruling is that `0` in `sale_price` means ABSENT, so that field can no longer
     * express "free". The expressible way is `price = 0` — the host validators are
     * `'price' => 'required|numeric|min:0'` and `'sale_price' => 'nullable|numeric|min:0|lt:price'`,
     * so `price = 0` is accepted and forces the sale price to stay blank (nothing is `lt:0`). Such a
     * product is still free after J17, on all three routes, because the guard falls back to `price`
     * and `price` is what the merchant set.
     *
     * Asserted so the ruling's cost is visible rather than inferred.
     */
    public function test_a_genuinely_free_product_priced_at_zero_is_still_free_on_every_route(): void
    {
        $validator = $this->sourceWithoutComments('app/Http/Controllers/ProductController.php');

        $this->assertStringContainsString("'price' => 'required|numeric|min:0'", $validator,
            'premise: `price = 0` is still accepted by the product form, so "free" remains '
            . 'expressible after J17. If this becomes `min:0.01`, a merchant has no way to give a '
            . 'product away and the owner should be told.');
        $this->assertStringContainsString("'sale_price' => 'nullable|numeric|min:0|lt:price'", $validator,
            'premise: the sale price must be strictly less than the price, so a free product '
            . 'cannot be expressed through the SALE price field at all — nothing is `lt:0`.');

        [, $store] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct();

        $free = $this->product($store, ['price' => 0, 'sale_price' => 0]);

        $this->assertSame(0.00, round((float) Product::ProductPrice($store->slug, $free->id), 2),
            'route one: a product whose LIST price is 0 is still free. J17 reads the sale price as '
            . 'absent and falls back to `price`, which the merchant deliberately set to 0.');

        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $free);

        $this->assertSame('0.00', (string) ($this->cartList($store, $shopper)['total_sub_price'] ?? ''),
            'route two: the same, through the price-list engine. A deliberate giveaway survives '
            . 'the guard; only "blank sale price on a priced product" moves.');

        $this->assertSame('0.00', (string) ($this->productPriceEndpoint($store, $free)['final_price'] ?? ''),
            'route three: the same, on the product-detail endpoint.');
    }

    /*
    |--------------------------------------------------------------------------
    | the explanation must not disagree with the charge
    |--------------------------------------------------------------------------
    */

    /**
     * `PRICE-006`'s breakdown reconciles against whatever the engine charges, and its docblock names
     * `J17` as a decision that WILL change the expression and make it stop explaining. So the
     * breakdown is driven for exactly the rows this change moves, under BOTH engines. An explanation
     * that disagrees with the charge is worse than none.
     */
    public function test_the_price_explanation_still_reconciles_for_the_rows_this_change_moves(): void
    {
        [, $storeOff] = $this->tenant();
        $blank = $this->product($storeOff, ['price' => self::LIST_PRICE, 'sale_price' => 0]);
        $this->flashSale($storeOff, $blank, 'flat', 10.0);

        $one = PriceExplanation::forProduct($storeOff->slug, $blank->id);

        $this->assertTrue($one['reconciled'],
            'route one: the components must still add up to the charge. `reconciled => false` is '
            . 'PRICE-006 refusing to explain, which is correct behaviour but means the explanation '
            . 'surface went dark when J17 landed. Breakdown: ' . json_encode($one));
        $this->assertSame(90.00, round((float) $one['unit_charged'], 2),
            'and it must be explaining the figure J17 now charges.');

        [$merchantOn, $storeOn] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct($merchantOn);
        $blankTwo = $this->product($storeOn, ['price' => self::LIST_PRICE, 'sale_price' => 0]);

        // `module_is_active()` resolves its principal from `Auth::check()` first, so a direct call
        // from a test body with nobody signed in resolves NO module and would explain the host
        // engine while claiming to explain the price-list one.
        $this->actingAs($merchantOn);

        $two = PriceExplanation::forProduct($storeOn->slug, $blankTwo->id, 0, 2);

        $this->assertSame(PriceExplanation::ENGINE_WHOLESALE, $two['engine'],
            'premise, and the one this case got wrong first: the breakdown must really be the '
            . 'price-list engine\'s. `product_price` here means the case is pinning the host '
            . 'engine twice and says nothing about route two.');
        $this->assertTrue($two['reconciled'],
            'route two: the components must add up to what the SEAM charges, not to what the '
            . 'vendored engine would have charged alone. Breakdown: ' . json_encode($two));
        $this->assertSame(200.00, round((float) $two['line_charged'], 2),
            'and the line is 2 x 100.00, not 2 x 0.00.');
    }
}
