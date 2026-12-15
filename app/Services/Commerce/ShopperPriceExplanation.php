<?php

namespace App\Services\Commerce;

use App\Models\Product;
use App\Models\Store;

/**
 * `PRICE-006` — THE SHOPPER'S HALF OF THE PRICE EXPLANATION.
 * =================================================================================================
 *
 * OWNER RULING, 2026-12-13, verbatim:
 *
 *   *"The owner explicitly authorizes shopper-facing price explanations. Display a clear, bilingual
 *   explanation of: Original selling price. Applicable discounts. Actual coupon savings. Taxes.
 *   Shipping charges. Final payable amount. Reuse the existing central pricing and explanation
 *   services. All amounts must be server-authoritative and reconcile with the actual checkout
 *   charge. Do not disclose merchant costs, profit margins, confidential pricing rules,
 *   customer-segment definitions, other customers' prices or internal commercial configuration."*
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS CLASS EXISTS RATHER THAN A SECOND BLADE OVER `PriceExplanation`
 * -------------------------------------------------------------------------------------------------
 * {@see PriceExplanation} is the central explanation service and this class asks IT for every
 * figure — it computes no price and reads no pricing row of its own. But that service is
 * MERCHANT-facing: its components are named `price_list`, `price_list_tier`, `flash_sale`,
 * `sale_price_suppressed`; its `detail` prose quotes column names and points at *"Settings,
 * Discount Rules"* and *"Price Lists"*; its `notes` name the store's configured stacking rule and
 * the customer group a price list was resolved for. Every one of those is *"confidential pricing
 * rules"*, *"customer-segment definitions"* or *"internal commercial configuration"* — the exact
 * four things the ruling forbids showing a shopper.
 *
 * So the shopper gets a PROJECTION, and the projection is the enforcement point. The ruling's
 * redaction is a property of this class, not of a template: a surface that renders
 * `$breakdown['rows']` cannot leak a rule name by forgetting to, because no rule name is ever in
 * the array it is handed.
 *
 * -------------------------------------------------------------------------------------------------
 * THE REDACTION IS A CLOSED VOCABULARY, NOT A LIST OF FORBIDDEN WORDS
 * -------------------------------------------------------------------------------------------------
 * CLAUDE.md records the measured lesson at length: *"when a census hunts for something dangerous,
 * enumerate the safe set instead"* — a list of dangerous spellings is always short by the one
 * nobody thought of. A projection built by STRIPPING forbidden codes out of
 * `PriceExplanation`'s components would be exactly that list, and the next component code added to
 * that service — which is a merchant-facing service that will keep gaining them — would flow
 * straight through to a shopper.
 *
 * This class is built the other way round. {@see ROW_CODES} is the complete set of row codes it can
 * emit and {@see NOTE_CODES} the complete set of notes; both are `const`, both are asserted. A
 * component arriving from `PriceExplanation` is never copied — it is BUCKETED by arithmetic
 * (is it the base, is it tax, is it an adjustment) and its code, its label and its `detail` are
 * discarded. An unknown component code therefore cannot name itself to a shopper even in
 * principle: the only thing that survives the projection is a NUMBER, and which of six buckets it
 * fell into.
 *
 * `TOP_LEVEL_KEYS` closes the same door one level up, so a future field cannot be added to the
 * payload without the ratchet that guards this class being edited by a person.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT MAKES IT SAFE TO SHOW: IT RECONCILES, OR IT SAYS IT CANNOT
 * -------------------------------------------------------------------------------------------------
 * The ruling's binding clause is *"must be server-authoritative and reconcile with the actual
 * checkout charge"*. This class inherits `PriceExplanation`'s whole discipline for that: the rows
 * are summed, the sum is compared with the figure the engine really charges, and when they
 * disagree the breakdown is **withdrawn** — `reconciled => false` and an empty `rows`, so a surface
 * has nothing to present rather than a plausible lie. An explanation that disagrees with the till
 * is worse than none, and for a SHOPPER it is worse still: it is the screen they will quote back
 * when the card is charged something else.
 *
 * It never invents a residual to make the arithmetic close. `PriceExplanation` appends an
 * `unexplained` component in that case and says in its own words that the breakdown *"must not be
 * presented as the reason for the price"*; this class reads that and refuses.
 *
 * -------------------------------------------------------------------------------------------------
 * TAX IS A DISCLOSURE ROW ON A BASKET AND A SUMMAND ON A LINE, AND THAT IS NOT AN INCONSISTENCY
 * -------------------------------------------------------------------------------------------------
 * `GAP-143` (a) / owner ruling §1 Q1: a basket's `total_final_price` ALREADY carries the tax band
 * once — `Product::ProductPrice()` made each line tax-inclusive and `ApiController::cart_list()`
 * stopped adding it a second time — and `total_tax_price` beside it is the DISCLOSED applicable
 * tax, which is what `orders.tax_price` records. So on a basket the tax row is *"of which tax"*
 * and is deliberately NOT part of the sum; adding it would overstate the total by the band, which
 * is the double-application that GAP-143 closed on the charge path.
 *
 * On a single product line the projection sums `PriceExplanation`'s own tax components, which are
 * the band it adds on top of the post-discount price for an exclusive-pricing store. For an
 * inclusive-pricing store that service emits a 0.00 `tax_inclusive` component instead, which sums
 * to nothing and raises the `tax_included_in_price` note.
 *
 * Both halves are measured by `ShopperPriceExplanationTest` rather than argued here.
 *
 * -------------------------------------------------------------------------------------------------
 * IT AUTHORISES NOTHING, AND TAKES NO IDENTIFIER FROM REQUEST INPUT
 * -------------------------------------------------------------------------------------------------
 * `PriceExplanation::forProduct()`'s own docblock warns that it reads a product without asking
 * whose it is — `Product` is not in `config/tenancy.php`'s `scoped_models` and carries no effective
 * global scope. This class does not widen that door and does not narrow it either: it takes an
 * already-resolved {@see Product} and {@see Store}, never an id, so a caller cannot hand it a
 * number out of the query string. The storefront's callers resolve the product the way the page
 * already does (`Product::where('slug', …)->where('store_id', $store->id)`), and the basket arm is
 * handed the basket the server itself just computed for the signed-in shopper or the cookie cart.
 *
 * {@see assertLineBelongsToStore()} is a refusal and not a predicate the caller can skip: a product
 * from another store yields the unavailable breakdown, because the one thing worse than showing a
 * shopper no explanation is showing them another merchant's commercial configuration.
 */
