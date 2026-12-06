#!/usr/bin/env python3
"""
`IAM-003` — DOES THE ELIGIBILITY FIGURE'S TEST NOTICE WHEN THE FIGURE STARTS LYING?

The figure is a SECOND expression of an authorization rule, so the mutations that matter are the
ones that make it disagree with the door while still looking reasonable:

  M1  counts operator ACCOUNTS instead of accounts that can approve — the wrong figure that looks
      entirely right, and the one `IAM-001` made possible.
  M2  a revoked delegation keeps its capabilities.
  M3  the enumeration becomes a narrower second reading of `isOperator()`, missing a padded type.
  M4  the quorum floor is dropped, so a configured 1 would make a one-operator platform read ready.
  M5  the requester is no longer subtracted from their own request's approvers.
  M6  the deadlock warning is drawn whatever the figure says.
  M7  the OFF arm stops answering the prerequisite it states.
  M8  the screen is handed a fabricated figure instead of the measured one.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

SERVICE = 'app/Support/Iam/ApprovalEligibility.php'
CONTROLLER = 'app/Http/Controllers/OperatorApprovalController.php'
VIEW = 'resources/views/platform/approvals.blade.php'
TEST = 'tests/Feature/Security/OperatorApprovalEligibilityIsMeasuredTest.php'

MUTATIONS = [
    Mutation(
        name='M1 the figure counts operator accounts instead of approvers',
        path=SERVICE,
        old="        if ($delegation === null) {\n            return true;\n        }\n\n        return $delegation->permits(OperatorCapabilities::PLATFORM_APPROVALS);",
        new="        return true;",
        test_file=TEST,
        filter='test_a_scoped_operator_without_the_approvals_capability_is_neither_counted_nor_admitted',
    ),
    Mutation(
        name='M2 a revoked delegation keeps counting',
        path=SERVICE,
        old="        return $delegation->permits(OperatorCapabilities::PLATFORM_APPROVALS);",
        new="        return in_array(OperatorCapabilities::PLATFORM_APPROVALS, $delegation->capabilities, true);",
        test_file=TEST,
        filter='test_a_revoked_delegation_stops_counting_and_stops_admitting',
    ),
    Mutation(
        name='M3 the enumeration becomes a narrower reading of isOperator()',
        path=SERVICE,
        old="            ->whereRaw('LOWER(type) LIKE ?', ['super admin%'])",
        new="            ->where('type', 'super admin')",
        test_file=TEST,
        filter='test_the_enumeration_matches_is_operator_on_the_padded_type_string',
    ),
    Mutation(
        name='M4 the quorum floor is dropped',
        path=SERVICE,
        old="        return max(2, (int) config('operator_approvals.quorum', 2));",
        new="        return (int) config('operator_approvals.quorum', 1);",
        test_file=TEST,
        filter='test_a_configured_quorum_below_two_is_floored_rather_than_obeyed',
    ),
    Mutation(
        name='M5 the requester is not subtracted from their own approvers',
        path=SERVICE,
        old="        $others = self::approvers()\n            ->reject(static fn (User $user): bool => $requester instanceof User\n                && (int) $user->id === (int) $requester->id)\n            ->count();",
        new="        $others = self::approvers()->count();",
        test_file=TEST,
        filter='test_premise_one_operator_account_cannot_satisfy_the_quorum',
    ),
    Mutation(
        name='M6 the deadlock warning is drawn whatever the figure says',
        path=VIEW,
        old=""":severity="$approvalIsSatisfiable ? 'brand' : 'danger'">""",
        new=""":severity="'danger'">""",
        test_file=TEST,
        filter='test_the_screen_says_a_governed_action_can_complete_once_two_can_approve',
    ),
    Mutation(
        name='M7 the OFF arm stops answering the prerequisite it states',
        path=VIEW,
        old="                    @if ($approvalIsSatisfiable)",
        new="                    @if (true)",
        test_file=TEST,
        filter='test_the_off_arm_says_whether_the_prerequisite_it_states_is_met',
    ),
    Mutation(
        name="M8 the screen is handed a fabricated eligibility figure instead of the measured one",
        path=CONTROLLER,
        old="            'eligibleApprovers' => ApprovalEligibility::count(),",
        new="            'eligibleApprovers' => 99,",
        test_file=TEST,
        filter='test_the_off_arm_says_whether_the_prerequisite_it_states_is_met',
    ),
]

if __name__ == '__main__':
    main(MUTATIONS)
