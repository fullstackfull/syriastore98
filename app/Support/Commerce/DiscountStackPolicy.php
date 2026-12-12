<?php

namespace App\Support\Commerce;

use App\Models\Product;
use App\Models\Setting;

/**
 * `PRICE-004` + `PRICE-005` / owner ruling `J18` — THE EXPLICIT DISCOUNT PRIORITY AND STACKING RULE.
 * =================================================================================================
 *
 * THE TWO RECOVERED REQUIREMENTS, verbatim from `DECISION-ID-REGISTER.md`:
 *
 *   `PRICE-004`  قواعد صريحة لأولويات الخصومات.
 *                — *Explicit discount-priority rules*
 *   `PRICE-005`  عدم اختيار أقل سعر أو جمع الخصومات تلقائياً.
 *                — *Never auto-pick the lowest price, never auto-stack discounts*
 *
 * AUTHORITY: `docs/development/OWNER-RULINGS-2026-12-03.md` §2 (`J18`), APPROVED —
 * *"Implement **deterministic, explainable** discount evaluation **through the existing pricing
 * architecture**. **No parallel pricing engine.** … Explicit **eligibility, compatibility,
 * priority and stacking** rules. **Do not stack mutually exclusive promotions.** Allow stacking
 * **only** where explicitly authorized by merchant configuration and the approved business rules.
 * **Prevent duplicate application** of a discount. … **the payable amount cannot become
 * negative.** … **The same basket must produce the same financial result across every supported
 * checkout and payment path.** … **If a specific conflict between two existing approved discount
 * rules remains unresolved, present that exact conflict** — do not reopen the entire pricing
 * policy."*
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE SHIPPED CODE DOES WITHOUT THIS CLASS, MEASURED
 * -------------------------------------------------------------------------------------------------
 * `Tests\Feature\Commerce\Gap187DiscountStackMeasurementTest` measured the stack and found **no
 * priority table, no ordering constant and no "one discount only" gate anywhere in the path**. The
 * order is an emergent property of which function each layer happens to sit in, and three of the
 * layers are independent discounts that **COMPOUND**:
 *
 *   1. `sale_price` replaces `price`              `Product::ProductPrice()`'s base arm
 *   2. a **flash sale**, taken off the SALE PRICE  the same method's `$latestSales` loop
 *   3. a **coupon**, per line                     `CouponBasketAllocator::discountForLine()`
 *
 * So a 100.00 product with an 80.00 sale price under a 10% flash sale and a 10% coupon is charged
 * 64.80: three discounts the merchant configured independently, applied on top of one another with
 * nothing asking whether another had already applied. That is `PRICE-005`'s prohibition stated the
 * other way round, and `J18`'s *"Do not stack mutually exclusive promotions"*.
 *
 * **ONE HALF OF `PRICE-005` WAS ALREADY SATISFIED, BY ACCIDENT, AND IS PRESERVED DELIBERATELY.**
 * `sale_price` is an UNCONDITIONAL override, not a comparison, so a `sale_price` ABOVE `price` is
 * honoured and the shopper pays the higher figure. The product therefore does **not** auto-pick the
 * lowest price. This class keeps that property: {@see HIGHEST_PRIORITY_ONLY} applies the
 * **highest-priority** discount, never the largest, which is what makes it deterministic and
 * explainable rather than a cheapest-price search `PRICE-005` forbids by name.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DEFAULT IS TODAY'S CHARGE, BYTE FOR BYTE, AND THAT IS THE POINT
 * -------------------------------------------------------------------------------------------------
 * {@see STACK_ALL} is the default and every expression it governs returns exactly what the shipped
 * code returned. **No shopper's charge moves until a merchant changes the setting**, which is
 * `J18`'s *"Allow stacking only where explicitly authorized by merchant configuration"* read in the
 * one direction engineering may take on its own: a merchant who has configured three overlapping
 * promotions and has been honouring all three is, today, explicitly configured for stacking. What
 * the default should be for a store that has never seen the setting is **the owner's**, and it is
 * stated as such in this lane's report rather than chosen here — `CLAUDE.md` §2 reserves a material
 * change to what a shopper is charged, and flipping this default lowers every discounted shopper's
 * saving.
 *
 * -------------------------------------------------------------------------------------------------
 * IT IS NOT A SECOND PRICING ENGINE, WHICH `J18` FORBIDS IN AS MANY WORDS
 * -------------------------------------------------------------------------------------------------
 * This class computes **no price**. It answers two questions the shipped engine then acts on:
 * *which base does a flash sale come off* and *may a coupon reach this line*. Every figure stays
 * `Product::ProductPrice()`'s and `Cart::getCouponTotalAmount()`'s, which is the same discipline
 * {@see \App\Support\Commerce\SingleTaxApplication} and
 * {@see \App\Services\Commerce\PriceExplanation} already use here. It reimplements no discount, no
 * flash-sale window, no variant arm and no coupon gate.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THE STORE'S MODE IS READ, AND WHY NOT THROUGH `Utility::Setting()`
 * -------------------------------------------------------------------------------------------------
 * The predicate is an explicit `store_id` taken from the authenticated principal's own row — the
 * product's, or the already-store-scoped coupon's — never from request input. `Setting` is not in
 * `config/tenancy.php`'s `scoped_models`, so it carries no effective global scope and the
 * predicate has to be written here (`CLAUDE.md` §1).
 *
 * `Utility::Setting()` is deliberately NOT used: it resolves its store from `\Auth::check()` first,
 * so from a storefront request with no panel session it answers for whatever store it finds — the
 * same trap `CLAUDE.md` records for `module_is_active()`. A pricing rule must not depend on who
 * happens to be signed in.
 *
 * A missing, unreadable or unknown value reads as {@see STACK_ALL}. Failing to the shipped
 * behaviour is the conservative arm: a typo in a settings row must not silently reduce what a
 * shopper has already been promised at the basket.
 */
