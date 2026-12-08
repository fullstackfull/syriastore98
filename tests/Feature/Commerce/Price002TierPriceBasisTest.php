<?php

namespace Tests\Feature\Commerce;

use App\Models\AddOnManager;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\FlashSale;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Services\Commerce\CouponBasketAllocator;
use App\Services\Commerce\PriceExplanation;
use App\Support\Commerce\DiscountStackPolicy;
use App\Support\Commerce\WholesaleLinePrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `PRICE-002` / `PRICE-003` — THE QUANTITY-TIER PRICE BASIS, AND THE COUPON THAT IGNORED IT.
 * =================================================================================================
 *
 * AUTHORITY: owner Decision 4 (`docs/development/OWNER-DECISIONS-2026-12-05.md` §4) —
 * *"**A quantity-tier price must use its declared eligible product and quantity price basis.** A
 * campaign discount must use the price basis explicitly defined by its approved configuration.
 * **Do not implicitly compound mutually exclusive tier and campaign prices.** When compatible
 * stacking is explicitly enabled, **apply each rule once, in its declared order**, using the
 * documented eligible basis."*
 *
 * -------------------------------------------------------------------------------------------------
 * FIRST, THE PREMISE THE RULING RESTS ON: A QUANTITY TIER IS A REAL THING IN THIS CODEBASE
 * -------------------------------------------------------------------------------------------------
 * `GAP-186`, the gap-register row for `PRICE-002` itself, reads *"Not located. No `price_list`,
 * `PriceList` or `tier…`"* — and a search of `app/` and `database/migrations/` for `tier`,
 * `quantity_tier`, `price_tier` really does return nothing. **BOTH are stale, and the reason is
 * the spelling and the location together:** the mechanism is vendored, is called *wholesale*, and
 * keeps its own migrations directory outside `database/migrations/`.
 *
 *   the engine     `packages/workdo/WholesaleProduct/src/app/Models/WholesaleProduct.php`
 *                  `::Wholesale_Product_price()` — a loop over the product's rows taking
 *                  `per_product_price` when `$qty >= min_qty && $qty <= max_qty`, and `break`ing.
 *   the table      `wholesale_products` (`product_id`, `min_qty`, `max_qty`, `per_product_price`,
 *                  `store_id`), created by that module's own migration.
 *   the host seam  `app/Support/Commerce/WholesaleLinePrice.php`
 *   the layer      {@see DiscountStackPolicy::LAYER_PRICE_LIST}, declared priority **1**.
 *
 * `test_premise_the_quantity_tier_mechanism_exists_under_the_wholesale_spelling` asserts all four
 * against the live tree, so neither half of that stale row can be repeated from this file.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DEFECT THIS FILE WAS WRITTEN FOR: THE TIER OUTRANKS EVERYTHING AND SUPPRESSED NOTHING
 * -------------------------------------------------------------------------------------------------
 * `DiscountStackPolicy::higherPriorityLayersFor()` reported exactly two layers — `flash_sale` and
 * `sale_price` — and **never `price_list_tier`**, although the tier is priority 1 and the coupon is
 * priority 5. So under `HIGHEST_PRIORITY_ONLY`, a store that had explicitly asked for ONE discount
 * only still gave a coupon to a line already priced at its wholesale tier. MEASURED through
 * `POST api/{slug}/cart-list`, 5 units, a 60.00 tier and a 10% coupon:
 *
 *     before   300.00 tier price, coupon 30.00, payable 270.00   <- two discounts
 *     after    300.00 tier price, coupon  0.00, payable 300.00   <- the tier alone, as declared
 *
 * WHY IT WAS INVISIBLE. The coupon seam is asked per line by `CouponBasketAllocator`, whose
 * `discountForLine()` took `(lineTotal, productId, categoryId)` — and a tier is selected by
 * QUANTITY, which was the one input it did not have. Its own docblock argues against changing that
 * signature, because a value passed by one cart reader and not the other is how the preview and
 * the charge come to disagree. **Both readers already carry `qty` in `$coupon_lines`** (put there
 * by GAP-143/S21.4 for the tax decomposition), so the quantity is threaded from both and
 * `test_both_cart_readers_pass_the_line_quantity_to_the_coupon_seam` asserts that it is both — the
 * residual that docblock names.
 *
 * AND IT FAILS SAFE: with no quantity the tier layer is not reported, so every caller that has not
 * been taught to pass one keeps today's behaviour, which is the arm that gives the shopper MORE.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE DELIBERATELY DOES NOT CHANGE
 * -------------------------------------------------------------------------------------------------
 *   - **The tier's own arithmetic.** `per_product_price * qty` is the module's, untouched; the
 *     non-compounding of tier and campaign is already shipped and already measured
 *     (`Price002WholesaleTierLayerMeasurementTest::test_a_quantity_tier_replaces_the_base_price_and_both_product_discounts`,
 *     300.00 and not 360.00). This file adds the COUPON layer to that same rule.
 *   - **The compatibility regime.** Every case below that drives a store with no policy row pins
 *     the shipped figure, coupon included.
 *   - **Tax.** No case here carries a band, and `S21.4` / `P04-P8-02` is owner-reserved.
 *   - **Who may be charged a wholesale price.** The tier gate is quantity alone; the sibling file
 *     records that as a scope question for the owner and it is not re-opened here.
 *
 * @see \App\Support\Commerce\DiscountStackPolicy
 * @see \App\Support\Commerce\WholesaleLinePrice
 * @see \Tests\Feature\Commerce\Price002WholesaleTierLayerMeasurementTest
 */
