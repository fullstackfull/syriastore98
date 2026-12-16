#!/usr/bin/env python3
"""`CUST-003` -- the mutation roster for the bounded typeahead and the price band.

FOUR CHANGES ARE COVERED HERE:
  * `HomeController::search_products()` is capped, ordered, and puts an exactly-named product back
    if the cap dropped it -- the row `RULING D-26`'s jump depends on.
  * `ViewServiceProvider`'s `$search_products` share is capped on the same constant, and greentic's
    and stylique's header inputs are bound to the live typeahead so the cap takes nothing away.
  * `$selected_max_price` reaches the catalogue view, so the price slider shows the band the url
    names instead of always showing the catalogue's maximum.
  * `product_page_filter()`'s price bounds fall back to bounds that include everything. A no-script
    submission of the filter panel sends the hidden `max_price` and no minimum, and the old
    `null` lower bound made `whereBetween` reject every row -- an EMPTY catalogue for every
    no-script shopper, which fifteen green cases in the panel's own suite could not see because
    each built its own query string rather than the form's real field set.
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__))))

from mutate import Mutation, run, check  # noqa: E402

HC = 'app/Http/Controllers/HomeController.php'
VSP = 'app/Providers/ViewServiceProvider.php'
LIST_VIEW = 'resources/views/front_end/pages/product-list.blade.php'
GREENTIC = 'themes/greentic/views/front_end/partison/header.blade.php'
STYLIQUE = 'themes/stylique/views/front_end/partison/header.blade.php'
SEARCH_TEST = 'tests/Feature/Storefront/ShopperCatalogueSearchWithoutJavascriptTest.php'
FILTER_TEST = 'tests/Feature/Storefront/ShopperCatalogueFiltersWithoutJavascriptTest.php'

MUTATIONS = [
    Mutation(
        name='1. the suggestion endpoint is unbounded again',
        path=HC,
        old="""            ->orderBy('name')
            ->limit(self::SEARCH_SUGGESTION_LIMIT)
            ->get();""",
        new="""            ->orderBy('name')
            ->get();""",
        test_file=SEARCH_TEST,
        filter='test_the_typeahead_answers_at_most_the_suggestion_limit',
    ),
    Mutation(
        name='2. the capped answer is whatever order the engine produced',
        path=HC,
        old="""            ->orderBy('name')
            ->limit(self::SEARCH_SUGGESTION_LIMIT)
            ->get();""",
        new="""            ->limit(self::SEARCH_SUGGESTION_LIMIT)
            ->get();""",
        test_file=SEARCH_TEST,
        filter='test_the_typeahead_answers_at_most_the_suggestion_limit',
    ),
    Mutation(
        name='3. the cap is allowed to drop the exactly-named product',
        path=HC,
        old="""            if ($exact && ! $products->contains('id', $exact->id)) {
                $products = $products->prepend($exact)->take(self::SEARCH_SUGGESTION_LIMIT);
            }""",
        new="""            if (false) {
                $products = $products->prepend($exact)->take(self::SEARCH_SUGGESTION_LIMIT);
            }""",
        test_file=SEARCH_TEST,
        filter='test_an_exactly_named_product_survives_the_cap',
    ),
    Mutation(
        name='4. the restored row widens the answer past the cap',
        path=HC,
        old="""                $products = $products->prepend($exact)->take(self::SEARCH_SUGGESTION_LIMIT);""",
        new="""                $products = $products->prepend($exact);""",
        test_file=SEARCH_TEST,
        filter='test_an_exactly_named_product_survives_the_cap',
    ),
    Mutation(
        name='5. the exact-match query loses its tenant predicate',
        path=HC,
        old="""            $exact = Product::where('store_id', $store->id)
                ->where('status', 1)
                ->where(function ($inner) use ($exactTerm) {""",
        new="""            $exact = Product::where('status', 1)
                ->where(function ($inner) use ($exactTerm) {""",
        test_file=SEARCH_TEST,
        filter='test_the_typeahead_does_not_reach_another_stores_catalogue',
    ),
    Mutation(
        name='6. the exact-match query is UNGROUPED, so OR escapes the tenant predicate (GAP-341)',
        path=HC,
        old="""                ->where(function ($inner) use ($exactTerm) {
                    $inner->where('name', $exactTerm);

                    if (ProductNameIndex::isStored()) {
                        $inner->orWhere(ProductNameIndex::COLUMN, ProductNameIndex::normalise($exactTerm));
                    }
                })""",
        new="""                ->where('name', $exactTerm)
                ->orWhere(ProductNameIndex::COLUMN, ProductNameIndex::normalise($exactTerm))""",
        test_file=SEARCH_TEST,
        filter='test_the_typeahead_does_not_reach_another_stores_catalogue',
    ),
    Mutation(
        name='7. the exact-match query offers an unpublished product',
        path=HC,
        old="""            $exact = Product::where('store_id', $store->id)
                ->where('status', 1)""",
        new="""            $exact = Product::where('store_id', $store->id)""",
        test_file=SEARCH_TEST,
        filter='test_the_typeahead_never_offers_an_unpublished_product',
    ),
    Mutation(
        name='8. the shared datalist is the whole catalogue again',
        path=VSP,
        old="""            ->orderBy('name')
            ->limit(\\App\\Http\\Controllers\\HomeController::SEARCH_SUGGESTION_LIMIT)
            ->pluck('name', 'id');""",
        new="""            ->pluck('name', 'id');""",
        test_file=SEARCH_TEST,
        filter='test_the_shared_datalist_is_capped_on_the_same_number',
    ),
    Mutation(
        name="9. greentic's input is unbound from the live typeahead",
        path=GREENTIC,
        old="""class="search_input ltr:pl-4 rtl:pr-4 rtl:text-left\"""",
        new="""class="ltr:pl-4 rtl:pr-4 rtl:text-left\"""",
        test_file=SEARCH_TEST,
        filter='test_all_three_theme_headers_bind_the_live_typeahead',
    ),
    Mutation(
        name="10. stylique's input is unbound from the live typeahead",
        path=STYLIQUE,
        old="""class="search_input w-full border-t border-b border-gray-300 px-4 py-2 outline-none\"""",
        new="""class="w-full border-t border-b border-gray-300 px-4 py-2 outline-none\"""",
        test_file=SEARCH_TEST,
        filter='test_all_three_theme_headers_bind_the_live_typeahead',
    ),
    Mutation(
        name='11. the selected maximum never reaches the view, as before this slice',
        path=HC,
        old="""        $requestedMaxPrice = $request->get('max_price');
        $selected_max_price = null;""",
        new="""        $requestedMaxPrice = null;
        $selected_max_price = null;""",
        test_file=FILTER_TEST,
        filter='test_the_price_slider_shows_the_band_the_url_names',
    ),
    Mutation(
        name='12. the selected maximum is echoed unclamped',
        path=HC,
        old="""            $selected_max_price = max(
                (float) $min_price,
                min((float) $max_price, (float) $requestedMaxPrice)
            );""",
        new="""            $selected_max_price = (float) $requestedMaxPrice;""",
        test_file=FILTER_TEST,
        filter='test_a_price_outside_the_catalogues_range_is_clamped_to_the_control',
    ),
    Mutation(
        name='13. the lower price bound is null again for a request that names no minimum',
        path=HC,
        old="""        $min_price = is_numeric($request->min_price) ? $request->min_price : 0;""",
        new="""        $min_price = $request->min_price !== 'undefined' ? $request->min_price : 0;""",
        test_file=FILTER_TEST,
        filter='test_a_url_that_names_only_a_maximum_still_lists_products',
    ),
    Mutation(
        name="14. the panel stops submitting a lower bound",
        path=LIST_VIEW,
        old="""                    <input type="hidden" name="min_price" value="{{ $min_price }}">""",
        new="""                    {{-- removed --}}""",
        test_file=FILTER_TEST,
        filter='test_submitting_the_panel_as_a_browser_would_still_lists_the_products',
    ),
    Mutation(
        name="15. the script's literal 'undefined' is read as a price",
        path=HC,
        old="""        if (is_numeric($requestedMaxPrice)) {""",
        new="""        if ($requestedMaxPrice !== null) {""",
        test_file=FILTER_TEST,
        filter='test_the_scripts_undefined_is_not_read_as_a_price',
    ),
]

if __name__ == '__main__':
    # `sys.exit`: the registered-roster gate reads this status, and a bare `check(...)`
    # threw it away -- a dead anchor printed "proves NOTHING" into a gate that read 0.
    if '--check' in sys.argv:
        sys.exit(check(MUTATIONS))

    sys.exit(run(MUTATIONS, command=['vendor/bin/phpunit']))
