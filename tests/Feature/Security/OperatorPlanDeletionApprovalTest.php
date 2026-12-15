<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\PlanController;
use App\Models\Customer;
use App\Models\OperatorActionApproval;
use App\Models\Plan;
use App\Models\User;
use App\Support\Iam\Executors\DeletePlanExecutor;
use App\Support\Iam\TwoPersonApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;

/**
 * `IAM-003` — THE SECOND DOOR TO THE GOVERNED EFFECT.
 *
 * Recovered decision text (`docs/development/master-plan/DECISION-ID-REGISTER.md:239`):
 * *"موافقات ثنائية للإجراءات الخطرة."* — two-person approval for dangerous actions. The decision
 * has family-level content only: one clause, naming no action list, so WHICH actions are dangerous
 * is read from the repository's own evidence and the owner's, never invented.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  WHAT WAS MEASURED, AND WHY `plan.delete` IS NOT A NEW POLICY
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `config/operator_approvals.php` wired `plan.disable` and stated its danger: *"disabling a plan
 * withdraws a product every merchant on the platform buys, so the blast radius is the whole tenant
 * base rather than one store."* MEASURED with `operator_approvals.enforced` on: the operator is
 * held at `POST /plan-disable` — the flag stays `1`, one pending row — and the SAME operator then
 * reaches `DELETE /plan/{plan}` and the response is *"Plan deleted successfully"* with the row
 * **gone** and the approvals table still holding only the one pending ask.
 *
 * So one operator achieved, alone, the withdrawal the governed action exists to require two people
 * for. That is a gap in the coverage of an action the owner's own config already treats as
 * dangerous, not a proposal to govern something new: deletion is the SAME effect as withdrawal and
 * then some, because the merchant plan list is `Plan::where('is_disable', 1)->get()`
 * (`PlanController::index()`) — a deleted plan is absent from it exactly as a disabled one is —
 * and a deleted row cannot be put back by flipping a column.
 *
 * The repository treats the two as the same danger in its own code: `PlanController::destroy()`
 * and `PlanController::planDisable()` carry the SAME subscriber refusal, and both repeat the
 * `instanceof User` + `UserPolicy::isOperator()` test in the handler.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  THE ROUTE PARAMETER, NOT A POSTED BODY KEY
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `destroy(Request $request, $id)` takes its identifier as a **method argument**, so it reads the
 * ROUTE parameter and a body key cannot change it (the skill's §4; `planDisable` is the opposite
 * case and reads `$request->id` from the body). The door must record the same value the handler
 * would have acted on, so `test_the_door_records_the_route_parameter_and_not_a_posted_body_key`
 * drives both at once: a body `id` naming a different plan must not move the recorded ask.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  NOTHING CHANGES ON THE SHIPPED DEFAULT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `operator_approvals.enforced` is `false` on a stock install and that is an owner decision with a
 * measured reason (one seeded operator account; two-person approval with one account is a lockout).
 * `test_premise_the_shipped_default_still_deletes_immediately` is the control: it is also what
 * keeps `DestructiveRoutesTenantGuardTest::test_the_platform_operator_can_still_delete_a_subscription_plan`
 * honest, because that case pins the immediate deletion this slice must not take away.
 *
 * Reads of `plans` go through `DB::table()`: `Plan` is `Cachable` and CLAUDE.md records three
 * measured false readings from an Eloquent read serving a pre-write row.
 */
class OperatorPlanDeletionApprovalTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    // ────────────────────────────────────────────────────────────────────────────────────────
    //  PREMISES
    // ────────────────────────────────────────────────────────────────────────────────────────

    /**
     * THE GOVERNED HANDLER AND ITS PARAMETER NAME.
     *
     * The door keys on `$route->getActionName()` and reads the parameter by NAME. Both halves are
     * pinned here, and the parameter half matters more than it looks: the door fails CLOSED on a
     * shape it cannot record, so a renamed parameter would not silently ungovern the action — it
     * would refuse EVERY plan deletion while enforcement is on, which is the lockout CLAUDE.md
     * names as a failure mode that has already happened once in this repository.
     */
    #[Test]
    public function test_premise_the_governed_delete_handler_and_its_parameter_are_what_the_door_keys_on(): void
    {
        $route = collect(\Illuminate\Support\Facades\Route::getRoutes())
            ->first(fn ($r) => $r->getName() === 'plan.destroy');

        $this->assertNotNull($route, 'the plan.destroy route has gone.');

        $this->assertSame(
            'App\Http\Controllers\PlanController@destroy',
            ltrim((string) $route->getActionName(), '\\'),
            'plan.destroy no longer resolves to the handler RequiresTwoPersonApproval::GOVERNED '
            . 'names, so the gate governs nothing and the cases below would pass vacuously.'
        );

        $this->assertContains(
            'plan',
            $route->parameterNames(),
            'the plan.destroy route no longer carries a {plan} parameter. The door reads that '
            . 'parameter by name and fails closed without it, so this would refuse every plan '
            . 'deletion while enforcement is on rather than ungovern it.'
        );
    }

    /** The new action has a real executor, and an unknown action still resolves none. */
    #[Test]
    public function test_premise_the_wired_delete_action_has_a_usable_executor(): void
    {
        $this->assertSame(DeletePlanExecutor::class, TwoPersonApproval::executorFor('plan.delete'));
        $this->assertNull(TwoPersonApproval::executorFor('plan.delete.typo'));
    }

    /**
     * EVERY WIRED ACTION HAS EXACTLY ONE DOOR, AND EVERY DOOR IS A WIRED ACTION.
     *
     * Without this, the two halves drift silently and both directions are invisible: an action in
     * `config/operator_approvals.php` with no `GOVERNED` entry is governance the config CLAIMS and
     * nothing asks for, and a `GOVERNED` entry naming an action the config does not carry makes
     * `governs()` false, so that door passes every request through. Neither produces an error.
     */
    #[Test]
    public function test_premise_every_wired_action_has_exactly_one_door_and_every_door_is_wired(): void
    {
        $wired = array_keys(TwoPersonApproval::actions());
        $governed = (new \ReflectionClass(\App\Http\Middleware\RequiresTwoPersonApproval::class))
            ->getConstant('GOVERNED');

        sort($wired);
        $doors = array_values($governed);
        sort($doors);

        $this->assertSame(
            $wired,
            $doors,
            'config/operator_approvals.php\'s wired actions and RequiresTwoPersonApproval::GOVERNED '
            . 'no longer describe the same set. An action with no door is ungoverned while the '
            . 'config says otherwise; a door naming an unwired action passes every request through.'
        );

        $this->assertSame(
            count($governed),
            count(array_unique(array_values($governed))),
            'two handlers map to one action key. The payload shapes differ per handler, so a '
            . 'shared key would record one handler\'s arguments for the other\'s effect.'
        );

        $actionNames = collect(\Illuminate\Support\Facades\Route::getRoutes())
            ->map(fn ($r) => ltrim((string) $r->getActionName(), '\\'))
            ->all();

        foreach (array_keys($governed) as $handler) {
            $this->assertContains(
                $handler,
                $actionNames,
                "RequiresTwoPersonApproval::GOVERNED names {$handler}, which is not in the booted "
                . 'route table. A renamed handler governs nothing, silently.'
            );
        }
    }

    /**
     * THE ONLY PLACE IN THE APPLICATION THAT DELETES A `Plan` IS THE GOVERNED HANDLER.
     *
     * The census that would have found this slice's finding earlier, and the one
     * `config/operator_approvals.php`'s `proposed_actions` could not: that list was built by
     * reading the operator SURFACE — what `PlatformOperatorOnly` gates — and `plan.destroy` is in
     * the ordinary `auth` group with its authorisation in the handler, so a surface census cannot
     * see it. This one reads the EFFECT.
     *
     * WRITTEN AS A DECLARED SET, per CLAUDE.md: a list of dangerous spellings is always short by
     * the one nobody thought of, so every match is a finding unless it is declared here WITH its
     * reason. The two near-misses are declared rather than filtered out, because "this file
     * deletes a different model whose name starts with Plan" is the fact a reader needs.
     *
     * **WHAT IT READS AND WHAT IT DOES NOT.** It matches a `->delete()`/`->forceDelete()` whose
     * receiver is a variable whose NAME contains `plan`, plus any `Plan::`-rooted chain ending in
     * a delete or truncate. Its blind spot is a receiver named something else —
     * `$row = Plan::find($id); $row->delete();` — which no spelling census can see. Keyed on the
     * name because the wider net (every `app/` file that references `Plan` AND deletes anything)
     * measures **23 files**, almost all of them payment controllers deleting a cart: a 23-entry
     * exception list is a list nobody reads, which is a worse control than a narrower one that
     * states its own limit.
     *
     * Its second blind spot is a DYNAMIC class — `$class::whereIn(...)->delete()`, which is how
     * `BulkDeleteTenantGuard`'s type map works. Measured rather than left open: that map carries
     * `plan-coupon`, `plan-coupon-detail`, `plan-order` and `plan-request` and **no** `plan` key,
     * so there is no bulk door to a subscription `Plan` today. A spelling census cannot keep that
     * true, so it is a measurement with a date on it, not a guarantee.
     *
     * Comments are stripped. `StoreController`'s own note about `$plan->delete()` leaving a
     * dangling `plan_id`, and this docblock, would otherwise both be matches.
     */
    #[Test]
    public function test_the_only_plan_deleter_in_the_application_is_the_governed_handler(): void
    {
        $declared = [
            'app/Http/Controllers/PlanController.php' => 'the governed handler itself (destroy)',
            'app/Support/Iam/Executors/DeletePlanExecutor.php' => 'the approved effect, reachable only from TwoPersonApproval::approve()',
            'app/Http/Controllers/PlanCouponController.php' => 'deletes a PlanCoupon, a different model',
            'app/Http/Controllers/PlanRequestController.php' => 'deletes a PlanRequest, a different model',
        ];

        $pattern = '/\$[A-Za-z0-9_]*[Pp]lan[A-Za-z0-9_]*\s*->\s*(?:delete|forceDelete)\('
            . '|\bPlan::\s*(?:destroy|truncate)\('
            . '|\bPlan::[^;]{0,300}?->\s*(?:delete|forceDelete|truncate)\(/s';

        $found = [];

        foreach ($this->phpFilesUnder(base_path('app')) as $file) {
            $relative = ltrim(str_replace(base_path(), '', $file), '/');

            if (preg_match($pattern, $this->sourceWithoutComments($relative)) === 1) {
                $found[] = $relative;
            }
        }

        $expected = array_keys($declared);
        sort($expected);
        sort($found);

        $this->assertSame(
            $expected,
            $found,
            'the set of files in app/ that delete a Plan-named model has changed. A second deleter '
            . 'of a subscription Plan is a second door to the effect plan.delete governs, which is '
            . 'exactly the measured finding this slice closes. Either route it through the approval '
            . 'gate or declare it above with the reason it is not a door.'
        );

        $this->assertMatchesRegularExpression(
            $pattern,
            $this->sourceWithoutComments('app/Support/Iam/Executors/DeletePlanExecutor.php'),
            'the census cannot see the executor it is written around, so it would pass vacuously.'
        );
    }

    // ────────────────────────────────────────────────────────────────────────────────────────
    //  THE CONTROL IS OFF — the product behaves exactly as it did.
    // ────────────────────────────────────────────────────────────────────────────────────────

    /**
     * CONTROL. It proves the fixture and the route are usable at all, so the "it is still there"
     * assertions below cannot be satisfied by a broken fixture, and it pins the immediate deletion
     * that `DestructiveRoutesTenantGuardTest` also asserts.
     */
    #[Test]
    public function test_premise_the_shipped_default_still_deletes_immediately(): void
    {
        $operator = $this->makePlatformAdmin();
        $plan = $this->deletablePlan();

        $this->assertFalse(TwoPersonApproval::governs('plan.delete'), 'premise: the control is off.');

        $response = $this->actingAs($operator)->delete('/plan/' . $plan->id);

        $this->assertFalse($this->planExists($plan->id), 'the control is off, so the plan should be gone.');
        $this->assertSame('Plan deleted successfully', session('success'));
        $this->assertNotSame(404, $response->status());
        $this->assertSame(0, OperatorActionApproval::count(), 'a row was recorded while the control was off.');
    }

    // ────────────────────────────────────────────────────────────────────────────────────────
    //  THE CONTROL IS ON.
    // ────────────────────────────────────────────────────────────────────────────────────────

    /** **THE CENTRAL PROPERTY: the plan is still there after the request.** */
    #[Test]
    public function test_with_the_control_on_the_request_alone_does_not_delete_the_plan(): void
    {
        $this->enforce();
        $operator = $this->makePlatformAdmin();
        $plan = $this->deletablePlan();

        $response = $this->actingAs($operator)->delete('/plan/' . $plan->id);

        $this->assertTrue(
            $this->planExists($plan->id),
            'the plan was deleted by the request alone. The effect of a governed action must be '
            . 'produced by the APPROVAL and nowhere in the requesting path.'
        );

        $row = OperatorActionApproval::sole();
        $this->assertSame('plan.delete', $row->action);
        $this->assertSame(OperatorActionApproval::STATE_PENDING, $row->state);
        $this->assertSame((int) $operator->id, (int) $row->requested_by);
        $this->assertSame(['plan_id' => (int) $plan->id], (array) $row->payload);

        $this->assertNull(session('success'), 'a success flash beside a plan that is still there is a lie to the operator.');
        $this->assertStringContainsString(
            '#' . $row->id,
            (string) session('error'),
            'the refusal does not name the recorded request, so the operator cannot find it.'
        );
        $this->assertNotSame(404, $response->status());
    }

    /**
     * **THE MEASURED FINDING, ASSERTED FROM BOTH DOORS AT ONCE.**
     *
     * Before this slice: held at `plan-disable`, and then deleted outright at `DELETE /plan/{plan}`
     * by the same operator, alone. Both doors are now held, and the plan is BOTH still present and
     * still on sale — the two readings are separated deliberately, because "still on sale" and
     * "still exists" are different facts and only asserting one of them would let the other door
     * reopen.
     */
    #[Test]
    public function test_one_operator_alone_can_no_longer_withdraw_a_plan_through_either_door(): void
    {
        $this->enforce();
        $operator = $this->makePlatformAdmin();
        $plan = $this->deletablePlan();

        $this->actingAs($operator)
            ->postJson('/plan-disable', ['id' => $plan->id, 'is_disable' => 0]);

        $this->assertSame(1, $this->storedFlag($plan->id), 'premise: the disable door held the ask.');

        $this->actingAs($operator)->delete('/plan/' . $plan->id);

        $this->assertTrue($this->planExists($plan->id), 'the plan was deleted through the second door.');
        $this->assertSame(1, $this->storedFlag($plan->id), 'the plan is no longer on sale.');

        $this->assertSame(
            ['plan.delete', 'plan.disable'],
            OperatorActionApproval::query()->orderBy('action')->pluck('action')->all(),
            'both asks should be recorded and pending — one per door.'
        );
        $this->assertSame(2, OperatorActionApproval::where('state', OperatorActionApproval::STATE_PENDING)->count());
    }

    /** A SECOND, DIFFERENT OPERATOR APPROVES, AND THE EFFECT IS PRODUCED BY THAT APPROVAL. */
    #[Test]
    public function test_a_different_operator_approving_deletes_the_plan(): void
    {
        $this->enforce();
        $requester = $this->makePlatformAdmin();
        $approver = $this->makePlatformAdmin();
        $plan = $this->deletablePlan();

        $row = $this->requestDeletion($requester, $plan);

        $this->assertTrue($this->planExists($plan->id), 'premise: the ask alone changed nothing.');
        $this->assertNotSame((int) $requester->id, (int) $approver->id, 'premise: two different people.');

        $result = TwoPersonApproval::approve($row, $approver);

        $this->assertTrue($result->accepted, 'the approval was refused: ' . $result->reason);
        $this->assertTrue($result->effectExists(), 'the approval did not produce the effect.');
        $this->assertFalse($this->planExists($plan->id), 'the approved deletion did not remove the plan.');

        $fresh = $row->fresh();
        $this->assertSame(OperatorActionApproval::STATE_EXECUTED, $fresh->state);
        $this->assertSame((int) $approver->id, (int) $fresh->approved_by);
        $this->assertSame((int) $plan->id, (int) ($fresh->outcome['plan_id'] ?? 0));
    }

    /** THE REQUESTER'S OWN APPROVAL IS NOT AN APPROVAL — keyed on the REASON. */
    #[Test]
    public function test_the_requester_cannot_approve_their_own_plan_deletion(): void
    {
        $this->enforce();
        $requester = $this->makePlatformAdmin();
        $plan = $this->deletablePlan();

        $row = $this->requestDeletion($requester, $plan);

        $result = TwoPersonApproval::approve($row, $requester);

        $this->assertFalse($result->accepted);
        $this->assertSame(
            TwoPersonApproval::REASON_SELF_APPROVAL,
            $result->reason,
            'the refusal came from a different rule than self-approval. A stale row, a missing '
            . 'executor, a non-operator and a crash all produce "nothing happened".'
        );
        $this->assertTrue($this->planExists($plan->id), 'the plan was deleted by its own requester.');
        $this->assertSame(OperatorActionApproval::STATE_PENDING, $row->fresh()->state);
    }

    /**
     * THE EXECUTOR RE-ASKS THE HANDLER'S OWN SAFETY QUESTION AT EXECUTION TIME.
     *
     * A merchant who subscribes between the request and the approval must not have the plan they
     * are paying for deleted out from under them by an approval granted while it was empty.
     */
    #[Test]
    public function test_the_executor_refuses_when_a_merchant_subscribed_between_request_and_approval(): void
    {
        $this->enforce();
        $requester = $this->makePlatformAdmin();
        $approver = $this->makePlatformAdmin();
        $plan = $this->deletablePlan();

        $row = $this->requestDeletion($requester, $plan);

        $subscriber = $this->makeMerchant();
        $subscriber->plan_id = $plan->id;
        $subscriber->save();

        $result = TwoPersonApproval::approve($row, $approver);

        $this->assertTrue($result->accepted, 'the approval itself should pass; the EXECUTOR refuses.');
        $this->assertFalse($result->effectExists());
        $this->assertSame(DeletePlanExecutor::REASON_SUBSCRIBED, $result->outcome->reason);
        $this->assertTrue($this->planExists($plan->id), 'a subscribed merchant\'s plan was deleted.');
        $this->assertSame(OperatorActionApproval::STATE_FAILED, $row->fresh()->state);
        $this->assertSame(
            (int) $subscriber->id,
            (int) ($row->fresh()->outcome['subscriber_id'] ?? 0),
            'the row does not say WHO the refusal was protecting.'
        );
    }

    /**
     * THE TWO PATHS AGREE ON ONE FIXTURE.
     *
     * The handler asks the subscriber question at REQUEST time and the executor asks it again at
     * APPROVAL time. They are the same rule at two moments, not two copies that can drift — so
     * they are driven against one fixture here and asserted to refuse it for the same reason. The
     * handler is called DIRECTLY: CLAUDE.md records that a handler-level check behind an
     * `abort()`ing middleware is invisible to an HTTP test.
     */
    #[Test]
    public function test_the_two_paths_refuse_the_same_fixture_for_the_same_reason(): void
    {
        $operator = $this->makePlatformAdmin();
        $plan = $this->deletablePlan();

        $subscriber = $this->makeMerchant();
        $subscriber->plan_id = $plan->id;
        $subscriber->save();

        $this->actingAs($operator);

        $handlerAnswer = (new PlanController())->destroy(Request::create('/plan/' . $plan->id, 'DELETE'), (string) $plan->id);

        $this->assertSame(302, $handlerAnswer->getStatusCode());
        $this->assertSame(
            'The company has subscribed to this plan, so it cannot be deleted.',
            $handlerAnswer->getSession()->get('error'),
            'the handler refused for a different reason than the subscriber rule, so the '
            . 'comparison below is not between the two paths this case exists to compare.'
        );
        $this->assertTrue($this->planExists($plan->id));

        $row = new OperatorActionApproval([
            'action' => 'plan.delete',
            'payload' => ['plan_id' => (int) $plan->id],
            'fingerprint' => 'direct-executor-probe',
            'state' => OperatorActionApproval::STATE_PENDING,
            'requested_by' => $operator->id,
        ]);
        $row->save();

        $outcome = DeletePlanExecutor::execute(['plan_id' => (int) $plan->id], $row);

        $this->assertFalse($outcome->performed);
        $this->assertSame(DeletePlanExecutor::REASON_SUBSCRIBED, $outcome->reason);
        $this->assertTrue($this->planExists($plan->id));
    }

    /** A STORED PAYLOAD IS STILL DATA, AND IT OUTLIVES THE REQUEST THAT MADE IT. */
    #[Test]
    public function test_the_executor_refuses_a_payload_it_cannot_read(): void
    {
        $operator = $this->makePlatformAdmin();
        $plan = $this->deletablePlan();

        $row = new OperatorActionApproval([
            'action' => 'plan.delete',
            'payload' => ['plan_id' => (string) $plan->id . 'abc'],
            'fingerprint' => 'malformed-probe',
            'state' => OperatorActionApproval::STATE_PENDING,
            'requested_by' => $operator->id,
        ]);
        $row->save();

        $outcome = DeletePlanExecutor::execute((array) $row->payload, $row);

        $this->assertFalse($outcome->performed);
        $this->assertSame(
            DeletePlanExecutor::REASON_MALFORMED,
            $outcome->reason,
            'the executor accepted an identifier MySQL would coerce to a real row. `is_numeric` '
            . 'rejects "5abc" and accepts "5.9"; `FILTER_VALIDATE_INT` is the right question.'
        );
        $this->assertTrue($this->planExists($plan->id));
    }

    /** THE WORLD MAY HAVE CHANGED: the plan can already be gone when the approval lands. */
    #[Test]
    public function test_the_executor_refuses_when_the_plan_is_already_gone(): void
    {
        $this->enforce();
        $requester = $this->makePlatformAdmin();
        $approver = $this->makePlatformAdmin();
        $plan = $this->deletablePlan();

        $row = $this->requestDeletion($requester, $plan);

        DB::table('plans')->where('id', $plan->id)->delete();

        $result = TwoPersonApproval::approve($row, $approver);

        $this->assertTrue($result->accepted);
        $this->assertFalse($result->effectExists());
        $this->assertSame(DeletePlanExecutor::REASON_PLAN_GONE, $result->outcome->reason);
        $this->assertSame(OperatorActionApproval::STATE_FAILED, $row->fresh()->state);
    }

    /**
     * A NON-OPERATOR IS REFUSED, AND THE REFUSAL LOOKS EXACTLY AS IT DID.
     *
     * The door answers before the handler for a merchant too, so the shape of the refusal is this
     * slice's responsibility: `destroy()` answers `redirect()->back()->with('error', 'Permission
     * denied.')` and the door answers the same flash on the same shape of response. Nothing is
     * recorded — an ask from somebody who may not make it is not an ask.
     */
    #[Test]
    public function test_a_merchant_is_refused_with_the_handlers_own_message_and_nothing_is_recorded(): void
    {
        $this->enforce();
        $merchant = $this->makeMerchant();
        $plan = $this->deletablePlan();

        $this->actingAs($merchant)->delete('/plan/' . $plan->id);

        $this->assertTrue($this->planExists($plan->id), 'a merchant deleted a platform plan.');
        $this->assertSame('Permission denied.', session('error'));
        $this->assertNull(session('success'));
        $this->assertSame(
            0,
            OperatorActionApproval::count(),
            'a principal who may not perform the action had their ask recorded, which would let a '
            . 'merchant put a plan deletion in front of an operator to approve.'
        );
    }

    /**
     * THE DOOR RECORDS THE ROUTE PARAMETER, NOT A POSTED BODY KEY.
     *
     * `destroy(Request $request, $id)` reads the route parameter, so a crafted body key cannot
     * change which plan the handler acts on. The door must record the same value — otherwise an
     * approval would perform the effect on a plan no URL named and no screen showed.
     */
    #[Test]
    public function test_the_door_records_the_route_parameter_and_not_a_posted_body_key(): void
    {
        $this->enforce();
        $operator = $this->makePlatformAdmin();
        $named = $this->deletablePlan();
        $other = $this->deletablePlan();

        $this->actingAs($operator)->delete('/plan/' . $named->id, ['id' => $other->id, 'plan' => $other->id]);

        $row = OperatorActionApproval::sole();

        $this->assertSame(
            ['plan_id' => (int) $named->id],
            (array) $row->payload,
            'the door recorded a plan the URL did not name. `Request::__get` and `input()` read '
            . 'the body before route parameters, so the door must read the route parameter for a '
            . 'handler that takes its identifier as a method argument.'
        );

        $this->assertTrue($this->planExists($named->id));
        $this->assertTrue($this->planExists($other->id));
    }

    // ────────────────────────────────────────────────────────────────────────────────────────
    //  `GAP-307` ON THE SIBLING HANDLER — found by reviewing this slice, and closed with it.
    // ────────────────────────────────────────────────────────────────────────────────────────

    /**
     * **A `Customer` ROW TYPED `super admin` DELETED A PLATFORM SUBSCRIPTION PLAN.**
     *
     * MEASURED 2026-11-30 by calling the handler directly, before the fix:
     * `success = "Plan deleted successfully"` and the row was **gone**. `PlanController::destroy()`
     * asked `! $actor || ! UserPolicy::isOperator($actor)` with **no `instanceof User`** — the
     * exact `GAP-307` shape, and `'type'` is in `Customer::$fillable`, so `isOperator()` read the
     * word off a non-`User` and admitted it.
     *
     * IT IS WORSE HERE THAN IT WAS AT `plan.disable`, which is why it is closed in this slice
     * rather than only reported. At `planDisable` the route carries `PlatformOperatorOnly`, whose
     * own `instanceof` clause stood in front of the class-blind check;
     * `Route::resource('plan', …)` is in the ordinary `auth` group, so **nothing** stood in front
     * of this one. And the approval door does not help: it reads `auth('web')` explicitly and
     * passes a request with no `web` principal through to the route's own `auth`, by design.
     *
     * **LATENT, NOT LIVE**, on the two independent missing links `PlatformOperatorOnly`'s docblock
     * establishes and this slice did not re-measure: nothing in production makes `customers` the
     * default guard (`shouldUse(` is zero outside `tests/` and prose), and every `Customer`
     * creator in `app/` hard-codes `'customer'`. The `web` session guard's provider is `users`, so
     * a session-authenticated `web` principal is a `User`. Reaching it needs a hand-made guard
     * state — which is what this case builds.
     *
     * CALLED DIRECTLY, because CLAUDE.md records that a handler-level check behind an `abort()`ing
     * middleware is invisible to an HTTP test, and here the point is that there is no such
     * middleware: the handler's own clause is the whole control.
     */
    #[Test]
    public function test_a_customer_carrying_the_operators_type_cannot_delete_a_plan(): void
    {
        $plan = $this->deletablePlan();

        $customer = Customer::create([
            'name' => 'Imposter',
            'email' => 'iam003-imposter-' . uniqid() . '@example.com',
            'password' => bcrypt('fixture-only-' . uniqid()),
            'store_id' => 1,
            'type' => 'super admin',
        ]);

        $this->app['auth']->setUser($customer);

        $this->assertSame('super admin', auth()->user()->type, 'premise: the row carries the word.');
        $this->assertNotInstanceOf(
            User::class,
            auth()->user(),
            'premise: the principal is not a User, which is the whole point of the case.'
        );

        $answer = (new PlanController())->destroy(
            Request::create('/plan/' . $plan->id, 'DELETE'),
            (string) $plan->id
        );

        $this->assertSame(
            'Permission denied.',
            $answer->getSession()->get('error'),
            'the handler did not refuse a non-User principal carrying the operator\'s type word. '
            . 'Before the fix this answered success "Plan deleted successfully" and the row was gone.'
        );
        $this->assertNull($answer->getSession()->get('success'));
        $this->assertTrue($this->planExists($plan->id), 'a Customer deleted a platform subscription plan.');
    }




    /**
     * **A `plan.delete` ROW RENDERS, TRANSLATED, IN BOTH DIRECTIONS.**
     *
     * `OperatorPlatformScreensAreBilingualTest` renders this screen with an EMPTY queue, so it
     * proves the chrome and the empty state and nothing about a row. A row is where a new action
     * key can leak: `approvals.blade.php` prints `__(TwoPersonApproval::labelFor($action))`, and
     * `__()` returns its KEY when nothing is declared — so a missing catalogue entry renders the
     * English label on the Arabic page and nothing goes red anywhere else.
     *
     * BOTH DIRECTIONS, AND THE ENGLISH MARKER IS ASSERTED ABSENT FROM THE ARABIC PAGE, which is
     * the only assertion that can tell a translated row from an untranslated one — `dir="rtl"`
     * is true of an Arabic page that printed nothing but English.
     *
     * WHAT THIS DOES **NOT** COVER, so it is not read as more than it is: the visual half.
     * Section 7 of `docs/development/phase-6/PHASE-06-IAM-FAMILY.md` records that this screen has
     * not been looked at by a person in Arabic or in dark mode and that `GAP-378` measures it
     * overflowing sideways at phone width. This slice touches no Blade file, so none of that is
     * changed by it and none of it is closed here.
     */
    #[Test]
    public function test_a_pending_plan_deletion_renders_translated_in_both_directions(): void
    {
        $this->enforce();

        $english = 'Delete a subscription plan';
        $arabic = 'حذف باقة اشتراك';

        $this->assertSame(
            $arabic,
            __($english, [], 'ar'),
            'premise: the label this screen prints is declared in resources/lang/ar.json. Without '
            . 'this the case below would assert the absence of a string that is absent for the '
            . 'wrong reason.'
        );

        foreach (['en' => $english, 'ar' => $arabic] as $language => $expected) {
            $requester = $this->makePlatformAdmin(['language' => $language]);
            $plan = $this->deletablePlan();

            $this->requestDeletion($requester, $plan);

            $viewer = $this->makePlatformAdmin(['language' => $language]);

            $body = $this->actingAs($viewer)
                ->get(route('platform.approvals.index'))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('lang="' . $language . '"', $body);
            $this->assertStringContainsString(
                $language === 'ar' ? 'dir="rtl"' : 'dir="ltr"',
                $body,
                'the approvals screen did not render in the direction the viewer\'s language asks for.'
            );

            $this->assertStringContainsString(
                $expected,
                $body,
                "the pending plan.delete row did not print its label in {$language}."
            );

            /*
             * THE KEY IS *NOT* ASSERTED ABSENT FROM THE PAGE, and the first draft of this case
             * did assert that and was WRONG. `approvals.blade.php`'s configuration panel prints
             * a `<code>` per governed action key on purpose, so `plan.delete` appears there on
             * every render. The property that matters is that `labelFor()` did not FALL BACK to
             * the key where the label goes, and the premise below is the honest way to say it:
             * `__()` returns its argument unchanged, so a label equal to the key is exactly what
             * a missing `actions` entry renders.
             */
            $this->assertNotSame(
                'plan.delete',
                TwoPersonApproval::labelFor('plan.delete'),
                'labelFor() answered the raw key, which this screen prints where a label goes.'
            );

            if ($language === 'ar') {
                $this->assertStringNotContainsString(
                    $english,
                    $body,
                    'the Arabic page printed the ENGLISH label for a plan deletion, so the row is '
                    . 'untranslated however right-to-left the chrome around it is.'
                );
            }
        }
    }

    // ────────────────────────────────────────────────────────────────────────────────────────
    //  A FORGED ROW, AND A REPLAYED ONE.
    // ────────────────────────────────────────────────────────────────────────────────────────

    /**
     * **A ROW WRITTEN STRAIGHT INTO THE TABLE CANNOT BE TURNED INTO A DELETION.**
     *
     * The realistic forgery is not a crafted payload — writing one needs database access, and
     * CLAUDE.md records that an attacker holding that has already won — it is a row whose
     * `action` the configuration does not carry. That happens without an attacker: a renamed
     * action key leaves every row recorded under the old name behind it, and `approve()` reaches
     * `executorFor()` on a string nothing maps.
     *
     * THE REFUSAL IS KEYED ON ITS REASON, and the row is asserted STILL PENDING. Both matter for
     * the reason the brief names: a gateless `approve()` that fell through to no executor would
     * also "do nothing", and so would one that crashed. Only the reason distinguishes them — and
     * a row left `approved` with nothing done is the measured defect of section 4.1b, in a second
     * place.
     */
    #[Test]
    public function test_a_forged_row_naming_an_action_the_config_does_not_carry_deletes_nothing(): void
    {
        $this->enforce();

        $requester = $this->makePlatformAdmin();
        $approver = $this->makePlatformAdmin();
        $plan = $this->deletablePlan();

        $forged = OperatorActionApproval::create([
            'action' => 'plan.destroy',
            'payload' => ['plan_id' => (int) $plan->id],
            'fingerprint' => str_repeat('f', 40),
            'state' => OperatorActionApproval::STATE_PENDING,
            'requested_by' => $requester->id,
        ]);

        $this->assertNull(
            TwoPersonApproval::executorFor('plan.destroy'),
            'premise: `plan.destroy` is not a configured action. `plan.delete` is the key, and '
            . 'this case exists because the handler is named `destroy`, so the wrong spelling is '
            . 'the one a reader reaches for.'
        );

        $result = TwoPersonApproval::approve($forged, $approver);

        $this->assertFalse($result->effectExists());
        $this->assertSame(
            TwoPersonApproval::REASON_NO_EXECUTOR,
            $result->reason,
            'the refusal does not name why. "Nothing happened" is also what a crash, a stale row '
            . 'and a missing gate produce, so the reason is the only assertion that distinguishes '
            . 'a control from an accident.'
        );
        $this->assertTrue($this->planExists($plan->id), 'a forged row deleted a platform plan.');

        $row = DB::table('operator_action_approvals')->where('id', $forged->id)->first();

        $this->assertSame(
            OperatorActionApproval::STATE_PENDING,
            $row->state,
            'the row was taken out of `pending` for an action that was never performed, so it can '
            . 'now be neither retried nor rejected — the shape of the defect in section 4.1b of '
            . 'docs/development/phase-6/PHASE-06-IAM-FAMILY.md.'
        );
        $this->assertNull($row->approved_by, 'an approver was recorded for an action nobody performed.');
    }

    /**
     * **AN APPROVAL CANNOT BE REPLAYED ONTO A SECOND PLAN.**
     *
     * `approving_twice_executes_once` drives the disable door, where the effect is idempotent — a
     * column written twice is the same column. Deletion is not: a replay that executed again
     * would destroy whatever row the payload now names, and `plans.id` is an auto-increment that
     * a fresh insert can reach.
     *
     * So this drives the whole sequence: approve, the plan is gone, a NEW plan is created, and
     * the SAME row is approved again over HTTP. The refusal is keyed on `REASON_NOT_PENDING` —
     * the second approval is settled by the conditional `UPDATE ... WHERE state = 'pending'` at
     * the engine, not by a PHP read that a concurrent request could overtake.
     */
    #[Test]
    public function test_an_approved_deletion_cannot_be_replayed_onto_another_plan(): void
    {
        $this->enforce();

        $requester = $this->makePlatformAdmin();
        $approver = $this->makePlatformAdmin();
        $plan = $this->deletablePlan();

        $approval = $this->requestDeletion($requester, $plan);

        $this->assertTrue(TwoPersonApproval::approve($approval, $approver)->effectExists());
        $this->assertFalse($this->planExists($plan->id), 'premise: the approved deletion happened.');

        $second = $this->deletablePlan();

        $replay = TwoPersonApproval::approve($approval->fresh(), $approver);

        $this->assertFalse($replay->effectExists());
        $this->assertSame(
            TwoPersonApproval::REASON_NOT_PENDING,
            $replay->reason,
            'a decided approval was re-approved without the refusal naming the state. Deletion is '
            . 'not idempotent, so a replay that executed would destroy whichever plan the payload '
            . 'now resolves to.'
        );
        $this->assertTrue(
            $this->planExists($second->id),
            'replaying a decided approval deleted a plan created AFTER the approval was granted.'
        );

        /*
         * AND OVER HTTP, because the direct call cannot see the controller's own state read. The
         * screen offers the button from `recentlyDecided()`, so a stale page really can POST a
         * second approve — this is the request that page would send.
         */
        $answer = $this->actingAs($approver)
            ->post(route('platform.approvals.approve', $approval->id));

        $answer->assertRedirect();
        $this->assertNull(
            $answer->getSession()->get('success'),
            'the approvals screen reported a success for an approval that had already been decided.'
        );
        $this->assertTrue(
            $this->planExists($second->id),
            'replaying the approval over HTTP deleted a plan created after the approval.'
        );
    }

    // ────────────────────────────────────────────────────────────────────────────────────────
    //  THE CENSUS, INVERTED: EVERY OPERATOR-REACHABLE HANDLER CARRIES A DISPOSITION.
    // ────────────────────────────────────────────────────────────────────────────────────────

    /**
     * **A NEW OPERATOR-DESTRUCTIVE ROUTE CANNOT LAND OUTSIDE THE CONFIG SILENTLY.**
     *
     * `config/operator_approvals.php`'s `actions` and `proposed_actions` are both lists of
     * DANGEROUS things, and CLAUDE.md records what that shape is always worth here: a list of
     * dangerous spellings is short by the one nobody thought of. It was twice, and neither miss is
     * an argument — both are measured. `plan.delete` was the first (the family document's section
     * 4.1a: the census read the operator SURFACE and `PlanController::destroy()` is in the
     * ordinary `auth` group). `StoreController::changeStore()` is the second and is still outside
     * `proposed_actions` today, although its own docblock calls it *"THE SECOND WAY INTO A
     * MERCHANT'S TENANT"* and `operator.impersonate` cites only `LoginWithAdmin()`. THIS CENSUS
     * FOUND IT.
     *
     * So the config now enumerates the SAFE set, and this asserts set equality in BOTH
     * directions. A handler with no disposition fails; a disposition naming a handler that is no
     * longer operator-reachable fails too, because a classification about a route that has moved
     * is worse than none — it reads as cover.
     *
     * THE INPUT IS THE UNION OF TWO CENSUSES, because either alone has the blind spot that
     * produced a finding, and NEITHER filters on the HTTP verb: `PlanController::refund()` is a
     * **GET** that marks a plan order refunded and downgrades an arbitrary merchant, so a
     * write-verb filter is the same mistake one layer down.
     *
     * COMMENTS ARE STRIPPED WITH THE TOKENIZER, not a regex, so a docblock that merely discusses
     * `isOperator` is not a match — this file's own prose would otherwise enrol half the
     * application.
     */
    #[Test]
    public function test_every_operator_reachable_handler_carries_a_disposition(): void
    {
        $gated = $this->gatedOperatorHandlers();
        $handlerGated = $this->handlerGatedOperatorWriteHandlers();

        /*
         * THE CENSUS IS NOT ALLOWED TO FIND NOTHING. CLAUDE.md's skill records censuses passing
         * because they measured an empty set — a changed middleware spelling, or a reflection
         * failure swallowed per route, would make both of these zero and every assertion below
         * vacuously true. The sizes are MEASURED, so they are a premise and not a target.
         */
        /* 56 -> 61 on 2026-12-01: `SUPPORT-004`/`SUPPORT-005`'s operator support-access queue added
           five handlers on one controller (`index`, `store`, `approve`, `decline`, `revoke`), all
           now classified in `route_dispositions.safe`. THEY ARRIVED UNCLASSIFIED AND THIS CENSUS
           WAS NOT RUN ON THAT CHANGE -- `tests/Feature/Security` was skipped for it -- so the
           omission sat undetected until a later breadth run. Re-measured by running this test, not
           added up. */
        /* 61 -> 62 on 2026-12-02, and the net of ONE is three movements rather than one arrival,
           which is why this is re-measured and never adjusted: `PlatformReleaseNotesController`
           arrived with `@index` and `@apply` (+2, both `route_dispositions.safe`);
           `DocumentationEditorialController@delegate` arrived (+1, `safe`); and that same
           controller's `@index` and `@preview` LEFT the gate for `DocumentationEditorialAccessOnly`
           under the owner's `I10`/`I19` ruling (-2), so their entries came out of the config as
           `$stale` rather than being re-pointed. Arithmetic on the old figure would have landed on
           61 again and read as "no change".

           THIS IS ONE OF THREE RELATED FIGURES AND THEY DO NOT COUNT THE SAME THING. Measured
           2026-12-02 on the booted route table: `PlatformOperatorOnly`'s own docblock partition and
           `PlatformOperatorOnlyPrincipalTest::test_premise_the_measured_blast_radius_matches_the_recorded_partition`
           count **ROUTES** (63, of which 35 are under `platform/`); this counts **DISTINCT
           HANDLERS** (62). The gap is exactly one and is not drift: the only handler serving more
           than one gated route is the `Closure` key, which the two `zid/{storeId}/*` diagnostics
           share -- 63 routes - 1 collapsed duplicate = 62 handlers. `gatedClosureRouteCount()` is
           pinned below for that reason, so the reconciliation cannot rot silently. */
        /* 62 -> 65 on 2026-12-06, re-measured by running this test and not added up: the operator
           gained two screens -- `SuperAdminHostClaimsController@index` and `@release`
           (`P01-LEDGER-SEC-32`) and `SuperAdminSecurityLogController@index` (`P01-F7`). The two
           reads are classified `route_dispositions.safe`; `@release` is WIRED as
           `host_claim.release`, the third action in `actions` and the first one to go straight
           there rather than into `proposed_actions`, because it has none of the six obstacles those
           six entries name -- see `ReleaseHostClaimExecutor`'s docblock for that argument.

           THE OTHER THREE FIGURES IN THIS METHOD DID NOT MOVE, which is why they are measured
           separately and in one pass: `handlerGated` stayed 37 and the closure count stayed 2, so
           arithmetic on this one figure would have been right here and is still not the method. */
        /* 62 -> 67 ON 2026-12-06 (`IAM-001`): the five `platform/staff` handlers of
           `OperatorStaffController`, each on its own route and each classified `safe` in
           `route_dispositions` with the reasoning there. 68 gated routes - 1 collapsed `Closure`
           duplicate = 67 handlers, so the reconciliation below still holds. */
        /* 67 -> 66 ON 2026-12-06 (`J31`), AND THE NET OF MINUS ONE IS FIVE MOVEMENTS, which is why
           this is re-measured and never adjusted. `KycVerificationController@queue`,
           `@decideDocument` and `@decideRecord` LEFT the gate for `KycReviewerOnly` (-3) under the
           owner-delegated `J31` ruling, so their entries came out of the config as `$stale` rather
           than being re-pointed -- the `I10`/`I19` precedent above, followed rather than
           reinvented; and `@delegateReviewer` and `@revokeReviewer` arrived (+2, both
           `route_dispositions.safe`). Arithmetic on the old figure would have landed on 66 by luck
           here, but on 67 for anyone who read the change as "KYC gained a delegation screen".
           67 gated routes - 1 collapsed `Closure` duplicate = 66 handlers, so the reconciliation
           below still holds. */
        /* 65 AND 66 BOTH BECAME 69 AT THE MERGE, re-measured by running this test on the merged
           tree. The two blocks above are two branches' movements from the same base of 62, and
           NEITHER of their totals is this one: the handler sets are a UNION -- the three KYC
           handlers that LEFT stay gone because one side removed them, and the host-claims,
           security-log, staff and reviewer-delegation handlers all arrived. 70 gated routes - 1
           collapsed `Closure` duplicate = 69 handlers, so the reconciliation with
           `PlatformOperatorOnlyPrincipalTest`'s route partition still holds and still differs by
           exactly the two `zid/{storeId}/*` diagnostics that share a key.

           **This is the fourth consecutive movement whose arithmetic would have been wrong, and
           the first where BOTH available arithmetics would have been.** 65 omits five of the
           other side's handlers; 66 omits three of this side's. The instruction in the failure
           message below -- re-measure here and classify every new handler -- is what produced 69. */
        /* 69 -> 73 ON 2026-12-07 (p-h-saas integration), re-measured on the merged tree: `IAM-001`'s
           `OperatorAccessController` added index/restrict/lift (3) and `J35`'s
           `OperatorDecisionQueueController::index` added one (4 new handlers), each classified in
           `config/operator_approvals.php`'s `route_dispositions`. The guard-held SAAS-004 merchant
           doors add NONE: that guard is middleware, not an operator-write handler counted here. */
        /* 73 -> 75 on 2026-12-13 (`SUPPORT-004`'s fourth clause / `GAP-197`): the scoped support
           read console's two handlers, `SupportAccessConsoleController@index` and `@show`, both
           classified in `config/operator_approvals.php`'s `route_dispositions` as reads and both
           mapped to `PLATFORM_SUPPORT_ACCESS` in `OperatorCapabilityMap::OPERATOR_SURFACE`. They
           ARRIVED UNCLASSIFIED in `80ee416ad` and were named by this census and by
           `OperatorCapabilityDelegationTest`, not by their own slice -- the SECOND time that has
           happened on this surface, the first being the subscription screens recorded in the
           config block above, and for the identical reason: `tests/Feature/Security` was in
           neither slice's per-slice set. */
        $this->assertSame(75, count($gated),
            'the count of distinct handlers behind `PlatformOperatorOnly` has changed. That is not '
            . 'a defect by itself, but re-measure it here and classify any new handler in '
            . '`config/operator_approvals.php`\'s `route_dispositions`.');
        /* 36 -> 37 on 2026-12-01 (`GAP-460`): `OrderController@store` gained the P4-F031 guard in
           `9384492ca`, which asks `UserPolicy::isOperator($ssCaller) && empty($ssCaller
           ->current_store)` in order to REFUSE an operator who has chosen no merchant. So the new
           member is a RESTRAINT on the operator and not a capability of one -- classified
           `route_dispositions.safe` with that reasoning written out there. Re-measured by running
           this test, not added up. */
        /* 37 -> 39 on 2026-12-06: `SubscriptionController@cancel` and `@resume`, which arrived with
           the merchant subscription screens and were NOT classified, because that slice did not run
           this census -- the third time this file records that exact omission. Both are
           RESTRAINTS in the `OrderController@store` sense: each tests `isOperator` in order to
           REFUSE the operator and say the subscription belongs to the merchant's own account, so
           neither is an operator capability at all. Classified `route_dispositions.safe` with that
           reasoning written out there. Re-measured by running this test, not added up. */
        /* 39 -> 40 on 2026-12-13 (`SUPPORT-001 (d)` / `D-P6-14`):
           `SupportTicketController@ticket_status_change`, a RESTRAINT of the same shape as the
           two subscription doors above -- it tests `isOperator` in order to REFUSE the operator
           and say the ticket belongs to a store. Classified `SHARED` in
           `OperatorCapabilityMap::SHARED_SURFACE` and in `route_dispositions`, by reading the
           handler rather than its commit subject. It arrived in `a00e84bd2`, so THIS CASE HAD
           BEEN RED ON THE SHARED BRANCH, measured at the lane base before any of this lane's
           commits; re-measured by running this test, not added up. */
        $this->assertSame(40, count($handlerGated),
            'the count of non-gated write routes whose handler tests `isOperator` has changed. '
            . 'This is the census that found `plan.destroy`, the two wallet doors and the real '
            . 'handler behind `module.disable`; re-measure and classify each new one.');

        /*
         * THE ONE BLIND SPOT OF KEYING ON THE HANDLER NAME, CLOSED RATHER THAN STATED. Every
         * closure route reports its action name as the single string `Closure`, so a THIRD
         * closure on the operator surface would collapse into the existing entry and land
         * silently — the exact failure this whole test exists to stop. There are two (the `zid`
         * diagnostics), so the number is pinned.
         */
        $this->assertSame(2, $this->gatedClosureRouteCount(),
            'a closure route was added to or removed from the operator surface. Every closure '
            . 'reports the action name `Closure`, so a new one would inherit the existing '
            . 'disposition and never be classified. Give it a controller method, or pin the new '
            . 'count here only after reading what the closure does.');

        $reachable = array_values(array_unique(array_merge($gated, $handlerGated)));
        sort($reachable);

        $classified = $this->classifiedHandlers();

        $undeclared = array_values(array_diff($reachable, $classified));
        sort($undeclared);

        $this->assertSame([], $undeclared,
            "These handlers are reachable by the platform operator and carry no disposition in "
            . "config/operator_approvals.php's `route_dispositions`:\n  "
            . implode("\n  ", $undeclared)
            . "\n\nClassify each one. `safe` means ONE operator may do it alone and the value "
            . 'says why it is neither the withdrawal of a product every merchant buys nor '
            . 'irreversible — the two criteria `plan.disable` and `plan.delete` were chosen on. '
            . '`proposed` names a key of `proposed_actions`. `owner_decision` is for a real danger '
            . "whose governance is another family's or the owner's question, with the reason "
            . 'naming whose. If it IS this mechanism\'s danger, wire it: an `actions` entry, an '
            . 'executor, and a `RequiresTwoPersonApproval::GOVERNED` door.');

        $stale = array_values(array_diff($classified, $reachable));
        sort($stale);

        $this->assertSame([], $stale,
            "These handlers carry a disposition but are no longer reachable by the operator:\n  "
            . implode("\n  ", $stale)
            . "\n\nA classification about a route that has moved is worse than none, because it "
            . 'reads as cover for a surface nobody has looked at. Delete the entry, or point it at '
            . 'the handler the route now uses.');
    }

    /**
     * THE DISPOSITIONS THEMSELVES ARE WELL FORMED, which the set equality above cannot see.
     *
     * Three ways the map can be internally wrong while matching the route table exactly: a
     * handler classified twice (the two reasons then disagree and a reader believes whichever
     * they find first); a `proposed` entry naming a `proposed_actions` key that has been renamed
     * (the proposal is then about nothing); and a handler that is BOTH governed and dispositioned
     * (two statements of the same fact, which is the drift this map was written to avoid — so
     * `governed` is computed from the door map and must not be repeated here).
     */
    #[Test]
    public function test_premise_the_dispositions_are_well_formed_and_do_not_restate_the_governed_set(): void
    {
        $map = config('operator_approvals.route_dispositions');

        $this->assertSame(
            ['proposed', 'owner_decision', 'safe'],
            array_keys($map),
            'the disposition buckets have changed. Each is asserted by name below and in the '
            . 'census, so a new bucket is invisible to both until it is named here.'
        );

        $all = array_merge(...array_values(array_map('array_keys', $map)));

        $this->assertSame(
            count($all),
            count(array_unique($all)),
            'a handler carries two dispositions: '
            . implode(', ', array_keys(array_filter(array_count_values($all), fn ($n) => $n > 1)))
        );

        foreach ($map as $bucket => $entries) {
            foreach ($entries as $handler => $reason) {
                $this->assertNotSame('', trim((string) $reason),
                    "{$bucket}'s entry for {$handler} carries an empty reason. The reason is the "
                    . 'whole value of enumerating the safe set — "safe" with no argument is the '
                    . 'same claim the dangerous-spellings list made.');
            }
        }

        $proposedActions = config('operator_approvals.proposed_actions');

        foreach ($map['proposed'] as $handler => $actionKey) {
            $this->assertArrayHasKey($actionKey, $proposedActions,
                "`route_dispositions.proposed` says {$handler} awaits the owner as "
                . "`{$actionKey}`, which is not a key of `proposed_actions`. A proposal that has "
                . 'been renamed out from under its route is a proposal about nothing.');
        }

        $governed = (new \ReflectionClass(\App\Http\Middleware\RequiresTwoPersonApproval::class))
            ->getConstant('GOVERNED');

        foreach (array_keys($governed) as $handler) {
            $this->assertNotContains($handler, $all,
                "{$handler} is a GOVERNED door and also carries a disposition. The governed set "
                . 'has one statement — the door map — and the census reads it from there, so a '
                . 'second copy here can only drift.');
        }
    }

    /**
     * **THE RATCHET ACTUALLY FIRES ON A NEW ROUTE**, proved by adding one rather than by reading
     * the assertion.
     *
     * A census that passes today proves only that today's set matches. The property that matters
     * is the one the brief names — *"check whether a new operator-destructive route lands outside
     * the config silently"* — and the only honest way to check it is to land one. A route is
     * registered at runtime with the real `PlatformOperatorOnly`, and the census must then report
     * it undeclared.
     *
     * THE ROUTE IS NEVER CALLED. Nothing is dispatched to it; it exists in the route table for
     * the length of this case, which is all the census reads. `RefreshDatabase` does not restore
     * the router, so the collection is restored by hand in a `finally` — a leaked route would
     * make the census above fail in whichever ORDER PHPUnit happened to run them, which is the
     * shape of a harness defect that reads as a real finding.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────
     *  AND THE FIRST DRAFT OF THAT RESTORE WAS A NO-OP. MEASURED, not reasoned about.
     * ─────────────────────────────────────────────────────────────────────────────────────────
     *
     * `$before = Route::getRoutes()` hands back the LIVE collection object, not a copy, so
     * `Route::post()` mutates the very thing being held as the snapshot and
     * `Route::setRoutes($before)` then restores the mutated state. Driven directly against a
     * booted application: 1490 routes, add one, restore, **1491** — and `probe/leak-a` was still
     * in the table. So the sentence above was false about its own code, and the defect it
     * describes was the defect it had: `PlatformOperatorOnlyPrincipalTest` would have measured a
     * blast radius of 58 against its declared 57, and
     * `HostUtilityCensusPopulationTest` an undeclared operator route — both reading as findings
     * about the application in whichever process PHPUnit put them.
     *
     * `clone` fixes it because `RouteCollection`'s state is plain PHP ARRAYS, which copy by
     * value on a shallow clone: same probe, 1491 → restore → **1491 and no probe route**. The
     * `Route` objects inside are shared, which is correct — nothing here mutates one.
     *
     * AND THE RESTORE IS NOW ASSERTED, in this case, rather than trusted. A restore that stops
     * working must fail HERE, where the reason is one line away, and not in another file's
     * census where it reads as a real change to the operator surface.
     */
    #[Test]
    public function test_the_census_reports_a_newly_added_operator_route_as_undeclared(): void
    {
        /* A CLONE, not the live collection — see the docblock. `getRoutes()` returns the object
           `Route::post()` is about to mutate, so holding it is holding nothing. */
        $before = clone \Illuminate\Support\Facades\Route::getRoutes();

        $this->assertNotContains(
            'App\Http\Controllers\PlanController@edit',
            $this->gatedOperatorHandlers(),
            'premise: the handler this case introduces is not already on the operator surface.'
        );

        try {
            \Illuminate\Support\Facades\Route::post('probe/iam003-undeclared-operator-route', [
                PlanController::class, 'edit',
            ])->middleware(\App\Http\Middleware\PlatformOperatorOnly::class);

            \Illuminate\Support\Facades\Route::getRoutes()->refreshActionLookups();

            $gated = $this->gatedOperatorHandlers();

            $this->assertContains(
                'App\Http\Controllers\PlanController@edit',
                $gated,
                'premise: the census reads the route that was just added. If it does not, every '
                . 'assertion in this file about the census is measuring a stale route table.'
            );

            $undeclared = array_diff(
                array_unique(array_merge($gated, $this->handlerGatedOperatorWriteHandlers())),
                $this->classifiedHandlers()
            );

            $this->assertSame(
                ['App\Http\Controllers\PlanController@edit'],
                array_values($undeclared),
                'A new route behind `PlatformOperatorOnly` did NOT make the census report it as '
                . 'undeclared, so an operator-destructive route can still land outside '
                . 'config/operator_approvals.php without anything going red. That is the defect '
                . 'the inverted census exists to prevent, and this case is the only proof of it '
                . 'that does not consist of reading the assertion.'
            );
        } finally {
            \Illuminate\Support\Facades\Route::setRoutes($before);
            \Illuminate\Support\Facades\Route::getRoutes()->refreshActionLookups();
        }

        $this->assertNotContains(
            'App\\Http\\Controllers\\PlanController@edit',
            $this->gatedOperatorHandlers(),
            'THE PROBE ROUTE LEAKED. It is still on the operator surface after this case, so '
            . 'every census in this process now measures one route too many — '
            . '`PlatformOperatorOnlyPrincipalTest` reads a blast radius of 58 against its '
            . 'declared 57, and `HostUtilityCensusPopulationTest` reads an undeclared operator '
            . 'route. Both would read as findings about the application and neither would be. '
            . 'The restore must take a CLONE: `Route::getRoutes()` returns the live object that '
            . '`Route::post()` mutates, so restoring it restores the mutation.'
        );
    }

    /** @return list<string> distinct handler names of every route carrying `PlatformOperatorOnly` */
    private function gatedOperatorHandlers(): array
    {
        $handlers = [];

        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            if ($this->carriesTheOperatorGate($route)) {
                $handlers[ltrim((string) $route->getActionName(), '\\')] = true;
            }
        }

        return array_keys($handlers);
    }

    private function gatedClosureRouteCount(): int
    {
        $count = 0;

        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            if ($this->carriesTheOperatorGate($route)
                && ltrim((string) $route->getActionName(), '\\') === 'Closure') {
                $count++;
            }
        }

        return $count;
    }

    private function carriesTheOperatorGate(\Illuminate\Routing\Route $route): bool
    {
        foreach (array_filter($route->middleware(), 'is_string') as $middleware) {
            if (str_contains($middleware, 'PlatformOperatorOnly')) {
                return true;
            }
        }

        return false;
    }

    /**
     * THE CENSUS THAT WOULD HAVE FOUND `plan.destroy`: a WRITE route with no route-level operator
     * gate whose handler asks the operator question itself.
     *
     * `isOperator` AND the inline string comparison, because CLAUDE.md records that
     * `strtolower(trim((string) $user->type)) === 'super admin'` is the other spelling of the same
     * test and `CustomerController` uses it — a census reading only the helper name would miss
     * every handler written the long way.
     *
     * @return list<string>
     */
    private function handlerGatedOperatorWriteHandlers(): array
    {
        $handlers = [];

        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            if ($this->carriesTheOperatorGate($route)) {
                continue;
            }

            $verbs = array_diff($route->methods(), ['HEAD', 'OPTIONS']);

            if (! array_intersect($verbs, ['POST', 'PUT', 'PATCH', 'DELETE'])) {
                continue;
            }

            $action = ltrim((string) $route->getActionName(), '\\');

            if (! str_contains($action, '@')) {
                continue;
            }

            [$class, $method] = explode('@', $action, 2);

            $code = $this->methodCodeWithoutComments($class, $method);

            if ($code === null) {
                continue;
            }

            if (str_contains($code, 'isOperator') || str_contains($code, "'super admin'")) {
                $handlers[$action] = true;
            }
        }

        return array_keys($handlers);
    }

    /**
     * One method's source with every comment removed, via `token_get_all` rather than a pattern.
     *
     * A regex over `/* ... *\/` is what this project's own comment censuses started with and it
     * is wrong in both directions: it eats a `*\/` inside a string literal and it misses a `#`
     * comment. The tokenizer needs a parsable fragment, so the body is wrapped in `<?php` and a
     * class, and a method it cannot read returns null rather than an empty string — an empty
     * string would read as "this handler tests nothing".
     */
    private function methodCodeWithoutComments(string $class, string $method): ?string
    {
        try {
            $reflection = new \ReflectionMethod($class, $method);
        } catch (\Throwable) {
            return null;
        }

        $file = $reflection->getFileName();

        if ($file === false || ! is_file($file)) {
            return null;
        }

        $lines = file($file);

        if ($lines === false) {
            return null;
        }

        $body = implode('', array_slice(
            $lines,
            $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1
        ));

        $tokens = @token_get_all("<?php class ProbeWrapper {\n" . $body . "\n}");

        if ($tokens === []) {
            return null;
        }

        $code = '';

        foreach ($tokens as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }

                $code .= $token[1];

                continue;
            }

            $code .= $token;
        }

        return $code;
    }

    /**
     * Every handler whose disposition is RECORDED SOMEWHERE -- the config's three buckets, plus
     * the governed set, which is computed from `RequiresTwoPersonApproval::GOVERNED` and is
     * deliberately not repeated in the config. A wired door is the strongest disposition there
     * is: the action cannot complete on one person's authority at all.
     *
     * @return list<string>
     */
    private function classifiedHandlers(): array
    {
        $map = config('operator_approvals.route_dispositions', []);

        $governed = (new \ReflectionClass(\App\Http\Middleware\RequiresTwoPersonApproval::class))
            ->getConstant('GOVERNED');

        $handlers = array_merge(
            array_keys($governed),
            ...array_values(array_map('array_keys', $map))
        );
        sort($handlers);

        return $handlers;
    }

    // ────────────────────────────────────────────────────────────────────────────────────────
    //  FIXTURES
    // ────────────────────────────────────────────────────────────────────────────────────────

    private function enforce(): void
    {
        config(['operator_approvals.enforced' => true]);

        $this->assertTrue(TwoPersonApproval::governs('plan.delete'), 'premise: the gate is on.');
    }

    /**
     * A PLAN THAT CAN BE DELETED: priced above zero, not plan 1, nobody subscribed.
     *
     * NOT PLAN 1, and under `RefreshDatabase` the first insert would be: the sibling action's rule
     * exempts plan 1, the merchant list treats it as the free tier, and `StoreController:1378`
     * reads it. A fixture that collided with it would be refused by a different rule than the one
     * under test — the skill's lesson 15, measured on this feature's other test file.
     */
    private function deletablePlan(): Plan
    {
        if (Plan::count() === 0) {
            Plan::create([
                'name' => 'IAM003-del-padding-' . uniqid(),
                'price' => 0,
                'duration' => 'Month',
                'max_users' => 1,
                'max_stores' => 1,
                'themes' => '',
                'storage_limit' => '0',
                'description' => 'reserves id 1 so the fixture below is not plan 1',
            ]);
        }

        $plan = Plan::create([
            'name' => 'IAM003-del-' . uniqid(),
            'price' => 149,
            'duration' => 'Month',
            'max_users' => 10,
            'max_stores' => 2,
            'themes' => '',
            'storage_limit' => '0',
            'description' => 'plan deletion approval fixture',
        ]);

        $plan->is_disable = 1;
        $plan->save();

        $this->assertNotSame(1, (int) $plan->id, 'premise: plan 1 is special; the fixture must not be it.');
        $this->assertNull(User::where('plan_id', $plan->id)->first(), 'premise: nobody is subscribed.');

        return $plan;
    }

    /** Ask through the real gate, and return the recorded row. */
    private function requestDeletion(User $operator, Plan $plan): OperatorActionApproval
    {
        $decision = TwoPersonApproval::gate('plan.delete', ['plan_id' => (int) $plan->id], $operator);

        $this->assertTrue($decision->isAwaitingApproval(), 'the gate did not record the ask: ' . $decision->reason);

        return $decision->approval;
    }

    /** Read past the model cache: `Plan` is `Cachable`. */
    private function planExists(int $planId): bool
    {
        return DB::table('plans')->where('id', $planId)->exists();
    }

    private function storedFlag(int $planId): int
    {
        return (int) DB::table('plans')->where('id', $planId)->value('is_disable');
    }

    /** @return list<string> */
    private function phpFilesUnder(string $directory): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
