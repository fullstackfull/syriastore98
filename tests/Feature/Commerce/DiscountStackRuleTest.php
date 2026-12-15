<?php

namespace Tests\Feature\Commerce;

use App\Models\Coupon;
use App\Models\FlashSale;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Services\Commerce\CouponBasketAllocator;
use App\Support\Commerce\DiscountStackPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-004` + `PRICE-005` / owner ruling `J18` — THE DISCOUNT PRIORITY AND STACKING RULE BITES.
 * =================================================================================================
 *
 * THE TWO RECOVERED REQUIREMENTS:
 *
 *   `PRICE-004`  قواعد صريحة لأولويات الخصومات.  — *Explicit discount-priority rules*
 *   `PRICE-005`  عدم اختيار أقل سعر أو جمع الخصومات تلقائياً. — *Never auto-pick the lowest price,
 *                never auto-stack discounts*
 *
 * AUTHORITY: `docs/development/OWNER-RULINGS-2026-12-03.md` §2 (`J18`) — *"Explicit eligibility,
 * compatibility, priority and stacking rules. **Do not stack mutually exclusive promotions.** Allow
 * stacking **only** where explicitly authorized by merchant configuration … **Prevent duplicate
 * application** of a discount … **the payable amount cannot become negative** … **The same basket
 * must produce the same financial result across every supported checkout and payment path.**"*
 *
 * -------------------------------------------------------------------------------------------------
 * THE CASE ORDER IS DELIBERATE: THE DEFAULT IS ASSERTED FIRST, AND MOST OFTEN
 * -------------------------------------------------------------------------------------------------
 * This change can only be landed because its default charges what the shipped code charged, so
 * **more than half of the cases below drive a store with no setting row** and pin the shipped
 * figure. A fix of this shape fails by moving a charge for a store that never asked, and those
 * cases are what makes that impossible rather than unlikely.
 *
 *     100.00 list · 80.00 sale price · a 10% flash sale naming the product
 *
 *     mode                      base of the flash sale    charged   who
 *     ------------------------  ------------------------  --------  ------------------------------
 *     (no row) / stack_all      the 80.00 sale price        72.00   every store today
 *     highest_priority_only     the 100.00 list price       90.00   a merchant who configured it
 *
 * 72.00 is two discounts compounding with nothing asking whether one had already applied. 90.00 is
 * the flash sale alone, chosen because {@see DiscountStackPolicy::PRIORITY} ranks it above the sale
 * price — **not because it is the larger or the smaller figure**, which `PRICE-005` forbids by
 * name. `test_the_rule_is_priority_and_not_the_lowest_price` proves that by inverting the fixture
 * so the suppressed discount is the BIGGER one and watching the same rule withhold it.
 *
 * @see \App\Support\Commerce\DiscountStackPolicy
 * @see \Tests\Feature\Commerce\Gap187DiscountStackMeasurementTest  the measurement this rule answers
 */
final class DiscountStackRuleTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const LIST_PRICE = 100.00;

    private const SALE_PRICE = 80.00;

    private const FLASH_PERCENT = 10.0;

    /*
    |--------------------------------------------------------------------------
    | THE DEFAULT — NO CHARGE MOVES
    |--------------------------------------------------------------------------
    */

    /** A store that has never seen the setting stacks, which is the shipped behaviour. */
    public function test_a_store_with_no_setting_row_stacks(): void
    {
        [, $store] = $this->tenant();

        $this->assertSame(DiscountStackPolicy::STACK_ALL, DiscountStackPolicy::modeFor($store->id));
        $this->assertTrue(DiscountStackPolicy::stacks($store->id));
    }

    /**
     * AND ITS CHARGE IS THE COMPOUNDED ONE, MEASURED THROUGH THE ENGINE.
     *
     * 80.00 sale price less a 10% flash sale = 72.00. This is `Gap187DiscountStackMeasurementTest`'s
     * figure and it must not move.
     */
    public function test_the_default_still_compounds_the_flash_sale_on_the_sale_price(): void
    {
        [, $store, $product] = $this->catalogue();
        $this->flashSale($store, $product, 'percentage', self::FLASH_PERCENT);

        $this->assertSame(
            72.00,
            $this->charged($store, $product),
            'the DEFAULT charge moved. Every existing store has this configuration, so a change '
            . 'here is a change to what every discounted shopper pays -- which CLAUDE.md reserves '
            . 'to the owner. The default must be byte-for-byte the shipped figure.'
        );
    }

    /** An unknown or blank stored value fails to the default rather than to a new rule. */
    public function test_an_unrecognised_stored_mode_falls_back_to_stacking(): void
    {
        foreach (['', '   ', 'one_discount', 'HIGHEST_PRIORITY_ONLY', '0', 'off'] as $value) {
            [, $store, $product] = $this->catalogue();
            $this->mode($store, $value);
            $this->flashSale($store, $product, 'percentage', self::FLASH_PERCENT);

            $this->assertSame(
                DiscountStackPolicy::STACK_ALL,
                DiscountStackPolicy::modeFor($store->id),
                "the stored value " . var_export($value, true) . ' was read as a rule. A typo in a '
                . 'settings row must not silently reduce a discount a shopper has been shown.'
            );
            $this->assertSame(72.00, $this->charged($store, $product));
        }
    }

    /**
     * WITH TWO ROWS FOR ONE NAME, THE RULE READS THE ONE A MERCHANT'S SAVE LANDS ON.
     *
     * `settings` carries no unique key on `(name, store_id)` and the shipped population already
     * holds duplicates -- which is why `Setting::putForStore()` addresses the NEWEST row
     * (`->orderByDesc('id')->first()`) and why `StoreSettingsAccess::deniesRestrictedWrite()`
     * compares against the newest too. `modeFor()` read with no ordering at all, so a second row
     * would decide the charge by storage order: a merchant who switched BACK to stacking would
     * keep being charged under the rule they turned off. Defence rather than a live defect, and
     * both directions are asserted so the fix cannot be "always answer the first row that
     * happens to be right here".
     */
    public function test_with_two_rows_for_the_name_the_newest_is_the_rule(): void
    {
        foreach ([
            'switched to the rule' => [DiscountStackPolicy::STACK_ALL, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY],
            'switched back to stacking' => [DiscountStackPolicy::HIGHEST_PRIORITY_ONLY, DiscountStackPolicy::STACK_ALL],
        ] as $what => [$older, $newer]) {
            [, $store] = $this->tenant();

            foreach ([$older, $newer] as $value) {
                DB::table('settings')->insert([
                    'name' => DiscountStackPolicy::SETTING, 'value' => $value,
                    'store_id' => $store->id, 'created_by' => $store->created_by,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            (new Setting)->flushCache();

            $this->assertSame(2, DB::table('settings')->where('store_id', $store->id)
                ->where('name', DiscountStackPolicy::SETTING)->count(),
                'premise: there really are two rows, so the answer below is an ordering and not a '
                . 'single row.');

            $this->assertSame($newer, DiscountStackPolicy::modeFor($store->id),
                "the engine read the older row after a merchant {$what}, so the charge follows a "
                . 'rule the panel no longer shows.');
        }
    }

    /** A store that cannot be resolved stacks too, rather than throwing inside the engine. */
    public function test_an_unresolvable_store_stacks(): void
    {
        foreach ([null, 0, -1, '', 'abc'] as $storeId) {
            $this->assertSame(DiscountStackPolicy::STACK_ALL, DiscountStackPolicy::modeFor($storeId));
            $this->assertTrue(DiscountStackPolicy::stacks($storeId));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | THE RULE, WHEN A MERCHANT CONFIGURES IT
    |--------------------------------------------------------------------------
    */

    /**
     * `PRICE-005`: THE FLASH SALE NO LONGER COMPOUNDS ON THE SALE PRICE.
     *
     * The campaign outranks the standing sale price, so it comes off the 100.00 list price: 90.00,
     * one discount, chosen by the declared priority.
     */
    public function test_the_configured_rule_stops_the_flash_sale_compounding_on_the_sale_price(): void
    {
        [, $store, $product] = $this->catalogue();
        $this->mode($store, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);
        $this->flashSale($store, $product, 'percentage', self::FLASH_PERCENT);

        $this->assertSame(
            90.00,
            $this->charged($store, $product),
            'the two discounts still compound (72.00) under a store configured for one discount '
            . 'only. PRICE-005 forbids auto-stacking and J18 forbids stacking that no merchant '
            . 'configuration authorises.'
        );
    }

    /**
     * THE RULE IS PRIORITY, NOT THE LOWEST PRICE — `PRICE-005`'s other half, inverted.
     *
     * Here the flash sale is a 5% campaign and the sale price is a 50.00 half-price offer, so the
     * SUPPRESSED discount is much the larger: stacking charges 47.50 and the rule charges 95.00.
     * A cheapest-price search would answer 50.00, and the rule must not. Without this case the
     * suite could not tell an explicit priority from "apply whichever discount is biggest", which
     * is the behaviour the requirement names and forbids.
     */
    public function test_the_rule_is_priority_and_not_the_lowest_price(): void
    {
        [, $store, $product] = $this->catalogue(salePrice: 50.00);
        $this->mode($store, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);
        $this->flashSale($store, $product, 'percentage', 5.0);

        $this->assertSame(
            95.00,
            $this->charged($store, $product),
            'the rule picked a price rather than a priority. 50.00 would be the lowest available '
            . 'figure and 47.50 the compounded one; the declared rule says the campaign wins and '
            . 'comes off the list price.'
        );
    }

    /** A flat flash sale is governed the same way: 100.00 - 10.00, not 80.00 - 10.00. */
    public function test_a_flat_flash_sale_is_governed_too(): void
    {
        [, $store, $product] = $this->catalogue();
        $this->mode($store, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);
        $this->flashSale($store, $product, 'flat', 10.0);

        $this->assertSame(90.00, $this->charged($store, $product));
        $this->assertSame(
            70.00,
            $this->charged(...$this->stackingTwin('flat', 10.0)),
            'premise: the same campaign compounds to 70.00 for a stacking store, so the case above '
            . 'is measuring the rule and not an arithmetic coincidence.'
        );
    }

    /**
     * AND WITH NO FLASH SALE THE SALE PRICE IS STILL HONOURED, under either mode.
     *
     * The sale price is then the highest-priority applicable discount, so suppressing it would be
     * the rule eating a discount nothing outranks -- a charge INCREASE for the shopper, which is
     * the error this case exists to make impossible.
     */
    public function test_with_no_campaign_the_sale_price_is_the_charge_under_both_modes(): void
    {
        [, $storeA, $productA] = $this->catalogue();
        $this->assertSame(self::SALE_PRICE, $this->charged($storeA, $productA));

        [, $storeB, $productB] = $this->catalogue();
        $this->mode($storeB, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);
        $this->assertSame(
            self::SALE_PRICE,
            $this->charged($storeB, $productB),
            'the rule suppressed a sale price with nothing outranking it, so the shopper is '
            . 'charged MORE than the merchant advertised.'
        );
    }

    /**
     * A SALE PRICE ABOVE THE LIST PRICE IS STILL HONOURED — the half of `PRICE-005` the shipped
     * code already satisfied by accident, preserved deliberately.
     *
     * `sale_price` is an unconditional override, not a comparison, so a 120.00 sale price on a
     * 100.00 product charges 120.00. If this class had introduced a lowest-price search this case
     * would answer 100.00.
     */
    public function test_a_sale_price_above_the_list_price_is_not_quietly_improved(): void
    {
        foreach ([null, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY] as $mode) {
            [, $store, $product] = $this->catalogue(salePrice: 120.00);

            if ($mode !== null) {
                $this->mode($store, $mode);
            }

            $this->assertSame(
                120.00,
                $this->charged($store, $product),
                'a sale price ABOVE the list price was improved to the list price. That is '
                . '"auto-pick the lowest price", which PRICE-005 forbids by name.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | THE COUPON LAYER
    |--------------------------------------------------------------------------
    */

    /** The default allocates the coupon to a discounted line exactly as it always has. */
    public function test_the_default_still_lets_a_coupon_reach_a_discounted_line(): void
    {
        [, $store, $product] = $this->catalogue();
        $coupon = $this->coupon($store, 10.0);

        $allocator = CouponBasketAllocator::forBasket($coupon, 100.00);

        $this->assertSame(
            10.0,
            round($allocator->discountForLine(100.00, $product->id, null), 2),
            'the DEFAULT coupon allocation moved. Nothing may change for a store that has not '
            . 'configured the rule.'
        );
    }

    /** Under the configured rule a coupon does not reach a line already carrying a sale price. */
    public function test_the_configured_rule_withholds_a_coupon_from_a_discounted_line(): void
    {
        [, $store, $product] = $this->catalogue();
        $this->mode($store, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);
        $coupon = $this->coupon($store, 10.0);

        $allocator = CouponBasketAllocator::forBasket($coupon, 100.00);

        $this->assertSame(
            0.0,
            round($allocator->discountForLine(100.00, $product->id, null), 2),
            'the coupon still stacked on a line carrying a sale price, under a store configured '
            . 'for one discount only.'
        );
    }

    /** And it DOES reach an undiscounted line, which is what keeps the rule from being a ban. */
    public function test_the_configured_rule_still_lets_a_coupon_reach_an_undiscounted_line(): void
    {
        [, $store, $product] = $this->catalogue(salePrice: 0.0);
        $this->mode($store, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);
        $coupon = $this->coupon($store, 10.0);

        $allocator = CouponBasketAllocator::forBasket($coupon, 100.00);

        $this->assertSame(
            10.0,
            round($allocator->discountForLine(100.00, $product->id, null), 2),
            'a line with no discount of its own was refused the coupon, so the rule is a coupon '
            . 'ban rather than a stacking rule.'
        );
    }

    /**
     * A VARIANT LINE KEEPS ITS COUPON, BECAUSE `sale_price` NEVER REACHED IT.
     *
     * `products.sale_price` is a NON-VARIANT base. Every variant arm in the codebase takes its
     * figure from `product_variants.price` / `variation_price` and never reads `sale_price` --
     * `Product::ProductPrice()`, `FlashSale::saleDiscount()`, `WholesaleProduct`'s engine, and
     * `SalePriceBase::baseFor()`'s own docblock ("Variant products are not this method's
     * business"). `DiscountStackPolicy::flashSaleBaseFor()` states the same rule in the same
     * words.
     *
     * `higherPriorityLayersFor()` reported `sale_price` from the column with NO variant test, so
     * under `HIGHEST_PRIORITY_ONLY` a shopper's coupon was withheld from a variant line on the
     * strength of a discount they never received -- money out of a real person's pocket, which is
     * the one direction of error this class's own docblock names as the one to avoid. Found by an
     * independent review, 2026-12-05; latent while `STACK_ALL` is the default and live the moment
     * a merchant opts in.
     *
     * The premise is measured rather than asserted from the docblocks: the engine is asked what it
     * charges this line, and it charges the VARIANT's price with the 80.00 sale price nowhere in
     * it.
     */
    public function test_a_variant_line_is_not_treated_as_carrying_the_products_sale_price(): void
    {
        [, $store, $product] = $this->catalogue();
        $variantId = $this->variant($store, $product, 100.00);
        $this->mode($store, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);

        $this->assertSame(
            100.00,
            round((float) Product::ProductPrice($store->slug, $product->id, $variantId), 2),
            'premise: the engine charges the VARIANT\'s own price. 80.00 would mean `sale_price` '
            . 'does reach a variant line after all, and the layer below would then be right to '
            . 'report it.'
        );

        $this->assertSame(
            [],
            DiscountStackPolicy::higherPriorityLayersFor($store->id, $product->id),
            'the rule reports a `sale_price` layer on a VARIANT product, whose price the sale '
            . 'price never reaches. Under HIGHEST_PRIORITY_ONLY that withholds the shopper\'s '
            . 'coupon for a discount they did not get.'
        );

        $this->assertFalse(
            DiscountStackPolicy::couponIsSuppressedFor($store->id, $product->id),
            'the coupon seam suppresses a coupon on a variant line that carries no discount.'
        );

        $coupon = $this->coupon($store, 10.0);
        $allocator = CouponBasketAllocator::forBasket($coupon, 100.00);

        $this->assertSame(
            10.0,
            round($allocator->discountForLine(100.00, $product->id, null), 2),
            'the shopper was charged 100.00 for this line and then refused their 10%% coupon on '
            . 'the strength of an 80.00 sale price that was never applied to it.'
        );
    }

    /**
     * AND A NON-VARIANT PRODUCT STILL REPORTS ITS SALE PRICE -- the control for the case above.
     *
     * Without this, `[]` there is consistent with the layer having been removed altogether rather
     * than narrowed to the products it describes.
     */
    public function test_control_a_non_variant_product_with_the_same_sale_price_still_reports_it(): void
    {
        [, $store, $product] = $this->catalogue();
        $this->mode($store, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);

        $this->assertSame(
            [DiscountStackPolicy::LAYER_SALE_PRICE],
            DiscountStackPolicy::higherPriorityLayersFor($store->id, $product->id),
            'the sale-price layer stopped being reported for the ordinary product it is about.'
        );
    }

    /**
     * A PRODUCT OF ANOTHER STORE CANNOT STEER THIS STORE'S RULE.
     *
     * `Product` is NOT in `config/tenancy.php`'s `scoped_models` and `null_tenant` is `open`, so
     * `Product::find()` reaches every tenant's catalogue (`CLAUDE.md` §1). The policy therefore
     * writes its own `store_id` predicate, and a foreign product answers "no layers" rather than
     * importing a neighbour's sale price into this store's pricing decision.
     */
    public function test_a_foreign_products_sale_price_does_not_decide_this_stores_rule(): void
    {
        [, $store] = $this->tenant();
        $this->mode($store, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);

        [, , $foreign] = $this->catalogue();

        $this->assertSame(
            [],
            DiscountStackPolicy::higherPriorityLayersFor($store->id, $foreign->id),
            'a product belonging to another store reported its discount layers into this store, '
            . 'so one merchant\'s sale price decides whether another\'s coupon applies.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | THE PRIORITY TABLE ITSELF — `PRICE-004`
    |--------------------------------------------------------------------------
    */

    /** Every layer has a declared rank, and the ranks are distinct and totally ordered. */
    public function test_the_priority_is_explicit_total_and_distinct(): void
    {
        $ranks = DiscountStackPolicy::PRIORITY;

        $this->assertNotEmpty($ranks);
        $this->assertSame(
            count($ranks),
            count(array_unique($ranks)),
            'two layers share a rank, so the priority is not a total order and "which discount '
            . 'wins" has no answer -- which is the absence PRICE-004 names.'
        );

        foreach ([
            DiscountStackPolicy::LAYER_PRICE_LIST,
            DiscountStackPolicy::LAYER_FLASH_SALE,
            DiscountStackPolicy::LAYER_SALE_PRICE,
            DiscountStackPolicy::LAYER_PRICING_RULE,
            DiscountStackPolicy::LAYER_COUPON,
        ] as $layer) {
            $this->assertArrayHasKey($layer, $ranks, "the layer {$layer} has no declared priority");
        }
    }

    /** `J18`: a second instance of the SAME layer cannot apply twice. */
    public function test_a_layer_cannot_apply_twice_to_one_line(): void
    {
        [, $store] = $this->tenant();
        $this->mode($store, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);

        $this->assertFalse(
            DiscountStackPolicy::appliesWith(
                DiscountStackPolicy::LAYER_FLASH_SALE,
                [DiscountStackPolicy::LAYER_FLASH_SALE],
                $store->id
            ),
            'one layer applied twice to a line, which is J18\'s "prevent duplicate application of '
            . 'a discount".'
        );
    }

    /** And the explanation names the promotion that won, not merely that one did. */
    public function test_the_rule_names_the_layer_that_suppressed_another(): void
    {
        [, $store] = $this->tenant();
        $this->mode($store, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);

        $this->assertSame(
            DiscountStackPolicy::LAYER_FLASH_SALE,
            DiscountStackPolicy::suppressedBy(
                DiscountStackPolicy::LAYER_COUPON,
                [DiscountStackPolicy::LAYER_SALE_PRICE, DiscountStackPolicy::LAYER_FLASH_SALE],
                $store->id
            ),
            'PRICE-006 requires the preview to explain the calculation, which means naming the '
            . 'promotion that won rather than reporting a boolean.'
        );

        $this->assertNull(
            DiscountStackPolicy::suppressedBy(DiscountStackPolicy::LAYER_COUPON, [], $store->id),
            'nothing applied, so nothing can have suppressed the coupon.'
        );
    }

    /** Under the default nothing is ever suppressed, whatever has already applied. */
    public function test_under_the_default_nothing_is_suppressed(): void
    {
        [, $store] = $this->tenant();

        foreach (array_keys(DiscountStackPolicy::PRIORITY) as $layer) {
            $this->assertTrue(
                DiscountStackPolicy::appliesWith($layer, array_keys(DiscountStackPolicy::PRIORITY), $store->id),
                "the default suppressed {$layer}, so a store that configured nothing lost a discount."
            );
            $this->assertNull(
                DiscountStackPolicy::suppressedBy($layer, array_keys(DiscountStackPolicy::PRIORITY), $store->id)
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | FIXTURE
    |--------------------------------------------------------------------------
    */

    /** The engine's own answer for one line of this store, through the shipped entry point. */
    private function charged(Store $store, Product $product): float
    {
        return round((float) Product::ProductPrice($store->slug, $product->id), 2);
    }

    /** @return array{0: Store, 1: Product} a second store configured to STACK, same campaign */
    private function stackingTwin(string $type, float $amount): array
    {
        [, $store, $product] = $this->catalogue();
        $this->flashSale($store, $product, $type, $amount);

        return [$store, $product];
    }

    /**
     * A merchant and their store, through the shared harness.
     *
     * `SecurityTestCase::makeTenant()` is reused rather than imitated: it sets `type = 'admin'`
     * (so `creatorId()` is the merchant's own id and they are the root of their own tenant) and
     * routes every fixture string through `uniqueFixtureRef()`, whose docblock records why a
     * fixture must not be able to spell the defect a sibling test hunts for.
     *
     * @return array{0: User, 1: Store}
     */
    private function tenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        Cache::forget('admin_details');

        return [$merchant, $store];
    }

    /** @return array{0: User, 1: Store, 2: Product} */
    private function catalogue(float $salePrice = self::SALE_PRICE): array
    {
        [$merchant, $store] = $this->tenant();

        $product = new Product();
        $product->forceFill([
            'name' => 'Widget ' . uniqid(),
            'slug' => 'widget-' . strtolower(substr(uniqid(), -8)),
            'price' => self::LIST_PRICE,
            'sale_price' => $salePrice,
            'product_stock' => 50,
            'track_stock' => 0,
            'variant_product' => 0,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ])->save();

        return [$merchant, $store, $product];
    }

    /**
     * Turn the product into a VARIANT product and give it one variant row.
     *
     * `variant_product` is 0/1 with DEFAULT 1 in the shipped schema (0 = no variant), so the rule
     * under test whitelists `=== 0` rather than refusing `!= 1`.
     */
    private function variant(Store $store, Product $product, float $price): int
    {
        $product->forceFill(['variant_product' => 1])->save();
        (new Product)->flushCache();

        return (int) DB::table('product_variants')->insertGetId([
            'product_id' => $product->id,
            'variant' => 'size-m',
            'sku' => 'SKU-' . strtoupper(substr(uniqid(), -6)),
            'price' => $price,
            'variation_price' => $price,
            'stock' => 50,
            'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The store's configured stacking mode, written the way the merchant panel writes it. */
    private function mode(Store $store, string $value): void
    {
        $setting = new Setting();
        $setting->forceFill([
            'name' => DiscountStackPolicy::SETTING,
            'value' => $value,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ])->save();

        (new Setting)->flushCache();
    }

    private function flashSale(Store $store, Product $product, string $type, float $amount): void
    {
        $sale = new FlashSale();
        $sale->forceFill([
            'name' => 'Campaign ' . uniqid(),
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '00:00:00',
            'end_time' => '23:59:00',
            'sale_product' => json_encode([$product->id]),
            'discount_type' => $type,
            'discount_amount' => $amount,
            'is_active' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ])->save();

        (new FlashSale)->flushCache();
    }

    private function coupon(Store $store, float $percent): Coupon
    {
        $id = DB::table('coupons')->insertGetId([
            'coupon_name' => 'SAVE', 'coupon_code' => 'SAVE-' . strtoupper(substr(uniqid(), -6)),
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