final class ShopperPriceExplanation
{
    /** One product line — the per-unit price a shopper will be charged for it. */
    public const SCOPE_LINE = 'line';

    /** The whole basket — what the checkout will charge. */
    public const SCOPE_BASKET = 'basket';

    /*
    |--------------------------------------------------------------------------
    | THE CLOSED VOCABULARY. Nothing outside these three lists can ever be emitted.
    |--------------------------------------------------------------------------
    */

    /** The ruling's first item: *"Original selling price"*. */
    public const ROW_ORIGINAL = 'original_price';

    /** The ruling's second: *"Applicable discounts"* — every product-level reduction, as ONE figure. */
    public const ROW_DISCOUNT = 'discount';

    /** The ruling's third: *"Actual coupon savings"* — what the coupon really took off, not its face value. */
    public const ROW_COUPON = 'coupon';

    /** The ruling's fourth: *"Taxes"*. */
    public const ROW_TAX = 'tax';

    /** The ruling's fifth: *"Shipping charges"*. */
    public const ROW_SHIPPING = 'shipping';

    /** The ruling's sixth: *"Final payable amount"*. */
    public const ROW_PAYABLE = 'payable';

    /**
     * EVERY row code this class can emit, in the order the ruling lists them.
     *
     * A surface may rely on this being closed. `ShopperPriceExplanationTest` asserts that no
     * fixture — price list, quantity tier, flash sale, sale price, segment rate, tax band, coupon,
     * shipping — can make a seventh appear.
     */
    public const ROW_CODES = [
        self::ROW_ORIGINAL,
        self::ROW_DISCOUNT,
        self::ROW_COUPON,
        self::ROW_TAX,
        self::ROW_SHIPPING,
        self::ROW_PAYABLE,
    ];

    /**
     * How a row behaves in the arithmetic, so a template never has to decide from the code.
     *
     *   base       the figure the breakdown starts from
     *   saving     subtracted, and rendered as a saving rather than a negative charge
     *   charge     added
     *   disclosure NOT part of the sum — stated because the shopper is owed the figure
     *   total      the payable
     */
    public const KIND_BASE = 'base';

    public const KIND_SAVING = 'saving';

    public const KIND_CHARGE = 'charge';

