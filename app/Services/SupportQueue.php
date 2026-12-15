<?php

namespace App\Services;

use App\Models\User;
use App\Support\SupportDesk\SupportSubjectKinds;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * `SUPPORT-001` — THE SUPPORT QUEUE: every open ticket, grouped BY THE TEAM THAT OWES IT AN ANSWER.
 * =================================================================================================
 *
 * The fourth limb of `SUPPORT-001`'s gap (a). The assignee, the SLA and the teams landed first, and
 * all three are visible ONE TICKET AT A TIME: a merchant could see who owned the ticket they had
 * already opened, and nothing told them which tickets nobody owned, which had blown their deadline,
 * or which belonged to a colleague who has since left. The list screen carries neither column. So
 * the pieces existed and the morning question — *"what does my desk owe today, and who owes it"* —
 * had no screen that answered it.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ROUTING RULE IS NOT RE-IMPLEMENTED HERE, AND THE MEMOISATION IS WHY THAT NEEDED SAYING
 * -------------------------------------------------------------------------------------------------
 *
 * {@see \App\Services\SupportTeams::teamForTicket()} is the rule, end to end, and it is composed of
 * exactly two calls: `SupportSubjectKinds::forTicket($ticket)`, which is pure and touches no
 * database, and `SupportTeams::teamIdForKind($ownerId, $kind)` with the reserved fallback behind
 * it. Grouping three hundred tickets by calling it per row would be three hundred route lookups, so
 * this class calls the SAME TWO PUBLIC METHODS IN THE SAME ORDER and memoises the second by kind —
 * which is sound only because the rule depends on the ticket through the first call alone.
 *
 * THAT PREMISE IS ASSERTED RATHER THAN ARGUED. `SupportQueueTest::test_the_grouping_agrees_with_the
 * _routing_rule_ticket_by_ticket` drives a fixture holding all three kinds plus a fallback team and
 * compares every row's group against a direct `teamForTicket()` call. If the rule ever grows a
 * second input — a ticket column, a time of day, the assignee — the memoisation stops being
 * equivalent and that test says so instead of the screen quietly sending a queue to the wrong team.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE TENANT PREDICATE IS THE CALLER'S, AND THIS CLASS TAKES A BUILDER TO MAKE THAT STRUCTURAL
 * -------------------------------------------------------------------------------------------------
 *
 * {@see forQuery()} is handed a `SupportTicket` query the caller has ALREADY confined through
 * `ConfinesSupportTicketsToTenant::confineToTenant()`. It never builds one, never reads a store id
 * and never takes one as an argument, so there is no second spelling of the confinement to drift —
 * and CLAUDE.md's warning applies in full here: `SupportTicket` IS in `scoped_models` and really
 * filters, but only for a principal that resolves a tenant, and `null_tenant => 'open'` adds no
 * predicate for one that does not. The scope is not the control; the caller's `whereIn` is.
 *
 * -------------------------------------------------------------------------------------------------
 *  A DEPARTED ASSIGNEE IS A STATE, NOT A BLANK
 * -------------------------------------------------------------------------------------------------
 *
 * `support_ticket_assignments.assigned_to` carries NO foreign key, on purpose — the migration's
 * header argues it — so removing a colleague from a team, or deleting their panel user outright,
 * leaves their tickets assigned to them with nothing anywhere saying so. `SupportTeams::setMembers()`
 * rewrites the membership rows and touches no assignment, which is correct: silently moving a
 * merchant's tickets to somebody else would be a reassignment nobody authorised. The cost is that
 * the work becomes invisible, which is what {@see forQuery()}'s `departed` list and
 * {@see \App\Http\Controllers\SupportQueueController::reassign()} exist to close.
 *
 * `DEPARTED` MEANS *"not in the assignable set the caller supplied"*, which is one question with two
 * causes — left the team's tenant, or deleted — and the screen does not claim to know which. Both
 * have the same remedy and the same urgency, and inventing a distinction the table cannot support is
 * the fabrication this project's rules forbid.
 *
 * -------------------------------------------------------------------------------------------------
 *  BOTH CAPABILITIES ARE ASKED FOR RATHER THAN ASSUMED
 * -------------------------------------------------------------------------------------------------
 *
 * `support_ticket_assignments` and the two support-team tables are created by migrations that are
 * CLAUDE.md §2's owner escalation and may not have run. With neither, this screen still lists the
 * tickets and says what it cannot show — the `OrderShipments::available()` pattern, and the thing
 * `SupportAccessScreensSurviveAnUnappliedMigrationTest` exists to keep honest. A reader that assumed
 * either table would answer HTTP 500 on a merchant's own desk.
 */
