<?php

namespace Tests\Feature\Saas;

use App\Http\Controllers\PlanRequestController;
use App\Models\AuditLog;
use App\Models\Plan;
use App\Models\PlanRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `J35` / `SAAS-003` — AN OPERATOR'S PLAN-REQUEST DECISION IS NOW ATTRIBUTABLE.
 * =================================================================================================
 *
 * FOUND BY BUILDING THE DECISION QUEUE AND THEN CHECKING THE CLAIM THE RULING MADE, rather than by
 * a census: `J35` requires that *"deciding is a recorded act with an actor, a timestamp and a
 * reason"*, and the ruling's own justification for routing to the existing executors is that each
 * of them already records exactly that. **Measured per source on 2026-12-06, and five of six did:**
 *
 *   `operator_action_approvals`   `approved_by`, `decided_at`, `refusal_reason`
 *   `support_access_approvals`    `approver_id`, `reason`, and a DECLINED row kept, not deleted
 *   `kyc_verifications`           `reviewed_by`, `reviewed_at`, `review_note`
 *   `kyc_documents`               the same three
 *   `module_review_records`       the same three
 *   `plan_requests`               **NOTHING** — `user_id`, `plan_id`, `duration`, timestamps
 *
 * And both arms of `PlanRequestController::acceptRequest()` `delete()` the row. So an ACCEPTED
 * request left a `plan_orders` row that does not name who approved it, and a REJECTED request left
 * **no trace anywhere** — the one operator decision in this product that was unattributable, on the
 * path that assigns a paid plan. `AuditLog::record()` (`IAM-004`, and not `Cachable`) is called on
 * both arms now, before the delete.
 *
 * THE DELETION IS WHY THE RECORD MATTERS, AND ONE THING THIS TEST DOES **NOT** PROVE IS SAID HERE
 * RATHER THAN IMPLIED. Every case asserts the `audit_logs` row while asserting the `plan_requests`
 * row is gone, so the record demonstrably outlives what it describes. But the CALL'S POSITION
 * relative to `delete()` is not asserted and cannot be: the mutation that moves it after the delete
 * was applied and every case stayed green, because the model instance keeps its attributes in
 * memory and `AuditLog::record()` reads the key and class from the instance. The controller comment
 * that claimed the ordering was load-bearing was corrected in the same change — a claim a test
 * cannot see is the kind this project records as worse than silence.
 *
 * READ THROUGH `DB::table()` DELIBERATELY for the `plan_requests` negative: `PlanRequest` is not in
 * `config/tenancy.php`'s `scoped_models`, but CLAUDE.md's rule is that an "it is gone" assertion
 * made through Eloquent answers against whichever tenant is resolved rather than against the table,
 * and that cost this project a real false reading. The positive side reads `AuditLog` as a model
 * because the row's shape — actor, action, subject, `new_values` — is the thing under test.
 *
 * WHAT IS NOT CLAIMED. There is no reason FIELD on either arm, because the screen offers none, so
 * these rows carry the outcome, the actor, the moment and what was asked. The WORDS of a refusal,
 * and telling the merchant, are recorded as the residual on `SAAS-003` rather than invented here —
 * and `test_the_record_does_not_pretend_to_carry_a_reason` pins that absence, so a later slice that
 * adds the field has to come through this file.
 */
final class PlanRequestDecisionIsRecordedTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->operator = $this->makePlatformAdmin();
    }

    private function plan(): Plan
    {
        return Plan::create([
            'name' => 'Growth ' . $this->uniqueFixtureRef(),
            'price' => 49,
            'duration' => 'Month',
            'monthly_price' => 49,
            'max_stores' => 2,
            'max_products' => 10,
            'max_users' => '3',
            'storage_limit' => 500,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
            'modules' => 'Pos',
        ]);
    }

    /** @return array{0: User, 1: Plan, 2: PlanRequest} */
    private function pendingRequest(): array
    {
        [$merchant] = $this->makeTenant();
        $plan = $this->plan();

        $request = PlanRequest::create([
            'user_id' => $merchant->id,
            'plan_id' => $plan->id,
            'duration' => 'Month',
        ]);

        return [$merchant, $plan, $request];
    }

    private function decide(int $id, int $response): void
    {
        $this->actingAs($this->operator);

        app(PlanRequestController::class)->acceptRequest($id, $response);
    }

    #[Test]
    public function test_premise_the_request_table_itself_records_no_decision(): void
    {
        /* THE REASON THIS FEATURE EXISTS, asserted so the whole file cannot quietly become
           redundant: if `plan_requests` ever grows a decision column, the audit row is no longer
           the only record and somebody should read this test again. */
        foreach (['decided_by', 'decided_at', 'reviewed_by', 'review_note', 'refusal_reason', 'status'] as $column) {
            $this->assertFalse(
                \Schema::hasColumn('plan_requests', $column),
                "`plan_requests` now has a `{$column}` column, so a decision may be recorded on the "
                . 'row itself. Re-read this file: the audit row may now be a duplicate, or the two '
                . 'may disagree.'
            );
        }
    }

    #[Test]
    public function test_an_accepted_plan_request_leaves_a_record_naming_the_operator(): void
    {
        [$merchant, $plan, $request] = $this->pendingRequest();
        $requestId = $request->id;

        $this->decide($requestId, 1);

        $row = AuditLog::query()->where('action', 'plan_request.accepted')->first();

        $this->assertNotNull($row, 'an accepted plan request recorded nothing');
        $this->assertSame($this->operator->id, (int) $row->user_id,
            'the record does not name the operator who decided');
        $this->assertNotNull($row->created_at, 'the record carries no moment');
        $this->assertSame($requestId, (int) $row->subject_id,
            'the record does not name the request it decided');
        $this->assertSame($plan->id, (int) ($row->new_values['plan_id'] ?? 0));
        $this->assertSame($merchant->id, (int) ($row->new_values['merchant_id'] ?? 0));
        $this->assertSame('Month', $row->new_values['duration'] ?? null);

        /* AND IT OUTLIVES WHAT IT DESCRIBES — the handler deletes the request. */
        $this->assertSame(0, DB::table('plan_requests')->where('id', $requestId)->count(),
            'the handler no longer deletes the request, so this case is no longer testing that the '
            . 'record survives the deletion');
    }

    #[Test]
    public function test_a_refused_plan_request_leaves_a_record_where_it_previously_left_nothing(): void
    {
        [$merchant, $plan, $request] = $this->pendingRequest();
        $requestId = $request->id;

        $this->decide($requestId, 0);

        $row = AuditLog::query()->where('action', 'plan_request.rejected')->first();

        $this->assertNotNull($row, 'a refused plan request recorded nothing — the defect this closes');
        $this->assertSame($this->operator->id, (int) $row->user_id);
        $this->assertSame($requestId, (int) $row->subject_id);
        $this->assertSame($plan->id, (int) ($row->new_values['plan_id'] ?? 0));
        $this->assertSame($merchant->id, (int) ($row->new_values['merchant_id'] ?? 0));

        /* THE REFUSAL ARM WRITES NO ORDER, which is exactly why it left no trace before. */
        $this->assertSame(0, DB::table('plan_orders')->count(),
            'a refusal now writes a plan order, which would be a change to what a refusal MEANS');
        $this->assertSame(0, DB::table('plan_requests')->where('id', $requestId)->count());
    }

    #[Test]
    public function test_the_two_outcomes_are_distinguishable_in_the_trail(): void
    {
        /* ONE ACTION NAME FOR BOTH WOULD BE WORSE THAN NONE: a reader of the trail could not tell
           an approval from a refusal, and the approval is the one that assigns a paid plan. */
        [, , $accepted] = $this->pendingRequest();
        $this->decide($accepted->id, 1);

        [, , $refused] = $this->pendingRequest();
        $this->decide($refused->id, 0);

        $actions = AuditLog::query()
            ->whereIn('action', ['plan_request.accepted', 'plan_request.rejected'])
            ->pluck('action')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(['plan_request.accepted', 'plan_request.rejected'], $actions);
    }

    #[Test]
    public function test_the_record_does_not_pretend_to_carry_a_reason(): void
    {
        /* THE HONEST ABSENCE, PINNED. There is no reason field on either arm of the screen, so a
           `reason` key in the trail would be an empty string dressed as the operator's words — the
           shape CLAUDE.md records as worse than a missing one, because a reader believes it. When a
           field is added, this is the test that says the trail must carry it. */
        [, , $request] = $this->pendingRequest();
        $this->decide($request->id, 0);

        $row = AuditLog::query()->where('action', 'plan_request.rejected')->firstOrFail();

        $this->assertArrayNotHasKey('reason', $row->new_values ?? []);
        $this->assertArrayNotHasKey('refusal_reason', $row->new_values ?? []);
    }

    #[Test]
    public function test_a_non_operator_decides_nothing_and_records_nothing(): void
    {
        /* THE HANDLER'S OWN CHECK, DRIVEN DIRECTLY (`GAP-307`): the route carries no operator
           middleware, so this string comparison on `users.type` IS the control. A merchant must
           not be able to accept their own plan request — and must not leave a record implying they
           did. */
        [$merchant, , $request] = $this->pendingRequest();

        $this->actingAs($merchant);
        app(PlanRequestController::class)->acceptRequest($request->id, 1);

        $this->assertSame(0, AuditLog::query()->where('action', 'like', 'plan_request.%')->count(),
            'a merchant driving the handler wrote an audit row, so either the gate admitted them or '
            . 'the record is written before the gate');
        $this->assertSame(1, DB::table('plan_requests')->where('id', $request->id)->count(),
            'a merchant accepted their own plan request');
    }
}
