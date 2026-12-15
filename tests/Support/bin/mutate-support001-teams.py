#!/usr/bin/env python3
"""
`SUPPORT-001` GAP (a), THE TEAM HALF — MUTATIONS FOR THE GROUPING, THE MEMBERSHIP AND THE ROUTING.

Sixteen one-change mutations, each applied alone, run, and reverted. The slice's controls are of
three kinds and the roster is split along them, because two of the three are the sort that a green
suite does not notice losing:

  1-4.   THE TENANT PREDICATE. `support_teams`, `support_team_members` and `support_team_routes`
         carry NO `StoreScope`, and must not lean on one: CLAUDE.md's `null_tenant => 'open'` means
         the global scope adds no predicate for exactly the principals that resolve no tenant. So
         `owner_id` is written into the same query as the identifier, everywhere. (1) and (2) take
         it out of the list read and out of the lookup, which is the cross-tenant read; (3) lets a
         `users.id` from request input name somebody outside the caller's assignable set, which is
         CLAUDE.md's single most productive defect shape in this codebase; (4) drops `owner_id`
         from the routing read so one merchant's claim answers for another's ticket.

  5-9.   THE WRITES THAT NOTHING CASCADES. These tables have no foreign keys — the migration's
         header argues why — so the deletes are the only thing that keeps a routing row from
         outliving its team. (5) and (6) orphan the routes and the membership; a routing row
         pointing at a deleted team routes a ticket to nothing. (7) stops the claimed queues being
         taken from whoever holds them, which the unique index then reports as a 500 rather than
         as a move. (8) stops the audit row naming where a queue was taken FROM, which is the one
         fact that makes "why did my order tickets stop arriving here" answerable. (9) writes the
         caller's order instead of the canonical one, so the SAME set stores two different JSON
         strings and the trail reports changes nobody made — not hypothetical: the real
         `IAM-001` `support_agent` template was written out of order and its sibling roster's
         equivalent mutation is what found it.

  10-13. THE REFUSALS, AND THE TWO THAT CARRY A NUMBER. (10) folds the case-insensitive clash
         check into a case-sensitive one, which is where MySQL's default collation and SQLite
         DISAGREE — the type-affinity divergence that hid P01-SEC-13, in its collation form, so
         SQLite would accept "orders" beside "Orders" and production would answer 500. (11) and
         (12) concatenate a number into a refusal instead of passing a placeholder, which is a
         string no catalogue can hold: `__()` returns it verbatim and the Arabic merchant reads
         the English. (13) is an off-by-one on the ceiling.

  14-15. THE ROUTING RULE ITSELF. (14) consults the fallback BEFORE the queue's own team, so a
         merchant with a front desk finds every specific claim silently ignored. (15) reads the
         shopper column before the order column, which reverses the precedence on the one ticket
         shape that carries both — the commonest shape there is, since a shopper raises the order
         tickets.

  16.    THE DOOR. The desk permission removed from the controller's first clause. Every refusal
         on this controller is a REDIRECT behind a redirecting guard, so this one is invisible to
         any HTTP test (`GAP-307`) and only the direct-call case sees it go.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

SERVICE = 'app/Services/SupportTeams.php'
KINDS = 'app/Support/SupportDesk/SupportSubjectKinds.php'
CONTROLLER = 'app/Http/Controllers/SupportTeamController.php'
TEST = 'tests/Feature/Support/SupportTeamRoutingTest.php'
KINDS_TEST = 'tests/Unit/Support/SupportSubjectKindVocabularyTest.php'

MUTATIONS = [
    Mutation(
        name='1. the team list drops its owner predicate',
        path=SERVICE,
        old="""        $teams = DB::table(self::TABLE_TEAMS)
            ->where('owner_id', $ownerId)
            ->orderBy('id')
            ->get();""",
        new="""        $teams = DB::table(self::TABLE_TEAMS)
            ->orderBy('id')
            ->get();""",
        test_file=TEST,
        filter='test_a_merchant_cannot_touch_another_merchants_team',
    ),
    Mutation(
        name='2. find() falls back to a lookup by id alone when the owner has no such team',
        path=SERVICE,
        old="""        foreach (self::forOwner($ownerId) as $team) {
            if ($team->id === $teamId) {
                return $team;
            }
        }

        return null;""",
        new="""        foreach (self::forOwner($ownerId) as $team) {
            if ($team->id === $teamId) {
                return $team;
            }
        }

        $row = DB::table(self::TABLE_TEAMS)->where('id', $teamId)->first();

        return $row === null ? null : (object) [
            'id' => (int) $row->id,
            'name' => (string) $row->name,
            'member_ids' => [],
            'kinds' => [],
        ];""",
        test_file=TEST,
        filter='test_a_merchant_cannot_touch_another_merchants_team',
    ),
    Mutation(
        name='3. a submitted member outside the assignable set is filtered instead of refused',
        path=SERVICE,
        old="""            if (! in_array($id, $assignable, true)) {
                throw new InvalidArgumentException('That is not a member of this team.');
            }

            $wanted[$id] = true;""",
        new="""            if (! in_array($id, $assignable, true)) {
                continue;
            }

            $wanted[$id] = true;""",
        test_file=TEST,
        filter='test_another_tenants_staff_member_cannot_be_added_to_a_team',
    ),
    Mutation(
        name='4. the routing read drops its owner predicate',
        path=SERVICE,
        old="""        $row = DB::table(self::TABLE_ROUTES)
            ->where('owner_id', $ownerId)
            ->where('subject_kind', $kind)
            ->first();""",
        new="""        $row = DB::table(self::TABLE_ROUTES)
            ->where('subject_kind', $kind)
            ->first();""",
        test_file=TEST,
        filter='test_a_queue_claimed_by_one_merchant_is_still_free_for_another',
    ),
    Mutation(
        name='5. deleting a team leaves its routing rows behind',
        path=SERVICE,
        old="""            DB::table(self::TABLE_ROUTES)->where('owner_id', $ownerId)->where('support_team_id', $teamId)->delete();
            DB::table(self::TABLE_MEMBERS)->where('support_team_id', $teamId)->delete();""",
        new="""            DB::table(self::TABLE_MEMBERS)->where('support_team_id', $teamId)->delete();""",
        test_file=TEST,
        filter='test_deleting_a_team_removes_its_members_and_its_routes',
    ),
    Mutation(
        name='6. deleting a team leaves its membership behind',
        path=SERVICE,
        old="""            DB::table(self::TABLE_MEMBERS)->where('support_team_id', $teamId)->delete();
            DB::table(self::TABLE_TEAMS)->where('owner_id', $ownerId)->where('id', $teamId)->delete();""",
        new="""            DB::table(self::TABLE_TEAMS)->where('owner_id', $ownerId)->where('id', $teamId)->delete();""",
        test_file=TEST,
        filter='test_deleting_a_team_removes_its_members_and_its_routes',
    ),
    Mutation(
        name='7. a claimed queue is not taken from the team that holds it',
        path=SERVICE,
        old="""            if ($wanted !== []) {
                DB::table(self::TABLE_ROUTES)->where('owner_id', $ownerId)->whereIn('subject_kind', $wanted)->delete();
            }""",
        new="""            if ($wanted === []) {
                DB::table(self::TABLE_ROUTES)->where('owner_id', $ownerId)->whereIn('subject_kind', $wanted)->delete();
            }""",
        test_file=TEST,
        filter='test_claiming_a_queue_another_team_holds_moves_it_and_records_where_from',
    ),
    Mutation(
        name='8. the audit row stops naming the team a queue was taken from',
        path=SERVICE,
        old="""            ['team_id' => $teamId, 'kinds' => $wanted, 'taken_from' => $movedFrom],""",
        new="""            ['team_id' => $teamId, 'kinds' => $wanted],""",
        test_file=TEST,
        filter='test_claiming_a_queue_another_team_holds_moves_it_and_records_where_from',
    ),
    Mutation(
        name='9. claimed queues are stored in the caller\'s order instead of the canonical one',
        path=SERVICE,
        old="""        $wanted = self::orderedKinds(array_keys($wanted));
        $before = $team->kinds;""",
        new="""        $wanted = array_keys($wanted);
        $before = $team->kinds;""",
        test_file=TEST,
        filter='test_the_same_queues_submitted_in_any_order_store_identically',
    ),
    Mutation(
        name='10. the duplicate-name check becomes case-sensitive (MySQL and SQLite then disagree)',
        path=SERVICE,
        old="""            ->first(fn ($row) => mb_strtolower(trim((string) $row->name)) === mb_strtolower($name));""",
        new="""            ->first(fn ($row) => trim((string) $row->name) === $name);""",
        test_file=TEST,
        filter='test_a_duplicate_team_name_is_refused_before_the_engine_has_to',
    ),
    Mutation(
        name='11. the length refusal concatenates its number instead of passing a placeholder',
        path=SERVICE,
        old="""            throw new InvalidArgumentException('A support team name may be at most :max characters.');""",
        new="""            throw new InvalidArgumentException('A support team name may be at most '.self::NAME_MAX.' characters.');""",
        test_file=TEST,
        filter='test_a_team_needs_a_name_and_the_name_is_bounded',
    ),
    Mutation(
        name='12. the ceiling refusal concatenates its number instead of passing a placeholder',
        path=SERVICE,
        old="""            throw new InvalidArgumentException('A store may have at most :count support teams.');""",
        new="""            throw new InvalidArgumentException('A store may have at most '.self::MAX_TEAMS.' support teams.');""",
        test_file=TEST,
        filter='test_a_merchant_cannot_exceed_the_team_ceiling',
    ),
    Mutation(
        name='13. the team ceiling is off by one',
        path=SERVICE,
        old="""        if (count(self::forOwner($ownerId)) >= self::MAX_TEAMS) {""",
        new="""        if (count(self::forOwner($ownerId)) > self::MAX_TEAMS) {""",
        test_file=TEST,
        filter='test_a_merchant_cannot_exceed_the_team_ceiling',
    ),
    Mutation(
        name='14. the fallback team is consulted before the queue\'s own team',
        path=SERVICE,
        old="""        $teamId = self::teamIdForKind($ownerId, $kind)
            ?? self::teamIdForKind($ownerId, SupportSubjectKinds::FALLBACK);""",
        new="""        $teamId = self::teamIdForKind($ownerId, SupportSubjectKinds::FALLBACK)
            ?? self::teamIdForKind($ownerId, $kind);""",
        test_file=TEST,
        filter='test_the_fallback_team_takes_whatever_no_team_claimed',
    ),
    Mutation(
        name='15. the shopper column is read before the order column',
        path=KINDS,
        old="""        $order = $ticket->order_id ?? null;

        if (is_string($order) || is_int($order)) {
            if (trim((string) $order) !== '') {
                return self::ORDER;
            }
        }

        $customer = $ticket->customer_id ?? null;

        if ($customer !== null && (int) $customer > 0) {
            return self::SHOPPER;
        }""",
        new="""        $customer = $ticket->customer_id ?? null;

        if ($customer !== null && (int) $customer > 0) {
            return self::SHOPPER;
        }

        $order = $ticket->order_id ?? null;

        if (is_string($order) || is_int($order)) {
            if (trim((string) $order) !== '') {
                return self::ORDER;
            }
        }""",
        test_file=KINDS_TEST,
        filter='test_an_order_ticket_raised_by_a_shopper_routes_to_the_orders_queue',
    ),
    Mutation(
        name='16. the team screen stops asking for the desk permission',
        path=CONTROLLER,
        old="""        if (! $user instanceof User || ! $user->isAbleTo('Manage Support Ticket')) {""",
        new="""        if (! $user instanceof User) {""",
        test_file=TEST,
        filter='test_every_door_refuses_a_principal_without_the_permission',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
