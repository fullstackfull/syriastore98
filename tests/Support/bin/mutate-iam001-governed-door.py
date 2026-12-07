#!/usr/bin/env python3
"""
`IAM-001` x `IAM-003`: the two-person approval door must not admit an operator the area gate refuses.

THE DEFECT THIS ROSTER GUARDS WAS LATENT, WHICH IS WHY IT NEEDS A ROSTER AT ALL.
`RequiresTwoPersonApproval` is `web` GROUP middleware; `PlatformOperatorOnly`, where `IAM-001`'s
area check lives, is ROUTE middleware. Group middleware runs first, so when the door HOLDS a
request the area check never runs and a restricted operator's plan withdrawal was RECORDED instead
of refused -- measured, one `operator_action_approvals` row. It was not reachable in production only
because `operator_approvals.enforced` defaults to false, i.e. the bypass would have arrived on the
day the owner switched a SECURITY control on. Every case in the guard therefore has to switch
enforcement on itself, and a mutation that quietly disables the control is invisible to anything
that does not.

MUTATION 1 IS THE WHOLE DEFECT, PUT BACK: the door stops asking. It is the disconnected wire again,
one layer along from the mutation of the same shape in `mutate-iam001-operator-areas.py`.

MUTATION 2 IS THE ONE I WROTE FIRST AND GOT WRONG. Deriving the area from the request PATH closes
the disable door and leaves the DELETE door open, because `plan.delete`'s uri is `plan/{plan}` and
its first segment is not in the path vocabulary. The more destructive of the two governed actions
is the one a path-keyed check misses, so this mutation is the measurement that chose
`OperatorAreas::forAction()`.

MUTATION 3 AND MUTATION 4 ARE THE TWO HALVES OF THE SCOPING CONDITION, AND THEY FAIL IN OPPOSITE
DIRECTIONS. Dropping `$restriction !== null` makes the door refuse a MERCHANT with a 403 instead of
the flash the plan-deletion slice declares -- still refused, nothing recorded, but somebody else's
pinned refusal shape changed, which is how I learnt the condition. Inverting it makes the door ask
the area question of exactly the accounts that have no restriction and skip it for the ones that do,
which is the control inverted while every default case stays green.

MUTATION 6 SURVIVED ITS FIRST RUN AND THE RE-POINTING IS THE FINDING, NOT THE FIX. Replacing the
refusal with `return $next($request)` is harmless on `plan-disable`, which carries
`PlatformOperatorOnly` as route middleware and refuses the same account one layer along -- so the
withdrawal case stayed green and the mutant looked equivalent. It is not equivalent on
`plan.delete`, which carries NO `PlatformOperatorOnly` at all: there the pass-through reaches the
handler, whose own operator test admits a restricted operator because they really are a
`super admin`, and the plan is DELETED with no second approval. So the mutant turns a governed
action into an ungoverned one, which is strictly worse than the hole this slice closed, and it is
caught by the deletion case. This is the measurement behind the door failing closed rather than
delegating to the route: "the route would refuse it anyway" is true for one of the two governed
routes and catastrophic for the other.

MUTATION 5 IS THE LOCKOUT DIRECTION. Refusing whatever the area says means no operator can use a
governed action while enforcement is on -- CLAUDE.md names a lockout as a failure this repository
has already paid for once, and the guard must fail on it as loudly as on the generous direction.

MUTATION 7 IS THE VOCABULARY GOING QUIET: drop `plan.delete` from `ACTION_AREAS` and the deletion
door has no area, so a restricted operator can record it again. The census is the second instrument
that sees this, deliberately -- a map with a missing entry is not a code path and no behavioural
case would look for it.

Run from the repository root:
  python3 tests/Support/bin/mutate-iam001-governed-door.py
  python3 tests/Support/bin/mutate-iam001-governed-door.py --check
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

DOOR = 'app/Http/Middleware/RequiresTwoPersonApproval.php'
AREAS = 'app/Support/Iam/OperatorAreas.php'
GUARD = 'tests/Feature/Iam/GovernedDoorDoesNotBypassAreaRestrictionTest.php'
DELETION = 'tests/Feature/Security/OperatorPlanDeletionApprovalTest.php'
CENSUS = 'tests/Feature/Iam/OperatorAreaCensusTest.php'

CONDITION = (
    "if ($restriction !== null && ! OperatorAreaAccess::permits($user, OperatorAreas::forAction($action))) {"
)

MUTATIONS = [
    Mutation(
        name='THE DEFECT RESTORED: the governed door stops asking the area question',
        path=DOOR,
        old=CONDITION,
        new="if (false) {",
        test_file=GUARD,
        filter='test_a_restricted_operator_cannot_record_a_governed_plan_withdrawal',
    ),
    Mutation(
        name='THE AREA IS DERIVED FROM THE PATH, so the DELETE door reopens while disable stays shut',
        path=DOOR,
        old=CONDITION,
        new=(
            "if ($restriction !== null && ! OperatorAreaAccess::permits($user, "
            "OperatorAreas::forPath($request->path()))) {"
        ),
        test_file=GUARD,
        filter='test_a_restricted_operator_cannot_record_a_governed_plan_deletion',
    ),
    Mutation(
        name="THE SCOPING CONDITION GOES: the door answers for a non-operator and changes another slice's refusal",
        path=DOOR,
        old=CONDITION,
        new="if (! OperatorAreaAccess::permits($user, OperatorAreas::forAction($action))) {",
        test_file=DELETION,
        filter='test_a_merchant_is_refused_with_the_handlers_own_message_and_nothing_is_recorded',
    ),
    Mutation(
        name='THE SCOPING CONDITION INVERTS: the area is asked of accounts that have no restriction',
        path=DOOR,
        old=CONDITION,
        new=(
            "if ($restriction === null && ! OperatorAreaAccess::permits($user, "
            "OperatorAreas::forAction($action))) {"
        ),
        test_file=GUARD,
        filter='test_a_restricted_operator_cannot_record_a_governed_plan_withdrawal',
    ),
    Mutation(
        name='THE LOCKOUT: every governed action is refused whatever the area says',
        path=DOOR,
        old=CONDITION,
        new="if ($restriction !== null) {",
        test_file=GUARD,
        filter='test_a_permitted_operator_still_gets_the_governed_ask_recorded',
    ),
    Mutation(
        name='THE REFUSAL PASSES THROUGH: the DELETION becomes ungoverned entirely, not merely unrefused',
        path=DOOR,
        old="            abort(403);\n        }\n\n        $payload = $this->payloadFor($action, $request);",
        new="            return $next($request);\n        }\n\n        $payload = $this->payloadFor($action, $request);",
        test_file=GUARD,
        filter='test_a_restricted_operator_cannot_record_a_governed_plan_deletion',
    ),
    Mutation(
        name='THE VOCABULARY GOES QUIET: the deletion action belongs to no area',
        path=AREAS,
        old="        'plan.delete' => 'plans',",
        new="",
        test_file=GUARD,
        filter='test_a_restricted_operator_cannot_record_a_governed_plan_deletion',
    ),
    Mutation(
        name='THE VOCABULARY GOES QUIET AND THE CENSUS IS THE SECOND INSTRUMENT THAT SEES IT',
        path=AREAS,
        old="        'plan.delete' => 'plans',",
        new="",
        test_file=CENSUS,
        filter='test_a_governed_actions_area_agrees_with_the_path_vocabulary',
    ),
    Mutation(
        name='THE JSON ENVELOPE LOSES ITS STATUS: a 403 becomes a 200 the Flutter app reads as success',
        path=DOOR,
        old="                ], 403);\n            }\n\n            abort(403);",
        new="                ], 200);\n            }\n\n            abort(403);",
        test_file=GUARD,
        filter='test_the_json_refusal_matches_the_area_gates_own_envelope',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