final class DiscountStackPolicy
{
    /*
    |--------------------------------------------------------------------------
    | THE LAYERS, AND THE DECLARED PRIORITY — `PRICE-004`
    |--------------------------------------------------------------------------
    */

    /** The vendored `WholesaleProduct` price list / quantity tier. `PRICE-002`'s engine. */
    public const LAYER_PRICE_LIST = 'price_list_tier';

    /** An active `flash_sales` row naming this product. */
    public const LAYER_FLASH_SALE = 'flash_sale';

    /** `products.sale_price`, when present (`J17`: a stored `0` is absent). */
    public const LAYER_SALE_PRICE = 'sale_price';

    /** The vendored `ProductPricing` module's own rules. */
    public const LAYER_PRICING_RULE = 'product_pricing_rule';

    /** A `coupons` row the shopper applied, allocated per line. */
    public const LAYER_COUPON = 'coupon';

    /**
     * EVERY LAYER THIS CLASS KNOWS, as a set.
     *
     * Declared so that {@see PRIORITY} can be checked against it rather than trusted. A layer
     * added to the constants above and forgotten in `PRIORITY` would sort LAST by omission —
     * `rank()` answers `PHP_INT_MAX` for an unknown name — and the owner's Decision 4 asks for
     * *"deterministic explicit priorities"*, which a priority nobody wrote is neither.
     * `Price002StackingRegimeTest::test_every_declared_layer_has_an_explicit_priority` asserts the
     * two are the same set, that no two layers share a rank, and therefore that the declared order
     * is a total order with no ties for iteration to break.
     *
     * @var list<string>
     */
    public const LAYERS = [
        self::LAYER_PRICE_LIST,
        self::LAYER_FLASH_SALE,
        self::LAYER_SALE_PRICE,
        self::LAYER_PRICING_RULE,
        self::LAYER_COUPON,
    ];

