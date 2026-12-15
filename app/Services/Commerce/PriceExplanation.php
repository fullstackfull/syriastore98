<?php

namespace App\Services\Commerce;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Tax;
use App\Models\TaxOption;

/**
 * `PRICE-006` — PREVIEW THE FINAL PRICE AND EXPLAIN HOW IT WAS CALCULATED.
 * =================================================================================================
 *
 * THE RECOVERED REQUIREMENT, verbatim from `DECISION-ID-REGISTER.md:103`:
 *
 *   `PRICE-006`  معاينة السعر النهائي وشرح طريقة حسابه.
 *                — *Preview the final price and explain how it was calculated*
 *
 * `DECISION-ID-REGISTER.md:532` lists it among the recovered requirements the 350-row traceability
 * matrix never carried.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ONE PROPERTY THAT MATTERS: AN EXPLANATION THAT DISAGREES WITH THE CHARGE IS WORSE THAN NONE
 * -------------------------------------------------------------------------------------------------
 * This class does not compute a price. It asks the shipped pricing engine for the price, derives a
 * component breakdown from the same rows that engine reads, and then **checks that the components
 * sum to the engine's own answer**. When they do not, it reports `reconciled => false` and a named
 * `unexplained` residual instead of presenting a breakdown that would be a lie.
 *
 * That check is the whole design, and it is why the duplication below is safe. The deltas are
 * derived from the same three primitives the engine uses — the `products` row, the store's active
 * `FlashSale` rows, and `Tax::tax_methods()` — so if the engine's expression ever changes (and
 * `J18` is still an open owner decision that WILL change it) this class does not quietly drift
 * into charging one number and explaining another. It stops explaining. `PriceExplanationTest`
 * asserts exactly that by mutating the engine and watching `reconciled` go false.
 *
 * **`J17` WAS DECIDED ON 2026-11-29 AND THIS CLASS WAS UPDATED WITH IT, WHICH IS THE PROCEDURE THE
 * PARAGRAPH ABOVE PREDICTED.** A stored `0` in `sale_price` now means "no sale price", so both
 * engines take their base from `App\Support\Commerce\SalePriceBase::baseFor()` and this class reads
 * the same predicate. Had it not been updated, it would have gone dark — `reconciled => false` on
 * every blank-sale-price row — which is the designed failure and not a regression.
 *
 * -------------------------------------------------------------------------------------------------
 * WHICH ENGINE. THERE ARE TWO, AND THAT IS A MEASURED FINDING, NOT A DESIGN CHOICE
 * -------------------------------------------------------------------------------------------------
 * `Price002WholesaleTierLayerMeasurementTest` measures that with `WholesaleProduct` active the cart
 * readers do not call `Product::ProductPrice()` at all — `WholesaleProduct::Wholesale_Product_price()`
 * answers instead, from a different base, and the two differ by up to the full price of the
 * product on identical data. So "explain the final price" has to begin by saying which engine is
 * going to charge it. `engineFor()` resolves that the same way the cart readers do, and when the
 * price-list engine governs, this class explains THAT engine and reconciles against ITS number.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS CLASS DELIBERATELY DOES NOT DO
 * -------------------------------------------------------------------------------------------------
 *   - It changes no amount, writes nothing, and has no side effects.
 *   - It does not rank discounts. `PRICE-004` ("explicit discount-priority rules") does not exist
 *     in this codebase and the rule is owner decision `J18`. This class reports the order the code
 *     actually applies, as an observation, and says in `notes` that no rule governs it.
 *   - It does not apply coupons. A coupon is allocated per BASKET, not per product
 *     (`CouponBasketAllocator`), so it is not a property of a product price preview. The
 *     `coupon_not_included` note says so rather than leaving the omission to be discovered.
 *   - It does not reach the shipper, the second tax pass at checkout (`GAP-143`) or the
 *     order-level totals. Its subject is one product line.
 *   - **IT AUTHORISES NOTHING.** `forProduct()` takes a slug and a product id and reads both
 *     without asking whose they are. `Product` is not in `config/tenancy.php`'s `scoped_models`
 *     and carries no effective global scope, so `Product::find()` here reaches every tenant's
 *     catalogue, and the breakdown it returns is a store's commercial configuration. Every caller
 *     must authorise the target itself and must derive it from the authenticated principal, never
 *     from request input -- `ProductController::price_explanation()` is the worked example.
 */
final class PriceExplanation
{
    /** `Product::ProductPrice()` — the host's pricing engine. */
    public const ENGINE_PRODUCT_PRICE = 'product_price';

    /** `WholesaleProduct::Wholesale_Product_price()` — `PRICE-002`'s price-list engine. */
    public const ENGINE_WHOLESALE = 'wholesale_price_list';

