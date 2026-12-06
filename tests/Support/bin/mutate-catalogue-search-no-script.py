#!/usr/bin/env python3
"""
`CUST-003` — PROVE THE NO-SCRIPT CATALOGUE AND SEARCH TESTS NOTICE WHEN THE FIX IS TAKEN AWAY.

Nine mutations over the three files this slice touched: the handler that renders the grid, the
predicate that answers a search, the page's own form and paginator, and the three theme headers.

`vendor/bin/phpunit` is the runner, for the reason `mutate-shopper-favourites-no-script.py` records
(this worktree's symlinked per-package `vendor/` farm makes `php artisan test` fatal before PHPUnit
starts). The shared harness takes the command; this file does not re-implement its loop.

WHAT EACH ONE IS FOR:

 1. THE GRID IS NOT RENDERED. The exact state before this slice: the handler passes nothing and the
    page waits for script. It must redden the browsing case, not only the search ones.
 2. THE COUNT IS THE LITERAL ZERO AGAIN -- "All Products (0)" over a full catalogue, which is the
    half of the defect a shopper reads rather than the half they see.
 3. THE SEARCH TERM IS DROPPED by the handler. A term accepted and ignored looks like a working
    search that found everything, which is why the search case names a product that must NOT
    come back.
 4. THE SECOND URL KEY IS DROPPED. `search` is what the shipped script puts in a URL on its
    no-results path; a shopper arriving that way would get the whole catalogue.
 5. THE FORM LOSES ITS DESTINATION -- the measured header defect, reintroduced on the page's own
    control.
 6. THE FIELD IS RENAMED, so a shopper arriving from the header's input lands unfiltered.
 7. THE NO-SCRIPT PAGINATOR DROPS THE QUERY STRING, so page 2 of a search is the whole catalogue:
    the one mutation here that a page-1-only test cannot see.
 8. ONE THEME'S HEADER REVERTS. Keyed on `techzonix`, whose control was a `<div>` with a submit
    button inside it and could never submit anything -- the case asserts all three, so reverting
    the hardest one is the honest probe.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import mutate
from mutate import Mutation

TEST = 'tests/Feature/Storefront/ShopperCatalogueSearchWithoutJavascriptTest.php'
VIEW = 'resources/views/front_end/pages/product-list.blade.php'

MUTATIONS = [
    Mutation(
        name='1. the handler renders no grid',
        path='app/Http/Controllers/HomeController.php',
        old="""        $rendered = $this->product_page_filter($request, $storeSlug);""",
        new="""        $rendered = null;""",
        test_file=TEST,
        filter='test_the_catalogue_lists_its_products_without_any_script',
    ),
    Mutation(
        name='2. the heading counts nothing again',
        path=VIEW,
        old="""<span class="product_count">{{ $ssGridCount ?? 0 }}</span>""",
        new="""<span class="product_count">0</span>""",
        test_file=TEST,
        filter='test_the_heading_counts_the_products_rather_than_saying_zero',
    ),
    Mutation(
        name='3. the handler accepts a search term and ignores it',
        path='app/Http/Controllers/HomeController.php',
        old="""        ProductNameIndex::applyNameFilter($products_query, $search_term);""",
        new="""        ProductNameIndex::applyNameFilter($products_query, null);""",
        test_file=TEST,
        filter='test_a_search_term_narrows_the_grid',
    ),
    Mutation(
        # SURVIVED its first filter (`test_the_scripts_own_search_key_is_honoured`), because
        # `product_page()` resolves both keys itself and merges the result in before delegating --
        # so the PAGE kept working while the ENDPOINT stopped honouring half its input. That is why
        # the suite now drives the fragment endpoint separately, and why this mutation is keyed on
        # that case and 4b on the page's own read.
        name="4. the fragment endpoint stops reading the script's own URL key",
        path='app/Http/Controllers/HomeController.php',
        old="""        $search_term = $request->get('search_product') ?? $request->get('search');""",
        new="""        $search_term = $request->get('search_product');""",
        test_file=TEST,
        filter='test_the_fragment_endpoint_honours_both_search_keys',
    ),
    Mutation(
        name="4b. the PAGE stops reading the script's own URL key",
        path='app/Http/Controllers/HomeController.php',
        old="""        $ssSearchTerm = trim((string) ($request->get('search_product') ?? $request->get('search') ?? ''));""",
        new="""        $ssSearchTerm = trim((string) ($request->get('search_product') ?? ''));""",
        test_file=TEST,
        filter='test_the_scripts_own_search_key_is_honoured',
    ),
    Mutation(
        name='5. the page form loses its destination',
        path=VIEW,
        old="""                <form method="GET" action="{{ route('page.product-list', $slug) }}\"""",
        new="""                <form method="GET" action="\"""",
        test_file=TEST,
        filter='test_the_search_control_is_a_plain_get_form_with_an_accessible_name',
    ),
    Mutation(
        name='6. the field is renamed, so the header no longer reaches it',
        path=VIEW,
        old="""                        <input type="search" id="ss-catalogue-search" name="search_product\"""",
        new="""                        <input type="search" id="ss-catalogue-search" name="q\"""",
        test_file=TEST,
        filter='test_the_search_control_is_a_plain_get_form_with_an_accessible_name',
    ),
    Mutation(
        name='7. the no-script next-page link drops the query string',
        path=VIEW,
        old="""                                <a href="{{ request()->fullUrlWithQuery(['page' => ($ssGridPage ?? 1) + 1]) }}\"""",
        new="""                                <a href="{{ route('page.product-list', $slug) }}?page={{ ($ssGridPage ?? 1) + 1 }}\"""",
        test_file=TEST,
        filter='test_a_narrowed_result_set_stays_narrowed_across_pages',
    ),
    Mutation(
        name="8. techzonix's header search goes back to a div with no destination",
        path='themes/techzonix/views/front_end/partison/header.blade.php',
        old="""<form class="hidden lg:flex flex-1 xl:max-w-sm max-w-[250px]" id="desktop-search-form" method="GET" action="{{ route('page.product-list', $slug) }}">""",
        new="""<div class="hidden lg:flex flex-1 xl:max-w-sm max-w-[250px]" id="desktop-search-form">""",
        test_file=TEST,
        filter='test_all_three_theme_headers_can_submit_a_search_without_script',
    ),
]

if __name__ == '__main__':
    if '--check' in sys.argv:
        sys.exit(mutate.check(MUTATIONS))
    sys.exit(mutate.run(MUTATIONS, command=['vendor/bin/phpunit']))