    /**
     * THE PRIORITY, HIGHEST FIRST. Lower rank wins.
     *
     * **WHY THIS ORDER, each reason from the shipped code rather than from taste** — `PRICE-004`
     * asks for an EXPLICIT rule, and a rule nobody can account for is not explicit:
     *
     *   1 `price_list_tier`  it REPLACES the engine, it does not discount its output.
     *      `Price002WholesaleTierLayerMeasurementTest` measured that with `WholesaleProduct`
     *      active the cart readers do not call `Product::ProductPrice()` at all, so a price list
     *      is not a discount competing with the others — it is a different engine, and it outranks
     *      them by construction.
     *   2 `flash_sale`       time-boxed and merchant-initiated per campaign. A campaign is the
     *      narrower, more deliberate act than a standing sale price, so it wins the pair the
     *      engine actually compounds.
     *   3 `sale_price`       a standing attribute of the product row.
     *   4 `product_pricing_rule`  module-gated, and it already carries its OWN two-level priority
     *      vocabulary (`Price004PriorityVocabularyCensusTest`), so it is ordered as a block and its
     *      internal order stays its own.
     *   5 `coupon`           basket-level and shopper-initiated, so it is the layer a merchant is
     *      most likely to want to withhold from an already-discounted line — which is exactly what
     *      `coupons.sale_items` is for, and that existing per-coupon flag is the approved business
     *      rule this class defers to rather than replacing.
     *
     * @var array<string, int>
     */
    public const PRIORITY = [
        self::LAYER_PRICE_LIST => 1,
        self::LAYER_FLASH_SALE => 2,
        self::LAYER_SALE_PRICE => 3,
        self::LAYER_PRICING_RULE => 4,
        self::LAYER_COUPON => 5,
    ];

    /*
    |--------------------------------------------------------------------------
    | THE STACKING MODES — `PRICE-005`
    |--------------------------------------------------------------------------
    */

    /**
     * Every applicable discount applies, compounding, exactly as the shipped code does.
     *
     * THE DEFAULT. It is not a recommendation: it is the behaviour every existing store has been
     * charging, and changing it is the owner's.
     */
    public const STACK_ALL = 'stack_all';

    /**
     * Only the highest-priority applicable discount applies; the rest are suppressed by rule.
     *
     * HIGHEST PRIORITY, NOT LOWEST PRICE. `PRICE-005` forbids auto-picking the lowest price by
     * name, so this mode never compares outcomes — it consults {@see PRIORITY}, which a merchant
     * can read and predict.
     */
    public const HIGHEST_PRIORITY_ONLY = 'highest_priority_only';

    /** The `settings` row a merchant writes. One name, store-scoped. */
    public const SETTING = 'discount_stacking';

    public const DEFAULT_MODE = self::LEGACY_COMPATIBILITY_MODE;

    /** @var list<string> */
    public const MODES = [self::STACK_ALL, self::HIGHEST_PRIORITY_ONLY];

    /*
    |--------------------------------------------------------------------------
    | THE TWO REGIMES — owner Decision 4, `PRICE-002` / `PRICE-003`
    |--------------------------------------------------------------------------
    |
    | AUTHORITY: `docs/development/OWNER-DECISIONS-2026-12-05.md` §4, ruled —
    | *"Preserve existing merchant behaviour during the transition. **Existing stores must not
    | experience an unannounced price increase.** Retain legacy `STACK_ALL` behaviour **only as an
    | explicit compatibility policy** for existing configurations. **For newly configured pricing
    | policies, default to `HIGHEST_PRIORITY_ONLY`** unless the merchant explicitly enables
    | compatible stacking. **Make the selected policy visible and understandable.**"*
    |
    | THE RULING IS NOT A FLIPPED DEFAULT AND MUST NOT BE IMPLEMENTED AS ONE. Changing
    | {@see DEFAULT_MODE} to `HIGHEST_PRIORITY_ONLY` would raise the charge on every
    | double-discounted line of every existing store at the moment the branch merged, which is the
    | *"unannounced price increase"* the first sentence forbids. So the default is split into a
    | READ default (what a store with no row is charged: unchanged) and a WRITE default (what a
    | policy being configured for the first time starts from). Two questions, two constants; a
    | single `DEFAULT_MODE` cannot answer both, and conflating them is the defect.
    |
    | WHY THE REGIME IS DERIVED FROM THE SAME READ AS THE MODE. An UNRECOGNISED stored value is the
    | compatibility regime, not an explicit choice — {@see modeFor()} reads it as `STACK_ALL`, so
    | reporting it as the merchant's choice would announce a rule the engine is ignoring. Both
    | answers come out of {@see storedModeFor()}, so the screen and the charge cannot disagree
    | about which regime a store is in.
    */

