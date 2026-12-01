<?php

namespace App\Support\SupportAccess;

use App\Models\Store;
use App\Models\SupportAccessApproval;
use App\Models\SupportAccessGrant;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Database\Eloquent\Collection;

/**
 * THE OPERATOR'S SIDE OF `SUPPORT-004`/`SUPPORT-005`: WHAT MAY I SEE, AND WHAT MAY I DECIDE?
 * =================================================================================================
 *
 * `SUPPORT-005`'s own *Next action* in the traceability matrix: *"Still to build: the operator
 * approval screen -- `SupportAccessGrants::decide()` is callable and nothing calls it from a
 * surface."* `SUPPORT-004`'s gap (b) names the same thing from the other end: *"what is still
 * absent is the operator-facing request and approval UI -- which is also why the merchant screen
 * has no 'request access' control, since `request()` admits the store's merchant but nothing would
 * answer such a request."* This class is the predicate half of both.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY A THIRD CLASS, AND NOT `SupportAccessConsent` WITH A FLAG
 * -------------------------------------------------------------------------------------------------
 *
 * `SupportAccessConsent` answers the MERCHANT's question and REFUSES THE PLATFORM OPERATOR BY
 * DESIGN — an operator who could consent on the merchant's behalf would be self-authorising, which
 * is the state `SUPPORT-004` exists to end. This class answers the opposite question for the
 * opposite principal, and refuses the merchant. Two opposite audiences in one class would be one
 * boolean away from admitting the wrong one, which is the shape of the account takeover
 * `UserPolicy::sameTenant()` was rewritten for.
 *
 * `SupportAccessGate` is a third question again — "is there a live authorisation for me to reach
 * this store" — asked on every door hit. It is not consulted here except read-only, through
 * `emergencyIsApproved()`, so the desk shows the same answer the door would give rather than a
 * second computation of it.
 *
 * -------------------------------------------------------------------------------------------------
 *  THIS DESK IS PLATFORM-WIDE, WHICH IS THE OPPOSITE OF EVERY OTHER PREDICATE IN THIS DIRECTORY
 * -------------------------------------------------------------------------------------------------
 *
 * `grants()` adds NO store predicate. That is deliberate and it is the one thing about this file a
 * reviewer should check first, because an unfiltered read is normally the defect.
 *
 * The principal is the platform operator, who HAS no tenant: `User::creatorId()` answers their own
 * id, `getCurrentStore()` FABRICATES store 1 for them (`helper.php`), and `SupportAccessGrant`
 * carries no `StoreScope` for exactly this reason (see the model). An approver confined to one
 * store could not answer a request about any other, so a confinement here would not be a tenancy
 * control — it would be a defect that reads as one. The gate is IDENTITY: `permits()`, asserted
 * from the handler as well as from the route, and
 * `SupportAccessOperatorDeskTest::test_the_desk_shows_grants_against_every_store` pins the breadth
 * so that nobody later reads the absent predicate as an oversight and "fixes" it.
 *
 * `withoutGlobalScopes()` ON THE STORE AND USER READS, for the reason `SupportAccessGrants::request()`
 * gives about its own: neither model carries `StoreScope` today, but if one were added,
 * `getCurrentStore()`'s hardcoded `1` would confine these lookups to store 1 and the operator's
 * desk would silently show one tenant's rows while looking complete.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE VIEW AND THE DOOR ASK THE SAME METHOD
 * -------------------------------------------------------------------------------------------------
 *
 * `isApprovableBy()` draws the control AND is checked before the write. A control drawn for a
 * decision `SupportAccessGrants::decide()` refuses is a button that errors; one withheld for a
 * decision it would accept refuses an operator something they may do. Neither failure is visible in
 * the source of either half — the same reasoning `SupportAccessConsent::isConsentable()` records,
 * and the same reason both are driven directly in both directions.
 *
 * NOTHING HERE READS `config('support_access')`'s run-time switch. `J30` (2026-11-30) is *"Measure
 * first, then enforce."*: the surfaces and the measurement are authorised and the door-level change
 * is not, so this slice adds no code path that behaves as though it were on.
 * `SupportAccessOperatorDeskTest::test_no_new_file_reads_the_enforcement_switch` is a census over
 * the comment-stripped source of this file and the controller.
 */
final class SupportAccessOperatorDesk
{
    /** How many grants the desk reads at once. A desk is a queue, not an archive. */
    public const PAGE = 200;

