#!/usr/bin/env python3
"""
MUTATION PROOF for `MKT-001` (b) — the reverse direction on every screen the clause names — and
`MKT-001` (d) — the per-coupon redemption count.

WHY THESE TWO HALVES NEED DIFFERENT PROOFS
------------------------------------------

(b) IS A COVERAGE CENSUS, and the failure mode of a census is that it measures nothing and passes.
So the mutations do not only remove an include: they also break the SUBJECT SET (a route dropped
from the map) and the map's own honesty (a route pointed at a blade its handler never renders).
A census that survives either of those is checking a list it wrote itself.

(d) IS A FIGURE, and the failure modes are the ones this project has actually paid for: a missing
tenant predicate on a join whose table has no `store_id` of its own, a row count where an order
count is meant, an all-time figure presented for a store whose records do not reach back, and a 0
standing in for "we do not know". Each is a separate mutation, because each would be invisible to a
test that only asserts the column exists.

THE BLADE MUTATIONS RESTORE MTIME AND CLEAR THE VIEW CACHE -- `mutate.py` does this, and CLAUDE.md
records why it must: a compiled Blade is a third cache and reverses mutation results.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

COVERAGE_TEST = 'tests/Unit/Marketing/ReverseMarketingLinkCoverageTest.php'
TALLY_TEST = 'tests/Feature/Marketing/CouponRedemptionsByCouponTest.php'
LIST_TEST = 'tests/Feature/Marketing/CouponListShowsRedemptionsTest.php'

TALLY = 'app/Support/Metrics/CouponRedemptionsByCoupon.php'
DATATABLE = 'app/DataTables/CouponDataTable.php'
COUPON_VIEW = 'resources/views/coupon/index.blade.php'
COVERAGE_PARTIAL = 'resources/views/coupon/_redemption_coverage.blade.php'
STOCK_VIEW = 'resources/views/reports/stock_report.blade.php'
FINANCE_VIEW = 'resources/views/finance/index.blade.php'
ARABIC = 'resources/lang/ar.json'

# (b)'s BEHAVIOURAL half. The census above proves the include is written; these prove the link
# RENDERS and that its gate is the destination's, driven as a request.
BEHAVIOUR_TEST = 'tests/Feature/Marketing/AnalyticsLinksToMarketingTest.php'
LINK_PARTIAL = 'resources/views/marketing/_marketing_link.blade.php'
SCREEN_ACCESS = 'app/Services/MarketingScreenAccess.php'
GATE_LINE = (
    "@if (\\App\\Support\\Marketing\\MarketingSection::permitsOverview("
    "auth('web')->user()) === null)"
)

MUTATIONS = [
    # ---- (b) the reverse direction -------------------------------------------------------------
    Mutation(
        name='a report screen stops linking back to marketing',
        path=STOCK_VIEW,
        old="        @include('marketing._marketing_link')\n",
        new='',
        test_file=COVERAGE_TEST,
        filter='test_every_mapped_screen_carries_the_reverse_marketing_link',
    ),
    Mutation(
        name='the FINANCE screen stops linking back (the clause names three families, not one)',
        path=FINANCE_VIEW,
        old="        @include('marketing._marketing_link')\n",
        new='',
        test_file=COVERAGE_TEST,
        filter='test_every_mapped_screen_carries_the_reverse_marketing_link',
    ),
    Mutation(
        name='a destination is dropped from the map (the census stops looking at a real screen)',
        path=COVERAGE_TEST,
        old="        'reports.top_product' => 'resources/views/reports/top_5_reports.blade.php',\n",
        new='',
        test_file=COVERAGE_TEST,
        filter='test_the_map_is_exactly_the_set_of_menu_destinations',
    ),
    Mutation(
        name='the map points a route at a blade its own handler never renders',
        path=COVERAGE_TEST,
        old="'reports.stock_report' => 'resources/views/reports/stock_report.blade.php'",
        new="'reports.stock_report' => 'resources/views/reports/top_5_reports.blade.php'",
        test_file=COVERAGE_TEST,
        filter='test_each_mapped_view_is_one_its_own_handler_renders',
    ),
    Mutation(
        name='the menu parse matches nothing (every assertion below it becomes vacuous)',
        path=COVERAGE_TEST,
        old="foreach (explode('$menu->add([', $source) as $index => $chunk) {",
        new="foreach (explode('$menu->addNothing([', $source) as $index => $chunk) {",
        test_file=COVERAGE_TEST,
        filter='test_the_menu_registry_is_actually_being_read',
    ),

    # ---- (b) the reverse direction, DRIVEN -----------------------------------------------------
    Mutation(
        name='the reverse link is gated on isAbleTo alone (@permission, which refuses the operator)',
        path=LINK_PARTIAL,
        old=GATE_LINE,
        new="@if (auth('web')->user()?->isAbleTo('Manage Marketing'))",
        test_file=BEHAVIOUR_TEST,
        filter='test_the_platform_operator_who_holds_no_role_is_shown_the_link',
    ),
    Mutation(
        name='the reverse link is ungated (a link to a refusal, for staff who may not open it)',
        path=LINK_PARTIAL,
        old=GATE_LINE,
        new='@if (true)',
        test_file=BEHAVIOUR_TEST,
        filter='test_a_staff_member_without_the_marketing_permission_is_shown_no_link',
    ),
    Mutation(
        name='GAP-223(b) s store guard is dropped (a storeless operator offered store one s section)',
        path=SCREEN_ACCESS,
        old=(
            '        if ($isOperator && empty($user->current_store)) {\n'
            '            return self::NO_STORE;\n'
            '        }\n'
        ),
        new='',
        test_file=BEHAVIOUR_TEST,
        filter='test_an_operator_who_has_chosen_no_store_is_shown_no_link',
    ),
    Mutation(
        name='the action-region slice becomes the whole page (every positive case goes vacuous)',
        path=BEHAVIOUR_TEST,
        old='        $length = strlen($body);\n',
        new='        return $body;\n\n        $length = strlen($body);\n',
        test_file=BEHAVIOUR_TEST,
        filter='test_the_premise_that_the_action_region_excludes_the_sidebar',
    ),
    Mutation(
        # The real defect the Arabic case exists to catch: a label the page stops translating.
        name='the reverse link stops translating its label (English in an RTL action area)',
        path=LINK_PARTIAL,
        old="<span>{{ __('Marketing') }}</span>",
        new='<span>Marketing</span>',
        test_file=BEHAVIOUR_TEST,
        filter='test_an_arabic_merchant_sees_the_arabic_label',
    ),
    Mutation(
        # DELIBERATELY EQUIVALENT, AND THE MEASUREMENT IS WHY IT IS KEPT. This was written
        # expecting `caught` and SURVIVED, which sent me looking: `"Marketing"` is a key in
        # THREE registered JSON catalogues -- `resources/lang/ar.json`, and
        # `packages/workdo/{LynomiaChat,SidebarCustomization}/src/resources/lang/ar.json`.
        # Laravel's JSON loader merges every registered path, and LynomiaChat is in
        # `PackageServiceProvider`'s `$staticAddons`, so its catalogue resolves with
        # `add_on_managers` EMPTY -- in every test. Deleting the application's own entry
        # therefore changes nothing a merchant sees.
        #
        # Recorded rather than deleted, because the fact bites later: the app's entry for this
        # key is REDUNDANT, so nobody may read 'the Arabic case is green' as evidence that
        # `resources/lang/ar.json` is what makes it green. The mutation above proves the page
        # translates at all; this one proves which catalogue is load-bearing, and it is not ours.
        name='the application s own Arabic entry is removed (a module already supplies the key)',
        path=ARABIC,
        old='    "Marketing": "\u0627\u0644\u062a\u0633\u0648\u064a\u0642",\n',
        new='',
        test_file=BEHAVIOUR_TEST,
        filter='test_an_arabic_merchant_sees_the_arabic_label',
        expected='survives',
    ),

    # ---- (d) the figure ------------------------------------------------------------------------
    Mutation(
        name='the tenant predicate is removed (every store s redemptions counted as this one s)',
        path=TALLY,
        old="            ->where('orders.store_id', $storeId)\n",
        new='',
        test_file=TALLY_TEST,
        filter='test_it_counts_only_this_store',
    ),
    Mutation(
        name='DISTINCT is dropped (two detail rows on one order become two redemptions)',
        path=TALLY,
        old="'COUNT(DISTINCT orders.id) as redemptions'",
        new="'COUNT(orders.id) as redemptions'",
        test_file=TALLY_TEST,
        filter='test_two_detail_rows_on_one_order_are_one_redemption',
    ),
    Mutation(
        name='the coverage window is ignored (a sound period silently mixed with an unbounded one)',
        path=TALLY,
        old="        if ($from !== null) {\n            $query->where('orders.order_date', '>=', $from);\n        }\n",
        new='',
        test_file=TALLY_TEST,
        filter='test_a_partly_recorded_store_counts_only_from_the_complete_day_and_says_which',
    ),
    Mutation(
        name='an uncountable store gets 0 instead of null ("never used", for every coupon at once)',
        path=TALLY,
        old="        if (! $this->isAvailable()) {\n            return null;\n        }",
        new="        if (! $this->isAvailable()) {\n            return 0;\n        }",
        test_file=TALLY_TEST,
        filter='test_a_store_whose_unrecorded_redemptions_are_undated_yields_no_count',
    ),
    Mutation(
        name='a store id of 0 reads every tenant rather than nothing (fail-open)',
        path=TALLY,
        old="        if ($storeId <= 0) {\n            return new self(0, self::NONE, null, []);\n        }\n",
        new='',
        test_file=TALLY_TEST,
        filter='test_an_unresolvable_store_yields_no_count_rather_than_another_stores',
    ),
    Mutation(
        name='the caveats are emptied (a figure presented with none of its limits)',
        path=TALLY,
        old="            self::FROM => [MetricCaveat::COUPON_REDEMPTION_COVERAGE],",
        new='            self::FROM => [],',
        test_file=TALLY_TEST,
        filter='test_a_partly_recorded_store_counts_only_from_the_complete_day_and_says_which',
    ),

    # ---- (d) the surface -----------------------------------------------------------------------
    Mutation(
        name='the Redemptions column is undeclared (the closure runs and nothing is drawn)',
        path=DATATABLE,
        old="            'redemptions' => ['title' => __('Redemptions'), 'orderable' => false, 'searchable' => false, 'addClass' => 'ss-dt-num'],\n",
        new='',
        test_file=LIST_TEST,
        filter='test_the_list_declares_a_redemptions_column',
    ),
    Mutation(
        name='the cell prints 0 where no count may be shown',
        path=DATATABLE,
        old="            return $count === null ? __('Not available') : number_format($count);",
        new="            return number_format((int) $count);",
        test_file=LIST_TEST,
        filter='test_a_store_with_nothing_countable_shows_not_available_and_never_zero',
    ),
    Mutation(
        name='the cell becomes a RATE (the figure the row withholds until it is defined)',
        path=DATATABLE,
        old="            return $count === null ? __('Not available') : number_format($count);",
        new="            return $count === null ? __('Not available') : $count . ' / ' . (int) $coupon->coupon_limit;",
        test_file=LIST_TEST,
        filter='test_the_list_states_no_rate',
    ),
    Mutation(
        name='the screen stops saying what the counts cover',
        path=COUPON_VIEW,
        old="    @include('coupon._redemption_coverage')\n",
        new='',
        test_file=LIST_TEST,
        filter='test_a_complete_record_says_the_counts_cover_every_recorded_order',
    ),
    Mutation(
        name='a partly recorded store is shown the all-time sentence (a false reassurance)',
        path=COVERAGE_PARTIAL,
        old="    @if ($redemptionCoverage->coverage() === \\App\\Support\\Metrics\\CouponRedemptionsByCoupon::ALL_TIME)",
        new='    @if (true)',
        test_file=LIST_TEST,
        filter='test_a_partly_recorded_store_is_told_where_the_counts_start',
    ),
    Mutation(
        name='the start DATE is dropped from the caveat (a limit the merchant cannot act on)',
        path=COVERAGE_PARTIAL,
        old="        {{ __('Redemptions are counted from :date onwards.', ['date' => \\App\\Models\\Utility::dateFormat($couponRedemptionCountedFrom->toDateString())]) }}\n",
        new='',
        test_file=LIST_TEST,
        filter='test_a_partly_recorded_store_is_told_where_the_counts_start',
    ),

    # ---- the Arabic half -----------------------------------------------------------------------
    Mutation(
        name='the Arabic coverage sentence is removed (English inside an RTL page)',
        path=ARABIC,
        old='    "Redemptions count every order this store has on record with the coupon applied.": "تحتسب مرات الاستخدام كل طلب مسجَّل في هذا المتجر طُبِّقت عليه القسيمة.",\n',
        new='',
        test_file='tests/Unit/Merchant/ArabicUiCoverageTest.php',
        filter='test_every_phase_02_surface_string_has_an_arabic_translation',
    ),
]

if __name__ == '__main__':
    raise SystemExit(main(MUTATIONS))
