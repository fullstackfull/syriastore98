#!/usr/bin/env python3
"""
MUTATION PROOF for `CUST-003`'s dynamic storefront facets, and for the four defects found with them.

This project's TDD rule is stricter than the vendored skill's: after the fix, revert it and confirm
the test fails again. That is what this script does, mutation by mutation, so that
`StorefrontDynamicFacetsTest`'s 22 green cases cannot be green for the wrong reason.

WHAT IS REVERTED, AND WHY EACH ONE MATTERS

  THE FEATURE
    - `ProductFacets::applyTo()` returning the query untouched -- the "I built a panel that
      filters nothing" failure, which a count-only assertion would never see.
    - `MIN_DISTINCT_TERMS` lowered to 1, which is the decision the class docblock records. A facet
      with one term is offered by the mutation and the test must refuse it.
    - `selections()` accepting raw request input, which is the tenancy half: an unvalidated
      attribute id is a caller-supplied predicate, and CLAUDE.md records four defects from that
      shape.
    - the `status` predicate in the projection, so an unpublished product's properties become
      filter options (the GAP-351 family).
    - the store predicate in the projection, the one thing standing between this panel and every
      tenant's catalogue, since `Product` is outside `scoped_models`.

  THE FOUR DEFECTS THE SLICE FIXED
    - the price band back to `whereBetween('products.price', ...)`, which hid every variant product.
    - the band's parenthesised group removed, which is `GAP-341`'s precedence defect reintroduced:
      the mutation keeps the same two limbs and drops only the closure, so the test has to notice
      a result set that WIDENS across tenants rather than one that is empty.
    - the rating clause dropped, which is the state the live page was in.
    - the price ceiling back to its `variant_product = 0`, no-status query.

  THE RENDERED PANEL
    - `label[for]` dropped from the facet option, the finding class `P03-A-03` measured 48 of.
    - the option id built from the TERM instead of the index, which is what makes an id holding a
      space or a slash.

A BLADE MUTATION IS IN HERE, so the harness's `view:clear` and mtime restoration are doing real
work -- CLAUDE.md records a measured false reading from exactly that, in both directions.

Run from the repository root:  python3 tests/Support/bin/mutate-cust003-dynamic-facets.py
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

FACETS = 'app/Support/Storefront/ProductFacets.php'
QUERY = 'app/Support/Storefront/StorefrontProductQuery.php'
HOME = 'app/Http/Controllers/HomeController.php'
VIEW = 'resources/views/front_end/pages/product-list.blade.php'
TEST = 'tests/Feature/Storefront/StorefrontDynamicFacetsTest.php'

MUTATIONS = [
    # ----------------------------------------------------------------- the feature
    Mutation(
        name='the facet filter is a panel that filters nothing',
        path=FACETS,
        old="        return $query->whereIn('products.id', $ids);",
        new='        return $query;',
        test_file=TEST,
        filter='test_selecting_a_term_narrows_the_listing_to_the_products_that_carry_it',
    ),
    Mutation(
        name='an empty match set drops the clause and answers with the whole catalogue (GAP-339)',
        path=FACETS,
        old="        return $query->whereIn('products.id', $ids);",
        new="        return $ids === [] ? $query : $query->whereIn('products.id', $ids);",
        test_file=TEST,
        filter='test_a_combination_the_catalogue_does_not_stock_answers_empty_and_not_everything',
    ),
    Mutation(
        name='a one-term facet is offered, which is the decision the docblock records',
        path=FACETS,
        old='    public const MIN_DISTINCT_TERMS = 2;',
        new='    public const MIN_DISTINCT_TERMS = 1;',
        test_file=TEST,
        filter='test_an_attribute_the_catalogue_does_not_distinguish_by_is_not_offered',
    ),
    Mutation(
        name='selections trusts the request instead of this store\'s own panel',
        path=FACETS,
        old="            if (! isset($offered[$attributeId])) {\n                continue;\n            }",
        new='            if (false) {\n                continue;\n            }',
        test_file=TEST,
        filter='test_a_foreign_attribute_id_and_an_unknown_term_are_dropped_rather_than_queried',
    ),
    Mutation(
        name='the projection loses its status predicate, so drafts become filter options',
        path=FACETS,
        old="            ->where('store_id', $storeId)\n            ->where('status', 1)\n            ->whereNull('product_type')\n            ->get(['id', 'product_attribute']);",
        new="            ->where('store_id', $storeId)\n            ->whereNull('product_type')\n            ->get(['id', 'product_attribute']);",
        test_file=TEST,
        filter='test_an_unpublished_product_contributes_neither_a_term_nor_a_count',
    ),
    Mutation(
        name='the projection loses its store predicate -- every tenant\'s catalogue in one panel',
        path=FACETS,
        old="        $rows = DB::table('products')\n            ->where('store_id', $storeId)",
        new="        $rows = DB::table('products')\n            ->whereNotNull('store_id')",
        test_file=TEST,
        filter='test_a_foreign_products_row_cannot_inflate_this_stores_facet_counts',
    ),
    Mutation(
        name='availability is read off the parent row of a variant product',
        path=FACETS,
        old="            $isSellable = (int) ($product->variant_product ?? 0) === 1\n                ? isset($sellableParents[$id])\n                : SaleAvailability::forRow($product, $storeCounts)['sellable'];",
        new="            $isSellable = SaleAvailability::forRow($product, $storeCounts)['sellable'];",
        test_file=TEST,
        filter='test_a_variant_product_is_in_stock_when_any_of_its_variants_is',
    ),
    # THE DEFECT WAS IN `projection()`, WHICH THE PANEL PATH CALLS -- NOT IN `applyTo()`. A first
    # draft of this mutation flipped `applyTo`'s ternary, which the cost test cannot see at all
    # because that test never calls `applyTo`. Reproduced where it really was.
    Mutation(
        name='the availability work goes back into the panel path, taxing every page load',
        path=FACETS,
        old='        $vocabulary = VariantOptionTerms::vocabularyForStore($storeId);\n\n        $projected = [];',
        new='        $vocabulary = VariantOptionTerms::vocabularyForStore($storeId);\n        self::sellableIds($storeId);\n\n        $projected = [];',
        test_file=TEST,
        filter='test_rendering_the_panel_reads_no_variant_rows',
    ),

    # ----------------------------------------------------------------- the four defects
    Mutation(
        name='the price band goes back to the parent column, hiding every variant product',
        path=HOME,
        old='            StorefrontProductQuery::applyPriceBand($products_query, (float) $min_price, (float) $max_price);',
        new="            $products_query->whereBetween('products.price', [$min_price, $max_price]);",
        test_file=TEST,
        filter='test_a_variant_product_survives_a_price_band_that_contains_its_variant_price',
    ),
    # THE FIRST DRAFT OF THIS MUTATION SURVIVED, AND IT WAS THE MUTATION THAT WAS WRONG -- which
    # is the fourth way a run lies, arriving in a roster written to catch the other three.
    # It turned the group's own FIRST `->where(...)` into `->orWhere(...)`, which Laravel compiles
    # identically: an `orWhere` with no preceding condition inside the same nested closure IS a
    # `where`. So it changed no SQL at all, and "SURVIVED" said nothing whatever about the test.
    #
    # The shape GAP-341 really measured is a band OR-ed on to a query that already carries
    # `store_id`, so the OUTER call is the one to flip: `$query->orWhere(fn => band)` compiles to
    # `store_id = ? and status = ? or (band)`, and the second store's product comes back. Flipping
    # the outer call rather than deleting the wrapper also keeps the braces balanced -- a mutation
    # that makes the file a parse error is "caught" by a 500 and proves nothing either.
    Mutation(
        name='the band applies its two limbs with no outer group, so OR escapes store_id (GAP-341)',
        path=QUERY,
        old='        return $query->where(function ($group) use ($min, $max) {',
        new='        return $query->orWhere(function ($group) use ($min, $max) {',
        test_file=TEST,
        filter='test_another_stores_product_is_not_reachable_through_the_price_band',
    ),
    Mutation(
        name='the rating clause is dropped, which is the state the live page shipped in',
        path=HOME,
        old="        StorefrontProductQuery::applyRating($products_query, StorefrontProductQuery::rating($request->get('rating')));",
        new='        /* no rating clause */',
        test_file=TEST,
        filter='test_the_rating_filter_is_applied_at_the_web_door',
    ),
    Mutation(
        name='the rating value stops being range-checked',
        path=QUERY,
        old='        return in_array((int) $value, self::RATINGS, true) ? (int) $value : null;',
        new='        return (int) $value;',
        test_file=TEST,
        filter='test_a_rating_outside_one_to_five_emits_no_clause_rather_than_an_empty_listing',
    ),
    Mutation(
        name='the price ceiling goes back to ignoring variant products',
        path=QUERY,
        old="        $variant = DB::table('product_variants')",
        new="        $variant = DB::table('product_variants')->whereRaw('1 = 0')",
        test_file=TEST,
        filter='test_the_price_ceiling_includes_a_variant_only_catalogue',
    ),
    Mutation(
        name='the price ceiling goes back to disclosing an unpublished product\'s price',
        path=QUERY,
        old="        $plain = DB::table('products')\n            ->where('store_id', $storeId)\n            ->where('status', 1)",
        new="        $plain = DB::table('products')\n            ->where('store_id', $storeId)",
        test_file=TEST,
        filter='test_the_price_ceiling_ignores_an_unpublished_product',
    ),
    # TWO MUTANTS STOOD HERE AND WERE REMOVED (FILTERS lane, wave-4), not weakened. They reverted
    # `product_page()`'s `$selected_max_price = boundedPrice(...)` restore and `boundedPrice()`'s
    # own clamp. A later slice (`Item 11`, the no-JavaScript slider) replaced that restore with an
    # inline `max(min(...))` block and shadowed the `boundedPrice` assignment, so both mutants
    # became EQUIVALENT MUTANTS -- they mutated dead code and survived against correct behaviour,
    # which is a false "SURVIVED", not a gap. The feature tests they named
    # (`test_the_panel_comes_back_in_the_state_the_url_describes`,
    # `test_a_price_outside_the_catalogue_is_clamped_rather_than_refused`) still exist and still
    # pass, and the LIVE restore+clamp they now exercise is bite-tested by
    # `mutate-cust003-typeahead-and-price-band.py` (mutations 11/12/15) through
    # `ShopperCatalogueFiltersWithoutJavascriptTest`. The dead `boundedPrice` code was removed in the
    # same change, so no coverage is lost -- only the duplicate.

    # ----------------------------------------------------------------- the rendered panel
    Mutation(
        name='the facet option loses the label that names it',
        path=VIEW,
        old='                                        <label for="{{ $facetInputId }}">{{ $option[\'term\'] }}',
        new='                                        <label>{{ $option[\'term\'] }}',
        test_file=TEST,
        filter='test_every_facet_control_on_the_rendered_page_carries_a_label_that_points_at_it',
    ),
    Mutation(
        name='the option id is built out of the merchant\'s own term',
        path=VIEW,
        old="                                        $facetInputId = 'facet-' . $facet['id'] . '-' . $index;",
        new="                                        $facetInputId = 'facet-' . $facet['id'] . '-' . $option['term'];",
        test_file=TEST,
        filter='test_an_id_is_never_built_out_of_a_merchant_supplied_term',
    ),
    Mutation(
        name='the facet group loses its legend, so each option is announced bare',
        path=VIEW,
        old='                            <legend class="font-semibold mb-2 md:mb-3">{{ $facet[\'name\'] }}</legend>',
        new='                            <span class="font-semibold mb-2 md:mb-3">{{ $facet[\'name\'] }}</span>',
        test_file=TEST,
        filter='test_every_facet_control_on_the_rendered_page_carries_a_label_that_points_at_it',
    ),

    # ----------------------------------------------------------------- both directions
    Mutation(
        name='an Arabic key is dropped, so one control renders its English fallback',
        path='resources/lang/ar.json',
        old='"In stock only": "\u0627\u0644\u0645\u062a\u0648\u0641\u0651\u0631 \u0641\u0642\u0637"',
        new='"In stock only": "In stock only"',
        test_file=TEST,
        filter='test_the_panel_renders_in_arabic_under_a_right_to_left_document',
    ),
    Mutation(
        name='the rating label stops interpolating its count',
        path=VIEW,
        old="__(':count stars', ['count' => $stars])",
        new="__(':count stars')",
        test_file=TEST,
        filter='test_the_panel_renders_in_english_under_a_left_to_right_document',
    ),
    Mutation(
        name='a control is spaced with a physical utility, wrong in Arabic only',
        path=VIEW,
        old='class="rounded text-primary focus:ring-primary ltr:mr-2 rtl:ml-2 ss-facet-option"',
        new='class="rounded text-primary focus:ring-primary mr-2 ss-facet-option"',
        test_file='tests/Unit/Ui/StorefrontFacetPanelAppearanceTest.php',
        filter='test_the_panel_uses_no_physical_direction_utility',
    ),
    Mutation(
        name='the panel paints with a utility the appearance layer does not override',
        path=VIEW,
        old='<span class="text-gray-500 text-sm">({{ $option[\'count\'] }})</span>',
        new='<span class="text-slate-500 text-sm">({{ $option[\'count\'] }})</span>',
        test_file='tests/Unit/Ui/StorefrontFacetPanelAppearanceTest.php',
        filter='test_the_declared_list_really_is_every_colour_utility_in_the_block',
    ),
    Mutation(
        name='the decorative stars are exposed to a screen reader',
        path=VIEW,
        old='<span aria-hidden="true" class="text-yellow-400">',
        new='<span class="text-yellow-400">',
        test_file='tests/Unit/Ui/StorefrontFacetPanelAppearanceTest.php',
        filter='test_the_decorative_stars_are_hidden_from_assistive_technology',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