    public const KIND_DISCLOSURE = 'disclosure';

    public const KIND_TOTAL = 'total';

    /** Every note code this class can emit. Prose for each is in {@see noteText()}. */
    public const NOTE_CODES = [
        'tax_included_in_price',
        'tax_none',
        'coupon_applies_at_checkout',
        'shipping_calculated_at_checkout',
        'price_per_unit',
        'breakdown_unavailable',
    ];

    /**
     * The payload's complete key set.
     *
     * Closed for the same reason the row codes are: a field added here reaches every storefront
     * surface at once, and the ruling's prohibitions are about FIELDS as much as about words.
     */
    public const TOP_LEVEL_KEYS = [
        'scope', 'store_id', 'qty', 'rows', 'payable', 'reconciled', 'notes',
    ];

    /** Money is compared at the cent, the same tolerance `PriceExplanation::reconcile()` uses. */
    private const TOLERANCE = 0.005;

    /*
    |--------------------------------------------------------------------------
    | one product line
    |--------------------------------------------------------------------------
    */

    /**
     * The shopper-safe breakdown for one product line.
     *
     * @param  Store  $store  the store whose page this is, already resolved by the caller
     * @param  Product  $product  the product row, already resolved AND already authorised
     * @param  int  $variantId  the chosen variant, 0 for a product without options
     * @param  int  $qty  the line quantity. It SELECTS a price-list tier, so it is an input to the
     *                    price and not merely a multiplier — see `PriceExplanation::forProduct()`.
     * @return array<string, mixed>  keyed by {@see TOP_LEVEL_KEYS}
     */
    public static function forProductLine(Store $store, Product $product, int $variantId = 0, int $qty = 1): array
    {
        $qty = max(1, $qty);

        if (! self::assertLineBelongsToStore($store, $product)) {
            return self::unavailable(self::SCOPE_LINE, (int) $store->id, $qty);
        }

        // THE CENTRAL SERVICE, ASKED AND NOT COPIED. Every figure below comes out of this call.
        $explained = PriceExplanation::forProduct((string) $store->slug, (int) $product->id, $variantId, $qty);

        $charged = $explained['unit_charged'] ?? null;

        if ($charged === null || empty($explained['reconciled'])) {
            // The central service could not account for the engine's own answer, so there is no
            // honest breakdown to project. Withdrawn rather than approximated.
            return self::unavailable(self::SCOPE_LINE, (int) $store->id, $qty);
        }

        $buckets = self::bucket($explained['components'] ?? []);

        if ($buckets === null) {
            return self::unavailable(self::SCOPE_LINE, (int) $store->id, $qty);
        }

        [$base, $adjustment, $tax, $taxStated] = $buckets;

        /*
         * A SALE PRICE ABOVE THE LIST PRICE IS CHARGED AS-IS (measured, `GAP-311`), so the
         * adjustment bucket can be POSITIVE. Printing *"Original 100.00 / Discount +20.00"* would
         * tell a shopper they are getting a discount while charging them a surcharge, so when
         * nothing was taken off there is no original row and no discount row: the price the
         * merchant is asking IS the original selling price, and the breakdown says so by having
         * only the one figure. This keeps the arithmetic an identity either way.
         */
        $original = $adjustment < 0.0 ? $base : round($base + $adjustment, 2);
        $discount = $adjustment < 0.0 ? $adjustment : 0.0;

        $rows = [];
        $rows[] = self::row(self::ROW_ORIGINAL, __('Original price'), $original, self::KIND_BASE);

        if (abs($discount) >= self::TOLERANCE) {
            $rows[] = self::row(self::ROW_DISCOUNT, __('Discount'), $discount, self::KIND_SAVING);
        }

        if (abs($tax) >= self::TOLERANCE) {
            $rows[] = self::row(self::ROW_TAX, __('Tax'), $tax, self::KIND_CHARGE);
        }

        $rows[] = self::row(self::ROW_PAYABLE, __('Price per unit'), round((float) $charged, 2), self::KIND_TOTAL);

        $notes = ['price_per_unit', 'coupon_applies_at_checkout', 'shipping_calculated_at_checkout'];

        if ($taxStated && abs($tax) < self::TOLERANCE) {
            $notes[] = 'tax_included_in_price';
        }

        if (! $taxStated) {
            $notes[] = 'tax_none';
        }

        // THE CHECK. `$original + $discount + $tax` must be the figure the engine returned.
        return self::settle(self::SCOPE_LINE, (int) $store->id, $qty, $rows, (float) $charged, $notes);
    }