    /**
     * Which engine will charge this line, resolved the way the cart readers resolve it.
     *
     * `ApiController::cart_list()` and `Cart::cart_list_cookie()` both branch on
     * `module_is_active('WholesaleProduct')` first, and only the `SizeGuideline` arm — which has no
     * module in this repository — falls back to `Product::ProductPrice()`. `class_exists` is
     * checked as well because the `add_on_managers` row controls reachability while `loadAddons()`
     * controls whether the class is loaded, and a row without a load is a module
     * `module_is_active()` admits and whose class is missing.
     */
    public static function engineFor(): string
    {
        $wholesale = \Workdo\WholesaleProduct\app\Models\WholesaleProduct::class;

        if (module_is_active('WholesaleProduct') && class_exists($wholesale)) {
            return self::ENGINE_WHOLESALE;
        }

        return self::ENGINE_PRODUCT_PRICE;
    }

    /**
     * The breakdown for one product line.
     *
     * @param  string  $slug  the store slug, as the engine's own signature takes it
     * @param  int  $qty  the line quantity — it selects the price-list tier, so it is an INPUT
     *                    to the price and not merely a multiplier
     * @return array{
     *     engine: string,
     *     product_id: int,
     *     variant_id: int,
     *     qty: int,
     *     unit_charged: float,
     *     line_charged: float,
     *     components: list<array{code: string, label: string, amount: float, detail: string}>,
     *     components_total: float,
     *     reconciled: bool,
     *     residual: float,
     *     notes: list<string>
     * }
     */
    public static function forProduct(string $slug, int $productId, int $variantId = 0, int $qty = 1): array
    {
        $qty = max(1, $qty);
        $engine = self::engineFor();

        $product = Product::find($productId);

        if ($product === null) {
            return self::unexplainable($engine, $productId, $variantId, $qty, 'product_not_found');
        }

        return $engine === self::ENGINE_WHOLESALE
            ? self::explainWholesale($slug, $product, $variantId, $qty)
            : self::explainProductPrice($slug, $product, $variantId, $qty);
    }

    /*
    |--------------------------------------------------------------------------
    | engine 1 — Product::ProductPrice()
    |--------------------------------------------------------------------------
    */

