#!/usr/bin/env python3
"""
THE MUTATION RUN FOR TWO OWNER DECISIONS: `J21` and `P2.5-K-04`.

`J21` — "No — the courier may not declare a return." (owner, 2026-11-30)
`P2.5-K-04` — "Decline §8.1; the grant stays; gate the merchant-identity door." (owner, 2026-11-30)

Both started from a RED run, so these mutations are the project's second check rather than the
first: they put each half of each fix back the way it was, and watch exactly the case that is meant
to notice. One mutation per BEHAVIOUR, and each is a plausible later edit rather than a contrivance —
a "simplify the gate", a "tidy the ordering", a "use the normalised operator helper".

Run from the repository root:  python3 tests/Support/bin/mutate-j21-p25k04.py

THREE DECLARED SURVIVORS OUT OF 33, all three EQUIVALENT MUTANTS rather than test gaps, measured
rather than argued. They are kept in the list so a later reader meets the finding instead of re-deriving
it. A THIRD survivor was a BADLY PLACED MUTATION rather than either -- `P25K04/11` injected its
record after the store lookup, which a refused caller never reaches, so it could only ever have
written on success; it is re-placed inside the refusal branch and is now CAUGHT. A mutation that
proves nothing reads exactly like a test that is watching nothing, which is why that is recorded
here rather than quietly fixed.

  J21/6   `in_array($word, DRIVER_FORBIDDEN, true)` without `wordOf()`.  Driven over 22 candidate
          shapes -- every governed and ungovered word, five case and whitespace variants, `true`,
          `false`, `null`, `0`, `1`, `1.0`, `[]`, `['return']` and a `Stringable` returning
          `'return'` -- and the two expressions DIVERGE ON NONE: `wordOf()` turns a non-string into
          `''`, and `'' !== 'return'` exactly as a strict `in_array` on a non-string is false. So no
          test can catch it, because there is nothing to observe. `wordOf()` is kept for a
          MAINTENANCE property rather than a behavioural one: it is the single normalisation
          `Order::order_status_change()` applies before its own branch chain, so if that ever starts
          trimming or folding case the gate follows the writer instead of drifting from it. That is
          the hazard the whole class exists against, which is why the coupling stays.

  P25K04/8  Removing `Store::class => StorePolicy::class` from `AuthServiceProvider`. Laravel's
          default policy guesser already maps `App\\Models\\Store` to `App\\Policies\\StorePolicy`,
          so `Gate::getPolicyFor(Store::class)` resolves either way -- proved by this very mutation
          run, in which the registration was removed and the assertion still held. The entry is
          therefore redundant and is kept because every other policy in that array is registered
          explicitly too, and because an implicitly-resolved policy is one rename away from
          answering FALSE for everybody, which reads as a working gate while being a lockout. The
          test is pinning "a StorePolicy resolves for Store", which is the property that matters;
          which of the two mechanisms provides it is not.

  J21/15  Dropping `! $actor instanceof \\App\\Models\\User` from `DashboardController::
          updateStatus`, leaving the `Gate::forUser()` call alone. UNREACHABLE AS A REFUSAL under
          the layer above it, and that is MEASURED rather than reasoned from the shape: the handler
          takes its actor from `\\Auth::user()`, and `getCurrentStore()` -- the check eleven lines
          earlier, whose refusal this door's own J21 case asserts by name -- evaluates
          `auth()->user()`, the SAME expression on the SAME guard. Driven through the booted
          container: `auth.defaults.guard` is `web`, `auth.guards.web.provider` is `users`, and that
          provider's model is `App\\Models\\User`, so the default guard can only ever answer a
          `User` or null; and `getCurrentStore()` returns non-empty only inside `if ($user)`.
          Therefore layer 1 passing IMPLIES `$actor instanceof User`, and no principal exists for
          whom the `instanceof` limb is the refusing condition while the store still resolves.
          THIS SURVIVOR IS NOT J21's AND IS NOT A GAP IN THESE TESTS: the limb predates this branch
          (absent from the J21 diff, present on `355e932a6`) and its value is against a later
          REORDERING -- if the `getCurrentStore()` check ever moved below it, or `$actor` ever came
          from a different guard, it becomes the only thing between a `DeliveryBoy` and a
          `TypeError` inside `OrderPolicy::updateStatus(User $user, ...)`. It is left in place and
          declared, because a survivor recorded as "equivalent" without the measurement is
          indistinguishable from one nobody looked at. Its SIBLING `J21/14`, which moves the
          REACHABLE layer, is CAUGHT.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

VOCAB = 'tests/Unit/Commerce/J21CourierReturnVocabularyTest.php'
DOORS = 'tests/Feature/Security/J21CourierReturnRefusedTest.php'
POLICY = 'tests/Unit/Security/P25K04StoreIdentityPolicyTest.php'
IDENTITY = 'tests/Feature/Security/P25K04MerchantIdentityDoorTest.php'

SM = 'app/Support/Orders/FulfilmentStateMachine.php'
AUTHZ = 'app/Support/Orders/OrderStateChangeAuthorization.php'
API = 'app/Http/Controllers/Api/ApiController.php'
DASH = 'app/Http/Controllers/Api/DashboardController.php'
STOREPOLICY = 'app/Policies/StorePolicy.php'
STORECTRL = 'app/Http/Controllers/StoreController.php'
AUTHPROVIDER = 'app/Providers/AuthServiceProvider.php'

MUTATIONS = [
    # =============================================================================================
    # J21 — the rule itself
    # =============================================================================================
    Mutation(
        name='J21/1 the forbidden list is emptied (the ruling un-implemented at the source)',
        path=SM,
        old='public const DRIVER_FORBIDDEN = [self::RETURNED];',
        new='public const DRIVER_FORBIDDEN = [];',
        test_file=VOCAB,
        filter='test_a_driver_is_refused_the_return',
    ),
    Mutation(
        name='J21/2 the forbidden list is emptied — the ADMIN door notices',
        path=SM,
        old='public const DRIVER_FORBIDDEN = [self::RETURNED];',
        new='public const DRIVER_FORBIDDEN = [];',
        test_file=DOORS,
        filter='test_a_driver_cannot_declare_a_return_at_the_admin_word_door',
    ),
    Mutation(
        name='J21/3 the refusal becomes a NEW sentence (the bilingual guard)',
        path=SM,
        old="public const MESSAGE_DRIVER_NOT_PERMITTED = 'You do not have permission to perform this action.';",
        new="public const MESSAGE_DRIVER_NOT_PERMITTED = 'A courier may not declare a return.';",
        test_file=VOCAB,
        filter='test_the_refusal_is_an_already_translated_sentence',
    ),
    Mutation(
        name='J21/4 the rule refuses a word it should not (`cancel` added to the list)',
        path=SM,
        old='public const DRIVER_FORBIDDEN = [self::RETURNED];',
        new='public const DRIVER_FORBIDDEN = [self::RETURNED, self::CANCEL];',
        test_file=VOCAB,
        filter='test_every_other_governed_word_is_still_the_drivers',
    ),
    Mutation(
        name='J21/5 the vocabulary is narrowed for EVERYBODY instead (PERMITTED edited)',
        path=SM,
        old="""        self::STATE_SHIPPED => [
            self::CONFIRMED, self::PICKED_UP, self::SHIPPED, self::DELIVERED, self::RETURNED,
        ],
        self::STATE_PARTIALLY_PAID => [""",
        new="""        self::STATE_SHIPPED => [
            self::CONFIRMED, self::PICKED_UP, self::SHIPPED, self::DELIVERED,
        ],
        self::STATE_PARTIALLY_PAID => [""",
        test_file=VOCAB,
        filter='test_the_orders_own_matrix_still_permits_a_return_out_of_shipped',
    ),
    Mutation(
        name='J21/6 the loose-comparison agreement is broken (strict word comparison)',
        path=SM,
        old='if (in_array(self::wordOf($word), self::DRIVER_FORBIDDEN, true)) {',
        new='if (in_array($word, self::DRIVER_FORBIDDEN, true)) {',
        test_file=VOCAB,
        filter='test_the_only_value_the_writers_return_arm_matches_is_the_one_that_is_refused',
    ),

    # =============================================================================================
    # J21 — the three doors, each on its own
    # =============================================================================================
    Mutation(
        name='J21/7 the gate is removed from `api/admin/status-change`',
        path=DASH,
        old=" || \\App\\Support\\Orders\\OrderStateChangeAuthorization::courierMayNotSay($order, $request->delivered)",
        new='',
        test_file=DOORS,
        filter='test_a_driver_cannot_declare_a_return_at_the_admin_word_door',
    ),
    Mutation(
        name='J21/8 the gate is removed from `api/{slug}/order-status-change`',
        path=API,
        old=" || \\App\\Support\\Orders\\OrderStateChangeAuthorization::courierMayNotSay($order, $request->order_status)",
        new='',
        test_file=DOORS,
        filter='test_a_driver_cannot_declare_a_return_at_the_storefront_word_door',
    ),
    Mutation(
        name='J21/9 the gate is removed from `api/{slug}/product-return` (the line-level return)',
        path=API,
        old=" || \\App\\Support\\Orders\\OrderStateChangeAuthorization::courierMayNotSay($order, \\App\\Support\\Orders\\FulfilmentStateMachine::RETURNED)",
        new='',
        test_file=DOORS,
        filter='test_a_driver_cannot_declare_a_line_return',
    ),
    Mutation(
        name='J21/10 the composed predicate is scoped to STATE_SHIPPED (the narrower reading)',
        path=AUTHZ,
        old="""        return self::callerIsAssignedDriver($order)
            && FulfilmentStateMachine::refusalForDriver($word) !== null;""",
        new="""        return self::callerIsAssignedDriver($order)
            && (int) ($order->delivered_status ?? 0) === FulfilmentStateMachine::STATE_SHIPPED
            && FulfilmentStateMachine::refusalForDriver($word) !== null;""",
        test_file=DOORS,
        filter='test_the_two_hop_composition_is_refused_as_well',
    ),
    Mutation(
        name='J21/11 the principal test is dropped (every caller judged as a courier)',
        path=AUTHZ,
        old="""        return self::callerIsAssignedDriver($order)
            && FulfilmentStateMachine::refusalForDriver($word) !== null;""",
        new='        return FulfilmentStateMachine::refusalForDriver($word) !== null;',
        test_file=DOORS,
        filter='test_the_platform_operator_keeps_the_return',
    ),
    Mutation(
        name='J21/12 `allows()` stops delegating to the extracted driver limb',
        path=AUTHZ,
        old='        if (self::callerIsAssignedDriver($order)) {\n            return true;\n        }',
        new='        if (false) {\n            return true;\n        }',
        test_file=DOORS,
        filter='test_the_premise_an_assigned_driver_is_admitted_to_the_word_doors',
    ),
    Mutation(
        name='J21/13 the assignment comparison is dropped from the driver limb',
        path=AUTHZ,
        old='return $boy !== null && (int) ($order->deliveryboy_id ?? 0) === (int) $boy->id;',
        new='return $boy !== null;',
        test_file='tests/Unit/Security/J21AssignedDriverLimbTest.php',
        filter='test_a_driver_who_is_not_this_orders_courier_is_not_recognised',
    ),

    # =============================================================================================
    # J21 — THE FOURTH WRITER, WHICH NO J21 GATE COVERS AND NOTHING WAS WATCHING
    # =============================================================================================
    #
    # `DashboardController::updateStatus` (`api/admin/orders/update-status`) reaches
    # `delivered_status = 3` with `return_status = 1` through a NUMBER, so no vocabulary rule
    # applies to it at all. It needs no J21 gate -- a `DeliveryBoy` cannot get past the two
    # guard-shaped checks in front of it -- and `J21CourierReturnRefusedTest`'s docblock says so in
    # prose, "measured rather than assumed". NOTHING IN THE SUITE EXECUTED IT, which is the shape
    # this project pays for: a true claim that nothing re-checks. The two below pin it, and they
    # exist to establish WHICH of the two layers is the operative one, because that is what a later
    # reader needs and what the prose did not say.
    Mutation(
        name='J21/14 the numeric door resolves a store for the DRIVER (the plausible "the driver '
             'app needs a store context" edit)',
        path=DASH,
        old="""        $storeId = getCurrentStore();

        if (empty($storeId)) {""",
        new="""        $storeId = getCurrentStore() ?: optional(auth('deliveryboy')->user())->store_id;

        if (empty($storeId)) {""",
        test_file='tests/Feature/Security/J21CourierReturnDoorCensusTest.php',
        filter='test_the_numeric_status_door_refuses_a_driver_before_its_return_arm',
    ),
    Mutation(
        name='J21/15 the numeric door drops its non-`User` test (the second layer alone)',
        path=DASH,
        old="""        if (! $actor instanceof \\App\\Models\\User
            || ! \\Illuminate\\Support\\Facades\\Gate::forUser($actor)->allows('updateStatus', $order)) {""",
        new="""        if (! \\Illuminate\\Support\\Facades\\Gate::forUser($actor)->allows('updateStatus', $order)) {""",
        test_file='tests/Feature/Security/J21CourierReturnDoorCensusTest.php',
        filter='test_the_numeric_status_door_refuses_a_driver_before_its_return_arm',
    ),

    # =============================================================================================
    # P2.5-K-04 — the policy's two limbs
    # =============================================================================================
    Mutation(
        name='P25K04/1 the PERMISSION limb is dropped (back to the string comparison alone)',
        path=STOREPOLICY,
        old='        if (! $actor->isAbleTo(self::PERMISSION)) {\n            return false;\n        }',
        new='',
        test_file=POLICY,
        filter='test_an_operator_without_edit_user_may_not',
    ),
    Mutation(
        name='P25K04/2 the PERMISSION limb is dropped — the real door notices',
        path=STOREPOLICY,
        old='        if (! $actor->isAbleTo(self::PERMISSION)) {\n            return false;\n        }',
        new='',
        test_file=IDENTITY,
        filter='test_the_operator_without_the_permission_is_refused',
    ),
    Mutation(
        name='P25K04/3 the OPERATOR limb is dropped (the permission offered instead of it)',
        path=STOREPOLICY,
        old="        return $actor->type == 'super admin';",
        new='        return true;',
        test_file=POLICY,
        filter='test_a_permission_holding_non_operator_may_not',
    ),
    Mutation(
        name='P25K04/4 the OPERATOR limb is dropped — a merchant reaches another merchant',
        path=STOREPOLICY,
        old="        return $actor->type == 'super admin';",
        new='        return true;',
        test_file=IDENTITY,
        filter='test_a_merchant_holding_edit_user_is_still_refused',
    ),
    Mutation(
        name='P25K04/5 the operator test is BROADENED to the normalised helper',
        path=STOREPOLICY,
        old="        return $actor->type == 'super admin';",
        new='        return \\App\\Policies\\UserPolicy::isOperator($actor);',
        test_file=POLICY,
        filter='test_the_operator_test_is_not_broadened',
    ),
    Mutation(
        name='P25K04/6 the permission name drifts away from the sibling identity door',
        path=STOREPOLICY,
        old="    public const PERMISSION = 'Edit User';",
        new="    public const PERMISSION = 'Manage Store Setting';",
        test_file=IDENTITY,
        filter='test_the_operator_holding_the_permission_can_still_do_the_work',
    ),

    # =============================================================================================
    # P2.5-K-04 — the wiring, the registration and the audit basis
    # =============================================================================================
    Mutation(
        name='P25K04/7 the controller goes back to the bare inline string comparison',
        path=STORECTRL,
        old="return $actor instanceof User && \\Illuminate\\Support\\Facades\\Gate::forUser($actor)->allows(\\App\\Policies\\StorePolicy::ABILITY_ADMINISTER_IDENTITY, Store::class);",
        new="return $actor && $actor->type == 'super admin';",
        test_file=IDENTITY,
        filter='test_the_operator_without_the_permission_is_refused',
    ),
    Mutation(
        name='P25K04/8 the policy registration is removed from AuthServiceProvider',
        path=AUTHPROVIDER,
        old=" \\App\\Models\\Store::class => \\App\\Policies\\StorePolicy::class,",
        new='',
        test_file=POLICY,
        filter='test_the_policy_is_registered_for_the_store_model',
    ),
    Mutation(
        name='P25K04/9 the audit row is not written',
        path=STORECTRL,
        old="        AuditLog::record('store_identity_updated', $store, $ssAuditOld,",
        new="        $ssUnused = ('store_identity_updated' && $store && $ssAuditOld &&",
        test_file=IDENTITY,
        filter='test_a_permitted_identity_change_is_recorded',
    ),
    Mutation(
        name='P25K04/10 the audit row records the NEW values as the old ones',
        path=STORECTRL,
        old="$ssAuditOld = ['user_name' => $user->name,",
        new="$ssAuditOld = ['user_name' => $request->name,",
        test_file=IDENTITY,
        filter='test_a_permitted_identity_change_is_recorded',
    ),
    Mutation(
        # The record must be injected INSIDE the refusal branch: a refused caller returns before
        # `$store` is resolved, so a row written after the lookup is only ever written on success
        # and `test_a_refused_attempt_records_nothing` cannot see it. The first version of this
        # mutation made that mistake and SURVIVED for that reason -- recorded, because a mutation
        # that proves nothing reads exactly like a test that is watching nothing.
        name='P25K04/11 the audit row is written for a REFUSED attempt too',
        path=STORECTRL,
        old="""        if (! $this->callerMayAdministerStores()) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $store = Store::find($id);""",
        new="""        if (! $this->callerMayAdministerStores()) {
            AuditLog::record('store_identity_updated', Store::find($id), [], []);

            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $store = Store::find($id);""",
        test_file=IDENTITY,
        filter='test_a_refused_attempt_records_nothing',
    ),
    Mutation(
        name='P25K04/12 §8.1 is implemented after all (the declined role is seeded)',
        path='database/seeders/DatabaseSeeder.php',
        old='    public function run(): void\n    {',
        new="    public function run(): void\n    {\n        \\App\\Models\\Role::forceCreate(['name' => 'platform-operator', 'display_name' => 'Platform Operator', 'guard_name' => 'web', 'created_by' => 1]);\n",
        test_file=POLICY,
        filter='test_the_declined_role_from_section_8_1_was_not_created',
    ),
    Mutation(
        name='P25K04/13 the grant that STAYS is narrowed (Edit User removed from addNewData)',
        path='app/Models/Utility.php',
        old="""        $superadminNewPermission = [
            "Manage Dashboard",
            "Manage Store Setting",
            "Manage User",
            "Create User",
            "Edit User",""",
        new="""        $superadminNewPermission = [
            "Manage Dashboard",
            "Manage Store Setting",
            "Manage User",
            "Create User",""",
        test_file=POLICY,
        filter='test_the_grant_that_stays_is_untouched',
    ),
    # =============================================================================================
    # The DIRECT-CALL cases -- `GAP-307`.  A handler check behind an `abort()`ing middleware is
    # invisible to an HTTP test, so these five put each gate back and watch the case that invokes
    # the handler with NO middleware in the path -- and the last of each pair proves that case's own
    # control is not vacuous, since a handler that refused everybody would satisfy the hostile half.
    # =============================================================================================
    Mutation(
        name='J21/16 the gate is removed from `DashboardController::statusChange` -- the DIRECT call notices',
        path=DASH,
        old="if (! $this->callerMayChangeOrderState($order) || \\App\\Support\\Orders\\OrderStateChangeAuthorization::courierMayNotSay($order, $request->delivered)) {",
        new="if (! $this->callerMayChangeOrderState($order)) {",
        test_file=DOORS,
        filter='test_the_handlers_themselves_refuse_a_courier_when_called_directly',
    ),
    Mutation(
        name='J21/17 the forbidden list is emptied -- the DIRECT call notices at all three handlers',
        path=SM,
        old='public const DRIVER_FORBIDDEN = [self::RETURNED];',
        new='public const DRIVER_FORBIDDEN = [];',
        test_file=DOORS,
        filter='test_the_handlers_themselves_refuse_a_courier_when_called_directly',
    ),
    Mutation(
        name='J21/18 the direct-call CONTROL is not vacuous (the driver loses `delivered` too)',
        path=SM,
        old='public const DRIVER_FORBIDDEN = [self::RETURNED];',
        new='public const DRIVER_FORBIDDEN = [self::RETURNED, self::DELIVERED];',
        test_file=DOORS,
        filter='test_the_direct_call_still_admits_the_words_it_should',
    ),
    Mutation(
        name='P25K04/14 the PERMISSION limb is dropped -- the DIRECT call notices',
        path=STOREPOLICY,
        old="""        if (! $actor->isAbleTo(self::PERMISSION)) {
            return false;
        }""",
        new='        /* mutated: the permission limb removed */',
        test_file=IDENTITY,
        filter='test_the_handlers_themselves_refuse_when_called_directly',
    ),
    Mutation(
        name='P25K04/15 the direct-call CONTROL is not vacuous (the policy refuses everybody)',
        path=STOREPOLICY,
        old="        return $actor->type == 'super admin';",
        new='        return false;',
        test_file=IDENTITY,
        filter='test_the_handlers_themselves_refuse_when_called_directly',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
