<?php

namespace App\Support\Operator;

use App\Models\KycDocument;
use App\Models\KycVerification;
use App\Models\ModuleReviewRecord;
use App\Models\OperatorActionApproval;
use App\Models\Plan;
use App\Models\PlanRequest;
use App\Models\Store;
use App\Models\SupportAccessGrant;
use App\Models\User;
use App\Support\Iam\TwoPersonApproval;
use App\Support\SupportAccess\SupportAccessQueue;

/**
 * ADM-001 / `J35` — EVERYTHING AWAITING A PLATFORM-OPERATOR DECISION, IN ONE PLACE.
 * =================================================================================================
 *
 * `J35` asked whether the platform dashboard must carry operator decision queues. It was open for
 * nine days and is **DECIDED 2026-12-06** under this session's delegated authority over
 * administrative controls and workflows. The ruling, its alternatives and its costs are recorded in
 * `docs/development/phase-6/PHASE-06-J35-OPERATOR-DECISION-QUEUE.md`, beside the `SAAS-004` ruling.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHAT A SOURCE HAS TO BE TO BE IN HERE, AND THE TWO THAT ARE DELIBERATELY NOT
 * ------------------------------------------------------------------------------------------------
 *
 * A row belongs in this queue when it is an operator decision **by construction** — when the
 * platform operator is the principal who clears it, and no interpretation of a status word is
 * needed to know that. Six sources qualify, each already having its own screen, its own gate and
 * its own recorded decision:
 *
 *   `operator_action`  `operator_action_approvals.state = pending`      -> `platform/approvals`
 *   `support_access`   a grant the operator's own queue calls AWAITING  -> `platform/support-access`
 *   `kyc_record`       `kyc_verifications.status` submitted/in_review   -> `platform/verification`
 *   `kyc_document`     `kyc_documents.status = pending` on such a row   -> `platform/verification`
 *   `plan_request`     every `plan_requests` row (its existence IS the ask) -> `plan-request`
 *   `module_review`    `module_review_records.review_state = pending`   -> `module-review`
 *
 * **`plan_orders.payment_status = 'pending'` IS EXCLUDED, and that exclusion is `J35`'s own
 * measurement rather than a preference.** The entry records that this vocabulary classifies
 * `pending` as *"awaiting the payer OR the operator"*. A queue built on it would send the operator
 * to rows they cannot act on, which is the one failure mode that makes a decision queue worse than
 * no queue: an operator who finds undecidable rows in it stops trusting the whole list. Separating
 * the two populations needs a workflow definition the one-line recovered text does not state, and
 * inventing one is not engineering's to do.
 *
 * **`store_withdrawals.status = 'pending'` IS EXCLUDED, measured here rather than assumed.** It
 * looks like the obvious operator queue and is not: `POST /finance/withdrawals/{id}/approve`
 * carries `finance.permission:` with `StoreFinanceController::WITHDRAWAL_REVIEW_PERMISSIONS`, and
 * `approveWithdrawal()` resolves `financeStoreId()` — it is a decision taken INSIDE the merchant's
 * own store by a principal holding that store's finance permissions. `routes/web.php` says so in
 * terms at that guard: *"finance names 403 for every user including the platform operator."* So a
 * withdrawal awaiting review is a MERCHANT decision, and listing it here would be the same defect
 * as the plan-orders one.
 *
 * ------------------------------------------------------------------------------------------------
 *  READ-AND-ROUTE. THIS CLASS, AND THE SCREEN OVER IT, PERFORM NO DECISION.
 * ------------------------------------------------------------------------------------------------
 *
 * Every item carries `surface_route`, the EXISTING screen where the decision is taken. There is no
 * second executor and no POST route of its own, and that is a design constraint rather than an
 * omission: each existing door already carries its own gate, its own validation, its own recorded
 * actor / timestamp / reason, and its own bilingual refusal. A decide button on this screen would
 * duplicate that validation and could drift from it — and a queue that becomes a second way to
 * perform the underlying action is the parallel system `ADM-002`'s «وإدارته من أنظمته الأصلية»
 * argues against, one requirement over. `OperatorDecisionQueueTest` asserts the absence of a
 * state-changing route under this screen's path, in both directions.
 *
 * ------------------------------------------------------------------------------------------------
 *  EVERY ITEM SAYS ON BEHALF OF WHICH STORE, AND WHERE IT CANNOT, IT SAYS THAT INSTEAD
 * ------------------------------------------------------------------------------------------------
 *
 * `scope` is one of `store` (the decision is about one store, named), `merchant` (it is about a
 * merchant's whole account — a plan covers every store they own, which is the same fact the
 * merchant's own subscription screen states) or `platform` (it is about the platform itself).
 * A missing store is printed as missing; `StoreThreeSixty` takes the same line, for the same
 * reason — the operator is exactly the person who needs to see it.
 *
 * TENANCY. Every read here is cross-tenant BY DESIGN and none of it leans on the global scope,
 * which for this caller is not a filter: `StoreScope::apply()` has a platform-operator bypass,
 * `config('tenancy.null_tenant')` is `'open'`, and the six models read here are absent from
 * `scoped_models` anyway. The gate is the caller's (`PlatformOperatorOnly` on the route AND the
 * handler's own check), not the absence of a predicate.
 *
 * NOTHING IS COUNTED TWICE AND NOTHING IS SUMMED ACROSS SOURCES INTO A SINGLE "WORK" FIGURE
 * beyond `total()`, which is a count of items and is labelled as one.
 */