    /**
     * @return array<string, mixed>
     */
    private static function explainProductPrice(string $slug, Product $product, int $variantId, int $qty): array
    {
        // THE CHARGE. Asked of the engine, never computed here. Everything below is an attempt to
        // ACCOUNT for this number, checked against it at the end.
        $unitCharged = round((float) Product::ProductPrice($slug, $product->id, $variantId), 2);

        $components = [];
        $notes = [];

        /*
         * `PRICE-004` / `PRICE-005` (owner ruling `J18`, 2026-12-03) — THE STORE AND ITS CAMPAIGN
         * ARE RESOLVED FIRST, because the store's stacking rule decides whether layer 1 applies
         * at all. They used to be resolved between layer 1 and layer 2, which is no longer
         * possible: under `HIGHEST_PRIORITY_ONLY` the flash sale SUPPRESSES the sale price, so
         * layer 1 cannot be written before the campaign is known.
         *
         * If this reordering is ever undone, the symptom is not a wrong price but
         * `reconciled => false`: the components would account for 72.00 while the engine charged
         * 90.00. `PriceExplanationTest::test_the_configured_discount_rule_is_explained_and_reconciles`
         * is the case that says so.
         */
        $slugStore = getStore($slug);
        $ssStoreId = empty($slugStore) ? null : (int) $slugStore->id;

        /*
         * `GAP-280` RESIDUAL, FOUND BY CI AND NOT BY THE LANE OR THE INTEGRATOR -- THE BREAKDOWN
         * STOPPED RECONCILING WITH THE CHARGE ON A FOREIGN PRODUCT.
         * =========================================================================================
         *
         * `GAP-280` made `Product::ProductPrice()` REFUSE a product belonging to another store and
         * return its contractual floor of 0. This method asks that engine for `$unitCharged` and
         * then accounts for the answer from the product's own columns -- which are still store B's
         * 80.00 base, store A's tax bands and whatever else resolves -- so the components went on
         * explaining a price nobody is charged. Measured on the merged tree: charge 0.00,
         * components 80.00, `residual -80`, `reconciled => false`. That is the one thing the class
         * docblock says this service must never do, and it is worse here than a wrong number: the
         * refusal IS the correct charge, so an unreconciled breakdown reports a working control as
         * a broken explanation.
         *
         * THE SHAPE IS THE PRICE-LIST BRANCH'S, deliberately: return EARLY naming the one thing
         * that applied, rather than letting the layers below accumulate against a charge they
         * cannot account for. The component is 0.00, so the breakdown reconciles against the
         * engine's 0.00 and the merchant is told WHY rather than shown an empty table.
         *
         * THE PREDICATE IS ASKED WITH THE SAME TWO INPUTS THE ENGINE ASKS IT WITH -- the slug's
         * store id and the product's `store_id`, through the shared
         * `CartLineProduct::provablyForeign()` -- because an explanation that resolved the store
         * differently from the charge could disagree with it about whether the refusal fired at
         * all, which is this defect again one layer out. A NULL `store_id` (nullable column,
         * legacy rows) and an unresolvable slug are both still priced and still explained, exactly
         * as before.
         *
         * NO NEW LOG LINE. `ProductPrice()` already logs the refusal with the same five fields; a
         * second one here would add an observability-inventory row saying nothing new and would
         * fire on every render of a page the engine has already reported.
         */
        if (\App\Support\Commerce\CartLineProduct::provablyForeign($product->store_id, $ssStoreId)) {
            $components[] = self::component('foreign_product_refused', __('Not sold by this store'), 0.00,
                __('This product belongs to another store, so this store\'s pricing engine refuses to price it. Nothing is charged, and none of this store\'s discounts, campaigns or tax bands apply to it.'));

            $notes[] = 'foreign_product_refused';

            return self::reconcile(self::ENGINE_PRODUCT_PRICE, $product->id, $variantId, $qty,
                $unitCharged, $components, $notes);
        }

        /*
         * `PRICE-002` / `GAP-186` — THE FIRST-PARTY PRICE LIST, EXPLAINED BEFORE THE OTHER LAYERS
         * BECAUSE IT REPLACES THEM.
         * =========================================================================================
         *
         * `DiscountStackPolicy::LAYER_PRICE_LIST` is rank 1 and "replaces the engine, it does not
         * discount its output", so when a configured first-party list governs this non-variant line
         * `Product::ProductPrice()` charges the list price with no sale price and no flash sale. If
         * this method went on to account for a sale price or a campaign, the symptom would not be a
         * wrong price — it would be `reconciled => false` on every list-priced line, the breakdown
         * explaining a figure the shopper is not charged, which is the half of `PRICE-006` that
         * fails silently. So the list branch returns here, naming the one layer that applied. It is
         * resolved SHOPPER-AWARE through the same reader the charge uses, so the explanation and the
         * charge cannot disagree about which price applied.
         */
        $ssListUnit = ($variantId === 0 && (int) ($product->variant_product ?? 0) === 0)
            ? \App\Support\Commerce\PriceListReader::unitPriceForShopper((int) $ssStoreId, (int) $product->id)
            : null;

        if ($ssListUnit !== null) {
            $listBaseline = round((float) $product->price, 2);

            $components[] = self::component('base_list_price', __('List price'), $listBaseline,
                __('The product\'s `price` column.'));

            $components[] = self::component('price_list', __('Price list'), round($ssListUnit - $listBaseline, 2), sprintf(
                /* translators: %s is the configured price-list unit price */
                __('A configured price list sets this product\'s price to %s for this store. A price list REPLACES the base price — it is not stacked with the sale price or a flash sale.'),
                number_format($ssListUnit, 2)
            ));

            $notes[] = 'price_list_applied';

            $preTax = round($ssListUnit, 2);

            if ($preTax < 0) {
                $components[] = self::component('negative_price_clamp', __('Clamped at zero'), -$preTax,
                    __('The price fell below zero and the engine clamps it to 0.00.'));
                $preTax = 0.0;
            }

            $components = array_merge($components, self::taxComponents($product, $preTax, $slug));

            $notes[] = 'coupon_not_included';

            return self::reconcile(self::ENGINE_PRODUCT_PRICE, $product->id, $variantId, $qty,
                $unitCharged, $components, $notes);
        }

        $flash = self::matchedFlashSale($product, $ssStoreId);
        $ssStacks = \App\Support\Commerce\DiscountStackPolicy::stacks($ssStoreId);

        // ---- layer 1: the base. `sale_price` OVERRIDES `price` when non-empty; it is not a
        // comparison, so a sale_price ABOVE list is honoured (measured, GAP-311).
        $list = round((float) ($variantId > 0
            ? (self::variantPrice($product, $variantId) ?? $product->price)
            : $product->price), 2);

        $salePrice = round((float) $product->sale_price, 2);
        /*
         * `SalePriceBase::present()`, NOT `! empty()` -- corrected 2026-11-30 after an independent
         * review found the two layers of this method disagreeing on exactly the spelling the
         * predicate exists for. Layer 2 thirty lines below takes its base from
         * `SalePriceBase::baseFor()`, whose `present()` is `(float) $x !== 0.0` BECAUSE
         * `empty('0.00')` is FALSE and some readers see this column as a string. On that input
         * layer 1 added a -100.00 `sale_price_override` and set the base to 0.0 while layer 2's
         * base was 100.00, so the breakdown would not reconcile.
         *
         * Latent rather than live, and measured before being called either: `Product` declares no
         * `$casts`, the column is a MySQL `double`, and `forProduct()` always hands this an
         * Eloquent model -- so the value is a float here and `'0.00'` is only reachable on the raw
         * read paths `present()`'s own docblock names. It also failed SAFE, to
         * `reconciled => false`, which is the designed refusal rather than a wrong price. Fixed
         * anyway: two layers of one method disagreeing about one predicate is how the next reader
         * is misled.
         */
        $ssSalePricePresent = $variantId === 0 && \App\Support\Commerce\SalePriceBase::present($product->sale_price);

        /*
         * AND THE RULE MAY HOLD IT BACK. The flash sale outranks the sale price
         * (`DiscountStackPolicy::PRIORITY`), so for a store configured for one discount only the
         * campaign comes off the LIST price and the sale price does not apply. Suppressed, not
         * ignored: the component below states it, with a zero amount, so the breakdown still adds
         * up to the charge and a merchant can see which promotion won.
         */
        $ssSalePriceSuppressed = $ssSalePricePresent && ! $ssStacks && $flash !== null;
        $usesSalePrice = $ssSalePricePresent && ! $ssSalePriceSuppressed;

        $components[] = self::component('base_list_price', __('List price'), $list,
            $variantId > 0 ? __('The variant\'s own price.') : __('The product\'s `price` column.'));

        if ($usesSalePrice) {
            $components[] = self::component('sale_price_override', __('Sale price'), $salePrice - $list, sprintf(
                /* translators: %s is the sale price */
                __('The `sale_price` column (%s) REPLACES the list price whenever it is non-empty. It is an override, not a comparison: a sale price above the list price is charged as-is.'),
                number_format($salePrice, 2)
            ));
        }

        if ($ssSalePriceSuppressed) {
            $components[] = self::component('sale_price_suppressed', __('Sale price held back'), 0.0, sprintf(
                /* translators: %s is the sale price that was not applied */
                __('This store applies only the highest-ranked discount, and the flash sale ranks above the sale price. The sale price (%s) is therefore not applied, and the flash sale is taken off the list price instead.'),
                number_format($salePrice, 2)
            ));
            $notes[] = 'discount_priority_rule_applied';
        }

        $base = $usesSalePrice ? $salePrice : $list;

        if ($variantId === 0 && ! $usesSalePrice) {
            $notes[] = 'blank_sale_price_is_absent';
        }

        // ---- layer 2: the flash sale.
        //
        // J17 (owner decision, 2026-11-29): this base used to be `$product->sale_price` RAW, so a
        // blank sale price (the stored `0`) discounted nothing down to 0.00. It is now
        // `SalePriceBase::baseFor()`, the same guard layer 1 uses — which, for a NON-VARIANT
        // product, makes the two identical. The "note the base" caveat below therefore now applies
        // only to a variant line, whose base is the variant's own price; the wording says so.
        $preTax = $base;

        if ($flash !== null) {
            /*
             * THE SAME SEAM THE ENGINE USES, not a second copy of the base rule. `J18`:
             * `DiscountStackPolicy::flashSaleBaseFor()` is `SalePriceBase::baseFor()` for a store
             * that stacks -- which is every store until a merchant configures otherwise, so this
             * figure does not move for anybody -- and the LIST price where the rule suppresses the
             * sale price. `Product::ProductPrice()` consults the identical call, so the two cannot
             * disagree about the base without this method reporting `reconciled => false`.
             */
            $flashBase = $variantId > 0
                ? (self::variantPrice($product, $variantId) ?? 0.0)
                : \App\Support\Commerce\DiscountStackPolicy::flashSaleBaseFor($product, $ssStoreId);

            $discounted = $flash['discount_type'] === 'flat'
                ? $flashBase - (float) $flash['discount_amount']
                : $flashBase - ($flashBase * (float) $flash['discount_amount'] / 100);

            $components[] = self::component('flash_sale', __('Flash sale'), round($discounted - $base, 2), sprintf(
                /* translators: 1: flat/percentage, 2: the amount, 3: the base it is taken off */
                __('A %1$s flash sale of %2$s, taken off %3$s. For a product with options the base is the chosen option\'s own price, not the price layer 1 resolved.'),
                $flash['discount_type'] === 'flat' ? __('fixed') : __('percentage'),
                number_format((float) $flash['discount_amount'], 2),
                number_format($flashBase, 2)
            ));

            $preTax = round($discounted, 2);

            /*
             * `PRICE-004`: THE RULE IS NAMED, WHERE THIS USED TO SAY THERE WAS NONE.
             *
             * The superseded code was `no_discount_priority_rule`, whose prose told the merchant
             * *"There is no discount-priority rule in this system"*. Owner ruling `J18` decided
             * one and `DiscountStackPolicy` implements it, so that sentence became a falsehood the
             * product was telling its own user -- which is worse than silence, because the whole
             * of `PRICE-006` is that the explanation can be relied on.
             *
             * Only emitted where TWO layers really are in play. The old code was pushed for any
             * flash sale at all, including on a product with no sale price, where "more than one
             * discount applies" was not true either. The suppressed arm emits its own note in
             * layer 1, so a store under the rule is never told that its discounts compound.
             */
            if ($ssStacks && $ssSalePricePresent) {
                $notes[] = 'discounts_compound_by_configuration';
            }
        }

        // ---- the clamp. `ProductPrice()` ends the discount section with `max($price, 0)`.
        if ($preTax < 0) {
            $components[] = self::component('negative_price_clamp', __('Clamped at zero'), -$preTax,
                __('The discounts took the price below zero and the engine clamps it to 0.00.'));
            $preTax = 0.0;
        }

        // ---- layer 3: tax bands, added per method, on the post-discount price.
        $components = array_merge($components, self::taxComponents($product, $preTax, $slug));

        $notes[] = 'coupon_not_included';

        return self::reconcile(self::ENGINE_PRODUCT_PRICE, $product->id, $variantId, $qty,
            $unitCharged, $components, $notes);
    }

