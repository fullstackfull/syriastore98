<?php

namespace Tests\Feature\Support;

use App\Models\SupportAccessApproval;
use App\Models\SupportAccessGrant;
use App\Models\User;
use App\Support\SupportAccess\AccessKind;
use App\Support\SupportAccess\SupportAccessAudit;
use App\Support\SupportAccess\SupportAccessGate;
use App\Support\SupportAccess\SupportAccessGrants;
use App\Support\SupportAccess\SupportAccessOperatorDesk;
use App\Support\SupportAccess\SupportAccessScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `SUPPORT-005` / `SUPPORT-004` — THE OPERATOR'S SUPPORT-ACCESS DESK: ASK, AND ANSWER.
 * =================================================================================================
 *
 * THIS IS THE ONE PIECE BOTH ROWS NAME AS STILL TO BUILD, AND THE TRACEABILITY MATRIX SAYS SO IN
 * TWO PLACES. `SUPPORT-005`'s *Next action*: *"Still to build: the operator approval screen --
 * `SupportAccessGrants::decide()` is callable and nothing calls it from a surface."* `SUPPORT-004`'s
 * gap (b): *"what is still absent is the operator-facing request and approval UI -- which is also
 * why the merchant screen has no 'request access' control, since `request()` admits the store's
 * merchant but nothing would answer such a request."*
 *
 * So the N-approver rule of `SUPPORT-005` was enforced in code and reachable only from a test, and
 * `SupportAccessConsentController`'s own docblock recorded the merchant's missing request control as
 * blocked on this screen. Both are paid here.
 *
 * ENFORCEMENT IS NOT TOUCHED, and that is asserted rather than promised.
 * `J30` (2026-11-30) is *"Measure first, then enforce."* — it authorises the surfaces and the
 * measurement and explicitly NOT enforcement at the door. `test_no_new_file_reads_the_enforcement_switch`
 * is a census over the comment-stripped source of every file this slice adds.
 *
 * -------------------------------------------------------------------------------------------------
 *  «منفصل» IS WHAT THIS SCREEN COULD MOST EASILY DESTROY, SO IT IS THE FIRST THING ASSERTED
 * -------------------------------------------------------------------------------------------------
 *
 * `SUPPORT-005` requires emergency access to be a SEPARATE path: authorised by N distinct operator
 * approvals INSTEAD of merchant consent. A desk that let an operator approve an ORDINARY support
 * grant would collapse the two paths from the operator's side exactly as a forged consent control
 * would have collapsed them from the merchant's — which is the case
 * `SupportAccessConsentScreenTest::test_an_emergency_grant_is_shown_without_a_consent_control`
 * exists for. The mirror is here: `test_an_ordinary_support_grant_offers_no_approval_control`, and
 * a POSTed approval against one writes nothing.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE WAYS THIS FILE COULD PASS FOR THE WRONG REASON, AND WHAT IS DONE ABOUT EACH
 * -------------------------------------------------------------------------------------------------
 *
 *  1. A HANDLER CHECK BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE OVER HTTP (`GAP-307`). These
 *     routes DO carry `PlatformOperatorOnly`, which `abort(403)`s — so an HTTP refusal proves
 *     nothing about the handler. Every refusal is therefore ALSO driven by calling the handler
 *     directly with the route gate out of the way
 *     (`test_every_action_refuses_a_non_operator_with_the_route_gate_removed`), which is the leg
 *     `PlatformIncidentsScreenTest` and `PlatformFeatureControlScreenTest` already use.
 *  2. A REFUSAL AND A FAILURE ARE THE SAME STATUS. A 403 is also what the group's `auth` and a
 *     crash can produce, so every negative leg asserts the ROW — the approval table and the grant's
 *     own columns, read `withoutGlobalScopes()` — rather than the status alone.
 *  3. THE GRANTEE'S OWN APPROVAL. `SupportAccessGate::emergencyIsApproved()` ignores it and
 *     `SupportAccessGrants::decide()` refuses it, so a desk that drew the control for the grantee
 *     would offer a button that errors. The view's predicate and the door's are the same method,
 *     and both directions are driven.
 *  4. A STATUS CODE PHOTOGRAPHS THE WRONG SCREEN. With `add_on_managers` empty a module gate
 *     answers `redirect()->route('dashboard')` — HTTP 200 on the dashboard. The render cases assert
 *     a handle that exists only on this page, and `config(['app.debug' => false])` is set so the
 *     debug bar is not in the body being read.
 *  5. ONE FIXTURE NUMBER PLAYING TWO ROLES. Store 1 owned by user 1 made four distinct wrong
 *     answers identical in `PlatformUploaderDoorsTest`. The approver here is a THIRD operator,
 *     distinct from the grantee and from the requester, so "any operator", "the grantee" and "the
 *     requester" cannot be confused for one another.
 */
class SupportAccessOperatorDeskTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** @return array{0: User, 1: User, 2: \App\Models\Store} operator (grantee), merchant, store */
    private function tenantAndOperator(): array
    {
        $operator = $this->makePlatformAdmin();
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $merchant->current_store = $store->id;
        $merchant->save();
        (new User)->flushCache();

        return [$operator, $merchant, $store];
    }

    private function emergencyGrant(User $grantee, int $storeId): SupportAccessGrant
    {
        return SupportAccessGrants::request(
            $grantee,
            $storeId,
            AccessKind::EMERGENCY,
            SupportAccessScope::FULL,
            'The storefront is down and the merchant cannot be reached.',
            60
        );
    }

    private function supportGrant(User $grantee, int $storeId): SupportAccessGrant
    {
        return SupportAccessGrants::request(
            $grantee,
            $storeId,
            AccessKind::SUPPORT,
            SupportAccessScope::ORDERS,
            'The merchant asked us to look at order 4120.',
            60
        );
    }

    /** The approval rows for a grant, read past any scope. */
    private function approvalRows(int $grantId): array
    {
        return DB::table('support_access_approvals')->where('grant_id', $grantId)->get()->all();
    }

    /**
     * THE REFUSAL CAME FROM THE DESK'S OWN PREDICATE AND NOT FROM THE WRITER BEHIND IT.
     *
     * THIS METHOD EXISTS BECAUSE FOUR MUTATIONS SURVIVED WITHOUT IT, and the reason is the one
     * CLAUDE.md states as a rule: *key a refusal assertion on the REASON.* Every method on
     * `SupportAccessGrants` refuses by throwing, and `PlatformSupportAccessController` catches that
     * and emits a GENERIC "could not be recorded" sentence. So for each of
     *
     *   - the grantee approving their own,
     *   - an approval posted at an ordinary support grant,
     *   - an approver deciding twice,
     *   - a request whose reason is only spaces,
     *
     * deleting the controller's own pre-check left the row assertions GREEN, because the writer
     * refused instead and nothing was written either way. "Nothing happened" is the same fact in
     * both readings; WHICH RULE SAID SO is not. The two layers compose fail-closed at the door —
     * that is worth knowing and is not nothing — but the desk's clause is also what the VIEW draws
     * its control from, so a dead clause means a button that errors, and only the reason
     * distinguishes the two states.
     *
     * The two sentences differ by construction: the pre-check names the decision, the catch says
     * the write failed. Asserting the pre-check's own sentence is what makes those mutations
     * visible.
     */
    private function assertRefusedByTheDesksOwnPredicate(string $because): void
    {
        $this->assertSame(
            __('That request is not yours to decide, or it has already been decided.'),
            session('error'),
            $because
        );
    }

    // ---------------------------------------------------------------------------------------------
    //  PREMISES
    // ---------------------------------------------------------------------------------------------

    /**
     * PREMISE: the five routes exist and every one of them carries the operator gate.
     *
     * Without this, a 403 below could be a 404 from a route that was never declared, and a 200
     * could be a route that lost its gate.
     */
    public function test_premise_every_desk_route_exists_and_carries_the_operator_gate(): void
    {
        $expected = [
            ['GET', 'platform/support-access'],
            ['POST', 'platform/support-access/request'],
            ['POST', 'platform/support-access/1/approve'],
            ['POST', 'platform/support-access/1/decline'],
            ['POST', 'platform/support-access/1/end'],
        ];

        foreach ($expected as [$verb, $uri]) {
            $route = RouteFacade::getRoutes()->match(
                \Illuminate\Http\Request::create('/' . $uri, $verb)
            );

            $carries = false;

            foreach (array_filter($route->gatherMiddleware(), 'is_string') as $middleware) {
                if (str_contains($middleware, 'PlatformOperatorOnly')) {
                    $carries = true;
                }
            }

            $this->assertTrue($carries, $verb . ' /' . $uri . ' does not carry PlatformOperatorOnly.');
        }
    }

    /**
     * PREMISE: the emergency path really needs more than one approval in this harness, so the
     * N-approver cases below are not vacuous on a requirement of 1.
     */
    public function test_premise_two_approvals_are_required(): void
    {
        $this->assertSame(2, (int) config('support_access.emergency.required_approvals'));
    }

    // ---------------------------------------------------------------------------------------------
    //  THE SCREEN
    // ---------------------------------------------------------------------------------------------

    public function test_the_operator_sees_a_grant_awaiting_approval_with_its_reason_and_store(): void
    {
        config(['app.debug' => false]);

        [$operator, , $store] = $this->tenantAndOperator();
        $grant = $this->emergencyGrant($operator, (int) $store->id);

        $this->makeStore($operator, ['default_language' => 'en']);
        (new User)->flushCache();
        Cache::forget('admin_details');

        $response = $this->actingAs(User::find($operator->id))->get('/platform/support-access');

        $response->assertStatus(200);

        $body = (string) $response->getContent();

        $this->assertStringContainsString('data-ss-support-access-desk', $body,
            'the desk did not render; a 200 here can be the dashboard a module gate redirected to.');
        $this->assertStringContainsString('data-ss-support-access-grant="' . $grant->id . '"', $body);
        $this->assertStringContainsString('The storefront is down and the merchant cannot be reached.', $body,
            'the stated reason is what an approver decides on, so it must be on the page.');
        $this->assertStringContainsString((string) $store->name, $body,
            "the store the grant names is not on the page, so an approver cannot see whose data it is.");
    }

    public function test_a_merchant_cannot_open_the_desk_and_sees_no_other_tenants_grants(): void
    {
        [$operator, $merchant, $store] = $this->tenantAndOperator();
        $this->emergencyGrant($operator, (int) $store->id);

        $response = $this->actingAs(User::find($merchant->id))->get('/platform/support-access');

        $this->assertSame(403, $response->getStatusCode());
    }

    // ---------------------------------------------------------------------------------------------
    //  APPROVING, AND «منفصل»
    // ---------------------------------------------------------------------------------------------

    public function test_two_distinct_operators_approving_makes_an_emergency_grant_live(): void
    {
        [$grantee, , $store] = $this->tenantAndOperator();
        $grant = $this->emergencyGrant($grantee, (int) $store->id);

        $this->assertFalse(SupportAccessGate::emergencyIsApproved($grant->fresh()),
            'premise: a freshly requested emergency grant is not approved.');

        $first = $this->makePlatformAdmin();
        $second = $this->makePlatformAdmin();
        (new User)->flushCache();

        $this->actingAs(User::find($first->id))
            ->post('/platform/support-access/' . $grant->id . '/approve', ['note' => 'Confirmed by phone.']);

        $this->assertFalse(SupportAccessGate::emergencyIsApproved($grant->fresh()),
            'one approval satisfied a two-approver rule.');

        $this->actingAs(User::find($second->id))
            ->post('/platform/support-access/' . $grant->id . '/approve');

        $this->assertTrue(SupportAccessGate::emergencyIsApproved($grant->fresh()),
            'two distinct eligible approvals did not make the grant live.');

        $this->assertCount(2, $this->approvalRows((int) $grant->id));
    }

    public function test_the_grantee_may_not_approve_their_own_emergency_access(): void
    {
        [$grantee, , $store] = $this->tenantAndOperator();
        $grant = $this->emergencyGrant($grantee, (int) $store->id);

        $response = $this->actingAs(User::find($grantee->id))
            ->post('/platform/support-access/' . $grant->id . '/approve');

        $this->assertNotSame(404, $response->getStatusCode(),
            'the route does not exist, so "nothing was written" is satisfied by a 404 and this '
            . 'case proves nothing (CLAUDE.md: a row assertion is satisfied by a 404).');

        $this->assertRefusedByTheDesksOwnPredicate(
            'the grantee\'s own approval reached SupportAccessGrants::decide(), which refuses it '
            . 'too -- so nothing was written and the desk\'s own clause was never asked. The two '
            . 'layers compose fail-closed, which is lucky rather than designed: with the desk\'s '
            . 'clause deleted this case stayed GREEN (measured), and the view drew a button that '
            . 'errors.'
        );

        $this->assertSame([], $this->approvalRows((int) $grant->id),
            'the grantee\'s own approval was written. The gate ignores it, but a row that never '
            . 'counts is a trail that says a decision was made when none was.');
        $this->assertFalse(SupportAccessGate::emergencyIsApproved($grant->fresh()));

        /* THE CONTROL. Without it the refusal above is indistinguishable from a door that writes
           for nobody -- a crash, a validator, a missing route. A DIFFERENT operator posting the
           same form at the same grant must write. */
        $other = $this->makePlatformAdmin();
        (new User)->flushCache();

        $this->actingAs(User::find($other->id))
            ->post('/platform/support-access/' . $grant->id . '/approve');

        $this->assertCount(1, $this->approvalRows((int) $grant->id),
            'control: another operator\'s approval was not written either, so the refusal above '
            . 'was not about the grantee.');
    }

    public function test_the_desk_offers_the_grantee_no_approval_control_for_their_own_request(): void
    {
        config(['app.debug' => false]);

        [$grantee, , $store] = $this->tenantAndOperator();
        $grant = $this->emergencyGrant($grantee, (int) $store->id);

        $this->makeStore($grantee, ['default_language' => 'en']);
        (new User)->flushCache();
        Cache::forget('admin_details');

        $body = (string) $this->actingAs(User::find($grantee->id))
            ->get('/platform/support-access')->getContent();

        $this->assertStringContainsString('data-ss-support-access-grant="' . $grant->id . '"', $body,
            'premise: the grantee can see their own request.');
        $this->assertStringNotContainsString('data-ss-support-access-approve="' . $grant->id . '"', $body,
            'the desk drew an approve control the writer refuses, which is a button that errors.');
    }

    /**
     * THE POSITIVE CASE, AND IT WAS MISSING UNTIL A MUTATION SAID SO.
     *
     * Every other render case here asserts an ABSENCE — no approve control for the grantee, none on
     * an ordinary grant. An absence assertion is satisfied by a page that draws no control at all,
     * so renaming the handle the door tests key on left all of them GREEN (measured: mutation 15,
     * `data-ss-support-access-approve` renamed, SURVIVED). Without this case the whole render half
     * of this file could have been green against a desk with no buttons on it.
     *
     * BOTH CONTROLS, because `SUPPORT-005`'s N-approver rule is a control only if dissent is as
     * easy to record as assent. A desk offering only "approve" asks a leading question of the
     * person whose refusal is the whole mechanism.
     */
    public function test_an_eligible_approver_is_offered_the_approve_and_refuse_controls(): void
    {
        config(['app.debug' => false]);

        [$grantee, , $store] = $this->tenantAndOperator();
        $grant = $this->emergencyGrant($grantee, (int) $store->id);

        $approver = $this->makePlatformAdmin();
        $this->makeStore($approver, ['default_language' => 'en']);
        (new User)->flushCache();
        Cache::forget('admin_details');

        $body = (string) $this->actingAs(User::find($approver->id))
            ->get('/platform/support-access')->getContent();

        $this->assertStringContainsString('data-ss-support-access-approve="' . $grant->id . '"', $body,
            'an eligible approver is offered no approve control, so SupportAccessGrants::decide() '
            . 'is still callable only from a test -- which is exactly what SUPPORT-005 named as '
            . 'still to build.');
        $this->assertStringContainsString('data-ss-support-access-decline="' . $grant->id . '"', $body,
            'the desk offers approval without refusal. An N-approver rule whose dissent has no '
            . 'button is a rubber stamp.');
        $this->assertStringContainsString('data-ss-support-access-end="' . $grant->id . '"', $body,
            'the desk offers no way to end a live grant early.');
    }

    /**
     * AND THE REQUEST FORM IS ON THE PAGE. `SUPPORT-004`'s gap (b) names the request half as
     * absent, so its presence is the deliverable rather than an incidental.
     */
    public function test_the_desk_carries_the_request_form(): void
    {
        config(['app.debug' => false]);

        $operator = $this->makePlatformAdmin();
        $merchant = $this->makeMerchant();
        $this->makeStore($merchant);
        $this->makeStore($operator, ['default_language' => 'en']);
        (new User)->flushCache();
        Cache::forget('admin_details');

        $body = (string) $this->actingAs(User::find($operator->id))
            ->get('/platform/support-access')->getContent();

        $this->assertStringContainsString('data-ss-support-access-ask', $body,
            'the desk has no way to ask for access, so SUPPORT-004\'s request half is still absent '
            . 'and the merchant consent screen still has nothing to answer.');
        $this->assertStringContainsString(
            'action="' . route('platform.support_access.request') . '"',
            $body,
            'the request form does not post at the request route.'
        );
    }

    public function test_an_ordinary_support_grant_offers_no_approval_control(): void
    {
        config(['app.debug' => false]);

        [$grantee, , $store] = $this->tenantAndOperator();
        $grant = $this->supportGrant($grantee, (int) $store->id);

        $approver = $this->makePlatformAdmin();
        $this->makeStore($approver, ['default_language' => 'en']);
        (new User)->flushCache();
        Cache::forget('admin_details');

        $body = (string) $this->actingAs(User::find($approver->id))
            ->get('/platform/support-access')->getContent();

        $this->assertStringContainsString('data-ss-support-access-grant="' . $grant->id . '"', $body,
            'premise: an ordinary support grant is listed on the desk.');
        $this->assertStringNotContainsString('data-ss-support-access-approve="' . $grant->id . '"', $body,
            'SUPPORT-005 makes emergency access a SEPARATE path authorised by approvals INSTEAD of '
            . 'merchant consent. An approval control on an ordinary grant collapses the two paths '
            . 'from the operator\'s side.');
    }

    public function test_a_posted_approval_against_an_ordinary_support_grant_writes_nothing(): void
    {
        [$grantee, , $store] = $this->tenantAndOperator();
        $grant = $this->supportGrant($grantee, (int) $store->id);

        $approver = $this->makePlatformAdmin();
        (new User)->flushCache();

        $response = $this->actingAs(User::find($approver->id))
            ->post('/platform/support-access/' . $grant->id . '/approve');

        $this->assertNotSame(404, $response->getStatusCode(),
            'the route does not exist, so this case is satisfied by a 404 and proves nothing.');

        $this->assertRefusedByTheDesksOwnPredicate(
            'the forged approval reached SupportAccessGrants::decide(), whose own "Only emergency '
            . 'access is approved" clause refused it -- so nothing was written and the desk\'s own '
            . 'clause was never asked. Measured: with that clause deleted this case stayed GREEN '
            . 'while the view began drawing an approval control on ordinary support grants, which '
            . 'is SUPPORT-005\'s two paths collapsing from the operator\'s side.'
        );

        $this->assertSame([], $this->approvalRows((int) $grant->id),
            'an approval was recorded against an ordinary support grant, so the forged control '
            . 'does what the absent one would have.');

        $row = DB::table('support_access_grants')->where('id', $grant->id)->first();
        $this->assertNull($row->consented_at,
            'approving an ordinary grant consented to it on the merchant\'s behalf.');

        /* THE CONTROL: the SAME approver, the SAME form, against an EMERGENCY grant, writes. So
           the refusal above is about the KIND and not about this approver or this door. */
        $emergency = $this->emergencyGrant($grantee, (int) $store->id);

        $this->actingAs(User::find($approver->id))
            ->post('/platform/support-access/' . $emergency->id . '/approve');

        $this->assertCount(1, $this->approvalRows((int) $emergency->id),
            'control: the same approver could not approve an emergency grant either.');
    }

    public function test_one_decline_is_fatal_however_many_approvals_sit_beside_it(): void
    {
        [$grantee, , $store] = $this->tenantAndOperator();
        $grant = $this->emergencyGrant($grantee, (int) $store->id);

        $first = $this->makePlatformAdmin();
        $second = $this->makePlatformAdmin();
        $third = $this->makePlatformAdmin();
        (new User)->flushCache();

        foreach ([$first, $second] as $approver) {
            $this->actingAs(User::find($approver->id))
                ->post('/platform/support-access/' . $grant->id . '/approve');
        }

        $this->assertTrue(SupportAccessGate::emergencyIsApproved($grant->fresh()),
            'premise: two approvals made it live before the decline.');

        $this->actingAs(User::find($third->id))
            ->post('/platform/support-access/' . $grant->id . '/decline', ['note' => 'Ask the merchant first.']);

        $this->assertFalse(SupportAccessGate::emergencyIsApproved($grant->fresh()),
            'one recorded decline did not kill the grant.');
        $this->assertCount(3, $this->approvalRows((int) $grant->id));
    }

    /**
     * THE DESK SHOWS WHAT THE DOOR WOULD DO, NOT AN ARITHMETIC OF ITS OWN.
     *
     * `SupportAccessOperatorDesk::approvalSummary()` takes `live` from
     * `SupportAccessGate::emergencyIsApproved()` rather than computing `approved >= required`, and
     * THIS CASE EXISTS BECAUSE A MUTATION REPLACING IT WITH THAT ARITHMETIC SURVIVED everything
     * else in this file. The two disagree on exactly one input — enough approvals WITH a decline
     * beside them — because the gate treats one decline as fatal and a count does not. Under the
     * mutant the desk told an operator a grant was LIVE while the door refused it, which is the
     * worse of the two directions: a figure computed twice is a figure that drifts, and the drift
     * here is a false statement about who can reach a merchant's data.
     *
     * The all-lower-case lesson from CLAUDE.md applies: an input where the two readings AGREE
     * cannot tell them apart. Two approvals alone agree; two approvals plus a decline do not.
     */
    public function test_the_rendered_state_follows_the_gate_and_not_an_approval_count(): void
    {
        config(['app.debug' => false]);

        [$grantee, , $store] = $this->tenantAndOperator();
        $grant = $this->emergencyGrant($grantee, (int) $store->id);

        $first = $this->makePlatformAdmin();
        $second = $this->makePlatformAdmin();
        $third = $this->makePlatformAdmin();
        $this->makeStore($third, ['default_language' => 'en']);
        (new User)->flushCache();
        Cache::forget('admin_details');

        foreach ([$first, $second] as $approver) {
            $this->actingAs(User::find($approver->id))
                ->post('/platform/support-access/' . $grant->id . '/approve');
        }

        /* PREMISE: with two approvals and no decline the desk says it is live, so the assertion
           below is about the decline and not about a badge that never appears. */
        $body = (string) $this->actingAs(User::find($third->id))
            ->get('/platform/support-access')->getContent();

        $this->assertStringContainsString(__('Emergency access is live'), $body,
            'premise: two approvals did not make the desk show the grant as live.');

        $this->actingAs(User::find($third->id))
            ->post('/platform/support-access/' . $grant->id . '/decline');

        $body = (string) $this->actingAs(User::find($third->id))
            ->get('/platform/support-access')->getContent();

        $this->assertStringNotContainsString(__('Emergency access is live'), $body,
            'the desk still shows the grant as live after a decline. The gate treats one decline '
            . 'as fatal however many approvals sit beside it, so the screen is now telling an '
            . 'operator something the door would refuse.');
        $this->assertStringContainsString(__('Refused by staff'), $body,
            'the desk does not say that staff refused it, so the decline is invisible on the one '
            . 'screen the decision is made from.');
    }

    /**
     * AND THE DESK DOES NOT COUNT AN APPROVAL THE GATE DISCARDS.
     *
     * THIS CASE IS THE SECOND ATTEMPT AT SEPARATING `live` FROM `approved >= required`, AND THE
     * FIRST ONE WAS WRONG IN AN INSTRUCTIVE WAY. A decline was the obvious separating input — and
     * the mutant replacing `live` with the arithmetic SURVIVED it, because the view's state chain
     * tests `declined > 0` FIRST and never reaches `live` at all. The mutation was equivalent for
     * that input, which is CLAUDE.md's rule restated: when a mutant survives, ask what input makes
     * the two behaviours DISAGREE rather than weakening the mutation.
     *
     * The input that does is a **self-approval with no decline beside it**:
     * `SupportAccessGate::emergencyIsApproved()` discards an approval whose `approver_id` is the
     * grantee, so one real approval plus the grantee's own is 1 of 2 to the gate and 2 of 2 to a
     * count.
     *
     * THE ROW IS INSERTED RAW, AND THAT IS THE REALISTIC SHAPE RATHER THAN A CONTRIVANCE.
     * `SupportAccessGrants::decide()` refuses the grantee today, so this row cannot be made through
     * the product — but the UNIQUE index is the only thing in the SCHEMA that constrains this
     * table, rows exist from before any rule, and the gate's own discard clause exists precisely
     * because it does not trust the writer to be the only author. A desk that trusted the count
     * would present such a row as a satisfied approval requirement.
     */
    public function test_the_desk_does_not_count_an_approval_the_gate_discards(): void
    {
        config(['app.debug' => false]);

        [$grantee, , $store] = $this->tenantAndOperator();
        $grant = $this->emergencyGrant($grantee, (int) $store->id);

        $real = $this->makePlatformAdmin();
        $reader = $this->makePlatformAdmin();
        $this->makeStore($reader, ['default_language' => 'en']);
        (new User)->flushCache();
        Cache::forget('admin_details');

        $this->actingAs(User::find($real->id))
            ->post('/platform/support-access/' . $grant->id . '/approve');

        DB::table('support_access_approvals')->insert([
            'grant_id' => (int) $grant->id,
            'approver_id' => (int) $grantee->id,
            'decision' => SupportAccessApproval::APPROVED,
            'note' => null,
            'decided_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /* PREMISE: two rows exist and none of them is a decline, so a count-based reading says
           "live" and this case is really about WHOSE approvals they are. */
        $this->assertCount(2, $this->approvalRows((int) $grant->id));
        $this->assertSame(0, SupportAccessOperatorDesk::approvalSummary($grant->fresh())['declined']);

        $this->assertFalse(
            SupportAccessOperatorDesk::approvalSummary($grant->fresh())['live'],
            'the desk counted the grantee\'s own approval towards the requirement. The gate '
            . 'discards it, so the screen would be claiming an authorisation the door refuses.'
        );

        $body = (string) $this->actingAs(User::find($reader->id))
            ->get('/platform/support-access')->getContent();

        $this->assertStringNotContainsString(__('Emergency access is live'), $body,
            'the desk shows the grant as live on the strength of the grantee\'s own approval.');
        $this->assertStringContainsString(__('Waiting for staff approval'), $body,
            'the desk does not say it is still waiting, so an operator reading it cannot tell '
            . 'that one more approval is needed.');
    }

    public function test_an_approver_may_not_decide_twice(): void
    {
        [$grantee, , $store] = $this->tenantAndOperator();
        $grant = $this->emergencyGrant($grantee, (int) $store->id);

        $approver = $this->makePlatformAdmin();
        (new User)->flushCache();

        $this->actingAs(User::find($approver->id))
            ->post('/platform/support-access/' . $grant->id . '/approve');
        $this->actingAs(User::find($approver->id))
            ->post('/platform/support-access/' . $grant->id . '/approve');

        $this->assertRefusedByTheDesksOwnPredicate(
            'the second post reached SupportAccessGrants::decide(), whose own "already decided" '
            . 'clause and UNIQUE index refused it -- so the count stayed at 1 and the desk\'s own '
            . 'clause was never asked. Measured: with that clause deleted this case stayed GREEN '
            . 'while the view offered the same approver the button a second time.'
        );

        $this->assertCount(1, $this->approvalRows((int) $grant->id),
            'one person satisfied an N-approver rule by posting N times.');
    }

    // ---------------------------------------------------------------------------------------------
    //  ASKING
    // ---------------------------------------------------------------------------------------------

    public function test_an_operator_can_ask_for_access_and_the_grant_authorises_nothing_yet(): void
    {
        [$operator, $merchant, $store] = $this->tenantAndOperator();

        $this->actingAs(User::find($operator->id))->post('/platform/support-access/request', [
            'store_id' => (int) $store->id,
            'kind' => AccessKind::SUPPORT,
            'scope' => SupportAccessScope::ORDERS,
            'reason' => 'The merchant reported a missing order.',
            'duration_minutes' => 30,
        ]);

        $row = DB::table('support_access_grants')->where('store_id', $store->id)->first();

        $this->assertNotNull($row, 'no grant was written.');
        $this->assertSame((int) $merchant->id, (int) $row->merchant_id,
            'the merchant was not derived from the store. A caller-supplied merchant id is not a '
            . 'tenant check.');
        $this->assertSame((int) $operator->id, (int) $row->grantee_id);
        $this->assertNull($row->consented_at,
            'requesting granted. A fresh grant must authorise nothing until the merchant consents.');
        $this->assertFalse(SupportAccessGate::grantIsActive(
            SupportAccessGrant::withoutGlobalScopes()->find($row->id),
            SupportAccessScope::ORDERS
        ), 'a freshly requested support grant is active.');
    }

    public function test_a_request_with_no_reason_is_refused_and_writes_nothing(): void
    {
        [$operator, , $store] = $this->tenantAndOperator();

        $payload = [
            'store_id' => (int) $store->id,
            'kind' => AccessKind::SUPPORT,
            'scope' => SupportAccessScope::ORDERS,
            'reason' => '   ',
            'duration_minutes' => 30,
        ];

        $response = $this->actingAs(User::find($operator->id))
            ->post('/platform/support-access/request', $payload);

        $this->assertNotSame(404, $response->getStatusCode(),
            'the route does not exist, so a count of 0 is satisfied by a 404.');

        /*
         * KEYED ON THE VALIDATOR'S OWN NAMED-FIELD ERROR, and that is a correction this case made
         * to the handler rather than the other way round. The handler first carried its own
         * `=== ''` branch with a translated sentence, on the belief that `required` admits a string
         * of spaces -- it does not: `Validator::validateRequired()` tests
         * `is_string($value) && trim($value) === ''`. So that branch was unreachable, a mutation
         * turning it into a no-op SURVIVED, and it was deleted. The rule is what refuses, and
         * asserting WHICH FIELD it named is what distinguishes this refusal from a crash, a 404 and
         * the writer's own throw -- all three of which also leave the table empty.
         */
        $response->assertSessionHasErrors('reason');

        $this->assertSame(0, DB::table('support_access_grants')->count(),
            'a grant with no stated reason was written. A consent prompt with no reason is not '
            . 'informed consent and an approver with no reason is rubber-stamping.');

        /* THE CONTROL: the same request WITH a reason writes, so the refusal is about the reason
           and not about the fixture, the form or the door. */
        $this->actingAs(User::find($operator->id))->post(
            '/platform/support-access/request',
            array_merge($payload, ['reason' => 'The merchant reported a missing order.'])
        );

        $this->assertSame(1, DB::table('support_access_grants')->count(),
            'control: the same form with a reason wrote nothing either.');
    }

    public function test_a_request_longer_than_the_configured_ceiling_is_refused(): void
    {
        [$operator, , $store] = $this->tenantAndOperator();

        $ceiling = (int) config('support_access.max_duration_minutes');
        $this->assertGreaterThan(0, $ceiling, 'premise: a usable ceiling is configured.');

        $payload = [
            'store_id' => (int) $store->id,
            'kind' => AccessKind::SUPPORT,
            'scope' => SupportAccessScope::ORDERS,
            'reason' => 'As long as possible, please.',
            'duration_minutes' => $ceiling + 1,
        ];

        $response = $this->actingAs(User::find($operator->id))
            ->post('/platform/support-access/request', $payload);

        $this->assertNotSame(404, $response->getStatusCode(),
            'the route does not exist, so a count of 0 is satisfied by a 404.');

        $this->assertSame(0, DB::table('support_access_grants')->count(),
            'a grant longer than the configured ceiling was written.');

        /* THE CONTROL: exactly AT the ceiling writes. A door that refused every duration would
           satisfy the assertion above and be a different defect. */
        $this->actingAs(User::find($operator->id))->post(
            '/platform/support-access/request',
            array_merge($payload, ['duration_minutes' => $ceiling])
        );

        $this->assertSame(1, DB::table('support_access_grants')->count(),
            'control: a duration exactly at the ceiling was refused too, so the bound is off by '
            . 'one or the door refuses everything.');
    }

    public function test_a_request_naming_no_store_is_refused_rather_than_answering_500(): void
    {
        [$operator] = $this->tenantAndOperator();

        $response = $this->actingAs(User::find($operator->id))->post('/platform/support-access/request', [
            'store_id' => 999999,
            'kind' => AccessKind::SUPPORT,
            'scope' => SupportAccessScope::ORDERS,
            'reason' => 'Typed the wrong id.',
            'duration_minutes' => 30,
        ]);

        $this->assertNotSame(500, $response->getStatusCode(),
            'a store id naming no row answered 500. The writer throws InvalidArgumentException and '
            . 'the handler must turn that into a refusal the operator can read.');
        $this->assertNotSame(404, $response->getStatusCode(),
            'the route does not exist, so this case is satisfied twice over by a 404.');
        $this->assertSame(0, DB::table('support_access_grants')->count());
    }

    // ---------------------------------------------------------------------------------------------
    //  ENDING
    // ---------------------------------------------------------------------------------------------

    public function test_an_operator_can_end_a_grant_and_the_trail_records_who(): void
    {
        [$grantee, , $store] = $this->tenantAndOperator();
        $grant = $this->emergencyGrant($grantee, (int) $store->id);

        $other = $this->makePlatformAdmin();
        (new User)->flushCache();

        $this->actingAs(User::find($other->id))
            ->post('/platform/support-access/' . $grant->id . '/end');

        $row = DB::table('support_access_grants')->where('id', $grant->id)->first();

        $this->assertNotNull($row->revoked_at, 'the grant was not ended.');
        $this->assertSame((int) $other->id, (int) $row->revoked_by);

        $this->assertSame(1, DB::table('audit_logs')
            ->where('action', SupportAccessAudit::REVOKED)
            ->count(), 'the revocation was not audited.');
    }

    // ---------------------------------------------------------------------------------------------
    //  GAP-307: THE HANDLER'S OWN REFUSAL, WITH THE ROUTE GATE OUT OF THE WAY
    // ---------------------------------------------------------------------------------------------

    /**
     * EVERY ACTION REFUSES A NON-OPERATOR ON ITS OWN.
     *
     * CLAUDE.md: a handler-level check behind an `abort()`ING middleware is invisible to an HTTP
     * test — `PlanController::planDisable` ADMITTED a `Customer` typed `super admin` behind a gate
     * whose HTTP tests were green. These routes carry `PlatformOperatorOnly`, so the HTTP cases
     * above cannot see the handler's own clause at all. This one calls the handler directly.
     *
     * A `Customer` TYPED `super admin` IS ONE OF THE PRINCIPALS, because that is the exact shape
     * that defeated `planDisable`: a plain `type` string comparison never asks what CLASS the
     * principal is, and `customers` has a `type` column with `'type'` in `Customer::$fillable`.
     *
     * AND WHAT THAT LEG ACTUALLY MEASURES HERE IS NARROWER THAN IT LOOKS, WHICH A MUTATION
     * ESTABLISHED RATHER THAN A READING. Deleting the handler's `instanceof User` clause and
     * keeping `isOperator()` left this case GREEN. The reason is the handler's own guard choice:
     * it reads `Auth::guard('web')->user()`, and the `web` guard's provider is the `users` table,
     * so a `Customer` signed into the `customers` guard makes that call answer **null** —
     * `isOperator(null)` is `false` and the refusal happens without the class clause ever
     * mattering. So on THESE routes the clause is dead defensive code, and saying so is the honest
     * reading; `SupportTicketController::actingTenantStoreIds()` records the same measurement about
     * its own equivalent branch. The clause is kept because it costs nothing and because the guard
     * choice could change; it is REACHED AND TESTED in
     * `test_grants_answers_nothing_for_a_principal_who_may_not_use_the_desk`, where
     * `SupportAccessOperatorDesk::permits()` is handed the `Customer` object directly.
     *
     * WHAT THIS LEG DOES PROVE is the claim CLAUDE.md makes next door: a `customers` session is
     * not a panel session, so the desk's principal is never taken from it. The premise assertion
     * below says that in so many words rather than leaving it implied.
     */
    public function test_every_action_refuses_a_non_operator_with_the_route_gate_removed(): void
    {
        [$grantee, $merchant, $store] = $this->tenantAndOperator();
        $grant = $this->emergencyGrant($grantee, (int) $store->id);

        $customer = \App\Models\Customer::create([
            'name' => 'Looks Like An Operator',
            'email' => 'customer-operator@example.test',
            'password' => bcrypt('x'),
            'store_id' => (int) $store->id,
            'type' => 'super admin',
        ]);

        $controller = app(\App\Http\Controllers\PlatformSupportAccessController::class);

        $actions = [
            'index' => fn () => $controller->index(request()),
            'store' => fn () => $controller->store(request()),
            'approve' => fn () => $controller->approve(request(), (string) $grant->id),
            'decline' => fn () => $controller->decline(request(), (string) $grant->id),
            'end' => fn () => $controller->end(request(), (string) $grant->id),
        ];

        foreach (['merchant' => $merchant, 'customer typed super admin' => $customer] as $label => $principal) {
            foreach ($actions as $name => $call) {
                if ($principal instanceof \App\Models\Customer) {
                    /* THE WEB GUARD IS CLEARED FIRST. The merchant leg ran `actingAs()`, which
                       leaves a `User` resolved on the `web` guard for the rest of the test -- so
                       without this the customer leg measured the MERCHANT and the premise below
                       failed, which is how the leak was found. */
                    $this->app['auth']->guard('web')->forgetUser();
                    $this->app['auth']->guard('customers')->setUser($principal);
                    /* THE DEFAULT GUARD GOES BACK TO `web`, which is what a real request has.
                       `actingAs($c, 'customers')` also calls `shouldUse('customers')` and that
                       hides the thing under test -- CLAUDE.md's `asAShopper()` note. */
                    $this->app['auth']->shouldUse('web');

                    $this->assertNull($this->app['auth']->guard('web')->user(),
                        'premise: a `customers` session must not become the desk\'s principal. If '
                        . 'the web guard answers for this Customer, the refusal below is about '
                        . 'something else entirely.');
                } else {
                    $this->actingAs(User::find($principal->id));
                }

                $refused = false;
                $status = null;

                try {
                    $call();
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $refusal) {
                    $refused = true;
                    $status = $refusal->getStatusCode();
                }

                $this->assertTrue($refused,
                    $name . ' did not refuse a ' . $label . ' when called directly, so its own '
                    . 'check does not exist and PlatformOperatorOnly is the only thing there.');
                $this->assertSame(403, $status,
                    $name . ' refused a ' . $label . ' with ' . $status . ' rather than 403. A 401 '
                    . 'forces a logout in the shipped Flutter app.');
            }
        }

        $this->assertSame([], $this->approvalRows((int) $grant->id),
            'a direct call by a non-operator wrote an approval.');
        $this->assertNull(
            DB::table('support_access_grants')->where('id', $grant->id)->first()->revoked_at,
            'a direct call by a non-operator ended a grant.'
        );
    }

    // ---------------------------------------------------------------------------------------------
    //  ENFORCEMENT IS NOT SWITCHED ON BY THIS SLICE
    // ---------------------------------------------------------------------------------------------

    /**
     * NOT ONE FILE THIS SLICE ADDS READS `support_access.enforce`.
     *
     * `J30` authorises the surfaces and the measurement, not enforcement. Comments are stripped
     * first, because CLAUDE.md records eight occasions on which a census was satisfied — or broken
     * — by prose ABOUT the thing it measures, and this docblock names the key twice.
     */
    public function test_no_new_file_reads_the_enforcement_switch(): void
    {
        $files = [
            'app/Support/SupportAccess/SupportAccessOperatorDesk.php',
            'app/Http/Controllers/PlatformSupportAccessController.php',
        ];

        foreach ($files as $file) {
            $this->assertFileExists(base_path($file));

            /* `sourceWithoutComments()` TAKES A RELATIVE PATH AND READS THE FILE ITSELF -- passing
               it the CONTENTS makes it try to read a path that begins `<?php`, and the failure
               reads as though the census found the key. That is how this case first failed. */
            $source = $this->sourceWithoutComments($file);

            $this->assertStringNotContainsString('enforce', $source,
                $file . ' reads the enforcement switch. J30 is "measure first, then enforce" and '
                . 'this slice is the measurement half.');
        }

        $blade = (string) file_get_contents(base_path('resources/views/support_access/operator.blade.php'));
        $blade = preg_replace('/\{\{--.*?--\}\}/s', '', $blade);

        $this->assertStringNotContainsString('enforce', (string) $blade,
            'the operator desk view reads the enforcement switch.');
    }

    /**
     * THE VIEW'S PREDICATE AND THE DOOR'S ARE THE SAME METHOD.
     *
     * A control drawn for a decision the writer refuses is a button that errors; a control withheld
     * for one it would accept refuses an operator something they may do. Neither failure is visible
     * in the source of either half, so the predicate is asserted directly in both directions.
     */
    public function test_the_approval_predicate_answers_for_each_principal_and_kind(): void
    {
        [$grantee, , $store] = $this->tenantAndOperator();
        $emergency = $this->emergencyGrant($grantee, (int) $store->id);
        $support = $this->supportGrant($grantee, (int) $store->id);

        $approver = $this->makePlatformAdmin();
        $merchant = $this->makeMerchant();
        (new User)->flushCache();

        $this->assertTrue(
            SupportAccessOperatorDesk::isApprovableBy($emergency, User::find($approver->id)),
            'another eligible operator may not approve an emergency request.'
        );
        $this->assertFalse(
            SupportAccessOperatorDesk::isApprovableBy($emergency, User::find($grantee->id)),
            'the grantee may approve their own.'
        );
        $this->assertFalse(
            SupportAccessOperatorDesk::isApprovableBy($support, User::find($approver->id)),
            'an ordinary support grant is approvable, which collapses SUPPORT-005\'s two paths.'
        );
        $this->assertFalse(
            SupportAccessOperatorDesk::isApprovableBy($emergency, User::find($merchant->id)),
            'a merchant may approve emergency access to a store.'
        );

        SupportAccessGrants::decide($emergency, User::find($approver->id), SupportAccessApproval::APPROVED);

        $this->assertFalse(
            SupportAccessOperatorDesk::isApprovableBy($emergency->fresh(), User::find($approver->id)),
            'an operator who has already decided is offered the control again.'
        );

        SupportAccessGrants::revoke($emergency->fresh(), User::find($approver->id));

        $this->assertFalse(
            SupportAccessOperatorDesk::isApprovableBy($emergency->fresh(), User::find($approver->id)),
            'a revoked grant is still approvable.'
        );
    }

    /**
     * THE DESK IS PLATFORM-WIDE AND THAT IS DELIBERATE, SO IT IS ASSERTED RATHER THAN ASSUMED.
     *
     * The merchant's screen is confined to their own stores by `SupportAccessConsent`. This one is
     * not confined at all, because the principal is the platform operator, who has no tenant: an
     * approver who could only see grants against one store could not answer most requests. The
     * assertion exists so that reading this file tells you which of the two shapes it is.
     */
    public function test_the_desk_shows_grants_against_every_store(): void
    {
        $granteeA = $this->makePlatformAdmin();
        $merchantA = $this->makeMerchant();
        $storeA = $this->makeStore($merchantA);

        $merchantB = $this->makeMerchant();
        $storeB = $this->makeStore($merchantB);
        (new User)->flushCache();

        $a = $this->emergencyGrant($granteeA, (int) $storeA->id);
        $b = $this->emergencyGrant($granteeA, (int) $storeB->id);

        $approver = $this->makePlatformAdmin();
        (new User)->flushCache();

        $ids = SupportAccessOperatorDesk::grants(User::find($approver->id))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->assertContains((int) $a->id, $ids);
        $this->assertContains((int) $b->id, $ids);
    }

    /**
     * AND `grants()` FAILS CLOSED FOR A PRINCIPAL WHO MAY NOT USE THE DESK.
     *
     * The method reads EVERY grant on the platform with no store predicate, deliberately — so the
     * `permits()` guard at its head is the only thing between a caller who forgot the gate and
     * every tenant's grants at once. That is the one line in this feature whose failure direction
     * is "everything" rather than "nothing", and a mutation turning it off SURVIVED every other
     * case in this file (measured), because nothing else in the file calls `grants()` as anybody
     * but an operator.
     */
    public function test_grants_answers_nothing_for_a_principal_who_may_not_use_the_desk(): void
    {
        $grantee = $this->makePlatformAdmin();
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);
        (new User)->flushCache();

        $grant = $this->emergencyGrant($grantee, (int) $store->id);

        /* THE PREMISE FIRST: an operator DOES see it, so an empty answer below is about the
           principal and not about an empty table or a broken query. */
        $this->assertCount(1, SupportAccessOperatorDesk::grants(User::find($grantee->id)));

        foreach ([
            'the store\'s own merchant' => User::find($merchant->id),
            'a staff member of that tenant' => $this->makeStaff(User::find($merchant->id)),
            'nobody at all' => null,
        ] as $label => $principal) {
            $this->assertCount(0, SupportAccessOperatorDesk::grants($principal),
                'grants() answered for ' . $label . '. It carries NO store predicate by design, '
                . 'so permits() is the only thing standing between a caller who forgot the gate '
                . 'and every tenant\'s grants.');
        }

        /* AND A `Customer` TYPED `super admin`, the shape that took PlanController::planDisable to
           HTTP 200: `UserPolicy::isOperator()` reads `$actor->type` untyped, and `customers` has a
           `type` column with `'type'` in `Customer::$fillable`. Here the `instanceof User` clause
           in `permits()` is what refuses it -- and this is the ONE place that clause is reachable,
           because the controller reads `Auth::guard('web')` whose provider can only answer a
           `User`. See the direct-call case's own note. */
        $customer = \App\Models\Customer::create([
            'name' => 'Looks Like An Operator',
            'email' => 'desk-customer@example.test',
            'password' => bcrypt('x'),
            'store_id' => (int) $store->id,
            'type' => 'super admin',
        ]);

        $this->assertCount(0, SupportAccessOperatorDesk::grants($customer),
            'a Customer row typed `super admin` read every grant on the platform. permits() must '
            . 'ask what CLASS the principal is before its `type` means anything.');
        $this->assertFalse(SupportAccessOperatorDesk::isApprovableBy($grant, $customer));
        $this->assertFalse(SupportAccessOperatorDesk::isEndableBy($grant, $customer));
        $this->assertSame([], SupportAccessOperatorDesk::storeChoices($customer));
    }
}
