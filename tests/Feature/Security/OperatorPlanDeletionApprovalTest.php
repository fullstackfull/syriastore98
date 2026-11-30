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
