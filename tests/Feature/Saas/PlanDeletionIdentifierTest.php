<?php

namespace Tests\Feature\Saas;

use App\Http\Controllers\PlanController;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P06-02` / `SAAS-001` — the three identifier defects in `PlanController::destroy()` that
 * `docs/development/phase-6/PHASE-06-IAM-FAMILY.md` §11 named and did not fix.
 *
 * That section recorded them while wiring the two-person-approval door onto this handler, and
 * said they *"belong to whoever owns `PlanController`"*. They are:
 *
 *   1. `Plan::find($id)` dereferenced unguarded (`$plan->id == $id`), so an id no plan carries is
 *      a **fatal**, not the handler's own "Something went wrong" branch;
 *   2. `$id` reaches `User::where('plan_id', $id)` and `Plan::find($id)` **unparsed**, so the
 *      engine's coercion decides which row the operator is talking about;
 *   3. the comparison is a loose `==`, which is what makes (2) reach the `delete()`.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *  BOTH DEFECTS REPRODUCE ON SQLITE, WHICH IS WHY THEY CAN LIVE IN THE SUITE AT ALL
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Measured on this container's PHP 8.3 + SQLite before a line of the fix was written, against a
 * table holding only `id = 5` (`WHERE id = ?` with a bound string, and PHP's own `5 == $v`):
 *
 *   | bound value | SQLite finds | `5 == $v` | `filter_var(..., FILTER_VALIDATE_INT)` |
 *   |-------------|--------------|-----------|----------------------------------------|
 *   | `'5'`       | 5            | true      | 5                                      |
 *   | `'5.0'`     | **5**        | **true**  | **FALSE**                              |
 *   | `'05'`      | **5**        | **true**  | **FALSE**                              |
 *   | `'5abc'`    | NULL         | false     | FALSE                                  |
 *   | `'5.9'`     | NULL         | false     | FALSE                                  |
 *
 * So SQLite's INTEGER affinity converts `'5.0'` and `'05'` and the loose `==` then agrees — the
 * handler **deletes plan 5 for an identifier that is not an integer** — while `'5abc'` finds
 * nothing and the next line dereferences null. Neither needs MySQL to be seen, which is the
 * opposite of the usual direction here: the affinity is doing the coercion rather than hiding it.
 *
 * `'5.9'` is listed because it is the pair `is_numeric` gets wrong (it accepts `'5.9'` and rejects
 * `'5abc'`), which is the skill's reason for `filter_var` and the reason this fix does not use
 * `is_numeric`.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *  THE RULE IS `DeletePlanExecutor`'s, DELIBERATELY — NOT A SECOND, NEARBY RULE
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `App\Support\Iam\Executors\DeletePlanExecutor` already parses with
 * `filter_var($payload['plan_id'] ?? null, FILTER_VALIDATE_INT)` and refuses `=== false || <= 0`.
 * The handler now asks the **same** question the same way, because
 * `OperatorPlanDeletionApprovalTest::test_the_two_paths_refuse_the_same_fixture_for_the_same_reason`
 * exists to keep the governed and ungoverned paths in agreement, and a handler that parsed
 * `'05'` while the executor refused it would be a new disagreement introduced by a repair.
 *
 * THE REFUSAL ORDER IS NOT CHANGED. The handler asks the subscriber question FIRST and the
 * executor asks it SECOND; on a plan that exists they agree, and on a plan that does not they
 * answer different refusals. That is pre-existing, it is reported rather than repaired here, and
 * reordering the handler to match would change which refusal a `plan_id` pointing at a deleted
 * plan receives — a product-visible message change on a path nobody has asked about.
 *
 * EVERY REFUSAL CASE BELOW IS FOLLOWED BY A CONTROL that deletes the same fixture through the
 * same handler, because "the row is still there" is also what a broken fixture, a missing
 * permission and the `XSS` updater gate produce.
 */
class PlanDeletionIdentifierTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * DEFECT 1 — an id no plan carries was a FATAL rather than a refusal.
     *
     * The handler is called directly rather than over HTTP for the `GAP-307` reason: the
     * authorization on `DELETE /plan/{plan}` is the handler's own clause (`Route::resource('plan')`
     * is in the ordinary `auth` group), so the handler is the only place the behaviour exists.
     */
    public function test_an_identifier_no_plan_carries_is_refused_rather_than_fatal(): void
    {
        $operator = $this->signedInOperator();
        $absent = $this->anIdentifierNoPlanCarries();

        $answer = $this->destroy($absent);

        $this->assertSame(
            'Something went wrong',
            $answer->getSession()->get('error'),
            'the handler did not reach its own "Something went wrong" branch for an absent plan. '
            . 'Before the fix `Plan::find($id)` returned null and the next line dereferenced it, '
            . 'so this was `Attempt to read property "id" on null` — an HTTP 500 for the operator.'
        );
        $this->assertNull($answer->getSession()->get('success'));
    }

    /**
     * DEFECT 2 + 3 — a NON-INTEGER identifier deleted a plan, measured.
     *
     * `'<id>.0'` is the shape that reaches the `delete()`: SQLite's affinity converts it to the
     * integer and PHP 8's numeric-string comparison makes `$plan->id == $id` agree. This is the
     * case the fix exists for, and it is the one that would survive a repair that only added a
     * null guard.
     */
    public function test_a_non_integer_identifier_cannot_delete_a_plan(): void
    {
        $operator = $this->signedInOperator();
        $plan = $this->deletablePlan();

        $answer = $this->destroy($plan->id . '.0');

        $this->assertTrue(
            $this->planExists((int) $plan->id),
            'a non-integer identifier deleted a platform subscription plan. SQLite converted '
            . '"' . $plan->id . '.0" under the id column\'s INTEGER affinity and the loose `==` '
            . 'agreed with it, so the handler deleted a row the operator did not name.'
        );
        $this->assertSame('Something went wrong', $answer->getSession()->get('error'));
        $this->assertNull($answer->getSession()->get('success'));
    }

    /**
     * The same defect in its second measured spelling. A leading zero is kept separate from
     * `'.0'` because the two are refused by different clauses of `FILTER_VALIDATE_INT` and a
     * repair that normalised rather than refused (`(int) $id`) would pass this one and fail the
     * one above — `(int) '05'` is 5 while `(int) '5.0'` is also 5, so neither would be refused and
     * BOTH would delete. Casting is not parsing.
     */
    public function test_a_leading_zero_identifier_cannot_delete_a_plan(): void
    {
        $operator = $this->signedInOperator();
        $plan = $this->deletablePlan();

        $answer = $this->destroy('0' . $plan->id);

        $this->assertTrue(
            $this->planExists((int) $plan->id),
            'a leading-zero identifier deleted a platform subscription plan.'
        );
        $this->assertSame('Something went wrong', $answer->getSession()->get('error'));
    }

    /**
     * THE REFUSAL IS THE PARSE'S, AND THIS CASE EXISTS BECAUSE A MUTATION PROVED THE OTHER
     * ASSERTIONS COULD NOT SEE THE DIFFERENCE.
     *
     * Deleting the `if ($planId === false …) { return … }` block SURVIVED every case above, and
     * the reason is an accidental safety rather than a redundancy: with the refusal gone,
     * `$planId` is the boolean `false`, PDO binds it as `0`, no plan carries id `0`, so
     * `Plan::find()` answers null and the handler's own null branch returns the same
     * "Something went wrong". The handler looked correct because of how PDO casts `false`.
     *
     * It is NOT equivalent, and one row makes the two versions disagree: a user whose `plan_id`
     * is `0`. With the parse's refusal in place the malformed identifier never reaches a query;
     * without it, `User::where('plan_id', false)` matches that row and the operator is told
     * *"The company has subscribed to this plan"* about a plan they did not name and nobody holds.
     *
     * This is CLAUDE.md's rule about keying a refusal on its REASON rather than its shape: two
     * refusals, one status, opposite facts.
     */
    public function test_a_malformed_identifier_is_refused_before_any_query_runs(): void
    {
        $operator = $this->signedInOperator();
        $plan = $this->deletablePlan();

        $zeroPlanHolder = $this->makeMerchant();
        DB::table('users')->where('id', $zeroPlanHolder->id)->update(['plan_id' => 0]);
        $this->assertSame(
            0,
            (int) DB::table('users')->where('id', $zeroPlanHolder->id)->value('plan_id'),
            'premise: a user holding plan_id 0 exists, which is what separates the two versions.'
        );

        $answer = $this->destroy($plan->id . 'abc');

        $this->assertSame(
            'Something went wrong',
            $answer->getSession()->get('error'),
            'the malformed identifier reached a query. The parse must refuse it before '
            . '`User::where(\'plan_id\', …)` runs, or the boolean false binds as 0 and the '
            . 'operator is told a plan they did not name has a subscriber.'
        );
        $this->assertTrue($this->planExists((int) $plan->id));
    }

    /**
     * THE CONTROL. Without this every assertion above is satisfied by a handler that refuses
     * everything — a missing role, the updater gate, or a fixture the handler cannot see.
     */
    public function test_the_control_an_operator_still_deletes_an_unsubscribed_plan(): void
    {
        $operator = $this->signedInOperator();
        $plan = $this->deletablePlan();

        $answer = $this->destroy((string) $plan->id);

        $this->assertSame(
            'Plan deleted successfully',
            $answer->getSession()->get('success'),
            'the fixture cannot be deleted at all, so every refusal asserted above proves nothing.'
        );
        $this->assertFalse($this->planExists((int) $plan->id));
    }

    /**
     * THE OTHER CONTROL, and the one that pins the refusal ORDER. The subscriber refusal must
     * still win on a plan somebody holds — it is the only protection `destroy()` had before the
     * operator clause was added, and a parse inserted in the wrong place could shadow it.
     */
    public function test_the_subscriber_refusal_still_wins_for_a_real_plan(): void
    {
        $operator = $this->signedInOperator();
        $plan = $this->deletablePlan();

        $subscriber = $this->makeMerchant(['plan_id' => $plan->id]);
        $this->assertSame(
            (int) $plan->id,
            (int) User::where('id', $subscriber->id)->value('plan_id'),
            'premise: the fixture merchant is actually on this plan.'
        );

        $answer = $this->destroy((string) $plan->id);

        $this->assertSame(
            'The company has subscribed to this plan, so it cannot be deleted.',
            $answer->getSession()->get('error'),
            'the subscriber refusal no longer wins, so the parse was inserted in front of it.'
        );
        $this->assertTrue($this->planExists((int) $plan->id));
    }

    /**
     * THE HANDLER AND THE GOVERNED EXECUTOR AGREE ON WHAT AN IDENTIFIER IS.
     *
     * `DeletePlanExecutor` refuses `REASON_MALFORMED` for exactly the values the handler must now
     * refuse. This drives both over one list, so a later change to either parse is a red test
     * rather than a divergence somebody has to notice.
     */
    public function test_the_handler_and_the_executor_refuse_the_same_identifiers(): void
    {
        $operator = $this->signedInOperator();
        $plan = $this->deletablePlan();
        $planId = (int) $plan->id;

        foreach ([$planId . '.0', '0' . $planId, $planId . 'abc', '', '-' . $planId, '0'] as $spelling) {
            $answer = $this->destroy((string) $spelling);

            $this->assertNull(
                $answer->getSession()->get('success'),
                'the handler accepted the identifier ' . var_export($spelling, true)
                . ', which `DeletePlanExecutor` refuses as malformed.'
            );

            $outcome = \App\Support\Iam\Executors\DeletePlanExecutor::execute(
                ['plan_id' => $spelling],
                new \App\Models\OperatorActionApproval()
            );

            $this->assertFalse(
                $outcome->performed,
                'premise: the executor was expected to refuse ' . var_export($spelling, true) . '.'
            );
        }

        $this->assertTrue($this->planExists($planId), 'one of the malformed spellings still deleted the plan.');
    }

    // ───────────────────────────────── fixtures ─────────────────────────────────

    /**
     * The operator, with the role production gives them. `grantOperatorGlobalRole()` is used
     * rather than `makePlatformAdmin()` alone because the handler's clause is an operator test and
     * the fixture should be the one a seeded database has.
     */
    private function signedInOperator(): User
    {
        $operator = $this->grantOperatorGlobalRole($this->makePlatformAdmin());

        $this->app['auth']->setUser($operator);

        $this->assertInstanceOf(User::class, auth()->user(), 'premise: the principal is a User.');
        $this->assertSame('super admin', auth()->user()->type, 'premise: the principal is the operator.');

        return $operator;
    }

    private function destroy(string $id): \Illuminate\Http\RedirectResponse
    {
        return (new PlanController())->destroy(
            Request::create('/plan/' . $id, 'DELETE'),
            $id
        );
    }

    /** A plan that exists, is not plan 1, and that nobody holds. */
    private function deletablePlan(): Plan
    {
        if (Plan::count() === 0) {
            Plan::create([
                'name' => 'P0602-padding-' . uniqid(),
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
            'name' => 'P0602-del-' . uniqid(),
            'price' => 149,
            'duration' => 'Month',
            'max_users' => 10,
            'max_stores' => 2,
            'themes' => '',
            'storage_limit' => '0',
            'description' => 'plan deletion identifier fixture',
        ]);

        $this->assertNotSame(1, (int) $plan->id, 'premise: plan 1 is special; the fixture must not be it.');
        $this->assertNull(User::where('plan_id', $plan->id)->first(), 'premise: nobody is subscribed.');

        return $plan;
    }

    private function anIdentifierNoPlanCarries(): string
    {
        $highest = (int) DB::table('plans')->max('id');

        return (string) ($highest + 7777);
    }

    /** Read past the model cache: `Plan` is `Cachable`. */
    private function planExists(int $planId): bool
    {
        return DB::table('plans')->where('id', $planId)->exists();
    }
}
