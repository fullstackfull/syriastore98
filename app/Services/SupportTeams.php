<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\SupportDesk\SupportSubjectKinds;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * `SUPPORT-001` — SUPPORT TEAMS: the only writer, and the only reader, of the three team tables.
 * =================================================================================================
 *
 * A grouping with a NAME, a MEMBERSHIP and a ROUTING RULE — the three things
 * `support_ticket_assignments`' header said had not been ruled on. The vocabulary is
 * {@see \App\Support\SupportDesk\SupportSubjectKinds}; the tables and their reasoning are
 * `2026_12_06_000200_create_support_team_tables.php`; this class is the behaviour.
 *
 * -------------------------------------------------------------------------------------------------
 *  EVERY METHOD TAKES `$ownerId` FIRST, AND THAT IS THE TENANT CHECK
 * -------------------------------------------------------------------------------------------------
 *
 * There is no `StoreScope` on these tables and there must not be one leaned on: CLAUDE.md's
 * `null_tenant => 'open'` means the global scope adds NO predicate when no tenant resolves, so a
 * handler relying on it is unprotected for exactly the principals that do not resolve one. Every
 * read and every write here carries `where('owner_id', $ownerId)` **in the same query as the
 * identifier**, never as a check performed afterwards — the `SupportTicketController::assignableUsers()`
 * pattern, and the reason a caller cannot be handed another tenant's team to then act on.
 *
 * `$ownerId` IS THE TENANT ROOT'S `users.id` AND MUST COME FROM THE PRINCIPAL, never from request
 * input. `ResolvesActingTenantRoot::actingTenantRoot()` derives it the same way the assignee
 * list does, through a type-`admin` predicate, which is the P1-SEC-67b condition: every merchant carries
 * `created_by = 1`, so without it a merchant who demoted their own `type` would resolve the
 * OPERATOR as their root. A tenant predicate built from caller-supplied input is CLAUDE.md's
 * four-defect pattern and is not a tenant check at all.
 *
 * -------------------------------------------------------------------------------------------------
 *  CLAIMING A KIND ANOTHER TEAM HOLDS **MOVES** IT, DELIBERATELY
 * -------------------------------------------------------------------------------------------------
 *
 * `support_team_routes` carries `unique (owner_id, subject_kind)`, so a merchant cannot have two
 * teams on one queue — that is the guarantee the table exists for. The product question is what
 * happens when they tick a kind another team already holds, and there are only two answers:
 *
 *   REFUSE — correct-looking, and a worse screen. The merchant ticks "order problems" on their new
 *   team, is refused, and has to work out which other team holds it and untick it there first. A
 *   control whose correct use requires two screens in a particular order is a control people route
 *   around.
 *
 *   MOVE — what this does. The kind leaves the old team and joins the new one, in ONE transaction,
 *   and the audit row names BOTH teams so "why did my orders stop arriving here" has an answer.
 *
 * The move is not silent anywhere a merchant can be surprised by it: the screen renders each kind
 * with the team that currently holds it, so a tick that will move one is visibly a move.
 *
 * -------------------------------------------------------------------------------------------------
 *  A DEPARTED COLLEAGUE IS FILTERED ON READ RATHER THAN DELETED ON DEPARTURE
 * -------------------------------------------------------------------------------------------------
 *
 * {@see membersOf()} intersects the stored membership with the assignable set the CALLER hands it,
 * which is `SupportTicketController`'s own list. So a colleague whose account is gone, or who was
 * moved to another tenant root, stops being offered without any cascade having to fire — the
 * migration's stated reason for carrying no foreign keys. The stored row is left alone on purpose:
 * re-creating a membership is a merchant decision, and deleting rows on a read is how a report
 * becomes a mutation.
 */
final class SupportTeams
{
    public const TABLE_TEAMS = 'support_teams';

    public const TABLE_MEMBERS = 'support_team_members';

    public const TABLE_ROUTES = 'support_team_routes';

    public const AUDIT_CREATED = 'support_team_created';

    public const AUDIT_RENAMED = 'support_team_renamed';

    public const AUDIT_DELETED = 'support_team_deleted';

