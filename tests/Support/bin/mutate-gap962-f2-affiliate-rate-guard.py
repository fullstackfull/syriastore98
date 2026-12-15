#!/usr/bin/env python3
"""
MUTATION PROOF for `GAP-962` (F2) — the guard that turns a silent clamp into a refusal.

The defect this guards is INVISIBLE by construction: on production's `'strict' => false` connection
MySQL clamps 5000 into a `decimal(5,2)` and raises a WARNING, not an error, so a merchant's stored
configuration is rewritten with nothing to see. A test over a control like that is worth exactly as
much as its ability to fail, and three of the five mutations below are aimed at ways the test could
pass while the control did nothing.

  1. THE GUARD STANDS DOWN ENTIRELY. The one-line revert: pass every request through. If any
     refusal case survives this, it was never measuring the guard.

  2. THE REGISTRATION IS REMOVED. A middleware nothing runs is not a control, and this one CANNOT be
     put on the route -- the addon registers its routes from `$this->app->booted()`, after
     routes/web.php is read. So the registration is a separate claim and needs a separate mutation.

  3. THE BOUND IS RESTATED AS A LITERAL. `max:999.99` passes every behavioural case and disagrees
     with the column the moment `ReferralPrecisionSchema::TARGETS` moves -- the duplicated-figure
     hazard CLAUDE.md records eleven times. Only the source-reading case can see it, which is why
     that case exists.

  4. THE SCOPE WIDENS TO EVERY ROUTE. Dropping the `routeIs()` short-circuit makes the guard reach
     every form in the product that posts a `percentage`. That is a DIFFERENT defect from no guard
     and the inertness case must separate them.

  5. THE BOUNDARY IS EXCLUSIVE. `max` -> `lt` refuses 999.99, a value the column holds. Refusing a
     legitimate configuration is its own defect, and the boundary case is the only thing that sees
     it.

Run: `python3 tests/Support/bin/mutate-gap962-f2-affiliate-rate-guard.py` from the repository root,
or `--check` for the anchors and filters alone.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

TEST = 'tests/Feature/Marketing/AffiliateRateRangeGuardTest.php'

GUARD = 'app/Http/Middleware/AffiliateRateRangeGuard.php'
BOOTSTRAP = 'bootstrap/app.php'

MUTATIONS = [
    Mutation(
        name='1. the guard stands down and passes every request through',
        path=GUARD,
        old="""        if (! $request->routeIs(self::GUARDED_ROUTES)) {
            return $next($request);
        }
""",
        new="""        return $next($request);
""",
        test_file=TEST,
        filter='test_a_rate_above_the_column_is_refused_rather_than_clamped',
    ),
    Mutation(
        name='2. the registration is removed, so nothing runs the guard',
        path=BOOTSTRAP,
        old="        $middleware->appendToGroup('web', \\App\\Http\\Middleware\\AffiliateRateRangeGuard::class);\n",
        new='',
        test_file=TEST,
        filter='test_the_guard_is_appended_to_the_web_group',
    ),
    Mutation(
        name='3. the bound is restated as a literal instead of read from the schema',
        path=GUARD,
        old="            $rules[$field] = 'numeric|min:0|max:' . $limit;",
        new="            $rules[$field] = 'numeric|min:0|max:999.99';",
        test_file=TEST,
        filter='test_the_guard_does_not_restate_the_bound_as_a_literal',
    ),
    Mutation(
        name='4. the scope widens to every route that posts a percentage',
        path=GUARD,
        old="        if (! $request->routeIs(self::GUARDED_ROUTES)) {",
        new="        if (false) {",
        test_file=TEST,
        filter='test_it_is_inert_on_every_other_route',
    ),
    Mutation(
        name='5. the boundary becomes exclusive, refusing a value the column holds',
        path=GUARD,
        old="            $rules[$field] = 'numeric|min:0|max:' . $limit;",
        new="            $rules[$field] = 'numeric|min:0|lt:' . $limit;",
        test_file=TEST,
        filter='test_the_largest_value_the_column_holds_is_admitted',
    ),
]

if __name__ == '__main__':
    # `main`, not `run`: it accepts `--check`, which asks whether every anchor and filter is still
    # live without running anything.
    sys.exit(main(MUTATIONS))