    /*
    |--------------------------------------------------------------------------
    | engine 2 — WholesaleProduct::Wholesale_Product_price()  (PRICE-002)
    |--------------------------------------------------------------------------
    */

    /**
     * The price-list engine. Its own return value is a LINE total — `Wholesale_Product_price()`
     * multiplies by `qty` before taxing — so the charge is read as a line and divided back out for
     * `unit_charged`, rather than the reverse.
     *
     * @return array<string, mixed>
     */
    private static function explainWholesale(string $slug, Product $product, int $variantId, int $qty): array
    {
        $store = getStore($slug);

        if (empty($store)) {
            return self::unexplainable(self::ENGINE_WHOLESALE, $product->id, $variantId, $qty, 'store_not_found');
        }

        $variant = $variantId > 0 ? ProductVariant::find($variantId) : null;

        $answer = \App\Support\Commerce\WholesaleLinePrice::line(
            $product,
            ['qty' => $qty, 'varint' => $variant->variant ?? '', 'product_id' => $product->id],
            $store
        );

        if (! is_array($answer) || ! isset($answer['final_price'])) {
            // The engine's error paths return a `status`/`message` array, or nothing at all, and
            // both cart readers turn that into `?? 0` — a charge of zero. Reported as
            // unexplainable rather than explained as free.
            return self::unexplainable(self::ENGINE_WHOLESALE, $product->id, $variantId, $qty,
                'price_list_engine_returned_no_price');
        }

        $lineCharged = round((float) $answer['final_price'], 2);

        $components = [];
        $notes = [];
        $notes[] = 'price_list_engine_replaces_product_price';
        $notes[] = 'coupon_not_included';

        // `PRICE-002` (owner 2026-12-12): the first-party list WINS over the quantity tier
        // (`WholesaleLinePrice::line()` re-lines at the list price), so it is accounted FIRST and the
        // tier / base / campaign arms below do not run for a list-priced line. Shopper-aware, the
        // same reader the charge uses, so the breakdown reconciles against the figure charged.
        /* `PRICE-002`: the RATE and not only the unit price, so the breakdown can NAME the market the
           row applies in. This is the merchant-facing explanation, so the market -- the merchant's own
           label for their own region -- is theirs to be told; the shopper's breakdown is unchanged. */
        $ssListRate = \App\Support\Commerce\PriceListReader::rateForShopper(
            (int) $store->id, (int) $product->id, 0
        );
        $ssListUnit = $ssListRate?->unitPrice();

        $tier = self::matchedTier($product, $qty);

        if ($ssListUnit !== null) {
            $ssListMarket = $ssListRate?->marketId();
            $ssListMarketName = $ssListMarket === null
                ? null
                : (\App\Support\Commerce\MarketDirectory::namesFor((int) $store->id)[$ssListMarket] ?? null);

            $components[] = self::component('price_list', __('Price list'),
                round($ssListUnit * $qty, 2), $ssListMarketName !== null
                    ? sprintf(
                        /* translators: 1: unit price, 2: qty, 3: market name */
                        __('A configured price list sets this product\'s price to %1$s each in %3$s, charged for %2$d units. A price list REPLACES the base price and the quantity tier — the sale price and any flash sale do not apply.'),
                        number_format($ssListUnit, 2), $qty, $ssListMarketName
                    )
                    : sprintf(
                        /* translators: 1: unit price, 2: qty */
                        __('A configured price list sets this product\'s price to %1$s each for this store, charged for %2$d units. A price list REPLACES the base price and the quantity tier — the sale price and any flash sale do not apply.'),
                        number_format($ssListUnit, 2), $qty
                    ));
            $preTax = round($ssListUnit * $qty, 2);
            $notes[] = $ssListMarketName !== null ? 'price_list_market_applied' : 'price_list_applied';
        } elseif ($tier !== null) {
            $components[] = self::component('price_list_tier', __('Quantity tier'),
                round((float) $tier->per_product_price * $qty, 2), sprintf(
                    /* translators: 1: min qty, 2: max qty, 3: unit price, 4: qty */
                    __('A price-list tier for %1$d-%2$d units at %3$s each, matched at quantity %4$d. The tier REPLACES the base price and both product-level discounts — the sale price and any flash sale do not apply.'),
                    (int) $tier->min_qty, (int) $tier->max_qty,
                    number_format((float) $tier->per_product_price, 2), $qty
                ));
            $preTax = round((float) $tier->per_product_price * $qty, 2);
        } else {
            // J17 (owner decision, 2026-11-29): the engine's own no-tier base is
            // `$product->sale_price` UNGUARDED, which charged 0.00 for a blank sale price. The host
            // seam `WholesaleLinePrice` corrects that line before it is charged, so the
            // explanation must account for the SAME base or it would reconcile against a figure
            // nobody is charged. `baseFor()` is the one both now read.
            $hasSalePrice = \App\Support\Commerce\SalePriceBase::present($product->sale_price);
            $base = \App\Support\Commerce\SalePriceBase::baseFor($product);

            $components[] = self::component('price_list_base',
                $hasSalePrice ? __('Sale price') : __('List price'),
                round($base * $qty, 2), sprintf(
                    /* translators: 1: the quantity, 2: the unit price it falls back to */
                    __('No price-list tier matches quantity %1$d, so the price-list engine uses the product\'s own price of %2$s — its sale price when it has one, otherwise its list price.'),
                    $qty, number_format($base, 2)
                ));
            $preTax = round($base * $qty, 2);
            $notes[] = 'price_list_fallback_uses_the_product_price';

            /*
             * `GAP-346` UNDER `J18` — AND THE EXPLANATION HAD TO MOVE WITH THE CHARGE.
             *
             * `WholesaleLinePrice::line()` now prices a no-tier line through the host engine's own
             * campaign function, because the price-list layer does not apply to a line no tier
             * matches. This arm used to account for `baseFor()` alone and its prose said *"It does
             * not apply a flash sale"* -- both true before the ruling and both false after it.
             *
             * The failure if this were left behind is not a wrong price: it is `reconciled =>
             * false` on every discounted wholesale line, the explanation accounting for 80.00
             * while the shopper is charged 72.00. `PRICE-006` is that the preview can be relied
             * on, so an explanation that silently stops reconciling is the defect.
             *
             * Asked of the SAME function the seam asks, so the two cannot disagree about the
             * campaign window or its base.
             */
            $ssGovernedBase = (float) \App\Models\FlashSale::saleDiscount(
                $store, $product, $product->id, 0, $base
            );

            if (abs($ssGovernedBase - $base) >= 0.005) {
                $components[] = self::component('flash_sale', __('Flash sale'),
                    round(($ssGovernedBase - $base) * $qty, 2), sprintf(
                        /* translators: 1: the unit price after the campaign, 2: the base it came off */
                        __('No price-list tier matches this line, so the price list does not govern it and the product\'s own flash sale applies: %1$s a unit, taken off %2$s.'),
                        number_format($ssGovernedBase, 2), number_format($base, 2)
                    ));
                $preTax = round($ssGovernedBase * $qty, 2);
            }

            if (! $hasSalePrice) {
                $notes[] = 'blank_sale_price_is_absent';
            }
        }

        $components = array_merge($components, self::taxComponents($product, $preTax, $slug));

        $result = self::reconcile(self::ENGINE_WHOLESALE, $product->id, $variantId, $qty,
            $lineCharged, $components, $notes);

        // The wholesale engine answers a line, so `unit_charged` is derived and `line_charged` is
        // the measured figure -- the opposite way round from engine 1, and stated rather than
        // left for a reader to infer from a quantity of 1.
        $result['line_charged'] = $lineCharged;
        $result['unit_charged'] = $qty > 0 ? round($lineCharged / $qty, 2) : $lineCharged;

        return $result;
    }