final class SupportQueue
{
    /**
     * THE MOST TICKETS ONE SCREEN WILL CARRY.
     *
     * A ceiling and not a paginator, for the reason `KycRoster::LIMIT` gives: this is a worklist
     * read top-down, and a desk with more than three hundred open tickets has a staffing problem
     * that a second page would hide rather than solve. {@see forQuery()} reports `truncated` so the
     * screen can say the list is cut instead of implying it is complete.
     */
    public const LIMIT = 300;

    /** The states {@see \App\Services\SupportTicketAssignments::slaStateFor()} answers. */
    public const NEEDS_ATTENTION = ['breached', 'unassigned'];

    /**
     * THE QUEUE, GROUPED.
     *
     * @param  Builder  $tickets  a `SupportTicket` query the caller has already confined to the tenant
     * @param  array<int, string>  $assignable  the assignable set, id => name, from `assignableUsers()`
     * @return array{
     *     assignments_available: bool,
     *     teams_available: bool,
     *     groups: list<object>,
     *     counts: array<string, int>,
     *     departed: list<object>,
     *     truncated: bool,
     *     solved_hidden: int
     * }
     */
    public static function forQuery(int $ownerId, Builder $tickets, array $assignable, bool $includeSolved = false): array
    {
        $assignmentsAvailable = SupportTicketAssignments::available();
        $teamsAvailable = SupportTeams::available() && $ownerId > 0;

        /*
         * READ ONE MORE THAN THE CEILING, so `truncated` is a measurement rather than a guess: at
         * exactly LIMIT rows a `count() === LIMIT` test cannot tell a full list from a cut one.
         */
        $rows = (clone $tickets)->orderByDesc('id')->limit(self::LIMIT + 1)->get();

        $truncated = $rows->count() > self::LIMIT;
        $rows = $rows->take(self::LIMIT);

        $solvedHidden = 0;
        $kept = [];

        foreach ($rows as $row) {
            if (! $includeSolved && self::isSolved($row)) {
                $solvedHidden++;

                continue;
            }

            $kept[] = $row;
        }

        $names = self::assigneeNames($kept, $assignmentsAvailable, $assignable);

        $teamForKind = [];
        $groups = [];
        $counts = ['total' => 0, 'unassigned' => 0, 'breached' => 0, 'departed' => 0];
        $departedCounts = [];

        foreach ($kept as $row) {
            $kind = SupportSubjectKinds::forTicket($row);

            if (! array_key_exists($kind, $teamForKind)) {
                /*
                 * THE SAME TWO CALLS `teamForTicket()` MAKES, in its order: the kind's own team,
                 * then the holder of the reserved fallback. Memoised by kind — see this class's
                 * header for the premise that makes that equivalent, and the test that asserts it.
                 */
                $teamId = $teamsAvailable
                    ? (SupportTeams::teamIdForKind($ownerId, $kind) ?? SupportTeams::teamIdForKind($ownerId, SupportSubjectKinds::FALLBACK))
                    : null;

                $teamForKind[$kind] = $teamId === null ? null : SupportTeams::find($ownerId, $teamId);
            }

            $team = $teamForKind[$kind];
            $groupKey = $team === null ? 'none' : (string) $team->id;

            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = (object) [
                    'team_id' => $team === null ? null : (int) $team->id,
                    'name' => $team === null ? null : (string) $team->name,
                    'kinds' => $team === null ? [] : $team->kinds,
                    'tickets' => [],
                ];
            }

            $sla = $assignmentsAvailable
                ? SupportTicketAssignments::slaStateFor((int) $row->id)
                : ['state' => 'unassigned', 'due_at' => null, 'assigned_to' => null, 'first_response_at' => null];

            $assignee = $sla['assigned_to'] === null || (int) $sla['assigned_to'] <= 0 ? null : (int) $sla['assigned_to'];
            $departed = $assignee !== null && ! array_key_exists($assignee, $assignable);

            $groups[$groupKey]->tickets[] = (object) [
                'id' => (int) $row->id,
                'reference' => (string) ($row->ticket_id ?? ''),
                'title' => (string) ($row->title ?? ''),
                'status' => (string) ($row->status ?? ''),
                'order_id' => $row->order_id === null || trim((string) $row->order_id) === '' ? null : (int) $row->order_id,
                'created_at' => $row->created_at === null ? null : Carbon::parse($row->created_at),
                'kind' => $kind,
                'assignee_id' => $assignee,
                'assignee_name' => $assignee === null ? null : ($names[$assignee] ?? null),
                'departed' => $departed,
                'sla_state' => (string) $sla['state'],
                'due_at' => $sla['due_at'],
            ];

            $counts['total']++;

            if ($assignee === null) {
                $counts['unassigned']++;
            }

            if ((string) $sla['state'] === 'breached') {
                $counts['breached']++;
            }

            if ($departed) {
                $counts['departed']++;
                $departedCounts[$assignee] = ($departedCounts[$assignee] ?? 0) + 1;
            }
        }

