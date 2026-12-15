#!/usr/bin/env python3
"""
MUTATION BATTERY FOR THE OPERATOR SUPPORT-ACCESS QUEUE (`SUPPORT-004` (b) / `SUPPORT-005` / `P06-03`).

The queue is an authorization surface: it creates grants that reach into a merchant's data and it
records the approvals that make an emergency grant live. So each control gets a mutation and the
test that is supposed to notice gets named, rather than a claim that the suite is green.

TWO MUTANTS ARE EXPECTED TO SURVIVE AND ARE IN THE LIST ANYWAY, because a battery that only lists
the ones it kills is a battery chosen to pass:

  - `queue-approvable-declined`: the "a decline settles it" clause in `isApprovableBy()` is a
    SCREEN clause, not a control. `SupportAccessGate::emergencyIsApproved()` returns false on any
    decline whatever else is recorded, so removing the clause lets a later operator record an
    approval and changes nothing about whether access is open -- which is what the test asserts.
  - `controller-record-precheck`: removing the handler's pre-check leaves
    `SupportAccessGrants::decide()`'s own `InvalidArgumentException`, which the handler catches into
    the same error flash. Two layers by design; the writer is the door.

Recording them as SURVIVED with their reason is the honest result. The alternative -- weakening the
mutation until it dies, or leaving it out -- is what CLAUDE.md's "ask what input would make the two
behaviours disagree" warns against, and here the answer is that nothing would: the two readings
agree on every observable.

Run from the repository root:  python3 tests/Support/bin/mutate-support-access-operator-queue.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

QUEUE = 'app/Support/SupportAccess/SupportAccessQueue.php'
CONTROLLER = 'app/Http/Controllers/SupportAccessOperatorController.php'
MENU = 'app/Listeners/SuperAdminMenuListener.php'
TEST = 'tests/Feature/Saas/SupportAccessOperatorQueueTest.php'
NAV_TEST = 'tests/Feature/Saas/OperatorPlatformNavigationTest.php'

MUTATIONS = [
    # ---- the identity gate -------------------------------------------------------------------
    Mutation(
        name='permits-drops-the-instanceof',
        path=QUEUE,
        old='return $actor instanceof User && UserPolicy::isOperator($actor);',
        new='return UserPolicy::isOperator($actor);',
        test_file=TEST,
        filter='test_the_handler_refuses_a_customer_carrying_the_operators_type',
    ),
    Mutation(
        name='permits-admits-everybody',
        path=QUEUE,
        old='return $actor instanceof User && UserPolicy::isOperator($actor);',
        new='return $actor !== null;',
        test_file=TEST,
        filter='test_the_handler_itself_refuses_a_merchant',
    ),
    Mutation(
        name='controller-index-drops-its-own-gate',
        path=CONTROLLER,
        old="""        $operator = $this->refuseAnyoneButTheOperator();

        $grants = SupportAccessQueue::grants();""",
        new="""        $operator = Auth::guard('web')->user();

        $grants = SupportAccessQueue::grants();""",
        test_file=TEST,
        filter='test_the_handler_itself_refuses_a_merchant',
    ),

    # ---- the approval rules ------------------------------------------------------------------
    Mutation(
        name='approvable-drops-the-grantee-clause',
        path=QUEUE,
        old="""        if ((int) $approver->id === (int) $grant->grantee_id) {
            return false;
        }""",
        new='',
        test_file=TEST,
        filter='test_the_grantee_cannot_approve_their_own_emergency_access',
    ),
    Mutation(
        name='approvable-drops-the-one-decision-per-approver-clause',
        path=QUEUE,
        old="""        return ! SupportAccessApproval::query()
            ->where('grant_id', $grant->id)
            ->where('approver_id', $approver->id)
            ->exists();""",
        new='return true;',
        test_file=TEST,
        filter='test_an_approver_cannot_decide_twice',
    ),
    Mutation(
        name='approvable-drops-the-emergency-only-clause',
        path=QUEUE,
        old="""        if (! $grant->isEmergency()) {
            return false;
        }""",
        new='',
        test_file=TEST,
        filter='test_a_support_grant_offers_no_approval_control_and_a_forged_post_records_nothing',
    ),
    Mutation(
        name='approvable-drops-the-eligibility-clause',
        path=QUEUE,
        old="""        if (! SupportAccessGate::approverIsEligible($approver)) {
            return false;
        }""",
        new='',
        test_file=TEST,
        filter='test_a_configured_approver_permission_withholds_the_control_from_an_operator_without_it',
    ),
    # EXPECTED TO SURVIVE -- see the module docblock.
    Mutation(
        name='queue-approvable-declined',
        path=QUEUE,
        old="""        if (self::isDeclined($grant)) {
            return false;
        }""",
        new='',
        test_file=TEST,
        filter='test_one_decline_through_the_screen_is_fatal',
    ),
    # EXPECTED TO SURVIVE -- see the module docblock.
    Mutation(
        name='controller-record-precheck',
        path=CONTROLLER,
        old="""        if (! SupportAccessQueue::isApprovableBy($found, $operator)) {
            return $this->back(__('That request is not yours to approve, or has already been settled.'), false);
        }""",
        new='',
        test_file=TEST,
        filter='test_the_grantee_cannot_approve_their_own_emergency_access',
    ),

    # ---- the three WRITERS' own gates, added after the independent review ---------------------
    # The review's finding was that these three clauses existed and NO test could see them go,
    # because every case touching a writer went over HTTP as an operator. One mutation each.
    Mutation(
        name='store-drops-its-own-gate',
        path=CONTROLLER,
        old="""    public function store(Request $request)
    {
        $operator = $this->refuseAnyoneButTheOperator();""",
        new="""    public function store(Request $request)
    {
        $operator = Auth::guard('web')->user();""",
        test_file=TEST,
        filter='test_every_writer_refuses_a_non_operator_with_the_route_gate_removed',
    ),
    Mutation(
        name='record-drops-its-own-gate',
        path=CONTROLLER,
        old="""    private function record(string $grant, string $decision)
    {
        $operator = $this->refuseAnyoneButTheOperator();""",
        new="""    private function record(string $grant, string $decision)
    {
        $operator = Auth::guard('web')->user();""",
        test_file=TEST,
        filter='test_every_writer_refuses_a_non_operator_with_the_route_gate_removed',
    ),
    Mutation(
        name='revoke-drops-its-own-gate',
        path=CONTROLLER,
        old="""        $operator = $this->refuseAnyoneButTheOperator();

        $found = SupportAccessQueue::grantFor($this->numericId($grant));

        if ($found === null) {
            abort(404);
        }

        if (! SupportAccessQueue::isRevocableBy($found, $operator)) {""",
        new="""        $operator = Auth::guard('web')->user();

        $found = SupportAccessQueue::grantFor($this->numericId($grant));

        if ($found === null) {
            abort(404);
        }

        if (! SupportAccessQueue::isRevocableBy($found, $operator)) {""",
        test_file=TEST,
        filter='test_every_writer_refuses_a_non_operator_with_the_route_gate_removed',
    ),
    # The self-inflicted 500 the same review found: the pre-validation `kind` read.
    Mutation(
        name='store-reads-kind-without-the-string-guard',
        path=CONTROLLER,
        old="        $kind = is_string($posted) ? $posted : '';",
        new="        $kind = (string) $posted;",
        test_file=TEST,
        filter='test_an_array_kind_is_a_field_error_rather_than_a_crash',
    ),

    # ---- the request form's refusals ---------------------------------------------------------
    Mutation(
        name='store-drops-the-scope-vocabulary',
        path=CONTROLLER,
        old="'scope' => ['required', 'string', Rule::in(SupportAccessScope::all())],",
        new="'scope' => ['required', 'string'],",
        test_file=TEST,
        filter='test_an_undeclared_scope_is_refused_and_writes_no_grant',
    ),
    Mutation(
        name='store-drops-the-store-existence-rule',
        path=CONTROLLER,
        old="'store_id' => ['required', 'integer', 'min:1', Rule::exists('stores', 'id')],",
        new="'store_id' => ['required', 'integer', 'min:1'],",
        test_file=TEST,
        filter='test_a_store_id_naming_no_row_is_refused_rather_than_crashing',
    ),
    Mutation(
        name='store-drops-the-duration-ceiling',
        path=CONTROLLER,
        old="'duration_minutes' => ['required', 'integer', 'min:1', 'max:' . max(1, $ceiling)],",
        new="'duration_minutes' => ['required', 'integer', 'min:1'],",
        test_file=TEST,
        filter='test_a_duration_above_the_configured_ceiling_is_refused',
    ),

    # ---- the grant it writes must be inert ---------------------------------------------------
    # The strongest claim on this surface: an operator cannot write themselves live access. Mutated
    # by having the request CONSENT on the merchant's behalf, which is the mistake a later author
    # would plausibly make ("the operator asked for it, so record it as granted").
    Mutation(
        name='store-consents-on-the-merchants-behalf',
        path=CONTROLLER,
        old="""            SupportAccessGrants::request(
                $operator,
                (int) $validated['store_id'],
                (string) $validated['kind'],
                (string) $validated['scope'],
                (string) $validated['reason'],
                (int) $validated['duration_minutes']
            );""",
        new="""            $written = SupportAccessGrants::request(
                $operator,
                (int) $validated['store_id'],
                (string) $validated['kind'],
                (string) $validated['scope'],
                (string) $validated['reason'],
                (int) $validated['duration_minutes']
            );
            $written->forceFill([
                'consented_at' => \\Illuminate\\Support\\Carbon::now(),
                'consented_by' => (int) $operator->id,
            ])->save();""",
        test_file=TEST,
        filter='test_the_operator_can_ask_for_access_and_the_grant_it_writes_is_inert',
    ),

    # ---- reachability ------------------------------------------------------------------------
    # A screen only reachable by typing the uri is not delivered -- that defect has shipped three
    # times here. The navigation census computes its subject set from the booted route table, so
    # removing the entry must redden it rather than needing this file to remember.
    Mutation(
        name='menu-drops-the-support-access-entry',
        path=MENU,
        old="            'route' => 'platform.support_access.index',",
        new="            'route' => 'platform.revenue',",
        test_file=NAV_TEST,
        filter='test_every_platform_wide_operator_screen_is_in_the_operators_navigation',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
