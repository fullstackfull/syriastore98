<?php

namespace Tests\Feature\Support;

use App\Models\Store;
use App\Models\User;
use App\Services\SupportQueue;
use App\Services\SupportTeams;
use App\Services\SupportTicketAssignments;
use App\Support\SupportDesk\SupportSubjectKinds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `SUPPORT-001` GAP (a), THE FOURTH LIMB — THE QUEUE, AND THE HAND-OVER WHEN SOMEBODY LEAVES.
 * =================================================================================================
 *
 * The assignee, the SLA and the teams landed first, and MEASURED ON THIS BRANCH BEFORE A LINE WAS
 * WRITTEN all three were visible one ticket at a time: `support/edit.blade.php` renders the owner,
 * the deadline and the routed team for the ticket a merchant has ALREADY opened, and
 * `SupportTicketDataTable::getColumns()` declares `ticket_id`, `order_id`, `title`, `created_at`,
 * `customer_id` and `status` — no assignee, no deadline, no team. So nothing anywhere answered the
 * question a desk is opened with: what do we owe this morning, and who owes it.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE THREE CASES THAT WOULD PASS AGAINST A BROKEN SCREEN, AND WHAT IS DONE ABOUT EACH
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **A GROUPING TEST THAT ONLY CHECKS "THE TICKET IS SOMEWHERE ON THE PAGE".** The queue memoises
 *    the routing rule by subject kind rather than calling `SupportTeams::teamForTicket()` three
 *    hundred times, so the risk is not that a ticket vanishes — it is that it lands in the WRONG
 *    team's section. {@see test_the_grouping_agrees_with_the_routing_rule_ticket_by_ticket} compares
 *    every row's group against a direct `teamForTicket()` call on a fixture holding all three kinds
 *    plus a fallback team, which is the premise the memoisation rests on.
 *
 * 2. **A HAND-OVER TEST THAT ONLY CHECKS THE NEW OWNER.** `SupportTicketAssignments::assign()`
 *    rewrites `response_due_at` on every call, so reusing it for a hand-over would move the deadline
 *    into the future and a LATE ticket would come back `pending` — twelve breaches cleared by
 *    reassigning a departed colleague's work.
 *    {@see test_a_hand_over_moves_the_owner_and_leaves_the_breach_standing} asserts the stored
 *    deadline is byte-identical and the SLA state is still `breached` AFTER the move, which is the
 *    only assertion that tells `handOver()` from `assign()`.
 *
 * 3. **A TENANCY TEST DRIVEN THROUGH A SCOPED MODEL.** `SupportTicket` IS in
 *    `config/tenancy.php`'s `scoped_models` and really filters, so `SupportTicket::find()` in a test
 *    body answers against whichever tenant happens to be resolved rather than against the table —
 *    CLAUDE.md's measured false-reading shape, which once reported a deleted cart row that was
 *    still there. Every assertion about what is or is not in the table reads
 *    `DB::table(...)` raw, and `SupportTicketAssignments::TABLE` is read raw for the same reason.
 *
 * AND THE REFUSALS ARE KEYED ON THE REASON, never on the status: the permission refusal, the
 * operator refusal and a hand-over naming nobody are all 302s, and two of them redirect to the same
 * place. A status assertion cannot tell a working gate from a broken one here.
 */
class SupportQueueTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $owner;

    private Store $store;

    private User $staff;

    private User $leaver;

    private User $otherOwner;

    private Store $otherStore;

    protected function setUp(): void
    {
        parent::setUp();

        [$owner, $store] = $this->makeTenant();
        $this->owner = $owner;
        $this->store = $store;

        /*
         * NAMES CARRYING A CHARACTER BLADE ESCAPES, which `TicketAssignmentAndSlaTest` records as a
         * real red rather than a decoration: a generated name made its assignee assertion pass or
         * fail on the faker's dice, and with one the raw-print mutation SURVIVED because the two
         * spellings were usually identical.
         */
        $this->staff = $this->makeStaff($this->owner, ['name' => "Rana O'Hara"]);
        $this->leaver = $this->makeStaff($this->owner, ['name' => "Samir D'Souza"]);

        [$otherOwner, $otherStore] = $this->makeTenant();
        $this->otherOwner = $otherOwner;
        $this->otherStore = $otherStore;

        $this->grantPermission(User::find($this->owner->id), 'Manage Support Ticket');
        $this->grantPermission(User::find($this->otherOwner->id), 'Manage Support Ticket');

        $this->owner = User::find($this->owner->id);
        $this->otherOwner = User::find($this->otherOwner->id);

        (new User)->flushCache();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /* ------------------------------------------------------------------ fixtures */

    private function ownerId(): int
    {
        return (int) $this->owner->id;
    }

    /** @param array<string, mixed> $attributes */
    private function ticketFor(int $storeId, array $attributes = []): int
    {
        return (int) DB::table('support_tickets')->insertGetId(array_merge([
            'store_id' => $storeId,
            'ticket_id' => 'T-' . $this->uniqueFixtureRef(),
            'title' => 'PRINTER WILL NOT FEED',
            'description' => 'The label printer jams on every third label.',
            'status' => 'open',
            'created_by' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }

    /** A real `customers` row, because `support_tickets.customer_id` is a constrained column. */
    private function shopper(): int
    {
        return (int) \App\Models\Customer::create([
            'name' => 'Queue Shopper',
            'email' => 'support001-queue-' . uniqid() . '@example.com',
            'password' => bcrypt('fixture-only-' . uniqid()),
            'store_id' => (int) $this->store->id,
        ])->id;
    }

    /** The assignment row, read RAW — see the class docblock. */
    private function assignmentRow(int $ticketId): ?object
    {
        return DB::table(SupportTicketAssignments::TABLE)->where('support_ticket_id', $ticketId)->first();
    }

    private function queue(?User $actor = null, array $query = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($actor ?? $this->owner)->get(route('support_queue.index', $query));
    }

    /* ------------------------------------------------------------------ the premise */

    /**
     * THE MEMOISATION'S PREMISE, ASSERTED TICKET BY TICKET.
     *
     * `SupportQueue` calls `SupportSubjectKinds::forTicket()` per row and
     * `SupportTeams::teamIdForKind()` once per distinct kind, which is only equivalent to
     * `SupportTeams::teamForTicket()` because the rule depends on the ticket through the first call
     * alone. If it ever grows a second input — a column, a clock, the assignee — this fails rather
     * than the screen quietly sending a queue to the wrong team.
     */
    public function test_the_grouping_agrees_with_the_routing_rule_ticket_by_ticket(): void
    {
        $orders = SupportTeams::create($this->ownerId(), 'Orders', $this->ownerId());
        $shoppers = SupportTeams::create($this->ownerId(), 'Accounts', $this->ownerId());
        $frontDesk = SupportTeams::create($this->ownerId(), 'Front desk', $this->ownerId());

        SupportTeams::setRoutes($this->ownerId(), $orders, [SupportSubjectKinds::ORDER], $this->ownerId());
        SupportTeams::setRoutes($this->ownerId(), $shoppers, [SupportSubjectKinds::SHOPPER], $this->ownerId());
        SupportTeams::setRoutes($this->ownerId(), $frontDesk, [SupportSubjectKinds::FALLBACK], $this->ownerId());

        /*
         * REAL ROWS BEHIND BOTH FOREIGN KEYS. `support_tickets.order_id` and `.customer_id` are
         * constrained, so the first version of this case — which named the ids 4242 and 7 — failed
         * on `FOREIGN KEY constraint failed` rather than on anything it was measuring. A fixture
         * that cannot be inserted is not a weaker test, it is no test.
         */
        $shopperRow = $this->shopper();
        $orderRow = $this->makeOrder($this->store);

        $order = $this->ticketFor((int) $this->store->id, ['order_id' => (int) $orderRow->id, 'customer_id' => $shopperRow]);
        $shopper = $this->ticketFor((int) $this->store->id, ['customer_id' => $shopperRow]);
        $general = $this->ticketFor((int) $this->store->id);

        $queue = SupportQueue::forQuery(
            $this->ownerId(),
            \App\Models\SupportTicket::query()->whereIn('store_id', [(int) $this->store->id]),
            [],
        );

        $groupOf = [];

        foreach ($queue['groups'] as $group) {
            foreach ($group->tickets as $ticket) {
                $groupOf[$ticket->id] = $group->team_id;
            }
        }

        $this->assertCount(3, $groupOf, 'every fixture ticket must appear exactly once');

        foreach ([$order, $shopper, $general] as $ticketId) {
            /*
             * READ RAW. `SupportTicket::find()` here would answer against whichever tenant happens
             * to be resolved, not against the table.
             */
            $row = DB::table('support_tickets')->where('id', $ticketId)->first();
            $expected = SupportTeams::teamForTicket($this->ownerId(), $row);

            $this->assertSame(
                $expected === null ? null : (int) $expected->id,
                $groupOf[$ticketId],
                'the queue grouped a ticket into a different team than the routing rule answers for '
                . 'it. The memoisation by subject kind is only equivalent while the rule reads the '
                . 'ticket through `SupportSubjectKinds::forTicket()` alone.'
            );
        }

        $this->assertSame($orders, $groupOf[$order], 'premise: the order ticket must reach the Orders team at all');
        $this->assertSame($shoppers, $groupOf[$shopper], 'premise: the shopper ticket must reach the Accounts team');
        $this->assertSame($frontDesk, $groupOf[$general], 'premise: the general ticket must fall to the fallback team');
    }

    /* ------------------------------------------------------------------ the screen */

    public function test_the_queue_names_the_owner_and_the_sla_state_of_every_open_ticket(): void
    {
        Carbon::setTestNow('2026-12-06 09:00:00');

        /*
         * THE TWO FIGURES ARE DELIBERATELY DIFFERENT — ONE LATE, TWO UNOWNED. With both at 1 the
         * assertions below pass against a screen that prints either number in either place, which
         * is how `>1<` came to be asserted here at first and how the fabricated-count mutation
         * SURVIVED: the page genuinely held a `1`, just not necessarily the right one.
         */
        $late = $this->ticketFor((int) $this->store->id, ['title' => 'LATE TICKET']);
        $owned = $this->ticketFor((int) $this->store->id, ['title' => 'OWNED TICKET']);
        $this->ticketFor((int) $this->store->id, ['title' => 'NOBODY OWNS THIS']);
        $this->ticketFor((int) $this->store->id, ['title' => 'NOBODY OWNS THIS EITHER']);

        SupportTicketAssignments::assign($late, (int) $this->store->id, (int) $this->staff->id, $this->ownerId(), 4);
        SupportTicketAssignments::assign($owned, (int) $this->store->id, (int) $this->staff->id, $this->ownerId(), 48);

        Carbon::setTestNow('2026-12-06 15:00:00');

        $html = $this->queue()->assertStatus(200)->getContent();

        $this->assertStringContainsString('LATE TICKET', $html);
        $this->assertStringContainsString('NOBODY OWNS THIS', $html);
        $this->assertStringContainsString('Rana O&#039;Hara', $html, 'the owner must be named, and the page must escape the name');
        $this->assertStringContainsString('Late', $html, 'a ticket past its deadline must say so');
        $this->assertStringContainsString('Not assigned', $html, 'a ticket nobody owns must say so');

        /*
         * THE FIGURE AND THE SENTENCE IT JUSTIFIES, TOGETHER AND IN ONE ASSERTION. A screen that
         * prints a count beside a derived verdict and is only tested on the verdict leaves the
         * number free to be wrong — measured on the operator approvals screen, where a fabricated
         * eligibility count survived a mutation because the verdict came from a boolean and the
         * number came from the measurement. Matching the count span IMMEDIATELY BEFORE its own
         * sentence is what makes each figure pinned to its own claim rather than to the page.
         */
        $this->assertMatchesRegularExpression(
            '~ss-attention__count ss-num">\s*1\s*</span>\s*<span class="ss-attention__text">past the response deadline~',
            $html,
            'the late count must be printed beside the late sentence, and be 1'
        );

        $this->assertMatchesRegularExpression(
            '~ss-attention__count ss-num">\s*2\s*</span>\s*<span class="ss-attention__text">with nobody named as the owner~',
            $html,
            'the unowned count must be printed beside the unowned sentence, and be 2'
        );

        /*
         * AND THE ORDER INSIDE THE GROUP IS A CLAIM THIS SCREEN MAKES IN WORDS — *"Late tickets
         * come first inside each group, then the ones nobody owns"* — so it is asserted. Without
         * this, swapping the two ranks changes what a merchant sees first and no test notices.
         */
        $this->assertLessThan(
            strpos($html, 'NOBODY OWNS THIS'),
            strpos($html, 'LATE TICKET'),
            'a late ticket must be listed above an unowned one: a blown deadline is a promise '
            . 'already broken, where an unowned ticket is one nobody has promised anything about'
        );
    }

    public function test_a_solved_ticket_is_hidden_until_it_is_asked_for(): void
    {
        $this->ticketFor((int) $this->store->id, ['title' => 'SOLVED ALREADY', 'status' => 'Solved']);
        $this->ticketFor((int) $this->store->id, ['title' => 'STILL OPEN']);

        $hidden = $this->queue()->assertStatus(200)->getContent();

        $this->assertStringNotContainsString('SOLVED ALREADY', $hidden, 'a solved ticket is not work the desk owes');
        $this->assertStringContainsString('STILL OPEN', $hidden);
        $this->assertStringContainsString('Show the one solved ticket', $hidden, 'the screen must say what it is hiding, and how many');

        $shown = $this->queue(null, ['include' => 'solved'])->assertStatus(200)->getContent();

        $this->assertStringContainsString('SOLVED ALREADY', $shown);
        $this->assertStringContainsString('Hide solved tickets', $shown);
    }

    public function test_a_ticket_no_team_claims_is_grouped_and_explained_rather_than_dropped(): void
    {
        SupportTeams::create($this->ownerId(), 'Orders', $this->ownerId());

        $this->ticketFor((int) $this->store->id, ['title' => 'UNROUTED TICKET']);

        $html = $this->queue()->assertStatus(200)->getContent();

        $this->assertStringContainsString('UNROUTED TICKET', $html);
        $this->assertStringContainsString('data-ss-queue-group="none"', $html);
        $this->assertStringContainsString('No team has claimed the queue these belong to', $html,
            'an unrouted ticket is a gap in the routing and the screen must say so, not look broken');
    }

    /* ------------------------------------------------------------------ the departed colleague */

    public function test_a_ticket_held_by_somebody_who_has_left_is_named_as_such(): void
    {
        $ticket = $this->ticketFor((int) $this->store->id, ['title' => 'ORPHANED TICKET']);

        SupportTicketAssignments::assign($ticket, (int) $this->store->id, (int) $this->leaver->id, $this->ownerId(), 24);

        /*
         * THE COLLEAGUE LEAVES THE TENANT. `assignableUsers()` is `created_by = root OR id = root`,
         * so moving the row out of the tenant is what "no longer on this desk" means — and the
         * assignment row is deliberately untouched, because `support_ticket_assignments.assigned_to`
         * carries no foreign key and `SupportTeams::setMembers()` cascades nothing. That absence is
         * the state this screen exists to surface.
         */
        DB::table('users')->where('id', $this->leaver->id)->update(['created_by' => (int) $this->otherOwner->id]);
        (new User)->flushCache();

        $html = $this->queue()->assertStatus(200)->getContent();

        $this->assertStringContainsString('No longer on this desk', $html);
        $this->assertStringContainsString('Samir D&#039;Souza', $html,
            'the departed colleague must still be NAMED: a screen that resolved the name from the '
            . 'assignable list would render their tickets as assigned to nobody, which turns the one '
            . 'state this screen exists to surface into a blank');
        $this->assertStringContainsString('held by somebody who is no longer on this desk', $html);
        $this->assertStringContainsString('data-ss-queue-departed-person="' . $this->leaver->id . '"', $html);
        $this->assertStringContainsString('holds one ticket', $html, 'the figure beside the name, not just the name');
    }

    public function test_a_hand_over_moves_the_owner_and_leaves_the_breach_standing(): void
    {
        Carbon::setTestNow('2026-12-06 09:00:00');

        $ticket = $this->ticketFor((int) $this->store->id);
        SupportTicketAssignments::assign($ticket, (int) $this->store->id, (int) $this->leaver->id, $this->ownerId(), 4);

        Carbon::setTestNow('2026-12-06 18:00:00');

        $before = $this->assignmentRow($ticket);
        $this->assertSame('breached', SupportTicketAssignments::slaStateFor($ticket)['state'],
            'premise: the ticket must be LATE before the hand-over, or the case cannot tell a '
            . 'preserved deadline from a reset one');

        $this->actingAs($this->owner)
            ->post(route('support_queue.reassign'), ['from' => $this->leaver->id, 'to' => $this->staff->id])
            ->assertRedirect(route('support_queue.index'))
            ->assertSessionHas('success');

        $after = $this->assignmentRow($ticket);

        $this->assertSame((int) $this->staff->id, (int) $after->assigned_to, 'the new owner');
        $this->assertSame($this->ownerId(), (int) $after->assigned_by, 'and who moved it');

        $this->assertSame(
            (string) $before->response_due_at,
            (string) $after->response_due_at,
            'THE DEADLINE MUST NOT MOVE. `assign()` rewrites `response_due_at` on every call, so a '
            . 'hand-over through it would clear a breach as a side effect of reassigning the work.'
        );

        $this->assertSame(
            (string) $before->created_at,
            (string) $after->created_at,
            '`created_at` means when the ticket FIRST got an owner, which a hand-over is not'
        );

        $this->assertSame('breached', SupportTicketAssignments::slaStateFor($ticket)['state'],
            'and the SLA state must still read `breached` afterwards — the assertion that tells '
            . '`handOver()` from `assign()`'
        );
    }

    public function test_an_unassigned_ticket_is_not_swept_up_by_a_hand_over(): void
    {
        $held = $this->ticketFor((int) $this->store->id);
        $unassigned = $this->ticketFor((int) $this->store->id);

        SupportTicketAssignments::assign($held, (int) $this->store->id, (int) $this->leaver->id, $this->ownerId(), 24);

        $this->actingAs($this->owner)
            ->post(route('support_queue.reassign'), ['from' => $this->leaver->id, 'to' => $this->staff->id])
            ->assertSessionHas('success');

        $this->assertNull($this->assignmentRow($unassigned),
            'an UNASSIGNED ticket is the absence of a row, so a hand-over must not give it an owner: '
            . 'that is `assign()`\'s door and it carries a deadline the hand-over has no basis to choose'
        );
    }

    /**
     * THE SERVICE'S OWN HALF OF THE SAME RULE, ASSERTED DIRECTLY — AND THE REASON IS A SURVIVOR.
     *
     * The case above drives the DOOR, which skips a ticket whose assignment row does not name the
     * person being handed over FROM; this one drives the SERVICE, which refuses a ticket with no
     * assignment row at all. Both guards are needed and they answer different questions, but only
     * the door's was asserted — so a mutation that made `handOver()` CREATE a missing row survived,
     * being unreachable through the controller. That is this project's two-guards shape one step
     * on: not two copies of one rule, but two rules where one was free to be wrong because the
     * other happened to hide it.
     */
    public function test_the_hand_over_writer_refuses_a_ticket_with_no_owner(): void
    {
        $ticket = $this->ticketFor((int) $this->store->id);

        $this->assertFalse(
            SupportTicketAssignments::handOver($ticket, (int) $this->staff->id, $this->ownerId()),
            'an UNASSIGNED ticket is the absence of a row, so there is nothing to hand over'
        );

        $this->assertNull(
            $this->assignmentRow($ticket),
            'and the writer must not create one: giving a ticket its FIRST owner is `assign()`\'s '
            . 'door, which carries a response deadline that a hand-over has no basis to choose'
        );
    }

    /* ------------------------------------------------------------------ tenancy */

    public function test_another_tenants_tickets_are_not_on_this_queue(): void
    {
        $theirs = $this->ticketFor((int) $this->otherStore->id, ['title' => 'A DIFFERENT MERCHANTS TICKET']);

        /*
         * THE REFERENCE AND NOT THE ID. A bare row id is a one- or two-digit string that occurs all
         * over a rendered page — a count, a date, an element index — so asserting its absence passes
         * or fails for reasons that have nothing to do with tenancy. `ticket_id` is unique per
         * fixture and is what the screen prints.
         */
        $reference = (string) DB::table('support_tickets')->where('id', $theirs)->value('ticket_id');

        $this->assertNotSame('', $reference, 'premise: the fixture must carry a reference to look for');

        $html = $this->queue()->assertStatus(200)->getContent();

        $this->assertStringNotContainsString('A DIFFERENT MERCHANTS TICKET', $html);
        $this->assertStringNotContainsString($reference, $html);
    }

    public function test_a_hand_over_cannot_reach_another_tenants_ticket(): void
    {
        $theirStaff = $this->makeStaff($this->otherOwner, ['name' => 'Their Colleague']);
        $theirTicket = $this->ticketFor((int) $this->otherStore->id);

        SupportTicketAssignments::assign($theirTicket, (int) $this->otherStore->id, (int) $theirStaff->id, (int) $this->otherOwner->id, 24);

        $this->actingAs($this->owner)
            ->post(route('support_queue.reassign'), ['from' => $theirStaff->id, 'to' => $this->staff->id])
            ->assertRedirect(route('support_queue.index'))
            ->assertSessionHas('error', __('That person holds no tickets on this desk.'));

        $this->assertSame(
            (int) $theirStaff->id,
            (int) $this->assignmentRow($theirTicket)->assigned_to,
            'the other tenant\'s assignment must be untouched. The tickets come from the CONFINED '
            . 'query and `from` only narrows it, so a hostile `from` intersects to nothing.'
        );
    }

    public function test_a_colleague_outside_the_tenant_cannot_be_named_as_the_new_owner(): void
    {
        $theirStaff = $this->makeStaff($this->otherOwner, ['name' => 'Their Colleague']);

        $ticket = $this->ticketFor((int) $this->store->id);
        SupportTicketAssignments::assign($ticket, (int) $this->store->id, (int) $this->leaver->id, $this->ownerId(), 24);

        $this->actingAs($this->owner)
            ->post(route('support_queue.reassign'), ['from' => $this->leaver->id, 'to' => $theirStaff->id])
            ->assertSessionHas('error', __('That is not a member of this team.'));

        $this->assertSame((int) $this->leaver->id, (int) $this->assignmentRow($ticket)->assigned_to);
    }

    /* ------------------------------------------------------------------ refusals, keyed on the reason */

    public function test_a_merchant_without_the_desk_permission_is_refused_at_the_screen(): void
    {
        $outsider = $this->makeStaff($this->owner, ['name' => 'No Permissions']);

        $this->actingAs($outsider)
            ->get(route('support_queue.index'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('error', __('Permission denied.'));
    }

    public function test_the_platform_operator_is_refused_with_its_own_reason(): void
    {
        $operator = $this->makePlatformAdmin();

        /*
         * THE OPERATOR IS GIVEN THE DESK'S PERMISSION ON PURPOSE, which looks backwards in a test
         * about refusing them and is the only way to measure the clause this case exists for.
         * `isAbleTo()` alone REFUSES the platform operator — CLAUDE.md's first architecture fact,
         * there is no super-admin bypass — so without the grant the FIRST clause of `refuse()`
         * answers *"Permission denied."* and the no-tenant-root clause is never reached. MEASURED:
         * this case read `dashboard` / *"Permission denied."* until the grant was added, exactly as
         * `SupportTeamRoutingTest`'s equivalent records. The premise is asserted below so that a
         * regression which starts refusing the operator for the WRONG reason fails here instead of
         * passing.
         *
         * REFUSED ON PURPOSE, and the message is the assertion. CLAUDE.md's rule is operator-FIRST,
         * and this is the one shape where that reads as broken and is not: a queue is the work a
         * DESK owes, a desk belongs to a type-`admin` tenant root, and the operator resolves none —
         * so there is no operator's queue to show.
         *
         * THE HANDLER IS CALLED DIRECTLY, not driven over HTTP: `GAP-307` records that a
         * handler-level check behind a redirecting middleware is invisible to an HTTP test, because
         * the route answers the same whether or not the handler checks anything.
         */
        $this->grantPermission(User::find($operator->id), 'Manage Support Ticket');
        $operator = User::find($operator->id);

        $this->assertTrue($operator->isAbleTo('Manage Support Ticket'),
            'the operator does not hold the desk permission, so this case measures the permission '
            . 'clause and not the no-tenant-root one.');

        $this->app['auth']->guard('web')->setUser($operator);

        $response = (new \App\Http\Controllers\SupportQueueController)
            ->index(\Illuminate\Http\Request::create('/support-queue', 'GET'));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(route('support_ticket.index'), $response->getTargetUrl());

        $this->assertSame(
            __('A support queue belongs to a store. Open a merchant through support access to see theirs.'),
            session('error'),
            'the operator was refused for some other reason. If the refusal is now the permission '
            . 'one, the operator holds no `Manage Support Ticket` and this case stopped measuring '
            . 'the no-tenant-root clause it exists for.'
        );
    }

    #[DataProvider('badHandOvers')]
    public function test_a_hand_over_naming_nobody_usable_is_refused(array $payload, string $expected): void
    {
        $ticket = $this->ticketFor((int) $this->store->id);
        SupportTicketAssignments::assign($ticket, (int) $this->store->id, (int) $this->leaver->id, $this->ownerId(), 24);

        $payload = array_map(fn ($value) => $value === 'LEAVER' ? (string) $this->leaver->id : (string) $value, $payload);

        $this->actingAs($this->owner)
            ->post(route('support_queue.reassign'), $payload)
            ->assertSessionHas('error', __($expected));

        $this->assertSame((int) $this->leaver->id, (int) $this->assignmentRow($ticket)->assigned_to,
            'a refused hand-over must change nothing');
    }

    /** @return array<string, array{0: array<string, string>, 1: string}> */
    public static function badHandOvers(): array
    {
        return [
            'nobody named' => [['from' => '', 'to' => ''], 'Choose who the tickets are moving from and to.'],
            /*
             * `5.9` AND `05`, THE SUBSTITUTION THE SKILL NAMES. `is_numeric('5.9')` is true and
             * MySQL reads `'5.9'` as row 5 — `PlanController::destroy()` carried exactly that and
             * `DELETE /plan/<id>.0` deleted the plan. `filter_var(..., FILTER_VALIDATE_INT)` refuses
             * both spellings.
             */
            'a decimal id' => [['from' => 'LEAVER', 'to' => '1.9'], 'Choose who the tickets are moving from and to.'],
            'a word' => [['from' => 'LEAVER', 'to' => 'everyone'], 'Choose who the tickets are moving from and to.'],
            'the same person twice' => [['from' => 'LEAVER', 'to' => 'LEAVER'], 'Those are the same person.'],
        ];
    }

    /* ------------------------------------------------------------------ both languages */

    #[DataProvider('locales')]
    public function test_the_queue_reads_in_both_languages(string $locale): void
    {
        $ticket = $this->ticketFor((int) $this->store->id, ['title' => 'A TICKET WITH NO OWNER']);

        DB::table('users')->where('id', $this->owner->id)->update(['language' => $locale]);
        (new User)->flushCache();

        $html = $this->queue(User::find($this->owner->id))->assertStatus(200)->getContent();

        $this->assertStringContainsString($locale === 'ar' ? 'dir="rtl"' : 'dir="ltr"', $html,
            'the whole document direction, not a per-element override');

        $expected = $locale === 'ar' ? 'ما على مكتبك من عمل' : 'What your desk owes';
        $this->assertStringContainsString($expected, $html);

        $notAssigned = $locale === 'ar' ? 'غير مُحوَّلة' : 'Not assigned';
        $this->assertStringContainsString($notAssigned, $html);

        /*
         * NO RAW TRANSLATION KEY ON THE PAGE. The queue labels come from
         * `SupportSubjectKinds::labelKey()`, which returns `support_team.kind.<kind>` — a key, not a
         * sentence — so a missing catalogue entry renders the key itself. That is exactly how the
         * operator's KYC queue printed `approved` to an Arabic reader.
         */
        $this->assertStringNotContainsString('support_team.kind', $html,
            'a dotted key reaching the page means the catalogue is missing an entry');
    }

    /** @return array<string, array{0: string}> */
    public static function locales(): array
    {
        return ['english' => ['en'], 'arabic' => ['ar']];
    }
}