    private function __construct()
    {
    }

    /**
     * May this principal use the desk at all?
     *
     * `UserPolicy::isOperator()` AND AN `instanceof User` CLAUSE, in that order and both needed.
     * `isOperator()` takes an untyped actor and reads `$actor->type`, and `customers` HAS a `type`
     * column with `'type'` in `Customer::$fillable` — so a `Customer` row typed `super admin`
     * satisfies the string test. That is not hypothetical: it is measured in
     * `PlatformOperatorOnly`'s docblock as the shape that took `PlanController::planDisable` to
     * HTTP 200.
     *
     * NO PERMISSION NAME IS CONSULTED, and that is the correct gate rather than a shortcut.
     * Laratrust runs with `permissions_as_gates => false` and there is no super-admin bypass, so
     * `isAbleTo()` REFUSES the platform operator for any name they have not been granted — a
     * permission gate here would be wrong in both directions at once. The emergency APPROVER may
     * additionally be required to hold one (`emergency.approver_permission`, an owner question),
     * and that is asked in `SupportAccessGate::approverIsEligible()` where the operator limb comes
     * first; it is not asked for merely reading the desk.
     */
    public static function permits(mixed $user): bool
    {
        return $user instanceof User && UserPolicy::isOperator($user);
    }

    /**
     * Every grant on the platform, newest first, or an empty collection for anyone else.
     *
     * HISTORY INCLUDED, as on the merchant's screen and for the same reason: the desk is also the
     * answer to "what has support asked for lately", and a queue showing only undecided rows hides
     * the decisions that were made. The view marks the state rather than dropping the row.
     *
     * AN EMPTY COLLECTION AND NEVER AN UNFILTERED READ for a principal who may not: a caller that
     * forgot `permits()` gets nothing rather than everything. That is the failure direction that
     * matters, and it is asserted rather than assumed.
     *
     * @return Collection<int, SupportAccessGrant>
     */
    public static function grants(mixed $user, int $limit = self::PAGE): Collection
    {
        if (! self::permits($user)) {
            return SupportAccessGrant::query()->whereRaw('1 = 0')->get();
        }

        return SupportAccessGrant::query()
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * May this operator record an approval or a decline on this grant?
     *
     * ONE PREDICATE FOR BOTH DECISIONS, because `SupportAccessGrants::decide()` admits them under
     * identical conditions — an approver who may approve may decline, and a desk that offered only
     * one of the two would be asking a leading question of the person whose dissent is the control.
     *
     * Each clause, and why it is here rather than left to the writer:
     *
     *   EMERGENCY ONLY.      `SUPPORT-005`'s «منفصل». Emergency access is authorised by N operator
     *                        approvals INSTEAD of merchant consent, so an approval control on an
     *                        ordinary grant would collapse the two paths from the operator's side,
     *                        exactly as a forged consent control would have collapsed them from the
     *                        merchant's.
     *   NOT REVOKED.         `revoke()` is final and a decision recorded after it decides nothing.
     *   NOT EXPIRED.         An expired grant is inert; approving one is a trail entry that reads
     *                        like an authorisation and is not.
     *   NOT THE GRANTEE.     The property that makes «موافقات أعلى» mean more than one person.
     *                        `decide()` refuses it and the gate ignores such a row anyway — this
     *                        clause is what stops the desk offering a button that errors.
     *   ELIGIBLE.            `SupportAccessGate::approverIsEligible()`, which asks the operator
     *                        question FIRST and only then the configured permission, because
     *                        `isAbleTo()` refuses the operator outright.
     *   HAS NOT DECIDED.     One decision per approver, enforced here, by `decide()` and by a
     *                        UNIQUE index. Without it one person satisfies any N-approver rule by
     *                        posting N times.
     */
    public static function isApprovableBy(SupportAccessGrant $grant, mixed $user): bool
    {
        if (! self::permits($user)) {
            return false;
        }

        /** @var User $user */
        if (! $grant->isEmergency() || $grant->isRevoked() || $grant->hasExpired()) {
            return false;
        }

        if ((int) $user->id === (int) $grant->grantee_id) {
            return false;
        }

        if (! SupportAccessGate::approverIsEligible($user)) {
            return false;
        }

        return ! SupportAccessApproval::query()
            ->where('grant_id', $grant->id)
            ->where('approver_id', $user->id)
            ->exists();
    }

    /**
     * May this operator end this grant now?
     *
     * ANY OPERATOR, AND AN EXPIRED ONE TOO — `SupportAccessGrants::revoke()`'s own rule, mirrored
     * so the control and the writer agree. An operator finishing early should not have to wait for
     * the expiry, and an already-revoked grant is excluded because the writer refuses a second
     * revocation so the trail cannot show two endings of one decision.
     */
    public static function isEndableBy(SupportAccessGrant $grant, mixed $user): bool
    {
        return self::permits($user) && ! $grant->isRevoked();
    }

    /**
     * Where an emergency request stands: how many said yes, how many said no, how many are needed,
     * and whether the gate counts it as authorised.
     *
     * `live` COMES FROM `SupportAccessGate::emergencyIsApproved()` AND IS NOT RECOMPUTED FROM
     * `approved >= required`. The two are not the same question: the gate discards the grantee's own
     * approval, discards one from a person who is no longer eligible, and treats a single decline as
     * fatal however many approvals sit beside it. A desk that showed `approved >= required` would
     * tell an operator a grant was live when the door would refuse it — and a figure computed twice
     * is a figure that drifts.
     *
     * @return array{approved: int, declined: int, required: int, live: bool}
     */
    public static function approvalSummary(SupportAccessGrant $grant): array
    {
        $decisions = SupportAccessApproval::query()->where('grant_id', $grant->id)->get();

        return [
            'approved' => $decisions
                ->where('decision', SupportAccessApproval::APPROVED)->count(),
            'declined' => $decisions
                ->where('decision', SupportAccessApproval::DECLINED)->count(),
            'required' => max(0, (int) config('support_access.emergency.required_approvals', 2)),
            'live' => $grant->isEmergency()
                && ! $grant->isRevoked()
                && ! $grant->hasExpired()
                && SupportAccessGate::emergencyIsApproved($grant),
        ];
    }

    /**
     * The stores the desk may offer in its request form, as `id => name`.
     *
     * READ WHOLE AND ON PURPOSE: the operator is the one principal for whom a cross-tenant store
     * list is the product rather than a leak, and `StoreThreeSixty::roster()` already reads every
     * store for the same audience on `platform/stores`. `withoutGlobalScopes()` for the reason in
     * the class docblock.
     *
     * @return array<int, string>
     */
    public static function storeChoices(mixed $user): array
    {
        if (! self::permits($user)) {
            return [];
        }

        return Store::withoutGlobalScopes()
            ->orderBy('name')
            ->pluck('name', 'id')
            ->map(static fn ($name): string => (string) $name)
            ->all();
    }

    /**
     * The store name and the merchant's name for each grant the desk is about to render, keyed by
     * grant id.
     *
     * ONE READ FOR THE WHOLE PAGE rather than a lookup inside the loop, which on a 200-row desk is
     * 400 queries. A store or merchant row that is GONE answers null rather than being skipped: the
     * operator is exactly the person who needs to see a grant whose store was deleted, which is the
     * same judgement `StoreThreeSixty::roster()` records for `owner_missing`.
     *
     * @param  Collection<int, SupportAccessGrant>  $grants
     * @return array<int, array{store: ?string, merchant: ?string, grantee: ?string}>
     */
    public static function subjectsFor(Collection $grants): array
    {
        $storeNames = Store::withoutGlobalScopes()
            ->whereIn('id', $grants->pluck('store_id')->filter()->unique()->all())
            ->pluck('name', 'id');

        $userIds = $grants->pluck('merchant_id')
            ->merge($grants->pluck('grantee_id'))
            ->filter()
            ->unique()
            ->all();

        $userNames = $userIds === []
            ? collect()
            : User::withoutGlobalScopes()->whereIn('id', $userIds)->pluck('name', 'id');

        $subjects = [];

        foreach ($grants as $grant) {
            $subjects[(int) $grant->id] = [
                'store' => $storeNames->get((int) $grant->store_id) === null
                    ? null
                    : (string) $storeNames->get((int) $grant->store_id),
                'merchant' => $userNames->get((int) $grant->merchant_id) === null
                    ? null
                    : (string) $userNames->get((int) $grant->merchant_id),
                'grantee' => $userNames->get((int) $grant->grantee_id) === null
                    ? null
                    : (string) $userNames->get((int) $grant->grantee_id),
            ];
        }

        return $subjects;
    }
}