    /*
    |--------------------------------------------------------------------------
    | shared readings of the engines' own primitives
    |--------------------------------------------------------------------------
    */

    /**
     * The tax bands, read exactly as `ProductPrice()` and `Tax::TaxCount()` read them.
     *
     * Both engines consult the same three things: `Tax::find($product->tax_id)`, that tax's
     * `tax_methods()` (which is already store-scoped inside the model) and the store's
     * `TaxOption` rows. Inclusive pricing adds nothing, which is why it produces a component of
     * 0.00 with an explanation rather than no component at all -- a merchant asking "why is there
     * no tax line" deserves the answer.
     *
     * @return list<array{code: string, label: string, amount: float, detail: string}>
     */
    private static function taxComponents(Product $product, float $preTax, string $slug): array
    {
        $tax = Tax::find($product->tax_id);

        if (! $tax || count($tax->tax_methods()) === 0) {
            return [];
        }

        $store = getStore($slug);
        $storeId = ! empty($store) ? $store->id : null;

        $options = $storeId === null ? [] : TaxOption::where('store_id', $storeId)
            ->pluck('value', 'name')->toArray();

        $inclusive = ($options['price_type'] ?? null) === 'inclusive'
            && ($options['shop_price'] ?? null) === 'including';

        if ($inclusive) {
            return [self::component('tax_inclusive', __('Tax (already included)'), 0.00,
                __('This store prices tax-inclusive, so the tax is already inside the figure above and nothing is added.'))];
        }

        $components = [];
        $taxTotal = 0.0;

        foreach ($tax->tax_methods() as $method) {
            $amount = (float) $method->tax_rate * $preTax / 100;
            $taxTotal += $amount;

            $components[] = self::component('tax_' . $method->id, (string) $method->name, round($amount, 2), sprintf(
                /* translators: 1: tax rate, 2: the amount it is charged on */
                __('%1$s%% of %2$s, added on top of the post-discount price.'),
                (string) $method->tax_rate, number_format($preTax, 2)
            ));
        }

        // `ProductPrice()` rounds the tax-INCLUSIVE total to a whole unit when `round_tax` is on,
        // so the rounding is its own line rather than an invisible adjustment inside the tax.
        if (($options['round_tax'] ?? null) == 1) {
            $rounded = round($preTax + $taxTotal);
            $delta = round($rounded - ($preTax + $taxTotal), 2);

            if (abs($delta) >= 0.005) {
                $components[] = self::component('tax_rounding', __('Rounding'), $delta,
                    __('This store rounds the tax-inclusive price to a whole unit.'));
            }
        }

        return $components;
    }

