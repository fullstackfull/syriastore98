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
 * ~~WHAT IS NOT CLAIMED. There is no reason FIELD on either arm, because the screen offers none~~
 * **— CLOSED 2026-12-06, and it came back through this file exactly as the paragraph said it would.**
 * The refusal now REQUIRES a reason, carries it into the audit record, and tells the merchant in
 * their own language through the notification mechanism that already exists. The accepted arm is
 * deliberately unchanged: an approval needs no justification to the merchant, who gets the plan.
 *
 * **WHY THE REASON IS REQUIRED RATHER THAN OPTIONAL, since that is a product decision and not an
 * implementation detail.** The merchant is SHOWN this text. An optional field would be left empty
 * on the busiest day, and the notice would then say "your request was declined" with a blank where
 * the reason should be — which is worse than no notice, because the merchant now knows there was a
 * reason and cannot read it. A blank refusal therefore refuses: the request stays pending, nothing
 * is recorded, nothing is sent, and the operator is told what to do. `test_a_blank_reason_decides
 * _nothing_at_all` pins all four of those at once.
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

    /** The refusal reason the merchant reads. Required on the reject arm; ignored on the accept arm. */
    private const REASON = 'Your current plan already covers this, so there is nothing to upgrade.';

    private function decide(int $id, int $response, ?string $reason = self::REASON): void
    {
        $this->actingAs($this->operator);

        /* THE REASON ARRIVES AS REQUEST INPUT, because the screen's reject control posts it. The
           handler is driven DIRECTLY here (`GAP-307`: the route carries no operator middleware, so
           the handler's own string comparison on `users.type` IS the control), which means the
           request has to be furnished rather than assumed. */
        if ($reason !== null) {
            request()->merge(['reason' => $reason]);
        } else {
            request()->replace([]);
        }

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
    public function test_the_trail_carries_the_operators_own_words(): void
    {
        /* THIS CASE USED TO PIN THE ABSENCE of a reason, and said that a later slice adding the
           field had to come through this file. It did. The record now carries the operator's own
           sentence verbatim -- not a code, not a flag -- because the merchant is shown the same
           text and a trail that paraphrased it would answer a dispute with a different sentence
           from the one the merchant read. */
        [, , $request] = $this->pendingRequest();
        $this->decide($request->id, 0);

        $row = AuditLog::query()->where('action', 'plan_request.rejected')->firstOrFail();

        $this->assertSame(self::REASON, $row->new_values['reason'] ?? null,
            'the refusal record does not carry the reason the operator gave, so the trail and the '
            . 'merchant hold different accounts of one decision');
    }

    #[Test]
    public function test_a_blank_reason_decides_nothing_at_all(): void
    {
        /* FOUR THINGS AT ONCE, and they are one fact: a refusal with nothing in it is not a
           refusal. The row stays pending so the operator can decide again, nothing is recorded so
           the trail holds no decision that was not made, nothing is sent so the merchant is not
           told "declined" with a blank reason, and the operator is told why. */
        [$merchant, , $request] = $this->pendingRequest();

        $this->decide($request->id, 0, '   ');

        $this->assertSame(1, DB::table('plan_requests')->where('id', $request->id)->count(),
            'a refusal with no reason deleted the request anyway, so the merchant lost their '
            . 'request and nobody can say why');
        $this->assertSame(0, AuditLog::query()->where('action', 'plan_request.rejected')->count());
        $this->assertSame(0, DB::table('store_notifications')
            ->where('type', 'plan_request_declined')->count());
        $this->assertSame((string) $merchant->id, (string) DB::table('plan_requests')
            ->where('id', $request->id)->value('user_id'));
    }

    #[Test]
    public function test_the_merchant_is_told_in_their_own_language_and_reads_the_reason(): void
    {
        /* THE HALF THE AUDIT RECORD CANNOT DO. `audit_logs` is the platform's record and no
           merchant screen reads it, so without this the merchant's request simply vanished.

           THE NOTICE IS WRITTEN IN THE MERCHANT'S OWN LANGUAGE, not in the operator's. The existing
           service translates at WRITE time, which freezes whichever locale the writer happened to
           be in -- and the writer here is the platform operator, who may well be reading English
           while the merchant reads Arabic. `__()`'s third argument is the fix and the test asserts
           the Arabic script rather than the key, because a missing declaration renders as English
           with no error. */
        [$merchant, $plan, $request] = $this->pendingRequest();

        $merchant->default_language = 'ar';
        $merchant->save();
        (new User)->flushCache();

        $this->decide($request->id, 0);

        $notice = DB::table('store_notifications')
            ->where('type', 'plan_request_declined')
            ->where('user_id', $merchant->id)
            ->first();

        $this->assertNotNull($notice, 'the merchant was never told their plan request was declined');

        $this->assertStringContainsString(self::REASON, (string) $notice->message,
            'the notice does not carry the reason, so the merchant knows only that they were '
            . 'refused');
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $notice->title,
            'the notice was written in the operator\'s language rather than the merchant\'s');

        $data = json_decode((string) $notice->data, true);
        $this->assertSame((int) $plan->id, (int) ($data['plan_id'] ?? 0));
        $this->assertSame(self::REASON, $data['reason'] ?? null);
    }

    #[Test]
    public function test_the_notice_names_no_plan_when_the_plan_is_unknown_and_still_carries_the_reason(): void
    {
        /* THE SERVICE'S OTHER BRANCH, DRIVEN DIRECTLY, AND THE REASON IT IS NOT DRIVEN THROUGH THE
           SCREEN IS A MEASUREMENT WORTH KEEPING.

           `StoreNotificationService::planRequestDeclined()` names no plan when it is handed none,
           rather than printing an empty name. Reaching that through the handler would need a
           `plan_requests` row whose `plan_id` names nothing -- and it CANNOT EXIST: `plan_id` is a
           foreign key with `onDelete('cascade')` (2023_12_11_100414), enforced on SQLite as well as
           MySQL, so deleting the plan deletes the request and writing a dangling id is refused by
           the constraint. Both were measured here; the first version of this case did each in turn
           and was red both times, and a mutation aimed at this branch read as CAUGHT by that
           already-failing test, which is the baseline a mutation run has to be read against.

           SO THE BRANCH IS DEFENSIVE, and it is asserted as such: the service is a public seam that
           another caller may hand a null plan, and a defensive branch nothing drives is a branch
           nobody has read. */
        [$merchant] = $this->makeTenant();

        $notice = app(\App\Services\StoreNotificationService::class)
            ->planRequestDeclined(User::find($merchant->id), null, null, self::REASON);

        $this->assertNotNull($notice, 'the service wrote nothing for a merchant with a store');
        $this->assertStringContainsString(self::REASON, (string) $notice->message,
            'the notice carries no reason when the plan is unknown, which is the case most likely '
            . 'to confuse the merchant');
        /* `assertArrayHasKey` AND THEN `assertNull`, not `?? 'not null'`: `??` treats a key
           PRESENT WITH A NULL VALUE as absent, so the shorter spelling asserted the opposite of
           what it read and was red against correct code. */
        $this->assertArrayHasKey('plan_name', $notice->data);
        $this->assertNull($notice->data['plan_name'],
            'the notice named a plan it was not given');
        $this->assertSame('plan_request_declined', (string) $notice->type);
    }

    #[Test]
    public function test_the_notice_names_a_permission_or_no_merchant_can_read_it(): void
    {
        /* AN UNREGISTERED TYPE IS REFUSED BY `MerchantNotificationController`, which fails closed
           -- a notification merchants never see. `Manage Plan` and not `Manage Order`: the content
           is a plan, a period and the platform's reason, and `Manage Plan` is the permission the
           merchant's own subscription screen and the plan list already gate on, so the bell is not
           a way around either. It is also seeded by `Utility::addNewData()`, which matters: a name
           with no row evaluates false for everybody, the tenant owner included. */
        $this->assertSame('Manage Plan',
            \App\Http\Controllers\MerchantNotificationController::TYPE_PERMISSIONS['plan_request_declined'] ?? null,
            'the declined-plan-request notice names no permission, so it is refused on the web and '
            . 'the merchant never reads it');
    }

    #[Test]
    public function test_an_accepted_request_needs_no_reason_and_sends_no_refusal_notice(): void
    {
        /* THE ASYMMETRY IS DELIBERATE: an approval needs no justification, because the merchant
           gets the plan and can see that they have it. Driven with NO request input at all, which
           is also the proof that the required-reason branch is on the reject arm only. */
        [, , $request] = $this->pendingRequest();

        $this->decide($request->id, 1, null);

        $this->assertSame(1, AuditLog::query()->where('action', 'plan_request.accepted')->count());
        $this->assertSame(0, DB::table('store_notifications')
            ->where('type', 'plan_request_declined')->count());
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
