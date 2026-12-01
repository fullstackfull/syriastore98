#!/usr/bin/env python3
"""
P03-MP-01 -- the mutation group for the `Product` structured data and its indexing directive.

Every row is a REVERT of something this change added, never an invented defect, because the
project's rule is "revert the fix and confirm the test fails again".

 1. THE TENANT PREDICATE        -- `where('store_id', …)` dropped from `StorefrontSeo::product()`.
    `Product` carries `StoreScope` and is ABSENT from `scoped_models`, so the scope adds no
    predicate for anybody: without this line store B's page marks up store A's product whenever
    the two share a slug. If the cross-tenant case does not notice, it is decoration.
 2. THE NOINDEX BRANCH          -- the whole `page.product` arm of `robotsDirective()` removed, i.e.
    the state the finding found: an unpublished product's live page served `index, follow`.
 3. THE STATUS CLAUSE ALONE     -- `status === 1` weakened to `>= 0`. `product_type` keeps being
    checked, so a test that only drives a module-typed product passes this.
 4. THE PRODUCT_TYPE CLAUSE     -- the null check dropped. The converse of 3.
 5. THE SALE-PRICE BRANCH       -- `basePriceFor()` always returns `price`, so the markup publishes
    the pre-discount figure while the page shows the discounted one. This is the exact
    misrepresentation GAP-117 deferred the block over, and the displayed-price comparison is the
    only thing standing between it and a crawler.
 6. THE VARIANT EARLY RETURN    -- removed, so a variant product gets an `offers` block built from
    a base price the first paint does not show (the hook renders a literal zero there).
 7. JSON_HEX_TAG                -- dropped from the shared encoder. A raw `</script>` in a
    merchant-supplied product name then closes the element and spills the rest into the document.
 8. THE CURRENCY LOOKUP         -- `defult_currancy` replaced with a hard-coded 'EUR', which is the
    shape of the defect: a Syrian store's prices marked up in somebody else's currency.
 9. THE AVAILABILITY MIRROR     -- always InStock, contradicting the "Out of Stock" the page itself
    prints two elements below the price.

THE SITEMAP'S TWO NEW ENUMERATIONS (`page.article`, `page.custom`)

 A. THE ARTICLE TENANT PREDICATE -- dropped, so every tenant's articles are published under this
    tenant's slug.
 B. THE PAGE TENANT PREDICATE    -- the same for `Page`, which is the defect `customPage()` had.
 C. `page_status = 1`            -- dropped, so an unpublished page is advertised to a crawler at a
    URL whose handler refuses it.
 D. THE ARTICLE ENUMERATION      -- removed altogether, i.e. the state before this change.

TWO OF THESE REPORTED **SURVIVED** FIRST, AND THAT IS THE USEFUL PART OF THE RECORD.

 * Mutation 1 (the product tenant predicate) survived because the cross-tenant case created the
   OWN store's row first: a predicate-less `where('slug', …)->first()` returns the lowest id, so it
   happened to return the right product. The fixture order is now reversed and the comment in that
   test says why it may not be changed back.
 * Mutations A and B survived because every `<loc>` is built from the ROUTE's slug, so an unscoped
   enumeration still emits URLs under the right prefix -- what leaks is the OTHER store's slugs. An
   assertion keyed on "store B's slug must not appear in a loc" therefore cannot fail. Both cases
   now give the other store a DISTINCT slug and assert on that.

Both are the same failure mode CLAUDE.md names: a test that passes for the wrong reason. Neither
was visible from reading the test; only the mutation run said so.
"""

import sys

sys.path.insert(0, __file__.rsplit('/', 1)[0])

from mutate import Mutation, run  # noqa: E402

SEO = 'app/Support/Storefront/StorefrontSeo.php'
TEST = 'tests/Feature/Storefront/StorefrontProductStructuredDataTest.php'
MAP = 'app/Http/Controllers/Storefront/SitemapController.php'
MAP_TEST = 'tests/Feature/Storefront/StorefrontSitemapTest.php'

