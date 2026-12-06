<?php

namespace App\Support\Iam\Executors;

use App\Models\OperatorActionApproval;
use App\Models\Plan;
use App\Models\User;
use App\Support\Iam\ApprovedActionExecutor;
use App\Support\Iam\ExecutionOutcome;

/**
 * `IAM-003` — DELETE a subscription plan, once a SECOND operator has approved it.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *  THIS IS THE SECOND DOOR TO THE EFFECT `plan.disable` ALREADY GOVERNS, AND IT WAS MEASURED
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `config/operator_approvals.php` wired `plan.disable` because *"disabling a plan withdraws a
 * product every merchant on the platform buys."* MEASURED with `operator_approvals.enforced` on:
 * the operator was held at `POST /plan-disable` — the flag stayed `1`, one pending row — and the
 * SAME operator then reached `DELETE /plan/{plan}`, got *"Plan deleted successfully"*, and the row
 * was gone with the approvals table still holding only the one pending ask.
 *
 * So one operator achieved alone the withdrawal the governed action exists to require two people
 * for. Wiring this is therefore COVERAGE of an action the owner's own config already calls
 * dangerous, not a proposal to govern something new:
 *
 *   - the merchant plan list is `Plan::where('is_disable', 1)->get()`
 *     (`PlanController::index()`), so a DELETED plan is absent from it exactly as a disabled one
 *     is — the withdrawal is the same withdrawal;
 *   - and a deleted row cannot be put back by flipping a column, so it is the IRREVERSIBLE form
 *     of the governed effect rather than a milder one;
 *   - the repository already treats the two as the same danger in its own code: `destroy()` and
 *     `planDisable()` carry the SAME subscriber refusal and repeat the SAME
 *     `instanceof User` + `UserPolicy::isOperator()` test in the handler.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * THE SUBSCRIBER RULE IS RE-ASKED HERE, which is what a deferred action requires rather than
 * duplication. `PlanController::destroy()` asks *"is anybody on this plan"* when the REQUEST is
 * made; this runs after a second operator approves, which may be days later, so it asks again
 * against the table as it is NOW. A merchant who subscribes in between must not have the plan they
 * are paying for deleted by an approval granted while it was empty.
 * `OperatorPlanDeletionApprovalTest::test_the_two_paths_refuse_the_same_fixture_for_the_same_reason`
 * drives the handler and this executor against one fixture and asserts they agree, so a change to
 * either that makes them disagree is a red test rather than a comment going stale.
 *
 * AND THE RULE IS THE HANDLER'S, NOT A WIDER ONE. `destroy()` refuses when ANY user holds the
 * plan, with no exemption for plan 1 and no direction — unlike `planDisable()`, which exempts plan
 * 1 and only refuses the withdrawal direction. Adding a plan-1 guard here that the handler does
 * not have would make the two paths disagree on a fixture, and the agreement case above is what
 * keeps them honest. (That plan 1 is deletable at all once nobody holds it is a pre-existing
 * property of `destroy()` — `assignPlan(1)` and `StoreController`'s free-tier read both depend on
 * the row — and it is reported rather than changed here, because changing it is a product rule.)
 *
 * NOT A SECOND AUTHORIZATION CHECK. An executor that re-derived authorisation from the stored
 * payload would be deriving it from caller-supplied input, which CLAUDE.md records as the shape of
 * four separate defects here.
 *
 * **CORRECTED 2026-12-06, AND THIS ONE WAS WORSE THAN ITS SIBLING'S.** This paragraph used to cite
 * *"the handler's own operator test"* as one of the two places the question was settled. The
 * handler **never runs** when `RequiresTwoPersonApproval` holds the request — that is what holding
 * means — so for every request that reaches this executor, the handler's operator test was the one
 * check that could not have spoken. `plan/{plan}` carries no route-level `PlatformOperatorOnly`
 * either, so `TwoPersonApproval::gate()` and `approve()` were the only gates in the path.
 *
 * They are enough to keep a non-operator out. They were NOT enough to keep out an operator scoped
 * away from the `plans` area by `IAM-001`, who is a real `super admin`: measured, such an account
 * had a plan DELETION recorded for a second operator to approve. The door now asks the area
 * question itself, keyed on the ACTION rather than the path, because this uri's first segment is
 * not in the path vocabulary — `GovernedDoorDoesNotBypassAreaRestrictionTest` and
 * `OperatorAreas::ACTION_AREAS` carry the whole derivation.
 *
 * THE RECORDED OUTCOME CARRIES NUMBERS AND NOT THE PLAN'S NAME. `resources/views/platform/approvals.blade.php`
 * prints the payload and the refusal reason with Blade's escaping short echo, so a name would be
 * safe to print — but the name is operator-supplied free text and the ids say which row went
 * without putting any of it back on a screen. Same reasoning as the exception CLASS, not its
 * message, in `TwoPersonApproval::approve()`.
 */
final class DeletePlanExecutor implements ApprovedActionExecutor
{
    public const REASON_PLAN_GONE = 'plan_no_longer_exists';
    public const REASON_SUBSCRIBED = 'a_merchant_is_subscribed_to_this_plan';
    public const REASON_MALFORMED = 'payload_is_not_a_plan_delete_request';

    public static function execute(array $payload, OperatorActionApproval $approval): ExecutionOutcome
    {
        /*
         * STRICT INTEGER PARSING, not `is_numeric`. The skill records why: `is_numeric` accepts
         * `'5.9'` and rejects `'5abc'`, while MySQL coerces `'5abc'` to row 5 in a `WHERE id = ?`.
         * The payload was written by the door from a route parameter, so this is the second layer
         * rather than the first — but a stored payload is still data, and a row in this table
         * outlives the request that made it.
         */
        $planId = filter_var($payload['plan_id'] ?? null, FILTER_VALIDATE_INT);

        if ($planId === false || $planId <= 0) {
            return ExecutionOutcome::refused(self::REASON_MALFORMED, [
                'plan_id' => $payload['plan_id'] ?? null,
            ]);
        }

        $plan = Plan::find($planId);

        if ($plan === null) {
            return ExecutionOutcome::refused(self::REASON_PLAN_GONE, ['plan_id' => $planId]);
        }

        $subscriber = User::where('plan_id', $planId)->first();

        if ($subscriber !== null) {
            return ExecutionOutcome::refused(self::REASON_SUBSCRIBED, [
                'plan_id' => $planId,
                'subscriber_id' => (int) $subscriber->id,
            ]);
        }

        /*
         * THROUGH ELOQUENT AND NOT `DB::table()`. `Plan` carries `Cachable`, and CLAUDE.md records
         * three measured false readings where a raw write left route-model binding and every later
         * Eloquent read serving the pre-write row for the rest of the process. A model delete
         * flushes. Same statement as the handler's own `$plan->delete()`.
         */
        $plan->delete();

        return ExecutionOutcome::performed([
            'plan_id' => $planId,
            'price' => (string) $plan->price,
        ]);
    }
}
