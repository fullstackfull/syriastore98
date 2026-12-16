#!/usr/bin/env python3
"""RULING D-26 -- the mutation roster for the scripted search redirect.

Each entry reverts one half of the slice to the shape MEASURED before it and names the case that
must notice. `expected='survives'` entries carry the measurement that makes the survival correct.
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__))))

from mutate import Mutation, run, check  # noqa: E402

JQ = 'resources/views/front_end/jQueryRoute.blade.php'
HC = 'app/Http/Controllers/HomeController.php'
TZ = 'themes/techzonix/views/front_end/partison/header.blade.php'
FT = 'public/assets/js/front-theme.js'
SEARCH_TEST = 'tests/Feature/Storefront/ShopperCatalogueSearchWithoutJavascriptTest.php'

MUTATIONS = [
    Mutation(
        name='1. the no-result destination goes back to the error page',
        path=JQ,
        old="return ssCatalogueSearchPage + '?search_product=' + encodeURIComponent(term);",
        new="return '{{ route(\"theme.404\", $store->slug) }}?search=' + term;",
        test_file=SEARCH_TEST,
        filter='test_the_scripted_search_no_longer_sends_a_shopper_to_the_error_page',
    ),
    Mutation(
        name='2. the jump goes back to the first row, whatever it matched',
        path=JQ,
        old='var exact = ssFirstExactMatch(response, searchTerm);',
        new='var exact = response && response.length ? response[0] : null;',
        test_file=SEARCH_TEST,
        filter='test_the_jump_fires_on_an_exact_name_match_and_on_nothing_else',
    ),
    Mutation(
        name='3. the gate stops skipping the no-result sentinel',
        path=JQ,
        old="            if (!row || row.found === false || !row.url) {",
        new="            if (!row || !row.url) {",
        test_file=SEARCH_TEST,
        filter='test_the_jump_fires_on_an_exact_name_match_and_on_nothing_else',
    ),
    Mutation(
        name='4. the handler stops marking its no-result sentinel',
        path=HC,
        old="                    'found' => false,",
        new="",
        test_file=SEARCH_TEST,
        filter='test_the_search_endpoint_marks_its_no_result_sentinel',
    ),
    Mutation(
        name='5. the input is checked only after the submit is cancelled',
        path=JQ,
        old="""            var $input = $(inputId);

            if (!$input.length) {
                return;
            }

            e.preventDefault();""",
        new="""            e.preventDefault();

            var $input = $(inputId);

            if (!$input.length) {
                return;
            }""",
        test_file=SEARCH_TEST,
        filter='test_the_handler_checks_for_its_input_before_cancelling_the_submit',
    ),
    Mutation(
        name='6. techzonix loses the id handleSearch binds',
        path=TZ,
        old='list="products" name="search_product" id="desktop-search-input">',
        new='list="products" name="search_product" id="product">',
        test_file=SEARCH_TEST,
        filter='test_every_theme_header_search_input_is_the_one_the_script_binds',
    ),
    Mutation(
        name='7. the per-keystroke handler navigates again',
        path=FT,
        old="""    $(document).on('input',".search_input", function (e) {
        e.preventDefault();
        search_data(null);
    });""",
        new="""    $(document).on('input',".search_input", function (e) {
        e.preventDefault();
        search_data(function (productUrl, term) {
            window.location.href = productUrl ? productUrl : searchFallbackUrl(term);
        });
    });""",
        test_file=SEARCH_TEST,
        filter='test_the_datalist_search_path_neither_navigates_per_keystroke_nor_errors',
    ),
    Mutation(
        name='8. the term is concatenated raw again',
        path=JQ,
        old="return ssCatalogueSearchPage + '?search_product=' + encodeURIComponent(term);",
        new="return ssCatalogueSearchPage + '?search_product=' + term;",
        test_file=SEARCH_TEST,
        filter='test_the_scripted_search_no_longer_sends_a_shopper_to_the_error_page',
    ),
]

if __name__ == '__main__':
    # `sys.exit`: the registered-roster gate reads this status, and a bare `check(...)`
    # threw it away -- a dead anchor printed "proves NOTHING" into a gate that read 0.
    if len(sys.argv) > 1 and sys.argv[1] in ('check', '--check'):
        sys.exit(check(MUTATIONS))

    sys.exit(run(MUTATIONS, command=['vendor/bin/phpunit']))