    /*
    |--------------------------------------------------------------------------
    | the whole basket
    |--------------------------------------------------------------------------
    */

    /**
     * The shopper-safe breakdown for a basket, for the cart and checkout summaries.
     *
     * EVERY FIGURE IS THE SERVER'S OWN. The basket array is whatever
     * `ApiController::cart_list()` (signed in) or `Cart::cart_list_cookie()` (guest) just
     * returned — the same read `ApiController::place_order()` prices the order from — so the
     * shopper is shown the merchant's server-side figures and never anything derived from a
     * request field. Nothing here reads the request.
     *
     * THE ONE FIGURE THE BASKET READER DOES NOT PUBLISH IS THE ORIGINAL SELLING PRICE, which is
     * the ruling's first item, so it is asked of the central service line by line — see
     * {@see originalMerchandiseFor()} for the measurement that forced that and for the guard that
     * makes the derived figure safe to print.
     *
     * @param  object|array<string, mixed>  $basket  `$response->data` from either basket reader
     * @param  Store  $store  the store the basket belongs to
     * @param  float|null  $shipping  the server-resolved delivery charge, or null when the plan has
     *                                no shipping or no method has been chosen yet
     * @param  float|null  $payable  THE AMOUNT THE SURFACE IS ABOUT TO CHARGE. Passed in rather
     *                               than recomputed, because the reconciliation is only worth
     *                               anything if it is against the figure the shopper really pays.
     *                               Null falls back to the basket's own `total_sub_price`.
     * @return array<string, mixed>  keyed by {@see TOP_LEVEL_KEYS}
     */
    public static function forBasket($basket, Store $store, ?float $shipping = null, ?float $payable = null): array
    {
        $data = self::asArray($basket);
        $storeId = (int) $store->id;

        if ($data === null || (int) ($data['cart_total_product'] ?? 0) < 1) {
            return self::unavailable(self::SCOPE_BASKET, $storeId, 0);
        }

        $afterDiscount = self::money($data, 'total_final_price');
        $couponSaving = self::money($data, 'total_coupon_price');
        $tax = self::money($data, 'total_tax_price');

        $shippingCharge = round((float) ($shipping ?? 0.0), 2);
        $charged = $payable === null ? self::money($data, 'total_sub_price') : round($payable, 2);

        /*
         * THE PRODUCT-LEVEL REDUCTION, AS ONE FIGURE — a sale price, a flash sale, a price list, a
         * quantity tier, a pricing rule or a promotion, WITHOUT naming which. Naming which is the
         * ruling's prohibition, and it is also the reason one row is the right shape: a shopper is
         * owed what they saved, not the merchant's promotion architecture.
         *
         * A `MKT-003` promotion needs no row of its own: `$cart_final_price` is reduced by
         * `$ssBogoPrice` before `total_final_price` is published, so the promotion is already
         * inside this difference and `total_bogo_price` beside it would count it twice.
         */
        $originalGross = self::originalMerchandiseFor($data, $store, $afterDiscount);
        $discount = $originalGross === null ? 0.0 : round($afterDiscount - $originalGross, 2);

        $rows = [];
        $notes = [];

        if ($originalGross !== null && $discount < -self::TOLERANCE) {
            $rows[] = self::row(self::ROW_ORIGINAL, __('Original price'), $originalGross, self::KIND_BASE);
            $rows[] = self::row(self::ROW_DISCOUNT, __('Discount'), $discount, self::KIND_SAVING);
        } else {
            /*
             * NOTHING WAS TAKEN OFF, or the saving could not be PROVED — see
             * `originalMerchandiseFor()`. Either way the shopper gets one merchandise figure and no
             * discount row, which is the honest presentation: the remaining rows are still the
             * server's own and still add up to the amount on the pay button. Printing an
             * unprovable "you saved" line above a correct total is the failure this avoids.
             */
            $rows[] = self::row(self::ROW_ORIGINAL, __('Original price'), $afterDiscount, self::KIND_BASE);
            $discount = 0.0;
        }

        if ($couponSaving >= self::TOLERANCE) {
            $rows[] = self::row(self::ROW_COUPON, __('Coupon saving'), -$couponSaving, self::KIND_SAVING);
        }

        if ($shipping !== null) {
            $rows[] = self::row(self::ROW_SHIPPING, __('Shipping'), $shippingCharge, self::KIND_CHARGE);
        } else {
            $notes[] = 'shipping_calculated_at_checkout';
        }

        /*
         * TAX IS STATED, NOT ADDED. See this class's docblock: under `GAP-143` (a) the band is
         * already inside `total_final_price`, so a summand here would charge it twice on the
         * screen. `disclosure` is what tells the template to render it as *"of which tax"*.
         */
        if ($tax >= self::TOLERANCE) {
            $rows[] = self::row(self::ROW_TAX, __('Tax'), $tax, self::KIND_DISCLOSURE);
        } else {
            $notes[] = 'tax_none';
        }

        $rows[] = self::row(self::ROW_PAYABLE, __('Total payable'), $charged, self::KIND_TOTAL);

        return self::settle(self::SCOPE_BASKET, $storeId, (int) ($data['cart_total_qty'] ?? 0), $rows, $charged, $notes);
    }

