<?php

namespace Tests\Feature\Support;

use App\Models\Store;
use App\Models\User;
use App\Services\SupportTicketAssignments;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `SUPPORT-001` GAP (a), THE ASSIGNEE AND SLA HALVES — WHO OWNS A TICKET, AND BY WHEN.
 * =================================================================================================
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `SUPPORT-001` row measured the desk per limb and
 * found: *"two desks exist and **neither carries a team, an assignee or an SLA column**"*. Measured
 * again on this branch before a line was written — `assignee`, `assigned_to` and `sla` occur in
 * `app/` only in `CarrierPerformance`, `PlatformOperationsControls` and `OrderNotePolicy`, none of
 * which is the support desk — so the premise held and this is new capability, not a second copy.
 *
 * WHAT IS IN THIS SLICE AND WHAT IS NOT. Assignment and the response SLA. **Support TEAMS, videos
 * and the platform→merchant knowledge base are NOT here**: the row's gap (c) records that the last
 * two overlap Phase 03's separately scoped bilingual Documentation Center and asks the owner which
 * phase owns them, and a team is a grouping whose vocabulary nobody has ruled on. Those stay the
 * owner's and are named as not attempted rather than guessed at.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THE ASSIGNEE PREDICATE IS THE RISK, AND WHY IT IS DRIVEN FROM BOTH SIDES
 * -------------------------------------------------------------------------------------------------
 *
 * The door takes a USER ID FROM REQUEST INPUT, which CLAUDE.md records as the single most
 * productive defect shape in this codebase (*"Always derive the target from the authenticated
 * principal; never from request input"* — five handlers in S16, twenty-six more in S19). A
 * merchant who may name any `users.id` can attach another tenant's staff member to their own
 * ticket, and that name then renders on a screen beside the shopper's message. So the candidate is
 * checked against the ACTING PRINCIPAL'S OWN TENANT ROOT, and
 * {@see test_a_user_from_another_tenant_cannot_be_named_as_the_assignee} drives the refusal while
 * {@see test_the_merchants_own_staff_member_can_be_named} drives the control — without which a
 * predicate that refused EVERY candidate would pass the refusal case.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE SLA IS MEASURED AGAINST A REAL FIRST RESPONSE, AND `sender` IS WHAT DECIDES WHOSE IT WAS
 * -------------------------------------------------------------------------------------------------
 *
 * `support_conversions.sender` is the string `user` for a SHOPPER's reply and the replying user's
 * id for a MERCHANT's — `SupportTicketController::conversion_store()` writes
 * `$post['sender'] = $user->id` and `SupportConversion::replyBy()` branches on exactly that. So an
 * SLA that counted any reply would be MET by the shopper chasing their own unanswered ticket, which
 * is the opposite of what the clause means.
 * {@see test_a_shoppers_own_reply_does_not_meet_the_response_sla} is that case and it is the one
 * assertion here that could not be written from the schema alone.
 */
class TicketAssignmentAndSlaTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $owner;

    private Store $ownStore;

    private User $staff;

    private int $ticket;

    protected function setUp(): void
    {
        parent::setUp();

        [$owner, $store] = $this->makeTenant();
        $this->owner = $owner;
        $this->ownStore = $store;
        /*
         * AN EXPLICIT NAME CARRYING A CHARACTER BLADE ESCAPES, and this is the fix for a real red
         * rather than a decoration. The assignee assertion below compared a model attribute against
         * RENDERED text, so it was green only while the generated name happened to contain no such
         * character: it went red on 2026-12-05 against a correct page, `Mr. Owen O'Keefe` having
         * rendered as `Mr. Owen O&#039;Keefe`. Decoding the page, or escaping the expectation,
         * fixes the red but leaves the case driven by the faker's dice -- MEASURED: with a
         * generated name the raw-print mutation (`{{ }}` -> `{!! !!}`) SURVIVES, because on most
         * rolls the two spellings are identical. Pinning the name is what makes the case
         * deterministic AND able to tell an escaped page from an unescaped one.
         */
        $this->staff = $this->makeStaff($this->owner, ['name' => "Mu'tazz O'Keefe"]);
        $this->ticket = $this->ticketFor((int) $this->ownStore->id);

        $this->grantPermission(User::find($this->owner->id), 'Manage Support Ticket');
        $this->owner = User::find($this->owner->id);

        (new User)->flushCache();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function ticketFor(int $storeId): int
    {
        return (int) DB::table('support_tickets')->insertGetId([
            'store_id' => $storeId,
            'ticket_id' => 'T-' . $this->uniqueFixtureRef(),
            'title' => 'PRINTER WILL NOT FEED',
            'description' => 'The label printer jams on every third label.',
            'status' => 'open',
            'created_by' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Every assignment row for a ticket, read RAW — see the class docblock on scoped reads. */
    private function rows(int $ticketId): array
    {
        return DB::table(SupportTicketAssignments::TABLE)
            ->where('support_ticket_id', $ticketId)
            ->get()
            ->all();
    }

    private function assignAs(User $actor, array $payload, ?int $ticketId = null)
    {
        return $this->actingAs($actor, 'web')
            ->post(route('support_ticket.assign', $ticketId ?? $this->ticket), $payload);
    }

    /** A merchant's own reply on a ticket: `sender` is the replying USER's id. */
    private function merchantReply(int $ticketId, int $userId, Carbon $at): void
    {
        DB::table('support_conversions')->insert([
            'ticket_id' => $ticketId,
            'description' => 'We are sending a replacement roller.',
            'attachments' => '[]',
            'sender' => (string) $userId,
            'store_id' => $this->ownStore->id,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    /** A shopper's own reply: `sender` is the literal string `user`. */
    private function shopperReply(int $ticketId, Carbon $at): void
    {
        DB::table('support_conversions')->insert([
            'ticket_id' => $ticketId,
            'description' => 'Has anybody looked at this yet?',
            'attachments' => '[]',
            'sender' => 'user',
            'store_id' => $this->ownStore->id,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    // -------------------------------------------------------------------------------------------
    //  THE DOOR'S GATES
    // -------------------------------------------------------------------------------------------

    /**
     * THE FIRST VERSION OF THIS CASE PASSED FOR THE WRONG REASON AND A MUTATION PROVED IT.
     *
     * It used a bare `makeMerchant()` -- a merchant with NO STORE. `actingTenantStoreIds()` then
     * answers `[]`, so the request was refused by the TENANT branch and deleting the permission
     * check entirely left the case green (measured: mutation 1 SURVIVED). CLAUDE.md names the
     * failure exactly: *"key a refusal assertion on the REASON"*.
     *
     * So this principal is now a COMPLETE tenant -- their own store, their own ticket, their own
     * staff member -- for whom every other predicate on the door passes, and the refusal is
     * asserted on the message only the permission gate produces.
     */
    public function test_the_door_refuses_a_principal_without_the_desks_permission(): void
    {
        [$outsider, $outsiderStore] = $this->makeTenant();
        $outsiderStaff = $this->makeStaff($outsider);
        $outsiderTicket = $this->ticketFor((int) $outsiderStore->id);

        $this->assertFalse($outsider->isAbleTo('Manage Support Ticket'),
            'PREMISE: the fixture already holds the permission, so a refusal below would prove nothing.');
        $this->assertNotSame([], \App\Models\Store::withoutGlobalScopes()
            ->where('created_by', $outsider->id)->pluck('id')->all(),
            'PREMISE: this principal resolves no tenant, so the tenant branch would refuse them and '
            . 'this case would not be about the permission at all -- the defect that let mutation 1 '
            . 'survive.');

        $response = $this->assignAs($outsider, ['assigned_to' => $outsiderStaff->id], $outsiderTicket);

        $this->assertSame([], $this->rows($outsiderTicket),
            'A principal with no support-desk permission assigned a ticket in their own tenant.');
        $response->assertSessionHas('error', __('Permission denied.'));
    }

    public function test_the_door_refuses_a_staff_member_who_resolves_no_tenant(): void
    {
        $unresolved = $this->makeStaff($this->owner, ['current_store' => null]);
        $this->grantPermission(User::find($unresolved->id), 'Manage Support Ticket');
        (new User)->flushCache();
        $unresolved = User::find($unresolved->id);

        [, $victimStore] = $this->makeTenant();
        $victimTicket = $this->ticketFor((int) $victimStore->id);

        $this->assertNull($unresolved->current_store,
            'PREMISE: the staff member resolves a tenant, so this case cannot reach the null-tenant path.');
        $this->assertTrue($unresolved->isAbleTo('Manage Support Ticket'),
            'PREMISE: the grant did not take, so a refusal would be the permission gate talking.');

        $this->assignAs($unresolved, ['assigned_to' => $unresolved->id], $victimTicket);

        $this->assertSame([], $this->rows($victimTicket),
            'A principal for whom StoreScope adds no predicate assigned another tenant\'s ticket.');
    }

    /**
     * RECORDING THE SHIPPED AUDIENCE OF THIS DESK, NOT DECIDING IT. `index()` excludes the operator
     * by a `type != 'super admin'` string test and the traceability row names that as part of
     * `D-P6-14`, an OPEN owner question. So this door asks the same permission the rest of the desk
     * asks and adds no operator bypass: `isAbleTo()` refuses the operator by construction
     * (`permissions_as_gates => false`, no super-admin bypass), and giving one here would answer
     * D-P6-14 in passing. If the owner rules the other way this case is the line to change.
     */
    public function test_the_platform_operator_is_refused_like_the_rest_of_this_desk(): void
    {
        $operator = $this->makePlatformAdmin();

        $response = $this->assignAs($operator, ['assigned_to' => $this->staff->id]);

        $this->assertSame([], $this->rows($this->ticket),
            'The operator assigned a merchant\'s ticket; D-P6-14 would have been answered by a side effect.');

        /*
         * KEYED ON THE REASON, because the operator would ALSO be refused one step later: they
         * resolve no type-`admin` tenant root, so `assignableUserIds()` is empty and the assignee
         * check refuses them with a different message. Asserting only "no row" cannot tell the two
         * apart, and mutation 1 (the permission gate deleted) survived on exactly that ambiguity.
         */
        $response->assertSessionHas('error', __('Permission denied.'));
    }

    // -------------------------------------------------------------------------------------------
    //  THE ASSIGNEE PREDICATE
    // -------------------------------------------------------------------------------------------

    public function test_a_user_from_another_tenant_cannot_be_named_as_the_assignee(): void
    {
        [$otherMerchant] = $this->makeTenant();
        $otherStaff = $this->makeStaff($otherMerchant);

        $this->assignAs($this->owner, ['assigned_to' => $otherStaff->id]);

        $this->assertSame([], $this->rows($this->ticket),
            'A user outside the acting tenant was attached to this tenant\'s ticket.');
    }

    public function test_the_merchants_own_staff_member_can_be_named(): void
    {
        $this->assignAs($this->owner, ['assigned_to' => $this->staff->id]);

        $rows = $this->rows($this->ticket);

        $this->assertCount(1, $rows, 'The control case wrote no assignment, so every refusal above is vacuous.');
        $this->assertSame((int) $this->staff->id, (int) $rows[0]->assigned_to);
        $this->assertSame((int) $this->owner->id, (int) $rows[0]->assigned_by);
    }

    public function test_the_merchant_themselves_can_be_named(): void
    {
        $this->assignAs($this->owner, ['assigned_to' => $this->owner->id]);

        $rows = $this->rows($this->ticket);

        $this->assertCount(1, $rows, 'The tenant ROOT was refused as an assignee on their own ticket.');
        $this->assertSame((int) $this->owner->id, (int) $rows[0]->assigned_to);
    }

    // -------------------------------------------------------------------------------------------
    //  THE ROW
    // -------------------------------------------------------------------------------------------

    /**
     * THE LESSON `conversion_store()` ALREADY PAID FOR. That door filed a reply under
     * `getCurrentStore()`, the ACTOR's store — `null` for an unresolved staff member and the
     * hardcoded `1` for the operator — so an operator's reply on tenant B's ticket landed in store
     * 1. The store a row about a ticket can mean is the TICKET's.
     */
    public function test_the_row_carries_the_tickets_store_and_not_the_actors(): void
    {
        $secondStore = $this->makeStore($this->owner);
        $this->owner->current_store = $secondStore->id;
        $this->owner->save();
        (new User)->flushCache();

        $this->assignAs(User::find($this->owner->id), ['assigned_to' => $this->staff->id]);

        $rows = $this->rows($this->ticket);

        $this->assertCount(1, $rows);
        $this->assertSame((int) $this->ownStore->id, (int) $rows[0]->store_id,
            'The assignment was filed under the ACTOR\'s current store rather than the ticket\'s.');
    }

    public function test_reassigning_updates_the_one_row_rather_than_adding_a_second(): void
    {
        $second = $this->makeStaff($this->owner);

        $this->assignAs($this->owner, ['assigned_to' => $this->staff->id]);
        $this->assignAs($this->owner, ['assigned_to' => $second->id]);

        $rows = $this->rows($this->ticket);

        $this->assertCount(1, $rows, 'Re-assignment left two live assignments for one ticket.');
        $this->assertSame((int) $second->id, (int) $rows[0]->assigned_to);
    }

    /**
     * THE ENGINE, NOT THE SERVICE, IS THE GUARANTEE — the argument `SUPPORT-001`'s ticket-reference
     * index already makes: two requests can both find no row and both insert.
     */
    public function test_the_engine_refuses_a_second_assignment_row_for_one_ticket(): void
    {
        $this->assignAs($this->owner, ['assigned_to' => $this->staff->id]);
        $this->assertCount(1, $this->rows($this->ticket), 'PREMISE: nothing was assigned.');

        $this->expectException(QueryException::class);

        DB::table(SupportTicketAssignments::TABLE)->insert([
            'store_id' => $this->ownStore->id,
            'support_ticket_id' => $this->ticket,
            'assigned_to' => $this->staff->id,
            'assigned_by' => $this->owner->id,
            'response_due_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_deleting_a_ticket_removes_its_assignment(): void
    {
        $this->grantPermission(User::find($this->owner->id), 'Delete Support Ticket');
        (new User)->flushCache();

        $this->assignAs(User::find($this->owner->id), ['assigned_to' => $this->staff->id]);
        $this->assertCount(1, $this->rows($this->ticket), 'PREMISE: nothing was assigned.');

        $this->actingAs(User::find($this->owner->id), 'web')
            ->delete(route('support_ticket.destroy', $this->ticket));

        $this->assertSame([], $this->rows($this->ticket),
            'A deleted ticket left its assignment row behind.');
    }

    // -------------------------------------------------------------------------------------------
    //  THE SLA TARGET
    // -------------------------------------------------------------------------------------------

    public function test_the_target_defaults_to_the_declared_window(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 09:00:00'));

        $this->assignAs($this->owner, ['assigned_to' => $this->staff->id]);

        $rows = $this->rows($this->ticket);

        $this->assertCount(1, $rows);
        $this->assertSame(
            Carbon::parse('2026-12-05 09:00:00')
                ->addHours(SupportTicketAssignments::DEFAULT_DUE_WITHIN_HOURS)
                ->toDateTimeString(),
            Carbon::parse($rows[0]->response_due_at)->toDateTimeString(),
            'A request naming no window did not take the declared default.'
        );
    }

    public function test_a_named_window_from_the_allowlist_is_honoured(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 09:00:00'));

        $hours = SupportTicketAssignments::DUE_WITHIN_HOURS[0];

        $this->assignAs($this->owner, [
            'assigned_to' => $this->staff->id,
            'response_due_hours' => $hours,
        ]);

        $rows = $this->rows($this->ticket);

        $this->assertCount(1, $rows);
        $this->assertSame(
            Carbon::parse('2026-12-05 09:00:00')->addHours($hours)->toDateTimeString(),
            Carbon::parse($rows[0]->response_due_at)->toDateTimeString()
        );
    }

    /**
     * A SAFE SET, NOT A BLOCKLIST, which is CLAUDE.md's rule — and the value below is the reason it
     * matters: a free-text window lets one request park an SLA beyond any horizon the screen can
     * show, so the ticket renders as permanently within target.
     */
    public function test_a_window_outside_the_allowlist_is_refused(): void
    {
        $this->assertNotContains(99999, SupportTicketAssignments::DUE_WITHIN_HOURS,
            'PREMISE: the value this case calls arbitrary is in the allowlist.');

        $this->assignAs($this->owner, [
            'assigned_to' => $this->staff->id,
            'response_due_hours' => 99999,
        ]);

        $this->assertSame([], $this->rows($this->ticket),
            'An arbitrary SLA window was accepted from request input.');
    }

    // -------------------------------------------------------------------------------------------
    //  THE SLA STATE
    // -------------------------------------------------------------------------------------------

    public function test_an_unassigned_ticket_has_no_sla_state(): void
    {
        $this->assertSame('unassigned', SupportTicketAssignments::slaStateFor($this->ticket)['state']);
    }

    public function test_the_state_is_pending_before_the_target_and_breached_after(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 09:00:00'));
        $this->assignAs($this->owner, ['assigned_to' => $this->staff->id, 'response_due_hours' => 4]);

        Carbon::setTestNow(Carbon::parse('2026-12-05 12:00:00'));
        $this->assertSame('pending', SupportTicketAssignments::slaStateFor($this->ticket)['state'],
            'Three hours into a four-hour target is not yet a breach.');

        Carbon::setTestNow(Carbon::parse('2026-12-05 13:30:00'));
        $this->assertSame('breached', SupportTicketAssignments::slaStateFor($this->ticket)['state'],
            'The target passed with no merchant reply and the state did not say so.');
    }

    public function test_a_merchant_reply_before_the_target_meets_the_sla(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 09:00:00'));
        $this->assignAs($this->owner, ['assigned_to' => $this->staff->id, 'response_due_hours' => 4]);

        $this->merchantReply($this->ticket, (int) $this->staff->id, Carbon::parse('2026-12-05 10:00:00'));

        Carbon::setTestNow(Carbon::parse('2026-12-06 09:00:00'));

        $state = SupportTicketAssignments::slaStateFor($this->ticket);

        $this->assertSame('met', $state['state'],
            'A reply an hour into a four-hour target did not meet the SLA -- and a day has since passed, '
            . 'so a state computed from the clock alone would read "breached" here.');
    }

    public function test_a_merchant_reply_after_the_target_is_recorded_as_missed(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 09:00:00'));
        $this->assignAs($this->owner, ['assigned_to' => $this->staff->id, 'response_due_hours' => 4]);

        $this->merchantReply($this->ticket, (int) $this->staff->id, Carbon::parse('2026-12-05 20:00:00'));

        Carbon::setTestNow(Carbon::parse('2026-12-06 09:00:00'));

        $this->assertSame('missed', SupportTicketAssignments::slaStateFor($this->ticket)['state'],
            'A reply eleven hours into a four-hour target was recorded as having met it.');
    }

    /**
     * THE ONE ASSERTION HERE THAT COULD NOT BE WRITTEN FROM THE SCHEMA. `sender` is `user` for the
     * shopper; counting it would let the shopper chasing their own unanswered ticket satisfy the
     * merchant's SLA.
     */
    public function test_a_shoppers_own_reply_does_not_meet_the_response_sla(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 09:00:00'));
        $this->assignAs($this->owner, ['assigned_to' => $this->staff->id, 'response_due_hours' => 4]);

        $this->shopperReply($this->ticket, Carbon::parse('2026-12-05 10:00:00'));

        Carbon::setTestNow(Carbon::parse('2026-12-05 14:00:00'));

        $this->assertSame('breached', SupportTicketAssignments::slaStateFor($this->ticket)['state'],
            'The shopper chasing their own ticket satisfied the merchant\'s response SLA.');
    }

    // -------------------------------------------------------------------------------------------
    //  THE SCREEN
    // -------------------------------------------------------------------------------------------

    public function test_the_reply_screen_names_the_assignee_and_the_sla_state(): void
    {
        $this->grantPermission(User::find($this->owner->id), 'Replay Support Ticket');
        (new User)->flushCache();

        Carbon::setTestNow(Carbon::parse('2026-12-05 09:00:00'));
        $this->assignAs(User::find($this->owner->id), ['assigned_to' => $this->staff->id, 'response_due_hours' => 4]);

        Carbon::setTestNow(Carbon::parse('2026-12-05 13:30:00'));

        $response = $this->actingAs(User::find($this->owner->id), 'web')
            ->get(route('support_ticket.edit', $this->ticket));

        $response->assertStatus(200);
        $response->assertSee('ss-ticket-sla--breached', false);

        /*
         * SCOPED TO THE CARD'S OWN ELEMENT, NOT TO THE PAGE. A whole-page `assertSee($staff->name)`
         * passed on the ASSIGNMENT DROPDOWN, which lists the same person -- so a mutation that
         * stopped resolving the assignee's name altogether SURVIVED (measured). CLAUDE.md records
         * the same shape in a stylesheet, where a dropped 44px target survived because another
         * component carried the same rule.
         */
        $this->assertSame(
            1,
            preg_match(
                '~ss-ticket-assignment__assignee[^>]*>([^<]*)<~',
                (string) $response->getContent(),
                $matches
            ),
            'The assignment card\'s assignee element is not on the page at all.'
        );
        /*
         * DECODED BEFORE COMPARING, AND THE REASON IS A MEASUREMENT RATHER THAN TIDINESS. This
         * compared the model attribute against the RENDERED text, so it was green only while the
         * fixture's generated name happened to contain no character Blade escapes. It went red on
         * 2026-12-05 against correct code and a correct page -- `Mr. Owen O'Keefe` rendered as
         * `Mr. Owen O&#039;Keefe` -- which is a test that passes on the faker's dice, the shape
         * CLAUDE.md §3 keeps recording in other forms.
         *
         * `e()` AND NOT `html_entity_decode()`, having written the decode first and then measured
         * what it gives up. Decoding the rendered text fixes the red too, but it compares a DECODED
         * page against a raw attribute, so a card printing the name through `{!! !!}` would satisfy
         * it just as well -- the assertion would stop being able to tell an escaped page from an
         * unescaped one. `e()` is exactly what Blade's `{{ }}` does, so this compares the rendered
         * text against what correct rendering produces.
         *
         * NEITHER HALF WORKS ALONE, and the mutation harness is what established it: with a
         * GENERATED name the raw-print mutation SURVIVES `e()`, because on most rolls the escaped
         * and unescaped spellings are identical. It is `setUp()`'s pinned `Mu'tazz O'Keefe` that
         * makes this limb bite; the two changes are one fix and removing either re-opens the hole.
         */
        $this->assertSame(e($this->staff->name), trim($matches[1]),
            'The assignment card does not name the assignee; the page may still mention them in the '
            . 'dropdown, which is why this assertion reads the card\'s own element.');
    }

    /**
     * BOTH DIRECTIONS, WHICH CLAUDE.md MAKES A STANDING REQUIREMENT FOR ANY UI CHANGE: the merchant
     * panel is bilingual Arabic (RTL) and English (LTR).
     *
     * WHAT THIS CAN AND CANNOT ESTABLISH, said plainly rather than overclaimed. It asserts that the
     * card's labels really go through the translator and come back ARABIC — which is the failure
     * mode a new string actually has here, since `RefusalReasonsAreTranslatedTest` scans `app/` and
     * a Blade file is not under `app/`, so nothing else would notice an untranslated label on this
     * screen. It does NOT measure layout or contrast: that needs a rendered page, and the card
     * introduces no colour or direction of its own (its badge classes are the ones the status badge
     * eight lines above already uses, and `ss-label__required` is `margin-inline-start`, which flips
     * itself).
     */
    public function test_the_card_is_arabic_for_an_arabic_merchant(): void
    {
        $this->grantPermission(User::find($this->owner->id), 'Replay Support Ticket');
        (new User)->flushCache();

        $this->assignAs($this->owner, ['assigned_to' => $this->staff->id]);

        /*
         * THE MERCHANT'S OWN `language` COLUMN, NOT `app()->setLocale('ar')` — and the first draft
         * of this case used the latter and FAILED for a reason worth recording. `SetLocate` runs on
         * the whole `web` group and re-reads the locale from the session, the cookie and then
         * `users.language` on every request, so a locale set in the test body is overwritten the
         * moment the request starts. Driving the column is also the real product path.
         *
         * THE EXPECTED STRINGS ARE READ FROM `ar.json` DIRECTLY for the same reason: calling `__()`
         * after the request would ask the translator in whatever locale the REQUEST left behind,
         * which is the merchant's — so with the card untranslated it would have compared English
         * with English and passed.
         */
        $merchant = User::find($this->owner->id);
        $merchant->language = 'ar';
        $merchant->save();
        (new User)->flushCache();

        $arabic = json_decode(
            (string) file_get_contents(base_path('resources/lang/ar.json')),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $response = $this->actingAs(User::find($this->owner->id), 'web')
            ->get(route('support_ticket.edit', $this->ticket));

        $response->assertStatus(200);

        foreach (['Assignment and SLA', 'Assigned To', 'Respond By', 'Assign'] as $key) {
            $this->assertArrayHasKey($key, $arabic,
                "PREMISE: '{$key}' has no row in ar.json at all, so the card cannot be Arabic.");
            $this->assertNotSame($key, $arabic[$key],
                "PREMISE: '{$key}' is declared in ar.json as its own English key, so the assertion "
                . 'below would compare English with English and pass on an untranslated card.');
            $response->assertSee($arabic[$key], false);
        }

        $this->assertSame(1, preg_match('/\\p{Arabic}/u', $arabic['Assignment and SLA']),
            'PREMISE: the card\'s own heading carries no Arabic script.');

        $response->assertSee(str_replace(':hours', '24', $arabic['Within :hours hours']), false);
    }

    /**
     * THE CARD IS ABSENT, NOT BROKEN, WHERE THE MIGRATION HAS NOT RUN — and that claim is made in
     * three docblocks, so it is asserted rather than trusted. The migration is CLAUDE.md §2's owner
     * escalation and may not have been executed on a given installation; a view that read the table
     * unconditionally would answer HTTP 500 on the merchant's own reply screen.
     */
    public function test_the_screen_still_works_where_the_assignment_table_does_not_exist(): void
    {
        $this->grantPermission(User::find($this->owner->id), 'Replay Support Ticket');
        (new User)->flushCache();

        \Illuminate\Support\Facades\Schema::drop(SupportTicketAssignments::TABLE);

        $this->assertFalse(SupportTicketAssignments::available(),
            'PREMISE: the table is still there, so this case does not test the missing-table path.');

        $response = $this->actingAs(User::find($this->owner->id), 'web')
            ->get(route('support_ticket.edit', $this->ticket));

        $response->assertStatus(200);
        $response->assertSee($this->ticket ? 'PRINTER WILL NOT FEED' : '', false);
        $response->assertDontSee('ss-ticket-assignment', false);
    }

    /**
     * AND THE DOOR SAYS SO RATHER THAN ANSWERING 500 — the other half of the same claim.
     */
    public function test_the_door_says_the_capability_is_absent_where_the_table_does_not_exist(): void
    {
        \Illuminate\Support\Facades\Schema::drop(SupportTicketAssignments::TABLE);

        $response = $this->assignAs($this->owner, ['assigned_to' => $this->staff->id]);

        $response->assertSessionHas('error', __('Ticket assignment is not available on this installation.'));
    }
}
