#!/usr/bin/env python3
"""
`P05-18` GAP (b)(2) -- MUTATIONS OVER THE HANDLER-DEPTH MEASUREMENT.

`PlatformAnalyticsHandlerDepthTest` makes a claim of a kind that is unusually easy to get wrong:
it asserts what a handler does NOT do. A test that pins an absence passes when the thing it drives
is not reached at all, so each of its three load-bearing claims gets a mutant that stages the event
the claim says it would see.

FIVE MUTANTS, AND WHAT EACH ONE STAGES:

  N1  a handler-level check added to `export()`      -> the five-principal direct call must go red.
                                                        THIS IS THE MUTANT THE FILE EXISTS FOR, and
                                                        not because the check would be WRONG in the
                                                        abstract: an independent review established
                                                        that `/platform/analytics` is kept
                                                        single-defence ON PURPOSE, as the live probe
                                                        for `PlatformOperatorOnly`'s `instanceof`
                                                        clause, and
                                                        `measure-p0518-handler-check-masks-the-probe.py`
                                                        measures the check BLINDING that probe. So
                                                        this mutant stages the regression, and the
                                                        red is what stops it landing unnoticed.
  N2  a handler-level check added to `index()`       -> the screen leg must go red, for the same
                                                        reason and on the other action.
  N3  `PlatformOperatorOnly` dropped from the screen -> the route-middleware limb. With N1/N2
      route                                             unmutated there is then NOTHING on that
                                                        route, which is the whole point of the row.
  N4  `platform/analytics` declared a SECOND time    -> the slot-winner limb. CLAUDE.md records
      with no gate                                      the later declaration winning the slot and
                                                        silently dropping the earlier middleware.
                                                        THIS MUTANT ALREADY EARNED ITS KEEP: it
                                                        SURVIVED the first form of that limb, which
                                                        was a count of declarations, because
                                                        `RouteCollection` assigns into one key per
                                                        method+uri and a count there can never
                                                        exceed 1. The limb was rewritten to assert
                                                        the WINNER's action and gate.
  N5  the anonymous pass-through turned into a 403   -> the composition probe. Declared as CAUGHT
                                                        because the probe asserts the pass-through,
                                                        and a red there is the signal to go and
                                                        check that a signed-out visitor still gets
                                                        the sign-in redirect rather than a dead end.

WHAT IS NOT MUTATED, AND WHY IT IS SAID HERE. There is no mutant for "the figures are empty", which
would be the way to make the currency assertions pass vacuously, because the operator leg of that
same case is the premise against it: it runs first, through the identical code path, and asserts
both currencies. A mutant emptying the figures would redden the premise leg and the four legs it
protects together, which measures nothing the premise does not already assert on every run.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Feature/Platform/PlatformAnalyticsHandlerDepthTest.php'
CONTROLLER = 'app/Http/Controllers/PlatformAnalyticsController.php'
MIDDLEWARE = 'app/Http/Middleware/PlatformOperatorOnly.php'
ROUTES = 'routes/web.php'

EXPORT_LEG = 'test_the_export_handler_serves_cross_tenant_money_to_every_principal_including_none'
SCREEN_LEG = 'test_the_screen_handler_reads_every_tenant_for_a_merchant_called_directly'
MIDDLEWARE_LEG = 'test_the_route_level_control_is_auth_and_the_operator_gate'
WINNER_LEG = 'test_the_route_that_wins_each_uri_slot_is_the_gated_action'
COMPOSITION_LEG = 'test_the_operator_gate_alone_admits_an_anonymous_caller_and_defers_to_auth'

REFUSAL = (
    "        if (! (auth()->user() instanceof \\App\\Models\\User)\n"
    "            || ! \\App\\Policies\\UserPolicy::isOperator(auth()->user())) {\n"
    "            abort(403, __('Permission denied.'));\n"
    "        }\n\n"
)

MUTATIONS = [
    Mutation(
        name='N1 a handler-level check is added to export()',
        path=CONTROLLER,
        old="    public function export(Request $request)\n    {\n",
        new="    public function export(Request $request)\n    {\n" + REFUSAL,
        test_file=TEST,
        filter=EXPORT_LEG,
    ),
    Mutation(
        name='N2 a handler-level check is added to index()',
        path=CONTROLLER,
        old="    public function index(Request $request)\n    {\n",
        new="    public function index(Request $request)\n    {\n" + REFUSAL,
        test_file=TEST,
        filter=SCREEN_LEG,
    ),
    Mutation(
        name='N3 the operator gate is dropped from the screen route',
        path=ROUTES,
        old="    Route::get('platform/analytics', [\\App\\Http\\Controllers\\PlatformAnalyticsController::class, 'index'])\n"
            "        ->middleware(\\App\\Http\\Middleware\\PlatformOperatorOnly::class)\n",
        new="    Route::get('platform/analytics', [\\App\\Http\\Controllers\\PlatformAnalyticsController::class, 'index'])\n",
        test_file=TEST,
        filter=MIDDLEWARE_LEG,
    ),
    Mutation(
        name='N4 the screen uri is declared a second time, ungated, further down the file',
        path=ROUTES,
        old="    // P5-8. Same gate as the screen above, for the same reason, across every tenant at once.\n",
        new="    Route::get('platform/analytics', [\\App\\Http\\Controllers\\PlatformAnalyticsController::class, 'index'])->name('platform.analytics.mutant');\n"
            "    // P5-8. Same gate as the screen above, for the same reason, across every tenant at once.\n",
        test_file=TEST,
        filter=WINNER_LEG,
    ),
    Mutation(
        name='N5 the anonymous pass-through is turned into a refusal',
        path=MIDDLEWARE,
        old="        if (! $user) {\n            return $next($request);\n        }",
        new="        if (! $user) {\n            abort(403, __('Permission denied.'));\n        }",
        test_file=TEST,
        filter=COMPOSITION_LEG,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
