<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\PlanController;
use App\Models\OperatorActionApproval;
use App\Models\Plan;
use App\Models\User;
use App\Support\Iam\Executors\DisablePlanExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;

/**
 * `IAM-003` / `GAP-1400` — THE TEST A DOCBLOCK CLAIMED AND NOBODY HAD WRITTEN.
 *
 * `app/Support/Iam/Executors/DisablePlanExecutor.php` states, of the handler and the executor:
 * *"`OperatorApprovalPlanDisableTest::test_the_two_paths_refuse_the_same_fixture_for_the_same_reason`
 * drives the handler and this executor against one fixture and asserts they agree, so a change to
 * either that makes them disagree is a red test rather than a comment going stale."*
 *
 * **That class did not exist.** It was carried as a declared entry in
 * `tests/Unit/Governance/CitedTestMethodsExistTest`'s register, whose own `why` reads *"THE CLASS
 * DOES NOT EXIST ANYWHERE — not renamed, absent. The docblock claims a pin that may never have been
 * written, which is `GAP-307`'s shape. Worth a real test rather than a corrected citation."* This
 * file is that test, so the entry is deleted rather than kept — a debt register that holds a
 * discharged entry tells the next reader a repair has not happened when it has.
 *
 * **THE CHOICE THE DECLARATION NAMED, AND WHY IT WENT THIS WAY.** The cheap fix was to re-point the
 * citation at `OperatorPlanDeletionApprovalTest`, which carries a method of exactly that name. It
 * would have been wrong: that method drives `PlanController::destroy()` and `DeletePlanExecutor`,
 * the DELETION pair. The sentence in `DisablePlanExecutor` is about the DISABLE pair, and a citation
 * pointing at a real test of a different operation is worse than one pointing at nothing, because it
 * reads as verified. `GAP-307` is the recorded instance of that: a gate whose HTTP tests were green
 * while the handler admitted a `Customer` typed `super admin`.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  WHY THE HANDLER IS CALLED DIRECTLY AND NOT DRIVEN OVER HTTP
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * CLAUDE.md §1: *a handler-level check behind an `abort()`ing middleware is invisible to an HTTP
 * test* — the middleware answers and the handler is never reached, so the route returns the same
 * status whether or not the handler checks anything. `PlanController::planDisable()` is the
 * codebase's own measured instance: behind `PlatformOperatorOnly` its class-blind `->type` read
 * admitted a `Customer` carrying the words `super admin` and answered **200 `{"success":"Plan
 * successfully unable."}`**. So the comparison this case exists to make is made against the
 * handler's own body, not against the route's.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  WHAT "THE SAME REASON" MEANS HERE, AND WHY IT IS NOT A STATUS CODE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The two paths refuse in different CURRENCIES and that is not drift: the handler answers a browser
 * with `response()->json(['error' => …])` and the executor answers the approval machinery with an
 * `ExecutionOutcome`. Comparing their statuses would compare nothing — the handler's refusal is
 * **HTTP 200** with an `error` key, which is this codebase's shipped convention and is why
 * CLAUDE.md warns that a status assertion photographs the screen rather than the fact. So each side
 * is keyed on its own statement of the REASON, and the case asserts that both statements are the
 * subscriber rule rather than any other refusal either path can give.
 *
 * The rule itself is three conjuncts, read in the handler's own order: somebody is subscribed, the
 * plan is not plan 1, and the direction is withdrawal (`is_disable === 0`). A fixture that fails any
 * one of them would be refused by neither path, and the case would then pass while comparing two
 * successes — so each conjunct is asserted as a PREMISE before the comparison is made.
 */
class OperatorApprovalPlanDisableTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * THE TWO DOORS TO ONE GOVERNED EFFECT, ASKED AGAINST ONE FIXTURE.
     *
     * The handler asks when the REQUEST is made. The executor runs after a second operator
     * approves, which may be days later, so it asks again against the table as it is NOW. They are
     * not two copies of one decision that can drift — they are the same rule asked at two times,
     * which is what a deferred action requires.
     */
    #[Test]
    public function test_the_two_paths_refuse_the_same_fixture_for_the_same_reason(): void
    {
        $operator = $this->makePlatformAdmin();
        $plan = $this->subscribedPlan();

        $this->actingAs($operator);

        // ── PATH ONE: the handler, called directly. ───────────────────────────────────────────
        $handlerAnswer = (new PlanController())->planDisable(Request::create('/plan-disable', 'POST', [
            'id' => $plan->id,
            'is_disable' => 0,
        ]));

        $payload = json_decode((string) $handlerAnswer->getContent(), true);

        $this->assertIsArray($payload, 'the handler did not answer JSON, so there is no reason to read.');
        $this->assertArrayNotHasKey('success', $payload,
            'the handler DISABLED a plan a merchant is subscribed to: the subscriber rule did not '
            . 'refuse, and the executor comparison below would be comparing a refusal with a success.');
        $this->assertSame(
            'The company has subscribed to this plan, so it cannot be disabled.',
            $payload['error'] ?? null,
            'the handler refused for a different reason than the subscriber rule, so the comparison '
            . 'below is not between the two paths this case exists to compare. A refusal assertion '
            . 'keyed on the status alone cannot tell these apart: `Permission denied.` is also a '
            . 'refusal, and on this handler it is a 403 while the subscriber rule is a 200.'
        );
        $this->assertSame(1, $this->storedDisableFlag($plan->id),
            'the handler refused in its answer and wrote the column anyway.');

        // ── PATH TWO: the executor, against the same fixture and the same payload. ────────────
        $approval = new OperatorActionApproval([
            'action' => 'plan.disable',
            'payload' => ['plan_id' => (int) $plan->id, 'is_disable' => 0],
            'fingerprint' => 'direct-disable-executor-probe',
            'state' => OperatorActionApproval::STATE_PENDING,
            'requested_by' => $operator->id,
        ]);
        $approval->save();

        $outcome = DisablePlanExecutor::execute(['plan_id' => (int) $plan->id, 'is_disable' => 0], $approval);

        $this->assertFalse($outcome->performed,
            'the executor withdrew a plan a merchant is subscribed to, which is the effect the '
            . 'two-person approval exists to require two people for.');
        $this->assertSame(DisablePlanExecutor::REASON_SUBSCRIBED, $outcome->reason,
            'the executor refused for a reason OTHER than the subscriber rule — `'
            . DisablePlanExecutor::REASON_MALFORMED . '` and `' . DisablePlanExecutor::REASON_PLAN_GONE
            . '` are also refusals, and either would make this case pass while the two paths '
            . 'disagreed about WHY.');
        $this->assertSame(1, $this->storedDisableFlag($plan->id),
            'the executor reported a refusal and wrote the column anyway.');
    }

    /**
     * THE DIRECTION MATTERS, AND IT IS THE CONJUNCT A READER IS LIKELIEST TO DROP.
     *
     * The rule refuses WITHDRAWAL (`is_disable === 0`) and not restoration. A fix that refused both
     * directions would leave the case above green while making the subscriber rule a lock: an
     * operator could no longer put a withdrawn plan back. So the opposite direction is asserted to
     * SUCCEED on the identical fixture, which is what makes the case above a test of the rule rather
     * than of a blanket refusal.
     */
    #[Test]
    public function test_neither_path_refuses_the_restoring_direction_on_the_same_fixture(): void
    {
        $operator = $this->makePlatformAdmin();
        $plan = $this->subscribedPlan();

        Plan::where('id', $plan->id)->update(['is_disable' => 0]);
        $this->assertSame(0, $this->storedDisableFlag($plan->id), 'premise: the plan starts withdrawn.');

        $this->actingAs($operator);

        $handlerAnswer = (new PlanController())->planDisable(Request::create('/plan-disable', 'POST', [
            'id' => $plan->id,
            'is_disable' => 1,
        ]));

        $payload = json_decode((string) $handlerAnswer->getContent(), true);

        $this->assertArrayNotHasKey('error', $payload ?? [],
            'the handler refused to RESTORE a plan, so the subscriber rule has become a lock rather '
            . 'than a rule about withdrawal.');
        $this->assertSame(1, $this->storedDisableFlag($plan->id));

        Plan::where('id', $plan->id)->update(['is_disable' => 0]);

        $approval = new OperatorActionApproval([
            'action' => 'plan.disable',
            'payload' => ['plan_id' => (int) $plan->id, 'is_disable' => 1],
            'fingerprint' => 'direct-disable-executor-restore-probe',
            'state' => OperatorActionApproval::STATE_PENDING,
            'requested_by' => $operator->id,
        ]);
        $approval->save();

        $outcome = DisablePlanExecutor::execute(['plan_id' => (int) $plan->id, 'is_disable' => 1], $approval);

        $this->assertTrue($outcome->performed,
            'the executor refused to RESTORE a plan, so the two paths agree about withdrawal and '
            . 'disagree with the rule itself.');
        $this->assertSame(1, $this->storedDisableFlag($plan->id));
    }

    // =============================================================================================
    //  FIXTURE
    // =============================================================================================

    /**
     * A plan that is NOT plan 1, is currently available, and has exactly one subscriber.
     *
     * Each conjunct of the rule is asserted here rather than assumed, because a fixture that fails
     * any one of them is refused by NEITHER path and the comparison above would then be between two
     * successes — passing for the wrong reason, which is the failure this project's TDD rule exists
     * to catch.
     */
    private function subscribedPlan(): Plan
    {
        if (Plan::count() === 0) {
            Plan::create([
                'name' => 'IAM003-disable-padding-' . uniqid(),
                'price' => 0,
                'duration' => 'Month',
                'max_users' => 1,
                'max_stores' => 1,
                'themes' => '',
                'storage_limit' => '0',
                'description' => 'reserves id 1, which the rule treats as special',
            ]);
        }

        $plan = Plan::create([
            'name' => 'IAM003-disable-' . uniqid(),
            'price' => 149,
            'duration' => 'Month',
            'max_users' => 10,
            'max_stores' => 2,
            'themes' => '',
            'storage_limit' => '0',
            'description' => 'plan disable approval fixture',
        ]);

        $plan->is_disable = 1;
        $plan->save();

        $subscriber = $this->makeMerchant();
        $subscriber->plan_id = $plan->id;
        $subscriber->save();

        $this->assertNotSame(1, (int) $plan->id,
            'premise: plan 1 is exempt from the rule, so the fixture must not be it.');
        $this->assertNotNull(User::where('plan_id', $plan->id)->first(),
            'premise: somebody must be subscribed, or neither path refuses.');
        $this->assertSame(1, $this->storedDisableFlag($plan->id),
            'premise: the plan must start available, or the withdrawal direction is not being tested.');

        return $plan;
    }

    /**
     * The column as the TABLE holds it.
     *
     * Read raw on purpose. `Plan` carries `Cachable`, and CLAUDE.md records three measured false
     * readings where an Eloquent read served a pre-write row for the rest of the process. Both
     * paths write through Eloquent (which flushes), so a raw read is the independent check: if a
     * path ever moved to `DB::table()`, an Eloquent read here would agree with a refusal that did
     * not happen.
     */
    private function storedDisableFlag(int $planId): int
    {
        return (int) \DB::table('plans')->where('id', $planId)->value('is_disable');
    }
}