        foreach ($groups as $group) {
            usort($group->tickets, static fn ($a, $b) => self::rank($a) <=> self::rank($b) ?: $b->id <=> $a->id);
        }

        $departed = [];

        foreach ($departedCounts as $id => $count) {
            $departed[] = (object) [
                'id' => (int) $id,
                'name' => $names[$id] ?? null,
                'count' => (int) $count,
            ];
        }

        usort($departed, static fn ($a, $b) => $b->count <=> $a->count ?: $a->id <=> $b->id);

        return [
            'assignments_available' => $assignmentsAvailable,
            'teams_available' => $teamsAvailable,
            'groups' => self::orderedGroups($groups),
            'counts' => $counts,
            'departed' => $departed,
            'truncated' => $truncated,
            'solved_hidden' => $solvedHidden,
        ];
    }

    /**
     * Groups in reading order: the named teams by name, then the unrouted group LAST.
     *
     * Last rather than first, and the choice is the opposite of the attention ordering inside a
     * group. A ticket no team claims is not more urgent than one that is late; it is a gap in the
     * merchant's ROUTING, which is a setting to change once rather than work to do this morning. The
     * screen links it to the teams screen for that reason.
     *
     * @param  array<string, object>  $groups
     * @return list<object>
     */
    private static function orderedGroups(array $groups): array
    {
        $named = [];
        $unrouted = null;

        foreach ($groups as $group) {
            if ($group->team_id === null) {
                $unrouted = $group;

                continue;
            }

            $named[] = $group;
        }

        usort($named, static fn ($a, $b) => strcasecmp((string) $a->name, (string) $b->name));

        if ($unrouted !== null) {
            $named[] = $unrouted;
        }

        return $named;
    }

    /**
     * WITHIN A GROUP: what needs a person today, first.
     *
     * `breached` before `unassigned` because a blown deadline is a promise already broken, where an
     * unowned ticket is one nobody has promised anything about yet. `met` and `missed` are final
     * states and sink to the bottom — the work is done and the row is history.
     */
    private static function rank(object $ticket): int
    {
        return match ($ticket->sla_state) {
            'breached' => 0,
            'unassigned' => 1,
            'no_target' => 2,
            'pending' => 3,
            'missed' => 4,
            default => 5,
        };
    }

    /**
     * EVERY ASSIGNEE'S NAME IN ONE QUERY, the assignable set included.
     *
     * Resolved here and not from `$assignable` alone, for the reason
     * `SupportTicketController::edit()` records: a colleague who has left is no longer assignable
     * but IS still named on the row, and a screen that looked them up in the dropdown's list would
     * render their tickets as assigned to nobody — turning the one state this screen exists to
     * surface into a blank.
     *
     * `withoutGlobalScopes()` because `User` carries no `StoreScope` at all (CLAUDE.md's table), so
     * the call states that the absence of a predicate is known rather than assumed. The ids come
     * from assignment rows whose tickets the caller already confined.
     *
     * @param  list<object>  $rows
     * @param  array<int, string>  $assignable
     * @return array<int, string>
     */
    private static function assigneeNames(array $rows, bool $assignmentsAvailable, array $assignable): array
    {
        if (! $assignmentsAvailable || $rows === []) {
            return $assignable;
        }

        $ids = [];

        foreach ($rows as $row) {
            $assignment = SupportTicketAssignments::forTicket((int) $row->id);

            if ($assignment !== null && (int) $assignment->assigned_to > 0) {
                $ids[(int) $assignment->assigned_to] = true;
            }
        }

        $missing = array_values(array_diff(array_keys($ids), array_keys($assignable)));

        if ($missing === []) {
            return $assignable;
        }

        $names = $assignable;

        foreach (User::withoutGlobalScopes()->whereIn('id', $missing)->get(['id', 'name']) as $user) {
            $names[(int) $user->id] = (string) $user->name;
        }

        return $names;
    }

    /**
     * Is this ticket finished?
     *
     * `SupportTicket::STATUSES` holds the three the shipped dropdown offers and `Solved` is one of
     * them; the comparison is case-insensitive because the column is free-form text with no
     * constraint behind it and legacy rows spell it both ways. A status this class does not
     * recognise counts as OPEN, which is the safe direction: an unrecognised state showing up on a
     * worklist is a question a merchant can answer, where one silently hidden is work lost.
     */
    private static function isSolved(object $ticket): bool
    {
        return strtolower(trim((string) ($ticket->status ?? ''))) === 'solved';
    }
}
