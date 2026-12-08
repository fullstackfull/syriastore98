#!/usr/bin/env python3
"""
MUTATION PROOF for the `PlanController::destroy()` identifier parse (`P06-02`, 2026-12-01).

The repair is four lines in one handler, so each of them is reverted separately rather than all at
once: a run that only deletes the whole block cannot tell which assertion is doing the work, and
this project has twice shipped a repair where one half was inert.

THE INTERESTING ONE IS `(int) $id`. It is the repair a reader would reach for, it is NOT equivalent
to `filter_var`, and the difference is the whole defect: `(int) '5.0'` and `(int) '05'` are both 5,
so a cast NORMALISES the two spellings that deleted the wrong plan instead of refusing them, and
the handler then does exactly what it did before the repair while looking repaired.

ONE MUTATION IS A DECLARED SURVIVOR, measured rather than assumed. Dropping `|| $planId <= 0`
leaves `'0'` and `'-<id>'` reaching `Plan::find()`, which answers null for both, so the handler
returns the SAME "Something went wrong" by its own null branch -- no assertion about the handler's
answer can tell the two versions apart. The clause stays because
`DeletePlanExecutor::execute()` refuses `<= 0` as `REASON_MALFORMED` and the two paths are pinned
to agree on what an identifier is; it is recorded here as an output-equivalent redundancy so that
the day it stops being equivalent, the harness says so instead of passing.

Run from the repository root:
    python3 tests/Support/bin/mutate-p0602-plan-delete-identifier.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/PlanController.php'
TEST = 'tests/Feature/Saas/PlanDeletionIdentifierTest.php'

GUARD = """        if ($planId === false || $planId <= 0) {
            return redirect()->back()->with('error',__('Something went wrong'));
        }
"""

MUTATIONS = [
    Mutation(
        name='the parse is removed entirely and $id goes to the engine again',
        path=CONTROLLER,
        old="        $planId = filter_var($id, FILTER_VALIDATE_INT);\n",
        new="        $planId = $id;\n",
        test_file=TEST,
        filter='test_a_non_integer_identifier_cannot_delete_a_plan',
    ),
    Mutation(
        name='the parse becomes a CAST, which normalises instead of refusing',
        path=CONTROLLER,
        old="        $planId = filter_var($id, FILTER_VALIDATE_INT);\n",
        new="        $planId = (int) $id;\n",
        test_file=TEST,
        filter='test_a_non_integer_identifier_cannot_delete_a_plan',
    ),
    Mutation(
        name='the cast also passes the leading-zero spelling through',
        path=CONTROLLER,
        old="        $planId = filter_var($id, FILTER_VALIDATE_INT);\n",
        new="        $planId = (int) $id;\n",
        test_file=TEST,
        filter='test_a_leading_zero_identifier_cannot_delete_a_plan',
    ),
    Mutation(
        name='the cast diverges from the executor on both spellings',
        path=CONTROLLER,
        old="        $planId = filter_var($id, FILTER_VALIDATE_INT);\n",
        new="        $planId = (int) $id;\n",
        test_file=TEST,
        filter='test_the_handler_and_the_executor_refuse_the_same_identifiers',
    ),
    Mutation(
        name='the refusal is dropped, so a malformed id falls through to the queries',
        path=CONTROLLER,
        old=GUARD,
        new="",
        test_file=TEST,
        filter='test_a_malformed_identifier_is_refused_before_any_query_runs',
    ),
    Mutation(
        name='the null guard goes back to dereferencing the model',
        path=CONTROLLER,
        old="        if($plan !== null)\n",
        new="        if($plan->id == $planId)\n",
        test_file=TEST,
        filter='test_an_identifier_no_plan_carries_is_refused_rather_than_fatal',
    ),
    Mutation(
        name='the subscriber refusal is moved behind the plan lookup',
        path=CONTROLLER,
        old="        $userPlan = User::where('plan_id' , $planId)->first();\n",
        new="        $userPlan = null;\n",
        test_file=TEST,
        filter='test_the_subscriber_refusal_still_wins_for_a_real_plan',
    ),
    Mutation(
        name='DECLARED EQUIVALENT: the <= 0 clause, which Plan::find() answers null for anyway',
        path=CONTROLLER,
        old="        if ($planId === false || $planId <= 0) {\n",
        new="        if ($planId === false) {\n",
        test_file=TEST,
        filter='test_the_handler_and_the_executor_refuse_the_same_identifiers',
        expected='survives',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
