<?php

namespace Tests\Feature\Security;

use App\Models\AuditLog;
use App\Models\OperatorActionApproval;
use App\Models\Setting;
use App\Models\Store;
use App\Services\HostClaimRelease;
use App\Support\Iam\Executors\ReleaseHostClaimExecutor;
use App\Support\Iam\TwoPersonApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

/**
 * `IAM-003` — THE THIRD GOVERNED ACTION: RELEASING OR TRANSFERRING A STORE'S HOST CLAIM.
 *
 * Recovered decision text (`docs/development/master-plan/DECISION-ID-REGISTER.md:239`):
 * *"موافقات ثنائية للإجراءات الخطرة."* — two-person approval for dangerous actions.
 *
 * `ReleaseHostClaimExecutor`'s docblock carries the argument for wiring this rather than proposing
 * it: it is the first candidate in `config/operator_approvals.php` with none of the six obstacles
 * that keep the six `proposed_actions` entries unwired. This file is the evidence that the wiring
 * works in BOTH modes, and the reason each case keys on the REFUSAL REASON rather than on "nothing
 * happened" is CLAUDE.md's: a stale row, a missing executor, a non-operator and a crash all
 * produce "the host is still held".
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  THE CASE THIS FILE EXISTS FOR, AND IT IS A HAZARD OF WIRING A GATE RATHER THAN OF THIS ACTION
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `RequiresTwoPersonApproval` runs in the `web` GROUP, so it runs BEFORE the handler and therefore
 * before `SuperAdminHostClaimsController::release()`'s `$request->validate()`. When enforcement
 * holds a request, the effect is produced later by the executor calling `HostClaimRelease::release()`
 * DIRECTLY — the handler never runs, and neither does any rule in its `validate()` call.
 *
 * `D4`'s **`verified_ownership`** attestation ("operator-only AFTER VERIFYING OWNERSHIP", the one
 * thing the platform cannot verify for the operator) is required by that `validate()` call and by
 * NOTHING else: the service does not ask for it and the executor does not either. So wiring the
 * gate naively would have ADDED a second approver and SILENTLY REMOVED the attestation — a control
 * weakened by the change meant to strengthen it, and invisible to every existing test, because
 * `HostClaimControlProofTest`'s attestation case runs with enforcement OFF where the handler still
 * runs. `RequiresTwoPersonApproval::hostClaimReleasePayload()` carries the rules the service does
 * not repeat, and `test_an_unattested_release_is_refused_with_enforcement_on_and_records_nothing`
 * is the only thing that proves it.
 */
class OperatorHostClaimReleaseApprovalTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const HOST = 'acme-claims.test';

    #[Test]
    public function test_premise_the_action_is_wired_and_its_door_and_executor_resolve(): void
    {
        $this->enforce();

        $this->assertTrue(TwoPersonApproval::governs('host_claim.release'),
            'the action is not wired, so every case below would pass through ungoverned.');
        $this->assertSame(
            ReleaseHostClaimExecutor::class,
            TwoPersonApproval::executorFor('host_claim.release'),
            'the config names a different executor, so an approval would perform something else.'
        );
        $this->assertNotSame('', TwoPersonApproval::labelFor('host_claim.release'),
            'the approvals queue would show a person a blank row.');
    }

    /**
     * THE SHIPPED DEFAULT STILL RELEASES IMMEDIATELY. `operator_approvals.enforced` is false on a
     * stock install by an owner decision, so this file must not be able to start refusing operator
     * actions on an upgrade — the same premise `plan.disable` and `plan.delete` each carry.
     */
    #[Test]
    public function test_the_shipped_default_releases_immediately(): void
    {
        [$store] = $this->heldHost();
        $operator = $this->makePlatformAdmin();

        $this->assertFalse(TwoPersonApproval::governs('host_claim.release'),
            'premise: enforcement is off on a stock install.');

        $decision = TwoPersonApproval::gate('host_claim.release', $this->payload(), $operator);

        $this->assertFalse($decision->isAwaitingApproval(),
            'the shipped default recorded an approval, so it is not a no-op.');
        $this->assertSame(0, OperatorActionApproval::query()->count(),
            'the shipped default wrote an approvals row.');
        $this->assertTrue($this->hostIsHeldBy($store), 'premise: the gate itself releases nothing.');
    }

    #[Test]
    public function test_one_operator_alone_cannot_release_when_enforcement_is_on(): void
    {
        $this->enforce();
        [$store] = $this->heldHost();
        $operator = $this->makePlatformAdmin();

        $row = $this->requestRelease($operator);

        $this->assertTrue($this->hostIsHeldBy($store),
            'one operator released a store\'s host alone with enforcement on.');
        $this->assertSame(OperatorActionApproval::STATE_PENDING, $row->fresh()->state);
        $this->assertSame(0, $this->releaseTrailCount(),
            'the audit trail records a release that did not happen.');
    }

    #[Test]
    public function test_a_different_operator_approving_releases_the_host(): void
    {
        $this->enforce();
        [$store] = $this->heldHost();
        $requester = $this->makePlatformAdmin();
        $approver = $this->makePlatformAdmin();

        $row = $this->requestRelease($requester);

        $this->assertTrue($this->hostIsHeldBy($store), 'premise: the ask alone changed nothing.');
        $this->assertNotSame((int) $requester->id, (int) $approver->id, 'premise: two different people.');

        $result = TwoPersonApproval::approve($row, $approver);

        $this->assertTrue($result->accepted, 'the approval was refused: ' . $result->reason);
        $this->assertTrue($result->effectExists(), 'the approval did not produce the effect.');
        $this->assertFalse($this->hostIsHeldBy($store), 'the approved release did not free the host.');

        $fresh = $row->fresh();
        $this->assertSame(OperatorActionApproval::STATE_EXECUTED, $fresh->state);
        $this->assertSame((int) $approver->id, (int) $fresh->approved_by);
        $this->assertSame('domains', $fresh->outcome['name'] ?? null);
        $this->assertFalse($fresh->outcome['transfer'] ?? true,
            'a release with no destination was recorded as a transfer.');
    }

    #[Test]
    public function test_the_requester_cannot_approve_their_own_release(): void
    {
        $this->enforce();
        [$store] = $this->heldHost();
        $requester = $this->makePlatformAdmin();

        $row = $this->requestRelease($requester);

        $result = TwoPersonApproval::approve($row, $requester);

        $this->assertFalse($result->accepted);
        $this->assertSame(
            TwoPersonApproval::REASON_SELF_APPROVAL,
            $result->reason,
            'the refusal came from a different rule than self-approval, and four unrelated causes '
            . 'all look like "the host is still held".'
        );
        $this->assertTrue($this->hostIsHeldBy($store));
    }

    /**
     * THE ONE THIS FILE EXISTS FOR — see the class docblock. With enforcement ON the handler never
     * runs, so `D4`'s attestation has to be enforced by the door or it is enforced by nothing.
     */
    #[Test]
    public function test_an_unattested_release_is_refused_with_enforcement_on_and_records_nothing(): void
    {
        $this->enforce();
        [$store] = $this->heldHost();
        $operator = $this->makePlatformAdmin();
        $this->satisfyUpdaterGate();

        $response = $this->actingAs($operator, 'web')->post(route('platform.host-claims.release'), [
            'name' => 'domains',
            'host' => self::HOST,
            'reason' => 'A reason that is long enough.',
            // no `verified_ownership`
        ]);

        $this->assertNotSame(401, $response->getStatusCode(), 'A 401 force-logs-out the Flutter app.');
        $this->assertTrue($this->hostIsHeldBy($store), 'an un-attested release took the host.');
        $this->assertSame(0, OperatorActionApproval::query()->count(),
            'the ask was RECORDED, so a second operator could approve a release that was never '
            . 'attested — the attestation would have been removed by the gate that was added to '
            . 'require a second approver.');
        $this->assertSame(0, $this->releaseTrailCount());
    }

    /**
     * AND THE SAME FOR THE RULES THE SERVICE DOES NOT REPEAT. `HostClaimRelease::release()` rejects
     * an EMPTY reason; `min:4` is the handler's, so with enforcement on it is the door's.
     */
    #[Test]
    public function test_a_reason_the_handler_would_reject_is_not_recorded_for_approval(): void
    {
        $this->enforce();
        [$store] = $this->heldHost();
        $operator = $this->makePlatformAdmin();
        $this->satisfyUpdaterGate();

        $response = $this->actingAs($operator, 'web')->post(route('platform.host-claims.release'), [
            'name' => 'domains',
            'host' => self::HOST,
            'reason' => 'no',
            'verified_ownership' => '1',
        ]);

        $this->assertNotSame(401, $response->getStatusCode(), 'A 401 force-logs-out the Flutter app.');
        $this->assertSame(0, OperatorActionApproval::query()->count(),
            'a reason the handler rejects was recorded as a pending ask, so approving it would '
            . 'write that reason onto the audit trail the decision requires a reason FOR.');
        $this->assertTrue($this->hostIsHeldBy($store));
    }

    /**
     * THE PRECONDITIONS ARE RE-ASKED AT APPROVAL TIME. An approval granted days after the ask must
     * not release a host the store has since given up — the executor relies on
     * `HostClaimRelease::release()` asking the database every time, and this is that claim driven
     * rather than asserted in a comment.
     */
    #[Test]
    public function test_an_approval_refuses_when_the_host_is_no_longer_held(): void
    {
        $this->enforce();
        [$store] = $this->heldHost();
        $requester = $this->makePlatformAdmin();
        $approver = $this->makePlatformAdmin();

        $row = $this->requestRelease($requester);

        // The merchant gives the host up between the ask and the approval.
        Setting::query()->where('store_id', $store->id)->where('name', 'domains')->delete();

        $result = TwoPersonApproval::approve($row, $approver);

        $this->assertTrue($result->accepted, 'the approval itself should be accepted: ' . $result->reason);
        $this->assertFalse($result->effectExists(),
            'the executor reported an effect against a host nobody holds.');
        $this->assertSame(
            ReleaseHostClaimExecutor::REASON_SERVICE_REFUSED,
            $row->fresh()->refusal_reason,
            'the refusal came from a different rule, so this case does not prove the preconditions '
            . 'are re-asked.'
        );
        $this->assertSame(0, $this->releaseTrailCount());
    }

    #[Test]
    public function test_the_executor_refuses_a_payload_it_cannot_read(): void
    {
        $this->enforce();
        [$store] = $this->heldHost();
        $requester = $this->makePlatformAdmin();
        $approver = $this->makePlatformAdmin();

        $row = $this->requestRelease($requester);

        /*
         * A STORED PAYLOAD IS DATA AND THE ROW OUTLIVES THE REQUEST THAT WROTE IT, so the executor
         * parses it again rather than trusting the door. Written straight to the table because
         * that is the shape being defended against.
         */
        DB::table('operator_action_approvals')->where('id', $row->id)
            ->update(['payload' => json_encode(['name' => 'not_a_claim', 'host' => self::HOST, 'reason' => 'ok then'])]);

        $result = TwoPersonApproval::approve($row->fresh(), $approver);

        $this->assertFalse($result->effectExists());
        $this->assertSame(
            ReleaseHostClaimExecutor::REASON_MALFORMED,
            $row->fresh()->refusal_reason,
            'an unreadable payload was refused for some other reason, so the strict parse is not '
            . 'what stopped it.'
        );
        $this->assertTrue($this->hostIsHeldBy($store));
    }

    /**
     * THE TRAIL NAMES THE REQUESTER, NOT THE APPROVER, and this is the case that pins it: the
     * person who DECIDED to release the claim is the one who asked. CLAUDE.md records that a wrong
     * audit trail is read as fact, and who approved is kept separately on the approval row.
     */
    #[Test]
    public function test_the_audit_trail_names_the_requesting_operator_and_the_row_names_the_approver(): void
    {
        $this->enforce();
        $this->heldHost();
        $requester = $this->makePlatformAdmin();
        $approver = $this->makePlatformAdmin();

        $row = $this->requestRelease($requester);
        TwoPersonApproval::approve($row, $approver);

        $trail = AuditLog::query()
            ->whereIn('action', [HostClaimRelease::ACTION_RELEASED, HostClaimRelease::ACTION_TRANSFERRED])
            ->orderByDesc('id')->first();

        $this->assertNotNull($trail, 'the approved release wrote no audit record.');
        $this->assertSame((int) $requester->id, (int) $trail->user_id,
            'the trail names the approver as the person who released the claim, which misattributes '
            . 'the decision to whoever happened to be the second operator.');
        $this->assertSame((int) $approver->id, (int) $row->fresh()->approved_by,
            'who approved is not recorded anywhere, so only one of the two facts survives.');
    }

    #[Test]
    public function test_a_merchant_is_still_refused_and_records_no_ask(): void
    {
        $this->enforce();
        [$store] = $this->heldHost();
        $merchant = $this->makeMerchant();
        $this->satisfyUpdaterGate();

        $response = $this->actingAs($merchant, 'web')->post(route('platform.host-claims.release'), [
            'name' => 'domains',
            'host' => self::HOST,
            'reason' => 'I would like it please.',
            'verified_ownership' => '1',
        ]);

        /*
         * KEYED ON THE REASON AND NOT THE STATUS, which is the convention
         * `OperatorPlanDeletionApprovalTest::test_a_merchant_is_refused_with_the_handlers_own_message_and_nothing_is_recorded`
         * already follows for the same middleware, and CLAUDE.md's rule.
         *
         * AND THE SHAPE OF THE REFUSAL DOES MOVE WHEN ENFORCEMENT IS ON, which is worth writing
         * down rather than hiding behind a reason-keyed assertion. `RequiresTwoPersonApproval` is
         * GROUP middleware, so it runs before the route's own `PlatformOperatorOnly`: unwired, or
         * with enforcement off, a merchant at this door gets `abort(403)` from that gate; wired and
         * enforced, they get this middleware's 302 carrying `Permission denied.` instead. The
         * reason reaching the person is the same and nothing is performed or recorded either way.
         * It is noted because 403 -> 302 at a security door is exactly the kind of change a client
         * notices — and nothing here does, because this is a web operator screen and the Flutter
         * app never calls it (`routes/api.php` declares no host-claim route; grepped).
         */
        $this->assertSame('Permission denied.', session('error'),
            'a merchant was refused for some other reason than permission, so this case does not '
            . 'prove the gate refuses a non-operator principal.');
        $this->assertNull(session('success'));
        $this->assertSame(0, OperatorActionApproval::query()->count(),
            'a merchant\'s request was recorded as a pending operator ask, which would let a '
            . 'merchant put the release of a host claim in front of an operator to approve.');
        $this->assertTrue($this->hostIsHeldBy($store));
        $this->assertSame(0, $this->releaseTrailCount());
    }

    // ────────────────────────────────────────────────────────────────────────────────────────
    //  FIXTURES
    // ────────────────────────────────────────────────────────────────────────────────────────

    private function enforce(): void
    {
        config(['operator_approvals.enforced' => true]);

        $this->assertTrue(TwoPersonApproval::governs('host_claim.release'), 'premise: the gate is on.');
    }

    /**
     * A STORE THAT HOLDS THE HOST. Through Eloquent and not `DB::table()`: `Setting` routes every
     * write through `booted()` (that is `P1-SEC-29`'s claim guard), and CLAUDE.md records raw
     * writes leaving later Eloquent reads serving a pre-write row — the service reads the row back
     * with `Setting::query()->find()` to name the audit subject.
     *
     * @return array{0: Store}
     */
    private function heldHost(string $host = self::HOST): array
    {
        $owner = $this->makeMerchant();
        $store = $this->makeStore($owner);

        Setting::create([
            'name' => 'domains',
            'value' => $host,
            'store_id' => $store->id,
            'created_by' => $owner->id,
        ]);

        $this->assertTrue($this->hostIsHeldBy($store), 'premise: the fixture store does not hold the host.');

        return [$store];
    }

    /** @return array<string, mixed> */
    private function payload(?int $toStoreId = null): array
    {
        return [
            'name' => 'domains',
            'host' => self::HOST,
            'reason' => 'The merchant asked us to release it.',
            'to_store_id' => $toStoreId,
        ];
    }

    private function requestRelease($operator): OperatorActionApproval
    {
        $decision = TwoPersonApproval::gate('host_claim.release', $this->payload(), $operator);

        $this->assertTrue($decision->isAwaitingApproval(), 'the gate did not record the ask: ' . $decision->reason);

        return $decision->approval;
    }

    /** Read past the model cache, and past the global scope, deliberately. */
    private function hostIsHeldBy(Store $store): bool
    {
        return DB::table('settings')
            ->where('name', 'domains')
            ->where('store_id', $store->id)
            ->where('value', self::HOST)
            ->exists();
    }

    private function releaseTrailCount(): int
    {
        return AuditLog::query()
            ->whereIn('action', [HostClaimRelease::ACTION_RELEASED, HostClaimRelease::ACTION_TRANSFERRED])
            ->count();
    }
}