    public const AUDIT_MEMBERS_CHANGED = 'support_team_members_changed';

    public const AUDIT_ROUTES_CHANGED = 'support_team_routes_changed';

    /** The form's `max` and the column's width, in one place. */
    public const NAME_MAX = 120;

    /**
     * How many teams one merchant may have.
     *
     * A BOUND RATHER THAN A POLICY, and it is here because the screen renders every team with a
     * member checkbox per colleague: without a ceiling a scripted caller could make the support
     * screen unopenable for the merchant who owns it, which is a denial of service a merchant
     * performs on themselves. Twelve is above any plausible desk — the four role templates
     * `IAM-001` ships for the whole PLATFORM are four — and the refusal names the limit.
     */
    public const MAX_TEAMS = 12;

    private static ?bool $available = null;

    /**
     * Whether the capability is installed here.
     *
     * ALL THREE TABLES, not just the first. The migration creates them under three separate
     * `hasTable()` guards precisely because an interrupted `migrate` can leave one behind, and a
     * capability that reports itself available with `support_team_routes` missing would answer
     * HTTP 500 on the screen rather than *"not available on this installation"*.
     */
    public static function available(): bool
    {
        if (self::$available === null) {
            self::$available = Schema::hasTable(self::TABLE_TEAMS)
                && Schema::hasTable(self::TABLE_MEMBERS)
                && Schema::hasTable(self::TABLE_ROUTES);
        }

        return self::$available;
    }

    /** For tests, which build and drop these tables inside one process. */
    public static function forgetSchemaMemo(): void
    {
        self::$available = null;
    }

    /**
     * This merchant's teams, oldest first, each with its stored membership and claimed kinds.
     *
     * Oldest first because a merchant builds their desk in the order they think of it, and a list
     * that re-sorts itself on every save is a list nobody can scan.
     *
     * @return list<object{id:int,name:string,member_ids:list<int>,kinds:list<string>}>
     */
    /**
     * A SUB-SELECT OF THIS OWNER'S TEAM IDS, so a statement against a table with NO `owner_id`
     * COLUMN carries the tenant predicate in its own SQL.
     *
     * `support_team_members` is keyed on `support_team_id` alone -- the team is what owns the row,
     * and duplicating the owner onto it would be a second copy of one fact that could disagree
     * with the first. The consequence is that a member statement has no tenant predicate to write,
     * so until this helper existed the three member statements were confined only by the fact that
     * every caller resolves its team through `find($ownerId, $teamId)` first.
     *
     * THAT IS THE SHAPE `ServiceLayerRawQueryInventoryTest` REFUSES TO TAKE ON TRUST, in its own
     * words: *"if the reason is 'the caller checks', add a caller ratchet ... because an
     * unratcheted caller is the whole shape of this risk."* Making the predicate part of the
     * statement is the stronger answer than ratcheting the callers: a future caller that forgets
     * to resolve the team still cannot read, delete or move another tenant's membership, because
     * the `support_team_id` has to be one of this owner's teams for the row to match at all.
     *
     * AN INSERT CANNOT CARRY A PREDICATE, so the one member INSERT still rests on its caller
     * having resolved the team; it is declared on exactly those terms in that census.
     */
    private static function ownedTeamIds(int $ownerId): \Closure
    {
        return static function ($query) use ($ownerId) {
            $query->select('id')->from(self::TABLE_TEAMS)->where('owner_id', $ownerId);
        };
    }

