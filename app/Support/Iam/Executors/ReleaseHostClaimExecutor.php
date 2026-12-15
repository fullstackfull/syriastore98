<?php

namespace App\Support\Iam\Executors;

use App\Models\OperatorActionApproval;
use App\Models\User;
use App\Services\HostClaimRelease;
use App\Support\Iam\ApprovedActionExecutor;
use App\Support\Iam\ExecutionOutcome;

/**
 * `IAM-003` — RELEASE OR TRANSFER A STORE'S HOST CLAIM, once a SECOND operator has approved it.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *  WHY THIS IS WIRED RATHER THAN PROPOSED, AND THE ARGUMENT IS THE CONFIG FILE'S OWN
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `config/operator_approvals.php`'s `proposed_actions` holds six dangerous operator actions that
 * are NOT wired, and each one names a substantive obstacle: two are payment decisions the owner
 * reserves (`plan.order.refund`, `plan.bank_transfer.approve`); two go through a door MERCHANTS
 * also use, so governing them would need a narrower action (`user.delete`, `store.delete`); one
 * cannot be replayed from a recorded payload at all because its effect is a change to the
 * requester's own live session (`operator.impersonate`); and one belongs to a family that owns the
 * semantics (`module.disable` / `CTRL-002`).
 *
 * `host_claim.release` HAS NONE OF THOSE SIX OBSTACLES, which is why it is the first entry to go
 * straight to `actions`:
 *
 *   - it moves no money and grants no entitlement;
 *   - its door is operator-only (`platform/host-claims/release`, behind `PlatformOperatorOnly`,
 *     with `SuperAdminHostClaimsController::refuseAnyoneButTheOperator()` repeating the test and
 *     `HostClaimRelease::release()` repeating it again) — no merchant reaches it, so there is no
 *     shared-door problem;
 *   - its effect replays EXACTLY from a recorded payload: the claim's name, the host as a
 *     selector, the reason, and an optional destination store id are the whole of what
 *     `HostClaimRelease::release()` reads besides the actor;
 *   - and no other decision family owns host claims. `D4` already settled WHO may do it
 *     ("operator-only after verifying ownership"); it did not settle whether ONE operator alone
 *     may, which is this mechanism's question and not a new policy.
 *
 * AND IT MEETS BOTH CRITERIA `plan.disable` AND `plan.delete` WERE CHOSEN ON, reading them as the
 * config states them. A release takes a merchant's live custom domain away; a transfer hands it
 * to a DIFFERENT TENANT, who then serves their own storefront at that merchant's address. The
 * setting row is restorable, so the database state is reversible — but the consequence is not:
 * traffic, search placement and the trust attached to the name have already moved, and nothing
 * this application can do puts them back. So it is the irreversible shape of a withdrawal, and it
 * crosses the tenant boundary, which is the one boundary `CLAUDE.md` puts above compatibility.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * THE PRECONDITIONS ARE RE-ASKED AT APPROVAL TIME, AND HERE THAT COSTS NO CODE — which is the
 * reason this executor is thin rather than a sign that it skipped the question.
 * `DeletePlanExecutor` had to re-ask "is anybody subscribed" by hand because
 * `PlanController::destroy()` asks it of the request. `HostClaimRelease::release()` asks ALL of
 * its own preconditions of the DATABASE every time it runs: that the actor is an operator, that
 * the name is a real claim, that the host is non-empty after normalisation, that the reason is
 * non-empty, that some store still holds the host, that a named destination store exists, and
 * that it does not already hold it. An approval granted days ago therefore cannot release a host
 * that has since been given up, nor transfer it to a store that has since been deleted: the
 * service answers `ok => false` with the reason and this records a refusal.
 *
 * THE ACTOR IS THE REQUESTER, NOT THE APPROVER, AND THAT IS DELIBERATE. `release()` takes a
 * `User` and writes it into the `AuditLog` record as who released the claim. The person who
 * decided to release it is the requester, so naming the approver there would misattribute the
 * decision — `CLAUDE.md` records that a wrong audit trail is read as fact. Who APPROVED is
 * recorded too, on this approval row's own `approved_by`, so both facts are kept and neither is
 * invented. A requester who has lost operator status between asking and approval fails
 * `release()`'s own first test, so a demoted operator's pending ask cannot execute — a property
 * worth having and not one this class implements.
 *
 * STRICT PARSING OF A STORED PAYLOAD, for `DeletePlanExecutor`'s stated reason: the row outlives
 * the request that wrote it, and `filter_var` rejects `'5abc'` where MySQL would coerce it to
 * row 5. The host and the reason are read as strings and passed as SELECTORS and as free text —
 * the service normalises the host and looks it up, and the reason is stored and escaped, never
 * interpreted.
 *
 * NOT A SECOND AUTHORIZATION CHECK, for the reason `DeletePlanExecutor` gives: whether the
 * principal may do this at all was settled by the door and by `TwoPersonApproval::approve()`
 * before anything reached here, and re-deriving it from a stored payload would be deriving
 * authorisation from caller-supplied input.
 */
