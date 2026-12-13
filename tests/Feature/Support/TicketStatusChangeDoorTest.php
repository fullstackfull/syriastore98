<?php

namespace Tests\Feature\Support;

use App\Models\Customer;
use App\Models\Store;
use App\Models\SupportTicket;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\Feature\Security\SecurityTestCase;

/**
 * THE TWO DEFECTS IN `POST ticket-status-change/{id}` THAT ARE NOT AUDIENCE QUESTIONS.
 * =================================================================================================
 *
 * `SupportTicketController` has exactly five methods, and four of them gate:
 *
 *     index()             isAbleTo('Manage Support Ticket')
 *     edit()              isAbleTo('Replay Support Ticket')
 *     conversion_store()  isAbleTo('Replay Support Ticket')
 *     destroy()           isAbleTo('Delete Support Ticket')
 *     ticket_status_change()   -- NOTHING --
 *
 * `POST ticket-status-change/{id}` wrote `support_tickets.status` with no permission check of any
 * kind until 2026-12-13, when `D-P6-14` was answered under the owner's delegation of routine
 * engineering decisions. The gate admits EITHER of the two permissions its siblings already use --
 * `Replay Support Ticket`, which gates the screen the status dropdown is rendered on
 * (`resources/views/support/edit.blade.php`), OR `Manage Support Ticket`, which gates the list,
 * `assign()`, the teams screen and the queue. A DEDICATED permission
 * ("Change Support Ticket Status") would need seeding, a role-screen row and a decision about who
 * holds it, and a permission no row exists for can be held by no role; reusing the desk's own two
 * names invents nothing and widens nothing.
 *
 * THE OPERATOR IS REFUSED, EXPLICITLY AND WITH ITS OWN REASON. `TicketStatusChangeAudienceTest`
 * recorded why that matters: this writer was *"the ONLY method on this controller the platform
 * operator can reach"*, because the four siblings are bare `isAbleTo()` calls that refuse the
 * operator by name while `actingTenantStoreIds()` hands the operator `null` -- no store predicate
 * at all. So the one door with no gate was also the one door with no tenant confinement. Leaving
 * the refusal to `isAbleTo()` answering false by luck would have been untestable: the case below
 * GRANTS the operator the desk permission so that the stronger principal reaches the clause under
 * test, which is the instrument repair the support-teams roster already had to make.
 *
 * THE SAME GOES FOR THE STORE OWNER, AND IT WAS MEASURED RATHER THAN ASSUMED -- because the first
 * version of this file got it wrong in the other direction. Two cases below originally acted as the
 * bare tenant owner, on the assumption that an owner can always act in their own store. They failed
 * against the fixed handler, which looked like the gate being too strict. It is not. Probed on this
 * suite's own fixtures, with `roles` holding 0 rows because `RefreshDatabase` runs migrations and
 * not seeders:
 *
 *     owner->isAbleTo('Replay Support Ticket')   false
 *     owner->isAbleTo('Manage Support Ticket')   false
 *     GET support_ticket.index                   302 -> /
 *     GET support_ticket.edit                    302 -> /support_ticket
 *
 * So a permission-less owner could already reach neither the ticket list nor the edit screen, and
 * therefore never saw the status dropdown that calls this route. The gate removes nothing reachable
 * and grants nothing. In production the seeded `admin` role carries these permissions, which is why
 * this is a fixture property rather than a product one -- and it is the same trap CLAUDE.md records
 * for the order-action gate, where a permission check that refused the owner contradicted two tests
 * encoding the opposite contract. Here the four siblings encode THIS contract, and they were read
 * before the gate was chosen.
 *
 * THREE DEFECTS, ONE DOOR. Each has its own case below.
 *
 *  1. NO AUTHORIZATION. Any authenticated panel user who resolved a tenant could set any status in
 *     it, and the platform operator could set one in ANY tenant.
 *
 *  2. THE ID CAME FROM THE BODY. The route declares `{id}` and the handler read `$request->id`, so
 *     a posted `id` beat the URL. `HelpdeskTicketOwnershipTest` already encodes the opposite rule
 *     for the Helpdesk routes ("judged by the route parameter not by the body"); this first-party
 *     handler did not follow it.
 *
 *     THE TWO TICKETS IN THAT CASE ARE IN THE SAME STORE ON PURPOSE. `SupportTicket` IS in
 *     `config/tenancy.php`'s `scoped_models`, so a second ticket in ANOTHER store would be refused
 *     by the global scope and the case would pass whether or not the handler reads the route -- the
 *     exact "passes for the wrong reason" trap CLAUDE.md records. Same store isolates the question
 *     to *which identifier the handler trusts*.
 *
 *  3. AN UNKNOWN STATUS WAS AN HTTP 500. `SupportTicket::ticket_status_change()` tests the status
 *     against three literals and, when none match, falls off the end of the `if (! empty($ticket))`
 *     block and returns PHP's implicit NULL. The controller's next line is `$responce['status']`,
 *     which on null raises a warning Laravel promotes to `ErrorException`. Measured by driving it.
 */
class TicketStatusChangeDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $owner;

    private Store $store;

    private SupportTicket $ticket;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->makeMerchant();
        $this->store = $this->makeStore($this->owner, ['default_language' => 'en']);
        $this->owner->current_store = $this->store->id;
        $this->owner->save();
        (new User)->flushCache();

        /*
         * THE OWNER NOW HOLDS THE DESK PERMISSION, AND THE FIXTURE SAYS WHY.
         *
         * `RefreshDatabase` runs migrations and not seeders, so `roles` starts empty and a bare
         * merchant holds nothing -- in production the seeded `admin` role carries these names. Every
         * case below exists to measure something OTHER than the gate (which identifier the handler
         * trusts, what an unknown status does, that the three shipped statuses still write), and
         * with no permission each of them would be satisfied by the gate's own refusal: "the row
         * did not change" is true whether or not the handler reads the route parameter. That is
         * CLAUDE.md's first way a test passes for the wrong reason, so the premise is granted here
         * and asserted in `test_the_gate_admits_a_principal_holding_only_manage()` and its sibling.
         */
        $this->grantPermission(User::find($this->owner->id), 'Replay Support Ticket');
        (new User)->flushCache();
        $this->owner = User::find($this->owner->id);

        $this->ticket = $this->makeTicket('open', 'Damascus delivery');
    }

    private function makeTicket(string $status, string $title): SupportTicket
    {
        return SupportTicket::forceCreate([
            'ticket_id' => 'T-' . bin2hex(random_bytes(4)),
            'title' => $title,
            'description' => 'x',
            'status' => $status,
            'store_id' => $this->store->id,
            'created_by' => (int) $this->owner->id,
        ]);
    }

    /** Read the row through no scope at all, so the assertion answers the table and not a tenant. */
    private function storedStatus(int $id): ?string
    {
        $row = SupportTicket::withoutGlobalScopes()->find($id);

        return $row === null ? null : $row->status;
    }

    // ---------------------------------------------------------------------------------------
    //  1 — THE PERMISSION GATE, `D-P6-14`'s ANSWER, IN BOTH DIRECTIONS
    // ---------------------------------------------------------------------------------------
    //
    //  The gate was written, passed and then DELETED once before, in 2026-12-04's slice: at that
    //  time `D-P6-14` was unanswered, `TicketStatusChangeAudienceTest` pinned today's audience as
    //  its recorded starting fact, and adding a gate turned that test red -- which is the control
    //  working, not a prohibition. Its failure message said what to do if the gate were ever added
    //  deliberately ("record the decision and re-point this test at the new contract"), and that is
    //  what the 2026-12-13 slice did. The cases below are the re-instated ones plus the operator.
    //
    //  EVERY REFUSAL IS KEYED ON ITS REASON. The handler answers HTTP 200 with a JSON body on every
    //  path (the dropdown's `success:` handler reads `data.status`), so a status code cannot tell a
    //  refusal from a write at all, and `{"status":"error"}` alone cannot tell the permission
    //  clause from the operator clause or from "Ticket not found". Each case reads the message.

    /** A principal inside the tenant holding NONE of the desk's permissions is refused. */
    public function test_a_principal_without_either_desk_permission_is_refused(): void
    {
        $staff = $this->makeStaff($this->owner, ['current_store' => $this->store->id]);

        foreach (['Manage Support Ticket', 'Replay Support Ticket', 'Delete Support Ticket'] as $permission) {
            $this->assertFalse($staff->isAbleTo($permission),
                "PREMISE: the staff fixture holds '{$permission}', so this case no longer measures "
                . 'a principal without the desk permissions.');
        }

        $response = $this->actingAs($staff)->post(
            route('support_ticket.status.change', $this->ticket->id),
            ['status' => 'Solved'],
        );

        $response->assertOk();
        $response->assertJsonPath('status', 'error');
        $response->assertJsonPath('message', __('Permission denied.'));

        $this->assertSame('open', $this->storedStatus($this->ticket->id),
            'A principal holding none of the desk permissions changed a ticket status.');
    }

    /**
     * `Manage Support Ticket` ALONE admits. The `||` is the decision; an `&&` would refuse here.
     */
    public function test_the_gate_admits_a_principal_holding_only_manage(): void
    {
        $staff = $this->makeStaff($this->owner, ['current_store' => $this->store->id]);
        $this->grantPermission(User::find($staff->id), 'Manage Support Ticket');
        (new User)->flushCache();
        $staff = User::find($staff->id);

        $this->assertTrue($staff->isAbleTo('Manage Support Ticket'), 'PREMISE: the grant did not take.');
        $this->assertFalse($staff->isAbleTo('Replay Support Ticket'),
            'PREMISE: this principal also holds the reply permission, so the case cannot tell an '
            . '|| from an && any more.');

        $response = $this->actingAs($staff)->post(
            route('support_ticket.status.change', $this->ticket->id),
            ['status' => 'Solved'],
        );

        $response->assertJsonPath('status', 'success');
        $this->assertSame('Solved', $this->storedStatus($this->ticket->id),
            'A desk manager holding `Manage Support Ticket` was refused the status control.');
    }

    /**
     * `Replay Support Ticket` ALONE admits -- the reply-only colleague on their own screen.
     */
    public function test_the_gate_admits_a_principal_holding_only_replay(): void
    {
        $staff = $this->makeStaff($this->owner, ['current_store' => $this->store->id]);
        $this->grantPermission(User::find($staff->id), 'Replay Support Ticket');
        (new User)->flushCache();
        $staff = User::find($staff->id);

        $this->assertTrue($staff->isAbleTo('Replay Support Ticket'), 'PREMISE: the grant did not take.');
        $this->assertFalse($staff->isAbleTo('Manage Support Ticket'),
            'PREMISE: this principal also holds the manage permission, so the case cannot tell an '
            . '|| from an && any more.');

        $response = $this->actingAs($staff)->post(
            route('support_ticket.status.change', $this->ticket->id),
            ['status' => 'In Progress'],
        );

        $response->assertJsonPath('status', 'success');
        $this->assertSame('In Progress', $this->storedStatus($this->ticket->id),
            'A colleague who may reply on the ticket thread was refused the control on that screen.');
    }

    /**
     * THE PLATFORM OPERATOR IS REFUSED, AND THE PERMISSION IS GRANTED SO THEY REACH THE CLAUSE.
     *
     * Without the grant this case would read `Permission denied.` and measure the permission clause
     * instead of the one it exists for -- the instrument weakness the support-teams roster already
     * had to repair. `Utility::addNewData()` does not grant the operator `Replay Support Ticket`,
     * so the stronger principal has to be built deliberately.
     *
     * This is the cross-tenant half: the ticket belongs to a merchant's store and the operator is
     * outside every tenant, so `actingTenantStoreIds()` would hand them `null` -- no predicate at
     * all -- if the clause above it were not there.
     */
    public function test_the_platform_operator_is_refused_with_its_own_reason(): void
    {
        $operator = $this->makePlatformAdmin();
        $this->grantPermission(User::find($operator->id), 'Replay Support Ticket');
        (new User)->flushCache();
        $operator = User::find($operator->id);

        $this->assertTrue($operator->isAbleTo('Replay Support Ticket'),
            'PREMISE: the operator does not hold the desk permission, so this case measures the '
            . 'permission clause and not the operator clause.');

        $response = $this->actingAs($operator)->post(
            route('support_ticket.status.change', $this->ticket->id),
            ['status' => 'Solved'],
        );

        $response->assertOk();
        $response->assertJsonPath('status', 'error');
        $response->assertJsonPath('message', __('Support tickets belong to a store. Open a merchant through support access to work theirs.'));

        $this->assertSame('open', $this->storedStatus($this->ticket->id),
            'The platform operator changed a merchant\'s ticket status across the tenant boundary.');
    }

    /**
     * A `Customer` ROW TYPED `super admin` IS NOT A PANEL PRINCIPAL AT ALL (`GAP-307`).
     *
     * DRIVEN DIRECTLY, and over HTTP it could not be driven at all: the route carries `auth` on the
     * `web` guard, so a request with no panel session is redirected before the handler runs and the
     * case would pass against a handler that had no check in it. The measured `GAP-307` shape is a
     * `Customer` object sitting IN the web guard -- `'type'` is in `Customer::$fillable`, so such a
     * row satisfies `UserPolicy::isOperator()` on its own and reached HTTP 200 on `plan.disable`.
     * This is why the handler's first clause is `instanceof User` and not the operator test.
     */
    public function test_a_customer_typed_super_admin_is_refused(): void
    {
        $customer = Customer::create([
            'name' => 'Imposter',
            'email' => 'status-door-imposter-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('fixture-only-' . $this->uniqueFixtureRef()),
            'store_id' => (int) $this->store->id,
            'type' => UserPolicy::PLATFORM_ADMIN,
        ]);

        $this->assertTrue(UserPolicy::isOperator($customer),
            'PREMISE: this Customer row no longer satisfies isOperator(), so the case does not '
            . 'measure GAP-307 any more.');

        $this->app['auth']->guard('web')->setUser($customer);

        $answer = app(\App\Http\Controllers\SupportTicketController::class)
            ->ticket_status_change(Request::create('/', 'POST', ['status' => 'Solved']), $this->ticket->id);

        $this->app['auth']->guard('web')->logout();

        $payload = json_decode((string) $answer->getContent(), true);

        $this->assertSame('error', $payload['status'] ?? null);
        $this->assertSame(__('Permission denied.'), $payload['message'] ?? null,
            'The Customer was refused for some reason other than "not a panel user": the first '
            . 'clause of the gate is what this case measures.');

        $this->assertSame('open', $this->storedStatus($this->ticket->id),
            'A Customer row typed `super admin` changed a ticket status -- GAP-307 again.');
    }

    // ---------------------------------------------------------------------------------------
    //  2 — WHICH IDENTIFIER THE HANDLER TRUSTS
    // ---------------------------------------------------------------------------------------

    public function test_the_ticket_is_taken_from_the_route_and_not_from_the_posted_body(): void
    {
        $other = $this->makeTicket('open', 'Aleppo returns');

        $this->assertSame((int) $this->store->id, (int) $other->store_id,
            'PREMISE: the two tickets are in different stores, so the tenancy scope would refuse '
            . 'the second one and this case would pass without the handler reading the route.');
        $this->assertNotSame($this->ticket->id, $other->id, 'PREMISE: one ticket, not two.');

        $response = $this->actingAs($this->owner)->post(
            route('support_ticket.status.change', $this->ticket->id),
            ['status' => 'Solved', 'id' => $other->id],
        );

        $response->assertOk();

        $this->assertSame('Solved', $this->storedStatus($this->ticket->id),
            'the ticket named in the URL was not the one that changed');
        $this->assertSame('open', $this->storedStatus($other->id),
            'the posted id beat the route parameter: a body field chose which ticket was written');
    }

    // ---------------------------------------------------------------------------------------
    //  3 — AN UNKNOWN STATUS
    // ---------------------------------------------------------------------------------------

    public function test_an_unrecognised_status_is_refused_rather_than_answering_500(): void
    {
        $response = $this->actingAs($this->owner)->post(
            route('support_ticket.status.change', $this->ticket->id),
            ['status' => 'Escalated to legal'],
        );

        $response->assertOk();
        $response->assertJsonPath('status', 'error');
        $this->assertSame('open', $this->storedStatus($this->ticket->id),
            'an unrecognised status was written to the row');
    }

    public function test_a_missing_status_is_refused_rather_than_answering_500(): void
    {
        $response = $this->actingAs($this->owner)
            ->post(route('support_ticket.status.change', $this->ticket->id), []);

        $response->assertOk();
        $response->assertJsonPath('status', 'error');
        $this->assertSame('open', $this->storedStatus($this->ticket->id));
    }

    /**
     * The model method must not return PHP's implicit NULL, whoever calls it.
     *
     * Today the controller is its only caller and the controller now validates first, so the
     * controller's own guard would hide this. Asserted directly because the implicit NULL is a trap
     * for the NEXT caller, and because a method whose contract is "an array with a status key"
     * should not have a path that silently returns nothing.
     */
    public function test_the_model_method_answers_an_error_array_for_an_unknown_status(): void
    {
        $answer = SupportTicket::ticket_status_change([
            'ticket_id' => $this->ticket->id,
            'ticket_status' => 'Escalated to legal',
        ]);

        $this->assertIsArray($answer, 'the method returned an implicit NULL again');
        $this->assertSame('error', $answer['status']);
        $this->assertSame('open', $this->storedStatus($this->ticket->id));
    }

    public function test_the_model_method_still_answers_an_error_array_for_a_missing_ticket(): void
    {
        $answer = SupportTicket::ticket_status_change([
            'ticket_id' => 99999999,
            'ticket_status' => 'Solved',
        ]);

        $this->assertIsArray($answer);
        $this->assertSame('error', $answer['status']);
    }

    /** The three shipped statuses still write, so the repair did not narrow the workflow. */
    public function test_each_shipped_status_still_writes(): void
    {
        foreach (['In Progress', 'Solved', 'open'] as $status) {
            $response = $this->actingAs($this->owner)->post(
                route('support_ticket.status.change', $this->ticket->id),
                ['status' => $status],
            );

            $response->assertOk();
            $response->assertJsonPath('status', 'success');
            $this->assertSame($status, $this->storedStatus($this->ticket->id),
                "the shipped status \"{$status}\" no longer writes");
        }
    }
}
