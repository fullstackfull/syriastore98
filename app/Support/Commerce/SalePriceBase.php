<?php

namespace App\Support\Commerce;

/**
 * `J17` — A STORED `0` IN `products.sale_price` MEANS "NO SALE PRICE".
 * =================================================================================================
 *
 * THE OWNER'S DECISION, 2026-11-29, verbatim:
 *
 *   **J17 — Approve "Treat 0 as absent, guard both routes."**
 *   A stored `0` in `sale_price` means "no sale price". Close BOTH routes. Since the vendored
 *   module must not be edited, guard it host-side so no `packages/workdo/` file changes.
 *
 * This class is that decision, in one place, so that the three readers it corrects cannot drift
 * apart later. It is a PREDICATE, not a pricing engine: it answers "is there a sale price, and if
 * not what is the base" and nothing else. It applies no discount, consults no flash sale, no tier
 * and no coupon, and takes no position on stacking order — that is `J18` and it is undecided.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY `0` IS THE ORDINARY STATE AND NOT AN EDGE CASE
 * -------------------------------------------------------------------------------------------------
 * `products.sale_price` is `float NOT NULL DEFAULT 0`, so NULL is unreachable — the insert fails,
 * measured. The product writer stores `$request->sale_price ?? 0` and the form validates
 * `'sale_price' => 'nullable|numeric|min:0|lt:price'`, so **every product whose merchant left the
 * field blank carries `0`**, and `empty(0)` is TRUE.
 *
 * -------------------------------------------------------------------------------------------------
 * THE RULE IS THIS CODEBASE'S OWN, NOT A NEW JUDGEMENT
 * -------------------------------------------------------------------------------------------------
 * `Product::ProductPrice()`'s base arm already reads
 * `!empty($product->sale_price) ? $product->sale_price : $product->price`, and
 * `product_price.blade.php:4` reads the same. What `J17` settles is that the readers which LACKED
 * that guard get it; `baseFor()` is that guard, lifted verbatim.
 *
 * **`present()` IS `!empty()` FOR A FLOAT AND DELIBERATELY SO, WHICH MEANS A NEGATIVE SALE PRICE
 * IS STILL HONOURED** — `empty(-5.0)` is false. The four host validators enforce `min:0`, but
 * three MODULE writers of the same column do not (`ImportExport`'s `ProductsImportData`,
 * `AuctionProduct`'s and `DigitalProduct`'s controllers), so a negative is reachable by import.
 * `App\Support\Metrics\StoreInventoryValuation` deliberately uses `> 0` instead, because a metric
 * that values stock at a negative selling price is worse than one that falls through to the list
 * price. The two differ on exactly that input, and the difference is intentional: `J17` was asked
 * about `0`, so widening it to negatives here would be deciding something the owner was not asked.
 *
 * @see \App\Support\Commerce\WholesaleLinePrice  the host-side seam that applies this to the
 *                                                vendored price-list engine without editing it
 * @see \Tests\Feature\Commerce\J17ZeroSalePriceIsAbsentTest
 */
final class SalePriceBase
{
    /**
     * Is there a sale price at all?
     *
     * `(float) $value !== 0.0` rather than `!empty($value)` so that the string `'0.00'` a raw
     * query or a form echo can produce answers the same as the float `0.0` — `empty('0.00')` is
     * FALSE, which would read a blank sale price as present on exactly the paths that read the
     * column as a string.
     */
    public static function present(mixed $salePrice): bool
    {
        return (float) $salePrice !== 0.0;
    }

    /**
     * The price a discount should be taken off for a NON-VARIANT product: its sale price when it
     * has one, otherwise its list price.
     *
     * Variant products are not this method's business — every reader corrected by `J17` takes its
     * variant base from `product_variants.price` / `variation_price`, which `sale_price` never
     * reaches. Callers keep their own variant arms.
     */
    public static function baseFor(object $product): float
    {
        $salePrice = $product->sale_price ?? 0;

        return self::present($salePrice) ? (float) $salePrice : (float) ($product->price ?? 0);
    }
}
