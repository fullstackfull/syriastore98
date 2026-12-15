<?php

namespace Tests\Feature\Security;

use App\Models\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * `POST /ticket-status-change/{id}` IS TENANT-SAFE, AND SINCE 2026-12-13 IT IS GATED. Both measured.
 * =================================================================================================
 *
 * WHY THIS FILE EXISTS. A Phase 06 support inventory listed "ticket_status_change has no permission
 * gate" among the questions for the owner (`D-P6-14`). Before that sentence could be published it
 * had to be settled whether the missing gate is a privilege question INSIDE a tenant or a
 * cross-tenant write, because those are a question and a defect respectively, and the second must
 * not be described in a public repository before it is fixed.
 *
 * **It is the first, FOR A PRINCIPAL THAT RESOLVES A TENANT -- and that qualifier was missing from
 * this paragraph, which is the correction that matters most in this file.** The route carries `web`,
 * `Authenticate`, `XSS`, `SetLocate` and `EmailIsVerified` and no permission check -- read from the
 * router. `SupportTicket` is one of the ELEVEN models in `config/tenancy.php`'s `scoped_models` AND
 * it registers `StoreScope`, so for a merchant with a resolved tenant the find really does filter:
 * acting on another tenant's ticket id is told "Ticket not found." and the row does not move.
 * Measured, below.
 *
 * WHAT THIS PARAGRAPH USED TO CLAIM WITHOUT THE QUALIFIER, AND WHY IT WAS WRONG. `StoreScope` adds
 * NO predicate on two paths: `MODE_SUPER_ADMIN`, which returns early by design, and
 * `MODE_UNRESOLVED`, which falls to `applyNullTenantPolicy()` where `null_tenant => 'open'` adds
 * nothing. A `web` principal resolves no tenant when `getCurrentStore()` answers null -- an empty
 * `current_store` AND no store of their own. Independent review challenged the unqualified claim and
 * execution settled it: a staff member of one tenant in that state changed, READ and DELETED another
 * tenant's tickets. **The cases below never reached it because `makeStaff()` copies the owner's
 * `current_store`, so their staff always resolved a tenant.**
 *
 * That hole is CLOSED -- `SupportTicketController::actingTenantStoreIds()` now derives the tenant
 * from the principal's root and refuses when it cannot, and
 * `tests/Feature/Support/SupportTicketTenantConfinementTest.php` drives all three doors with an
 * unresolved principal. This file keeps its original job, which is the AUDIENCE question, and the
 * two concerns are deliberately in separate files: one is a tenancy defect, the other is `D-P6-14`.
 *
 * `D-P6-14` IS ANSWERED AS OF 2026-12-13, AND THIS FILE IS RE-POINTED AT THE NEW CONTRACT -- which
 * is exactly what the old failure message asked for: *"If a gate was added deliberately, record the
 * decision and re-point this test at the new contract."* The decision is recorded on
 * `SupportTicketController::ticket_status_change()`'s docblock SS0 and in the commit that made it,
 * taken under the owner's delegation of routine engineering decisions. The door now admits a
 * principal holding EITHER `Replay Support Ticket` or `Manage Support Ticket` and refuses the
 * platform operator with its own reason.
 *
 * THE FACT THAT MADE IT URGENT, surfaced by the review of the confinement work and kept here
 * because it is the reason the answer went this way: this writer WAS the ONLY method on this
 * controller the platform operator could reach. `index()`, `edit()`, `conversion_store()` and
 * `destroy()` are all bare `isAbleTo()` calls, which refuse the operator by name, while this one
 * had no gate -- and `actingTenantStoreIds()` hands the operator `null`, i.e. no store predicate at
 * all. So yesterday's audience was "every web principal in the tenant, PLUS the platform operator
 * across every tenant", and the one door with no gate was also the one door with no confinement.
 *
 * WHAT THIS FILE NOW PINS: the tenant boundary (unchanged, and still measured against a principal
 * that DOES hold the permission, so the refusal cannot come from the gate instead), and the gate's
 * refusal of a principal who holds none of the three support permissions. The admitting direction
 * and the operator are pinned by `tests/Feature/Support/TicketStatusChangeDoorTest`, beside the
 * other three defects on this door.
 */
class TicketStatusChangeAudienceTest extends SecurityTestCase
{
    use RefreshDatabase;

