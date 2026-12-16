#!/usr/bin/env python3
"""`CUST-003` / ITEM 11 -- the mutation roster for the catalogue filter panel.

Each entry reverts one half of the slice to the shape MEASURED before it.
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__))))

from mutate import Mutation, run, check  # noqa: E402

HC = 'app/Http/Controllers/HomeController.php'
VIEW = 'resources/views/front_end/pages/product-list.blade.php'
TEST = 'tests/Feature/Storefront/ShopperCatalogueFiltersWithoutJavascriptTest.php'

MUTATIONS = [
    Mutation(
        name='1. the handler reads the joined spelling only (the pre-slice shape)',
        path=HC,
        old="""        foreach ([$arrayKey, $joinedKey] as $key) {""",
        new="""        foreach ([$joinedKey] as $key) {""",
        test_file=TEST,
        filter='test_the_array_spelling_narrows_the_catalogue',
    ),
    Mutation(
        name='2. the handler reads the array spelling only',
        path=HC,
        old="""        foreach ([$arrayKey, $joinedKey] as $key) {""",
        new="""        foreach ([$arrayKey] as $key) {""",
        test_file=TEST,
        filter='test_the_joined_spelling_still_narrows_the_catalogue',
    ),
    Mutation(
        name='3. the two spellings are preferred rather than merged',
        path=HC,
        old="""            if (is_array($value)) {
                $collected = array_merge($collected, $value);
                continue;
            }

            if (is_string($value) && $value !== '' && $value !== 'undefined') {
                $collected = array_merge($collected, explode(',', $value));
            }""",
        new="""            if (is_array($value)) {
                $collected = $value;
                break;
            }

            if (is_string($value) && $value !== '' && $value !== 'undefined') {
                $collected = explode(',', $value);
                break;
            }""",
        test_file=TEST,
        filter='test_both_spellings_in_one_request_are_merged',
    ),
    Mutation(
        name='4. the checked state is no longer seeded from the request',
        path=HC,
        old="""        if ($requestedCategories !== []) {
            $category_ids = $requestedCategories;
        }""",
        new="""        if (false) {
            $category_ids = $requestedCategories;
        }""",
        test_file=TEST,
        filter='test_the_boxes_come_back_ticked_after_an_array_submission',
    ),
    Mutation(
        name='5. the panel goes back to being no form at all',
        path=VIEW,
        old="""                <form method="GET" action="{{ route('page.product-list', $slug) }}"
                      id="ss-catalogue-filter-form" data-ss-section="catalogue-filters">""",
        new="""                <div id="ss-catalogue-filter-form-was-here">""",
        test_file=TEST,
        filter='test_the_filter_panel_is_a_plain_get_form',
    ),
    Mutation(
        name='6. the apply button stops being a submit',
        path=VIEW,
        old="""                    <button type="submit" class="btn-primary w-full btn checkout-btn" id="product_filter_btn">""",
        new="""                    <button class="btn-primary w-full btn checkout-btn" id="product_filter_btn">""",
        test_file=TEST,
        filter='test_the_apply_button_submits_and_the_script_cancels_it',
    ),
    Mutation(
        name='7. the scripted apply stops cancelling the submission',
        path=VIEW,
        old="""    e.preventDefault();

    let page = $('.page-item.active .page-link').text() || 1;""",
        new="""    let page = $('.page-item.active .page-link').text() || 1;""",
        test_file=TEST,
        filter='test_the_apply_button_submits_and_the_script_cancels_it',
    ),
    Mutation(
        name='8. the sort select leaves the form again',
        path=VIEW,
        old="""                                id="filter_product" name="filter_product" form="ss-catalogue-filter-form">""",
        new="""                                id="filter_product">""",
        test_file=TEST,
        filter='test_the_sort_select_is_submitted_with_the_filters',
    ),
    Mutation(
        name='9. a filter submission drops the search term',
        path=VIEW,
        old="""                    <input type="hidden" name="search_product" value="{{ $ssSearchTerm ?? '' }}">""",
        new="",
        test_file=TEST,
        filter='test_a_filter_submission_carries_the_search_term',
    ),
    Mutation(
        name='10. the scripted restore goes back to prefixes no markup has',
        path=VIEW,
        # RE-POINTED 2026-12-16, AND THE REASON IS THE ONE THIS ARM WAS WRITTEN ABOUT. It quoted
        # the client-side restore line itself; `CUST-003` then DELETED every client-side restore
        # (the `checked` attributes are rendered by the server now), so from that day the anchor
        # matched ZERO times and this arm measured nothing -- in a roster a blocking Unit test
        # registers as live. The case it must redden, `test_the_scripted_restore_uses_the_ids_the
        # _markup_has`, is now an ABSENCE assertion over four selector spellings, so the mutation
        # that inverts it is to put one back rather than to mis-spell one that is there. The claim
        # is unchanged: a scripted restore keyed on prefixes no markup has must be caught.
        old="""    let initialPage = urlParams.get('page') || 1;""",
        new="""    $('#tag_' + tag).prop('checked', true);

    let initialPage = urlParams.get('page') || 1;""",
        test_file=TEST,
        filter='test_the_scripted_restore_uses_the_ids_the_markup_has',
    ),
    Mutation(
        name='11. the filter query loses its store predicate',
        path=HC,
        old="""        $products_query = Product::where('product_type', null)
            ->where('store_id', $store->id)
            ->where('status', 1);""",
        new="""        $products_query = Product::where('product_type', null)
            ->where('status', 1);""",
        test_file=TEST,
        filter='test_a_filter_cannot_reach_another_stores_catalogue',
    ),
    Mutation(
        name='12. rubbish is no longer filtered out of the id list',
        path=HC,
        old="""            if ($id > 0 && ! in_array($id, $ids, true)) {""",
        new="""            if (! in_array($id, $ids, true)) {""",
        test_file=TEST,
        filter='test_nonsense_filter_values_leave_the_catalogue_whole',
    ),
]

if __name__ == '__main__':
    # `sys.exit`: `ShopperFavouritesMutationRosterIsLiveTest` keys on this status, and this block
    # discarded it -- so the dead anchor above printed "proves NOTHING" into a gate that read 0.
    if len(sys.argv) > 1 and sys.argv[1] in ('check', '--check'):
        sys.exit(check(MUTATIONS))

    sys.exit(run(MUTATIONS, command=['vendor/bin/phpunit']))