final class Price002TierPriceBasisTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const LIST_PRICE = 100.00;

    private const SALE_PRICE = 80.00;

    private const TIER_UNIT = 60.00;

    private const TIER_MIN = 5;

    private const COUPON_PERCENT = 10.0;

    /*
    |--------------------------------------------------------------------------
    | 0. THE PREMISE — `GAP-186` IS STALE
    |--------------------------------------------------------------------------
    */

    /**
     * A QUANTITY TIER EXISTS, UNDER THE *WHOLESALE* SPELLING AND OUTSIDE `app/`.
     *
     * Four claims, each read from the tree rather than from a register row: the engine's method,
     * the table's columns, the host seam, and the declared layer. Asserted on the CAPABILITY
     * ("a price that varies with quantity") and not on the word *tier*, which is exactly the
     * dangerous-spellings mistake that made `GAP-186` read "Not located".
     */
    public function test_premise_the_quantity_tier_mechanism_exists_under_the_wholesale_spelling(): void
    {
        $engine = base_path('packages/workdo/WholesaleProduct/src/app/Models/WholesaleProduct.php');

        $this->assertFileExists($engine, 'the quantity-tier engine is not where this file says.');

        $source = $this->sourceWithoutComments($engine);

        foreach (['Wholesale_Product_price', 'min_qty', 'max_qty', 'per_product_price'] as $needle) {
            $this->assertStringContainsString($needle, $source,
                "the tier engine no longer mentions `$needle`, so the quantity break this file "
                . 'measures may have moved or gone.');
        }

        $this->assertFileExists(
            base_path('app/Support/Commerce/WholesaleLinePrice.php'),
            'the host-side seam over the vendored tier engine is gone.'
        );

        $this->assertSame(
            1,
            DiscountStackPolicy::PRIORITY[DiscountStackPolicy::LAYER_PRICE_LIST] ?? null,
            'the tier is no longer the HIGHEST declared priority. Every suppression below follows '
            . 'from that rank, so a change here changes what the rule does and must be deliberate.'
        );

        $this->loadWholesaleProduct();

        $this->assertSame(
            ['id', 'product_id', 'min_qty', 'max_qty', 'per_product_price', 'store_id', 'created_at', 'updated_at'],
            Schema::getColumnListing('wholesale_products'),
            'the tier table\'s shape changed. `PRICE-002`\'s one shipped axis is product AND '
            . 'QUANTITY; a customer, market or channel column arriving here means the requirement '
            . 'moved and this file is measuring something else.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 1. THE COUPON AND THE TIER — THE DEFECT
    |--------------------------------------------------------------------------
    */

    /**
     * UNDER ONE-DISCOUNT-ONLY, A TIER LINE GETS NO COUPON — AND ONE UNIT BELOW THE BREAK IT DOES.
     *
     * ONE STORE, ONE POLICY, ONE PRODUCT, ONE COUPON, TWO QUANTITIES. That is what makes this the
     * discriminating case rather than two measurements that happen to differ: the only thing that
     * changes between the two figures is the quantity, which is the tier's declared eligibility
     * axis.
     *
     *     qty 5   tier covers it      5 x 60.00 tier basis               300.00, no coupon
     *     qty 4   below `min_qty`     4 x 100.00 list, less a 10% coupon 360.00, coupon applied
     *
     * The product carries NO sale price and NO campaign, so the tier is the only layer that can
     * suppress anything — an earlier draft used a product with a sale price and passed BEFORE the
     * fix, because `LAYER_SALE_PRICE` was already suppressing the coupon on its own.
     *
     * 400.00 at qty 4 would mean the coupon was withheld below the break — a shopper losing their
     * coupon for a discount the engine never gave them, which is the one direction of error that
     * costs a real person money. 270.00 at qty 5 is the defect: the tier price and the coupon
     * compounding under a rule the merchant set to one discount only.
     */
    public function test_the_quantity_decides_whether_a_coupon_reaches_a_tiered_line(): void
    {
        $this->assertEqualsWithDelta(
            300.00,
            $this->payableOnATieredBasket(DiscountStackPolicy::HIGHEST_PRIORITY_ONLY, self::TIER_MIN),
            0.0001,
            'the explicitly configured store compounded a coupon onto the quantity-tier price. '
            . 'The tier is declared priority 1 and the coupon 5, so under one-discount-only the '
            . 'tier basis applies once and alone.'
        );

        $this->assertEqualsWithDelta(
            360.00,
            $this->payableOnATieredBasket(DiscountStackPolicy::HIGHEST_PRIORITY_ONLY, self::TIER_MIN - 1),
            0.0001,
            'a line BELOW the quantity break lost its coupon. The tier does not apply there, so '
            . 'nothing of higher priority is in force and the coupon is the only discount.'
        );
    }

    /** AND THE COMPATIBILITY REGIME IS UNTOUCHED: a tier line still takes its coupon. */
    public function test_the_compatibility_regime_still_gives_a_tier_line_its_coupon(): void
    {
        $this->assertEqualsWithDelta(
            270.00,
            $this->payableOnATieredBasket(null, self::TIER_MIN),
            0.0001,
            'THE COMPATIBILITY REGIME\'S CHARGE MOVED. 5 x 60.00 tier = 300.00 less a 10% coupon '
            . '= 270.00 is what every store with a tier and a coupon pays today, and the ruling\'s '
            . 'first sentence is that no existing store experiences an unannounced price increase '
            . '-- withholding a coupon is exactly that.'
        );

        [$store, $product] = $this->tieredCatalogue(null);

        $this->assertFalse(
            DiscountStackPolicy::couponIsSuppressedFor($store->id, $product->id, self::TIER_MIN),
            'the seam suppressed a coupon for a store that never configured a policy. This arm '
            . 'short-circuits before any query, which is what makes the default cost nothing.'
        );
    }

    /**
     * WITH NO QUANTITY KNOWN IT FAILS SAFE — today's behaviour, which gives the shopper more.
     *
     * Every caller that has not been taught to pass a quantity therefore keeps the shipped answer,
     * which is what makes a new argument on a money-path signature safe to land.
     */
    public function test_with_no_quantity_the_tier_layer_is_not_reported(): void
    {
        [$store, $product] = $this->tieredCatalogue(DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);

        $this->assertNotContains(
            DiscountStackPolicy::LAYER_PRICE_LIST,
            DiscountStackPolicy::higherPriorityLayersFor($store->id, $product->id),
            'the tier layer was reported with no quantity to select it by. A tier is chosen by '
            . 'quantity; reporting it without one guesses, and guessing in this direction '
            . 'withholds a shopper\'s coupon.'
        );
    }

    /** A product of ANOTHER store is not tier-priced here, whatever rows it carries. */
    public function test_a_tier_of_another_store_does_not_suppress_this_stores_coupon(): void
    {
        [$mine] = $this->tieredCatalogue(DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);
        [, $theirs] = $this->tieredCatalogue(DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);

        $this->assertSame(
            [],
            DiscountStackPolicy::higherPriorityLayersFor($mine->id, $theirs->id, self::TIER_MIN),
            'another tenant\'s product reported layers into this store\'s pricing rule. `Product` '
            . 'is not in `config/tenancy.php`\'s `scoped_models` and `null_tenant` is `open`, so '
            . 'the store predicate has to be written in the method -- CLAUDE.md §1.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 2. THE SEAM, AND THE RESIDUAL ITS DOCBLOCK NAMED
    |--------------------------------------------------------------------------
    */

    /**
     * BOTH CART READERS PASS THE LINE QUANTITY — the residual `CouponBasketAllocator`'s own
     * docblock named when it argued against changing this signature.
     *
     * *"The two do not even iterate in the same order, so a value passed by one and not the other
     * is how the shopper's preview and the charge come to disagree."* That is a property of two
     * files and cannot be driven from one basket, so it is asserted over the source — with
     * comments stripped, because this very paragraph names the call it is looking for and a naive
     * search would be satisfied by prose about it (`CLAUDE.md` §3).
     */
    public function test_both_cart_readers_pass_the_line_quantity_to_the_coupon_seam(): void
    {
        foreach ([
            'app/Models/Cart.php' => 'the GUEST / storefront reader',
            'app/Http/Controllers/Api/ApiController.php' => 'the signed-in API reader',
        ] as $file => $what) {
            $source = $this->sourceWithoutComments(base_path($file));

            $this->assertMatchesRegularExpression(
                '/discountForLine\(\s*\$linePrice\s*,\s*\$line\[.product_id.\]\s*,\s*'
                . '\$line\[.category_id.\]\s*,\s*\$line\[.qty.\][^)]*\)/',
                $source,
                "$what ($file) does not pass the line quantity to the coupon seam. A tier is "
                . 'selected by quantity, so this reader would price a tier line with its coupon '
                . 'still applied while the other withheld it -- the preview and the charge '
                . 'disagreeing, which is the failure this project has already paid for twice.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 3. THE CHARGE, THROUGH THE SHIPPED CART READER
    |--------------------------------------------------------------------------
    */

    /**
     * PREMISE, MEASURED WHERE IT IS IN FORCE: the request charges the DECLARED TIER BASIS.
     *
     * No coupon, 5 units, a 100.00 list price and a 60.00 tier from `min_qty` 5. 300.00 can only
     * be the tier basis; 500.00 would be the host engine, i.e. the module not reached, and every
     * figure in this file would then be measuring nothing. This runs through the slug route, which
     * is the only branch on which `module_is_active()` reads the store's plan rather than whoever
     * happens to be signed in.
     */
    public function test_premise_the_tier_basis_is_what_the_request_charges(): void
    {
        $this->assertEqualsWithDelta(
            300.00,
            $this->payableOnATieredBasket(DiscountStackPolicy::HIGHEST_PRIORITY_ONLY, self::TIER_MIN, false),
            0.0001,
            'premise: the quantity-tier price is not what the shipped cart reader charged. '
            . '500.00 means the price-list module was not reached and nothing below is measuring '
            . 'the tier at all.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | FIXTURE
    |--------------------------------------------------------------------------
    */

    /**
     * A store with `WholesaleProduct` reachable and loaded, one tiered product, and the policy as
     * given.
     *
     * @param  string|null  $mode  null = the compatibility regime, i.e. no policy row
     * @return array{0: Store, 1: Product}
     */
    private function tieredCatalogue(?string $mode): array
    {
        [$merchant, $store] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct();

        if ($mode !== null) {
            DB::table('settings')->insert([
                'name' => DiscountStackPolicy::SETTING, 'value' => $mode,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            (new Setting)->flushCache();
        }

        $this->assertSame(
            $mode ?? DiscountStackPolicy::LEGACY_COMPATIBILITY_MODE,
            DiscountStackPolicy::modeFor($store->id),
            'premise: the policy under test is the one the engine reads.'
        );

        /*
         * `sale_price => 0` AND NO CAMPAIGN, so the TIER is the only layer that can suppress a
         * coupon. With a sale price the line already carries `LAYER_SALE_PRICE` and every
         * assertion below would hold whether or not the tier layer is reported -- an earlier
         * draft did exactly that and passed before the fix. `J17` means the blank sale price is
         * read as absent and `WholesaleLinePrice` charges the LIST price below the break.
         */
        $product = $this->product($store, ['sale_price' => 0]);
        $this->tier($product, $store, self::TIER_MIN, 100, self::TIER_UNIT);

        return [$store, $product];
    }

    /** The payable total for `$qty` tiered units, with a 10% coupon unless asked otherwise. */
    private function payableOnATieredBasket(?string $mode, int $qty, bool $withCoupon = true): float
    {
        [$store, $product] = $this->tieredCatalogue($mode);
        $coupon = $withCoupon ? $this->coupon($store, self::COUPON_PERCENT) : null;

        $shopper = Customer::forceCreate([
            'first_name' => 'T', 'last_name' => 'Basis',
            'email' => 'tb-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        Cart::forceCreate([
            'customer_id' => $shopper->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => $qty, 'price' => self::TIER_UNIT, 'store_id' => $store->id,
        ]);
        (new Cart)->flushCache();

        /*
         * NO `engineFor()` PREMISE HERE, deliberately, and the reason is a trap worth recording:
         * `module_is_active()` reads the store's `plans.modules` only on the `storeSlug`/`slug`
         * ROUTE branch and otherwise resolves its principal from `Auth::check()` -- so called
         * from a test body with nobody signed in it answers FALSE while the `add_on_managers`
         * row, `Module::has()`, `isEnabled()` and `getByStatus()` all read true (CLAUDE.md §1,
         * "Tests and modules"). An in-body assertion therefore fails against a request that is
         * about to resolve the engine correctly. `test_premise_the_tier_basis_is_what_the_request
         * _charges` drives the premise where it is actually in force, and the figures below are
         * themselves only reachable through the tier basis: an unmoduled charge is 5 x 100.00.
         */
        $token = $shopper->createToken('tb')->plainTextToken;

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $store->slug . '/cart-list', $coupon === null ? [
                'customer_id' => $shopper->id,
            ] : [
                'customer_id' => $shopper->id,
                'coupon_code' => $coupon->coupon_code,
                'coupon_info' => ['coupon_id' => $coupon->id],
            ]);

        $this->assertSame(200, $response->status(),
            'premise: the cart reader answered 200. Body: ' . $response->getContent());

        /*
         * `total_sub_price`, NOT `total_final_price` -- AND THE WRONG KEY READ AS A CORRECT CHARGE.
         *
         * Measured here: a 10% coupon on a 300.00 tiered basket answers
         * `total_final_price = "300.00"` with `total_coupon_price = 30` and
         * `total_sub_price = "270.00"`, so reading the first key makes a store that DID take its
         * coupon look like a store that did not -- the exact direction of error this file is
         * about. `ApiController::cart_list()` says so where it sets them ("`total_final_price`
         * stays the gross figure the storefront prints and `total_sub_price` stays the payable"),
         * `OrderTotalCouponTest::test_the_cart_key_named_total_final_price_is_the_pre_coupon_subtotal`
         * pins it, and `total_sub_price` is what `PaymentService::getProductStatus()` carries into
         * `orders.final_price`. The payable is the figure the owner's ruling speaks about.
         */
        $total = $response->json('data.total_sub_price');

        $this->assertNotNull($total,
            'premise: the reader published a payable total. Body: ' . $response->getContent());

        $this->flushHeaders();

        return round((float) $total, 2);
    }

    /**
     * A merchant and store whose PLAN carries `$planModules`.
     *
     * `module_is_active()` takes a different path on a route carrying `{slug}`: it resolves the
     * store's owner, reads `plans.modules`, and ignores `ActivatedModule()` entirely. So the
     * plan's column is the switch on a storefront route.
     *
     * @return array{0: User, 1: Store}
     */
    private function tenant(string $planModules = ''): array
    {
        Mail::fake();

        [$merchant, $store] = $this->makeTenant();

        $planId = (int) DB::table('plans')->insertGetId([
            'name' => 'tb-' . uniqid(), 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
            'shipping_method' => 'off', 'modules' => $planModules,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        (new Setting)->flushCache();

        return [$merchant, $store];
    }

    /**
     * Register AND load `WholesaleProduct`, then run its own migration.
     *
     * Two separate mechanisms, as `CLAUDE.md` records: the `add_on_managers` row controls
     * REACHABILITY (`Module::getByStatus(1)` IS that table) and `loadAddons()` controls whether
     * the provider and the class are LOADED. A test inserting only the row gets a module
     * `module_is_active()` admits and whose class is missing. Idempotent, because several cases
     * build more than one store.
     */
    private function loadWholesaleProduct(): void
    {
        if (! AddOnManager::where('module', 'WholesaleProduct')->exists()) {
            AddOnManager::create([
                'module' => 'WholesaleProduct', 'name' => 'WholesaleProduct',
                'monthly_price' => 0, 'yearly_price' => 0, 'is_enable' => 1,
                'package_name' => 'wholesale-product',
            ]);
        }

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->invoke($provider, ['WholesaleProduct']);

        if (! Schema::hasTable('wholesale_products')) {
            /* The module's OWN migration object, `up()` called directly: `RefreshDatabase`
               migrates before the addon is loaded, and `Artisan::call('migrate', ['--path' => …])`
               is a silent no-op from inside the suite. A hand-copied schema here would make
               `per_product_price`'s type a property of this test. */
            $migration = require base_path(
                'packages/workdo/WholesaleProduct/src/database/migrations/'
                . '2024_04_19_121859_create_wholesale_products_table.php'
            );
            $migration->up();
        }

        $this->assertTrue(Schema::hasTable('wholesale_products'),
            'premise: the module\'s own migration created its table, so every tier figure is read '
            . 'through the shipped schema.');
    }

    /** @param array<string, mixed> $overrides */
    private function product(Store $store, array $overrides = []): Product
    {
        return Product::forceCreate($overrides + [
            'name' => 'tb product', 'slug' => 'tb-' . strtolower(substr(uniqid(), -10)),
            'price' => self::LIST_PRICE, 'sale_price' => self::SALE_PRICE,
            'product_stock' => 500, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    /** A quantity-break row — `PRICE-002`'s tier mechanism, as the module models it. */
    private function tier(Product $product, Store $store, int $minQty, int $maxQty, float $perUnit): void
    {
        DB::table('wholesale_products')->insert([
            'product_id' => $product->id, 'min_qty' => $minQty, 'max_qty' => $maxQty,
            'per_product_price' => $perUnit, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function coupon(Store $store, float $percent): Coupon
    {
        $id = DB::table('coupons')->insertGetId([
            'coupon_name' => 'TB', 'coupon_code' => 'TB-' . strtoupper(substr(uniqid(), -8)),
            'coupon_type' => 'percentage', 'discount_amount' => $percent,
            'coupon_limit' => 100, 'coupon_limit_user' => 100,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'free_shipping_coupon' => 0, 'status' => 1, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (new Coupon)->flushCache();

        return Coupon::withoutGlobalScopes()->findOrFail($id);
    }
}
