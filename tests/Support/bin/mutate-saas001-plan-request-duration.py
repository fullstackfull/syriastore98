#!/usr/bin/env python3
"""
`SAAS-001` / `H1` — mutations for the plan-request billing-period rule and `GAP-354`'s third site.

Each mutation is a way the rule could be written so that it reads as present and does nothing. The
two that matter are the two halves of the guard: dropping the period check, and dropping the
null-plan check. The third removes the trim, which is the one spelling a reader is most likely to
"simplify" away; the fourth widens the comparison to the engine's case-insensitive reading, which
is the thing `SaasRevenueFigures` does NOT do — so a case-insensitive match here would admit a
period the MRR producer cannot read.

Run from the worktree root:  python3 tests/Support/bin/mutate-saas001-plan-request-duration.py
"""

import sys

sys.path.insert(0, 'tests/Support/bin')

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/PlanRequestController.php'
TEST = 'tests/Feature/Saas/PlanRequestDurationRuleTest.php'

MUTATIONS = [
    Mutation(
        name='the billing-period check is dropped from the guard',
        path=CONTROLLER,
        old="if (!empty($planID) && $plan !== null && $this->periodIsBillable($plan)) {",
        new="if (!empty($planID) && $plan !== null) {",
        test_file=TEST,
        filter='test_an_unapproved_stored_duration_is_not_written_into_plan_requests',
    ),
    Mutation(
        name='the billing-period check is dropped (direct call)',
        path=CONTROLLER,
        old="if (!empty($planID) && $plan !== null && $this->periodIsBillable($plan)) {",
        new="if (!empty($planID) && $plan !== null) {",
        test_file=TEST,
        filter='test_the_handler_refuses_an_unapproved_duration_when_called_directly',
    ),
    Mutation(
        name='the null-plan check is dropped (GAP-354 reopened)',
        path=CONTROLLER,
        old="if (!empty($planID) && $plan !== null && $this->periodIsBillable($plan)) {",
        new="if (!empty($planID) && $this->periodIsBillable($plan)) {",
        test_file=TEST,
        filter='test_a_plan_id_that_names_no_row_is_refused_rather_than_crashing',
    ),
    Mutation(
        name='the period check always answers true',
        path=CONTROLLER,
        old="        return in_array($stored, array_keys(Plan::$arrDuration), true);",
        new="        return true;",
        test_file=TEST,
        filter='test_an_unapproved_stored_duration_is_not_written_into_plan_requests',
    ),
    Mutation(
        name='the period check always answers false (the merchant path is broken)',
        path=CONTROLLER,
        old="        return in_array($stored, array_keys(Plan::$arrDuration), true);",
        new="        return false;",
        test_file=TEST,
        filter='test_every_approved_duration_is_still_recorded_on_a_request',
    ),
    Mutation(
        name="the comparison takes the engine's case-insensitive reading",
        path=CONTROLLER,
        old="        return in_array($stored, array_keys(Plan::$arrDuration), true);",
        new="        return in_array(strtolower($stored), array_map('strtolower', array_keys(Plan::$arrDuration)), true);",
        test_file=TEST,
        filter='test_a_spelling_the_revenue_figure_cannot_read_is_refused_however_the_engine_would_match_it',
    ),
    Mutation(
        name='the stored period is trimmed, diverging from the MRR producer',
        path=CONTROLLER,
        old="        $stored = is_string($plan->duration) ? $plan->duration : '';",
        new="        $stored = is_string($plan->duration) ? trim($plan->duration) : '';",
        test_file=TEST,
        filter='test_a_spelling_the_revenue_figure_cannot_read_is_refused_however_the_engine_would_match_it',
    ),
    Mutation(
        name='the decrypt guard is removed, so an undecryptable id crashes again',
        path=CONTROLLER,
        old="""            try {
                $planID = \\Illuminate\\Support\\Facades\\Crypt::decrypt($plan_id);
            } catch (\\Illuminate\\Contracts\\Encryption\\DecryptException $e) {
                return redirect()->back()->with('error', __('That plan is no longer available.'));
            }""",
        new="            $planID = \\Illuminate\\Support\\Facades\\Crypt::decrypt($plan_id);",
        test_file=TEST,
        filter='test_a_plan_id_that_does_not_decrypt_is_refused_rather_than_crashing',
    ),
]

# ---------------------------------------------------------------------------------------------
# ONE MUTANT WAS MEASURED, FOUND BEHAVIOURALLY EQUIVALENT, AND IS RECORDED HERE RATHER THAN
# CHASED. Replacing the guard's early return with a swallow --
#
#     } catch (DecryptException $e) { $planID = null; }
#
# -- SURVIVED: `Tests: 1 passed (7 assertions)`. That is NOT a hole in the test. `!empty(null)` is
# false, so control reaches the same `$plan === null` arm and emits the same refusal, with the
# same untouched `users.requested_plan`; the only difference is one wasted `Plan::find(null)`.
# The outcomes are identical, so there is nothing for a test to distinguish, and strengthening
# the case to kill it would mean asserting the SHAPE of the handler instead of its behaviour --
# which is how a test starts passing for the wrong reason. The early return is kept because it is
# clearer, not because it is observably different. Measured 2026-12-01.
# ---------------------------------------------------------------------------------------------

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
