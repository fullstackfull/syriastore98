#!/usr/bin/env python3
"""
MUTATION PROOF FOR ANA-002 clause (e) — saved periods on the report screens.

Run from the repository root:
  python3 tests/Support/bin/mutate-ana002e-report-saved-periods.py

Nine decisions, each removed on its own, because they protect different things and a run that
applied several at once could not say which control was doing the work.

  M1  the saved-view limb leaves `periodFor()`      -> the narrowing case must red
  M2  the view is resolved by id (`find`)           -> the colleague case must red
  M3  the screen leaves the predicate               -> the other-screen case must red
  M4  the saved period beats the typed one          -> the precedence case must red
  M5  the seam answers with a fixed screen          -> the second-screen case must red
  M6  `report-finance` joins the owner-admitted set -> the door case must red
  M7  `report-order-status` leaves that set         -> the door case must red (other direction)
  M8  `apply()` stops merging the report routes     -> the apply case must red
  M9  a vocabulary entry is removed                 -> the four-lists case must red

M2 AND M3 ARE THE TWO WORTH READING, because one of the eleven cases PASSED BEFORE THE FEATURE
EXISTED. `test_a_saved_period_from_another_screen_does_not_apply` was green on the unbuilt tree
for the only reason available then — nothing applied a saved view at all — which is this
project's "the test cannot tell the two readings apart". M3 is what proves it is now watching the
`screen` predicate rather than the absence of a feature, and M2 proves the same for ownership.

M5 exists because the form is a SHARED component fed by a view key: a seam that returned one
fixed screen name renders a perfectly correct page on the screen it names, and files every other
report's saved periods under it.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

SEAM = 'app/Support/Analytics/ReportSavedPeriod.php'
POLICY = 'app/Policies/SavedViewPolicy.php'
CONTROLLER = 'app/Http/Controllers/SavedViewController.php'
VOCABULARY = 'app/Services/TableFilterMemory.php'
TEST = 'tests/Feature/Reports/ReportSavedPeriodTest.php'

MUTATIONS = [
    Mutation(
        name='ANA002e/M1 the saved-view limb leaves periodFor()',
        path=SEAM,
        old='        $view = self::chosenView($screen, $request);',
        new='        $view = null;',
        test_file=TEST,
        filter='test_a_saved_period_narrows_the_report_when_it_is_selected',
    ),
    Mutation(
        name='ANA002e/M2 the view is resolved by id alone',
        path=SEAM,
        old='        return SavedView::forCurrentPrincipal($screen)->whereKey($id)->first();',
        new='        return SavedView::find($id);',
        test_file=TEST,
        filter='test_a_colleagues_saved_period_does_not_apply_and_is_not_listed',
    ),
    Mutation(
        name='ANA002e/M3 the screen leaves the predicate',
        path=SEAM,
        old='        return SavedView::forCurrentPrincipal($screen)->whereKey($id)->first();',
        new=('        return SavedView::query()->where(\'store_id\', getCurrentStore())'
             '->where(\'created_by\', \\Illuminate\\Support\\Facades\\Auth::id())'
             '->whereKey($id)->first();'),
        test_file=TEST,
        filter='test_a_saved_period_from_another_screen_does_not_apply',
    ),
    Mutation(
        name='ANA002e/M4 the saved period beats the typed one',
        path=SEAM,
        old='        if ($request->filled(AnalyticsPeriod::KEY_PERIOD)) {',
        new='        if ($request->filled(AnalyticsPeriod::KEY_PERIOD) && self::chosenView($screen, $request) === null) {',
        test_file=TEST,
        filter='test_an_explicit_period_beats_a_saved_one',
    ),
    Mutation(
        name='ANA002e/M5 the seam answers with a fixed screen',
        path=SEAM,
        old="            'periodScreen' => $screen,",
        new="            'periodScreen' => self::ORDER_STATUS,",
        test_file=TEST,
        filter='test_each_report_screen_offers_its_own_name_and_not_a_siblings',
    ),
    Mutation(
        name='ANA002e/M6 report-finance joins the owner-admitted set',
        path=POLICY,
        old="        'report-top-five',\n    ];",
        new="        'report-top-five',\n        'report-finance',\n    ];",
        test_file=TEST,
        filter='test_the_owner_may_save_on_the_four_screens_their_door_admits_and_not_on_the_finance_one',
    ),
    Mutation(
        name='ANA002e/M7 report-order-status leaves the owner-admitted set',
        path=POLICY,
        old="        'report-order-status',\n        'report-order-country',",
        new="        'report-order-country',",
        test_file=TEST,
        filter='test_the_owner_may_save_on_the_four_screens_their_door_admits_and_not_on_the_finance_one',
    ),
    Mutation(
        name='ANA002e/M8 apply() stops merging the report routes',
        path=CONTROLLER,
        old="        ] + \\App\\Support\\Analytics\\ReportSavedPeriod::SCREENS)[$view->screen] ?? null;",
        new="        ])[$view->screen] ?? null;",
        test_file=TEST,
        filter='test_the_generic_apply_endpoint_returns_a_report_view_to_its_own_screen',
    ),
    Mutation(
        name='ANA002e/M9 a vocabulary entry is removed',
        path=VOCABULARY,
        old="        'report-top-five' => ['ss_period', 'ss_from', 'ss_to'],\n",
        new='',
        test_file=TEST,
        filter='test_every_report_screen_is_declared_in_the_vocabulary_the_policy_and_the_route_map',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