final class ReleaseHostClaimExecutor implements ApprovedActionExecutor
{
    public const REASON_MALFORMED = 'payload_is_not_a_host_claim_release_request';
    public const REASON_REQUESTER_GONE = 'the_requesting_operator_no_longer_exists';
    public const REASON_SERVICE_REFUSED = 'host_claim_release_refused_at_approval_time';

    public static function execute(array $payload, OperatorActionApproval $approval): ExecutionOutcome
    {
        $name = is_string($payload['name'] ?? null) ? $payload['name'] : '';
        $host = is_string($payload['host'] ?? null) ? $payload['host'] : '';
        $reason = is_string($payload['reason'] ?? null) ? $payload['reason'] : '';

        if (! in_array($name, HostClaimRelease::NAMES, true) || $host === '' || trim($reason) === '') {
            return ExecutionOutcome::refused(self::REASON_MALFORMED, [
                'name' => $payload['name'] ?? null,
                'host_was_given' => $host !== '',
                'reason_was_given' => trim($reason) !== '',
            ]);
        }

        $toStoreId = null;

        if (($payload['to_store_id'] ?? null) !== null) {
            $toStoreId = filter_var($payload['to_store_id'], FILTER_VALIDATE_INT);

            if ($toStoreId === false || $toStoreId <= 0) {
                return ExecutionOutcome::refused(self::REASON_MALFORMED, [
                    'to_store_id' => $payload['to_store_id'],
                ]);
            }
        }

        /*
         * THE REQUESTER, FROM THE APPROVAL ROW AND NOT FROM THE PAYLOAD. `requested_by` is written
         * by `TwoPersonApproval::gate()` from the authenticated principal; a `requested_by` taken
         * out of the payload would be a request-supplied actor on an audit trail, which is the
         * forged-signature shape this class's docblock and `SuperAdminHostClaimsController`'s both
         * name.
         */
        $requester = User::find($approval->requested_by);

        if (! $requester instanceof User) {
            return ExecutionOutcome::refused(self::REASON_REQUESTER_GONE, [
                'requested_by' => $approval->requested_by,
            ]);
        }

        $result = HostClaimRelease::release($name, $host, $requester, $reason, $toStoreId);

        if (! ($result['ok'] ?? false)) {
            /*
             * THE SERVICE'S MESSAGE IS CARRIED, and it is safe to: every branch of
             * `HostClaimRelease::no()` is a fixed first-party sentence through `__()`, none of
             * which interpolates the operator's host or reason. `platform/approvals.blade.php`
             * escapes what it prints in any case.
             */
            return ExecutionOutcome::refused(self::REASON_SERVICE_REFUSED, [
                'name' => $name,
                'transfer' => $toStoreId !== null,
                'message' => (string) ($result['message'] ?? ''),
            ]);
        }

        /*
         * THE OUTCOME CARRIES THE CLAIM AND THE AUDIT ROW, NOT THE HOST. Same reasoning as
         * `DeletePlanExecutor`'s "numbers and not the plan's name": the host is operator-supplied
         * free text, the audit id says exactly which release happened, and `HostClaimRelease`
         * already records the host itself on the audit row where it belongs.
         */
        return ExecutionOutcome::performed([
            'name' => $name,
            'transfer' => $toStoreId !== null,
            'to_store_id' => $toStoreId,
            'audit_id' => $result['audit_id'] ?? null,
        ]);
    }
}