    /** The store never configured a policy: today's behaviour, retained as a compatibility policy. */
    public const REGIME_LEGACY_COMPATIBILITY = 'legacy_compatibility';

    /** The store holds a recognised policy row: the merchant chose, whichever way round. */
    public const REGIME_EXPLICIT = 'explicit';

    /** @var list<string> */
    public const REGIMES = [self::REGIME_LEGACY_COMPATIBILITY, self::REGIME_EXPLICIT];

    /**
     * What a store with NO configured policy is charged under.
     *
     * `STACK_ALL`, i.e. the shipped arithmetic, byte for byte. Named rather than spelled
     * `STACK_ALL` at each reader so that the compatibility arm is *readable as compatibility* —
     * the ruling retains it *"only as an explicit compatibility policy"*, and a bare `STACK_ALL`
     * at a call site says nothing about why it is there.
     */
    public const LEGACY_COMPATIBILITY_MODE = self::STACK_ALL;

    /**
     * What a policy being configured for the FIRST TIME starts from.
     *
     * `HIGHEST_PRIORITY_ONLY`, directly from the ruling. It reaches a store through
     * `defaultSetting()`, which runs once per store at creation and never again for an existing
     * one (`if (! $exist)`), so no shipped store's charge moves and every store created after this
     * lands in {@see REGIME_EXPLICIT} on the new default.
     */
    public const NEW_CONFIGURATION_DEFAULT = self::HIGHEST_PRIORITY_ONLY;

    /*
    |--------------------------------------------------------------------------
    | THE RULE
    |--------------------------------------------------------------------------
    */

    /**
     * This store's configured stacking mode.
     *
     * Unknown, blank, missing store or unreadable value => {@see STACK_ALL}, the shipped charge.
     *
     * UNCHANGED BY owner Decision 4, and deliberately so: this is the method every pricing seam
     * calls, and the ruling's first sentence is that no existing store's charge moves. The new
     * regime vocabulary is a second question asked of the same read
     * ({@see storedModeFor()} / {@see regimeFor()}), not a change to this answer.
     */
    public static function modeFor($storeId): string
    {
        return self::storedModeFor($storeId) ?? self::LEGACY_COMPATIBILITY_MODE;
    }

    /**
     * The RECOGNISED mode this store actually stored, or `null` when it configured none.
     *
     * `null` for all four of: no store, no row, a blank row and a row holding something this class
     * does not recognise. That is the whole point of returning null rather than a mode — the
     * caller can then tell *"the merchant chose"* from *"nobody chose and the engine is falling
     * back"*, which {@see modeFor()} alone cannot express and which the ruling's *"make the
     * selected policy visible and understandable"* requires a screen to state.
     */
    public static function storedModeFor($storeId): ?string
    {
        if (! is_numeric($storeId) || (int) $storeId <= 0) {
            return null;
        }

        try {
            /*
             * `->orderByDesc('id')` -- THE NEWEST ROW, which is the one a merchant's save lands
             * on. `settings` has no unique key on `(name, store_id)` and the shipped population
             * already holds duplicates, so an unordered read lets storage order decide a charge:
             * `Setting::putForStore()` writes `->orderByDesc('id')->first()` and
             * `StoreSettingsAccess::deniesRestrictedWrite()` compares against the newest, so a
             * merchant who switched BACK to stacking would have gone on being charged under the
             * rule they turned off. Defence, not a live defect; both directions are pinned by
             * `DiscountStackRuleTest::test_with_two_rows_for_the_name_the_newest_is_the_rule`.
             */
            $value = Setting::where('store_id', (int) $storeId)
                ->where('name', self::SETTING)
                ->orderByDesc('id')
                ->value('value');
        } catch (\Throwable) {
            /*
             * A settings read must never be the reason a basket cannot be priced. The shipped
             * engine priced baskets before this class existed, so the failure arm is its answer —
             * and `null` here means `modeFor()` returns the compatibility mode, which IS that
             * answer, while the regime reads as compatibility rather than as a choice nobody made.
             */
            return null;
        }

        $value = is_string($value) ? trim($value) : $value;

        return in_array($value, self::MODES, true) ? (string) $value : null;
    }

