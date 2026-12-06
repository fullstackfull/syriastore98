<?php

namespace App\Support\Storefront;

use Illuminate\Support\Facades\DB;

/**
 * THE STOREFRONT PRODUCT LISTING'S SHARED PREDICATES. `CUST-003` / `P03-A-03`.
 * =================================================================================================
 *
 * `HomeController::product_page()` renders the filter panel and
 * `HomeController::product_page_filter()` answers the AJAX that fills it. The two have to agree
 * about what a filter MEANS -- what the price slider's ends are, what "4 stars" selects, which
 * values a request may carry -- and before this class they agreed about almost none of it. Three
 * of the clauses here exist because the panel and the handler had drifted apart, and a shopper saw
 * the difference:
 *
 *   - the slider's maximum came from a query the handler's band did not match (variant products),
 *   - the rating control existed in a view nothing includes, so nothing applied it,
 *   - the restore script looked for element ids the markup does not render.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY PREDICATE HERE NARROWS, AND NOT ONE OF THEM IS A TENANT CHECK
 * -------------------------------------------------------------------------------------------------
 *
 * The store predicate belongs to the caller and is always `getStore($slug)->id`. Nothing in this
 * class derives a store from request input -- `CLAUDE.md` §1 records four separate defects from
 * exactly that -- and `applyPriceBand()` wraps its two limbs in a closure for the reason `GAP-341`
 * measured in the sibling rating filter: `AND` binds tighter than `OR`, so an ungrouped `orWhere`
 * in a handler whose only isolation is an explicit `store_id` answers with every store's
 * catalogue. `Product` is absent from `config/tenancy.php`'s `scoped_models`, so there is no
 * global scope underneath to catch it.
 *
 * -------------------------------------------------------------------------------------------------
 * THE RATING CLAUSE IS BOUND, AND THE UNBOUND VERSION OF IT WAS A LIVE INJECTION
 * -------------------------------------------------------------------------------------------------
 *
 * `Api\ApiController`'s product filter carried `whereRaw('ROUND(average_rating) =' . $request->rating)`
 * -- string concatenation of request bytes into SQL. Its own docblock records the payload:
 * `... where store_id = ? and ROUND(average_rating) = 4 OR 1=1`, which is every store's catalogue.
 * It is bound there now. {@see self::applyRating()} is the web door's equivalent and is bound AND
 * range-checked, so the value reaching the engine is an integer 1-5 or the clause is not emitted.
 */
final class StorefrontProductQuery
{
    /** Ratings a shopper may ask for. Outside this set the clause is not emitted at all. */
    public const RATINGS = [1, 2, 3, 4, 5];

    /**
     * A comma-joined or array request value, reduced to positive integers.
     *
     * The three listing doors each wrote their own `explode(',', ...)` and then compared the
     * resulting STRINGS, which is why `in_array($category->id, $category_ids)` with a loose
     * comparison was the only thing that made the panel's checkboxes work at all. One parser, one
     * type.
     *
     * `'undefined'` is handled because the panel's own script has sent that literal for years when
     * a control is absent: `$request->get('x') !== 'undefined'` appears verbatim in
     * `product_page_filter()`. It parses to nothing here, which is the same answer.
     *
     * @param  mixed  $raw
     * @return list<int>
     */
    public static function ids($raw): array
    {
        if ($raw === null || is_bool($raw) || $raw === '' || $raw === 'undefined') {
            return [];
        }

        $parts = [];

        foreach (is_array($raw) ? $raw : explode(',', (string) $raw) as $part) {
            if (is_array($part) || is_object($part)) {
                continue;
            }

            $part = trim((string) $part);

            if ($part === '' || ! ctype_digit($part)) {
                continue;
            }

            $id = (int) $part;

            if ($id > 0) {
                $parts[$id] = $id;
            }
        }

        return array_values($parts);
    }

    /**
     * The rating a request asked for, or null.
     *
     * @param  mixed  $raw
     */
    public static function rating($raw): ?int
    {
        if (! is_scalar($raw) || is_bool($raw)) {
            return null;
        }

        $value = trim((string) $raw);

        if ($value === '' || ! ctype_digit($value)) {
            return null;
        }

        return in_array((int) $value, self::RATINGS, true) ? (int) $value : null;
    }

