#!/usr/bin/env python3
"""
`IAM-001` — MUTATIONS FOR FINE-GRAINED OPERATOR (SUPER ADMIN STAFF) PERMISSIONS, THE IMPLEMENTATION.

THE SIBLING FILE IS NOT THIS ONE AND MUST NOT BE REPLACED BY IT. `mutate-iam001.py` holds five
mutations against `OperatorStaffPermissionGranularityTest`, which MEASURED the gap: that operator
access was all-or-nothing, and that a merchant holding every Laratrust permission was still refused
every operator route. Those mutations are still live and still meaningful — the measurement they
guard remains true, because this feature changes nothing for a principal with no delegation row.
This file is the implementation's own roster and was very nearly written OVER that one; the lane
rule it would have broken ("do not delete any existing test or safeguard") is the reason the name
carries a suffix.

Seventeen one-change mutations, each applied alone, run, and reverted. A control that cannot fail
is not a control, and this slice's control is unusual in one way that makes mutation testing more
than a formality: ITS SAFE STATE AND ITS DANGEROUS STATE ARE BOTH "nothing happens". The gate is
inert for every principal that exists on a stock install, so a gate that does nothing at all passes
most of a suite -- and the refusals it owes a scoped operator are owed to a principal no other test
in the repository creates.

The mutations therefore attack both directions, which is the split worth reading:

  1-4.   THE GATE DECIDES SOMETHING. (1) admits a scoped operator whatever they hold -- the whole
         feature reduced to a list. (2) is the OPPOSITE failure and the one `PHASE-06-IAM-FAMILY.md`
         §3 refused to build for: making "no delegation row" mean DENY is a LOCKOUT, and it is why
         the premise test asserts inertness in both directions rather than asserting a pass.
  3-4.   THE REFUSAL IS DISTINGUISHABLE. (3) drops the capability name, leaving a refusal no test
         could tell from `PlanModuleCheck`'s -- CLAUDE.md measured three refusals translating to
         the same 18 bytes. (4) answers 401, which forces a logout in the shipped Flutter app.
  5.     A DECLARED SURVIVOR, and it is here because the honest record is more useful than a
         flattering one: reading the DEFAULT guard instead of `web` cannot be caught by this suite,
         because `actingAs()` makes `web` the default. The reasoning is beside it.
  6-12.  THE WRITER REFUSES WHAT IT CLAIMS TO REFUSE. (6) is the escalation-by-deletion this
         design exists to prevent: making `revoke()` DELETE the row hands the member every
         capability, because an absent row means FULL OPERATOR. (7)-(10) remove the four named
         refusals one at a time. (11) drops the second sanitising pass, so a hand-edited row's
         `platform.staff` reaches the gate. (12) attributes a withdrawal to the wrong actor --
         the row count is unchanged, so only an actor assertion sees it.
  13-15, 19. THE SCREEN'S OWN DOOR, and the one place this run changed what the slice claims.
         (14) removes the `isFullOperator()` clause, which is the clause beyond the usual operator
         copy and the one that stops the screen being permanent self-escalation. (15) was written
         to restore the measured `GAP-307` shape and SURVIVED: the screen's second clause carries
         its own `instanceof User`, inside `OperatorDelegations::isFullOperator()`, so neither copy
         alone is load-bearing. (19) makes BOTH clauses class-blind and is caught -- which is the
         assertion the roster could not make before the survivor was investigated.
  15.    THE CLASSIFICATION IS LOAD-BEARING. Declaring the handler-gated `PlanController@destroy`
         door `SHARED` is the one-word edit that reopens `IAM-003` §4.1a's finding for a scoped
         operator, and it is invisible to any census that reads the operator ROUTE set.
  16-17. THE VOCABULARY. (16) offers `platform.staff` on the form. (17) stops ordering the
         sanitised answer, so the same set stores two different JSON strings and the audit trail
         reports changes nobody made -- which is not hypothetical: the real `support_agent`
         template was written out of order and (17)'s test caught it.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

GATE = 'app/Http/Middleware/OperatorCapabilityGate.php'
SERVICE = 'app/Support/Iam/OperatorDelegations.php'
VOCAB = 'app/Support/Iam/OperatorCapabilities.php'
MAP = 'app/Support/Iam/OperatorCapabilityMap.php'
CONTROLLER = 'app/Http/Controllers/OperatorStaffController.php'
TEST = 'tests/Feature/Security/OperatorCapabilityDelegationTest.php'
VOCAB_TEST = 'tests/Unit/Iam/OperatorCapabilityVocabularyTest.php'

MUTATIONS = [
    Mutation(
        name='1. the gate admits a scoped operator whatever they hold',
        path=GATE,
        old='        if ($required !== OperatorCapabilityMap::DENY && $delegation->permits($required)) {',
        new='        if (true || ($required !== OperatorCapabilityMap::DENY && $delegation->permits($required))) {',
        test_file=TEST,
        filter='test_the_example_the_requirement_says_cannot_be_expressed_now_can_be',
    ),
    Mutation(
        name='2. no delegation row means DENY instead of FULL OPERATOR (the lockout)',
        path=GATE,
        old="""        if ($delegation === null) {
            return $next($request);
        }""",
        new="""        if ($delegation === null) {
            return $this->refuse($request, OperatorCapabilityMap::DENY);
        }""",
        test_file=TEST,
        filter='test_premise_the_gate_is_inert_for_every_principal_that_exists_on_a_stock_install',
    ),
    Mutation(
        name='3. the refusal stops naming the missing capability',
        path=GATE,
        old="""            : __('Your delegated platform access does not include :capability.', [
                'capability' => __(OperatorCapabilities::labelKey($required)),
            ]);""",
        new="""            : __('This screen is not part of your delegated platform access.');""",
        test_file=TEST,
        filter='test_the_refusal_names_the_capability_that_was_missing',
    ),
    Mutation(
        name='4. a JSON caller is refused with 401 (the shipped app force-logs-out)',
        path=GATE,
        old='            ], 403);',
        new='            ], 401);',
        test_file=TEST,
        filter='test_a_json_caller_is_refused_with_403_and_not_401',
    ),
    Mutation(
        name='5. the gate reads the DEFAULT guard instead of `web`',
        path=GATE,
        old="        $principal = auth('web')->user();",
        new='        $principal = auth()->user();',
        test_file=TEST,
        filter='test_premise_the_gate_is_inert_for_every_principal_that_exists_on_a_stock_install',
        # DELIBERATELY EQUIVALENT UNDER TEST, AND THE REASON IS THE POINT. `actingAs()` and
        # `Auth::setUser()` both make `web` the DEFAULT guard, so no test in this repository can
        # distinguish the two spellings -- the difference only appears in a request where
        # `CustomAuth` has set the default to `customers` or `deliveryboy`, which is a shopper's or
        # a driver's token and never a scoped operator's. Recorded as a survivor rather than
        # removed, because the explicit guard is still the correct code (the skill's §2 rule) and
        # somebody re-reading this list should know the suite does not hold that line.
        expected='survives',
    ),
    Mutation(
        name='6. revoke() DELETES the row (escalation by deletion)',
        path=SERVICE,
        old="""        DB::table(self::TABLE)->where('user_id', (int) $target->id)->update([
            'revoked_at' => now(),
            'revoked_by' => (int) $actor->id,
            'updated_at' => now(),
        ]);

        AuditLog::record(
            self::AUDIT_REVOKED,
            $target,
            ['capabilities' => $existing->capabilities],
            ['capabilities' => []],
            $actor instanceof User ? $actor : null,
        );

        return self::forUserId((int) $target->id);""",
        # THE WHOLE TAIL, so the mutation is caught by an ASSERTION rather than by a TypeError.
        # Deleting the row alone makes the method's own `return self::forUserId(...)` hand back
        # `null` against a non-nullable return type, and a test that fails on a TypeError has not
        # measured the behaviour -- it has measured the signature.
        new="""        DB::table(self::TABLE)->where('user_id', (int) $target->id)->delete();

        AuditLog::record(
            self::AUDIT_REVOKED,
            $target,
            ['capabilities' => $existing->capabilities],
            ['capabilities' => []],
            $actor instanceof User ? $actor : null,
        );

        return $existing;""",
        test_file=TEST,
        filter='test_withdrawing_a_delegation_refuses_everything_rather_than_granting_everything',
    ),
    Mutation(
        name='7. delegating `platform.staff` is no longer refused',
        path=SERVICE,
        old='        if (in_array(OperatorCapabilities::PLATFORM_STAFF, $requested, true)) {',
        new='        if (false && in_array(OperatorCapabilities::PLATFORM_STAFF, $requested, true)) {',
        test_file=TEST,
        filter='test_managing_operator_staff_cannot_be_delegated',
    ),
    Mutation(
        name='8. a scoped operator may write delegations (self-escalation)',
        path=SERVICE,
        old='        if (self::forUserId((int) $actor->id) !== null) {',
        new='        if (false && self::forUserId((int) $actor->id) !== null) {',
        test_file=TEST,
        filter='test_a_scoped_operator_cannot_delegate_anything',
    ),
    Mutation(
        name='9. an operator may delegate to themselves',
        path=SERVICE,
        old='        if ((int) $target->id === (int) $actor->id) {',
        new='        if (false && (int) $target->id === (int) $actor->id) {',
        test_file=TEST,
        filter='test_an_operator_cannot_delegate_to_themselves',
    ),
    Mutation(
        name='10. the delegation target need not be an operator (a merchant is given platform access)',
        path=SERVICE,
        old='        if (! $target instanceof User || ! UserPolicy::isOperator($target)) {',
        new='        if (! $target instanceof User) {',
        test_file=TEST,
        filter='test_a_merchant_cannot_be_given_platform_capabilities',
    ),
    Mutation(
        name='11. a delegation must state why -- the clause removed',
        path=SERVICE,
        old="""        if ($note === '') {""",
        new="""        if (false && $note === '') {""",
        test_file=TEST,
        filter='test_a_delegation_must_state_a_reason',
    ),
    Mutation(
        name='12. the second sanitising pass is dropped (a hand-written row is honoured)',
        path=SERVICE,
        old='            capabilities: OperatorCapabilities::sanitise(is_array($stored) ? $stored : []),',
        new="            capabilities: is_array($stored) ? array_values(array_filter($stored, 'is_string')) : [],",
        test_file=TEST,
        filter='test_a_hand_written_row_naming_the_staff_capability_grants_nothing',
    ),
    Mutation(
        name='13. a withdrawal is attributed to the member instead of the actor who withdrew it',
        path=SERVICE,
        old="""        AuditLog::record(
            self::AUDIT_REVOKED,
            $target,
            ['capabilities' => $existing->capabilities],
            ['capabilities' => []],
            $actor instanceof User ? $actor : null,
        );""",
        new="""        AuditLog::record(
            self::AUDIT_REVOKED,
            $target,
            ['capabilities' => $existing->capabilities],
            ['capabilities' => []],
            $target,
        );""",
        test_file=TEST,
        filter='test_every_delegation_transition_reaches_the_central_audit_log',
    ),
    Mutation(
        name='14. the staff screen drops its `isFullOperator()` clause (permanent self-escalation)',
        path=CONTROLLER,
        old="""        if (! OperatorDelegations::isFullOperator($user)) {
            abort(403, __('Permission denied.'));
        }""",
        new="""        if (false && ! OperatorDelegations::isFullOperator($user)) {
            abort(403, __('Permission denied.'));
        }""",
        test_file=TEST,
        filter='test_every_handler_refuses_a_scoped_operator_and_admits_a_full_one',
    ),
    Mutation(
        name='15. the staff screen drops `instanceof User` from its FIRST clause only',
        path=CONTROLLER,
        old='        if (! $user instanceof User || ! UserPolicy::isOperator($user)) {',
        new='        if (! UserPolicy::isOperator($user)) {',
        test_file=TEST,
        filter='test_every_handler_refuses_a_non_operator_with_the_route_gate_removed',
        # A REAL SURVIVOR ON THE FIRST RUN, AND THE INVESTIGATION IS THE VALUE. The expectation was
        # CAUGHT: this is the measured `GAP-307` shape, and `UserPolicy::isOperator()` is untyped,
        # so a `Customer` row typed `super admin` satisfies it. It survived because the screen's
        # SECOND clause, `OperatorDelegations::isFullOperator()`, carries its own `instanceof User`
        # -- a class check in the shared predicate rather than only at the door. So the door is
        # class-safe twice over, and neither copy alone is load-bearing.
        #
        # Kept as a declared survivor rather than deleted, because the next person to "simplify"
        # `isFullOperator()` needs to find this note, and mutation 19 is the half that proves the
        # PAIR is doing the work: with both copies class-blind the Customer walks in and the test
        # goes red.
        expected='survives',
    ),
    Mutation(
        name='19. the staff screen is class-blind in BOTH clauses (a Customer manages operator staff)',
        path=CONTROLLER,
        old="""        if (! $user instanceof User || ! UserPolicy::isOperator($user)) {
            abort(403, __('Permission denied.'));
        }

        if (! OperatorDelegations::isFullOperator($user)) {
            abort(403, __('Permission denied.'));
        }""",
        new="""        if (! UserPolicy::isOperator($user)) {
            abort(403, __('Permission denied.'));
        }

        if (OperatorDelegations::for($user) !== null) {
            abort(403, __('Permission denied.'));
        }""",
        test_file=TEST,
        filter='test_every_handler_refuses_a_non_operator_with_the_route_gate_removed',
    ),
    Mutation(
        name='16. the handler-gated plan-deletion door is declared SHARED',
        path=MAP,
        old="        'App\\Http\\Controllers\\PlanController@destroy' => OperatorCapabilities::PLATFORM_BILLING,",
        new="        'App\\Http\\Controllers\\PlanController@destroy' => self::SHARED,",
        test_file=TEST,
        filter='test_the_handler_gated_plan_deletion_door_is_confined_by_capability',
    ),
    Mutation(
        name='17. `platform.staff` is offered on the delegation form',
        path=VOCAB,
        old="""    public const GRANTABLE = [
        self::PLATFORM_STORES,""",
        new="""    public const GRANTABLE = [
        self::PLATFORM_STAFF,
        self::PLATFORM_STORES,""",
        test_file=VOCAB_TEST,
        filter='test_managing_operator_staff_is_a_capability_that_cannot_be_granted',
    ),
    Mutation(
        name='18. sanitise() answers in the caller\'s order instead of GRANTABLE\'s',
        path=VOCAB,
        old="""        $kept = [];

        foreach (self::GRANTABLE as $capability) {
            if (isset($wanted[$capability])) {
                $kept[] = $capability;
            }
        }""",
        new="""        $kept = [];

        foreach (array_keys($wanted) as $capability) {
            if (self::isGrantable($capability)) {
                $kept[] = $capability;
            }
        }""",
        test_file=VOCAB_TEST,
        filter='test_sanitising_drops_what_cannot_be_granted_and_orders_what_can',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
