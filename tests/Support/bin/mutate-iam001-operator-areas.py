#!/usr/bin/env python3
"""
`IAM-001`: fine-grained areas for Super Admin staff.

THE ASYMMETRY. A control that becomes GENEROUS hands a scoped staff account the whole platform,
including plan withdrawal, subscription refunds and bank-transfer approval -- which is the defect
this slice closes, one account at a time. A control that becomes STRICT locks the platform's own
operator out of their product, which is worse on the day it merges and is why the DEFAULT, not the
feature, is what most of the roster attacks.

MUTATION 1 IS THE ONE THAT MATTERS MOST AND IT IS NOT ABOUT A RESTRICTED ACCOUNT AT ALL: it makes a
missing restriction row mean "deny". Every behavioural case about scoping still passes, because
each one writes a row; only the default cases see it, and they are the cases somebody is tempted to
read as trivial.

MUTATION 4 IS THE INVISIBLE ONE: the middleware stops consulting the predicate. `OperatorAreaAccess`
stays perfect and fully tested, and nothing enforces it -- the disconnected wire, caught only by a
case that drives a real operator screen over HTTP.

MUTATION 6 IS THE SELF-WIDENING ONE AND IT **SURVIVED THE FIRST RUN**, which is the most useful
thing this roster did. Dropping the un-grantable-area clause lets a scoped account holding
`operator-access` rewrite its own areas, and the control becomes decorative -- and every test
stayed GREEN, because the READ path normalised the stored set through `grantable()` and had already
dropped the reserved area before `permits()` was asked. Two guards covering for each other, in this
slice's own code: exactly what CLAUDE.md records as *two guards that make each other untestable are
not twice as safe*. The fix was to make the two answer different questions -- `normalise()` for what
may be STORED, `recognise()` for what is READ BACK, and the reservation in `permits()` as the only
thing that refuses a reserved area -- after which the mutation is CAUGHT. Keeping the mutation on
the roster is what stops that collapsing back.

MUTATION 8 IS THE CORRUPT-ROW DIRECTION: reading an undecodable value as "unrestricted" makes a
damaged row hand an account the whole platform. It is the reflex reading, and it is the wrong one.

Run from the repository root:
  python3 tests/Support/bin/mutate-iam001-operator-areas.py
  python3 tests/Support/bin/mutate-iam001-operator-areas.py --check
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

ACCESS = 'app/Support/Iam/OperatorAreaAccess.php'
AREAS = 'app/Support/Iam/OperatorAreas.php'
MIDDLEWARE = 'app/Http/Middleware/PlatformOperatorOnly.php'
BEHAVIOUR = 'tests/Feature/Iam/OperatorAreaAccessTest.php'
DOORS = 'tests/Feature/Iam/OperatorAccessDoorsTest.php'
CENSUS = 'tests/Feature/Iam/OperatorAreaCensusTest.php'

MUTATIONS = [
    Mutation(
        name='THE DEFAULT INVERTS: an operator with no restriction row is refused everything',
        path=ACCESS,
        old="""        if ($restriction === null) {
            return true;        // unrestricted: today's behaviour, unchanged
        }""",
        new="""        if ($restriction === null) {
            return false;
        }""",
        test_file=BEHAVIOUR,
        filter='test_an_unrestricted_operator_reaches_every_declared_area',
    ),
    Mutation(
        name='GENEROUS: a restricted account reaches every area anyway',
        path=ACCESS,
        old="        return in_array($area, $restriction, true);",
        new="        return true;",
        test_file=BEHAVIOUR,
        filter='test_a_restricted_operator_reaches_only_its_areas',
    ),
    Mutation(
        name='GENEROUS: a non-operator passes the area predicate',
        path=ACCESS,
        old="        if (! $user instanceof User || ! UserPolicy::isOperator($user)) {\n            return false;\n        }\n\n        // Nothing this control governs",
        new="        if (false) {\n            return false;\n        }\n\n        // Nothing this control governs",
        test_file=BEHAVIOUR,
        filter='test_a_non_operator_is_refused_every_area',
    ),
    Mutation(
        name='THE DISCONNECTED WIRE: the middleware stops consulting the area predicate',
        path=MIDDLEWARE,
        old="            if (! \\App\\Support\\Iam\\OperatorAreaAccess::permits($user, \\App\\Support\\Iam\\OperatorAreas::forPath($request->path()))) {",
        new="            if (false) {",
        test_file=DOORS,
        filter='test_a_restricted_operator_opens_its_area_and_is_refused_another',
    ),
    Mutation(
        name='THE GATE OVER-REACHES: an ungoverned path is refused instead of passed through',
        path=ACCESS,
        old="""        if ($area === null) {
            return true;
        }""",
        new="""        if ($area === null) {
            return false;
        }""",
        test_file=BEHAVIOUR,
        filter='test_a_path_with_no_area_is_not_refused',
    ),
    Mutation(
        name='SELF-WIDENING: the un-grantable area becomes grantable by a stored row',
        path=ACCESS,
        old="""        if ($area === OperatorAreas::SELF_GOVERNING) {
            return false;
        }""",
        new="""        if (false) {
            return false;
        }""",
        test_file=BEHAVIOUR,
        filter='test_the_self_governing_area_cannot_be_granted_even_by_a_hand_written_row',
    ),
    Mutation(
        name='THE WRITER OPENS UP: a restricted operator may change anybody\'s areas',
        path=ACCESS,
        old="        if (! $actor instanceof User || ! self::isUnrestrictedOperator($actor)) {\n            return self::REASON_NOT_UNRESTRICTED;\n        }",
        new="        if (false) {\n            return self::REASON_NOT_UNRESTRICTED;\n        }",
        test_file=BEHAVIOUR,
        filter='test_a_restricted_operator_cannot_write_at_all',
    ),
    Mutation(
        name='A CORRUPT ROW WIDENS instead of restricting',
        path=ACCESS,
        old="""        if (! is_array($decoded)) {
            return [];
        }""",
        new="""        if (! is_array($decoded)) {
            return null;
        }""",
        test_file=BEHAVIOUR,
        filter='test_a_row_that_does_not_decode_restricts_rather_than_widens',
    ),
    Mutation(
        name='THE CENSUS GOES BLIND: a path outside platform/ maps to no area',
        path=AREAS,
        old="            return self::SEGMENT_AREAS[$first] ?? null;",
        new="            return null;",
        test_file=CENSUS,
        filter='test_every_operator_gated_route_is_declared',
    ),
    Mutation(
        name='THE PLAN-WITHDRAWAL DOOR REOPENS for a scoped account',
        path=AREAS,
        old="        'plan-disable' => 'plans',",
        new="",
        test_file=DOORS,
        filter='test_a_restricted_operator_cannot_reach_the_plan_withdrawal_route',
    ),
    Mutation(
        name='SELF-RESTRICTION becomes possible, so the last unrestricted operator can vanish',
        path=ACCESS,
        old="""        if ((int) $actor->getKey() === (int) $subject->getKey()) {
            return self::REASON_SELF;
        }""",
        new="""        if (false) {
            return self::REASON_SELF;
        }""",
        test_file=BEHAVIOUR,
        filter='test_an_operator_cannot_restrict_itself',
    ),
    Mutation(
        name='AN UNKNOWN AREA NAME IS STORED, so a typo reads as a granted area',
        path=AREAS,
        old="""        return array_values(array_filter(
            $permitted,
            static fn (string $area): bool => isset($wanted[$area])
        ));""",
        new="""        return array_values(array_keys($wanted));""",
        test_file=BEHAVIOUR,
        filter='test_an_unknown_area_is_not_stored',
    ),
    Mutation(
        name='THE TWO GUARDS COLLAPSE BACK: the read path normalises again',
        path=ACCESS,
        old='        return OperatorAreas::recognise($decoded);',
        new='        return OperatorAreas::normalise($decoded);',
        test_file=BEHAVIOUR,
        filter='test_the_read_path_preserves_a_reserved_area_so_the_reservation_is_observable',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