    /**
     * A price a request asked for, clamped into the catalogue's own band.
     *
     * CLAMPED RATHER THAN REFUSED, because the slider is the only producer and a value outside the
     * catalogue's range can only come from an edited URL or a catalogue that changed under a
     * bookmarked link. Clamping shows the shopper the nearest real listing; refusing would show
     * them an empty page they cannot explain.
     *
     * @param  mixed  $raw
     */
    public static function boundedPrice($raw, float $min, float $max, float $fallback): float
    {
        if (! is_scalar($raw) || is_bool($raw) || ! is_numeric((string) $raw)) {
            return $fallback;
        }

        $value = (float) $raw;

        if ($value < $min) {
            return $min;
        }

        return $value > $max ? $max : $value;
    }

    /**
     * The lowest and highest price a shopper can actually pay in this store.
     *
     * BOTH ENDS COME FROM THE PUBLISHED CATALOGUE, AND VARIANT ROWS COUNT. The query this replaces
     * was `Product::where('variant_product', 0)->orderBy('price','DESC')->first()` with no
     * `status` predicate: it disclosed an unpublished product's price as the public ceiling, and
     * it answered 0 for a store whose products all have variants. See `product_page()`.
     *
     * A `sale_price` is deliberately NOT considered: the band is applied against `products.price`
     * and `product_variants.price`, so reading the bounds off a different column would produce a
     * slider whose ends select nothing.
     *
     * @return array{0: float, 1: float}
     */
    public static function priceBounds(int $storeId): array
    {
        if ($storeId <= 0) {
            return [0.0, 0.0];
        }

        /* `DB::table()`: a two-aggregate read, and hydrating a model to reach `->price` is what the
           old code did. A read, so the `Cachable` write hazard does not arise. */
        $plain = DB::table('products')
            ->where('store_id', $storeId)
            ->where('status', 1)
            ->whereNull('product_type')
            ->where('variant_product', 0)
            ->selectRaw('MIN(price) as low, MAX(price) as high')
            ->first();

        $variant = DB::table('product_variants')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('products.store_id', $storeId)
            ->where('products.status', 1)
            ->whereNull('products.product_type')
            ->selectRaw('MIN(product_variants.price) as low, MAX(product_variants.price) as high')
            ->first();

        $highs = array_filter([
            $plain->high ?? null,
            $variant->high ?? null,
        ], static fn ($v): bool => $v !== null);

        /*
         * THE FLOOR IS 0 AND THAT IS A STATEMENT ABOUT THE CONTROL, NOT ABOUT THE CATALOGUE. The
         * panel renders a single-ended `<input type="range">`: the shopper moves the MAXIMUM and
         * has never been able to raise the minimum. Returning the catalogue's own lowest price as
         * the floor would print a range whose left end the control cannot reach, and would exclude
         * nothing it does not already exclude. A two-ended band is a separate change; when it
         * arrives, this is the method that answers for it.
         */
        return [0.0, $highs === [] ? 0.0 : (float) max($highs)];
    }

    /**
     * "The price is inside this band" -- for a plain product OR any of its variants.
     *
     * THE GROUP IS NOT OPTIONAL: see the class docblock, and `GAP-341` for the measured precedent
     * in a sibling handler. The `orWhereExists` limb is why a variant product no longer disappears
     * the moment the slider moves -- `products.price` is 0 for most variant products, so the old
     * `whereBetween('price', ...)` excluded every one of them from any band that did not contain 0.
     *
     * @template T of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     *
     * @param  T  $query
     * @return T
     */
    public static function applyPriceBand($query, float $min, float $max)
    {
        if ($max <= 0 || $max < $min) {
            return $query;
        }

        return $query->where(function ($group) use ($min, $max) {
            $group
                ->where(function ($plain) use ($min, $max) {
                    $plain->where('products.variant_product', 0)
                        ->whereBetween('products.price', [$min, $max]);
                })
                ->orWhere(function ($variant) use ($min, $max) {
                    $variant->where('products.variant_product', 1)
                        ->whereExists(function ($exists) use ($min, $max) {
                            $exists->from('product_variants')
                                ->whereColumn('product_variants.product_id', 'products.id')
                                ->whereBetween('product_variants.price', [$min, $max])
                                ->selectRaw('1');
                        });
                });
        });
    }

    /**
     * "Rated this many whole stars", bound.
     *
     * The rounding matches `Api\ApiController`'s filter so the web and the Flutter app answer the
     * same question for the same selection. `null` emits no clause at all.
     *
     * @template T of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     *
     * @param  T  $query
     * @return T
     */
    public static function applyRating($query, ?int $rating)
    {
        if ($rating === null) {
            return $query;
        }

        return $query->whereRaw('ROUND(products.average_rating) = ?', [$rating]);
    }
}