    /*
    |--------------------------------------------------------------------------
    | bucketing, reconciliation, and the refusal
    |--------------------------------------------------------------------------
    */

    /**
     * THE BASKET'S ORIGINAL SELLING PRICE, asked of the central service line by line.
     *
     * -------------------------------------------------------------------------------------------
     * WHY THE BASKET'S OWN `original_price` KEY IS NOT IT, MEASURED RATHER THAN ASSUMED
     * -------------------------------------------------------------------------------------------
     * The obvious source is `cart_list()`'s `original_price`, and it is the wrong one. Its
     * per-line source is `$product_orignal_price = !empty($value->product_data->sale_price) ?
     * $value->product_data->sale_price : 0` — the SALE price, not the list price — so on a
     * 100.00 product discounted to 80.00 and taken twice it answers **160.00**, which is exactly
     * `total_final_price`. Measured through the real `/api/{slug}/cart-list` reader: a shopper
     * would have been shown *"Original 160.00, you saved 0.00"* on a basket that really saved them
     * 40.00. On a variant line the same column reads `product_variants.original_price`, which can
     * be 0, i.e. an "original" BELOW the price charged.
     *
     * So the figure is derived from {@see PriceExplanation} — the same central service the product
     * page explains a line with, which is what the ruling's *"reuse the existing central pricing
     * and explanation services"* asks for — and never recomputed here.
     *
     * -------------------------------------------------------------------------------------------
     * THE GUARD IS WHAT MAKES A DERIVED FIGURE SAFE TO PRINT
     * -------------------------------------------------------------------------------------------
     * A per-line sum is only the basket's pre-discount value if the per-line CHARGES add up to the
     * basket's own merchandise figure. Where they do not — a `MKT-003` promotion, which is
     * subtracted from the basket after the lines are priced; a bundle; an engine whose line the
     * explanation cannot account for — this returns null and the caller shows no saving at all
     * rather than a saving it cannot stand behind. The check is `abs(Σ line_charged -
     * total_final_price) < half a cent` and there is no tolerance beyond that.
     *
     * -------------------------------------------------------------------------------------------
     * IT IS GROSSED UP, BECAUSE THE BASKET'S FIGURES ARE GROSS
     * -------------------------------------------------------------------------------------------
     * `total_final_price` carries the tax band inside it (`GAP-143` (a)); the central service's
     * components are the pre-tax base, the pre-tax adjustment and the band computed on the
     * POST-discount price. So the band implied by an UNdiscounted line is larger, and the rate is
     * recovered from the two figures the service already returns rather than re-read from
     * `tax_methods` — a second read of the band would be a second tax engine, and it would also be
     * free to disagree with the first. For a store that prices tax-inclusive the service reports a
     * 0.00 band, the recovered rate is 0, and the figure is the base unchanged, which is correct.
     *
     * @param  array<string, mixed>  $data
     * @return float|null  null when the saving cannot be proved
     */
    private static function originalMerchandiseFor(array $data, Store $store, float $afterDiscount): ?float
    {
        $lines = $data['product_list'] ?? null;

        if (! is_array($lines) || $lines === []) {
            return null;
        }

        $original = 0.0;
        $charged = 0.0;

        foreach ($lines as $rawLine) {
            $line = self::asArray($rawLine);

            if ($line === null) {
                return null;
            }

            $productId = (int) ($line['product_id'] ?? 0);
            $variantId = (int) ($line['variant_id'] ?? 0);
            $qty = max(1, (int) ($line['qty'] ?? 0));

            /*
             * THE LINE'S PRODUCT REALLY BELONGS TO THIS STORE. The ids come from the server's own
             * basket read and `Cart` IS store-scoped, so this is a belt on a brace — but `Product`
             * is not scoped at all, the explanation service authorises nothing, and the figure
             * being built is a store's commercial configuration. A predicate here costs one indexed
             * read per line and removes the question.
             */
            $product = Product::where('id', $productId)->where('store_id', $store->id)->first();

            if ($product === null) {
                return null;
            }

            $explained = PriceExplanation::forProduct((string) $store->slug, $productId, $variantId, $qty);

            if (empty($explained['reconciled']) || ($explained['line_charged'] ?? null) === null) {
                return null;
            }

            $buckets = self::bucket($explained['components'] ?? []);

            if ($buckets === null) {
                return null;
            }

            [$base, $adjustment, $band] = $buckets;

            $lineCharged = round((float) $explained['line_charged'], 2);
            $charged += $lineCharged;

            if ($adjustment >= 0.0) {
                // Nothing was taken off this line, so its pre-discount value is what it charges.
                $original += $lineCharged;

                continue;
            }

            /*
             * `explainWholesale()`'s components are LINE totals (it multiplies by `qty` itself);
             * `explainProductPrice()`'s are per unit. The scale is read off the engine the service
             * reports rather than guessed from the numbers, and the engine's NAME goes no further
             * than this expression — it never reaches the payload.
             */
            $perLine = ($explained['engine'] ?? null) === PriceExplanation::ENGINE_WHOLESALE;
            $scale = $perLine ? 1 : $qty;

            $taxable = $base + $adjustment;
            $rate = abs($taxable) < self::TOLERANCE ? 0.0 : $band / $taxable;

            $original += round($base * (1 + $rate) * $scale, 2);
        }

        if (abs(round($charged - $afterDiscount, 2)) >= self::TOLERANCE) {
            return null;
        }

        return round($original, 2);
    }