MUTATIONS = [
    Mutation(
        name='1. the tenant predicate',
        path=SEO,
        old="""        $this->resolvedProduct = Product::where('slug', $slug)
            ->where('store_id', $this->store->id)
            ->first();""",
        new="""        $this->resolvedProduct = Product::where('slug', $slug)
            ->first();""",
        test_file=TEST,
        filter='test_a_shared_product_slug_never_marks_up_the_other_stores_product',
    ),
    Mutation(
        name='2. the noindex branch',
        path=SEO,
        old="""        if ($this->routeName === 'page.product' && ! $this->productPageIsPublicContent()) {
            return 'noindex, follow';
        }""",
        new='',
        test_file=TEST,
        filter='test_an_unpublished_products_page_is_withheld_from_the_index',
    ),
    Mutation(
        name='3. the status clause alone',
        path=SEO,
        old='&& (int) $product->status === 1',
        new='&& (int) $product->status >= 0',
        test_file=TEST,
        filter='test_an_unpublished_products_page_is_withheld_from_the_index',
    ),
    Mutation(
        name='4. the product_type clause alone',
        path=SEO,
        old='&& $product->product_type === null;',
        new='&& true;',
        test_file=TEST,
        filter='test_a_module_owned_product_kind_is_withheld_from_the_index',
    ),
    Mutation(
        name='5. the sale-price branch',
        path=SEO,
        old="""        if (! empty($product->sale_price) && $product->sale_price < $product->price) {
            return (float) $product->sale_price;
        }""",
        new='',
        test_file=TEST,
        filter='test_the_marked_up_price_is_the_price_the_shop_displays',
    ),
    Mutation(
        name='6. the variant early return',
        path=SEO,
        old="""        if ((int) ($product->variant_product ?? 0) !== 0) {
            return $node;
        }""",
        new='',
        test_file=TEST,
        filter='test_a_variant_product_marks_up_no_offer_at_all',
    ),
    Mutation(
        name='7. JSON_HEX_TAG',
        path=SEO,
        old="""            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE""",
        new="""            JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE""",
        test_file=TEST,
        filter='test_a_product_name_cannot_close_the_script_element',
    ),
    Mutation(
        name='8. the currency lookup',
        path=SEO,
        old="""        return preg_match('/^[A-Z]{3}$/', $code) === 1 ? $code : 'USD';""",
        new="""        return 'EUR';""",
        test_file=TEST,
        filter='test_the_offer_states_a_price_a_currency_and_availability',
    ),
    Mutation(
        name='9. the availability mirror',
        path=SEO,
        old="""        return $outOfStock ? 'https://schema.org/OutOfStock' : 'https://schema.org/InStock';""",
        new="""        return 'https://schema.org/InStock';""",
        test_file=TEST,
        filter='test_an_out_of_stock_product_says_out_of_stock',
    ),
    Mutation(
        name='A. the article tenant predicate',
        path=MAP,
        old="""        return \\App\\Models\\Blog::query()
            ->disableCache()
            ->where('store_id', $store->id)""",
        new="""        return \\App\\Models\\Blog::query()
            ->disableCache()""",
        test_file=MAP_TEST,
        filter='test_the_sitemap_never_lists_another_stores_article',
    ),
    Mutation(
        name='B. the custom-page tenant predicate',
        path=MAP,
        old="""        return \\App\\Models\\Page::query()
            ->disableCache()
            ->where('store_id', $store->id)""",
        new="""        return \\App\\Models\\Page::query()
            ->disableCache()""",
        test_file=MAP_TEST,
        filter='test_the_sitemap_never_lists_another_stores_custom_page',
    ),
    Mutation(
        name='C. page_status = 1',
        path=MAP,
        old="            ->where('page_status', 1)\n",
        new='',
        test_file=MAP_TEST,
        filter='test_the_sitemap_lists_a_published_custom_page_and_not_an_unpublished_one',
    ),
    Mutation(
        name='D. the article enumeration',
        path=MAP,
        old='        foreach ($this->articlesOf($store, $remaining) as $article) {',
        new='        foreach ([] as $article) {',
        test_file=MAP_TEST,
        filter='test_the_sitemap_lists_this_stores_articles',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