    /**
     * Which of the two regimes this store's policy is in.
     *
     * {@see REGIME_EXPLICIT} only when a RECOGNISED row exists. Everything else — no store, no
     * row, a blank, a typo, an unreadable settings table — is {@see REGIME_LEGACY_COMPATIBILITY},
     * because that is the mode the engine is really applying in every one of those cases.
     */
    public static function regimeFor($storeId): string
    {
        return self::storedModeFor($storeId) === null
            ? self::REGIME_LEGACY_COMPATIBILITY
            : self::REGIME_EXPLICIT;
    }

    /** Is this store being charged under the retained compatibility policy rather than a choice? */
    public static function isLegacyCompatibility($storeId): bool
    {
        return self::regimeFor($storeId) === self::REGIME_LEGACY_COMPATIBILITY;
    }

    /**
     * The mode a policy being configured for the FIRST TIME starts from — owner Decision 4.
     *
     * A method as well as a constant because the seeder and the merchant screen both need it and
     * neither should spell `HIGHEST_PRIORITY_ONLY`: the ruling is about which default applies to a
     * NEW configuration, and a literal at a call site loses that.
     */
    public static function defaultForNewConfiguration(): string
    {
        return self::NEW_CONFIGURATION_DEFAULT;
    }

    /** True when this store's discounts compound, i.e. the shipped behaviour. */
    public static function stacks($storeId): bool
    {
        return self::modeFor($storeId) === self::STACK_ALL;
    }

    /**
     * The given layers, DE-DUPLICATED and sorted into the declared priority — owner Decision 4.
     *
     * *"When compatible stacking is explicitly enabled, apply each rule **once**, in its
     * **declared order**, using the documented eligible basis."* All three properties are this
     * method:
     *
     *   ONCE            a layer named twice appears once (`J18`'s *"prevent duplicate
     *                   application of a discount"*).
     *   DECLARED ORDER  the answer is a function of {@see PRIORITY} alone, so it does not change
     *                   when a caller builds its array in a different order — and two callers in
     *                   this codebase provably do not iterate in the same order
     *                   (`CouponBasketAllocator`'s docblock measures it).
     *   DECLARED ONLY   an UNDECLARED name is DROPPED rather than sorted last at `PHP_INT_MAX`.
     *                   Keeping it would give an unknown string a position in the order, which is
     *                   the implicit ordering the ruling forbids; `LAYERS` is the declaration and
     *                   anything outside it is not a layer.
     *
     * @param  list<string>  $layers
     * @return list<string>
     */
    public static function declaredOrder(array $layers): array
    {
        $known = array_values(array_filter(
            array_unique(array_filter($layers, 'is_string')),
            static fn (string $layer): bool => in_array($layer, self::LAYERS, true)
        ));

        /*
         * SORTED BY `PRIORITY`, NOT BY `LAYERS`'s OWN ARRAY ORDER. The two agree today, and a
         * walk over `LAYERS` would be shorter — but then the order would be a property of how the
         * constant above happens to be typed, and `PRIORITY` is the declaration a merchant reads
         * on the settings screen. `rank()` is asked so that the ordering here and the suppression
         * in `appliesWith()` cannot answer from two different tables.
         *
         * The tie-break is `LAYERS`'s index, and it is unreachable today:
         * `test_every_declared_layer_has_an_explicit_priority` asserts the ranks are distinct, so
         * the comparator is a total order. It is written anyway because `usort()`'s behaviour on
         * equal elements is not a stable contract to lean on, and a future layer sharing a rank
         * must not make this a function of input order.
         */
        usort($known, static function (string $a, string $b): int {
            return self::rank($a) <=> self::rank($b)
                ?: array_search($a, self::LAYERS, true) <=> array_search($b, self::LAYERS, true);
        });

        return $known;
    }

    /** Lower is higher priority. An unknown layer sorts last rather than throwing. */
    public static function rank(string $layer): int
    {
        return self::PRIORITY[$layer] ?? PHP_INT_MAX;
    }