    /**
     * Fold `PriceExplanation`'s components into three numbers, discarding every name.
     *
     * THIS IS THE REDACTION. A component's `code`, `label` and `detail` are read for ONE decision —
     * which of three buckets its `amount` belongs in — and are then dropped on the floor. Nothing a
     * component says about a pricing rule, a price list, a customer group or a settings page can
     * survive, including from a component code that does not exist yet.
     *
     * The recognition is the central service's own convention, and only two codes are recognised at
     * all: `base_list_price` (the figure the breakdown starts from) and the `tax`-prefixed family
     * it emits per tax method. Everything else is an ADJUSTMENT by default, which is the safe
     * direction: an unrecognised reduction still reaches the shopper as part of their discount
     * rather than being silently dropped out of a sum that then fails to reconcile.
     *
     * @param  list<array<string, mixed>>  $components
     * @return array{0: float, 1: float, 2: float, 3: bool}|null  base, adjustment, tax, tax-was-stated
     */
    private static function bucket(array $components): ?array
    {
        $base = 0.0;
        $adjustment = 0.0;
        $tax = 0.0;
        $taxStated = false;

        foreach ($components as $component) {
            if (! is_array($component)) {
                return null;
            }

            $code = (string) ($component['code'] ?? '');
            $amount = round((float) ($component['amount'] ?? 0), 2);

            if ($code === 'unexplained') {
                // The central service's own refusal. Honoured, never absorbed.
                return null;
            }

            if ($code === 'base_list_price') {
                $base += $amount;

                continue;
            }

            if (str_starts_with($code, 'tax')) {
                $tax += $amount;
                $taxStated = true;

                continue;
            }

            $adjustment += $amount;
        }

        return [round($base, 2), round($adjustment, 2), round($tax, 2), $taxStated];
    }

