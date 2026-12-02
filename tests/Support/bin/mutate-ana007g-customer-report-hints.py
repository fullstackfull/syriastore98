#!/usr/bin/env python3
"""
ANA-007(g) — SIX MUTATIONS OVER THE CUSTOMER REPORT'S FOUR DISCLOSURES.
=====================================================================================================

Clause (g) of `ANA-007` reads: "the customer report's four summary tiles disclose nothing, and one
silently omits rows. Small: four hints reusing the sentences the sibling charts already carry, plus
the undated-customer count; the arithmetic is already in the handler."

Each mutation below reverses one decision the slice made, and each must redden ONLY its own case --
the masking guard CLAUDE.md records: four hints in one grid can cover for each other if the test
reads the grid rather than the tile, which is why `CustomerReportTilesDiscloseTest` keys every hint
to its own tile's label through the DOM.

THE THIRD MUTATION IS THE ONE THAT MATTERS. `array_sum($newguestTotal)` is the obvious way to get
the undated-customer count and is WRONG in one arm: the custom-range arm's buckets come from ORDER
dates, so an undated customer last active on a day with no order is never read out of the series.
If that mutation survives, the test that distinguishes the collection from the series is not doing
its job and the count would be quietly short on a real store.

Run from the worktree root:  python3 tests/Support/bin/mutate-ana007g-customer-report-hints.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

VIEW = 'resources/views/reports/chart_data.blade.php'
CONTROLLER = 'app/Http/Controllers/ReportController.php'
TEST = 'tests/Feature/Reports/CustomerReportTilesDiscloseTest.php'

MUTATIONS = [
    Mutation(
        name='the Orders tile loses its hint',
        path=VIEW,
        old=''':value="number_format($totaluser)"
                   :period="$periodLabel"
                   :hint="\\App\\Support\\Reports\\ReportFigureNote::ordersPlaced()" />''',
        new=''':value="number_format($totaluser)"
                   :period="$periodLabel" />''',
        test_file=TEST,
        filter='test_the_orders_tile_reads_the_one_cross_screen_definition_of_that_label',
    ),
    Mutation(
        name='the From guests tile loses its hint while its sibling keeps one',
        path=VIEW,
        old=''':value="number_format($guest)"
                   :period="$periodLabel"
                   :hint="\\App\\Support\\Reports\\ReportFigureNote::guestFlagSplit()" />''',
        new=''':value="number_format($guest)"
                   :period="$periodLabel" />''',
        test_file=TEST,
        filter='test_the_two_split_tiles_say_the_split_is_the_orders_own_guest_flag',
    ),
    Mutation(
        name='the undated count comes from the chart series instead of the query',
        path=CONTROLLER,
        old='''        $undatedCustomerTotal = isset($new_guest)
            ? $new_guest->count()
            : array_sum($newguestTotal ?? []);''',
        new='''        $undatedCustomerTotal = array_sum($newguestTotal ?? []);''',
        test_file=TEST,
        filter='test_the_omission_count_counts_a_customer_on_a_day_with_no_order',
    ),
    Mutation(
        name='the sign-ups tile borrows the chart two-series sentence',
        path=VIEW,
        old='''\\App\\Support\\Reports\\ReportFigureNote::signUpsCounted()''',
        new='''__('Counts accounts registered, and guests seen for the first time, in the period.')''',
        test_file=TEST,
        filter='test_the_sign_ups_tile_does_not_borrow_the_charts_two_series_sentence',
    ),
    Mutation(
        name='the omission sentence is shown even when nothing was omitted',
        path=VIEW,
        old='''(((int) ($undatedCustomerTotal ?? 0)) > 0''',
        new='''(((int) ($undatedCustomerTotal ?? 0)) >= 0''',
        test_file=TEST,
        filter='test_no_omission_sentence_when_every_customer_has_a_registration_date',
    ),
    Mutation(
        name='the undated count stops being scoped to this store',
        path=CONTROLLER,
        old='''            ? $new_guest->count()''',
        new='''            ? \\App\\Models\\Customer::withoutGlobalScopes()->whereNull('regiester_date')->count()''',
        test_file=TEST,
        filter='test_another_stores_undated_customers_are_not_in_this_stores_omission_count',
    ),
    # THE ARABIC HALF, and it needs a mutation of its own because the failure it guards is INVISIBLE:
    # an undeclared key makes `__()` return the English, so the Arabic page renders correct-looking
    # English text at HTTP 200. P05-16's census found seven keys behind the two analytics screens in
    # exactly that state -- "they rendered correctly in English by accident". Misspelling the key in
    # `ar.json` reproduces it precisely.
    Mutation(
        name='the sign-ups definition loses its Arabic declaration',
        path='resources/lang/ar.json',
        old='''    "Counts customer accounts whose registration date falls in this period. A customer with no recorded registration date is not counted here.":''',
        new='''    "Counts customer accounts whose registration date falls in this period. A customer with no recorded registration date is NOT counted here.":''',
        test_file=TEST,
        filter='test_the_three_new_sentences_render_in_arabic_for_an_arabic_merchant',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