    public static function forOwner(int $ownerId): array
    {
        if ($ownerId <= 0 || ! self::available()) {
            return [];
        }

        $teams = DB::table(self::TABLE_TEAMS)
            ->where('owner_id', $ownerId)
            ->orderBy('id')
            ->get();

        if ($teams->isEmpty()) {
            return [];
        }

        $ids = $teams->pluck('id')->map(fn ($id) => (int) $id)->all();

        /* ONE QUERY EACH FOR MEMBERS AND ROUTES, confined by the TEAM ids this owner has — so the
           second query cannot return another tenant's rows even if a team id were wrong. The
           member read names the owner through `ownedTeamIds()` rather than through `$ids`: the two
           sets are the same rows, and the sub-select puts the tenant predicate in the SQL instead
           of in this method's control flow. */
        $members = [];

        foreach (DB::table(self::TABLE_MEMBERS)->whereIn('support_team_id', self::ownedTeamIds($ownerId))->orderBy('id')->get() as $row) {
            $members[(int) $row->support_team_id][] = (int) $row->user_id;
        }

        $routes = [];

        foreach (DB::table(self::TABLE_ROUTES)->where('owner_id', $ownerId)->whereIn('support_team_id', $ids)->get() as $row) {
            $routes[(int) $row->support_team_id][] = (string) $row->subject_kind;
        }

        $out = [];

        foreach ($teams as $team) {
            $id = (int) $team->id;

            $out[] = (object) [
                'id' => $id,
                'name' => (string) $team->name,
                'member_ids' => $members[$id] ?? [],
                'kinds' => self::orderedKinds($routes[$id] ?? []),
            ];
        }

        return $out;
    }

    /** One team of this merchant's, or null. The `owner_id` predicate is part of the lookup. */
    public static function find(int $ownerId, int $teamId): ?object
    {
        foreach (self::forOwner($ownerId) as $team) {
            if ($team->id === $teamId) {
                return $team;
            }
        }

        return null;
    }

