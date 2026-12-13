#!/usr/bin/env python3
"""
`SAAS-005` — mutations for the reactivation-funnel enumeration and its ratchet.

A ratchet has to be mutated on the PRODUCT, not on itself: the question is whether a new door or a
moved funnel would redden it. So each mutation below is a plausible future change to the
application, and the ratchet is asked to notice.

  1. a new route reaches `assignPlan()` and is not declared  (the door the next slice adds)
  2. a declared door stops reaching it                       (the stale half of the equality)
  3. the expiry write moves out of `assignPlan()` into a sibling method of the same file -- the
     census counts PER FILE, so only the second assertion can see this, and that is exactly why
     it is there
  4. a new `is_active` write on a `Store` appears in an undeclared file
  5. the funnel stops restoring (over-limit stores are left off on an upgrade)
  6. the funnel starts DELETING instead of deactivating, which is `EX-011`

Run from the worktree root:
  python3 tests/Support/bin/mutate-saas005-reactivation-funnel.py
"""

import sys

sys.path.insert(0, 'tests/Support/bin')

from mutate import Mutation, run  # noqa: E402

USER = 'app/Models/User.php'
TEST = 'tests/Feature/Saas/ReactivationFunnelTest.php'

MUTATIONS = [
    Mutation(
        name='a new routed handler reaches assignPlan() and is not declared',
        path='app/Http/Controllers/PlanCouponController.php',
        old='    public function applyCoupon(Request $request)\n    {',
        new='    public function applyCoupon(Request $request)\n    {\n        if (false) { auth()->user()->assignPlan(1); }',
        test_file=TEST,
        filter='test_every_route_that_can_reach_the_plan_funnel_is_declared',
    ),
    Mutation(
        name='a declared door stops reaching the funnel (the stale half)',
        path='app/Http/Controllers/PlanRequestController.php',
        old='$assignPlan = $user->assignPlan($plan_request->plan_id, $plan_request->duration);',
        new='$assignPlan = $user->assignPlanner($plan_request->plan_id, $plan_request->duration);',
        test_file=TEST,
        filter='test_every_route_that_can_reach_the_plan_funnel_is_declared',
    ),
    Mutation(
        name='the expiry write moves out of assignPlan() but stays in User.php',
        path=USER,
        old="                $this->plan_expire_date = Carbon::now()->addYears(1)->isoFormat('YYYY-MM-DD');",
        new="                $this->setYearlyExpiry();",
        test_file=TEST,
        filter='test_the_subscription_expiry_column_is_written_only_inside_assign_plan',
    ),
    Mutation(
        name='a new is_active write on a Store appears in an undeclared file',
        path='app/Http/Controllers/PlanController.php',
        old='class PlanController extends Controller\n{',
        new='class PlanController extends Controller\n{\n    private function reviveStores($id) { \\App\\Models\\Store::where(\'created_by\', $id)->update([\'is_active\' => 1]); }\n',
        test_file=TEST,
        filter='test_every_account_is_active_write_is_declared',
    ),
    Mutation(
        name='the funnel stops restoring over-limit stores on an upgrade',
        path=USER,
        old='                    if ($storeCount <= $plan->max_stores) {\n                        $store->is_active = 1;',
        new='                    if ($storeCount <= $plan->max_stores && $store->is_active == 1) {\n                        $store->is_active = 1;',
        test_file=TEST,
        filter='test_a_downgrade_then_an_upgrade_restores_every_store_and_seat_through_the_funnel',
    ),
    Mutation(
        name='the funnel DELETES the over-limit store instead of deactivating it (EX-011)',
        path=USER,
        old='                    } else {\n                        $store->is_active = 0;\n                        $store->save();\n                    }',
        new='                    } else {\n                        $store->delete();\n                    }',
        test_file=TEST,
        filter='test_a_downgrade_then_an_upgrade_restores_every_store_and_seat_through_the_funnel',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