    private function ticketFor(int $storeId, string $status = 'open'): int
    {
        return (int) DB::table('support_tickets')->insertGetId([
            'store_id' => $storeId,
            'ticket_id' => 'T-' . $this->uniqueFixtureRef(),
            'title' => 'A question',
            'description' => 'text',
            'status' => $status,
            'created_by' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_a_merchant_cannot_change_another_tenants_ticket_status(): void
    {
        [$attacker] = $this->makeTenant();
        [$victim, $victimStore] = $this->makeTenant();

        /*
         * THE ATTACKER HOLDS THE DESK PERMISSION ON PURPOSE. Since `D-P6-14` was answered this door
         * has a gate, and a merchant built by `makeTenant()` holds nothing (`RefreshDatabase` runs
         * no seeders) -- so without this grant the refusal below would come from the PERMISSION
         * clause and the case would pass with the tenant predicate deleted. CLAUDE.md's rule, and
         * the exact instrument weakness the support-assignment roster had to repair: "key a refusal
         * assertion on the REASON".
         */
        $this->grantPermission(\App\Models\User::find($attacker->id), 'Manage Support Ticket');
        (new \App\Models\User)->flushCache();
        $attacker = \App\Models\User::find($attacker->id);

        $this->assertTrue($attacker->isAbleTo('Manage Support Ticket'),
            'PREMISE: the attacker does not hold the desk permission, so the refusal below measures '
            . 'the gate rather than the tenant boundary.');

        $ticketId = $this->ticketFor($victimStore->id, 'open');

        $this->assertSame('open', (string) DB::table('support_tickets')->where('id', $ticketId)->value('status'),
            'PREMISE: the fixture ticket is not in the state this probe starts from.');

        $response = $this->actingAs($attacker)
            ->post("/ticket-status-change/{$ticketId}", ['status' => 'In Progress']);

        $after = (string) DB::table('support_tickets')->where('id', $ticketId)->value('status');

        $this->assertSame('open', $after,
            'CROSS-TENANT WRITE: a merchant changed another tenant\'s support-ticket status. The '
            . 'attacker holds the desk permission, so the only thing standing here is '
            . 'actingTenantStoreIds() plus StoreScope on SupportTicket -- if this fails, the '
            . 'explicit predicate has gone and the model has left config/tenancy.php\'s '
            . 'scoped_models or stopped registering the scope.');

        $this->assertStringContainsString('Ticket not found', (string) $response->getContent(),
            'The refusal no longer comes from the scoped lookup, so this test may be passing for a '
            . 'different reason than the one it documents.');
    }

    /**
     * `D-P6-14`'s ANSWER: A SAME-TENANT PRINCIPAL WITH NONE OF THE DESK PERMISSIONS IS REFUSED.
     *
     * This case used to assert the opposite and said so in its own message -- it recorded the state
     * the question was asked about. The question is answered and the case is re-pointed, with the
     * same fixture, so the inversion is visible in the diff rather than hidden by a deletion.
     */
    public function test_a_same_tenant_principal_without_any_support_permission_is_refused(): void
    {
        [$owner, $store] = $this->makeTenant();

        $staff = $this->makeStaff($owner, ['current_store' => $store->id]);

        foreach (['Manage Support Ticket', 'Replay Support Ticket', 'Delete Support Ticket'] as $permission) {
            $this->assertFalse($staff->isAbleTo($permission),
                "PREMISE: the staff fixture holds '{$permission}', so this case no longer measures a "
                . 'principal without the support permissions.');
        }

        $ticketId = $this->ticketFor($store->id, 'open');

        $response = $this->actingAs($staff)
            ->post("/ticket-status-change/{$ticketId}", ['status' => 'In Progress']);

        $this->assertSame(
            'open',
            (string) DB::table('support_tickets')->where('id', $ticketId)->value('status'),
            'A principal holding none of the three support permissions changed a ticket status.'
        );

        /* THE REASON, NOT JUST THE OUTCOME: this principal resolves a tenant that owns the ticket,
           so "Ticket not found" here would mean the gate had been replaced by a tenancy accident. */
        $this->assertStringContainsString(__('Permission denied.'), (string) $response->getContent(),
            'The refusal did not come from the permission gate.');
    }

    /** THE CONTROL: the same fixture WITH the permission writes, so the refusal above is not vacuous. */
    public function test_the_same_principal_holding_the_permission_does_change_the_status(): void
    {
        [$owner, $store] = $this->makeTenant();

        $staff = $this->makeStaff($owner, ['current_store' => $store->id]);
        $this->grantPermission(\App\Models\User::find($staff->id), 'Replay Support Ticket');
        (new \App\Models\User)->flushCache();
        $staff = \App\Models\User::find($staff->id);

        $ticketId = $this->ticketFor($store->id, 'open');

        $this->actingAs($staff)->post("/ticket-status-change/{$ticketId}", ['status' => 'In Progress']);

        $this->assertSame(
            'In Progress',
            (string) DB::table('support_tickets')->where('id', $ticketId)->value('status'),
            'THE GATE IS NOW A LOCKOUT: a tenant colleague holding `Replay Support Ticket` cannot '
            . 'change a status on their own tenant\'s ticket, so every refusal in this file is '
            . 'satisfied by a door nobody can open.'
        );
    }
}
