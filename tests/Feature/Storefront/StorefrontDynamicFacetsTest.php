<?php

namespace Tests\Feature\Storefront;

use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeOption;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Support\Storefront\ProductFacets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `CUST-003` «فلاتر ديناميكية» — THE LISTING'S FILTERS COME FROM THE MERCHANT'S OWN CATALOGUE.
 * =================================================================================================
 *
 * Five separate things are asserted here and each one was broken before this slice. They are in one
 * file because they are one shopper journey — open the listing, narrow it, share the URL — and a
 * journey that fails at any step fails for the shopper.
 *
 *   1. **Catalogue-derived facets.** A merchant's `product_attributes` were never filter options on
 *      any theme. `ProductFacets::forStore()` derives them, and an attribute the catalogue does not
 *      distinguish by is not offered ({@see ProductFacets::MIN_DISTINCT_TERMS}).
 *   2. **The rating control applied nothing.** It lived in
 *      `resources/views/front_end/common/product/filter.blade.php`, which is `@include`d by nothing,
 *      so it has never been on a page — and `product_page_filter()` had no `rating` clause at all.
 *   3. **The price band hid every variant product.** `whereBetween('price', …)` on `products.price`,
 *      which is 0 for a variant product whose prices live on `product_variants`.
 *   4. **The price ceiling disclosed an unpublished product's price** and answered 0 for a
 *      variant-only catalogue.
 *   5. **A shared or reloaded filter URL lost every control**, because the restore script addressed
 *      `#tag_<id>`/`#brand_<id>` and the markup renders `#category-<id>`/`#diet_<id>`.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE ASSERTIONS READ `$response->original->getData()` AND THE DOM, NEVER THE PAGE BODY ALONE
 * -------------------------------------------------------------------------------------------------
 *
 * The storefront listing page renders several independent product readers — the header's search
 * composer dataset among them, which `GAP-351` had to fix separately — so a body-wide
 * `assertDontSee` measures all of them at once and cannot say which one a change is about. That is
 * the rule `CLAUDE.md` §3 records for a stylesheet census and the one that cost a red run on
 * `SearchDoesNotOfferUnpublishedProductsTest`. The filter door returns JSON carrying a rendered
 * fragment, so its assertions read the fragment; the panel's assertions read the view's own data
 * and the sidebar's markup.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY FIXTURE CARRIES AN EXPLICIT `store_id`, AND A SECOND STORE IS ALWAYS PRESENT
 * -------------------------------------------------------------------------------------------------
 *
 * `Product`, `ProductAttribute` and `ProductAttributeOption` are all absent from
 * `config/tenancy.php`'s `scoped_models`, so no global scope filters any of them for any principal
 * (`CLAUDE.md` §1) — which is also why an "it is absent" assertion here cannot be satisfied by a
 * scope that happens to be resolved. The second store's attribute shares the FIRST store's term
 * spellings on purpose: attribute terms are generic by nature (`Red`, `M`, `Cotton`), so two stores
 * sharing one is the normal case, and `VariantOptionTerms`' own docblock records a live defect where
 * the older store's option id won.
 *
 * `ProductFacets` memoises its projection per request, and these tests seed and then read inside one
 * process, so `setUp()` calls `ProductFacets::forget()`. Without it the second test in a method
 * would read the first's catalogue.
 */
final class StorefrontDynamicFacetsTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        ProductFacets::forget();
        config(['app.debug' => false]);
    }

    /* ------------------------------------------------------------------ fixtures */

    /** A store whose theme is named rather than left to `config('theme.active')`. */
    private function makeStorefront(string $theme = 'stylique'): array
    {
        [$merchant, $store] = $this->makeTenant();

        $store->theme_id = $theme;
        $store->save();

        return [$merchant, $store->fresh()];
    }

    /**
     * One attribute with its option vocabulary.
     *
     * @param  list<string>  $terms
     */
    private function makeAttribute(Store $store, string $name, array $terms): ProductAttribute
    {
        /* `terms` is in the model's `$fillable` and NOT in the table — the vocabulary lives in
           `product_attribute_options`. Writing it fails on SQLite with *no column named terms*,
           which is the "migrations are not the schema" rule in CLAUDE.md §1 arriving in a
           fixture. */
        $attribute = ProductAttribute::forceCreate([
            'name' => $name,
            'slug' => strtolower($name) . '-' . $this->uniqueFixtureRef(),
            'store_id' => $store->id,
        ]);

        foreach (array_values($terms) as $order => $term) {
            ProductAttributeOption::forceCreate([
                'attribute_id' => $attribute->id,
                'terms' => $term,
                'order' => $order,
                'store_id' => $store->id,
            ]);
        }

        return $attribute;
    }

    /**
     * A published product carrying the given attribute terms.
     *
     * The `product_attribute` column is written in the shape the merchant forms post — a JSON list
     * of `{attribute_id, values, for_variation_<id>}` — because that is what the storefront's own
     * variant partial decodes, and a fixture in a different shape would prove nothing about the
     * live column.
     *
     * @param  array<int, list<string>>  $attributeTerms  attribute id => terms
     */
    private function makeProduct(Store $store, int $merchantId, string $name, array $attributeTerms, array $overrides = []): Product
    {
        $encoded = [];

        foreach ($attributeTerms as $attributeId => $terms) {
            $encoded[] = [
                'attribute_id' => (string) $attributeId,
                'values' => array_values($terms),
                'for_variation_' . $attributeId => 1,
            ];
        }

        return Product::forceCreate(array_merge([
            'name' => $name,
            'slug' => str_replace(' ', '-', strtolower($name)) . '-' . $this->uniqueFixtureRef(),
            'price' => 100.00,
            'sale_price' => 100.00,
            'product_stock' => 10,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'average_rating' => 4,
            'attribute_id' => implode(',', array_keys($attributeTerms)),
            'product_attribute' => $encoded === [] ? '[]' : json_encode($encoded),
            'store_id' => $store->id,
            'created_by' => $merchantId,
        ], $overrides));
    }

    /** Turn on the store setting `SaleAvailability::storeCountsStock()` reads. */
    private function countStock(Store $store): void
    {
        \App\Models\Setting::forceCreate([
            'name' => 'stock_management',
            'value' => 'on',
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    /** The names the AJAX filter door answered with. */
    private function filteredNames(Store $store, array $query): array
    {
        $response = $this->get('/' . $store->slug . '/product-filter?' . http_build_query($query));

        $this->assertSame(200, $response->status(),
            'premise: the filter door answered. A 302 here is an unresolved store, not a filter.');

        $payload = $response->json();

        $this->assertTrue((bool) ($payload['status'] ?? false),
            'premise: the handler resolved the store and rendered a fragment. `status: false` is '
            . 'its "no such store" branch, under which every absence assertion below is vacuous.');

        /* The fragment, not the page: see the class docblock. */
        $html = (string) ($payload['html'] ?? '');

        /*
         * EVERY PRODUCT IN THE TABLE, NOT JUST THIS STORE'S -- AND THE FIRST DRAFT SCANNED ONLY
         * THIS STORE'S, WHICH MADE THE TENANCY ASSERTIONS STRUCTURALLY UNABLE TO FAIL.
         *
         * Found by the mutation harness, not by reading: reverting the price band's
         * parenthesised group -- `GAP-341`'s exact defect, which answers with every store's
         * catalogue -- left `test_another_stores_product_is_not_reachable_through_the_price_band`
         * GREEN, because a helper that never looks for the other store's name cannot report it.
         * That is the "passes for the wrong reason" failure this project's revert rule exists to
         * catch, and it was in the assertion's own instrument.
         *
         * `withoutGlobalScopes()` because an "it is absent" assertion read through a scope passes
         * whether or not the fix works (`CLAUDE.md` §1) -- and `Product` has no effective scope
         * anyway, so this states the intent rather than changing the answer.
         */
        $found = [];

        foreach (Product::withoutGlobalScopes()->get(['name']) as $product) {
            if (str_contains($html, (string) $product->name)) {
                $found[] = (string) $product->name;
            }
        }

        sort($found);

        return $found;
    }

    /** The panel the listing page rendered, as the view's own data. */
    private function panel(Store $store, array $query = []): array
    {
        $url = '/' . $store->slug . '/product-list' . ($query === [] ? '' : '?' . http_build_query($query));

        $response = $this->get($url);

        $this->assertSame(200, $response->status(),
            'premise: the listing page rendered, so the handler ran.');

        return $response->original->getData();
    }

    /*
    |--------------------------------------------------------------------------
    | 1 — the facets are the merchant's own, and the catalogue decides they exist
    |--------------------------------------------------------------------------
    */

    public function test_an_attribute_the_published_catalogue_distinguishes_by_is_offered_as_a_facet(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $size = $this->makeAttribute($store, 'Size', ['S', 'M']);

        $this->makeProduct($store, $merchant->id, 'facet small', [$size->id => ['S']]);
        $this->makeProduct($store, $merchant->id, 'facet medium', [$size->id => ['M']]);

        $facets = ProductFacets::forStore($store->id);

        $this->assertCount(1, $facets,
            'the merchant configured one attribute its published catalogue distinguishes by, so '
            . 'exactly one facet is offered.');

        $this->assertSame('Size', $facets[0]['name']);
        $this->assertSame($size->id, $facets[0]['id']);

        $byTerm = collect($facets[0]['options'])->pluck('count', 'term')->all();

        $this->assertSame(['S' => 1, 'M' => 1], $byTerm,
            'each option carries the number of published products it would return.');
    }

    public function test_an_attribute_the_catalogue_does_not_distinguish_by_is_not_offered(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $material = $this->makeAttribute($store, 'Material', ['Cotton', 'Linen']);

        /* Both products carry the SAME term, so the facet could narrow nothing. */
        $this->makeProduct($store, $merchant->id, 'single one', [$material->id => ['Cotton']]);
        $this->makeProduct($store, $merchant->id, 'single two', [$material->id => ['Cotton']]);

        $this->assertSame([], ProductFacets::forStore($store->id),
            'a facet with one distinct term returns every product already on the page, so '
            . 'offering it costs the shopper a tap and gains nothing. '
            . 'ProductFacets::MIN_DISTINCT_TERMS is the rule.');
    }

    public function test_an_unpublished_product_contributes_neither_a_term_nor_a_count(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $colour = $this->makeAttribute($store, 'Colour', ['Red', 'Blue', 'Green']);

        $this->makeProduct($store, $merchant->id, 'pub red', [$colour->id => ['Red']]);
        $this->makeProduct($store, $merchant->id, 'pub blue', [$colour->id => ['Blue']]);
        $this->makeProduct($store, $merchant->id, 'draft green', [$colour->id => ['Green']], ['status' => 0]);
        $this->makeProduct($store, $merchant->id, 'draft red', [$colour->id => ['Red']], ['status' => 0]);

        $options = collect(ProductFacets::forStore($store->id))->firstWhere('name', 'Colour')['options'];
        $byTerm = collect($options)->pluck('count', 'term')->all();

        $this->assertArrayNotHasKey('Green', $byTerm,
            'a term only an unpublished product carries must not appear as a filter option: '
            . 'picking it would return an empty page, and it discloses a draft product\'s '
            . 'properties. Same family as GAP-351.');

        $this->assertSame(1, $byTerm['Red'] ?? null,
            'the count is of PUBLISHED products. With the draft counted it would read 2 and the '
            . 'option would promise a product the listing cannot show.');
    }

    public function test_another_stores_attribute_is_neither_offered_nor_countable(): void
    {
        [$merchantA, $storeA] = $this->makeStorefront();
        [$merchantB, $storeB] = $this->makeStorefront();

        $sizeA = $this->makeAttribute($storeA, 'Size', ['S', 'M']);
        $sizeB = $this->makeAttribute($storeB, 'Size', ['S', 'M']);

        $this->makeProduct($storeA, $merchantA->id, 'a small', [$sizeA->id => ['S']]);
        $this->makeProduct($storeA, $merchantA->id, 'a medium', [$sizeA->id => ['M']]);
        $this->makeProduct($storeB, $merchantB->id, 'b small', [$sizeB->id => ['S']]);
        $this->makeProduct($storeB, $merchantB->id, 'b medium', [$sizeB->id => ['M']]);

        $facets = ProductFacets::forStore($storeA->id);

        $this->assertCount(1, $facets,
            'store A sees ONE Size facet — its own. Both stores configured an attribute of that '
            . 'name with the same terms, which is the normal case for generic terms.');

        $this->assertSame($sizeA->id, $facets[0]['id'],
            'and it is store A\'s attribute row, not store B\'s.');

        $byTerm = collect($facets[0]['options'])->pluck('count', 'term')->all();

        $this->assertSame(['S' => 1, 'M' => 1], $byTerm,
            'store B\'s two products are not in store A\'s counts. These models carry no global '
            . 'scope, so the explicit store predicate is the whole isolation.');
    }

    public function test_a_foreign_products_row_cannot_inflate_this_stores_facet_counts(): void
    {
        [$merchantA, $storeA] = $this->makeStorefront();
        [$merchantB, $storeB] = $this->makeStorefront();

        $sizeA = $this->makeAttribute($storeA, 'Size', ['S', 'M']);

        $this->makeProduct($storeA, $merchantA->id, 'inflate own s', [$sizeA->id => ['S']]);
        $this->makeProduct($storeA, $merchantA->id, 'inflate own m', [$sizeA->id => ['M']]);

        /*
         * STORE B'S PRODUCT, CARRYING STORE A'S ATTRIBUTE ID. This is reachable rather than
         * contrived: `products.attribute_id` and the ids inside `products.product_attribute` have
         * no foreign key, `Product` is outside `scoped_models`, and `GAP-356` is the measured
         * precedent -- a store-B product whose `category_id` held store A's category was listed on
         * store A's home page. If the facet projection's store predicate were missing, the ATTRIBUTE
         * NAME MAP would still keep store B's own attributes out of store A's panel, so the sibling
         * test above passes either way. This one is the assertion the predicate is really for.
         */
        $this->makeProduct($storeB, $merchantB->id, 'inflate foreign s', [$sizeA->id => ['S']]);

        $options = collect(ProductFacets::forStore($storeA->id))->firstWhere('id', $sizeA->id)['options'];
        $byTerm = collect($options)->pluck('count', 'term')->all();

        $this->assertSame(['S' => 1, 'M' => 1], $byTerm,
            'store A\'s `S` option counts store A\'s one small product. With store B\'s row '
            . 'counted it reads 2, and the shopper is promised a product the listing cannot show '
            . '-- which also discloses that another store stocks it.');

        $this->assertSame(['inflate own s'], $this->filteredNames($storeA, [
            'facet' => [$sizeA->id => ['S']],
        ]), 'and selecting it returns store A\'s product alone.');
    }

    /*
    |--------------------------------------------------------------------------
    | 2 — selecting a facet narrows the listing, and cannot widen it
    |--------------------------------------------------------------------------
    */

    public function test_selecting_a_term_narrows_the_listing_to_the_products_that_carry_it(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $size = $this->makeAttribute($store, 'Size', ['S', 'M']);

        $this->makeProduct($store, $merchant->id, 'narrow small', [$size->id => ['S']]);
        $this->makeProduct($store, $merchant->id, 'narrow medium', [$size->id => ['M']]);

        $this->assertSame(['narrow medium', 'narrow small'], $this->filteredNames($store, []),
            'PREMISE: with no facet selected the listing shows both. Without this the narrowing '
            . 'assertion below is satisfied by a query that returns nothing at all.');

        $this->assertSame(['narrow small'], $this->filteredNames($store, [
            'facet' => [$size->id => ['S']],
        ]));
    }

    public function test_two_terms_of_one_attribute_widen_within_it_while_two_attributes_narrow(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $size = $this->makeAttribute($store, 'Size', ['S', 'M']);
        $colour = $this->makeAttribute($store, 'Colour', ['Red', 'Blue']);

        $this->makeProduct($store, $merchant->id, 'combo sr', [$size->id => ['S'], $colour->id => ['Red']]);
        $this->makeProduct($store, $merchant->id, 'combo mb', [$size->id => ['M'], $colour->id => ['Blue']]);
        $this->makeProduct($store, $merchant->id, 'combo mr', [$size->id => ['M'], $colour->id => ['Red']]);

        $this->assertSame(['combo mb', 'combo mr', 'combo sr'], $this->filteredNames($store, [
            'facet' => [$size->id => ['S', 'M']],
        ]), 'OR within one attribute: both sizes selected returns every product of either size.');

        $this->assertSame(['combo mr'], $this->filteredNames($store, [
            'facet' => [$size->id => ['M'], $colour->id => ['Red']],
        ]), 'AND across attributes: medium AND red is the one product that is both.');
    }

    public function test_a_combination_the_catalogue_does_not_stock_answers_empty_and_not_everything(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $size = $this->makeAttribute($store, 'Size', ['S', 'M']);
        $colour = $this->makeAttribute($store, 'Colour', ['Red', 'Blue']);

        $this->makeProduct($store, $merchant->id, 'stocked sr', [$size->id => ['S'], $colour->id => ['Red']]);
        $this->makeProduct($store, $merchant->id, 'stocked mb', [$size->id => ['M'], $colour->id => ['Blue']]);

        $this->assertSame([], $this->filteredNames($store, [
            'facet' => [$size->id => ['S'], $colour->id => ['Blue']],
        ]), 'small AND blue is stocked by nothing, so the answer is the empty state. GAP-339 is '
            . 'the measured precedent for a filter that returned the WHOLE catalogue when its '
            . 'own id list came back empty.');
    }

    public function test_a_foreign_attribute_id_and_an_unknown_term_are_dropped_rather_than_queried(): void
    {
        [$merchantA, $storeA] = $this->makeStorefront();
        [$merchantB, $storeB] = $this->makeStorefront();

        $sizeA = $this->makeAttribute($storeA, 'Size', ['S', 'M']);
        $sizeB = $this->makeAttribute($storeB, 'Size', ['S', 'M']);

        $this->makeProduct($storeA, $merchantA->id, 'own small', [$sizeA->id => ['S']]);
        $this->makeProduct($storeA, $merchantA->id, 'own medium', [$sizeA->id => ['M']]);
        $this->makeProduct($storeB, $merchantB->id, 'foreign small', [$sizeB->id => ['S']]);

        $this->assertSame([], ProductFacets::selections([$sizeB->id => ['S']], $storeA->id),
            'an attribute id belonging to another store is not in store A\'s panel, so it '
            . 'resolves to no selection at all.');

        $this->assertSame([], ProductFacets::selections([$sizeA->id => ['XXL']], $storeA->id),
            'a term store A\'s catalogue does not carry resolves away too — an unvalidated term '
            . 'would reach a query as a literal.');

        $names = $this->filteredNames($storeA, ['facet' => [$sizeB->id => ['S']]]);

        $this->assertSame(['own medium', 'own small'], $names,
            'and the door answers with store A\'s own listing. The important half is what is NOT '
            . 'here: store B\'s product, whose term the request named.');
    }

    /*
    |--------------------------------------------------------------------------
    | 3 — availability, and the rating control that applied nothing
    |--------------------------------------------------------------------------
    */

    public function test_the_in_stock_toggle_drops_a_product_the_shop_cannot_sell(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        /* `SaleAvailability`'s FIRST clause, asked before any column: a store that does not manage
           stock refuses nothing, so its listing must not either. The toggle is only meaningful for
           a store that counts — see the sibling test for the other arm. */
        $this->countStock($store);

        $this->makeProduct($store, $merchant->id, 'stock available', [], ['stock_status' => 'in_stock']);
        $this->makeProduct($store, $merchant->id, 'stock gone', [], ['stock_status' => 'out_of_stock']);

        $this->assertSame(['stock available', 'stock gone'], $this->filteredNames($store, []),
            'PREMISE: both are listed without the toggle.');

        $this->assertSame(['stock available'], $this->filteredNames($store, ['in_stock' => 1]),
            'the toggle asks `SaleAvailability::forRow()`, the same decider the product page\'s '
            . 'own badge reads, so the filter and the badge cannot disagree.');
    }

    public function test_the_toggle_hides_nothing_in_a_store_that_does_not_count_stock(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        /* Deliberately NO `stock_management` row. */
        $this->makeProduct($store, $merchant->id, 'uncounted available', [], ['stock_status' => 'in_stock']);
        $this->makeProduct($store, $merchant->id, 'uncounted gone', [], ['stock_status' => 'out_of_stock']);

        $this->assertSame(['uncounted available', 'uncounted gone'], $this->filteredNames($store, ['in_stock' => 1]),
            'A STORE THAT DOES NOT MANAGE STOCK SELLS EVERYTHING, so "in stock only" correctly '
            . 'hides nothing there. This is the arm that made the sibling test above read red '
            . 'first, and it is product behaviour rather than a defect: `stock_status` is a column '
            . 'such a merchant does not maintain, and filtering on it would hide sellable '
            . 'products on the strength of a stale value. Asserted so that a later "fix" of the '
            . 'sibling test cannot quietly introduce exactly that.');
    }

    public function test_a_variant_product_is_in_stock_when_any_of_its_variants_is(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $this->countStock($store);

        /* The parent row of a variant product reads 0 — the merchant panel writes it that way —
           so deciding this from the parent would hide every variant product in a counting store.
           `product-detail.blade.php` records the same boundary for the badge. */
        $stocked = $this->makeProduct($store, $merchant->id, 'variant stocked', [], [
            'variant_product' => 1, 'product_stock' => 0, 'track_stock' => 1,
        ]);
        $empty = $this->makeProduct($store, $merchant->id, 'variant empty', [], [
            'variant_product' => 1, 'product_stock' => 0, 'track_stock' => 1,
        ]);

        foreach ([[$stocked, 7], [$empty, 0]] as [$product, $stock]) {
            ProductVariant::forceCreate([
                'product_id' => $product->id,
                'variant' => 'M',
                'sku' => 'vs-' . $this->uniqueFixtureRef(),
                'price' => 100.00,
                'stock' => $stock,
                'store_id' => $store->id,
            ]);
        }

        $this->assertSame(['variant empty', 'variant stocked'], $this->filteredNames($store, []),
            'PREMISE: both are listed without the toggle.');

        $this->assertSame(['variant stocked'], $this->filteredNames($store, ['in_stock' => 1]));
    }

    public function test_the_rating_filter_is_applied_at_the_web_door(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $this->makeProduct($store, $merchant->id, 'rated five', [], ['average_rating' => 5]);
        $this->makeProduct($store, $merchant->id, 'rated three', [], ['average_rating' => 3]);

        $this->assertSame(['rated five', 'rated three'], $this->filteredNames($store, []),
            'PREMISE: both are listed without a rating selection.');

        $this->assertSame(['rated five'], $this->filteredNames($store, ['rating' => 5]),
            'before this slice the web door had NO rating clause: the control existed only in a '
            . 'view nothing includes, and a `rating` in the query string was ignored.');
    }

    public function test_a_rating_outside_one_to_five_emits_no_clause_rather_than_an_empty_listing(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $this->makeProduct($store, $merchant->id, 'bounds one', [], ['average_rating' => 5]);
        $this->makeProduct($store, $merchant->id, 'bounds two', [], ['average_rating' => 3]);

        foreach (['0', '9', 'abc', '4 OR 1=1'] as $value) {
            $this->assertSame(['bounds one', 'bounds two'], $this->filteredNames($store, ['rating' => $value]),
                sprintf('rating=%s is not a rating, so no clause is emitted and the listing is '
                    . 'unchanged. The API sibling concatenated this value into `whereRaw` and '
                    . 'GAP-341 records the cross-tenant disclosure that followed.', $value));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 4 — the price band, which used to hide every variant product
    |--------------------------------------------------------------------------
    */

    public function test_a_variant_product_survives_a_price_band_that_contains_its_variant_price(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        /* A variant product's own `price` is 0 — that is what the merchant panel writes — and its
           sellable prices are on `product_variants`. */
        $variantProduct = $this->makeProduct($store, $merchant->id, 'band variant', [], [
            'variant_product' => 1,
            'price' => 0,
        ]);

        ProductVariant::forceCreate([
            'product_id' => $variantProduct->id,
            'variant' => 'M',
            'sku' => 'band-' . $this->uniqueFixtureRef(),
            'price' => 250.00,
            'stock' => 5,
            'store_id' => $store->id,
        ]);

        $this->makeProduct($store, $merchant->id, 'band plain', [], ['price' => 240.00]);

        $names = $this->filteredNames($store, ['min_price' => 200, 'max_price' => 300]);

        $this->assertContains('band plain', $names,
            'PREMISE: the band really is applied — the plain product inside it is listed.');

        $this->assertContains('band variant', $names,
            'the variant product is inside the band through its variant row. Before this slice '
            . '`whereBetween(\'price\', [200, 300])` compared its parent `price` of 0, so every '
            . 'variant product left the listing the moment the slider moved — a silent hide, '
            . 'with the categories and brands beside it still working.');
    }

    public function test_a_product_outside_the_band_is_still_excluded(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $this->makeProduct($store, $merchant->id, 'band inside', [], ['price' => 150.00]);
        $this->makeProduct($store, $merchant->id, 'band outside', [], ['price' => 900.00]);

        $this->assertSame(['band inside'], $this->filteredNames($store, [
            'min_price' => 100, 'max_price' => 200,
        ]), 'the widened band must still be a band. Without this the variant fix above could be '
            . 'satisfied by a clause that excludes nothing.');
    }

    public function test_another_stores_product_is_not_reachable_through_the_price_band(): void
    {
        [$merchantA, $storeA] = $this->makeStorefront();
        [$merchantB, $storeB] = $this->makeStorefront();

        $this->makeProduct($storeA, $merchantA->id, 'tenant mine', [], ['price' => 150.00]);
        $this->makeProduct($storeB, $merchantB->id, 'tenant theirs', [], ['price' => 150.00]);

        $names = $this->filteredNames($storeA, ['min_price' => 100, 'max_price' => 200]);

        $this->assertSame(['tenant mine'], $names,
            'the band is applied inside a `where(Closure)` group. An ungrouped `orWhere` would '
            . 'escape the `store_id` predicate above it, because AND binds tighter than OR — '
            . 'which is exactly how GAP-341 disclosed every store\'s catalogue from the sibling '
            . 'rating filter.');
    }

    /*
    |--------------------------------------------------------------------------
    | 5 — the slider's ends, and the state a shared URL comes back in
    |--------------------------------------------------------------------------
    */

    public function test_the_price_ceiling_ignores_an_unpublished_product(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $this->makeProduct($store, $merchant->id, 'ceiling published', [], ['price' => 300.00]);
        $this->makeProduct($store, $merchant->id, 'ceiling draft', [], ['price' => 9000.00, 'status' => 0]);

        $data = $this->panel($store);

        $this->assertSame(300.0, (float) $data['max_price'],
            'the public slider\'s maximum was read with no `status` predicate, so a draft\'s '
            . 'price was disclosed as the ceiling and every shopper\'s slider spanned a range '
            . 'nothing in the shop occupies.');
    }

    public function test_the_price_ceiling_includes_a_variant_only_catalogue(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $product = $this->makeProduct($store, $merchant->id, 'ceiling variant', [], [
            'variant_product' => 1,
            'price' => 0,
        ]);

        ProductVariant::forceCreate([
            'product_id' => $product->id,
            'variant' => 'L',
            'sku' => 'ceil-' . $this->uniqueFixtureRef(),
            'price' => 420.00,
            'stock' => 3,
            'store_id' => $store->id,
        ]);

        $data = $this->panel($store);

        $this->assertSame(420.0, (float) $data['max_price'],
            'the old query was `where(\'variant_product\', 0)`, so a store selling only variant '
            . 'products got a ceiling of 0: a slider whose entire range is the single point 0, '
            . 'i.e. no price filter at all.');
    }

    public function test_the_panel_comes_back_in_the_state_the_url_describes(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $size = $this->makeAttribute($store, 'Size', ['S', 'M']);

        $this->makeProduct($store, $merchant->id, 'state small', [$size->id => ['S']], ['price' => 100.00]);
        $this->makeProduct($store, $merchant->id, 'state medium', [$size->id => ['M']], ['price' => 500.00]);

        $data = $this->panel($store, [
            'facet' => [$size->id => ['S']],
            'in_stock' => 1,
            'rating' => 4,
            'max_price' => 200,
        ]);

        $this->assertSame([$size->id => ['S']], $data['facet_selections'],
            'the facet selection survives a reload. Every control used to come back cleared, '
            . 'because the restore script addressed `#tag_<id>`/`#brand_<id>` while the markup '
            . 'renders `#category-<id>`/`#diet_<id>` — both selectors matched nothing.');

        $this->assertTrue($data['in_stock_only']);
        $this->assertSame(4, $data['selected_rating']);
        $this->assertSame(200.0, (float) $data['selected_max_price'],
            '`$selected_max_price` was read by the slider\'s `value` attribute and assigned by no '
            . 'handler, so the band was lost on every reload while the URL still described it.');
    }

    public function test_a_price_outside_the_catalogue_is_clamped_rather_than_refused(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $this->makeProduct($store, $merchant->id, 'clamp one', [], ['price' => 300.00]);

        $data = $this->panel($store, ['max_price' => 99999]);

        $this->assertSame(300.0, (float) $data['selected_max_price'],
            'an edited URL or a bookmarked link against a changed catalogue is shown the nearest '
            . 'real listing. Refusing would show an empty page the shopper cannot explain.');
    }

    /*
    |--------------------------------------------------------------------------
    | 6 — the rendered panel: every control has a name, and the group is named too
    |--------------------------------------------------------------------------
    */

    public function test_every_facet_control_on_the_rendered_page_carries_a_label_that_points_at_it(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $size = $this->makeAttribute($store, 'Size', ['S', 'M']);

        $this->makeProduct($store, $merchant->id, 'label small', [$size->id => ['S']]);
        $this->makeProduct($store, $merchant->id, 'label medium', [$size->id => ['M']]);

        $html = $this->get('/' . $store->slug . '/product-list')->getContent();

        $document = new \DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();

        $xpath = new \DOMXPath($document);

        $inputs = $xpath->query('//input[contains(@class, "ss-facet-option") or contains(@class, "ss-rating") or @id="ss-in-stock"]');

        $this->assertGreaterThan(0, $inputs->length,
            'PREMISE: the panel really rendered its controls. Without this every name assertion '
            . 'below passes over an empty node list — the vacuous reading CLAUDE.md §3 records.');

        foreach ($inputs as $input) {
            $id = $input->getAttribute('id');

            $this->assertNotSame('', $id, 'a control with no id cannot be labelled by `for`.');

            $labels = $xpath->query(sprintf('//label[@for="%s"]', $id));

            $this->assertSame(1, $labels->length,
                sprintf('control #%s has %d labels pointing at it, not 1. `P03-A-03` closed 48 '
                    . 'axe `label` findings on this storefront; an unnamed control here is a '
                    . 'regression against a measured baseline.', $id, $labels->length));

            $this->assertNotSame('', trim((string) $labels->item(0)->textContent),
                sprintf('control #%s has a label with no text. The dead filter view\'s five '
                    . 'rating options were star glyphs and nothing else, which is precisely the '
                    . 'finding class this assertion exists for.', $id));
        }

        $legends = $xpath->query('//fieldset[@data-facet-id]/legend');

        $this->assertGreaterThan(0, $legends->length,
            'a facet is a GROUP, and a screen reader announces a `<legend>` with every option '
            . 'inside it. A sibling heading is read once and then each checkbox is read bare.');

        $this->assertSame('Size', trim((string) $legends->item(0)->textContent));
    }

    /*
    |--------------------------------------------------------------------------
    | 6b — what the panel costs, because the first draft taxed every page load
    |--------------------------------------------------------------------------
    */

    /**
     * RENDERING THE PANEL MUST NOT PAY FOR THE AVAILABILITY TOGGLE.
     *
     * The first draft computed the sellable set inside the projection, which `forStore()` calls on
     * every listing page load. So the panel cost a `settings` read, a second pass over the whole
     * catalogue and a query returning EVERY variant row in the store — to answer a question the
     * shopper had not asked. `P03-E-02` carries this storefront's performance targets, and a
     * control that taxes every page for the benefit of the few who use it is what they exist to
     * stop.
     *
     * Asserted by counting statements rather than by reading the method, because the cost is a
     * property of what runs and a reader cannot see a call three frames down. `DB::listen` is the
     * instrument; the assertion names the TABLE rather than a statement count, so an unrelated
     * query added to the page cannot make it red and a `product_variants` read cannot hide in a
     * number that was already eleven.
     */
    public function test_rendering_the_panel_reads_no_variant_rows(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $size = $this->makeAttribute($store, 'Size', ['S', 'M']);

        $this->makeProduct($store, $merchant->id, 'cost small', [$size->id => ['S']]);
        $this->makeProduct($store, $merchant->id, 'cost medium', [$size->id => ['M']]);

        ProductFacets::forget();

        $statements = [];

        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        ProductFacets::forStore($store->id);

        $variantReads = array_values(array_filter(
            $statements,
            static fn (string $sql): bool => str_contains($sql, 'product_variants')
        ));

        $this->assertSame([], $variantReads, sprintf(
            'Building the facet panel read `product_variants` %d time(s). That work belongs to '
            . '`sellableIds()`, which only the availability toggle calls. The statements were: %s',
            count($variantReads), implode(' | ', $variantReads)
        ));

        $this->assertNotSame([], $statements,
            'PREMISE: the listener really was attached and the panel really did query. An empty '
            . 'statement list would make the absence above vacuous.');
    }

    public function test_the_availability_toggle_does_read_variant_rows(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $this->countStock($store);

        $product = $this->makeProduct($store, $merchant->id, 'cost variant', [], [
            'variant_product' => 1, 'product_stock' => 0, 'track_stock' => 1,
        ]);

        ProductVariant::forceCreate([
            'product_id' => $product->id,
            'variant' => 'M',
            'sku' => 'cost-' . $this->uniqueFixtureRef(),
            'price' => 100.00,
            'stock' => 4,
            'store_id' => $store->id,
        ]);

        ProductFacets::forget();

        $statements = [];

        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        ProductFacets::applyTo(\App\Models\Product::query(), $store->id, [], true);

        $variantReads = array_filter(
            $statements,
            static fn (string $sql): bool => str_contains($sql, 'product_variants')
        );

        $this->assertNotSame([], $variantReads,
            'THE OTHER DIRECTION, and it is the half that stops the assertion above being '
            . 'satisfied by deleting the feature: with the toggle on, the variant rows ARE read, '
            . 'because a variant product\'s stock is the only place its availability lives.');
    }

    /*
    |--------------------------------------------------------------------------
    | 7 — both directions, on a really rendered page
    |--------------------------------------------------------------------------
    */

    /**
     * ARABIC AND ENGLISH, AND THE DIRECTION THE PAGE IS LAID OUT IN.
     *
     * `page.product-list` is in `StorefrontSeo::INDEXABLE_ROUTES`, so `PublicLocales::forRequest()`
     * honours `?lang=ar` on it and `ViewServiceProvider` feeds that to `$currantLang`, from which
     * all four layouts build the `dir` attribute. So this drives the REAL locale path rather than
     * calling `app()->setLocale()`, which would set the translator and leave `dir` answering with
     * the store's default — the defect shape `ViewServiceProvider`'s own docblock records, where an
     * Arabic page was laid out left to right.
     *
     * WHAT THIS CAN AND CANNOT SEE. It proves the strings are translated and the document is RTL.
     * It is not a rendered-pixel measurement: no mirrored layout, no contrast ratio. The project's
     * instrument for those needs a running server and the phase-3 fixture, and this container has
     * neither — stated here and in the report rather than implied.
     */
    public function test_the_panel_renders_in_arabic_under_a_right_to_left_document(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $size = $this->makeAttribute($store, 'Size', ['S', 'M']);

        $this->makeProduct($store, $merchant->id, 'bidi small', [$size->id => ['S']]);
        $this->makeProduct($store, $merchant->id, 'bidi medium', [$size->id => ['M']]);

        $html = $this->get('/' . $store->slug . '/product-list?lang=ar')->getContent();

        $this->assertStringContainsString('dir="rtl"', $html,
            'premise: the page really rendered right to left. Without this the Arabic strings '
            . 'below would be sitting in a left-to-right document, which is the defect and not '
            . 'the proof.');

        foreach ([
            'المتوفّر فقط' => 'the availability toggle',
            'إزالة كل عوامل التصفية' => 'the clear-filters control',
            'نجمة واحدة' => 'the singular rating label',
            '5 نجوم' => 'the plural rating label, with its count interpolated',
        ] as $arabic => $what) {
            $this->assertStringContainsString($arabic, $html, sprintf(
                '%s did not render in Arabic. Either the key is missing from resources/lang/ar.json '
                . 'or the view is not asking for it — and an untranslated control on an Arabic page '
                . 'is the bilingual failure this project checks both directions for.', $what
            ));
        }

        /* The merchant's own attribute name and terms are merchant data and are NOT translated —
           they render as the merchant wrote them, in either locale. Asserted so that a later
           "translate the panel" change cannot start passing catalogue text through `__()`, which
           would silently replace a term with an English fallback. */
        $this->assertStringContainsString('Size', $html,
            'the merchant\'s attribute name is their own text and is rendered verbatim.');
    }

    public function test_the_panel_renders_in_english_under_a_left_to_right_document(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        $size = $this->makeAttribute($store, 'Size', ['S', 'M']);

        $this->makeProduct($store, $merchant->id, 'ltr small', [$size->id => ['S']]);
        $this->makeProduct($store, $merchant->id, 'ltr medium', [$size->id => ['M']]);

        $html = $this->get('/' . $store->slug . '/product-list?lang=en')->getContent();

        $this->assertStringContainsString('dir="ltr"', $html,
            'premise: the page rendered left to right.');

        foreach (['In stock only', 'Clear all filters', '1 star', '5 stars'] as $english) {
            $this->assertStringContainsString($english, $html, sprintf(
                '`%s` is missing from the English page. The Arabic arm passing on its own would '
                . 'mean the key resolves in one locale only.', $english
            ));
        }
    }

    public function test_an_id_is_never_built_out_of_a_merchant_supplied_term(): void
    {
        [$merchant, $store] = $this->makeStorefront();

        /* Terms a merchant really writes, and which no element id may contain. */
        $size = $this->makeAttribute($store, 'Size', ['M/L', 'قطن 100%']);

        $this->makeProduct($store, $merchant->id, 'idsafe one', [$size->id => ['M/L']]);
        $this->makeProduct($store, $merchant->id, 'idsafe two', [$size->id => ['قطن 100%']]);

        $html = $this->get('/' . $store->slug . '/product-list')->getContent();

        $document = new \DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();

        $xpath = new \DOMXPath($document);
        $inputs = $xpath->query('//input[contains(@class, "ss-facet-option")]');

        $this->assertSame(2, $inputs->length, 'PREMISE: both options rendered.');

        $values = [];

        foreach ($inputs as $input) {
            $id = $input->getAttribute('id');
            $values[] = $input->getAttribute('value');

            $this->assertMatchesRegularExpression('/^facet-\d+-\d+$/', $id,
                sprintf('the id is the attribute and the option INDEX: %s. A term holding a '
                    . 'space, a slash or a percent sign cannot be addressed by a CSS selector '
                    . 'at all, and the term travels in `value` where it belongs.', $id));
        }

        sort($values);

        $this->assertSame(['M/L', 'قطن 100%'], $values,
            'and the term itself still reaches the server intact, Arabic included.');
    }
}
