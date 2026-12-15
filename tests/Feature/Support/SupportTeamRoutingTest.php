<?php

namespace Tests\Feature\Support;

use App\Http\Controllers\SupportTeamController;
use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\SupportTeams;
use App\Support\SupportDesk\SupportSubjectKinds;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `SUPPORT-001` GAP (a), THE TEAM HALF — A GROUPING, A MEMBERSHIP, AND WHICH QUEUE IT ANSWERS.
 * =================================================================================================
 *
 * The assignee and SLA halves landed on 2026-12-05. That migration's header stated exactly what it
 * was leaving out and why:
 *
 *     *"**A SUPPORT TEAM** is a grouping — a name, a membership, and a routing rule that decides
 *      which team a ticket lands in. None of that vocabulary has been ruled on, and a team table
 *      invented here would have to be migrated again once it is."*
 *
 * It is ruled on now, in `App\Support\SupportDesk\SupportSubjectKinds`, which carries the decision
 * and the measurement behind it: **there is no category, department, topic or priority column on
 * `support_tickets`**, so a routing rule may only read a column the table already has. Three
 * queues come out of that, plus a reserved fallback key.
 *
 * **VIDEOS AND THE PLATFORM→MERCHANT KNOWLEDGE BASE ARE STILL NOT BUILT**, and that boundary is
 * still the owner's: gap (c) records that they overlap Phase 03's separately scoped bilingual
 * Documentation Center. Named as not attempted rather than guessed at — unchanged by this slice.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHERE THE RISK IS, AND HOW EACH PIECE OF IT IS DRIVEN
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **A TEAM ID AND A USER ID BOTH ARRIVE FROM REQUEST INPUT**, which CLAUDE.md records as the
 *    single most productive defect shape in this codebase. So every door is driven from the wrong
 *    tenant as well as the right one, and the member door is driven with another tenant's staff id.
 *
 * 2. **THE TENANT KEY IS NOT `store_id`.** Teams hang off the tenant ROOT, because
 *    `support_tickets.store_id` is nullable and null-store rows demonstrably exist — a team keyed
 *    on the store would be unreachable for exactly the oldest tickets. That makes `owner_id` the
 *    only predicate, and there is no `StoreScope` to fall back on; `null_tenant => 'open'` means a
 *    scope would add nothing anyway for a principal that resolves no tenant.
 *
 * 3. **EVERY DOOR'S REFUSAL IS BEHIND A REDIRECTING GUARD**, so the handlers are called DIRECTLY
 *    (`GAP-307`: a handler-level check behind an `abort()`ing or redirecting middleware is
 *    invisible to an HTTP test, because the route answers the same whether or not the handler
 *    checks anything). And every refusal is asserted on its REASON, never on 302: a 302 from a
 *    permission and a 302 from a missing team are the same status and opposite facts.
 *
 * 4. **THE READS ARE RAW.** `SupportTicket` is in `config/tenancy.php`'s `scoped_models` and really
 *    filters, so a model read in a test answers against whichever tenant happens to be resolved
 *    rather than against the table — CLAUDE.md's measured false reading, where a cart test reported
 *    a store-B row deleted while the raw table still held it. Every "it is gone" / "it is there"
 *    assertion here goes through `DB::table()`.
 */
