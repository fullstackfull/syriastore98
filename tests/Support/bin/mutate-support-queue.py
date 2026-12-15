#!/usr/bin/env python3
"""
`SUPPORT-001`, THE QUEUE AND THE HAND-OVER — DOES THE SUITE NOTICE WHEN THE SCREEN STARTS LYING?

The queue is mostly a READER, so most of its claims are arithmetic and words on a screen, which is
the kind of thing a test can appear to assert while asserting nothing. The one WRITER is the
hand-over, and its risk is the opposite: it is easy to make it work and wrong.

  M1  the hand-over goes through `assign()` instead of `handOver()`, which is the version anybody
      would write first -- and it moves the deadline, so reassigning a departed colleague's late
      tickets would clear the breaches as a side effect.
  M2  the hand-over gives an UNASSIGNED ticket an owner, which `assign()`'s door exists for and this
      one has no basis to choose a deadline for. IT SURVIVED FIRST TIME AROUND and the reason is
      worth keeping: the controller skips a ticket whose row does not name the person being handed
      over from, so the service's own null branch was unreachable through the door and nothing
      asserted it. Two rules, one of them free to be wrong because the other hid it. The filter now
      names a case that drives the SERVICE.
  M3  the new owner is not checked against the tenant, so request input names anybody.
  M4  the tickets come from an unconfined query, which is the cross-tenant read.
  M5  `from` is read with `is_numeric()` instead of `FILTER_VALIDATE_INT`, so `'1.9'` is accepted.
  M6  a hand-over to the same person is allowed, which reports a move that moved nothing.
  M7  a departed assignee stops being detected, so the state the screen exists for disappears.
  M8  the assignee's name is resolved from the assignable list only, which renders a departed
      colleague's tickets as owned by nobody.
  M9  the grouping ignores the routing rule's fallback team.
  M10 the unrouted group is hidden rather than explained.
  M11 solved tickets are counted as work the desk owes.
  M12 the attention block's counts are fabricated rather than measured.
  M13 the operator is admitted to a merchant's queue.
  M14 the breached-before-unassigned ordering inside a group is dropped.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

SERVICE = 'app/Services/SupportQueue.php'
ASSIGNMENTS = 'app/Services/SupportTicketAssignments.php'
CONTROLLER = 'app/Http/Controllers/SupportQueueController.php'
VIEW = 'resources/views/support_queue/index.blade.php'
TEST = 'tests/Feature/Support/SupportQueueTest.php'

MUTATIONS = [
    Mutation(
        name='M1 the hand-over resets the deadline, clearing the breach',
        path=ASSIGNMENTS,
        old="""        DB::table(self::TABLE)->where('id', $existing->id)->update([
            'assigned_to' => $assignedTo,
            'assigned_by' => $assignedBy,
            'updated_at' => Carbon::now(),
        ]);""",
        new="""        DB::table(self::TABLE)->where('id', $existing->id)->update([
            'assigned_to' => $assignedTo,
            'assigned_by' => $assignedBy,
            'response_due_at' => Carbon::now()->addHours(self::DEFAULT_DUE_WITHIN_HOURS),
            'updated_at' => Carbon::now(),
        ]);""",
        test_file=TEST,
        filter='test_a_hand_over_moves_the_owner_and_leaves_the_breach_standing',
    ),
    Mutation(
        name='M2 the hand-over gives an unassigned ticket an owner',
        path=ASSIGNMENTS,
        old="""        if ($existing === null) {
            return false;
        }

        DB::table(self::TABLE)->where('id', $existing->id)->update([
            'assigned_to' => $assignedTo,""",
        new="""        if ($existing === null) {
            self::assign($ticketId, null, $assignedTo, $assignedBy, null);

            return true;
        }

        DB::table(self::TABLE)->where('id', $existing->id)->update([
            'assigned_to' => $assignedTo,""",
        test_file=TEST,
        filter='test_the_hand_over_writer_refuses_a_ticket_with_no_owner',
    ),
    Mutation(
        name='M3 the new owner is not checked against the tenant',
        path=CONTROLLER,
        old="        if (! in_array($to, $this->assignableUserIds(), true)) {",
        new="        if (false) {",
        test_file=TEST,
        filter='test_a_colleague_outside_the_tenant_cannot_be_named_as_the_new_owner',
    ),
    Mutation(
        name='M4 the hand-over reads an unconfined ticket query',
        path=CONTROLLER,
        old="        $tickets = $this->confineToTenant(SupportTicket::query(), $storeIds)->pluck('id');",
        new="        $tickets = SupportTicket::query()->withoutGlobalScopes()->pluck('id');",
        test_file=TEST,
        filter='test_a_hand_over_cannot_reach_another_tenants_ticket',
    ),
    Mutation(
        name='M5 an identifier is read with is_numeric instead of FILTER_VALIDATE_INT',
        path=CONTROLLER,
        old="""        $from = filter_var($request->input('from'), FILTER_VALIDATE_INT);
        $to = filter_var($request->input('to'), FILTER_VALIDATE_INT);""",
        new="""        $from = is_numeric($request->input('from')) ? (int) $request->input('from') : false;
        $to = is_numeric($request->input('to')) ? (int) $request->input('to') : false;""",
        test_file=TEST,
        filter='test_a_hand_over_naming_nobody_usable_is_refused',
    ),
    Mutation(
        name='M6 a hand-over to the same person is allowed',
        path=CONTROLLER,
        old="        if ($from === $to) {",
        new="        if (false) {",
        test_file=TEST,
        filter='test_a_hand_over_naming_nobody_usable_is_refused',
    ),
    Mutation(
        name='M7 a departed assignee stops being detected',
        path=SERVICE,
        old="            $departed = $assignee !== null && ! array_key_exists($assignee, $assignable);",
        new="            $departed = false;",
        test_file=TEST,
        filter='test_a_ticket_held_by_somebody_who_has_left_is_named_as_such',
    ),
    Mutation(
        name='M8 a departed assignee renders as owned by nobody',
        path=SERVICE,
        old="""        $missing = array_values(array_diff(array_keys($ids), array_keys($assignable)));

        if ($missing === []) {
            return $assignable;
        }""",
        new="""        return $assignable;

        $missing = array_values(array_diff(array_keys($ids), array_keys($assignable)));

        if ($missing === []) {
            return $assignable;
        }""",
        test_file=TEST,
        filter='test_a_ticket_held_by_somebody_who_has_left_is_named_as_such',
    ),
    Mutation(
        name='M9 the grouping ignores the fallback team',
        path=SERVICE,
        old="                    ? (SupportTeams::teamIdForKind($ownerId, $kind) ?? SupportTeams::teamIdForKind($ownerId, SupportSubjectKinds::FALLBACK))",
        new="                    ? SupportTeams::teamIdForKind($ownerId, $kind)",
        test_file=TEST,
        filter='test_the_grouping_agrees_with_the_routing_rule_ticket_by_ticket',
    ),
    Mutation(
        name='M10 the unrouted group stops explaining itself',
        path=VIEW,
        old="                        {{ __('No team has claimed the queue these belong to, and no team answers whatever is not claimed, so they wait for whoever opens the desk.') }}",
        new="                        {{ '' }}",
        test_file=TEST,
        filter='test_a_ticket_no_team_claims_is_grouped_and_explained_rather_than_dropped',
    ),
    Mutation(
        name='M11 a solved ticket counts as work the desk owes',
        path=SERVICE,
        old="        return strtolower(trim((string) ($ticket->status ?? ''))) === 'solved';",
        new="        return false;",
        test_file=TEST,
        filter='test_a_solved_ticket_is_hidden_until_it_is_asked_for',
    ),
    Mutation(
        name='M12 the attention counts are fabricated rather than measured',
        path=SERVICE,
        old="""            if ($assignee === null) {
                $counts['unassigned']++;
            }""",
        new="""            if ($assignee === null) {
                $counts['unassigned'] = 7;
            }""",
        test_file=TEST,
        filter='test_the_queue_names_the_owner_and_the_sla_state_of_every_open_ticket',
    ),
    Mutation(
        name='M13 the operator is admitted to a merchant queue',
        path=CONTROLLER,
        old="        if ($this->actingTenantRoot() === null) {",
        new="        if (false) {",
        test_file=TEST,
        filter='test_the_platform_operator_is_refused_with_its_own_reason',
    ),
    Mutation(
        name='M14 the breached-first ordering inside a group is dropped',
        path=SERVICE,
        old="            'breached' => 0,\n            'unassigned' => 1,",
        new="            'breached' => 1,\n            'unassigned' => 0,",
        test_file=TEST,
        filter='test_the_queue_names_the_owner_and_the_sla_state_of_every_open_ticket',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