    /**
     * May `$layer` apply to a line that already carries `$applied`?
     *
     * Under {@see STACK_ALL} always. Otherwise only when nothing of HIGHER OR EQUAL priority has
     * already applied — equal included, which is `J18`'s *"Prevent duplicate application of a
     * discount"*: two flash sales naming one product cannot both come off it.
     *
     * @param  list<string>  $applied  the layers already applied to this line
     */
    public static function appliesWith(string $layer, array $applied, $storeId): bool
    {
        if (self::stacks($storeId)) {
            return true;
        }

        $rank = self::rank($layer);

        foreach ($applied as $already) {
            if (self::rank($already) <= $rank) {
                return false;
            }
        }

        return true;
    }

    /**
     * The layer that suppresses `$layer` here, or null when it applies.
     *
     * This exists for `PRICE-006`: *"preview the final price and explain how it was calculated"*
     * cannot be answered with a boolean, because the shopper-facing explanation has to name the
     * promotion that won.
     *
     * @param  list<string>  $applied
     */
    public static function suppressedBy(string $layer, array $applied, $storeId): ?string
    {
        if (self::appliesWith($layer, $applied, $storeId)) {
            return null;
        }

        /*
         * THE WINNER IS THE DECLARED HIGHEST, TAKEN FROM `declaredOrder()` RATHER THAN FROM A WALK
         * OVER THE CALLER'S ARRAY.
         *
         * This loop used to be `if (rank($already) <= $best)`, which keeps the LAST entry at the
         * best rank — so for two already-applied layers of equal rank the answer was a function of
         * the caller's array order. No charge rests on this string, but `PRICE-006`'s explanation
         * names it to the shopper, so two identical baskets could be given two different reasons
         * for the same suppression. Owner Decision 4 asks for deterministic explicit priorities;
         * answering from the declaration makes it deterministic by construction instead of by the
         * distinct-rank invariant holding.
         */
        $ordered = self::declaredOrder($applied);

        return $ordered[0] ?? null;
    }

    /*
    |--------------------------------------------------------------------------
    | THE TWO SEAMS THE SHIPPED ENGINE CONSULTS
    |--------------------------------------------------------------------------
    */

    /**
     * The base a FLASH SALE is taken off, for a non-variant product.
     *
     * Under {@see STACK_ALL} this is `SalePriceBase::baseFor()` — the sale price when present,
     * otherwise the list price — which is byte for byte what `Product::ProductPrice()` used before
     * this class existed, including `J17`'s rule that a stored `0` is no sale price.
     *
     * Under {@see HIGHEST_PRIORITY_ONLY} the flash sale outranks the sale price, so the sale price
     * is SUPPRESSED and the campaign comes off the list price. The shopper gets one discount, the
     * one the merchant's declared priority chose — not both, and not the larger.
     *
     * Variant products are not this method's business, for the reason
     * {@see SalePriceBase::baseFor()} gives: every variant arm takes its base from
     * `product_variants.price`, which `sale_price` never reaches, so there is nothing there to
     * stack.
     */
    public static function flashSaleBaseFor(object $product, $storeId): float
    {
        if (self::stacks($storeId)) {
            return SalePriceBase::baseFor($product);
        }

        return (float) ($product->price ?? 0);
    }

    /**
     * Is the COUPON suppressed for this product by the store's stacking rule?
     *
     * Asked by `CouponBasketAllocator::discountForLine()`, whose store comes from the coupon's own
     * already-scoped row. Under {@see STACK_ALL} this short-circuits before any query, so the
     * default costs nothing and changes nothing.
     *
     * UNDER `HIGHEST_PRIORITY_ONLY` it answers from the same two primitives the engine reads — the
     * product's `sale_price` and the store's active `FlashSale` rows — rather than from a figure
     * threaded through two large cart handlers. That is deliberate: changing
     * `discountForLine()`'s signature would mean editing both readers, and the two do not even
     * iterate in the same order (the measurement in `CouponBasketAllocator`'s own docblock), so a
     * value passed by one and not the other is how the shopper's preview and the charge come to
     * disagree. Both models are `Cachable`, so the reads are served from cache within a request.
     */
    public static function couponIsSuppressedFor($storeId, $productId, $qty = null): bool
    {
        if (self::stacks($storeId)) {
            return false;
        }

        return self::higherPriorityLayersFor($storeId, $productId, $qty) !== [];
    }