    /**
     * Sum the rows, compare with the charge, and withdraw the breakdown when they disagree.
     *
     * `disclosure` rows are excluded from the sum by design — see the tax note in the class
     * docblock — and `total` is the figure being checked against, not a summand.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $notes
     * @return array<string, mixed>
     */
    private static function settle(string $scope, int $storeId, int $qty, array $rows, float $charged, array $notes): array
    {
        $sum = 0.0;

        foreach ($rows as $row) {
            if (in_array($row['kind'], [self::KIND_BASE, self::KIND_SAVING, self::KIND_CHARGE], true)) {
                $sum += (float) $row['amount'];
            }
        }

        if (abs(round($sum - $charged, 2)) >= self::TOLERANCE) {
            /*
             * THE REFUSAL, AND IT IS DELIBERATELY TOTAL. `PriceExplanation` keeps its rows visible
             * beside an `unexplained` line because its reader is the merchant who can act on the
             * discrepancy. A SHOPPER cannot, and a breakdown that does not add up to the figure on
             * the pay button is the screen they will quote when the card is charged something
             * else — so there is nothing to render, and the surface shows the price alone.
             */
            return self::unavailable($scope, $storeId, $qty);
        }

        return [
            'scope' => $scope,
            'store_id' => $storeId,
            'qty' => $qty,
            'rows' => array_values($rows),
            'payable' => round($charged, 2),
            'reconciled' => true,
            'notes' => array_values(array_unique($notes)),
        ];
    }

    /** @return array<string, mixed> */
    private static function unavailable(string $scope, int $storeId, int $qty): array
    {
        return [
            'scope' => $scope,
            'store_id' => $storeId,
            'qty' => $qty,
            'rows' => [],
            'payable' => null,
            'reconciled' => false,
            'notes' => ['breakdown_unavailable'],
        ];
    }

    /**
     * The product really belongs to the store whose page this is.
     *
     * `Product` carries no effective global scope (CLAUDE.md's scoped-model table; it is absent
     * from `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` short-circuits
     * and adds NO predicate for any principal), so a caller that resolved its product any way other
     * than the storefront's own `where('store_id', …)` could hand this class a foreign row. The
     * breakdown is a store's commercial configuration reduced to six numbers, and six numbers about
     * somebody else's store is still somebody else's store.
     *
     * A NULL `store_id` is refused too: a product belonging to no store cannot be shown as
     * belonging to this one.
     */
    private static function assertLineBelongsToStore(Store $store, Product $product): bool
    {
        return $product->store_id !== null && (int) $product->store_id === (int) $store->id;
    }

    /** @param  object|array<string, mixed>  $basket @return array<string, mixed>|null */
    private static function asArray($basket): ?array
    {
        if (is_array($basket)) {
            return $basket;
        }

        if (is_object($basket)) {
            return (array) $basket;
        }

        return null;
    }

    /**
     * One basket figure, read defensively.
     *
     * Both basket readers push their money through `SetNumber()`, which returns a STRING on some
     * paths — and `'1,234.00'` casts to `1.0`, which would silently understate a large basket. The
     * separator is stripped for that reason rather than trusted away.
     *
     * @param  array<string, mixed>  $data
     */
    private static function money(array $data, string $key): float
    {
        $value = $data[$key] ?? 0;

        if (is_string($value)) {
            $value = str_replace(',', '', $value);
        }

        return round((float) $value, 2);
    }

    /** @return array{code: string, label: string, amount: float, kind: string} */
    private static function row(string $code, string $label, float $amount, string $kind): array
    {
        return ['code' => $code, 'label' => $label, 'amount' => round($amount, 2), 'kind' => $kind];
    }

    /**
     * The sentence behind each note code.
     *
     * Separate from the codes so a surface renders prose while a test asserts on something stable,
     * which is the arrangement `PriceExplanation::noteText()` already uses. Every string here has a
     * real entry in `resources/lang/ar.json`: a missing entry returns the English string and
     * renders perfectly, in the right direction, in the wrong language —
     * `ShopperPriceExplanationTest` asserts each one is declared.
     *
     * NOTHING HERE NAMES A RULE. The merchant's own note text explains WHICH discount won and
     * where to change it; a shopper is told only what the figure does and does not include.
     *
     * @return array<string, string>
     */
    public static function noteText(): array
    {
        return [
            'price_per_unit' => __('This is the price for one unit. The amount you pay is confirmed at checkout.'),
            'coupon_applies_at_checkout' => __('A coupon is applied to your whole basket at checkout, so it is not included here.'),
            'shipping_calculated_at_checkout' => __('Shipping is calculated at checkout once you have chosen a delivery address and method.'),
            'tax_included_in_price' => __('Tax is already included in this price, so nothing is added at checkout.'),
            'tax_none' => __('No tax applies to this price.'),
            'breakdown_unavailable' => __('A detailed breakdown is not available for this price right now. The price shown is the price you pay.'),
        ];
    }
}
