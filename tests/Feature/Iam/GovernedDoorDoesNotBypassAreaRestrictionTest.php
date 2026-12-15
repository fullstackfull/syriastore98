<?php

namespace Tests\Feature\Iam;

use App\Models\OperatorActionApproval;
use App\Models\Plan;
use App\Support\Iam\OperatorAreaAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `IAM-001` × `IAM-003` — THE GOVERNED DOOR MUST NOT ADMIT AN OPERATOR THE AREA GATE REFUSES.
 * =================================================================================================
 *
 * THE HAZARD, AND IT WAS HANDED TO ME RATHER THAN FOUND BY ME. The integrator wired a third
 * governed action and reported the general shape: `RequiresTwoPersonApproval` is appended to the
 * **`web` GROUP**, and group middleware runs BEFORE route middleware, so when the door holds a
 * request the route's own middleware — and the handler — NEVER RUN. In their case that silently
 * dropped an attestation the handler's `validate()` was the only asker of. They asked whether any
 * `IAM-001` refusal lives behind a door that now short-circuits it.
 *
 * IT DOES, AND IT IS THE WORST PAIR IN THE VOCABULARY. `App\Http\Middleware\PlatformOperatorOnly`
 * is where `IAM-001`'s area check lives, and on `plan-disable` and `plan/{plan}` (destroy) it is
 * **route** middleware:
 *
 *     Route::post('plan-disable', …)->middleware(\App\Http\Middleware\PlatformOperatorOnly::class);
 *
 * Both of those handlers are also the only two entries in `RequiresTwoPersonApproval`'s `GOVERNED`
 * map, and `OperatorAreas::SEGMENT_AREAS` puts both in the `plans` area — the area that exists at
 * all because the census refused to call the most consequential routes a residual. So with
 * enforcement on, an operator scoped AWAY from `plans` would have had their plan-withdrawal ask
 * recorded as a pending approval instead of refused, and a second operator approving it would make
 * `DisablePlanExecutor` perform the write. The restriction would have been decoration on exactly
 * the route it was added for.
 *
 * WHY THIS WAS NOT ALREADY A LIVE DEFECT, STATED PLAINLY SO NOBODY RELAXES ABOUT IT:
 * `operator_approvals.enforced` defaults to **false** (`env('OPERATOR_APPROVALS_ENFORCED', false)`),
 * so today the door holds nothing and every request reaches the route middleware. The bypass
 * becomes real the moment the owner switches enforcement on — i.e. it is latent, and it would have
 * arrived as a security regression caused by turning a SECURITY control on. That is the whole
 * argument for fixing it while it costs one predicate.
 *
 * AND THE EXECUTOR'S OWN DOCBLOCK ASSERTED THE PREMISE THAT WAS FAILING. `DisablePlanExecutor`
 * says authorisation *"was settled twice before anything reached here — `PlatformOperatorOnly` on
 * the route and `TwoPersonApproval::approve()`'s own operator test"*. The second limb holds. The
 * first did not, for precisely the requests the executor exists to serve, because the door that
 * routes work to the executor is the thing that skips it. Corrected there in the same change.
 *
 * THE OTHER HALF IS ALREADY SAFE AND IS ASSERTED HERE SO IT STAYS THAT WAY: the approver's own
 * route is `platform/approvals/{approval}/approve`, which is NOT a governed handler, so route
 * middleware runs normally and `approvals` is a declared area. A restricted approver is refused by
 * the ordinary path.
 */
