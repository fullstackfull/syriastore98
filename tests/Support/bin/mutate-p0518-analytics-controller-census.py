#!/usr/bin/env python3
"""
`P05-18` GAP (b)(1) -- MUTATIONS OVER THE WIDENED ANALYTICS-CONTROLLER CENSUS.

The two cases added to `AnalyticsRouteAuthorizationCensusTest` claim to close one boundary:
*"a new analytics controller declared OUTSIDE `platform/` would be in no census"*. A census is
exactly the kind of test that passes vacuously, so each claim gets a mutant that stages the event
it says it would catch.

SIX MUTANTS, AND WHAT EACH ONE STAGES:

  N1  a declared controller removed from the map        -> the on-disk set no longer equals it
  N2  a SECOND action routed onto the handler-gated     -> the routed/refusal counts disagree; this
      controller, with no refusal of its own               is the event (b)(1) was written about
  N3  the handler's refusal deleted                     -> count 0 against 1 routed action
  N4  the pattern narrowed to the PLURAL `Analytics`    -> `ThemeAnalyticController` leaves the
                                                            subject set; proves the singular
                                                            spelling is load-bearing and not a
                                                            typo
  N5  `ReportPermission` dropped from a merchant route  -> the action-keyed gate limb
  N6  the comment stripper replaced by a raw read       -> see below

N6 IS RECORDED FOR WHAT IT MEASURES RATHER THAN FOR WHAT IT PROVES, and the distinction is worth
writing down. `MerchantPermissions::allowsAny(` occurs THREE times in `ThemeAnalyticController`
and once in its code: the other two are the docblock explaining why the call is there. CLAUDE.md
records eight instances of a census satisfied by prose about the thing it measures. But the
assertion here is an EXACT COUNT against the number of routed actions, not a `contains`, so a raw
read reddens by arithmetic (3 against 1) rather than by catching the prose -- which is a weaker
property than "the stripper saves it from a false pass". The mutant is kept because it pins the
instrument: if somebody rewrites this limb as a `contains`, the stripper becomes the only thing
standing between the census and the comments, and this mutation is where that is written down.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Feature/Security/AnalyticsRouteAuthorizationCensusTest.php'
CONTROLLER = 'app/Http/Controllers/ThemeAnalyticController.php'
ROUTES = 'routes/web.php'

DECLARED = 'test_every_first_party_analytics_controller_is_declared_in_this_census'
GATED = 'test_every_routed_analytics_action_carries_the_gate_its_census_declares'

MUTATIONS = [
    Mutation(
        name='N1 the third controller is removed from the declared map',
        path=TEST,
        old="""        ThemeAnalyticController::class => [
            'kind' => 'handler',
            'gate' => 'MerchantPermissions::allowsAny(',
            'held_by' => 'Tests\\Feature\\Security\\StoreAnalyticsPermissionTest',
        ],
""",
        new='',
        test_file=TEST,
        filter=DECLARED,
    ),
    Mutation(
        name='N2 a second ungated action is routed onto the handler-gated controller',
        path=ROUTES,
        old="    Route::get('themean-alytic', [ThemeAnalyticController::class, 'index'])->name('theme_analytic');",
        new="    Route::get('themean-alytic', [ThemeAnalyticController::class, 'index'])->name('theme_analytic');\n"
            "    Route::get('themean-alytic-chart', [ThemeAnalyticController::class, 'getStoreOrderChart'])->name('theme_analytic_chart_mutant');",
        test_file=TEST,
        filter=GATED,
    ),
    Mutation(
        name='N3 the handler refusal is deleted',
        path=CONTROLLER,
        old="""        if (! \\App\\Services\\MerchantPermissions::allowsAny(
            $user,
            ['Manage Store Analytics', 'Manage Dashboard'],
            $storeId
        )) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
""",
        new='',
        test_file=TEST,
        filter=GATED,
    ),
    Mutation(
        name='N4 the pattern is narrowed to the plural spelling',
        path=TEST,
        old="            if (! str_contains($basename, 'Analytic')) {",
        new="            if (! str_contains($basename, 'Analytics')) {",
        test_file=TEST,
        filter=DECLARED,
    ),
    Mutation(
        name='N5 the report gate is dropped from a merchant analytics route',
        path=ROUTES,
        old="        ->middleware(\\App\\Http\\Middleware\\ReportPermission::class)\n        ->name('analytics.export');",
        new="        ->middleware('xss')\n        ->name('analytics.export');",
        test_file=TEST,
        filter=GATED,
    ),
    Mutation(
        name='N6 the comment stripper is replaced by a raw read',
        path=TEST,
        old="            $source = $this->sourceWithoutComments(str_replace('\\\\', '/', $relative));",
        new="            $source = file_get_contents(dirname(__DIR__, 3) . '/' . str_replace('\\\\', '/', $relative));",
        test_file=TEST,
        filter=GATED,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