    /**
     * The discount layers already applying to this product, highest priority first.
     *
     * Used by the coupon seam and by the price preview. It reports `flash_sale` only for a campaign
     * that is ACTIVE NOW and names this product, which is the shipped `$latestSales` predicate; it
     * does not re-derive the window arithmetic, it asks the rows the engine asks.
     *
     * THE QUANTITY IS OPTIONAL AND ITS ABSENCE IS THE SAFE ARM. A quantity tier
     * ({@see LAYER_PRICE_LIST}, declared priority **1**) is selected BY QUANTITY, so without one
     * this method cannot tell whether a line is tier-priced and does not guess: it reports no
     * tier, which leaves the coupon in place — the arm that gives the shopper MORE. Every caller
     * that has not been taught to pass a quantity therefore keeps the shipped answer.
     *
     * @param  int|string|null  $qty  the LINE quantity, which selects the tier
     * @return list<string>
     */
    public static function higherPriorityLayersFor($storeId, $productId, $qty = null): array
    {
        if (! is_numeric($storeId) || ! is_numeric($productId)) {
            return [];
        }

        $product = Product::find((int) $productId);

        /*
         * `Product` IS NOT TENANT-SCOPED — `config/tenancy.php`'s `scoped_models` does not carry
         * it and `null_tenant` is `open`, so `find()` reaches every tenant's catalogue
         * (`CLAUDE.md` §1). The store predicate is therefore written here, and a product of
         * another store answers "no layers" rather than leaking that store's promotions into this
         * one's pricing rule.
         */
        if ($product === null || (int) ($product->store_id ?? 0) !== (int) $storeId) {
            return [];
        }

        /*
         * `PRICE-002` / `GAP-186` — THE FIRST-PARTY PRICE LIST FILLS THE SAME SLOT AND RETURNS ALONE.
         * ==============================================================================
         *
         * Owner decision 2026-12-12: the first-party list is a LAYER of the one engine, rank 1 on
         * EITHER engine, and it WINS over the quantity tier within `LAYER_PRICE_LIST`
         * (`WholesaleLinePrice::line()` re-lines at the list price). So a list-priced line carries
         * the price-list layer ALONE — not the tier, the sale price or the flash sale it replaced;
         * reporting any layer beside it would name a discount the shopper never received, which is
         * the error direction {@see flashSaleAppliesTo()} below exists to avoid. SHOPPER-AWARE and
         * server-authoritative (`auth('customers')`, never request input). Checked FIRST because the
         * list outranks the tier; non-variant only (the variant base is `product_variants.price`,
         * which this list does not reach). OFF BY DEFAULT: with no row the reader answers false and
         * the tier / sale / flash arms below run exactly as before.
         */
        if ((int) ($product->variant_product ?? 0) === 0
            && \App\Support\Commerce\PriceListReader::appliesForShopper((int) $storeId, (int) $productId, 0)) {
            return [self::LAYER_PRICE_LIST];
        }

        /*
         * `PRICE-002` / owner Decision 4 — THE QUANTITY TIER, AND IT RETURNS ALONE.
         * ========================================================================
         *
         * *"A quantity-tier price must use its declared eligible product and quantity price
         * basis. … Do not implicitly compound mutually exclusive tier and campaign prices."*
         *
         * `LAYER_PRICE_LIST` was MISSING from this census until owner Decision 4, although it is
         * declared priority 1 and the coupon is 5 — so under `HIGHEST_PRIORITY_ONLY` a store that
         * had explicitly asked for one discount only still gave a coupon to a line already priced
         * at its wholesale tier. Measured through `POST api/{slug}/cart-list` on 5 units with a
         * 60.00 tier and a 10% coupon: **270.00 before, 300.00 after**.
         *
         * IT RETURNS IMMEDIATELY, AND THAT IS THE PRICE-BASIS RULE RATHER THAN AN OPTIMISATION.
         * This class's `PRIORITY` docblock records why the tier is rank 1: *"it REPLACES the
         * engine, it does not discount its output"* — `Price002WholesaleTierLayerMeasurementTest`
         * measures 5 x 60.00 = 300.00 with a sale price AND a campaign both configured and
         * neither applied. So a tier-priced line carries exactly ONE layer. Adding `sale_price`
         * or `flash_sale` beside it would name discounts the line never received, which is the
         * error direction {@see flashSaleAppliesTo()} below exists to avoid.
         *
         * THE MODULE GATE IS `PriceExplanation::engineFor()`, ASKED AND NOT COPIED. That method is
         * already the one definition of *which engine will charge this line* (`module_is_active`
         * plus `class_exists`, the way the two cart readers branch), and a tier row only prices
         * anything when that engine governs. A second copy here is how this census comes to
         * suppress a coupon for a tier the engine ignored.
         */
        if ($qty !== null && is_numeric($qty)
            && \App\Services\Commerce\PriceExplanation::engineFor() === \App\Services\Commerce\PriceExplanation::ENGINE_WHOLESALE
            && \App\Support\Commerce\WholesaleLinePrice::tierApplies($product, (int) $qty)) {
            return [self::LAYER_PRICE_LIST];
        }

        $layers = [];

        if (self::flashSaleAppliesTo((int) $storeId, (int) $productId)) {
            $layers[] = self::LAYER_FLASH_SALE;
        }

        /*
         * `sale_price` IS A NON-VARIANT BASE, AND THIS ARM HAD NO VARIANT TEST UNTIL 2026-12-05.
         *
         * Every variant arm in the codebase takes its figure from `product_variants.price` /
         * `variation_price` and never reads `sale_price` -- `Product::ProductPrice()`,
         * `FlashSale::saleDiscount()`, the `WholesaleProduct` engine, and
         * {@see SalePriceBase::baseFor()}, whose own docblock says so; {@see flashSaleBaseFor()}
         * above states the same rule. Reporting the column here regardless meant that under
         * {@see HIGHEST_PRIORITY_ONLY} a shopper's coupon was withheld from a VARIANT line on the
         * strength of a discount the line never received -- the exact error direction
         * {@see flashSaleAppliesTo()} below is written to avoid, arriving two statements away from
         * it. Found by an independent review; `DiscountStackRuleTest` drives both directions.
         *
         * `=== 0` and not `!= 1`: `products.variant_product` is 0/1 with DEFAULT **1** in the
         * shipped schema, so the safe set is enumerated rather than the dangerous one.
         *
         * The `flash_sale` arm above is deliberately NOT given the same test: the engine DOES
         * apply a campaign to a variant line (`ProductPrice()`'s variant arm takes the discount
         * off `product_variants.price`), so that layer really is carried there.
         */
        if ((int) ($product->variant_product ?? 0) === 0 && SalePriceBase::present($product->sale_price ?? 0)) {
            $layers[] = self::LAYER_SALE_PRICE;
        }

        /*
         * RETURNED IN THE DECLARED ORDER, not in the order the two arms above happen to be typed.
         * The docblock promises "highest priority first" and until owner Decision 4 that was true
         * only because the arms were written in that sequence — a third arm inserted above would
         * have falsified the promise silently. `declaredOrder()` also de-duplicates, so the set
         * cannot report one layer twice.
         */
        return self::declaredOrder($layers);
    }

    /**
     * Is an active flash sale of this store naming this product right now?
     *
     * **IT ASKS THE ENGINE RATHER THAN RE-READING THE CAMPAIGN WINDOW**, and that is a correctness
     * requirement rather than tidiness. A second copy of the window comparison is how this class
     * and `Product::ProductPrice()` come to disagree about whether a sale is live, and the engine's
     * own predicate has three parts a copy gets wrong: the `$endDate < $startDate` overnight
     * correction, the fact that the LAST matching campaign wins (the loop overwrites its entry),
     * and the `PreOrder` arm that suppresses the flash sale entirely for an out-of-stock pre-order
     * line. A copy that missed the third would report a flash sale the engine did not apply, and
     * under {@see HIGHEST_PRIORITY_ONLY} that would withhold the shopper's coupon for a discount
     * they never got — the one direction of error that costs a real person money.
     *
     * `Product::activeFlashSaleFor()` is that predicate, lifted out of the two identical copies
     * `ProductPrice()` already carried so that there is one.
     */
    private static function flashSaleAppliesTo(int $storeId, int $productId): bool
    {
        return Product::activeFlashSaleFor($storeId, $productId) !== null;
    }
}
