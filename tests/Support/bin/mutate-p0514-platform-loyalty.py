#!/usr/bin/env python3
"""
`P05-14` -- MUTATIONS OVER THE OPERATOR'S CROSS-TENANT LOYALTY COUNTERPART.

Six mutations, each of which must redden EXACTLY ONE case of
`tests/Feature/Platform/PlatformLoyaltyPanelTest.php`. The point is not that the panel works -- a
green suite says that -- but that each of the six properties the slice claims is held by an
assertion of its own, rather than by one case that happens to cover several and would keep passing
if any single property were lost.

WHY THESE SIX AND NOT OTHERS. `P05-14`'s own Gap names the two omissions this pair of screens has
really made, three times between them:

  - A FIGURE COMPUTED AND NEVER RENDERED (the campaign breakdown, then `retention`). M3 is that.
  - A FIGURE RENDERED AND NEVER EXPORTED, which `FigureCsv::rows()` does in SILENCE because it
    iterates the LABEL map and skips any figure with no `value` key. M2 is that -- and M2b stages
    the SAME omission against the project's own guard, `FigureExportTest::
    test_the_platform_file_carries_every_figure_the_platform_screen_shows`, rather than against
    this slice's test. That pairing is the point: the claim "the export guard would have caught
    this" is worth nothing until somebody removes the label and watches THAT test redden, because
    the guard reads `breakdownLabels()` and the slice's own case reads it too.

And the one that would ship red rather than wrong:

  - THE EMPTY-SCOPE GUARD. `MetricScope`'s constructor throws on an empty store list, so a platform
    with no store is an HTTP 500 without a branch. M4 is that.

M1 is the property a single-tenant fixture cannot see: that the scope really is every store. M5 and
M6 hold the two sentences §17 requires to travel -- that points are not money, and that the figures
are the log's and not a reconstruction.

M1'S MUTANT IS DELIBERATELY `store()` AND NOT A HARD-CODED ID. `MetricScope::store($storeIds[0])`
is the narrowing a reader would actually write by mistake -- copying the merchant method -- and it
leaves the figure valid for one tenant, so the mutant is a plausible wrong answer rather than an
exception. A mutant that throws would be caught by every case and would prove nothing about which
case holds the property.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

FIGURES = 'app/Support/Metrics/PlatformAnalyticsFigures.php'
CONTROLLER = 'app/Http/Controllers/PlatformAnalyticsController.php'
VIEW = 'resources/views/platform/analytics.blade.php'
TEST = 'tests/Feature/Platform/PlatformLoyaltyPanelTest.php'

# The F3 branch, quoted here as the search string for M7. Built from a list so that this harness
# does not nest PHP's quotes inside a Python block quote.
NOT_INSTALLED_TERNARY = '\n'.join([
    "            $reason = ($figures->notes()['balance_observable'] ?? false) === true",
    "                ? __('No loyalty point movement has been recorded for any store yet, so there is nothing to measure. Movements are recorded from when the log first sees one, and earlier history is not reconstructed.')",
    "                : __('The loyalty points programme is not installed on this platform, so there are no points and no history to show.');",
    '',
])

ONE_SENTENCE_FOR_BOTH = (
    "            $reason = __('No loyalty point movement has been recorded for any store yet, so "
    "there is nothing to measure. Movements are recorded from when the log first sees one, and "
    "earlier history is not reconstructed.');\n"
)

MUTATIONS = [
    Mutation(
        name='M1 the scope narrows to one store',
        path=FIGURES,
        old="""        $figures = (new LoyaltyPointActivity())->for(
            MetricScope::stores($storeIds),""",
        new="""        $figures = (new LoyaltyPointActivity())->for(
            MetricScope::store($storeIds[0]),""",
        test_file=TEST,
        filter='test_the_operator_panel_counts_loyalty_movements_from_every_tenant',
    ),
    Mutation(
        name='M2 the breakdown is dropped from the export label map',
        path=CONTROLLER,
        old="            'loyalty' => __('Loyalty points'),\n",
        new='',
        test_file=TEST,
        filter='test_the_download_the_operator_clicks_carries_the_loyalty_panel',
    ),
    Mutation(
        name="M2b the same omission, measured against the project's OWN export guard",
        path=CONTROLLER,
        old="            'loyalty' => __('Loyalty points'),\n",
        new='',
        test_file='tests/Feature/Analytics/FigureExportTest.php',
        filter='test_the_platform_file_carries_every_figure_the_platform_screen_shows',
    ),
    Mutation(
        name='M3 the panel is removed from the screen',
        path=VIEW,
        old="                <h3 class=\"h5 mb-1\">{{ __('Loyalty points') }}</h3>",
        new="                <h3 class=\"h5 mb-1\">{{ __('Devices') }}</h3>",
        test_file=TEST,
        filter='test_the_operator_screen_renders_the_loyalty_panel',
    ),
    Mutation(
        name='M4 the zero-store branch is removed',
        path=FIGURES,
        old="""        if ($storeIds === []) {
            return [
                'rows' => [],
                'period' => __('not yet available'),
                'hint' => __('No store exists yet, so there is no loyalty programme and nothing to measure.'),
            ];
        }
""",
        new='',
        test_file=TEST,
        filter='test_a_platform_with_no_store_gets_a_reason_rather_than_an_error',
    ),
    Mutation(
        name='M5 the money-refusal sentence is dropped',
        path=FIGURES,
        old="            __('Points are not money here: what a point is worth as a discount is set per store at the moment of an order and is not recorded against the movement, so no money figure is shown.'),\n            __('A discount applied without reducing a balance moves nothing, so it is not counted as points spent.'),",
        new="            __('A discount applied without reducing a balance moves nothing, so it is not counted as points spent.'),",
        test_file=TEST,
        filter='test_the_operator_panel_states_that_no_money_figure_is_available',
    ),
    Mutation(
        # The state BEFORE the independent review's F3: one sentence for both causes of
        # "nothing observed". The not-installed leg must redden, because that sentence names a
        # movement log that is beside the point when no balance column exists to move.
        name='M7 the two no-observation sentences collapse back into one',
        path='app/Support/Metrics/PlatformAnalyticsFigures.php',
        old=NOT_INSTALLED_TERNARY,
        new=ONE_SENTENCE_FOR_BOTH,
        test_file=TEST,
        filter='test_a_platform_whose_programme_is_not_installed_says_so_rather_than_naming_the_log',
    ),
    Mutation(
        name='M6 the awarded figure is replaced by the net',
        path=FIGURES,
        old="                ['label' => __('Points awarded'), 'count' => self::ltr(number_format($figures->pointsAwarded(), 2))],",
        new="                ['label' => __('Points awarded'), 'count' => self::ltr(number_format($figures->netMovement(), 2))],",
        test_file=TEST,
        filter='test_the_operator_panel_counts_loyalty_movements_from_every_tenant',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
