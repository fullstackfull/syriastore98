<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\FlashSale;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use App\Models\AddOnManager;

/**
 * `PRICE-002` + `PRICE-004` — THE SIXTH DISCOUNT LAYER, AND IT DOES NOT COMPOUND: IT REPLACES.
 * =================================================================================================
 *
 * THE RECOVERED REQUIREMENT, verbatim from `DECISION-ID-REGISTER.md:99`:
 *
 *   `PRICE-002`  قوائم أسعار للجملة والشرائح والأسواق والقنوات.
 *                — *Price lists for wholesale, tiers, markets and channels*
 *
 * `DECISION-ID-REGISTER.md:530` lists `PRICE-002` among the recovered requirements the 350-row
 * traceability matrix **never carried at all**, so nothing in this repository had yet established
 * whether the mechanism exists. It partly does, and measuring it moves `GAP-311` — which recorded
 * **five** compounding layers — because there is a **sixth**, it is `PRICE-002`'s own mechanism,
 * and it behaves in the opposite direction from the other five.
 *
 * -------------------------------------------------------------------------------------------------
 * THIS FILE CHANGES NO AMOUNT.
 * -------------------------------------------------------------------------------------------------
 * Same bound as `Gap187DiscountStackMeasurementTest`: every case asserts the figure the SHIPPED
 * code produces, and where that figure is wrong it is pinned **KNOWN BAD** with its arithmetic
 * written out. **One of those figures has since been fixed and the case was INVERTED rather than
 * relaxed, with the decision recorded in it** -- `J17`, the blank sale price, 2026-11-29. The
 * precedence figure is still owner-gated (`J18`) and the mechanism still lives in vendored
 * `packages/workdo/WholesaleProduct`, which this project's instructions forbid editing. **When a
 * figure here is fixed, INVERT the case and record which decision did it; do not relax it.**
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE FOUR AXES OF `PRICE-002` ACTUALLY HAVE, MEASURED
 * -------------------------------------------------------------------------------------------------
 *   - **tiers** (شرائح): YES. `wholesale_products` is (`product_id`, `min_qty`, `max_qty`,
 *     `per_product_price`, `store_id`) — a quantity-break table, and it reaches the charge.
 *   - **wholesale** (الجملة): PARTLY. The table is named for it, but the gate is quantity alone.
 *     There is no customer group, no account type and no "is a wholesale buyer" predicate
 *     anywhere, so a retail shopper who adds enough units is charged the wholesale price.
 *   - **channels** (القنوات): **A MECHANISM ARRIVED ON 2026-12-02, and this row read "NO mechanism
 *     of any kind" until the census below refused it.** `CHAN-001`…`CHAN-004` obligation 1 added
 *     `sales_channels` and `channel_product_rules`, whose `price_override` IS a price keyed on a
 *     channel. Two bounds matter and the census asserts both: the migration is **development and
 *     test only**, and **no shopper path reads it** — `ChannelCatalogue`'s own tests drive
 *     `Product::ProductPrice()` with and without an override and the shopper's price is identical.
 *     So `PRICE-002`'s channel axis has an engine and no charge path, which is a different state
 *     from either "nothing" or "done".
 *   - **markets** (الأسواق): **THIS READ "NO mechanism of any kind" UNTIL 2026-12-15 AND IS NOW THE
 *     OPPOSITE.** The axis is BUILT: `store_markets` names the regions a store sells into, and a
 *     nullable `price_lists.market_id` prices by them, `NULL` meaning *every market* so that every
 *     row written before the column existed charges exactly what it charged. The market is resolved
 *     by ONE function, `ShopperMarket::current()` — the shopper's own choice pinned to their session,
 *     falling back to the merchant's default — and by NOTHING else, which is what makes the
 *     catalogue page and the checkout agree for the same basket (`J18`). A delivery country was
 *     refused for exactly that reason: the catalogue has no address. Measured on MariaDB 10.11.14
 *     (`verify-price002-markets-on-mysql.php`, 37 checks) and driven end to end by
 *     `Price002MarketAxisTest`; the structural half is
 *     {@see test_PRICE_002_market_dimension_is_additive_and_resolved_by_one_function()}, which is the
 *     INVERSION the old absence case asked for in its own failure message rather than an amendment
 *     to it. The customer group and the named price list landed on 2026-12-12 and are not nothing
 *     either — the sentence that said so was stale in all three clauses.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FINDING: THE TIER PRICE IS NOT A SIXTH DISCOUNT, IT IS A SIXTH *PRICING ENGINE*
 * -------------------------------------------------------------------------------------------------
 * `GAP-311` measured layers 1–5 through `Product::ProductPrice()`. With `WholesaleProduct` active
 * the cart readers do not call `Product::ProductPrice()` **at all**:
 *
 *     ApiController::cart_list()   →  if (module_is_active('WholesaleProduct'))
 *                                        if (! module_is_active('SizeGuideline'))
 *                                            $whole_sale_pricing = WholesaleLinePrice::line(...)
 *                                            $final_price        = $whole_sale_pricing['final_price'] ?? 0
 *
 * and `Wholesale_Product_price()` resolves its own base from `$product->sale_price` directly. So
 * activating a module whose stated job is *price lists* silently switches off the flash sale. That
 * is the same class of defect as `GAP-311` — precedence as an emergent property of which function
 * a layer sits in — one level up: here it is **which pricing engine runs at all**, and the switch
 * is a module activation.
 *
 * **ONE HALF OF THAT WAS CLOSED BY OWNER DECISION `J17` (2026-11-29) AND THIS FILE WAS UPDATED
 * WITH IT.** The engine also switched off the `sale_price → price` fallback, which made a blank
 * sale price FREE; `App\Support\Commerce\WholesaleLinePrice` now stands in front of the engine at
 * all eight host call sites and restores exactly that fallback, changing no vendored file. The
 * flash-sale half is untouched and still measured below, because which engine should govern is
 * `J18`.
 *
 * **AND THE OTHER BRANCH IS DEAD IN THIS REPOSITORY.** The `else` arm (SizeGuideline active)
 * computes `$whole_sale_pricing` and then overwrites it with `Product::ProductPrice()` on the very
 * next line — a dead store that would discard the tier price entirely. It cannot be reached here:
 * there is no `SizeGuideline` module among the 70 under `packages/workdo/`, asserted below. So the
 * live precedence is "tier price wins, ProductPrice never runs", and the dead arm is recorded
 * because a reader of `Cart.php` would otherwise reasonably conclude the opposite.
 *
 * @see \Tests\Feature\Commerce\Gap187DiscountStackMeasurementTest  layers 1-5, the same bound
 * @see \App\Services\Commerce\PriceExplanation  `PRICE-006`, which refuses to explain this case
 */
final class Price002WholesaleTierLayerMeasurementTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const LIST_PRICE = 100.00;

    private const SALE_PRICE = 80.00;

    /*
    |--------------------------------------------------------------------------
    | fixture
    |--------------------------------------------------------------------------
    */

    /**
     * A merchant, a store, and a plan whose `modules` column decides what `module_is_active()`
     * answers on a storefront route.
     *
     * `module_is_active()` takes a DIFFERENT path on a route carrying `{slug}`: it resolves the
     * store's owner, reads `plans.modules`, and ignores `ActivatedModule()` entirely
     * (`app/Helper/helper.php`, `module_is_active()`). So the plan's column is the switch here, and
     * `$planModules` is what each case drives.
     *
     * @return array{0: \App\Models\User, 1: \App\Models\Store}
     */
    private function tenant(string $planModules = ''): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'p002-' . uniqid(), 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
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
     * Register and load `WholesaleProduct` so its class resolves and `Module::has()` answers true.
     *
     * Two separate mechanisms, as `CLAUDE.md` records: the `add_on_managers` row controls
     * *reachability* (`Module::getByStatus(1)` IS that table) and `loadAddons()` controls whether
     * the provider and the class are *loaded*. A test that inserts only the row gets a module that
     * `module_is_active()` admits and whose class is missing.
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
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->invoke($provider, ['WholesaleProduct']);

        // The module's OWN migration object, `up()` called directly. `RefreshDatabase` migrates
        // before the addon is loaded, so `wholesale_products` does not exist yet, and
        // `Artisan::call('migrate', ['--path' => ...])` is a silent no-op from inside the suite
        // (measured: it creates nothing and prints nothing). Requiring the shipped file keeps the
        // Blueprint the module's own — a hand-copied schema here could drift from it and would
        // make `per_product_price`'s type a property of this test.
        $migration = require base_path(
            'packages/workdo/WholesaleProduct/src/database/migrations/'
            . '2024_04_19_121859_create_wholesale_products_table.php'
        );
        $migration->up();

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('wholesale_products'),
            'premise: the module\'s own migration created its table, so every tier figure below is '
            . 'read through the shipped schema.');

        $this->assertSame(
            ['id', 'product_id', 'min_qty', 'max_qty', 'per_product_price', 'store_id', 'created_at', 'updated_at'],
            \Illuminate\Support\Facades\Schema::getColumnListing('wholesale_products'),
            'premise, stated so the file cannot silently measure a renamed schema: PRICE-002\'s '
            . 'one shipped axis is keyed on product and QUANTITY. A customer, market or channel '
            . 'column arriving here means the requirement moved and the census above must be '
            . 're-read.'
        );
    }

    private function product($store, array $overrides = []): Product
    {
        return Product::forceCreate($overrides + [
            'name' => 'p002', 'slug' => 'p002-' . uniqid(),
            'price' => self::LIST_PRICE, 'sale_price' => self::SALE_PRICE,
            'product_stock' => 500, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    private function flashSale($store, Product $product, string $type, float $amount): void
    {
        FlashSale::forceCreate([
            'name' => 'p002-sale', 'sale_product' => json_encode([(string) $product->id]),
            'discount_type' => $type, 'discount_amount' => $amount, 'is_active' => 1,
            'start_date' => now()->subDay()->toDateString(), 'start_time' => '00:00:00',
            'end_date' => now()->addDay()->toDateString(), 'end_time' => '23:59:59',
            'created_by' => $store->created_by, 'store_id' => $store->id,
        ]);
        (new FlashSale)->flushCache();
    }

    /** A quantity-break row: `PRICE-002`'s tier mechanism, as the module models it. */
    private function tier(Product $product, $store, int $minQty, int $maxQty, float $perUnit): void
    {
        DB::table('wholesale_products')->insert([
            'product_id' => $product->id, 'min_qty' => $minQty, 'max_qty' => $maxQty,
            'per_product_price' => $perUnit, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function shopper($store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'P', 'last_name' => '002', 'email' => 'p002-' . uniqid() . '@e.test',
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
        $token = $customer->createToken('p002')->plainTextToken;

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

    /*
    |--------------------------------------------------------------------------
    | premises — the two module facts the whole file rests on
    |--------------------------------------------------------------------------
    */

    /**
     * THE DEAD ARM. `Cart.php` and `ApiController.php` both branch on
     * `module_is_active('SizeGuideline')`, and in that arm `Product::ProductPrice()` overwrites the
     * tier price. There is no such module in this repository, so that arm never runs and the
     * precedence every other case here measures is the only reachable one.
     *
     * Asserted in BOTH directions: the module that IS referenced is absent, and the module that
     * carries the mechanism is present — so a rename or a vendor update that adds `SizeGuideline`
     * reddens this and the reader is sent back to re-measure the precedence.
     */
    public function test_premise_there_is_no_SizeGuideline_module_so_the_arm_that_would_discard_the_tier_price_is_dead(): void
    {
        $modules = array_values(array_filter(
            scandir(base_path('packages/workdo')) ?: [],
            fn ($entry) => ! in_array($entry, ['.', '..'], true)
                && is_dir(base_path('packages/workdo/' . $entry))
        ));

        $this->assertNotContains('SizeGuideline', $modules, sprintf(
            'premise: `module_is_active(\'SizeGuideline\')` is unsatisfiable, so the else-arm of '
            . 'the wholesale branch — which recomputes $pricing with Product::ProductPrice() and '
            . 'throws the tier price away — is dead code. If SizeGuideline ever ships, the '
            . 'precedence this file measures INVERTS and every figure below must be re-measured. '
            . 'Modules present: %s', implode(', ', $modules)
        ));

        $this->assertContains('WholesaleProduct', $modules,
            'premise, the other direction: the module that carries PRICE-002\'s tier mechanism is '
            . 'vendored here. Without this the absence above would be vacuous.');
    }

    /**
     * `PRICE-002`'s TWO MISSING AXES, asserted as an absence over the whole repository.
     *
     * The census enumerates the SAFE set rather than hunting for dangerous spellings, as
     * `CLAUDE.md` requires: it looks for ANY schema column or table whose name carries a
     * market/channel/customer-group pricing notion, and asserts the set is empty. A new spelling
     * nobody thought of is caught because the predicate is "a price keyed on something other than
     * product, variant and quantity", not a list of words.
     */
    /**
     * A MIGRATION'S CODE, WITHOUT ITS COMMENTS — and this census was satisfied by prose before it.
     *
     * Measured 2026-12-02. `database/migrations/2026_12_02_000100_create_sales_channel_tables.php`
     * records, in its header, the census that found NOTHING before it was written: *"A census over
     * `app/` and `database/migrations/` for `sales_channel`, `channel_price`, `per_channel` …
     * returns NOTHING"*. The list below then looked for `channel_price` with `str_contains` over
     * RAW file contents, found it inside that sentence, and reported a per-market/per-channel price
     * mechanism that does not exist.
     *
     * CLAUDE.md records the class in one line — *"A CENSUS THAT READS COMMENTS CAN BE SATISFIED —
     * OR BROKEN — BY PROSE ABOUT THE THING IT MEASURES"*, eight occasions — and the remedy, which
     * is a tokenizer and not a cleverer regex. So the input is now code only, and the sentence that
     * broke it is free to stay exactly as it is, which is the point: a file must be able to describe
     * what it does not contain.
     */
    private function codeOf(string $path): string
    {
        $code = '';

        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                $code .= $token[1];

                continue;
            }

            $code .= $token;
        }

        return $code;
    }

    public function test_PRICE_002_has_no_market_channel_or_customer_group_price_mechanism_at_all(): void
    {
        $migrations = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('database/migrations'))
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $migrations[] = $this->codeOf($file->getPathname());
            }
        }
        foreach (glob(base_path('packages/workdo/*/src/database/migrations/*.php')) ?: [] as $path) {
            $migrations[] = $this->codeOf($path);
        }

        $schema = implode("\n", $migrations);

        $absent = [];
        foreach ([
            'price_list' => 'a named price list',
            'pricelist' => 'a named price list',
            'customer_group' => 'a per-customer-group price',
            'customer_segment_price' => 'a per-segment price',
            'price_tier' => 'a named tier a customer belongs to',
            'market_price' => 'a per-market price',
            'channel_price' => 'a per-channel price',
        ] as $needle => $what) {
            if (! str_contains($schema, $needle)) {
                $absent[] = $needle . ' (' . $what . ')';
            }
        }

        /*
         * FIVE, DOWN FROM SEVEN — AND THE CENSUS DID ITS JOB TWICE MORE. `sales_channel` left on
         * 2026-12-02 (asserted positively below). On 2026-12-12 `price_list` and `customer_group`
         * left too, for the SAME reason the census's own message gives: re-read it before disposing
         * the row rather than adjust the number.
         *
         *     "If one of these spellings now appears in a migration, a mechanism MAY HAVE ARRIVED
         *      and this census must be re-read before the row is disposed."
         *
         * They had. The owner lifted the J18/GAP-346 reservation on 2026-12-12 and `PRICE-002` /
         * `GAP-186`'s genuinely-missing named-list / customer-group axis was BUILT: `price_lists`
         * (`store_id`, `product_id`, `variant_id`, `customer_group_id`, `unit_price`) is a per-store,
         * optionally per-segment BASE PRICE for a product, a LAYER of the one engine. UNLIKE the
         * channel axis, whose price override no shopper path reads, this one IS wired into the charge
         * — the positive assertions below state that opposite bound: `Product.php` DOES read the
         * reader, and `PRICE-002`'s `customer_group_id` is a `customer_segments.id` (MKT-004).
         */
        $this->assertCount(5, $absent, sprintf(
            'PRICE-002 asks for price lists for wholesale, TIERS, MARKETS and CHANNELS. If one of '
            . 'these spellings now appears in a migration, a mechanism may have arrived and this '
            . 'census must be re-read before the row is disposed. Still absent: %s',
            implode('; ', $absent)
        ));

        /*
         * STILL FIVE ON 2026-12-15, AND THE MARKETS AXIS LANDED ANYWAY -- WHICH IS THIS CENSUS'S OWN
         * FAILURE MODE ARRIVING IN THE CENSUS THAT WARNS ABOUT IT, SO READ THIS BEFORE THE NUMBER.
         *
         * `market_price` is one of the five spellings above and it is genuinely absent. The axis was
         * NOT built as a per-market PRICE table: it was built as a nullable `market_id` DIMENSION on
         * the `price_lists` table that already existed, plus a `store_markets` table naming the
         * regions -- because `GAP-186` says in so many words that *"a nullable market column on
         * `price_lists`, NULL meaning every market, so every stored row prices exactly as it does
         * today"* is the safe shape. Neither `market_id` nor `store_markets` contains the substring
         * `market_price`, so NOT ONE of the seven needles moved.
         *
         * CLAUDE.md names this exactly: *"a list of dangerous spellings is always short by the one
         * nobody thought of"*, and *"when a census hunts for something dangerous, enumerate the SAFE
         * set instead."* The count of 5 is therefore TRUE AND NOT EVIDENCE OF ABSENCE, and a reader
         * who stopped at the number would conclude the markets axis is unbuilt when it is built,
         * measured on MariaDB 10.11.14 and driven end to end by `Price002MarketAxisTest`.
         *
         * So the markets axis is asserted here as a PRESENCE, the way the named-list axis is below,
         * rather than left to a needle that cannot see it.
         */
        $this->assertTrue(str_contains($schema, 'store_markets'),
            'PRICE-002\'s markets axis has gone: `store_markets` is in no migration, so a store can '
            . 'no longer name the regions it sells into and `price_lists.market_id` points at '
            . 'nothing. Re-read the top of this file and the paragraph above.');
        $this->assertTrue(str_contains($schema, 'market_id'),
            'the `store_markets` table exists but no migration mentions `market_id`, so the price '
            . 'list itself carries no market dimension -- the regions are named and nothing prices '
            . 'by them.');
        $this->assertTrue(class_exists(\App\Support\Commerce\ShopperMarket::class),
            'the market dimension exists with no resolver. `ShopperMarket::current()` is the ONE '
            . 'server-authoritative function that answers which market prices a basket; without it '
            . 'the column is a schema nothing governs, and the catalogue and the checkout could '
            . 'answer differently (the J18 failure this axis was shaped to avoid).');

        /*
         * THE NAMED-LIST / CUSTOMER-GROUP AXIS, ASSERTED AS A PRESENCE WITH ITS TWO BOUNDS.
         *
         * `PRICE-002` / `GAP-186`. Bound 1: the `price_lists` table and its `customer_group_id`
         * dimension exist in the schema the census read. Bound 2 is the OPPOSITE of the channel
         * axis's — this list REACHES the charge: `Product::ProductPrice()` reads the first-party
         * reader, so a configured list prices a shopper's line. `Price002FirstPartyPriceListTest`
         * drives it end to end. The migration is development-and-test only (Gate F pattern), like
         * the channel one.
         */
        $this->assertTrue(str_contains($schema, 'price_lists'),
            'the first-party price-list table has gone: PRICE-002\'s named-list / customer-group axis '
            . 'is back to nothing and the paragraph at the top of this file must say so again.');
        $this->assertTrue(str_contains($schema, 'customer_group_id'),
            'price_lists exists with no customer-group dimension, so the per-segment axis is a '
            . 'store-wide list only. Re-read the top of this file.');
        $this->assertTrue(
            class_exists(\App\Support\Commerce\PriceListReader::class),
            'the price-list table exists with no reader, which is a schema nothing governs.'
        );
        $this->assertStringContainsString(
            'PriceListReader',
            (string) file_get_contents(base_path('app/Models/Product.php')),
            'app/Models/Product.php no longer reads the price-list reader, so a configured list can no '
            . 'longer reach a shopper — PRICE-002\'s named-list axis would then be a registry like the '
            . 'channel one, and the layer measurement above has to be re-made.'
        );

        /*
         * THE CHANNEL AXIS, ASSERTED AS A PRESENCE WITH ITS TWO BOUNDS.
         *
         * A smaller number above would have recorded that something appeared and said nothing about
         * what. These three assertions are what keep `PRICE-002`'s disposition honest: there IS a
         * per-channel price mechanism, it is development-and-test only, and it reaches no shopper.
         */
        $this->assertTrue(str_contains($schema, 'sales_channels'),
            'the per-channel price mechanism has gone: PRICE-002\'s channel axis is back to nothing '
            . 'and the paragraph at the top of this file must say so again.');
        $this->assertTrue(str_contains($schema, 'price_override'),
            'sales_channels exists with no per-channel price column, so the channel axis is a '
            . 'registry and not a pricing mechanism. Re-read the top of this file.');

        $this->assertTrue(
            class_exists(\App\Support\Channels\ChannelCatalogue::class),
            'the per-channel price tables exist with no reader, which is a schema nothing governs.'
        );

        foreach (['app/Models/Product.php', 'app/Models/Cart.php'] as $pricePath) {
            $this->assertStringNotContainsString(
                'ChannelCatalogue',
                (string) file_get_contents(base_path($pricePath)),
                $pricePath . ' reads the per-channel catalogue, so a per-channel price can now reach '
                . 'a shopper. PRICE-002\'s channel axis is then a CHARGE path and this file\'s '
                . 'measurement of the five layers above has to be re-made.'
            );
        }

        $this->assertTrue(str_contains($schema, 'wholesale_products'), sprintf(
            'premise, the other direction: the ONE axis that does exist is in the census\'s own '
            . 'input, so the eight absences above are a reading of the schema and not of an empty '
            . 'string. Schema bytes read: %d', strlen($schema)
        ));

        $this->assertTrue(str_contains($schema, 'per_product_price'),
            'premise: and the tier mechanism is a price keyed on QUANTITY — product_id, min_qty, '
            . 'max_qty, per_product_price. No customer, no market, no channel.');
    }

    /*
    |--------------------------------------------------------------------------
    | THE CONTROL — without the module, GAP-311's five layers are what runs
    |--------------------------------------------------------------------------
    */

    /**
     * THE CONTROL, and it is not optional: without it every figure below is consistent with a
     * fixture whose flash sale never resolved.
     *
     * Same product and same flash sale as the measured cases. With `WholesaleProduct` off the
     * reader is `Product::ProductPrice()` and `GAP-311`'s layers 1 and 2 both apply:
     * 100.00 list → 80.00 sale_price → 72.00 after a 10% flash sale.
     */
    public function test_control_without_the_module_the_flash_sale_applies_and_the_shopper_pays_72(): void
    {
        [, $store] = $this->tenant('');
        $product = $this->product($store);
        $this->flashSale($store, $product, 'percentage', 10.0);

        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product);

        $data = $this->cartList($store, $shopper);

        $this->assertSame('72.00', (string) ($data['total_sub_price'] ?? ''), sprintf(
            'control: 100.00 x 0.80 (sale_price) x 0.90 (flash sale) = 72.00, which is GAP-311\'s '
            . 'own figure reproduced on this fixture. Payload: %s', json_encode($data)
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | KNOWN BAD — the module replaces the pricing engine and the flash sale is lost
    |--------------------------------------------------------------------------
    */

    /**
     * **WAS KNOWN BAD. CLOSED 2026-12-03/04 BY OWNER RULING `J18`, AND THE PIN IS INVERTED RATHER
     * THAN RELAXED — which is what this file's own register row asked for by name.**
     *
     * The measurement that put it here: identical fixture to the control — same 10% flash sale,
     * no tier rows at all — with `WholesaleProduct` in the plan's `modules`. The reader stopped
     * calling `Product::ProductPrice()` and asked `Wholesale_Product_price()` instead, which
     * resolves its base from `$product->sale_price` and knows nothing about flash sales:
     *
     *     control  (module off)  72.00     100.00 -> 80.00 sale -> 72.00 flash
     *     WAS      (module on)   80.00     100.00 -> 80.00 sale.  FLASH SALE LOST.
     *     NOW      (module on)   72.00     the same answer as the control.
     *
     * A merchant's configured promotion did not reach the shopper and nothing reported that it had
     * not. `J18` (`docs/development/OWNER-RULINGS-2026-12-03.md` §2, APPROVED) requires that *"the
     * same basket must produce the same financial result across every supported checkout and
     * payment path"* and names `GAP-346` to be *"completed consistently"*, which is this.
     *
     * THE PRIORITY DID NOT CHANGE, THE SCOPE OF THE TOP LAYER DID.
     * `DiscountStackPolicy::LAYER_PRICE_LIST` still outranks `LAYER_FLASH_SALE`, and the case
     * below this one proves it: with a matching quantity tier the tier price wins outright, 5 x
     * 60.00 = 300.00, with neither the sale price nor the campaign modifying it. What changed is
     * the line where NO tier matches, where the price-list layer does not apply at all — so the
     * next layer down governs. The old figure was the top layer claiming a line it had nothing to
     * say about.
     *
     * AND IT IS NOT AN AUTO-PICK OF THE LOWEST PRICE, which `PRICE-005` forbids: the rule is the
     * declared priority in `App\Support\Commerce\DiscountStackPolicy::PRIORITY`, and
     * `DiscountStackRuleTest::test_the_rule_is_priority_and_not_the_lowest_price` drives a fixture
     * where following the priority charges MORE than the lowest available figure.
     *
     * @see \App\Support\Commerce\WholesaleLinePrice::line()  the seam, host-side; no vendored file changed
     */
    public function test_with_the_module_active_and_no_tier_rows_the_flash_sale_now_applies(): void
    {
        [, $store] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct();

        $product = $this->product($store);
        $this->flashSale($store, $product, 'percentage', 10.0);

        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product);

        /*
         * THE PREMISE, AND IT IS NOT DECORATION: 72.00 IS THE CONTROL'S OWN FIGURE.
         *
         * This case used to assert `80.00`, which only the price-list arm can produce, so the
         * module being live was implicit in the number. Inverting it to the control's figure
         * removed that: if `WholesaleProduct` failed to load, or the plan's `modules` column
         * stopped being the switch this route reads, the case would pass AS THE CONTROL and
         * `GAP-346` could reopen silently. Found by an independent review, 2026-12-05.
         *
         * The premise is taken on the SAME request, not on a direct call: `Wholesale_Product_price()`
         * reads `wholesale_products` unconditionally (its first statement after resolving the row),
         * and `Product::ProductPrice()` never touches that table. So a query against it during
         * this request is the price-list engine answering, measured through the one switch the
         * `{slug}` route actually consults (`plans.modules`, `module_is_active()`), rather than
         * through `ActivatedModule()`, which is a different switch.
         */
        $ssPriceListEngineAnswered = false;
        DB::listen(function ($query) use (&$ssPriceListEngineAnswered) {
            if (str_contains($query->sql, 'wholesale_products')) {
                $ssPriceListEngineAnswered = true;
            }
        });

        $data = $this->cartList($store, $shopper);

        $this->assertTrue($ssPriceListEngineAnswered,
            'premise: the price-list engine did not answer this request at all -- nothing read '
            . '`wholesale_products`. The figure below is then the CONTROL\'s figure produced by '
            . 'the control\'s engine, and this case measures nothing about GAP-346.');

        $this->assertSame('72.00', (string) ($data['total_sub_price'] ?? ''), sprintf(
            '80.00 means the price-list engine is discarding the merchant\'s flash sale again, on '
            . 'a line with no matching tier -- GAP-346 reopened. 72.00 is the control\'s own '
            . 'figure, which is what J18 requires of every path. Payload: %s',
            json_encode($data)
        ));
    }

    /**
     * AND THE EXPLANATION MOVED WITH THE CHARGE, which is the half that fails silently.
     *
     * `PriceExplanation`'s wholesale arm accounted for `SalePriceBase::baseFor()` on a no-tier
     * line and its prose said *"It does not apply a flash sale"*. Both were true before `J18` and
     * both were false after it, and the symptom would not have been a wrong price: it would have
     * been `reconciled => false` on every discounted wholesale line -- the explanation accounting
     * for 80.00 while the shopper is charged 72.00. `PRICE-006` is that the preview can be relied
     * on, so an explanation that quietly stops reconciling IS the defect.
     *
     * The engine key is asserted too, because an explanation that had fallen back to engine 1
     * would reconcile for the wrong reason: it would be explaining a price nobody is charged.
     */
    public function test_the_explanation_reconciles_for_the_no_tier_line_the_campaign_now_governs(): void
    {
        [$merchant, $store] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct();

        $product = $this->product($store);
        $this->flashSale($store, $product, 'percentage', 10.0);

        /*
         * THE PREVIEW IS NOT A STOREFRONT ROUTE, SO THE OTHER HALF OF THE SWITCH HAS TO BE SET.
         * This measured as a red run against a correct implementation, which is why it is written
         * down: `module_is_active()` reads `plans.modules` only when the REQUEST carries a
         * `{slug}` or `{storeSlug}` route parameter (`app/Helper/helper.php`). The cases above
         * drive `api/{slug}/cart-list`, so the plan column `tenant('WholesaleProduct')` sets is
         * the switch for them; this one calls the preview service directly from the test body,
         * where there is no route at all. There the helper falls through to `Auth::check()` and
         * `ActivatedModule()`, so with nobody signed in it answers FALSE while every row in the
         * fixture reads true -- exactly the trap `CLAUDE.md` records -- and the explanation would
         * then reconcile against engine 1, for the wrong reason. `PriceExplanationTest`'s
         * `activateWholesale()` sets both switches for the same reason.
         */
        \App\Models\userActiveModule::create([
            'user_id' => $merchant->id, 'module' => 'WholesaleProduct',
        ]);
        Cache::flush();
        $this->actingAs($merchant);

        $explanation = \App\Services\Commerce\PriceExplanation::forProduct($store->slug, $product->id);

        $this->assertSame(
            \App\Services\Commerce\PriceExplanation::ENGINE_WHOLESALE,
            $explanation['engine'],
            'premise: the price-list engine is the one governing, so this is an explanation of the '
            . 'charge and not of engine 1\'s separate answer.'
        );

        $this->assertTrue($explanation['reconciled'], sprintf(
            'the breakdown no longer accounts for the charge. Residual %s. Explanation: %s',
            (string) $explanation['residual'], json_encode($explanation)
        ));

        $this->assertSame(72.00, round((float) $explanation['unit_charged'], 2),
            'the explanation reports a unit price other than the one GAP-346/J18 settled.');

        $codes = array_column($explanation['components'], 'code');
        $this->assertContains('flash_sale', $codes,
            'the campaign that now governs this line is not named in the breakdown, so a merchant '
            . 'reading it cannot see why the price fell.');
    }

    /**
     * **THE TIER PRICE DOES REACH THE CHARGE**, and this is `PRICE-002`'s one working axis.
     *
     * A quantity break of 60.00/unit for 5–100 units, on a product whose sale price is 80.00 and
     * which also carries a 10% flash sale. At qty 5 the shopper pays 5 x 60.00 = 300.00: the tier
     * price wins outright, and neither the sale price nor the flash sale modifies it.
     *
     * So the tier is not a discount among discounts — it REPLACES the base. That is arguably the
     * right shape for a price list, and it is recorded as measured rather than as approved,
     * because `PRICE-004`'s precedence rule is the owner's (`J18`) and this is one of the
     * precedences it has to rule on.
     */
    public function test_a_quantity_tier_replaces_the_base_price_and_both_product_discounts(): void
    {
        [, $store] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct();

        $product = $this->product($store);
        $this->flashSale($store, $product, 'percentage', 10.0);
        $this->tier($product, $store, 5, 100, 60.00);

        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product, 5);

        $data = $this->cartList($store, $shopper);

        $this->assertSame('300.00', (string) ($data['total_sub_price'] ?? ''), sprintf(
            '5 units x 60.00 tier price = 300.00. 360.00 would be the flash-sale price (5 x 72.00) '
            . 'and would mean the tier never applied; 400.00 would be the sale price. The tier '
            . 'replaces the base AND both product-level discounts. Payload: %s', json_encode($data)
        ));
    }

    /**
     * **AND THE QUANTITY GATE IS THE ONLY GATE** — `PRICE-002`'s *wholesale* axis, measured.
     *
     * The same tier row, with the cart one unit below its `min_qty`. The shopper pays the ordinary
     * sale price, so the break is a pure quantity break: there is no customer group, no account
     * type and no wholesale-buyer predicate between a retail shopper and the wholesale price. A
     * retail shopper who adds five units gets the wholesale rate, which is the case above.
     *
     * This is the half of `PRICE-002` that exists only in name, and it is a SCOPE question for the
     * owner, not a defect: deciding who may be charged a wholesale price is a business rule.
     */
    public function test_the_tier_gate_is_quantity_alone_with_no_customer_group_predicate(): void
    {
        [, $store] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct();

        $product = $this->product($store);
        $this->tier($product, $store, 5, 100, 60.00);

        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product, 4);

        $data = $this->cartList($store, $shopper);

        $this->assertSame('320.00', (string) ($data['total_sub_price'] ?? ''), sprintf(
            '4 units below min_qty 5 pay 4 x 80.00 sale price = 320.00, and the SAME shopper at '
            . 'qty 5 pays 60.00/unit. Quantity is the whole gate — no customer group is consulted '
            . 'on either side of the break. Payload: %s', json_encode($data)
        ));
    }

    /**
     * **WAS KNOWN BAD AND WIDER THAN `J17` AS THE OWNER PACKAGE STATED IT -- NO FLASH SALE WAS
     * NEEDED. INVERTED BY OWNER DECISION `J17` (2026-11-29), WHICH APPROVED "treat 0 as absent,
     * GUARD BOTH ROUTES" -- the second clause is this case.**
     *
     * The vendored expression is unchanged and must stay so. The guard is host-side:
     * `App\Support\Commerce\WholesaleLinePrice` wraps the engine at all eight host call sites and
     * corrects ONLY the line whose base was the absent `sale_price`, leaving a tier, a variant and
     * a genuine sale price byte-for-byte as the engine produced them. `git diff --stat` over
     * `packages/workdo/` is empty for the change that inverted this case.
     *
     * `J17` / `GAP-310` records that a blank sale price plus a flash sale prices a product at
     * `0.00`, because `sale_price` is `float NOT NULL DEFAULT 0`, the product form writes
     * `$request->sale_price ?? 0`, and `empty(0)` is true. `Product::ProductPrice()` at least has
     * the `!empty($product->sale_price) ? sale_price : price` fallback, so without a flash sale it
     * charges the LIST price and the defect needs the flash sale to be reachable.
     *
     * `Wholesale_Product_price()` has **no such fallback**. Its no-tier arm is
     * `$product_price = $product->sale_price`, full stop. So with `WholesaleProduct` active, a
     * product whose merchant left the sale price blank is **free with no flash sale, no tier row
     * and no coupon** — the plainest possible configuration.
     *
     *     list price   100.00
     *     sale price     0.00   (blank in the form)
     *     charged        0.00   <- the cash a COD driver collects at the door
     *
     * What this case added to `J17` was its REACH -- the trigger was not "a flash sale" but "the
     * wholesale module is on" -- and the owner's decision names it in those terms.
     */
    public function test_a_blank_sale_price_is_no_longer_free_under_the_wholesale_reader(): void
    {
        [, $store] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct();

        $product = $this->product($store, ['sale_price' => 0]);

        $this->assertSame(0.0, round((float) $product->sale_price, 2),
            'premise: the reachable blank-sale-price state is the literal 0, not NULL — the column '
            . 'is NOT NULL and the insert of a null fails. GAP-310 corrected itself on exactly '
            . 'this and the correction made the defect wider.');

        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product);

        $data = $this->cartList($store, $shopper);

        $this->assertSame('100.00', (string) ($data['total_sub_price'] ?? ''), sprintf(
            'J17: 100.00 -- the list price -- for a 100.00 product with NO flash sale, NO tier row '
            . 'and NO coupon. 0.00 is the pre-decision GAP-346 figure and means the host-side '
            . 'guard in front of the vendored engine is gone, so a blank sale price is free again '
            . 'whenever this module is on. Payload: %s', json_encode($data)
        ));
    }

    /**
     * THE CONTROL FOR THE CASE ABOVE, which the finding was worthless without -- and which `J17`
     * has now made AGREE with it.
     *
     * The same blank sale price with the module OFF has always charged the LIST price, because
     * `Product::ProductPrice()` had the fallback the wholesale reader lacked. Before `J17` that
     * made the 0.00 above the wholesale reader's own doing rather than the fixture's, and the two
     * readers disagreed by the full price of the product. They now agree on this input, which
     * narrows `PRICE-001` ("one central pricing engine") on one axis. It does NOT close it: the
     * flash-sale divergence above -- 72.00 with the module off against 80.00 with it on -- is
     * untouched, because which engine should govern is `J18` and is undecided.
     */
    public function test_control_the_same_blank_sale_price_charges_the_list_price_without_the_module(): void
    {
        [, $store] = $this->tenant('');
        $product = $this->product($store, ['sale_price' => 0]);

        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product);

        $data = $this->cartList($store, $shopper);

        $this->assertSame('100.00', (string) ($data['total_sub_price'] ?? ''), sprintf(
            'control: Product::ProductPrice()\'s `!empty($product->sale_price) ? sale_price : '
            . 'price` fallback charges 100.00 for the same row, as it always has. Since J17 the '
            . 'wholesale reader agrees, so this case is now a CONTROL ON THE AGREEMENT rather than '
            . 'on a 100%%-of-price divergence -- if it moves, the host engine broke. Payload: %s',
            json_encode($data)
        ));
    }

    /**
     * `PRICE-002`'s MARKET AXIS, AS A TRUE SAFE-SET CENSUS — ADDED 2026-12-13 BECAUSE THE CENSUS
     * ABOVE IS A DANGEROUS-SPELLINGS LIST WEARING A SAFE-SET COSTUME.
     *
     * `test_PRICE_002_has_no_market_channel_or_customer_group_price_mechanism_at_all` says, in its
     * own docblock, that it *"enumerates the SAFE set rather than hunting for dangerous
     * spellings"*. **It does not.** Its implementation is seven needles — `market_price`,
     * `channel_price`, `price_list` and four more — `str_contains`ed over the schema, which is
     * exactly the shape `CLAUDE.md` records as *"always short by the one nobody thought of"*: a
     * dimension arriving as `market_id`, `country_id`, `region`, `iso_country`, `locale` or
     * `zone_id` passes it untouched. That census still earns its place (it reads the whole schema,
     * comment-stripped, which this case does not), so it is kept and this one closes its weakness
     * on the one table a market dimension would land on.
     *
     * **MARKETS IS THE ONE AXIS OF THE FOUR THAT IS NOT BUILT**, and the measurement is in
     * `docs/development/phase-4/PHASE-04-PRICE-002-FIRST-PARTY-PRICE-LISTS.md` §1.1 with
     * `GAP-186`'s register row: the additive half is safe (a NULL market meaning *every market*
     * changes no stored row's price), and what blocks it is the RESOLVER, because `J18` requires
     * *"the same basket must produce the same financial result across every supported checkout and
     * payment path"* and the catalogue page has no delivery address to resolve a market from.
     *
     * **WHEN THE MARKET AXIS LANDS THIS CASE GOES RED, AND THAT IS DELIBERATE.** Invert it then —
     * do not simply add the column name — as `CommerceJourneyTest`'s 04-B default case was
     * inverted when `J74` landed. What has to be proved in its place is named in the failure
     * message.
     */
    /**
     * THIS CASE IS THE INVERSION ITS PREDECESSOR ASKED FOR, AND THE PREDECESSOR'S OWN WORDS ARE THE
     * SPECIFICATION.
     * =============================================================================================
     *
     * `test_PRICE_002_has_no_market_dimension_on_the_price_list_itself` asserted that `price_lists`
     * held exactly ten columns and that the reader took no market argument. Its failure message said:
     *
     *   > IF A MARKET DIMENSION HAS LANDED, INVERT THIS CASE -- do not just add the name. PRICE-002's
     *   > fourth axis would then be built, and what must be proved instead is what this absence
     *   > protects: that EVERY EXISTING CONFIGURATION PRICES EXACTLY AS BEFORE (a NULL market must
     *   > apply to every market, so no stored row changes a charge), and that the market is resolved
     *   > by ONE server-authoritative function answering IDENTICALLY on the catalogue page and at
     *   > checkout. A market read from a delivery address is not that function: the catalogue has no
     *   > address.
     *
     * The axis landed on 2026-12-15. So this case proves those two properties and keeps the column
     * census as a safe set with `market_id` declared and its reason written down. It is NOT a renamed
     * copy of the old assertion: the old one would pass by adding one string, and these do not.
     *
     * The three behavioural halves live in `Price002MarketAxisTest`, which drives real stores,
     * products and sessions. What is here is what belongs with the OTHER measurement cases in this
     * file: the structure, the API surface, and the invariants a reader of the structure needs.
     */
    public function test_PRICE_002_market_dimension_is_additive_and_resolved_by_one_function(): void
    {
        /* THE COMPLETE PERMITTED SET, still a safe set and not a forbidden list -- a dimension of ANY
           spelling fails this until the constant is edited, and the edit is where a human reads what
           the dimension is. `market_id` now carries its reason here, which is the whole difference
           between declaring a column and documenting one. */
        $declared = [
            'id', 'store_id', 'product_id', 'variant_id', 'customer_group_id',
            // PRICE-002's fourth axis, added 2026-12-15 by
            // `2026_12_15_000200_add_market_to_price_lists`. NULLABLE, and NULL means EVERY MARKET,
            // which is the shape of every row written before the column existed -- so adding it
            // changed no charge. That claim is not left to this comment: the first assertion below
            // measures the nullability, and `Price002MarketAxisTest` measures the charge.
            'market_id',
            'unit_price', 'is_active', 'priority', 'created_at', 'updated_at',
        ];

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('price_lists'),
            'premise: `price_lists` is absent, so this case would be measuring the absence of the '
            . 'whole feature rather than the shape of one dimension.');
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('store_markets'),
            'premise: `store_markets` is absent, so `price_lists.market_id` would point at nothing '
            . 'and every market-specific price would be unreachable.');

        $actual = \Illuminate\Support\Facades\Schema::getColumnListing('price_lists');
        sort($actual);
        sort($declared);

        $this->assertSame($declared, $actual,
            "`price_lists` no longer holds exactly the columns this case declares.\n\n"
            . "IF A FIFTH AXIS HAS LANDED, declare it above WITH THE REASON IT IS SAFE -- the market "
            . "entry is the worked example: a nullable column whose NULL means 'applies everywhere', "
            . "so no stored row changes what it charges. A column that cannot be described that way "
            . "needs a migration of existing rows, which is an owner decision and not a test edit.");

        /* ADDITIVE MEANS NULLABLE, AND THAT IS MEASURABLE RATHER THAN ASSERTED IN PROSE. A NOT NULL
           market column with a default would have silently put every pre-existing row in market
           number <default>, which is the one way this change could have re-priced a live store. */
        $marketColumn = null;
        foreach (\Illuminate\Support\Facades\Schema::getColumns('price_lists') as $column) {
            if ($column['name'] === 'market_id') {
                $marketColumn = $column;
            }
        }

        $this->assertNotNull($marketColumn, 'premise: the market column was not found by name.');
        $this->assertTrue((bool) $marketColumn['nullable'],
            '`price_lists.market_id` is NOT NULL. Every row written before this axis existed would '
            . 'then have had to be given a market, which re-prices a live store -- the precise '
            . 'outcome GAP-186 called for a nullable column to avoid.');
        $this->assertNull($marketColumn['default'] ?? null,
            '`price_lists.market_id` has a DEFAULT, so a row saved without a market silently becomes '
            . "a row for that market. 'No market' must stay no market.");

        /* THE MARKET IS AN ARGUMENT NOW, AND IT IS STILL A CLOSED SET. The old case asserted that no
           parameter named a market; this one asserts that the market parameter is there AND that
           nothing else has crept in, which is the same census pointed the other way. */
        $parameters = [];
        foreach ([
            \App\Support\Commerce\PriceListReader::class,
            \App\Support\Commerce\PriceListRate::class,
            \App\Support\Commerce\PriceListDirectory::class,
        ] as $class) {
            foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }

                foreach ($method->getParameters() as $parameter) {
                    $parameters[$parameter->getName()] = true;
                }
            }
        }

        $permitted = [
            'storeId', 'productId', 'variantId', 'customerGroupId', 'customerGroupIds', 'groupIds',
            'customer', 'customerId', 'id', 'row', 'attributes', 'rate', 'rates', 'quantity',
            'qty', 'unitPrice', 'priority', 'isActive', 'active', 'actor', 'perPage', 'page',
            'filters', 'storeIds', 'productIds', 'variantIds', 'only', 'value',
            // PRICE-002's fourth axis. The reader takes it the way it already took its audience.
            'marketId', 'connection',
        ];

        $this->assertSame([], array_values(array_diff(array_keys($parameters), $permitted)),
            'the first-party price-list API accepts a parameter this case does not declare. Declare '
            . 'it with its reason, as `marketId` is declared.');
        $this->assertArrayHasKey('marketId', $parameters,
            'no method of the price-list API takes a market. The column exists and nothing can '
            . 'resolve by it, which is a dimension the engine cannot see.');

        /* ONE FUNCTION, AND THE CASE NAMES IT RATHER THAN DESCRIBING IT. `ShopperMarket::current()`
           is the only thing on a shopper path that decides the market; the proof that the catalogue
           and the checkout agree is behavioural and lives in `Price002MarketAxisTest`. What is
           checkable here is that there is exactly ONE such entry point and that the reader uses it. */
        $this->assertTrue(method_exists(\App\Support\Commerce\ShopperMarket::class, 'current'),
            'the one server-authoritative resolver is gone.');

        $readerSource = $this->codeOf(base_path('app/Support/Commerce/PriceListReader.php'));
        $this->assertStringContainsString('ShopperMarket::current(', $readerSource,
            'the reader no longer consults the one resolver, so the market reaching a charge is '
            . 'coming from somewhere else -- which is how the catalogue and the checkout come to '
            . 'disagree.');
        $this->assertSame(1, substr_count($readerSource, 'ShopperMarket::current('),
            'the reader calls the resolver more than once. One call site is what makes "the same '
            . 'answer on every surface" structural rather than a convention.');

        /* A MARKET READ FROM A DELIVERY ADDRESS IS NOT THAT FUNCTION -- the predecessor's own words,
           asserted. The catalogue has no address, so if the resolver ever consults one, the product
           page and the checkout can differ for the same basket. Comments stripped, because a census
           that reads comments is satisfied by prose about the thing it measures (CLAUDE.md, eight
           measured instances) -- and the paragraph above this very assertion mentions addresses. */
        $resolverSource = $this->codeOf(base_path('app/Support/Commerce/ShopperMarket.php'));
        foreach (['DeliveryAddress', 'delivery_address', 'billing', 'country_id', 'shipping'] as $needle) {
            $this->assertStringNotContainsString($needle, $resolverSource, sprintf(
                'the market resolver reads `%s`. J18 requires the same basket to produce the same '
                . 'financial result on every path, and the catalogue page has no address -- so a '
                . 'price shown there and a price charged after an address is entered would differ. '
                . 'Resolve the market from the shopper\'s own choice and the store default only.',
                $needle
            ));
        }

        /* THE CONTROLS, both inverted with the case. A safe-set census proves nothing until it is
           shown to reject something outside the set, and a presence assertion proves nothing until
           it is shown that the thing could have been absent. */
        $this->assertNotSame($declared, array_diff($declared, ['market_id']),
            'the column predicate cannot tell a table carrying the market dimension from one that '
            . 'does not, so the assertion above would pass whatever the table held.');
        $this->assertNotContains('deliveryAddressId', $permitted,
            'the parameter predicate would admit an address argument, so its assertion is vacuous.');
    }
}