    /**
     * Create a team.
     *
     * @return int the new team's id
     *
     * @throws InvalidArgumentException naming the clause that refused
     */
    public static function create(int $ownerId, string $name, ?int $actorId = null): int
    {
        self::assertInstalled();

        $name = self::assertName($ownerId, $name, null);

        if (count(self::forOwner($ownerId)) >= self::MAX_TEAMS) {
            /* A `:count` PLACEHOLDER AND NOT CONCATENATION. The controller hands these messages to
               `__()`, and a concatenated sentence is a string no catalogue can ever hold — so the
               Arabic merchant would read the English. The controller passes `count` and `max` on
               every refusal; an unused replacement is ignored. */
            throw new InvalidArgumentException('A store may have at most :count support teams.');
        }

        $now = now();

        $id = (int) DB::table(self::TABLE_TEAMS)->insertGetId([
            'owner_id' => $ownerId,
            'name' => $name,
            'created_by' => $actorId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        self::audit(self::AUDIT_CREATED, $ownerId, [], ['team_id' => $id, 'name' => $name], $actorId);

        return $id;
    }

    /** Rename a team. @throws InvalidArgumentException */
    public static function rename(int $ownerId, int $teamId, string $name, ?int $actorId = null): void
    {
        self::assertInstalled();

        $team = self::find($ownerId, $teamId);

        if ($team === null) {
            throw new InvalidArgumentException('That support team does not belong to this store.');
        }

        $name = self::assertName($ownerId, $name, $teamId);

        if ($name === $team->name) {
            return;
        }

        DB::table(self::TABLE_TEAMS)
            ->where('owner_id', $ownerId)
            ->where('id', $teamId)
            ->update(['name' => $name, 'updated_at' => now()]);

        self::audit(
            self::AUDIT_RENAMED,
            $ownerId,
            ['team_id' => $teamId, 'name' => $team->name],
            ['team_id' => $teamId, 'name' => $name],
            $actorId
        );
    }

    /**
     * Delete a team, its membership and its routes, in ONE transaction.
     *
     * THE ORDER IS NOT WHY THIS IS SAFE — the transaction is. The migration carries no foreign
     * keys (its header says why), so nothing cascades, and three separate statements outside a
     * transaction could leave members pointing at a team that is gone. `SupportTeamRoutingTest`
     * asserts the absence of all three afterwards rather than trusting the call order.
     *
     * THE ROUTES GO WITH IT, WHICH MEANS A QUEUE CAN BECOME UNROUTED. That is the honest outcome:
     * the alternative — silently moving the orphaned kind to some other team — would put work in
     * front of people nobody chose. An unrouted kind falls to the merchant's default team, and with
     * no default team the ticket is simply unrouted and the screen says so.
     *
     * @throws InvalidArgumentException
     */
    public static function delete(int $ownerId, int $teamId, ?int $actorId = null): void
    {
        self::assertInstalled();

        $team = self::find($ownerId, $teamId);

        if ($team === null) {
            throw new InvalidArgumentException('That support team does not belong to this store.');
        }

        DB::transaction(static function () use ($ownerId, $teamId) {
            DB::table(self::TABLE_ROUTES)->where('owner_id', $ownerId)->where('support_team_id', $teamId)->delete();
            // The membership table has no owner column, so the owner is named by sub-select: a
            // team id that is not this owner's matches no row rather than deleting one.
            DB::table(self::TABLE_MEMBERS)->where('support_team_id', $teamId)->whereIn('support_team_id', self::ownedTeamIds($ownerId))->delete();
            DB::table(self::TABLE_TEAMS)->where('owner_id', $ownerId)->where('id', $teamId)->delete();
        });

        self::audit(
            self::AUDIT_DELETED,
            $ownerId,
            ['team_id' => $teamId, 'name' => $team->name, 'members' => $team->member_ids, 'kinds' => $team->kinds],
            [],
            $actorId
        );
    }

    /**
     * Replace a team's membership with exactly these people.
     *
     * `$assignable` IS THE CALLER'S LIST AND THE ONLY ADMISSIBLE SET. A `users.id` from request
     * input is CLAUDE.md's single most productive defect shape in this codebase, so this method
     * refuses anything outside the list rather than filtering it out: a merchant who submitted a
     * colleague the desk would not let them assign has asked for something the product does not
     * offer, and silently dropping it would show them a team they did not build.
     *
     * @param  list<int>  $userIds
     * @param  list<int>  $assignable
     *
     * @throws InvalidArgumentException
     */
    public static function setMembers(int $ownerId, int $teamId, array $userIds, array $assignable, ?int $actorId = null): void
    {
        self::assertInstalled();

        $team = self::find($ownerId, $teamId);

        if ($team === null) {
            throw new InvalidArgumentException('That support team does not belong to this store.');
        }

        $wanted = [];

        foreach ($userIds as $candidate) {
            if (! is_numeric($candidate)) {
                throw new InvalidArgumentException('A team member must be named by id.');
            }

            $id = (int) $candidate;

            if (! in_array($id, $assignable, true)) {
                throw new InvalidArgumentException('That is not a member of this team.');
            }

            $wanted[$id] = true;
        }

        $wanted = array_keys($wanted);
        sort($wanted);

        $before = $team->member_ids;
        sort($before);

        if ($wanted === $before) {
            return;
        }

        $now = now();

        DB::transaction(static function () use ($ownerId, $teamId, $wanted, $actorId, $now) {
            // Owner-predicated by sub-select, as `delete()` is and for the same reason.
            DB::table(self::TABLE_MEMBERS)->where('support_team_id', $teamId)->whereIn('support_team_id', self::ownedTeamIds($ownerId))->delete();

            foreach ($wanted as $id) {
                DB::table(self::TABLE_MEMBERS)->insert([
                    'support_team_id' => $teamId,
                    'user_id' => $id,
                    'created_by' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });

        self::audit(
            self::AUDIT_MEMBERS_CHANGED,
            $ownerId,
            ['team_id' => $teamId, 'members' => $before],
            ['team_id' => $teamId, 'members' => $wanted],
            $actorId
        );
    }

    /**
     * Claim exactly these subject kinds for this team, MOVING any that another team holds.
     *
     * See this class's header for why a move rather than a refusal. The audit row names the team a
     * kind came FROM, which is the only record of why a queue stopped arriving somewhere.
     *
     * @param  list<string>  $kinds  members of `SupportSubjectKinds::ROUTABLE`
     *
     * @throws InvalidArgumentException
     */
    public static function setRoutes(int $ownerId, int $teamId, array $kinds, ?int $actorId = null): void
    {
        self::assertInstalled();

        $team = self::find($ownerId, $teamId);

        if ($team === null) {
            throw new InvalidArgumentException('That support team does not belong to this store.');
        }

        $wanted = [];

        foreach ($kinds as $kind) {
            if (! is_string($kind) || ! SupportSubjectKinds::isRoutable($kind)) {
                throw new InvalidArgumentException('That is not a queue this desk routes.');
            }

            $wanted[$kind] = true;
        }

        $wanted = self::orderedKinds(array_keys($wanted));
        $before = $team->kinds;

        if ($wanted === $before) {
            return;
        }

        /* WHERE EACH CLAIMED KIND IS COMING FROM, read before anything is written, so the audit row
           can name it. Keyed by kind; a kind nobody holds is simply absent. */
        $movedFrom = [];

        foreach (DB::table(self::TABLE_ROUTES)->where('owner_id', $ownerId)->get() as $row) {
            $kind = (string) $row->subject_kind;

            if (in_array($kind, $wanted, true) && (int) $row->support_team_id !== $teamId) {
                $movedFrom[$kind] = (int) $row->support_team_id;
            }
        }

        $now = now();

        DB::transaction(static function () use ($ownerId, $teamId, $wanted, $actorId, $now) {
            /* THIS TEAM'S OWN ROUTES GO FIRST, then the claimed kinds are taken from whoever holds
               them. Both deletes carry `owner_id`, so neither can touch another tenant's routing. */
            DB::table(self::TABLE_ROUTES)->where('owner_id', $ownerId)->where('support_team_id', $teamId)->delete();

            if ($wanted !== []) {
                DB::table(self::TABLE_ROUTES)->where('owner_id', $ownerId)->whereIn('subject_kind', $wanted)->delete();
            }

            foreach ($wanted as $kind) {
                DB::table(self::TABLE_ROUTES)->insert([
                    'owner_id' => $ownerId,
                    'subject_kind' => $kind,
                    'support_team_id' => $teamId,
                    'created_by' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });

        self::audit(
            self::AUDIT_ROUTES_CHANGED,
            $ownerId,
            ['team_id' => $teamId, 'kinds' => $before],
            ['team_id' => $teamId, 'kinds' => $wanted, 'taken_from' => $movedFrom],
            $actorId
        );
    }

    /**
     * Which team takes this kind for this merchant, or null.
     *
     * ONE ROW BY CONSTRUCTION — `support_team_routes_owner_kind_unique`. The `limit(1)` is not what
     * makes it unambiguous; the index is.
     */
    public static function teamIdForKind(int $ownerId, string $kind): ?int
    {
        if ($ownerId <= 0 || ! self::available() || ! SupportSubjectKinds::isRoutable($kind)) {
            return null;
        }

        $row = DB::table(self::TABLE_ROUTES)
            ->where('owner_id', $ownerId)
            ->where('subject_kind', $kind)
            ->first();

        return $row === null ? null : (int) $row->support_team_id;
    }

    /**
     * THE ROUTING RULE, END TO END: the team that should answer this ticket, or null.
     *
     * The kind's own team first, then the merchant's default team (the holder of the reserved `*`),
     * then nothing. Null is a real answer the screen renders — a desk with no teams is the shipped
     * state and must not look like an error.
     *
     * TAKES THE TICKET ROW, never an id: `SupportTicket` IS in `config/tenancy.php`'s
     * `scoped_models`, so a `find()` here would answer against whichever tenant happened to be
     * resolved rather than against the table — CLAUDE.md's measured false-reading shape. The caller
     * already holds a ticket it confined.
     */
    public static function teamForTicket(int $ownerId, ?object $ticket): ?object
    {
        if ($ownerId <= 0 || ! self::available()) {
            return null;
        }

        $kind = SupportSubjectKinds::forTicket($ticket);

        $teamId = self::teamIdForKind($ownerId, $kind)
            ?? self::teamIdForKind($ownerId, SupportSubjectKinds::FALLBACK);

        return $teamId === null ? null : self::find($ownerId, $teamId);
    }

    /**
     * This team's members, intersected with the assignable set the caller supplies and in THAT
     * list's order.
     *
     * The caller's order, not the stored one, so the ticket screen lists a team's people in the
     * same order as the full dropdown beneath it — see the header for why a departed colleague
     * disappears here without a cascade.
     *
     * @param  list<int>  $assignable
     * @return list<int>
     */
    public static function membersOf(int $ownerId, int $teamId, array $assignable): array
    {
        $team = self::find($ownerId, $teamId);

        if ($team === null) {
            return [];
        }

        $out = [];

        foreach ($assignable as $candidate) {
            if (in_array((int) $candidate, $team->member_ids, true)) {
                $out[] = (int) $candidate;
            }
        }

        return $out;
    }

    /**
     * Which kinds are currently claimed, and by which team. For the screen, so a tick that will
     * MOVE a queue is visibly a move rather than a surprise.
     *
     * @return array<string, int> kind => team id
     */
    public static function claimedKinds(int $ownerId): array
    {
        if ($ownerId <= 0 || ! self::available()) {
            return [];
        }

        $out = [];

        foreach (DB::table(self::TABLE_ROUTES)->where('owner_id', $ownerId)->get() as $row) {
            $out[(string) $row->subject_kind] = (int) $row->support_team_id;
        }

        return $out;
    }

    /* ---------------------------------------------------------------------------------------- */

    /**
     * `ROUTABLE`'s own order, so two teams holding the same kinds store and render them
     * identically — the `OperatorCapabilities::sanitise()` argument: an audit row's before/after
     * must not be noise from a reordered form post.
     *
     * @param  list<string>  $kinds
     * @return list<string>
     */
    private static function orderedKinds(array $kinds): array
    {
        $out = [];

        foreach (SupportSubjectKinds::ROUTABLE as $kind) {
            if (in_array($kind, $kinds, true)) {
                $out[] = $kind;
            }
        }

        return $out;
    }

    /** @throws InvalidArgumentException when a name is empty, too long, or already this merchant's */
    private static function assertName(int $ownerId, string $name, ?int $exceptTeamId): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        if ($name === '') {
            throw new InvalidArgumentException('A support team needs a name.');
        }

        if (mb_strlen($name) > self::NAME_MAX) {
            throw new InvalidArgumentException('A support team name may be at most :max characters.');
        }

        /*
         * CHECKED HERE **AND** GUARANTEED BY `support_teams_owner_name_unique`. The check is for
         * the message — a merchant gets "you already have a team called that" rather than a 500 —
         * and the index is the control, because two requests can both read "no such name" and both
         * insert. Same division as `support_ticket_assignments`.
         *
         * CASE-INSENSITIVE ON PURPOSE: "Orders" and "orders" are the same team to everyone reading
         * the screen. MySQL's default collation would refuse the second anyway and SQLite would
         * accept it, so without this the two engines would disagree — the type-affinity divergence
         * CLAUDE.md records hiding P01-SEC-13, in its collation form.
         */
        $clash = DB::table(self::TABLE_TEAMS)
            ->where('owner_id', $ownerId)
            ->when($exceptTeamId !== null, fn ($q) => $q->where('id', '!=', $exceptTeamId))
            ->get()
            ->first(fn ($row) => mb_strtolower(trim((string) $row->name)) === mb_strtolower($name));

        if ($clash !== null) {
            throw new InvalidArgumentException('This store already has a support team with that name.');
        }

        return $name;
    }

    /** @throws InvalidArgumentException when the migration has not run here */
    private static function assertInstalled(): void
    {
        if (! self::available()) {
            throw new InvalidArgumentException('Support teams are not available on this installation.');
        }
    }

    /**
     * One `audit_logs` row per transition, with the TENANT ROOT as the subject.
     *
     * The root rather than nothing, so `AuditAttribution::storeFor()` can file the row under the
     * right store: an operator acting on a merchant's desk would otherwise be attributed to the
     * fabricated store `1` that `getCurrentStore()` returns for `type === 'super admin'`.
     */
    private static function audit(string $action, int $ownerId, array $old, array $new, ?int $actorId): void
    {
        $actor = $actorId === null ? null : User::find($actorId);

        AuditLog::record(
            $action,
            User::find($ownerId),
            $old,
            $new,
            $actor instanceof User ? $actor : null,
        );
    }
}