final class OperatorDecisionQueue
{
    public const OPERATOR_ACTION = 'operator_action';
    public const SUPPORT_ACCESS = 'support_access';
    public const KYC_RECORD = 'kyc_record';
    public const KYC_DOCUMENT = 'kyc_document';
    public const PLAN_REQUEST = 'plan_request';
    public const MODULE_REVIEW = 'module_review';

    /** Declared, so a census can compare the words against the sources in both directions. */
    public const SOURCES = [
        self::OPERATOR_ACTION,
        self::SUPPORT_ACCESS,
        self::KYC_RECORD,
        self::KYC_DOCUMENT,
        self::PLAN_REQUEST,
        self::MODULE_REVIEW,
    ];

    public const SCOPE_STORE = 'store';
    public const SCOPE_MERCHANT = 'merchant';
    public const SCOPE_PLATFORM = 'platform';

    /** How many items are waiting per source. The dashboard's attention block reads this. */
    public static function counts(): array
    {
        $counts = array_fill_keys(self::SOURCES, 0);

        foreach (self::items() as $item) {
            $counts[$item['source']]++;
        }

        return $counts;
    }

    public static function total(): int
    {
        return count(self::items());
    }

    /**
     * Every waiting item, OLDEST FIRST.
     *
     * Oldest first is the order the queue is for: a decision queue sorted newest-first hides the
     * one that has been waiting longest, which is the one a merchant is chasing. An item with no
     * readable timestamp sorts last rather than first, so a null cannot jump the queue.
     *
     * @return list<array<string, mixed>>
     */
    public static function items(): array
    {
        $items = array_merge(
            self::operatorActions(),
            self::supportAccess(),
            self::kycRecords(),
            self::kycDocuments(),
            self::planRequests(),
            self::moduleReviews(),
        );

        usort($items, static function (array $a, array $b): int {
            $left = $a['requested_at'] === null ? PHP_INT_MAX : strtotime((string) $a['requested_at']);
            $right = $b['requested_at'] === null ? PHP_INT_MAX : strtotime((string) $b['requested_at']);

            return $left <=> $right ?: strcmp((string) $a['reference'], (string) $b['reference']);
        });

        return $items;
    }

    /** The source in words. */
    public static function sourceLabel(string $source): string
    {
        return match ($source) {
            self::OPERATOR_ACTION => __('Dangerous operator action'),
            self::SUPPORT_ACCESS => __('Support access to a merchant\'s data'),
            self::KYC_RECORD => __('Merchant verification'),
            self::KYC_DOCUMENT => __('Verification document'),
            self::PLAN_REQUEST => __('Plan request'),
            self::MODULE_REVIEW => __('App or theme review'),
            default => $source,
        };
    }

    /**
     * WHAT EACH OUTCOME DOES, because an operator deciding without knowing the consequence is
     * guessing — and because for three of these six the consequence of the YES is irreversible.
     *
     * @return list<array{outcome: string, consequence: string}>
     */
    public static function outcomes(string $source): array
    {
        return match ($source) {
            self::OPERATOR_ACTION => [
                ['outcome' => __('Approve'), 'consequence' => __('The action runs immediately, by the platform, on the merchant\'s data. Approving IS performing it.')],
                ['outcome' => __('Reject'), 'consequence' => __('Nothing runs. The request is closed with your reason, which the requester reads.')],
            ],
            self::SUPPORT_ACCESS => [
                ['outcome' => __('Approve'), 'consequence' => __('A time-limited grant becomes usable, and a named person can read this store\'s data until it expires.')],
                ['outcome' => __('Decline'), 'consequence' => __('No access is granted and the request is closed.')],
            ],
            self::KYC_RECORD => [
                ['outcome' => __('Verify'), 'consequence' => __('The merchant counts as verified for this authority until the expiry you set.')],
                ['outcome' => __('Reject'), 'consequence' => __('The merchant stays unverified and reads your note. They may submit again.')],
            ],
            self::KYC_DOCUMENT => [
                ['outcome' => __('Accept'), 'consequence' => __('This document stops being outstanding; the verification itself still needs its own decision.')],
                ['outcome' => __('Reject'), 'consequence' => __('The merchant is asked for the document again, with your reason.')],
            ],
            self::PLAN_REQUEST => [
                ['outcome' => __('Accept'), 'consequence' => __('The plan is assigned to the merchant and its limits begin to apply to every store they own.')],
                ['outcome' => __('Decline'), 'consequence' => __('The merchant keeps the plan they have. Nothing is charged either way: this platform takes no payment on acceptance.')],
            ],
            self::MODULE_REVIEW => [
                ['outcome' => __('Approve'), 'consequence' => __('The package becomes installable on this platform. No approved review standard exists yet, so this is your judgement and not a check the platform made.')],
                ['outcome' => __('Reject'), 'consequence' => __('The package stays unavailable and the record keeps your note.')],
            ],
            default => [],
        };
    }