class GovernedDoorDoesNotBypassAreaRestrictionTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The door is only a door when the control is on; every case here switches it on explicitly. */
    private function enforce(): void
    {
        config(['operator_approvals.enforced' => true]);
    }

    /**
     * The column set is copied from `OperatorPlanDeletionApprovalTest`'s fixture rather than
     * invented: `plans.themes` is NOT NULL and several of the obvious names are not fillable, so a
     * guessed row fails on an integrity constraint and the case reads as a defect in the door.
     */
    private function aPlan(): Plan
    {
        $plan = Plan::create([
            'name' => 'IAM001-door-' . uniqid(),
            'price' => 149,
            'duration' => 'Month',
            'max_users' => 10,
            'max_stores' => 2,
            'themes' => '',
            'storage_limit' => '0',
            'description' => 'governed door area-restriction fixture',
        ]);

        // 1 MEANS ENABLED on this column (`DisablePlanExecutor` carries the measurement), so the
        // fixture starts on sale and `is_disable => 0` below is the dangerous direction.
        $plan->is_disable = 1;
        $plan->save();

        return $plan;
    }

    /**
     * THE DEFECT, DRIVEN. Enforcement on, a valid payload the door accepts, an operator with no
     * `plans` area: the answer must be the area refusal and NOTHING may be recorded.
     *
     * The `OperatorActionApproval` count is the load-bearing assertion rather than the status.
     * A recorded ask is the harm: it is half of a two-person authorisation that the restricted
     * account was never entitled to begin, and it survives the request.
     */
    public function test_a_restricted_operator_cannot_record_a_governed_plan_withdrawal(): void
    {
        $this->enforce();

        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();
        $plan = $this->aPlan();

        OperatorAreaAccess::restrict($actor, $staff, ['verification']);

        $response = $this->actingAs($staff->fresh())
            ->post('/plan-disable', ['id' => $plan->id, 'is_disable' => 0]);

        /*
         * THE RECORDED ROW IS ASSERTED FIRST, AND THE ORDER IS THE POINT. CLAUDE.md: key a refusal
         * on the REASON, not the status. The door's hold is a **302** and so is half of what else
         * can answer a `web` POST, so a status assertion alone cannot tell "held" from "refused
         * somewhere else". The approval count can: a row here is half a two-person authorisation
         * that this account was never entitled to begin, and it outlives the request. On the first
         * red run this read 1.
         */
        $this->assertSame(
            0,
            OperatorActionApproval::query()->count(),
            'a restricted operator got an approval recorded, which is half an authorisation they never had'
        );

        $this->assertSame(403, $response->getStatusCode(), 'the governed door admitted a restricted operator');

        $this->assertSame(1, (int) $plan->fresh()->is_disable, 'the plan was withdrawn');
    }

    /**
     * THE CONTROL IN THE OTHER DIRECTION, WHICH IS WHAT KEEPS THE FIX FROM BEING A LOCKOUT.
     *
     * Same request, same enforcement, an operator who HAS the area: the door must still do its job
     * and record the ask. CLAUDE.md names a lockout as a failure that has already happened here
     * once, and a refusal that refuses everybody would pass the case above.
     */
    public function test_a_permitted_operator_still_gets_the_governed_ask_recorded(): void
    {
        $this->enforce();

        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();
        $plan = $this->aPlan();

        OperatorAreaAccess::restrict($actor, $staff, ['verification', 'plans']);

        $this->actingAs($staff->fresh())
            ->post('/plan-disable', ['id' => $plan->id, 'is_disable' => 0]);

        $this->assertSame(
            1,
            OperatorActionApproval::query()->count(),
            'the area was granted and the governed ask was not recorded -- this is the lockout direction'
        );

        $this->assertSame(1, (int) $plan->fresh()->is_disable, 'the effect happened without a second operator');
    }

    /**
     * AND AN UNRESTRICTED OPERATOR IS UNAFFECTED, which is `IAM-001`'s fail-open default: no stored
     * row means no restriction, so installing the area control changed nobody's access.
     */
    public function test_an_unrestricted_operator_is_unaffected_by_the_new_predicate(): void
    {
        $this->enforce();

        $operator = $this->makePlatformAdmin();
        $plan = $this->aPlan();

        $this->actingAs($operator)->post('/plan-disable', ['id' => $plan->id, 'is_disable' => 0]);

        $this->assertSame(1, OperatorActionApproval::query()->count(), 'the default is no longer open');
    }

    /**
     * THE JSON ENVELOPE, because the merchant plan screen posts this route with AJAX and the
     * shipped Flutter app forces a logout on any 401 — CLAUDE.md's rule about new auth statuses on
     * a path a client calls. 403 with the `status`/`message` envelope is what `PlatformOperatorOnly`
     * answers for the same refusal, and answering the same thing from two places is the point here.
     */
    public function test_the_json_refusal_matches_the_area_gates_own_envelope(): void
    {
        $this->enforce();

        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();
        $plan = $this->aPlan();

        OperatorAreaAccess::restrict($actor, $staff, ['verification']);

        $this->actingAs($staff->fresh())
            ->postJson('/plan-disable', ['id' => $plan->id, 'is_disable' => 0])
            ->assertStatus(403)
            ->assertJson(['status' => 0, 'message' => 'You do not have access to this part of the platform.']);

        $this->assertSame(0, OperatorActionApproval::query()->count());
    }

    /**
     * THE SECOND GOVERNED ACTION, AND IT IS THE ONE I NEARLY LEFT OPEN.
     *
     * `plan.delete` is the more destructive of the two, and its uri is `plan/{plan}` — first
     * segment `plan`, which is NOT in `OperatorAreas::SEGMENT_AREAS`, so `forPath()` answers null
     * for it and a path-derived area check would have permitted this request while closing the
     * disable door. I wrote the path version first; this case is why the door reads
     * `OperatorAreas::forAction()` instead.
     *
     * The route carries no `PlatformOperatorOnly` at all (its operator test is in the handler), and
     * the handler does not run when the door holds — so for this action the door's own area check
     * is the ONLY place the restriction can be asked.
     */
    public function test_a_restricted_operator_cannot_record_a_governed_plan_deletion(): void
    {
        $this->enforce();

        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();
        $plan = $this->aPlan();

        OperatorAreaAccess::restrict($actor, $staff, ['verification']);

        $this->actingAs($staff->fresh())->delete('/plan/' . $plan->id);

        $this->assertSame(
            0,
            OperatorActionApproval::query()->count(),
            'a restricted operator got a plan DELETION recorded for a second operator to approve'
        );

        $this->assertNotNull(Plan::find($plan->id), 'the plan was deleted');
    }

    /** The lockout direction for the deletion door too: the granted area still records the ask. */
    public function test_a_permitted_operator_still_gets_a_governed_deletion_recorded(): void
    {
        $this->enforce();

        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();
        $plan = $this->aPlan();

        OperatorAreaAccess::restrict($actor, $staff, ['plans']);

        $this->actingAs($staff->fresh())->delete('/plan/' . $plan->id);

        $this->assertSame(
            1,
            OperatorActionApproval::query()->count(),
            'the area was granted and the governed deletion was not recorded -- the lockout direction'
        );

        $this->assertNotNull(Plan::find($plan->id), 'the effect happened without a second operator');
    }

    /**
     * THE PATH DERIVATION REALLY IS BLIND HERE, asserted so the paragraph above cannot become
     * folklore: if `forPath('plan/5')` ever starts answering `plans`, the two cases above stop
     * being the only thing protecting the deletion door and somebody should know.
     */
    public function test_premise_the_deletion_uri_has_no_area_by_path(): void
    {
        $this->assertNull(
            \App\Support\Iam\OperatorAreas::forPath('plan/5'),
            'the path vocabulary now covers the deletion uri, which changes why the door reads the action'
        );

        $this->assertSame('plans', \App\Support\Iam\OperatorAreas::forAction('plan.delete'));
    }

    /**
     * THE PREMISE THE WHOLE FILE RESTS ON, ASSERTED SO IT CANNOT GO STALE: `plan-disable` really is
     * a governed handler AND really is in the `plans` area. If either stopped being true the three
     * cases above would pass while measuring nothing.
     */
    public function test_premise_the_driven_route_is_both_governed_and_area_mapped(): void
    {
        $this->enforce();

        $this->assertSame(
            'plans',
            \App\Support\Iam\OperatorAreas::forPath('plan-disable'),
            'the driven route left the plans area, so the cases above no longer test a bypass'
        );

        $this->assertTrue(
            \App\Support\Iam\TwoPersonApproval::governs('plan.disable'),
            'plan.disable is no longer governed with enforcement on, so no door short-circuits anything'
        );

        $route = collect(app('router')->getRoutes()->getRoutes())
            ->first(fn ($r) => $r->uri() === 'plan-disable' && in_array('POST', $r->methods(), true));

        $this->assertNotNull($route, 'plan-disable is not declared');

        $this->assertContains(
            \App\Http\Middleware\PlatformOperatorOnly::class,
            (array) $route->getAction('middleware'),
            'the area check is no longer ROUTE middleware here, so the ordering hazard this file tests has changed shape'
        );
    }

    /**
     * THE HALF THAT WAS ALREADY SAFE. The approver's route is not a governed handler, so route
     * middleware runs and the `approvals` area answers. Asserted so a future decision to govern
     * the approval route itself cannot silently reopen the same hole one layer along.
     */
    public function test_the_approval_route_is_not_itself_governed_so_its_area_check_still_runs(): void
    {
        $this->enforce();

        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();

        OperatorAreaAccess::restrict($actor, $staff, ['plans']);

        $this->actingAs($staff->fresh())->get('/platform/approvals')->assertStatus(403);

        OperatorAreaAccess::restrict($actor, $staff->fresh(), ['plans', 'approvals']);

        $this->actingAs($staff->fresh())->get('/platform/approvals')->assertStatus(200);
    }
}