final class SupportTeamRoutingTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $owner;

    private Store $store;

    private User $colleague;

    private User $otherOwner;

    protected function setUp(): void
    {
        parent::setUp();

        SupportTeams::forgetSchemaMemo();

        [$owner, $store] = $this->makeTenant();
        $this->owner = $owner;
        $this->store = $store;
        $this->colleague = $this->makeStaff($this->owner, ['name' => "Mu'tazz O'Keefe"]);

        [$otherOwner] = $this->makeTenant();
        $this->otherOwner = $otherOwner;

        /* BOTH PERMISSIONS, AND THEY ARE DIFFERENT DOORS. The team screen asks
           `Manage Support Ticket`; `SupportTicketController::edit()` asks `Replay Support Ticket`,
           and the two ticket-screen cases below drive THAT handler — without the second one they
           read 302 from the reply permission and say nothing about the routing notice. */
        foreach ([$this->owner, $this->otherOwner] as $tenantOwner) {
            $this->grantPermission(User::find($tenantOwner->id), 'Manage Support Ticket');
            $this->grantPermission(User::find($tenantOwner->id), 'Replay Support Ticket');
        }

        $this->owner = User::find($this->owner->id);
        $this->otherOwner = User::find($this->otherOwner->id);

        (new User)->flushCache();
    }

    /* ---------------------------------------------------------------------------------------- */
    /*  PREMISES                                                                                 */
    /* ---------------------------------------------------------------------------------------- */

    /**
     * PREMISE: ALL THREE TABLES EXIST HERE.
     *
     * `SupportTeams::available()` answers false when any is missing, and every writer then throws
     * *"not available on this installation"* — which would make most refusals below pass for the
     * wrong reason. Asserted first, and asserted per table, because the migration creates them
     * under three separate `hasTable()` guards precisely so an interrupted `migrate` leaves one
     * behind.
     */
    #[Test]
    public function test_premise_the_three_team_tables_exist_in_this_test_database(): void
    {
        foreach ([SupportTeams::TABLE_TEAMS, SupportTeams::TABLE_MEMBERS, SupportTeams::TABLE_ROUTES] as $table) {
            $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable($table), $table.' was not created.');
        }

        $this->assertTrue(SupportTeams::available());
    }

    /**
     * PREMISE, AND THE GUARANTEE THE WHOLE ROUTING TABLE EXISTS FOR: ONE TEAM PER QUEUE, ENFORCED
     * BY THE ENGINE.
     *
     * Driven by inserting the duplicate the service would never write. Without this the "moving a
     * claimed queue" behaviour below could be satisfied by a service that simply inserted a second
     * row, after which routing would answer whichever the engine returned first and nothing would
     * ever report it.
     */
    #[Test]
    public function test_premise_the_engine_refuses_two_teams_on_one_queue(): void
    {
        $a = SupportTeams::create($this->ownerId(), 'Orders', (int) $this->owner->id);
        $b = SupportTeams::create($this->ownerId(), 'Accounts', (int) $this->owner->id);

        SupportTeams::setRoutes($this->ownerId(), $a, [SupportSubjectKinds::ORDER], (int) $this->owner->id);

        $this->expectException(QueryException::class);

        DB::table(SupportTeams::TABLE_ROUTES)->insert([
            'owner_id' => $this->ownerId(),
            'subject_kind' => SupportSubjectKinds::ORDER,
            'support_team_id' => $b,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** PREMISE: and a merchant cannot have two teams of one name either. */
    #[Test]
    public function test_premise_the_engine_refuses_two_teams_of_one_name(): void
    {
        SupportTeams::create($this->ownerId(), 'Orders', (int) $this->owner->id);

        $this->expectException(QueryException::class);

        DB::table(SupportTeams::TABLE_TEAMS)->insert([
            'owner_id' => $this->ownerId(),
            'name' => 'Orders',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /* ---------------------------------------------------------------------------------------- */
    /*  THE ROUTING RULE, END TO END                                                             */
    /* ---------------------------------------------------------------------------------------- */

    /** A ticket reaches the team that claimed its queue. */
    #[Test]
    public function test_a_ticket_reaches_the_team_that_claimed_its_queue(): void
    {
        $orders = SupportTeams::create($this->ownerId(), 'Orders', (int) $this->owner->id);
        $accounts = SupportTeams::create($this->ownerId(), 'Accounts', (int) $this->owner->id);

        SupportTeams::setRoutes($this->ownerId(), $orders, [SupportSubjectKinds::ORDER], (int) $this->owner->id);
        SupportTeams::setRoutes($this->ownerId(), $accounts, [SupportSubjectKinds::SHOPPER], (int) $this->owner->id);

        $orderTicket = (object) ['order_id' => 'ORD-9', 'customer_id' => 4];
        $shopperTicket = (object) ['order_id' => null, 'customer_id' => 4];
        $staffTicket = (object) ['order_id' => null, 'customer_id' => null];

        $this->assertSame($orders, SupportTeams::teamForTicket($this->ownerId(), $orderTicket)?->id);
        $this->assertSame($accounts, SupportTeams::teamForTicket($this->ownerId(), $shopperTicket)?->id);

        /* THE UNCLAIMED QUEUE WITH NO FALLBACK IS UNROUTED, and that is a state rather than an
           error: a desk with no team for a queue must not silently hand the work to a team that
           did not ask for it. */
        $this->assertNull(SupportTeams::teamForTicket($this->ownerId(), $staffTicket));
    }

    /** With a fallback team, nothing is unrouted. */
    #[Test]
    public function test_the_fallback_team_takes_whatever_no_team_claimed(): void
    {
        $orders = SupportTeams::create($this->ownerId(), 'Orders', (int) $this->owner->id);
        $everything = SupportTeams::create($this->ownerId(), 'Front desk', (int) $this->owner->id);

        SupportTeams::setRoutes($this->ownerId(), $orders, [SupportSubjectKinds::ORDER], (int) $this->owner->id);
        SupportTeams::setRoutes($this->ownerId(), $everything, [SupportSubjectKinds::FALLBACK], (int) $this->owner->id);

        $this->assertSame(
            $everything,
            SupportTeams::teamForTicket($this->ownerId(), (object) ['order_id' => null, 'customer_id' => null])?->id,
            'an unclaimed queue did not fall through to the fallback team.'
        );

        /* AND THE FALLBACK DOES NOT OVERRIDE A CLAIM — without this the case above is satisfied by
           a rule that always answers the fallback. */
        $this->assertSame(
            $orders,
            SupportTeams::teamForTicket($this->ownerId(), (object) ['order_id' => 'ORD-9', 'customer_id' => null])?->id,
            'the fallback team took a queue another team had claimed.'
        );
    }

    /**
     * CLAIMING A QUEUE ANOTHER TEAM HOLDS MOVES IT, AND THE AUDIT ROW SAYS WHERE FROM.
     *
     * The product decision is argued in `SupportTeams`' header: a refusal would make the correct
     * use of this control require two screens in a particular order. The audit row naming the
     * source team is what makes *"why did my order tickets stop arriving here"* answerable, so it
     * is asserted rather than assumed.
     */
    #[Test]
    public function test_claiming_a_queue_another_team_holds_moves_it_and_records_where_from(): void
    {
        $orders = SupportTeams::create($this->ownerId(), 'Orders', (int) $this->owner->id);
        $newDesk = SupportTeams::create($this->ownerId(), 'Returns', (int) $this->owner->id);

        SupportTeams::setRoutes($this->ownerId(), $orders, [SupportSubjectKinds::ORDER], (int) $this->owner->id);
        SupportTeams::setRoutes($this->ownerId(), $newDesk, [SupportSubjectKinds::ORDER], (int) $this->owner->id);

        $this->assertSame([], SupportTeams::find($this->ownerId(), $orders)->kinds,
            'the old team still claims the queue, so the engine would have had to hold two rows.');

        $this->assertSame([SupportSubjectKinds::ORDER], SupportTeams::find($this->ownerId(), $newDesk)->kinds);

        $row = DB::table('audit_logs')
            ->where('action', SupportTeams::AUDIT_ROUTES_CHANGED)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($row);

        $new = json_decode((string) $row->new_values, true);

        $this->assertSame(
            [SupportSubjectKinds::ORDER => $orders],
            $new['taken_from'] ?? null,
            'the audit row does not name the team the queue was taken from, so a merchant cannot '
            . 'find out why work stopped arriving there.'
        );
    }

    /** Claimed kinds are stored in one canonical order, so an audit diff is not form noise. */
    #[Test]
    public function test_the_same_queues_submitted_in_any_order_store_identically(): void
    {
        $a = SupportTeams::create($this->ownerId(), 'A', (int) $this->owner->id);

        SupportTeams::setRoutes($this->ownerId(), $a, [SupportSubjectKinds::GENERAL, SupportSubjectKinds::ORDER], (int) $this->owner->id);
        $first = SupportTeams::find($this->ownerId(), $a)->kinds;

        $before = DB::table('audit_logs')->where('action', SupportTeams::AUDIT_ROUTES_CHANGED)->count();

        /* BOTH ORDERS ARE RE-SUBMITTED, AND THAT IS NOT BELT-AND-BRACES — IT IS WHAT THE CASE
           MEASURES. Submitting only the reverse of the first call leaves the test agreeing with the
           canonical order by luck: whichever of the two orders `orderedKinds()` happens to produce
           is the one the stored row already holds, so a service that stored the CALLER's order
           still short-circuits and writes nothing. Measured — mutation 9 of
           `mutate-support001-teams.py` SURVIVED against the single-resubmission form. One of these
           two calls is in the non-canonical order whichever way round that order is, so the case
           no longer depends on knowing which. */
        foreach ([
            [SupportSubjectKinds::ORDER, SupportSubjectKinds::GENERAL],
            [SupportSubjectKinds::GENERAL, SupportSubjectKinds::ORDER],
        ] as $resubmission) {
            SupportTeams::setRoutes($this->ownerId(), $a, $resubmission, (int) $this->owner->id);

            $this->assertSame($first, SupportTeams::find($this->ownerId(), $a)->kinds);

            $this->assertSame(
                $before,
                DB::table('audit_logs')->where('action', SupportTeams::AUDIT_ROUTES_CHANGED)->count(),
                'the same set submitted in a different order wrote an audit row, so the trail '
                . 'reports changes nobody made.'
            );
        }
    }

    /* ---------------------------------------------------------------------------------------- */
    /*  TENANCY                                                                                  */
    /* ---------------------------------------------------------------------------------------- */

    /**
     * A MERCHANT CANNOT SEE, RENAME, DELETE, STAFF OR RE-ROUTE ANOTHER MERCHANT'S TEAM.
     *
     * Every door in one case, because the predicate is the same in each and a door added later
     * without it would otherwise be caught by nothing. The service is driven directly: the
     * predicate is INSIDE the lookup, so the refusal is not a check that could be reordered away.
     */
    #[Test]
    public function test_a_merchant_cannot_touch_another_merchants_team(): void
    {
        $theirs = SupportTeams::create((int) $this->otherOwner->id, 'Their desk', (int) $this->otherOwner->id);

        $this->assertNull(SupportTeams::find($this->ownerId(), $theirs),
            'another merchant\'s team is visible to this one.');

        $this->assertSame([], array_map(
            static fn ($team) => $team->id,
            SupportTeams::forOwner($this->ownerId())
        ), 'the team list carries a team this merchant does not own.');

        foreach ([
            'rename' => fn () => SupportTeams::rename($this->ownerId(), $theirs, 'Mine now', (int) $this->owner->id),
            'delete' => fn () => SupportTeams::delete($this->ownerId(), $theirs, (int) $this->owner->id),
            'members' => fn () => SupportTeams::setMembers($this->ownerId(), $theirs, [(int) $this->colleague->id], [(int) $this->colleague->id], (int) $this->owner->id),
            'routes' => fn () => SupportTeams::setRoutes($this->ownerId(), $theirs, [SupportSubjectKinds::ORDER], (int) $this->owner->id),
        ] as $door => $probe) {
            try {
                $probe();
                $this->fail($door.' acted on another merchant\'s team.');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('does not belong to this store', $e->getMessage(),
                    $door.' refused for some other reason, so this case does not measure the tenant '
                    . 'predicate.');
            }
        }

        /* THE ROW IS UNTOUCHED — raw, because the refusals above would also "pass" if one of them
           had thrown after writing. */
        $after = DB::table(SupportTeams::TABLE_TEAMS)->where('id', $theirs)->first();

        $this->assertNotNull($after);
        $this->assertSame('Their desk', (string) $after->name);
        $this->assertSame(0, DB::table(SupportTeams::TABLE_MEMBERS)->where('support_team_id', $theirs)->count());
        $this->assertSame(0, DB::table(SupportTeams::TABLE_ROUTES)->where('support_team_id', $theirs)->count());
    }

    /** ANOTHER TENANT'S STAFF MEMBER CANNOT BE PUT IN A TEAM. */
    #[Test]
    public function test_another_tenants_staff_member_cannot_be_added_to_a_team(): void
    {
        $theirStaff = $this->makeStaff($this->otherOwner);
        $team = SupportTeams::create($this->ownerId(), 'Orders', (int) $this->owner->id);

        try {
            SupportTeams::setMembers(
                $this->ownerId(),
                $team,
                [(int) $theirStaff->id],
                [(int) $this->colleague->id, (int) $this->owner->id],
                (int) $this->owner->id
            );
            $this->fail('another tenant\'s staff member was added to a team.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('not a member of this team', $e->getMessage());
        }

        $this->assertSame(0, DB::table(SupportTeams::TABLE_MEMBERS)->where('support_team_id', $team)->count());
    }

    /** Two merchants may both have a team of the same name — the uniqueness is per owner. */
    #[Test]
    public function test_two_merchants_may_each_have_a_team_of_the_same_name(): void
    {
        SupportTeams::create($this->ownerId(), 'Orders', (int) $this->owner->id);
        $theirs = SupportTeams::create((int) $this->otherOwner->id, 'Orders', (int) $this->otherOwner->id);

        $this->assertNotNull(SupportTeams::find((int) $this->otherOwner->id, $theirs));
        $this->assertSame(1, DB::table(SupportTeams::TABLE_TEAMS)->where('owner_id', $this->ownerId())->count());
    }

    /** And a queue claimed by one merchant's team is still claimable by the other's. */
    #[Test]
    public function test_a_queue_claimed_by_one_merchant_is_still_free_for_another(): void
    {
        $mine = SupportTeams::create($this->ownerId(), 'Orders', (int) $this->owner->id);
        $theirs = SupportTeams::create((int) $this->otherOwner->id, 'Orders', (int) $this->otherOwner->id);

        SupportTeams::setRoutes($this->ownerId(), $mine, [SupportSubjectKinds::ORDER], (int) $this->owner->id);
        SupportTeams::setRoutes((int) $this->otherOwner->id, $theirs, [SupportSubjectKinds::ORDER], (int) $this->otherOwner->id);

        $this->assertSame($mine, SupportTeams::teamIdForKind($this->ownerId(), SupportSubjectKinds::ORDER));
        $this->assertSame($theirs, SupportTeams::teamIdForKind((int) $this->otherOwner->id, SupportSubjectKinds::ORDER));
    }

    /* ---------------------------------------------------------------------------------------- */
    /*  THE WRITER'S OTHER REFUSALS                                                              */
    /* ---------------------------------------------------------------------------------------- */

    #[Test]
    public function test_a_team_needs_a_name_and_the_name_is_bounded(): void
    {
        foreach (['', '   ', "\t\n"] as $blank) {
            try {
                SupportTeams::create($this->ownerId(), $blank, (int) $this->owner->id);
                $this->fail('a team was created with a blank name.');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('needs a name', $e->getMessage());
            }
        }

        try {
            SupportTeams::create($this->ownerId(), str_repeat('a', SupportTeams::NAME_MAX + 1), (int) $this->owner->id);
            $this->fail('a team name longer than the column was accepted.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString(':max characters', $e->getMessage(),
                'the length refusal does not carry a placeholder, so `__()` can never translate it '
                . 'and the Arabic merchant reads the English.');
        }

        $this->assertSame(0, DB::table(SupportTeams::TABLE_TEAMS)->where('owner_id', $this->ownerId())->count());
    }

    /** A duplicate name is refused with a readable reason, case-insensitively, and whitespace-folded. */
    #[Test]
    public function test_a_duplicate_team_name_is_refused_before_the_engine_has_to(): void
    {
        SupportTeams::create($this->ownerId(), 'Orders', (int) $this->owner->id);

        foreach (['Orders', 'orders', 'ORDERS', '  Orders  ', "Orders\tdesk" === 'x' ? 'x' : 'Orders  '] as $candidate) {
            try {
                SupportTeams::create($this->ownerId(), $candidate, (int) $this->owner->id);
                $this->fail('a duplicate team name was accepted: '.var_export($candidate, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('already has a support team with that name', $e->getMessage());
            }
        }

        $this->assertSame(1, DB::table(SupportTeams::TABLE_TEAMS)->where('owner_id', $this->ownerId())->count());
    }

    /** The ceiling is enforced, and its refusal is translatable. */
    #[Test]
    public function test_a_merchant_cannot_exceed_the_team_ceiling(): void
    {
        for ($i = 0; $i < SupportTeams::MAX_TEAMS; $i++) {
            SupportTeams::create($this->ownerId(), 'Desk '.$i, (int) $this->owner->id);
        }

        try {
            SupportTeams::create($this->ownerId(), 'One too many', (int) $this->owner->id);
            $this->fail('the team ceiling was exceeded.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString(':count support teams', $e->getMessage());
        }

        $this->assertSame(
            SupportTeams::MAX_TEAMS,
            DB::table(SupportTeams::TABLE_TEAMS)->where('owner_id', $this->ownerId())->count()
        );
    }

    /** An unknown queue key is refused rather than dropped. */
    #[Test]
    public function test_an_unknown_queue_is_refused_by_name(): void
    {
        $team = SupportTeams::create($this->ownerId(), 'Orders', (int) $this->owner->id);

        try {
            SupportTeams::setRoutes($this->ownerId(), $team, ['billing_disputes'], (int) $this->owner->id);
            $this->fail('an invented queue was accepted.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('not a queue this desk routes', $e->getMessage());
        }

        $this->assertSame(0, DB::table(SupportTeams::TABLE_ROUTES)->where('owner_id', $this->ownerId())->count());
    }

    /**
     * DELETING A TEAM TAKES ITS MEMBERSHIP AND ITS ROUTES, AND LEAVES THE QUEUE UNROUTED.
     *
     * The tables carry no foreign keys — the migration's header argues why — so nothing cascades
     * and the service has to do it in one transaction. Asserted on the ROWS rather than on the
     * call order.
     */
    #[Test]
    public function test_deleting_a_team_removes_its_members_and_its_routes(): void
    {
        $team = SupportTeams::create($this->ownerId(), 'Orders', (int) $this->owner->id);

        SupportTeams::setMembers($this->ownerId(), $team, [(int) $this->colleague->id], [(int) $this->colleague->id], (int) $this->owner->id);
        SupportTeams::setRoutes($this->ownerId(), $team, [SupportSubjectKinds::ORDER], (int) $this->owner->id);

        $this->assertSame(1, DB::table(SupportTeams::TABLE_MEMBERS)->where('support_team_id', $team)->count());
        $this->assertSame(1, DB::table(SupportTeams::TABLE_ROUTES)->where('support_team_id', $team)->count());

        SupportTeams::delete($this->ownerId(), $team, (int) $this->owner->id);

        $this->assertSame(0, DB::table(SupportTeams::TABLE_TEAMS)->where('id', $team)->count());
        $this->assertSame(0, DB::table(SupportTeams::TABLE_MEMBERS)->where('support_team_id', $team)->count(),
            'the membership outlived the team, and nothing cascades here.');
        $this->assertSame(0, DB::table(SupportTeams::TABLE_ROUTES)->where('support_team_id', $team)->count(),
            'the routing row outlived the team, so a ticket would route to a team that is gone.');

        $this->assertNull(
            SupportTeams::teamForTicket($this->ownerId(), (object) ['order_id' => 'ORD-9', 'customer_id' => null]),
            'the queue still routes somewhere after its only team was deleted.'
        );
    }

    /** A departed colleague stops being offered without anything deleting their row. */
    #[Test]
    public function test_a_colleague_no_longer_assignable_is_filtered_out_rather_than_deleted(): void
    {
        $team = SupportTeams::create($this->ownerId(), 'Orders', (int) $this->owner->id);

        SupportTeams::setMembers($this->ownerId(), $team, [(int) $this->colleague->id], [(int) $this->colleague->id], (int) $this->owner->id);

        $this->assertSame(
            [(int) $this->colleague->id],
            SupportTeams::membersOf($this->ownerId(), $team, [(int) $this->colleague->id])
        );

        /* THE SAME TEAM, ASKED WITH THE COLLEAGUE OUT OF THE ASSIGNABLE SET. */
        $this->assertSame([], SupportTeams::membersOf($this->ownerId(), $team, [(int) $this->owner->id]));

        $this->assertSame(1, DB::table(SupportTeams::TABLE_MEMBERS)->where('support_team_id', $team)->count(),
            'the read deleted the stored membership, so a report became a mutation.');
    }

    /** Every transition reaches the central audit log, with the actor of that step. */
    #[Test]
    public function test_every_team_transition_reaches_the_central_audit_log(): void
    {
        $ownerId = $this->ownerId();

        $team = SupportTeams::create($ownerId, 'Orders', (int) $this->owner->id);
        SupportTeams::rename($ownerId, $team, 'Order problems', (int) $this->colleague->id);
        SupportTeams::setMembers($ownerId, $team, [(int) $this->colleague->id], [(int) $this->colleague->id], (int) $this->owner->id);
        SupportTeams::setRoutes($ownerId, $team, [SupportSubjectKinds::ORDER], (int) $this->owner->id);
        SupportTeams::delete($ownerId, $team, (int) $this->colleague->id);

        $rows = DB::table('audit_logs')
            ->whereIn('action', [
                SupportTeams::AUDIT_CREATED,
                SupportTeams::AUDIT_RENAMED,
                SupportTeams::AUDIT_MEMBERS_CHANGED,
                SupportTeams::AUDIT_ROUTES_CHANGED,
                SupportTeams::AUDIT_DELETED,
            ])
            ->orderBy('id')
            ->get();

        $this->assertSame([
            SupportTeams::AUDIT_CREATED,
            SupportTeams::AUDIT_RENAMED,
            SupportTeams::AUDIT_MEMBERS_CHANGED,
            SupportTeams::AUDIT_ROUTES_CHANGED,
            SupportTeams::AUDIT_DELETED,
        ], $rows->pluck('action')->all());

        /* THE ACTOR OF EACH STEP, not the first one: a trail that attributed every change to
           whoever created the team could not evidence who re-routed a queue. */
        $this->assertSame(
            [
                (int) $this->owner->id,
                (int) $this->colleague->id,
                (int) $this->owner->id,
                (int) $this->owner->id,
                (int) $this->colleague->id,
            ],
            $rows->pluck('user_id')->map(fn ($id) => (int) $id)->all()
        );

        /* AND THE SUBJECT IS THE TENANT ROOT, so `AuditAttribution::storeFor()` can file the row
           under a real store rather than under the fabricated `1` an operator's session yields. */
        foreach ($rows as $row) {
            $this->assertSame(User::class, (string) $row->subject_type);
            $this->assertSame($ownerId, (int) $row->subject_id);
        }
    }

    /* ---------------------------------------------------------------------------------------- */
    /*  THE DOORS, DRIVEN DIRECTLY — GAP-307                                                     */
    /* ---------------------------------------------------------------------------------------- */

    /**
     * EVERY HANDLER REFUSES A PRINCIPAL WITHOUT `Manage Support Ticket`, AND A `Customer` TYPED
     * `super admin`.
     *
     * Driven directly, because every refusal on this controller is a REDIRECT behind a redirecting
     * guard: over HTTP a refused request and an admitted-then-redirected one are both 302 to the
     * same place. The `Customer` principal is the measured `GAP-307` shape — `'type'` is in
     * `Customer::$fillable`, so such a row satisfies `UserPolicy::isOperator()` on its own and
     * reached HTTP 200 on `plan.disable`.
     */
    #[Test]
    public function test_every_door_refuses_a_principal_without_the_permission(): void
    {
        $team = SupportTeams::create($this->ownerId(), 'Orders', (int) $this->owner->id);

        $stranger = $this->makeMerchant();

        $customer = Customer::create([
            'name' => 'Imposter',
            'email' => 'support001-imposter-'.uniqid().'@example.com',
            'password' => bcrypt('fixture-only-'.uniqid()),
            'store_id' => (int) $this->store->id,
            'type' => UserPolicy::PLATFORM_ADMIN,
        ]);

        foreach ([['a merchant with no support permission', $stranger], ['a Customer typed super admin', $customer]] as [$label, $principal]) {
            $this->app['auth']->guard('web')->setUser($principal);

            foreach ($this->doorProbes($team) as $door => $probe) {
                $response = $probe();

                $this->assertSame(302, $response->getStatusCode(), $door.' did not refuse '.$label.'.');

                $this->assertSame(
                    __('Permission denied.'),
                    session('error'),
                    $door.' refused '.$label.' for some reason other than the permission, so this '
                    . 'case does not measure the gate. A 302 from a permission and a 302 from a '
                    . 'missing team are the same status and opposite facts.'
                );

                session()->forget('error');
            }

            $this->app['auth']->guard('web')->logout();
        }

        /* NOTHING MOVED. Without this, every refusal above is also what a handler that acted and
           then redirected looks like. */
        $this->assertSame('Orders', (string) DB::table(SupportTeams::TABLE_TEAMS)->where('id', $team)->first()->name);
        $this->assertSame(1, DB::table(SupportTeams::TABLE_TEAMS)->where('owner_id', $this->ownerId())->count());
        $this->assertSame(0, DB::table(SupportTeams::TABLE_MEMBERS)->count());
        $this->assertSame(0, DB::table(SupportTeams::TABLE_ROUTES)->count());
    }

    /**
     * THE PLATFORM OPERATOR IS REFUSED HERE, ON PURPOSE, WITH ITS OWN REASON.
     *
     * Asserted as a POSITIVE property rather than left to look like the operator-ordering mistake
     * CLAUDE.md warns about. A team is keyed on the tenant ROOT, and the operator is type
     * `super admin`, so `actingTenantRoot()` finds none: there is no "operator's support desk" for
     * this screen to show, and admitting them would mean inventing one or letting them edit a
     * merchant's desk through a screen with no merchant selector — which is `SUPPORT-004`'s
     * consented, time-bounded support-access flow, not this.
     *
     * KEYED ON THE OPERATOR'S OWN MESSAGE, which is the discriminator: the permission refusal says
     * something else, so a regression that started refusing the operator for the WRONG reason
     * fails here rather than passing.
     */
    #[Test]
    public function test_the_platform_operator_is_refused_with_its_own_reason(): void
    {
        $operator = $this->makePlatformAdmin();
        $this->grantOperatorGlobalRole($operator);

        /* THE OPERATOR IS GIVEN THE DESK'S PERMISSION ON PURPOSE, because without it the FIRST
           clause of `refuse()` answers and this case measures the permission rather than the
           no-tenant-root clause it exists for. `Utility::addNewData()` does not grant
           `Manage Support Ticket` to the `super admin` role — measured, this case read
           *"Permission denied."* until the grant was added — so the stronger principal is the one
           that reaches the clause under test. */
        $this->grantPermission(User::find($operator->id), 'Manage Support Ticket');
        $operator = User::find($operator->id);

        $this->assertTrue($operator->isAbleTo('Manage Support Ticket'),
            'the operator does not hold the desk permission, so this case measures the permission '
            . 'clause and not the no-tenant-root one.');

        $team = SupportTeams::create($this->ownerId(), 'Orders', (int) $this->owner->id);

        $this->app['auth']->guard('web')->setUser($operator);

        $response = (new SupportTeamController)->index(Request::create('/support-team', 'GET'));

        $this->assertSame(302, $response->getStatusCode());

        $this->assertSame(
            __('Support teams belong to a store. Open a merchant through support access to manage theirs.'),
            session('error'),
            'the operator was refused for some other reason. If the refusal is now the permission '
            . 'one, the operator holds no `Manage Support Ticket` and this case stopped measuring '
            . 'the no-tenant-root clause it exists for.'
        );

        $this->assertSame(1, DB::table(SupportTeams::TABLE_TEAMS)->where('id', $team)->count());
    }

    /** The merchant IS admitted — the positive control for every refusal above. */
    #[Test]
    public function test_the_merchant_reaches_their_own_team_screen(): void
    {
        $team = SupportTeams::create($this->ownerId(), 'Orders', (int) $this->owner->id);

        $this->app['auth']->guard('web')->setUser($this->owner);

        $view = (new SupportTeamController)->index(Request::create('/support-team', 'GET'));

        $this->assertSame('support_team.index', $view->name(),
            'the merchant was not admitted to their own screen, so the refusals above say nothing '
            . 'about the gate.');

        $teams = $view->getData()['teams'];

        $this->assertSame([$team], array_map(static fn ($row) => $row->id, $teams));
    }

    /**
     * THE SCREEN RENDERS, IN BOTH LANGUAGES AND BOTH DIRECTIONS.
     *
     * A VIEW NAME IS NOT A RENDERED PAGE, and this slice's sibling proved it the expensive way: the
     * operator staff screen answered HTTP 500 while its handler test was green, because a
     * JavaScript comment in the view spelled out an empty Blade echo and Blade compiled the prose.
     * So the route is driven and the body is read — and the Arabic arm asserts Arabic TEXT, because
     * `dir="rtl"` comes from the layout and an Arabic page that printed every label in English
     * still carries it.
     */
    #[Test]
    public function test_the_team_screen_renders_in_both_languages(): void
    {
        SupportTeams::create($this->ownerId(), 'Orders', (int) $this->owner->id);

        foreach (['en', 'ar'] as $language) {
            User::where('id', $this->owner->id)->update(['language' => $language]);
            Store::where('id', $this->store->id)->update(['default_language' => $language]);
            (new User)->flushCache();
            (new Store)->flushCache();

            $response = $this->actingAs(User::find($this->owner->id), 'web')->get(route('support_team.index', [], false));

            $response->assertStatus(200);

            $body = $response->getContent();

            $this->assertStringContainsString('data-ss-support-teams', $body,
                'the '.$language.' page answered 200 without the team screen in it, which is what a '
                . 'redirect to the dashboard also looks like.');

            $label = __(SupportSubjectKinds::labelKey(SupportSubjectKinds::ORDER), [], $language);

            $this->assertStringContainsString($label, $body,
                'the '.$language.' page does not print the orders queue\'s own name, so either the '
                . 'catalogue did not resolve or the queue list did not render.');

            $this->assertStringNotContainsString('support_team.kind', $body,
                'the '.$language.' page prints a raw translation key, which is what a missing line '
                . 'renders as — at HTTP 200, with no error.');

            if ($language === 'ar') {
                $this->assertStringContainsString('lang="ar"', $body);
                $this->assertStringContainsString('dir="rtl"', $body);
            }
        }
    }

    /**
     * THE TICKET SCREEN SHOWS THE ROUTED TEAM AND OFFERS ITS PEOPLE FIRST.
     *
     * The point of the whole feature: a team that does not reach the ticket screen is a settings
     * page. Driven over HTTP because what is asserted is the rendered control, and keyed on the
     * `optgroup` label — the only thing in the page that says WHY those names are at the top.
     */
    #[Test]
    public function test_the_ticket_screen_shows_the_routed_team_and_groups_its_members(): void
    {
        $team = SupportTeams::create($this->ownerId(), 'Order problems', (int) $this->owner->id);

        SupportTeams::setMembers($this->ownerId(), $team, [(int) $this->colleague->id], [(int) $this->colleague->id, (int) $this->owner->id], (int) $this->owner->id);
        SupportTeams::setRoutes($this->ownerId(), $team, [SupportSubjectKinds::ORDER], (int) $this->owner->id);

        $ticket = (int) DB::table('support_tickets')->insertGetId([
            'store_id' => (int) $this->store->id,
            'ticket_id' => 'T-'.$this->uniqueFixtureRef(),
            'order_id' => 'ORD-4120',
            'title' => 'REFUND NOT RECEIVED',
            'status' => 'open',
            'created_by' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs(User::find($this->owner->id), 'web')
            ->get(route('support_ticket.edit', $ticket, false));

        $response->assertStatus(200);

        $body = $response->getContent();

        $this->assertStringContainsString('data-ss-routed-team="'.$team.'"', $body,
            'the ticket screen does not say which team answers this ticket, so the routing rule is '
            . 'invisible to the person triaging.');

        $this->assertStringContainsString('<optgroup label="Order problems"', $body,
            'the assignee control does not group the routed team\'s people, so a merchant reads a '
            . 'flat alphabetical list and the team changes nothing where it matters.');

        /* EVERY ASSIGNABLE COLLEAGUE IS STILL OFFERED. The team is a suggestion, not a
           restriction: narrowing the control would refuse a real merchant decision the door
           allows, and `Everyone else` is the group that says so. */
        $this->assertStringContainsString('<optgroup label="'.__('Everyone else').'"', $body);
        // e(): the name is rendered inside an <option>, so Blade HTML-escapes it. A faker name with
        // an apostrophe (e.g. "Manley O'Hara") appears as `O&#039;Hara` in the body, so the raw
        // string is absent -- a latent flake on any special-char name, surfaced here. Assert the
        // escaped form Blade actually emits; this still proves the owner is offered as an assignee.
        $this->assertStringContainsString(e((string) $this->owner->name), $body);
    }

    /**
     * A SHOPPER TICKET WITH NO MATCHING TEAM SAYS SO, AND LINKS TO THE SCREEN THAT FIXES IT.
     *
     * The absent state, asserted — because a desk with no team for a queue is the shipped state and
     * must read as a state rather than as a missing element.
     */
    #[Test]
    public function test_a_ticket_with_no_team_says_so_on_the_ticket_screen(): void
    {
        $team = SupportTeams::create($this->ownerId(), 'Order problems', (int) $this->owner->id);
        SupportTeams::setRoutes($this->ownerId(), $team, [SupportSubjectKinds::ORDER], (int) $this->owner->id);

        $ticket = (int) DB::table('support_tickets')->insertGetId([
            'store_id' => (int) $this->store->id,
            'ticket_id' => 'T-'.$this->uniqueFixtureRef(),
            'title' => 'A QUESTION FROM OUR OWN STAFF',
            'status' => 'open',
            'created_by' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $body = $this->actingAs(User::find($this->owner->id), 'web')
            ->get(route('support_ticket.edit', $ticket, false))
            ->getContent();

        $this->assertStringContainsString('data-ss-routed-team="none"', $body);
        $this->assertStringContainsString(__('No team answers this kind of ticket yet.'), $body);
        $this->assertStringContainsString(route('support_team.index'), $body,
            'the absent state does not link to the screen that fixes it.');
    }

    /* ---------------------------------------------------------------------------------------- */
    /*  HELPERS                                                                                  */
    /* ---------------------------------------------------------------------------------------- */

    private function ownerId(): int
    {
        return (int) $this->owner->id;
    }

    /**
     * One probe per door, each a real call with a real target. Shared so a door added later is
     * covered by the permission case as well as by the tenancy one.
     *
     * @return array<string, callable>
     */
    private function doorProbes(int $teamId): array
    {
        $controller = new SupportTeamController;

        return [
            'index' => fn () => $controller->index(Request::create('/support-team', 'GET')),
            'store' => fn () => $controller->store(Request::create('/support-team', 'POST', ['name' => 'Smuggled'])),
            'rename' => fn () => $controller->update(
                Request::create('/support-team/'.$teamId.'/rename', 'POST', ['name' => 'Smuggled']),
                (string) $teamId
            ),
            'members' => fn () => $controller->members(
                Request::create('/support-team/'.$teamId.'/members', 'POST', ['members' => [$this->colleague->id]]),
                (string) $teamId
            ),
            'queues' => fn () => $controller->routes(
                Request::create('/support-team/'.$teamId.'/queues', 'POST', ['kinds' => [SupportSubjectKinds::ORDER]]),
                (string) $teamId
            ),
            'destroy' => fn () => $controller->destroy(
                Request::create('/support-team/'.$teamId, 'DELETE'),
                (string) $teamId
            ),
        ];
    }
}