    // --------------------------------------------------------------------------- the six sources

    /** @return list<array<string, mixed>> */
    private static function operatorActions(): array
    {
        $items = [];

        foreach (TwoPersonApproval::pending() as $approval) {
            /* THE PAYLOAD IS NOT TRUSTED FOR A TENANT PREDICATE — it is only read to NAME a store
               the operator is deciding about, and a value that is not a positive integer is
               treated as naming none. Nothing is filtered by it. */
            $payload = is_array($approval->payload) ? $approval->payload : (array) json_decode((string) $approval->payload, true);
            $storeId = filter_var($payload['store_id'] ?? null, FILTER_VALIDATE_INT);
            $storeId = is_int($storeId) && $storeId > 0 ? $storeId : null;

            $items[] = self::item(
                source: self::OPERATOR_ACTION,
                reference: 'operator-action-' . $approval->id,
                asked: __('Permission to run :action', ['action' => (string) $approval->action]),
                detail: __('A second operator must approve this before it runs.'),
                requestedBy: self::userName($approval->requested_by),
                requestedAt: $approval->created_at,
                storeId: $storeId,
                scope: $storeId === null ? self::SCOPE_PLATFORM : self::SCOPE_STORE,
                surfaceRoute: 'platform.approvals.index',
            );
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private static function supportAccess(): array
    {
        $grants = SupportAccessQueue::grants();
        $awaiting = $grants->filter(static fn (SupportAccessGrant $grant) => SupportAccessQueue::isAwaiting($grant));

        $items = [];

        foreach ($awaiting as $grant) {
            /* "AWAITING" IS THE OPERATOR'S OWN QUEUE SCREEN'S PREDICATE, not a second one written
               here. `SupportAccessOperatorController::index()` buckets by exactly this call, so
               this aggregate cannot disagree with the screen it routes to. */
            $progress = SupportAccessQueue::approvalProgress($grant);

            $items[] = self::item(
                source: self::SUPPORT_ACCESS,
                reference: 'support-access-' . $grant->id,
                /* THE GRANT CARRIES `expires_at`, NOT A DURATION — measured on `$fillable`
                   (store_id, merchant_id, grantee_id, kind, scope, reason, requested_by,
                   requested_at, expires_at). So the ask states the SCOPE and the end time, which
                   is what the operator is approving, rather than a minutes figure derived here. */
                asked: __('Access to this store\'s :scope data until :until', [
                    'scope' => (string) $grant->scope,
                    'until' => $grant->expires_at === null ? __('an unrecorded time') : (string) $grant->expires_at,
                ]),
                detail: __(':have of :need approvals so far', ['have' => $progress['have'], 'need' => $progress['need']]),
                requestedBy: self::userName($grant->requested_by),
                requestedAt: $grant->requested_at ?? $grant->created_at,
                storeId: (int) $grant->store_id ?: null,
                scope: self::SCOPE_STORE,
                surfaceRoute: 'platform.support_access.index',
            );
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private static function kycRecords(): array
    {
        $records = KycVerification::query()
            ->whereIn('status', [KycVerification::SUBMITTED, KycVerification::IN_REVIEW])
            ->orderBy('submitted_at')
            ->limit(200)
            ->get();

        $items = [];

        foreach ($records as $record) {
            $items[] = self::item(
                source: self::KYC_RECORD,
                reference: 'kyc-record-' . $record->id,
                asked: __('Verification of this merchant for :authority', ['authority' => (string) $record->authority]),
                detail: null,
                requestedBy: self::userName($record->created_by),
                requestedAt: $record->submitted_at ?? $record->created_at,
                storeId: (int) $record->store_id ?: null,
                scope: self::SCOPE_STORE,
                surfaceRoute: 'kyc.queue',
            );
        }

        return $items;
    }

    /**
     * THE DOCUMENTS ARE A SEPARATE DECISION FROM THE RECORD, because the platform has a separate
     * door for them (`kyc.documents.decide`) and a record can be waiting on one document while
     * every other is accepted. They are scoped to the records the operator can actually see in
     * the queue, so a document hanging off a closed record is not listed as outstanding work.
     *
     * @return list<array<string, mixed>>
     */
    private static function kycDocuments(): array
    {
        $recordIds = KycVerification::query()
            ->whereIn('status', [KycVerification::SUBMITTED, KycVerification::IN_REVIEW])
            ->limit(200)
            ->pluck('store_id', 'id');

        if ($recordIds->isEmpty()) {
            return [];
        }

        $documents = KycDocument::query()
            ->whereIn('kyc_verification_id', $recordIds->keys()->all())
            ->where('status', KycDocument::PENDING)
            ->orderBy('id')
            ->get();

        $items = [];

        foreach ($documents as $document) {
            $items[] = self::item(
                source: self::KYC_DOCUMENT,
                reference: 'kyc-document-' . $document->id,
                asked: __('A :kind document to check', ['kind' => (string) $document->document_kind]),
                detail: __('Part of a verification that is itself still open.'),
                requestedBy: null,
                requestedAt: $document->created_at,
                storeId: (int) ($recordIds[$document->kyc_verification_id] ?? 0) ?: null,
                scope: self::SCOPE_STORE,
                surfaceRoute: 'kyc.queue',
            );
        }

        return $items;
    }

    /**
     * A `plan_requests` ROW HAS NO STATUS COLUMN — ITS EXISTENCE IS THE ASK, measured on the
     * table: (id, user_id, plan_id, duration, created_at, updated_at). So there is no pending
     * predicate to write and none is invented; accepting or declining removes the row.
     *
     * @return list<array<string, mixed>>
     */
    private static function planRequests(): array
    {
        $requests = PlanRequest::query()->orderBy('id')->limit(200)->get();

        if ($requests->isEmpty()) {
            return [];
        }

        $plans = Plan::query()->whereIn('id', $requests->pluck('plan_id')->unique()->all())->pluck('name', 'id');

        $items = [];

        foreach ($requests as $request) {
            $items[] = self::item(
                source: self::PLAN_REQUEST,
                reference: 'plan-request-' . $request->id,
                asked: __('The :plan plan, billed :duration', [
                    'plan' => (string) ($plans[$request->plan_id] ?? __('a plan that no longer exists')),
                    'duration' => (string) $request->duration,
                ]),
                detail: __('A plan covers every store this merchant owns.'),
                requestedBy: self::userName($request->user_id),
                requestedAt: $request->created_at,
                storeId: null,
                scope: self::SCOPE_MERCHANT,
                surfaceRoute: 'plan-request.index',
            );
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private static function moduleReviews(): array
    {
        $records = ModuleReviewRecord::query()
            ->where('review_state', ModuleReviewRecord::STATE_PENDING)
            ->orderBy('id')
            ->limit(200)
            ->get();

        $items = [];

        foreach ($records as $record) {
            $items[] = self::item(
                source: self::MODULE_REVIEW,
                reference: 'module-review-' . $record->id,
                asked: __('Review of :subject', ['subject' => (string) $record->subject]),
                detail: __('Version :version, :provenance', [
                    'version' => (string) ($record->declared_version ?: '—'),
                    'provenance' => (string) $record->provenance,
                ]),
                requestedBy: self::userName($record->uploaded_by),
                requestedAt: $record->created_at,
                storeId: null,
                scope: self::SCOPE_PLATFORM,
                surfaceRoute: 'module.review.index',
            );
        }

        return $items;
    }

    // ------------------------------------------------------------------------------- composition

    /** @return array<string, mixed> */
    private static function item(
        string $source,
        string $reference,
        string $asked,
        ?string $detail,
        ?string $requestedBy,
        mixed $requestedAt,
        ?int $storeId,
        string $scope,
        string $surfaceRoute,
    ): array {
        return [
            'source' => $source,
            'source_label' => self::sourceLabel($source),
            'reference' => $reference,
            'asked' => $asked,
            'detail' => $detail,
            'requested_by' => $requestedBy,
            'requested_at' => $requestedAt === null ? null : (string) $requestedAt,
            'store_id' => $storeId,
            'store_name' => $storeId === null ? null : self::storeName($storeId),
            'scope' => $scope,
            'outcomes' => self::outcomes($source),
            'surface_route' => $surfaceRoute,
        ];
    }

    private static function storeName(int $storeId): ?string
    {
        $store = Store::query()->whereKey($storeId)->first();

        return $store === null ? null : (string) $store->name;
    }

    private static function userName(mixed $id): ?string
    {
        $resolved = filter_var($id, FILTER_VALIDATE_INT);

        if ($resolved === false || $resolved <= 0) {
            return null;
        }

        $user = User::find($resolved);

        if ($user === null) {
            return null;
        }

        return trim((string) $user->name) !== '' ? (string) $user->name : (string) $user->email;
    }
}