    /**
     * The flash sale that applies, matched with the same predicates `ProductPrice()` uses:
     * `store_id`, `is_active = 1`, the product's id inside the `sale_product` JSON array, and a
     * start/end window compared in the same timezone the engine forces.
     *
     * `ProductPrice()` keeps the LAST matching row (its loop overwrites `$latestSales[$productId]`
     * and does not break), so this does too. A store with two overlapping flash sales on one
     * product therefore has a winner decided by row order, which is `PRICE-004`'s absence again
     * and is surfaced in `notes`.
     *
     * THE STORE IS THE SLUG'S, and the one question that matters is whether this agrees with the
     * CHARGE. `Product` is not in `config/tenancy.php`'s `scoped_models` and carries no effective
     * global scope, so `ProductPrice($slug, $id)` can be reached with a product belonging to
     * another store.
     *
     * **WHAT HAPPENS THEN CHANGED ON 2026-12-05 AND THIS PARAGRAPH ARGUED THE OPPOSITE.** It said
     * the engine resolves flash sales for the slug's store whatever the product is, so keying the
     * match on `$product->store_id` would make the explanation disagree with the charge. That was
     * TRUE and is no longer: `Product::activeFlashSaleFor()` applied its store predicate only to a
     * row it loaded itself, so the badge was suppressed for a foreign product while the CHARGE
     * still took store A's campaign off it. The predicate now judges a supplied row too, so the
     * engine refuses — and this method, which asks that same predicate, refuses with it. The
     * agreement this paragraph exists to protect is therefore preserved by NOT adding an
     * exemption here: an opt-out would now be the thing that makes the explanation name a
     * campaign the shopper is not charged.
     *
     * @return array{discount_type: string, discount_amount: float}|null
     */
    private static function matchedFlashSale(Product $product, ?int $storeId): ?array
    {
        if ($storeId === null) {
            return null;
        }

        /*
         * `PRICE-001` — THE ENGINE'S OWN PREDICATE, NOT A FOURTH COPY OF IT.
         *
         * This method re-read the campaign window itself: `flash_sales` of the store, the
         * `$end < $start` overnight correction, last-row-wins. It agreed with
         * `Product::ProductPrice()` by inspection and NOT by construction, and it was missing one
         * part of the engine's predicate — the `PreOrder` arm that suppresses the flash sale
         * entirely for a signed-in customer on an out-of-stock or variant line. On that input this
         * method reported a flash sale the engine did not apply, and the breakdown would not have
         * reconciled.
         *
         * `Product::activeFlashSaleFor()` is the one predicate, lifted out of the two copies
         * `ProductPrice()` carried. The timezone is still restored here, which the engine does not
         * do: this method is called from a merchant-facing explanation rather than from the charge
         * path, and leaving the process in `Asia/Kolkata` is a side effect of someone else's
         * design that this one need not spread.
         */
        $previous = date_default_timezone_get();

        try {
            $matched = Product::activeFlashSaleFor($storeId, $product->id, $product);
        } finally {
            date_default_timezone_set($previous);
        }

        if ($matched === null) {
            return null;
        }

        /* The engine hands back the raw column values; the callers below compare the type with
           `===` and format the amount, so both are normalised once, here. */
        return [
            'discount_type' => (string) ($matched['discount_type'] ?? ''),
            'discount_amount' => (float) ($matched['discount_amount'] ?? 0),
        ];
    }

