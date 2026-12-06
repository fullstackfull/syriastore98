<?php

namespace App\Support\Catalogue;

use App\Models\Product;
use App\Models\ProductVariant;

/**
 * `PRD-003` — WHICH VARIANT A SHOPPER'S CHOICE OF OPTIONS NAMES, RESOLVED ON THE SERVER.
 * =================================================================================================
 *
 *     PRD-003  متغيرات وخيارات وتخصيصات نصية وملفات وألوان.
 *              Variants, options, and text/file/colour customisations
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS EXISTS AT ALL: THE CHOOSER A SHOPPER SEES DOES NOT KNOW THE VARIANT.
 * -------------------------------------------------------------------------------------------------
 *
 * `front_end/common/product/variant.blade.php` renders one `<select name="varint[<attribute>]">`
 * per attribute — colour, size — and `products.variant_product = 1` means the sellable rows are in
 * `product_variants`, each identified by a `variant` string that joins the chosen TERMS with `-`.
 * Nothing on the page carries the id of the row the shopper has just described. The shipped
 * storefront closes that gap in JavaScript: `public/assets/js/front-theme.js`'s `product_price()`
 * serialises `.variant_form`, posts it to `product.price`, and writes the answer back onto the
 * add-to-cart button's `variant_id` ATTRIBUTE. So a shopper with no script can describe a variant
 * and has no way to buy it, and any server-side door that wants to accept their choice has to do
 * this resolution itself.
 *
 * THE JOIN IS THE EXISTING CONTRACT, READ FROM THE EXISTING CODE and not invented here:
 * `ProductController::product_price()` builds `implode('-', $varint)` and the merchant's own
 * variant rows are written with the same `-` join. This class is the same contract with the
 * comparison moved into PHP.
 *
 * -------------------------------------------------------------------------------------------------
 * COMPARED IN PHP, NOT WITH `LIKE`, AND THAT IS A CORRECTION RATHER THAN A STYLE CHOICE.
 * -------------------------------------------------------------------------------------------------
 *
 * The shipped resolution is `whereRaw("REPLACE(variant, ' ', '') LIKE ?", [$name])` over a string
 * the shopper posted. `%` and `_` are wildcards in `LIKE`, so a posted `%` describes EVERY variant
 * of that product and the first row wins — the shopper is quoted a price for a variant they did
 * not choose. Measured consequence is confined to that product's own rows (the lookup is keyed on
 * `product_id`), so it is a display defect and not a tenancy one, and it is reported rather than
 * changed here: three arms of a 4,000-line handler share it and that is its own slice.
 *
 * An exact comparison also behaves the same on every engine. `LIKE` is case-insensitive under
 * MySQL's default collation and case-sensitive for non-ASCII under SQLite, so a test on SQLite and
 * a shop on MySQL would disagree about an Arabic term — and Arabic terms are the normal case here.
 * {@see normalise()} states the one rule both sides are measured by.
 *
 * -------------------------------------------------------------------------------------------------
 * THE PRODUCT IS AN OBJECT, NOT AN ID, SO THE TENANT IS ALREADY SETTLED.
 * -------------------------------------------------------------------------------------------------
 *
 * `ProductVariant` carries no `StoreScope` and is not in `config/tenancy.php`'s `scoped_models`, so
 * a bare `ProductVariant::find()` reaches every tenant's rows — the measured shape of
 * `P01-COMMERCE-SEC-03`. Taking the `Product` the caller has already store-checked, and pairing
 * every candidate on `product_id`, means this class cannot be the place that loses the tenant:
 * there is no id-shaped argument for a caller to pass the wrong thing to. `product_variants.store_id`
 * is nullable, which is why the pairing is on the product and not on the column.
 */
final class VariantCombination
{
    /**
     * The variant row a shopper's chosen terms describe, or null.
     *
     * NULL IS NOT AN ERROR MESSAGE. The caller decides what an unresolved combination means — the
     * personalisation door reports it to the shopper as "that combination is not available", and
     * the basket writer refuses an unpaired variant on its own. Returning null rather than
     * guessing the first row is the point: a quietly substituted variant is a shopper receiving
     * something they did not order.
     *
     * @param  mixed  $chosen  the posted `varint` bag: `['Colour' => 'Red', 'Size' => 'M']`, or
     *                         the already-joined string the legacy client posts
     */
    public static function resolve(Product $product, mixed $chosen): ?ProductVariant
    {
        $wanted = self::wantedName($chosen);

        if ($wanted === '') {
            return null;
        }

        foreach (self::variantsOf($product) as $row) {
            if (self::normalise((string) $row->variant) === $wanted) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Every variant row of this product, in the merchant's own id order.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, ProductVariant>
     */
    public static function variantsOf(Product $product)
    {
        return ProductVariant::query()
            ->where('product_variants.product_id', (int) $product->id)
            ->orderBy('product_variants.id')
            ->get();
    }

    /**
     * Is this variant row one a shopper may actually buy?
     *
     * `variation_option` is a comma-joined bag of flags, and `enabled` is the merchant's switch for
     * the row. READ THE SAME WAY `CartController::product_cartlist()` reads it, because a chooser
     * that offers a combination the writer then refuses is the defect `INV-004` was written for.
     * Stock is deliberately NOT consulted here: the writer owns the stock rules (threshold,
     * `stock_order_status`, `INV-006`'s backorder permission), and a second copy of them would be
     * a second answer.
     */
    public static function isOffered(ProductVariant $variant): bool
    {
        return in_array('enabled', explode(',', (string) $variant->variation_option), true);
    }

    /**
     * The joined name a posted bag describes.
     *
     * ORDER IS THE POSTED ORDER, which is the order the attributes are rendered in — the same
     * property `implode('-', $varint)` has relied on since before this class. A bag whose values
     * are not all non-empty scalars describes nothing: a half-filled chooser is an unanswered
     * question, not a different variant.
     */
    private static function wantedName(mixed $chosen): string
    {
        if (is_string($chosen)) {
            return self::normalise($chosen);
        }

        if (! is_array($chosen) || $chosen === []) {
            return '';
        }

        $parts = [];

        foreach ($chosen as $value) {
            if (! is_scalar($value)) {
                return '';
            }

            $part = trim((string) $value);

            if ($part === '') {
                return '';
            }

            $parts[] = $part;
        }

        return self::normalise(implode('-', $parts));
    }

    /**
     * THE ONE RULE BOTH SIDES OF THE COMPARISON ARE MEASURED BY.
     *
     * Spaces removed and case folded, which is what the shipped `REPLACE(variant, ' ', '')` plus a
     * case-insensitive collation amounts to — so a merchant's `Red - Large` and a shopper's
     * `Red-large` are one combination. `mb_strtolower`, not `strtolower`: `strtolower` is
     * byte-wise and leaves Arabic and accented terms unfolded, which would make the rule apply to
     * Latin terms only.
     */
    private static function normalise(string $value): string
    {
        return mb_strtolower(str_replace(' ', '', trim($value)));
    }
}
