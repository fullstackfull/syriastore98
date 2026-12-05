#!/usr/bin/env python3
"""
`ANA-001`, `ANA-003`(d) and `ANA-004`(f) -- the mutation roster for one change.

WHY EACH ONE IS HERE. A green test proves a test ran, not that it would have noticed. Every
behaviour this change adds is broken once below, in the smallest way a careless later edit really
would break it, and the test that is supposed to see it is named.

THREE OF THESE MUTATIONS ARE THE ONES THAT CAUGHT A REAL FALSE READING WHILE THIS CHANGE WAS
BEING WRITTEN, and they are kept in the list in the shape that found it:

  - `A1/gate-removed` is why the finance anchor is recognised by a MARKER CLASS and an `href`
    rather than by the href alone. The first oracle searched the whole page for a link to
    `/finance` and was satisfied by the SIDEBAR, whose Finance node is declared with
    `'permission' => null` in `CompanyMenuListener` -- so the test reported the work as already
    done before a line of it existed, and reported the operator case as failing.
  - `C4/store-predicate` is the `null_tenant => 'open'` case. `Visit` is in no `scoped_models`
    allowlist, so nothing but the hand-written `where` separates one store's page-view log from
    another's, and a single-tenant fixture cannot tell the difference.
  - `P1/exemption-list` mutates a TEST rather than application code, which is deliberate: the
    parity ratchet's one way out is its exemption list, and this change adds a key to it.

Run: `python3 tests/Support/bin/mutate-ana-001-003-004.py`
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

VIEW = 'resources/views/analytics/index.blade.php'
CONTROLLER = 'app/Http/Controllers/MerchantAnalyticsController.php'
FIGURES = 'app/Support/Metrics/MerchantAnalyticsFigures.php'
COVERAGE = 'app/Support/Metrics/VisitCoverage.php'
EXPORT = 'app/Support/Analytics/AnalyticsExportRows.php'
GATE = 'app/Http/Middleware/ReportPermission.php'

FINANCE_TEST = 'tests/Feature/Analytics/AnalyticsLinksToFinanceTest.php'
PAUSE_TEST = 'tests/Feature/Reports/SchedulePauseAndResumeTest.php'
COVERAGE_TEST = 'tests/Feature/Analytics/VisitCoverageObjectTest.php'
CROSSTAB_TEST = 'tests/Feature/Analytics/DeviceByChannelCrossTabTest.php'
PARITY_TEST = 'tests/Feature/Analytics/MerchantAndPlatformFigureParityTest.php'

MUTATIONS = [
    # ---------------------------------------------------------------- ANA-001
    Mutation(
        name='A1/gate-removed -- the finance link is offered to everyone who reaches the screen',
        path=VIEW,
        old="        @if (\\Illuminate\\Support\\Facades\\Gate::forUser(auth('web')->user())->allows('finance', 'View Finance Dashboard'))",
        new='        @if (true)',
        test_file=FINANCE_TEST,
        filter='test_a_report_holder_without_the_finance_permission_is_not_offered_the_link',
    ),
    Mutation(
        name='A2/anchor-removed -- the link is gone for the principal who may follow it',
        path=VIEW,
        old='               class="ss-btn ss-btn--secondary ss-btn--sm ss-analytics-finance-link mt-3">',
        new='               class="ss-btn ss-btn--secondary ss-btn--sm mt-3">',
        test_file=FINANCE_TEST,
        filter='test_a_staff_member_granted_the_finance_permission_is_offered_the_link',
    ),
    Mutation(
        # The plausible wrong gate, not a random one: `ReportAccess::permits()` is what the
        # analytics screen's OWN door uses, so reusing it here reads as consistency. It admits the
        # tenant OWNER, and `/finance` does not -- the link would then lead to a 403.
        name='A3/wrong-gate -- the link is gated on reaching analytics instead of on finance',
        path=VIEW,
        old="        @if (\\Illuminate\\Support\\Facades\\Gate::forUser(auth('web')->user())->allows('finance', 'View Finance Dashboard'))",
        new="        @if (\\App\\Support\\Reports\\ReportAccess::permits(auth('web')->user(), 'Manage Reports'))",
        test_file=FINANCE_TEST,
        filter='test_a_tenant_owner_who_holds_no_finance_permission_is_not_offered_the_link',
    ),
    # ------------------------------------------------------------- ANA-003(d)
    Mutation(
        name='B1/no-write -- pause is accepted, flashed and never stored',
        path=CONTROLLER,
        old='        $schedule->is_active = $active;',
        new='        $schedule->is_active = $schedule->is_active;',
        test_file=PAUSE_TEST,
        filter='test_pausing_stops_the_runner_sending_it',
    ),
    Mutation(
        # The shape almost everybody writes first. It is not idempotent: a double submit, a
        # re-POST or two tabs flip the schedule back on and the merchant is not told.
        name='B2/blind-toggle -- the posted state is ignored and the row is flipped',
        path=CONTROLLER,
        old="        $active = $request->boolean('active');",
        new='        $active = ! $schedule->is_active;',
        test_file=PAUSE_TEST,
        filter='test_pausing_an_already_paused_schedule_leaves_it_paused',
    ),
    Mutation(
        name='B3/no-ownership -- any schedule id is addressable',
        path=CONTROLLER,
        old=('                ->with(\'error\', $validator->getMessageBag()->first());\n'
             '        }\n'
             '\n'
             '        $schedule = \\App\\Models\\AnalyticsReportSchedule::forCurrentPrincipal()'),
        new=('                ->with(\'error\', $validator->getMessageBag()->first());\n'
             '        }\n'
             '\n'
             '        $schedule = \\App\\Models\\AnalyticsReportSchedule::query()'),
        test_file=PAUSE_TEST,
        filter='test_a_merchant_cannot_pause_another_stores_schedule',
    ),
    Mutation(
        name='B4/colleague -- the predicate narrows to the store and not to the owner',
        path=CONTROLLER,
        old=('                ->with(\'error\', $validator->getMessageBag()->first());\n'
             '        }\n'
             '\n'
             '        $schedule = \\App\\Models\\AnalyticsReportSchedule::forCurrentPrincipal()'),
        new=('                ->with(\'error\', $validator->getMessageBag()->first());\n'
             '        }\n'
             '\n'
             '        $schedule = \\App\\Models\\AnalyticsReportSchedule::query()\n'
             "            ->where('store_id', getCurrentStore())"),
        test_file=PAUSE_TEST,
        filter='test_a_colleague_in_the_same_store_cannot_pause_another_employees_schedule',
    ),
    Mutation(
        name='B5/no-control -- the screen offers no way to pause',
        path=VIEW,
        old="                                                {{ $schedule->is_active ? __('Pause') : __('Resume') }}",
        new="                                                {{ __('Edit') }}",
        test_file=PAUSE_TEST,
        filter='test_the_screen_offers_pause_for_an_active_schedule_and_resume_for_a_paused_one',
    ),
    Mutation(
        # The half a reader would call cosmetic. Without it a paused schedule and one that has
        # simply not fired yet print the SAME "Not yet" in Last sent, which is the defect the
        # requirement names: a merchant cannot tell a suspended report from a waiting one.
        name='B6/no-paused-state -- Last sent cannot tell paused from not yet fired',
        path=VIEW,
        old="""                                            <span class="ss-stat__hint d-block">{{ __('Paused — not being sent') }}</span>""",
        new='',
        test_file=PAUSE_TEST,
        filter='test_the_last_sent_column_tells_a_paused_schedule_from_one_that_has_simply_not_fired',
    ),
    Mutation(
        name='B7/implicit-gate -- the action falls through to the report map default',
        path=GATE,
        old="        'setScheduleActive' => self::REPORTS,",
        new='',
        test_file=PAUSE_TEST,
        filter='test_the_action_is_named_in_the_report_permission_map',
    ),
    # ------------------------------------------------------------- ANA-004(f)
    Mutation(
        name='C1/no-cross-tab -- the figures carry the two axes and not the pair',
        path=FIGURES,
        old="            'deviceChannels' => self::deviceChannels($storeId, $from, $to, $period, $visits),",
        new='',
        test_file=CROSSTAB_TEST,
        filter='test_it_reports_the_pair_counts_the_two_separate_breakdowns_cannot_imply',
    ),
    Mutation(
        # One axis dropped from the fold key. The screen still renders three columns and a count,
        # and every count is the DEVICE total -- the exact wrong answer a reader cannot see.
        name='C2/one-axis -- the pair is folded on the device alone',
        path=FIGURES,
        old='            $key = self::deviceKey($row->bucket0 ?? null)."\\x00".self::refererHostKey($row->bucket1 ?? null);',
        new='            $key = self::deviceKey($row->bucket0 ?? null)."\\x00".\'all\';',
        test_file=CROSSTAB_TEST,
        filter='test_it_reports_the_pair_counts_the_two_separate_breakdowns_cannot_imply',
    ),
    Mutation(
        name='C3/no-disclaimer -- the cross-tab stops saying it is not a conversion rate',
        path=FIGURES,
        old="            __('There is no link in this product between a page view and an order, so no row here can be turned into a conversion rate.'),",
        new='',
        test_file=CROSSTAB_TEST,
        filter='test_the_cross_tab_says_in_words_that_it_is_not_a_conversion_rate',
    ),
    Mutation(
        name='C4/store-predicate -- the coverage start is read across every tenant',
        path=COVERAGE,
        old="            ->where('store_id', $storeId)",
        new='',
        test_file=COVERAGE_TEST,
        filter='test_another_stores_longer_log_does_not_move_this_stores_start',
    ),
    Mutation(
        name='C5/zero-store -- a store id of nothing is answered instead of refused',
        path=COVERAGE,
        old='        if ($storeId <= 0) {',
        new='        if (false) {',
        test_file=COVERAGE_TEST,
        filter='test_a_non_positive_store_id_is_refused_rather_than_answered',
    ),
    Mutation(
        name='C6/no-statement -- the screen states no page-view coverage start',
        path=VIEW,
        old="            <p class=\"ss-stat__hint mt-2\">{{ $figures['visitCoverage']->recordedFromStatement() }}</p>",
        new='',
        test_file=COVERAGE_TEST,
        filter='test_the_screen_states_from_when_page_views_are_recorded',
    ),
    Mutation(
        # The export omission this product has now made four times: a breakdown reaching the
        # screen and not the file. `AnalyticsExportRows`'s own docblock records the other three.
        name='C7/not-exported -- the cross-tab is on the screen and not in the file',
        path=EXPORT,
        old="            'deviceChannels' => __('Devices by referring page'),",
        new='',
        test_file=CROSSTAB_TEST,
        filter='test_the_export_carries_the_cross_tab',
    ),
    # ----------------------------------------------- the ratchets this change edits
    Mutation(
        # The exemption list is the parity ratchet's one way out, and this change adds a key to
        # it. If a real figure group could be parked there, the declaration is decoration.
        name='P1/exemption-list -- a real figure group is parked in NOT_A_FIGURE_GROUP',
        path=PARITY_TEST,
        old="    private const NOT_A_FIGURE_GROUP = ['coverage', 'visitCoverage', 'period', 'comparisons'];",
        new="    private const NOT_A_FIGURE_GROUP = ['coverage', 'visitCoverage', 'period', 'comparisons', 'devices'];",
        test_file=PARITY_TEST,
        filter='test_nothing_on_this_list_has_the_shape_of_a_figure',
    ),
    Mutation(
        name='P2/stale-exemption -- the list names a key the figures no longer produce',
        path=PARITY_TEST,
        old="    private const NOT_A_FIGURE_GROUP = ['coverage', 'visitCoverage', 'period', 'comparisons'];",
        new="    private const NOT_A_FIGURE_GROUP = ['coverage', 'visitCoverage', 'visitcoverage', 'period', 'comparisons'];",
        test_file=PARITY_TEST,
        filter='test_nothing_on_this_list_has_the_shape_of_a_figure',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
