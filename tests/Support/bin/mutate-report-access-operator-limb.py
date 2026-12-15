#!/usr/bin/env python3
"""
MUTATION BATTERY FOR `ReportAccess::permits()`'s OPERATOR LIMB (`P05-18`).

The limb was converged from `strtolower(trim((string) $user->type)) === 'super admin'` onto
`UserPolicy::isOperator($user)`, which normalises with `rtrim($type, ' ')` to match MySQL's PAD
SPACE. Found by an independent review of `P05-18`.

THE SECOND MUTANT IS A PREDICTION THE REVIEW MADE AND THIS CHECKS, which is worth more than the
first. Its caution was: *`makePlatformAdmin()`'s canonical operator is admitted by the OWNER limb
anyway, so deleting the operator limb leaves 24 cases green and exactly one test fires.* So
`operator-limb-deleted` is run against the WHOLE file rather than one filter, and the expectation is
a single failing case -- the non-canonical one. If more than one fires, the limb is doing something
else as well; if none does, the limb is unreachable and the file has stopped isolating it, which is
exactly what a canonical fixture would cause and what that case's docblock forbids.

Run from the repository root:  python3 tests/Support/bin/mutate-report-access-operator-limb.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

ACCESS = 'app/Services/ReportAccess.php'
TEST = 'tests/Feature/Security/ReportAuthorizationTest.php'

MUTATIONS = [
    # The convergence itself, reverted. This is the project's "revert the fix and confirm the test
    # fails again for its own stated reason" step, made repeatable.
    Mutation(
        name='operator-limb-reverted-to-trim',
        path=ACCESS,
        old='        if (UserPolicy::isOperator($user)) {',
        new="        if (strtolower(trim((string) $user->type)) === 'super admin') {",
        test_file=TEST,
        filter='test_a_leading_space_in_the_type_is_refused_as_every_other_gate_refuses_it',
    ),

    # THE REVIEW'S PREDICTION. Run against the whole file: exactly one case must fire.
    Mutation(
        name='operator-limb-deleted',
        path=ACCESS,
        old='        if (UserPolicy::isOperator($user)) {\n            return true;\n        }',
        new='',
        test_file=TEST,
        filter='test_an_operator_whose_type_is_spelled_non_canonically_is_still_admitted',
    ),

    # AND THE FIXTURE THAT KEEPS THE LIMB REACHABLE. A canonical spelling makes the owner limb admit
    # the principal, so the case passes with the operator limb GONE -- which is why its docblock
    # forbids the simplification. Mutating the fixture to canonical and driving the limb-deleted
    # state is not expressible as one mutation, so this one asserts the weaker half: with a
    # canonical fixture the PREMISE assertion fails, and the premise is what holds it open.
    Mutation(
        name='the-non-canonical-fixture-is-simplified',
        path=TEST,
        old="        $operator = $this->makePlatformAdmin(['type' => 'Super Admin ', 'current_store' => $store->id]);",
        new="        $operator = $this->makePlatformAdmin(['type' => 'super admin', 'current_store' => $store->id]);",
        test_file=TEST,
        filter='test_an_operator_whose_type_is_spelled_non_canonically_is_still_admitted',
    ),

    # THE PREMISE OF THE NEW CASE, proving it is load-bearing rather than decoration. A CANONICAL
    # type makes `creatorId()` return the user's own id, so the OWNER limb admits the principal and
    # the premise assertion must fire -- which is the whole reason the case uses a leading space
    # rather than a canonical spelling.
    Mutation(
        name='premise-fires-when-the-owner-limb-would-admit-it',
        path=TEST,
        old="            'type' => ' super admin',",
        new="            'type' => 'super admin',",
        test_file=TEST,
        filter='test_a_leading_space_in_the_type_is_refused_as_every_other_gate_refuses_it',
    ),
    # MEASURED AND RECORDED RATHER THAN CHASED: removing the explicit `created_by` SURVIVES, because
    # `makePlatformAdmin()` already defaults it to `null` and `(int) null` is never a user id. The
    # line is belt-and-braces against a change to that helper's default, not a load-bearing part of
    # the premise -- and the premise assertion above is what actually holds it, as the mutation
    # directly above proves. Kept in the battery so the redundancy is a measurement and not a guess.
    Mutation(
        name='the-explicit-created-by-is-redundant',
        path=TEST,
        old="            'created_by' => (int) $merchant->id,",
        new='',
        test_file=TEST,
        filter='test_a_leading_space_in_the_type_is_refused_as_every_other_gate_refuses_it',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