    /**
     * The price-list tier that matches, with the engine's own `break` — the FIRST matching row
     * wins, which is the opposite of the flash sale's last-row-wins and is worth a reader knowing.
     */
    private static function matchedTier(Product $product, int $qty): ?object
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('wholesale_products')) {
            return null;
        }

        foreach (\Illuminate\Support\Facades\DB::table('wholesale_products')
            ->where('product_id', $product->id)->get() as $row) {
            if ($qty >= (int) $row->min_qty && $qty <= (int) $row->max_qty) {
                return $row;
            }
        }

        return null;
    }

    private static function variantPrice(Product $product, int $variantId): ?float
    {
        $variant = ProductVariant::where('product_id', $product->id)->where('id', $variantId)->first();

        return $variant === null ? null : (float) $variant->price;
    }

    /*
    |--------------------------------------------------------------------------
    | the reconciliation — the only reason this class is safe to show a merchant
    |--------------------------------------------------------------------------
    */

    /**
     * @param  list<array{code: string, label: string, amount: float, detail: string}>  $components
     * @param  list<string>  $notes
     * @return array<string, mixed>
     */
    private static function reconcile(string $engine, int $productId, int $variantId, int $qty,
        float $charged, array $components, array $notes): array
    {
        $total = round(array_sum(array_column($components, 'amount')), 2);
        $residual = round($charged - $total, 2);
        $reconciled = abs($residual) < 0.005;

        if (! $reconciled) {
            // THE REFUSAL. The components do not account for the charge, so the breakdown is not
            // presented as complete: the gap is named, signed and labelled, and `reconciled` is
            // false so a caller can decline to show a breakdown at all. This is the branch an
            // owner decision landing on `J17` or `J18` will take until this class is updated with
            // it, and taking it is correct behaviour, not a bug.
            $components[] = self::component('unexplained', __('Unexplained difference'), $residual,
                __('The components above do not account for the price the pricing engine returned. Something in the pricing path is not represented here, so this breakdown is incomplete and must not be presented as the reason for the price.'));
            $notes[] = 'breakdown_does_not_reconcile';
        }

        return [
            'engine' => $engine,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'qty' => $qty,
            'unit_charged' => $charged,
            'line_charged' => round($charged * $qty, 2),
            'components' => $components,
            'components_total' => $reconciled ? $total : round($total + $residual, 2),
            'reconciled' => $reconciled,
            'residual' => $residual,
            'notes' => array_values(array_unique($notes)),
        ];
    }

    /** @return array<string, mixed> */
    private static function unexplainable(string $engine, int $productId, int $variantId, int $qty, string $reason): array
    {
        $notes = [];
        $notes[] = $reason;
        $notes[] = 'breakdown_does_not_reconcile';

        return [
            'engine' => $engine,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'qty' => $qty,
            'unit_charged' => null,
            'line_charged' => null,
            'components' => [],
            'components_total' => 0.00,
            'reconciled' => false,
            'residual' => 0.00,
            'notes' => $notes,
        ];
    }

    /** @return array{code: string, label: string, amount: float, detail: string} */
    private static function component(string $code, string $label, float $amount, string $detail): array
    {
        return ['code' => $code, 'label' => $label, 'amount' => round($amount, 2), 'detail' => $detail];
    }

    /**
     * The sentences behind the `notes` codes, so a surface renders prose and the codes stay stable
     * for a test to assert on.
     *
     * @return array<string, string>
     */
    public static function noteText(): array
    {
        return [
            'discounts_compound_by_configuration' => __('More than one discount applies to this product, and this store is set to combine every discount that applies. Each one comes off the price the one before it left. The ranking is: a price list or quantity tier, then a flash sale, then a sale price, then a pricing rule, and a coupon last. Change this under Settings, Discount Rules.'),
            'discount_priority_rule_applied' => __('More than one discount applies to this product, and this store is set to apply only the highest-ranked one. The ranking is: a price list or quantity tier, then a flash sale, then a sale price, then a pricing rule, and a coupon last. The rank decides, never the largest or the smallest figure. Change this under Settings, Discount Rules.'),
            'coupon_not_included' => __('Coupons are not included. A coupon is applied to the whole basket at checkout, not to a single product, so the final amount a customer pays may be lower than this.'),
            'price_list_applied' => __('A price list sets this product\'s price for this store, or for the customer group this shopper belongs to. A price list REPLACES the base price — the sale price and any flash sale are NOT applied on top of it. Change this under Price Lists.'),
            'price_list_market_applied' => __('A price list sets this product\'s price for one of your markets, and this shopper is shopping in that market. A price list REPLACES the base price — the sale price and any flash sale are NOT applied on top of it. When a price could apply for both a customer group and a market, the customer group wins. Change this under Price Lists, and your regions under Markets.'),
            'price_list_engine_replaces_product_price' => __('A price-list module is active for this store, and it replaces the ordinary pricing engine for this product. The sale price and any flash sale are NOT applied while it governs.'),
            'price_list_fallback_uses_the_product_price' => __('No price-list tier matches this quantity, so the price list does not govern this line. The product\'s own price is used — its sale price when it has one, otherwise its list price — and a flash sale on the product then applies to it.'),
            'blank_sale_price_is_absent' => __('This product has no sale price, so it is charged at its list price. A sale price of 0.00 means "no sale price" and does not make the product free; to give a product away, set its price to 0.00 and leave the sale price blank.'),
            'breakdown_does_not_reconcile' => __('This breakdown does not add up to the price the system will actually charge, so it is incomplete. Do not rely on it.'),
            'foreign_product_refused' => __('This product belongs to another store. This store\'s pricing engine refuses to price a product it does not sell, so the charge is 0.00 and none of this store\'s discounts, campaigns or tax bands are applied to it. It is also left out of any basket on this store, so it cannot be ordered here.'),
            'product_not_found' => __('No such product.'),
            'store_not_found' => __('No such store.'),
            'price_list_engine_returned_no_price' => __('The price-list module did not return a price for this product and quantity. On the shopper-facing paths that becomes a charge of 0.00.'),
        ];
    }
}
