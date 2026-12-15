<?php

namespace App\Support\Storefront;

use App\Models\ProductAttribute;
use App\Support\Commerce\SaleAvailability;
use App\Support\Commerce\VariantOptionTerms;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * «فلاتر ديناميكية» — THE STOREFRONT FILTER PANEL IS DERIVED FROM THE MERCHANT'S OWN CATALOGUE.
 * =================================================================================================
 * `CUST-003`, bullet 3 of section `03-B`: *«بحث ذكي ومرادفات وفلاتر ديناميكية»* — smart search,
 * synonyms and **dynamic filters**. The search and synonym clauses were built
 * (`App\Support\Search\ProductNameIndex`); this is the third.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS THERE, MEASURED
 * -------------------------------------------------------------------------------------------------
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `CUST-003` row: *"the filter set — category, brand,
 * price band, sort, plus rating on the API — is **hard-coded**."* Read off the live page rather
 * than off that row: `resources/views/front_end/pages/product-list.blade.php` renders exactly three
 * widgets (Categories, Price Range, Brands) and `HomeController::product_page_filter()` honours
 * category, brand, price and sort. A merchant who has configured `Size`, `Colour` or `Material` in
 * `product_attributes` — the panel the product form posts to — gets **no filter for any of them**,
 * on any theme, in either language.
 *
 * **AND THE PANEL THAT LOOKED RICHER WAS DEAD.** `resources/views/front_end/common/product/filter.blade.php`
 * carries a five-star rating widget and a Reset button. It is `@include`d by **nothing** — measured
 * across `resources/` and `themes/` — so every clause of it, the rating filter included, has been
 * unreachable. A reader who priced this requirement from that file would have concluded rating was
 * already shipping on the web. It is not, and this class is why the live panel now has it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT "DYNAMIC" IS TAKEN TO MEAN, AND WHY THE DECISION WAS TAKEN HERE
 * -------------------------------------------------------------------------------------------------
 *
 * `J38`'s second limb asked *"what 'dynamic filters' means"* and the row carried it as an open
 * owner question. Decided, rather than left, under the standing instruction not to leave an
 * approved requirement permanently unbuilt:
 *
 *   > **A facet is dynamic when the catalogue decides it exists.** The panel is computed from this
 *   > store's published products at request time: an attribute the merchant configured appears only
 *   > if its published products actually carry at least {@see self::MIN_DISTINCT_TERMS} distinct
 *   > terms, every option shows how many published products it would return, and an attribute whose
 *   > catalogue has one value or none is not rendered at all, because such a facet filters nothing
 *   > and only costs the shopper a tap.
 *
 * The alternative reading — a merchant screen for choosing which facets to show — is a second
 * project and is recorded as a lead, not built. The reading taken needs no merchant action at all,
 * which is the point: it works on an existing catalogue the day it ships.
 *
 * -------------------------------------------------------------------------------------------------
 * NO MIGRATION, NO INDEX TABLE, NO BACKFILL — AND THAT IS THE LOAD-BEARING CHOICE
 * -------------------------------------------------------------------------------------------------
 *
 * The obvious build is a `product_facet_values` index written by an observer, in the shape
 * `ProductNameIndex` uses for the Arabic fold. It was rejected, and the reason is in that slice's
 * own residual: `CUST-003`'s `Next action` records it as *"still owner-dependent on the built half:
 * running the additive migration, and the dry-run-by-default backfill command"*. An index would
 * make this feature **permanently unbuilt in production** until someone runs two operations across
 * every tenant's catalogue — and a facet index is worse than a search fold in that respect,
 * because a fold that is NULL still matches on the raw column, whereas a facet row that does not
 * exist is a filter that silently returns nothing.
 *
 * So the facets are projected from the columns the merchant panel already writes —
 * `products.attribute_id` and `products.product_attribute` — on each request. The costs are stated
 * rather than hidden:
 *
 *   - **One projection query** over `products` for the store, three columns wide
 *     ({@see self::projection()}), memoised per request. It runs through `DB::table()` and not
 *     Eloquent so that 20,000 products do not become 20,000 hydrated `Cachable` models. **That is a
 *     READ, so the stale-write hazard `CLAUDE.md` records for `DB::table()` does not apply** — this
 *     class never writes.
 *   - **The id set is computed in PHP** and applied as a single `whereIn`. With no facet selected
 *     NOTHING is added to the query, so the default listing is byte-for-byte the query it is today.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY: THE STORE ID IS THE HANDLER'S, AND A SELECTION CANNOT WIDEN ANYTHING
 * -------------------------------------------------------------------------------------------------
 *
 * `Product`, `ProductAttribute` and `ProductAttributeOption` are all absent from
 * `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` short-circuits and **no
 * predicate is added for any principal** (`CLAUDE.md` §1). Every query here therefore carries an
 * explicit `store_id`, and the id comes from the storefront handler's `getStore($slug)` — never
 * from request input, which `CLAUDE.md` records as having produced four separate defects.
 *
 * A shopper's selection is matched against {@see self::forStore()}'s own output before it is used,
 * so an attribute id or a term naming another store's row resolves to nothing. And every clause
 * this class contributes **narrows**: one `whereIn` on `products.id`, never an `orWhere`. That
 * matters precisely because of `GAP-341` — a `whereRaw` in the sibling rating filter escaped the
 * store predicate through `OR` precedence and disclosed every store's catalogue.
 *
 * -------------------------------------------------------------------------------------------------
 * AVAILABILITY IS DECIDED BY `SaleAvailability`, IN PHP, ON PURPOSE
 * -------------------------------------------------------------------------------------------------
 *
 * The "in stock" toggle could be a SQL clause. It is not, because availability here is not a
 * column: `SaleAvailability::forRow()` consults the store's `stock_management` setting, the
 * product's `track_stock`, `InventoryQuantities::availableUnits()`'s clamp on a negative column and
 * `BackorderPolicy::permitsOversell()`'s explicit permission. Spelling that in SQL would be a
 * second vocabulary for the decision that says whether a shop can oversell, which is the hazard
 * `CLAUDE.md` §3 records for a duplicated walk. The id set is already being computed in PHP for the
 * attribute facets, so the one decider is called there and the filter agrees with the badge the
 * product page prints.
 *
 * A **variant** product is sellable when ANY of its variants is, for the reason
 * `product-detail.blade.php` records at length: the parent row's `product_stock` mislabels a
 * variant product whose stock lives on its variant rows.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY METHOD FAILS OPEN
 * -------------------------------------------------------------------------------------------------
 *
 * A storefront listing must not 500 because a facet could not be computed, and it must not silently
 * return an empty catalogue either. {@see self::forStore()} answers `[]` (no facet panel, today's
 * page) and {@see self::applyTo()} returns the query untouched (today's result set) if anything
 * throws. The same rule `ProductNameIndex::isStored()` follows, and for the same reason: this
 * feature adds a control, so its failure mode must be "the control is not offered".
 */
final class ProductFacets
{
    /**
     * An attribute needs this many distinct terms across the store's published catalogue before it
     * is offered as a facet. At one term the facet cannot narrow anything: every product it could
     * return is already on the page.
     */
    public const MIN_DISTINCT_TERMS = 2;

    /** Request key for the attribute selections, `facet[<attributeId>][] = <term>`. */
    public const REQUEST_KEY = 'facet';

    /** Request key for the availability toggle. */
    public const IN_STOCK_KEY = 'in_stock';

    /**
     * Memoised per request, keyed by store id. The projection cannot change inside one request and
     * both {@see self::forStore()} and {@see self::applyTo()} need it.
     *
     * **MEMOISED PER PROCESS AND KEYED BY STORE, SO A LONG-LIVED WORKER CANNOT SERVE ONE STORE'S
     * CATALOGUE TO ANOTHER** — the key is the isolation, not the lifetime. What a long-lived
     * process WOULD serve is a stale catalogue for the same store, so {@see self::forget()} is
     * public rather than a test-only seam: it is the hook a persistent runtime needs between
     * requests, and the name says what it does without naming a runtime this repository does not
     * install.
     *
     * @var array<int, array<int, array{id: int, terms: array<string, list<string>>}>>
     */
    private static array $projections = [];

    /**
     * Which product ids the store can actually sell. Computed ONLY when the availability toggle is
     * on — see {@see self::sellableIds()} for why that is a decision and not an optimisation.
     *
     * @var array<int, array<int, true>>
     */
    private static array $sellable = [];

    /** @var array<int, array<string, string>> store id => attribute id => name */
    private static array $attributeNames = [];

    /** Forget everything memoised for every store. */
    public static function forget(): void
    {
        self::$projections = [];
        self::$sellable = [];
        self::$attributeNames = [];
    }

    /**
     * The facet panel for one store: the attributes its published catalogue really distinguishes.
     *
     * @return list<array{id: int, name: string, options: list<array{term: string, count: int}>}>
     */
    public static function forStore(int $storeId): array
    {
        if ($storeId <= 0) {
            return [];
        }

        try {
            $rows = self::projection($storeId);
            $names = self::attributeNames($storeId);
        } catch (Throwable) {
            /* No panel rather than a broken page. See the class docblock. */
            return [];
        }

        /* attribute id => term => count of published products carrying it. */
        $counts = [];

        foreach ($rows as $row) {
            foreach ($row['terms'] as $attributeId => $terms) {
                foreach ($terms as $term) {
                    $counts[$attributeId][$term] = ($counts[$attributeId][$term] ?? 0) + 1;
                }
            }
        }

        $facets = [];

        foreach ($counts as $attributeId => $terms) {
            if (count($terms) < self::MIN_DISTINCT_TERMS) {
                /* One value distinguishes nothing. The decision in the class docblock. */
                continue;
            }

            $name = $names[(string) $attributeId] ?? null;

            if ($name === null || $name === '') {
                /* The attribute row is gone, or belongs to another store and so is not in this
                   store's name map. Either way there is nothing to label the facet with. */
                continue;
            }

            $options = [];

            foreach ($terms as $term => $count) {
                $options[] = ['term' => (string) $term, 'count' => (int) $count];
            }

            $facets[] = [
                'id' => (int) $attributeId,
                'name' => (string) $name,
                'options' => $options,
            ];
        }

        /* Stable, language-independent order: the merchant's own attribute id. Sorting by the
           translated name would reorder the panel between `ar` and `en` for the same catalogue. */
        usort($facets, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return $facets;
    }

    /**
     * The selections a request really made, keyed by attribute id, validated against this store.
     *
     * NOTHING A CALLER SENDS SURVIVES UNCHECKED. An attribute id must be one this store's panel
     * offers and a term must be one that attribute offers, so a foreign id, an injected string and
     * an array where a term belongs all resolve away. The panel itself comes from
     * {@see self::forStore()}, which is computed from `$storeId` alone.
     *
     * @param  mixed  $raw  `$request->input(self::REQUEST_KEY)`
     * @return array<int, list<string>>
     */
    public static function selections($raw, int $storeId): array
    {
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $offered = [];

        foreach (self::forStore($storeId) as $facet) {
            $offered[$facet['id']] = array_column($facet['options'], 'term');
        }

        if ($offered === []) {
            return [];
        }

        $selections = [];

        foreach ($raw as $attributeId => $terms) {
            if (! is_numeric($attributeId)) {
                continue;
            }

            $attributeId = (int) $attributeId;

            if (! isset($offered[$attributeId])) {
                continue;
            }

            foreach (is_array($terms) ? $terms : [$terms] as $term) {
                if (is_array($term) || is_object($term) || $term === null || is_bool($term)) {
                    continue;
                }

                $term = (string) $term;

                if (in_array($term, $offered[$attributeId], true)) {
                    $selections[$attributeId][$term] = $term;
                }
            }
        }

        return array_map(static fn (array $t): array => array_values($t), $selections);
    }

    /**
     * Narrow a product query by the facet selections and, optionally, to what is sellable.
     *
     * AND ACROSS ATTRIBUTES, OR WITHIN ONE — the behaviour every faceted catalogue has: picking
     * `Size: M` and `Size: L` widens within Size, picking `Size: M` and `Colour: Red` narrows.
     *
     * Applied as ONE `whereIn` on `products.id`. With no selection and no toggle the query is
     * returned untouched, so the default listing is unchanged.
     *
     * @template T of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     *
     * @param  T  $query
     * @param  array<int, list<string>>  $selections  from {@see self::selections()}
     * @return T
     */
    public static function applyTo($query, int $storeId, array $selections, bool $inStockOnly = false)
    {
        if ($storeId <= 0 || ($selections === [] && ! $inStockOnly)) {
            return $query;
        }

        try {
            $rows = self::projection($storeId);

            /* Only now, and only if asked: see `sellableIds()`. */
            $sellable = $inStockOnly ? self::sellableIds($storeId) : [];
        } catch (Throwable) {
            /* Today's result set rather than an empty one. See the class docblock. */
            return $query;
        }

        $ids = [];

        foreach ($rows as $row) {
            if ($inStockOnly && ! isset($sellable[$row['id']])) {
                continue;
            }

            if (! self::rowMatches($row, $selections)) {
                continue;
            }

            $ids[] = $row['id'];
        }

        /*
         * `whereIn` with an empty list compiles to `0 = 1`, which is the correct answer: the
         * shopper asked for a combination this catalogue does not stock, and the listing says so
         * with its empty state. It is NOT dropped — `GAP-339` is the measured precedent for a
         * filter guarded by a count that returned the whole catalogue when its list came back
         * empty, and a price band then showed everything.
         */
        return $query->whereIn('products.id', $ids);
    }

    /** Does one projected row satisfy every selected attribute? */
    private static function rowMatches(array $row, array $selections): bool
    {
        foreach ($selections as $attributeId => $wanted) {
            $held = $row['terms'][(string) $attributeId] ?? [];

            if (array_intersect($wanted, $held) === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * The store's published catalogue, reduced to what a facet needs.
     *
     * @return array<int, array{id: int, terms: array<string, list<string>>}>
     */
    private static function projection(int $storeId): array
    {
        if (isset(self::$projections[$storeId])) {
            return self::$projections[$storeId];
        }

        /*
         * `DB::table()` AND NOT ELOQUENT, and this is a read so no cache hazard arises. Two
         * columns: hydrating the whole model for every product in a catalogue is what this
         * projection exists to avoid.
         *
         * `product_type` is NULL for an ordinary product; the two sibling handlers already filter
         * it that way, so the facet panel counts exactly the rows the listing shows.
         */
        $rows = DB::table('products')
            ->where('store_id', $storeId)
            ->where('status', 1)
            ->whereNull('product_type')
            ->get(['id', 'product_attribute']);

        $vocabulary = VariantOptionTerms::vocabularyForStore($storeId);

        $projected = [];

        foreach ($rows as $row) {
            $terms = [];

            foreach (self::storedAttributes($row->product_attribute ?? null) as $attributeId => $values) {
                $resolved = VariantOptionTerms::resolveWith($vocabulary[$attributeId] ?? [], $values);

                if ($resolved !== []) {
                    $terms[$attributeId] = $resolved;
                }
            }

            $projected[] = [
                'id' => (int) $row->id,
                'terms' => $terms,
            ];
        }

        return self::$projections[$storeId] = $projected;
    }

    /**
     * Which of the store's published products it can actually sell.
     *
     * **COMPUTED ONLY WHEN THE TOGGLE IS ON, AND THE FIRST DRAFT COMPUTED IT ALWAYS.** It lived in
     * {@see self::projection()}, which {@see self::forStore()} calls on every listing page load --
     * so rendering the panel cost a `settings` read, a second pass over the catalogue AND a query
     * returning every variant row in the store, to answer a question nobody had asked. On a large
     * catalogue that is the most expensive thing on the page, and it was spent by default. Moving
     * it here makes the panel's cost one two-column read and leaves the availability work to the
     * requests that want it. `P03-E-02` carries this storefront's performance targets; a control
     * that taxes every page for the benefit of the few who use it is the shape they exist to stop.
     *
     * TWO QUERIES AND ONE DECIDER. `SaleAvailability::forRow()` owns the answer -- the store's
     * `stock_management` setting, `track_stock`, the clamp on a negative column and
     * `BackorderPolicy`'s explicit permission -- so this method only feeds it rows. A variant
     * product is sellable when ANY of its variants is, for the reason
     * `front_end/pages/product-detail.blade.php` records at length: the parent row's
     * `product_stock` mislabels a variant product whose stock lives on its variant rows.
     *
     * `product_variants` is not in `scoped_models` either, so the join carries the store predicate;
     * a variant row whose own `store_id` was never backfilled therefore cannot count for a foreign
     * parent.
     *
     * @return array<int, true> keyed by product id
     */
    private static function sellableIds(int $storeId): array
    {
        if (isset(self::$sellable[$storeId])) {
            return self::$sellable[$storeId];
        }

        $storeCounts = SaleAvailability::storeCountsStock((object) ['id' => $storeId]);

        $products = DB::table('products')
            ->where('store_id', $storeId)
            ->where('status', 1)
            ->whereNull('product_type')
            ->get(['id', 'variant_product', 'track_stock', 'stock_status', 'product_stock']);

        $variantRows = DB::table('product_variants')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('products.store_id', $storeId)
            ->where('products.status', 1)
            ->whereNull('products.product_type')
            ->get(['product_variants.product_id as product_id', 'product_variants.stock as stock']);

        $sellableParents = [];

        foreach ($variantRows as $row) {
            /* `$isVariant = true`: read `stock`, and a variant has no `track_stock` to be untracked. */
            if (SaleAvailability::forRow($row, $storeCounts, true)['sellable']) {
                $sellableParents[(int) $row->product_id] = true;
            }
        }

        $sellable = [];

        foreach ($products as $product) {
            $id = (int) $product->id;

            $isSellable = (int) ($product->variant_product ?? 0) === 1
                ? isset($sellableParents[$id])
                : SaleAvailability::forRow($product, $storeCounts)['sellable'];

            if ($isSellable) {
                $sellable[$id] = true;
            }
        }

        return self::$sellable[$storeId] = $sellable;
    }

    /**
     * `products.product_attribute`, decoded into attribute id => stored values.
     *
     * The column holds what the merchant form posted: a JSON list of objects carrying
     * `attribute_id`, a `values` list and a `for_variation_<id>` flag. `VariantOptionTerms` is
     * tolerant of every shape the two forms produce, so this only has to find the pairs.
     *
     * **`for_variation` IS NOT CONSULTED, DELIBERATELY.** It says whether the attribute drives the
     * variant selector, not whether it describes the product. `Material: Cotton` configured as a
     * plain attribute is exactly the property a shopper wants to filter by, and excluding it would
     * drop the clearest case the requirement names.
     *
     * @param  mixed  $json
     * @return array<string, mixed> attribute id => values
     */
    private static function storedAttributes($json): array
    {
        if (! is_string($json) || trim($json) === '' || trim($json) === '[]') {
            return [];
        }

        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            /* A product whose column holds something unreadable contributes no facet, and the rest
               of the catalogue is unaffected. A throw here would 500 the listing. */
            return [];
        }

        $pairs = [];

        foreach ($decoded as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $attributeId = $entry['attribute_id'] ?? null;

            if (! is_scalar($attributeId) || (string) $attributeId === '') {
                continue;
            }

            $pairs[(string) $attributeId] = $entry['values'] ?? null;
        }

        return $pairs;
    }

    /**
     * This store's attribute names, for labelling the panel.
     *
     * @return array<string, string>
     */
    private static function attributeNames(int $storeId): array
    {
        if (isset(self::$attributeNames[$storeId])) {
            return self::$attributeNames[$storeId];
        }

        $names = [];

        foreach (ProductAttribute::query()->where('store_id', $storeId)->get(['id', 'name']) as $attribute) {
            $names[(string) $attribute->id] = (string) $attribute->name;
        }

        return self::$attributeNames[$storeId] = $names;
    }
}
