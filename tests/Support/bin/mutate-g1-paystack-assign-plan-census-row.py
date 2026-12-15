#!/usr/bin/env python3
"""
MUTATION PROOF that moving Paystack's row from MULTI_CALL_METHODS to REPAIRED guards BOTH
directions, which a bare deletion of the row would not have done.

WHY THIS EXISTS. `AssignPlanCallSiteCensusTest` declared
`PaystackPaymentController::getPaymentStatus()` as a two-call method, and `GAP-442` left it holding
one: the inline replay-repair branch that re-granted on a spent reference was replaced by a
delegation to `GuardsPlanActivation::refusePlanActivationReplay()`, which refuses. The census's own
failure message says a declaration that outlived its site should be deleted -- and deleting it is
exactly half a fix. `test_every_method_that_assigns_a_plan_twice_is_declared_and_safe` compares a
SET, so it can only notice a call ARRIVING; nothing in that comparison notices the last grant
LEAVING, and a plan purchase that activates nothing is the opposite defect rather than a safer one.

So the row was moved to `REPAIRED`, whose `assertArrayHasKey` is the only guard on that direction.
These two mutations are the proof that the move is substantive:

  1. the grant is removed    -> REPAIRED must catch   (the direction a bare deletion would lose)
  2. a second grant is added -> the set comparison must catch (the direction that already worked)

Mutation 1 keeps `$assignPlan` an array so the file stays valid PHP and the failure is the census's,
not a parse error -- a mutation that cannot be parsed proves nothing about what the test can see.

Run from the repository root:
  python3 tests/Support/bin/mutate-g1-paystack-assign-plan-census-row.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/PaystackPaymentController.php'
TEST = 'tests/Unit/Saas/AssignPlanCallSiteCensusTest.php'

GRANT = '                    $assignPlan = $user->assignPlan($plan->id);'

REPAIRED_CASE = 'test_every_repaired_site_still_assigns_the_plan_exactly_once'
SET_CASE = 'test_every_method_that_assigns_a_plan_twice_is_declared_and_safe'

MUTATIONS = [
    Mutation(
        name='the LAST grant leaves getPaymentStatus() (a purchase that activates nothing)',
        path=CONTROLLER,
        old=GRANT,
        new="                    $assignPlan = ['is_success' => true];",
        test_file=TEST,
        filter=REPAIRED_CASE,
    ),
    Mutation(
        name='a SECOND grant returns to getPaymentStatus() (the J28 double period)',
        path=CONTROLLER,
        old=GRANT,
        new=GRANT + '\n                    $user->assignPlan($plan->id);',
        test_file=TEST,
        filter=SET_CASE,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
