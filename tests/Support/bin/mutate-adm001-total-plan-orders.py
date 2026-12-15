#!/usr/bin/env python3
"""
`ADM-001` — mutations for the `Total Plan Orders` basis.

The change is a NO-OP ON THE NUMBER: `J48` keeps every purchase whatever its payment status, and a
plan purchase has no cancellation state, so the figure is the same 9 before and after. That makes
the mutations the only way to show the work is load-bearing: each one is a basis somebody could
plausibly apply, and the tests have to notice which rule is in force rather than only what it
returns.

The last one is the half `ADM-001` asks for that no figure can prove: the SCREEN saying what the
card counts. `J48`'s own measurement is why that is not decoration -- on its fixture a different
rule printed a different leader, moved all five positions and made a coupon with seven redemptions
vanish, with nothing on the screen distinguishing that exclusion from "unpaid".

Run from the worktree root:
  python3 tests/Support/bin/mutate-adm001-total-plan-orders.py
"""

import sys

sys.path.insert(0, 'tests/Support/bin')

from mutate import Mutation, run  # noqa: E402

RANKINGS = 'app/Support/Operator/OperatorPlanRankings.php'
MODEL = 'app/Models/PlanOrder.php'
VIEW = 'resources/views/superadmin/dashboard.blade.php'
TEST = 'tests/Feature/Saas/TotalPlanOrdersBasisTest.php'

MUTATIONS = [
    Mutation(
        name='the card is narrowed to SETTLED purchases (the GAP-231 reading J48 overruled)',
        path=RANKINGS,
        old='        return (int) PlanOrder::query()->toBase()->count();',
        new="        return (int) PlanOrder::query()->whereIn('payment_status', ['success', 'succeeded', 'approved', 'Approved'])->toBase()->count();",
        test_file=TEST,
        filter='test_the_card_counts_every_purchase_whatever_its_payment_status',
    ),
    Mutation(
        name='the settled narrowing against the comparison case, which states the size of it',
        path=RANKINGS,
        old='        return (int) PlanOrder::query()->toBase()->count();',
        new="        return (int) PlanOrder::query()->whereIn('payment_status', ['success', 'succeeded', 'approved', 'Approved'])->toBase()->count();",
        test_file=TEST,
        filter='test_a_settled_only_basis_would_understate_the_platforms_sales_by_more_than_half',
    ),
    Mutation(
        name='the card excludes refunded purchases (the other counterpart J48 rejected)',
        path=RANKINGS,
        old='        return (int) PlanOrder::query()->toBase()->count();',
        new="        return (int) PlanOrder::query()->where('is_refund', '!=', 1)->toBase()->count();",
        test_file=TEST,
        filter='test_an_is_refund_basis_would_also_differ_and_is_the_other_rejected_counterpart',
    ),
    Mutation(
        name='the model stops delegating and keeps its own copy of the rule',
        path=MODEL,
        old='        return \\App\\Support\\Operator\\OperatorPlanRankings::totalPlanOrders();',
        new='        return PlanOrder::count();',
        test_file=TEST,
        filter='test_the_model_method_delegates_rather_than_carrying_a_second_copy_of_the_rule',
    ),
    Mutation(
        name='the model grows a payment_status predicate of its own',
        path=MODEL,
        old='        return \\App\\Support\\Operator\\OperatorPlanRankings::totalPlanOrders();',
        new="        return PlanOrder::whereNotNull('payment_status')->count();",
        test_file=TEST,
        filter='test_the_model_method_delegates_rather_than_carrying_a_second_copy_of_the_rule',
    ),
    Mutation(
        name='the SCREEN stops saying what the card counts',
        path=VIEW,
        old="{{ __('Total Plan Orders, Popular Plan and Popular Coupon count every purchase attempt, whatever its payment status. Cancelled purchases are excluded, and a subscription purchase has no cancelled state, so none is excluded today.') }}",
        new="{{ __('Platform subscription figures.') }}",
        test_file=TEST,
        filter='test_the_dashboard_states_this_cards_basis_on_the_screen',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
