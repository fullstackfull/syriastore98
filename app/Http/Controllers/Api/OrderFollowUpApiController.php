<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\MerchantPermissions;
use App\Services\OrderFulfilment;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Support\Orders\FulfilmentStage;
use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Orders\OrderFollowUp;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;

/**
 * `ORD-009` — THE "NEEDS FOLLOW-UP" CENTRE ON A PHONE, READ-ONLY.
 * =================================================================================================
 *
 * The merchant web panel has had the follow-up centre since `ORD-009`
 * ({@see \App\Http\Controllers\OrderFollowUpController::index()}): every order waiting on the
 * merchant, grouped by WHY — a return awaiting a decision, an unconfirmed order, a partially-paid
 * order, an order whose status and payment record disagree, one whose status no workflow can read,
 * and one confirmed but not yet picked. The admin API had NO such door, so a merchant away from a
 * desk could not see which orders need a human and what to do about each. This is that door.
 *
 * -------------------------------------------------------------------------------------------------
 * ONE AUTHORITY, READ A SECOND TIME — NO SECOND RULE INVENTED HERE
 * -------------------------------------------------------------------------------------------------
 *
 * Every reason comes back from {@see OrderFollowUp::reasonsFor()}, the SAME authority the web screen
 * renders, and the candidate query is the web twin's own superset ({@see candidates()}). This
 * controller invents no age threshold and reads no free-text payment column — `ORD-009` refuses both
 * fabrications deliberately, and a second reading here would be the drift the project's censuses
 * exist to refuse. The reason HEADINGS and the one-line GUIDANCE are composed server-side through
 * `OrderFollowUp::label()`/`guidance()` (both `__()`), so the app renders the merchant's language
 * without a second copy of the vocabulary; the request locale is set from `?lang=` because the admin
 * API never runs `SetLocate`.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, AND NO MONEY TRAVELS
 * -------------------------------------------------------------------------------------------------
 *
 * The centre is operational: a reason is a fact about `delivered_status`/`return_status`, never an
 * amount. No order total, price or currency is read or emitted — a merchant opens the order itself
 * for the money. This door writes nothing and `fulfilment_stage` is attached to the in-memory model
 * only (never saved), exactly as the web twin does.
 *
 * -------------------------------------------------------------------------------------------------
 * AUTHORIZATION: THREE PRINCIPALS, IN THE ORDER THIS CODEBASE GETS WRONG BY DEFAULT
 * -------------------------------------------------------------------------------------------------
 *
 *   1. THE PLATFORM OPERATOR FIRST — `isAbleTo()` alone refuses them under `permissions_as_gates => false`.
 *   2. THE TENANT OWNER (`creatorId() === id`), the web twin's limb reproduced so the two surfaces
 *      admit the same callers; a self-demoted merchant FAILS it and widens nothing.
 *   3. `Manage Order`, SEEDED — the same ability the web follow-up centre requires, and checked
 *      STORE-SCOPED through `MerchantPermissions::allows($principal, …, $storeId)` exactly as the web
 *      twin's `permits()` does, not the store-unaware `isAbleTo()`. The store is resolved FIRST (see
 *      {@see index()}) so this limb has a store id to scope to; {@see permits()} carries the full
 *      argument for why the distinction is a tenancy control and not a nicety.
 *
 * **`custom.auth` IS NOT THE GATE** (a `Customer`/`DeliveryBoy` token passes it with `auth('web')`
 * null), and **NEVER A 401** — every refusal is HTTP 200 + `status: 0` keyed on `data.outcome`.
 * The store comes from {@see AdminApiStore::forPrincipal()}, never request input; `Order` is in no
 * `scoped_models` list, so the `where('store_id', …)` is the whole tenancy control.
 *
 * @see \App\Http\Controllers\OrderFollowUpController::index()  the web twin this mirrors
 * @see \App\Support\Orders\OrderFollowUp                        the one reason authority
 */
class OrderFollowUpApiController extends Controller
{
    use ApiResponser;

    /** The permission the web follow-up centre requires. Seeded; no new row. */
    public const PERMISSION = 'Manage Order';

    /** The web screen's own page. Oldest first, so the top is the most overdue. */
    private const DEFAULT_PER_PAGE = 25;
    private const MAX_PER_PAGE = 50;

    /**
     * The status values that carry no follow-up reason of their own — the web twin's own list.
     * A `return_status = 1` row is admitted WHATEVER its status (a return is requested on a delivered
     * order), which the superset query handles with a separate `orWhere`.
     *
     * @var list<int>
     */
    private const NO_REASON_STATES = [
        FulfilmentStateMachine::STATE_DELIVERED,
        FulfilmentStateMachine::STATE_CANCELLED,
        FulfilmentStateMachine::STATE_RETURN,
        FulfilmentStateMachine::STATE_PICKED_UP,
        FulfilmentStateMachine::STATE_SHIPPED,
        FulfilmentStateMachine::STATE_PRE_ORDER,
    ];

    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';
    private const OUTCOME_NO_STORE = 'no_store';

    private const REFUSED_NOT_AUTHORISED = 'You do not have permission to view the follow-up centre.';
    private const REFUSED_NO_STORE = 'Choose a store first.';

    /**
     * `GET api/admin/order-follow-up` — every order waiting on this merchant, grouped by why.
     *
     *     page       optional; 1-based, defaults to 1.
     *     per_page   optional; clamped to 1..50, defaults to 25.
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     lang       optional; the language the reason headings, guidance and refusals come back in.
     *
     * READ ONLY.
     */
    public function index(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        // THE STORE IS RESOLVED BEFORE THE PERMISSION CHECK, so that check can be STORE-SCOPED — the
        // web twin's own order (`OrderFollowUpController::resolveStore()` resolves the store, then
        // `permits($user, $storeId)`). Checking the permission first would leave no store id in hand
        // and force the store-UNAWARE `isAbleTo()`, which reads a staff member's grant across EVERY
        // role with no `roles.store_id` predicate — so an employee permissioned in one of a
        // multi-store merchant's shops could read ANOTHER of that merchant's shops. That is the exact
        // intra-tenant widening `MerchantPermissions` (P2-07-13) exists to refuse, and the web screen
        // does refuse it.
        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, self::REFUSED_NO_STORE);
        }

        if (! $this->permits($principal, $storeId)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        $locale = AdminApiStore::locale($request, $principal);
        // The reason headings and guidance are composed through `__()`; the admin API never runs
        // `SetLocate`, so set the locale for this request from the client's own `?lang=`.
        App::setLocale($locale);

        $perPage = AdminApiStore::integer($request->query('per_page')) ?? self::DEFAULT_PER_PAGE;
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $page = max(1, AdminApiStore::integer($request->query('page')) ?? 1);

        $paginator = $this->candidates($storeId)->paginate($perPage, ['*'], 'page', $page);

        $this->attachFulfilmentStages($storeId, $paginator);

        $rows = [];
        $counts = array_fill_keys(OrderFollowUp::REASONS, 0);

        foreach ($paginator as $order) {
            $reasons = OrderFollowUp::reasonsFor($order);

            // The authority rejects what the superset over-admitted: a candidate with no reason is
            // simply not shown, which is what makes the query safe to be a superset.
            if ($reasons === []) {
                continue;
            }

            foreach ($reasons as $reason) {
                $counts[$reason]++;
            }

            $rows[] = [
                'id' => (int) $order->id,
                // The human reference the web screen shows, falling back to the row id.
                'reference' => $this->reference($order),
                'order_date' => $order->order_date !== null ? (string) $order->order_date : null,
                // The raw column verbatim and a machine-readable state key (or null when unreadable),
                // so the app can badge it; NO free-text payment column is normalised here.
                'status' => $order->delivered_status,
                'state' => $this->stateKey($order->delivered_status),
                'fulfilment_stage' => $this->stageOf($order),
                // Each reason with its server-composed heading and one-line next step, in the
                // declared urgency order so the app's grouping and this answer cannot disagree.
                'reasons' => array_map(static fn (string $reason): array => [
                    'key' => $reason,
                    'label' => OrderFollowUp::label($reason),
                    'guidance' => OrderFollowUp::guidance($reason),
                ], $reasons),
            ];
        }

        return $this->success([
            'orders' => $rows,
            // The per-reason counts across THIS PAGE, in urgency order, keyed by the reason key.
            'counts' => $counts,
            // The whole vocabulary in urgency order, so the app can lay out groups without hard-coding
            // the order or the set.
            'reasons' => OrderFollowUp::REASONS,
            'fulfilment_available' => OrderFulfilment::available(),
            'store_id' => $storeId,
            'locale' => $locale,
            'page' => $paginator->currentPage(),
            'per_page' => $perPage,
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
        ], 'follow_up');
    }

    // =============================================================================================

    /**
     * Operator, then the tenant owner, then the seeded permission SCOPED TO THIS STORE — the web
     * twin's `permits()` reproduced so the two surfaces admit the same callers.
     *
     * The third limb is `MerchantPermissions::allows()` and NOT `isAbleTo()`: Laratrust teams are
     * off, so `isAbleTo()` reads the grant across every one of the principal's roles with no
     * `roles.store_id` predicate, while `allows()` filters to the merchant-global (null-store) role
     * plus roles whose `store_id` is THIS store. A staff member permissioned only in another of the
     * same merchant's stores therefore passes `isAbleTo()` and is refused here — which is the control
     * `MerchantPermissions` (P2-07-13) exists to enforce and the web screen enforces.
     */
    private function permits(User $principal, int $storeId): bool
    {
        if (UserPolicy::isOperator($principal)) {
            return true;
        }

        // `creatorId()` returns `$this->id` for a type-admin/super-admin principal, so this is "the
        // root of their own tenant", not a second operator check.
        if ((int) $principal->creatorId() === (int) $principal->id) {
            return true;
        }

        return MerchantPermissions::allows($principal, self::PERMISSION, $storeId);
    }

    /**
     * THE SUPERSET QUERY, the web twin's own. Oldest first. `whereNull` sits beside `whereNotIn`
     * because SQL `NOT IN` is UNKNOWN for a NULL operand, and `FulfilmentStateMachine::stateOf(null)`
     * is PENDING — so a NULL status needs a human and the `whereNotIn` alone would have dropped it.
     */
    private function candidates(int $storeId)
    {
        return Order::where('store_id', $storeId)
            ->where(function ($query) {
                $query
                    ->where('return_status', OrderFollowUp::RETURN_REQUEST_PENDING)
                    ->orWhereNull('delivered_status')
                    ->orWhereNotIn('delivered_status', self::NO_REASON_STATES);
            })
            ->orderByRaw('order_date is null desc')
            ->orderBy('order_date')
            ->orderBy('id');
    }

    /**
     * Attach each row's `ORD-008` fulfilment stage in ONE query for the whole page, exactly as the
     * web twin does. `fulfilment_stage` is NOT a column; setting it marks the model dirty, which is
     * safe only because this door saves nothing. When the table is unavailable the attribute is left
     * UNSET, which `reasonsFor()` reads as "not supplied" and raises no reason — degrading to silence
     * rather than to "every confirmed order needs attention".
     *
     * @param  iterable<object>  $orders
     */
    private function attachFulfilmentStages(int $storeId, $orders): void
    {
        if (! OrderFulfilment::available()) {
            return;
        }

        $ids = [];
        foreach ($orders as $order) {
            $ids[] = $order->id;
        }

        $stages = (new OrderFulfilment)->stagesFor($storeId, $ids);

        foreach ($orders as $order) {
            $order->fulfilment_stage = $stages[(int) $order->id] ?? FulfilmentStage::NOT_STARTED;
        }
    }

    /** The human reference the web screen prints: `product_order_id`, else the row id. */
    private function reference(object $order): string
    {
        $ref = trim((string) ($order->product_order_id ?? ''));

        return $ref !== '' ? $ref : (string) $order->id;
    }

    /** The fulfilment stage attached for this page, or null when the dimension is unavailable. */
    private function stageOf(object $order): ?string
    {
        return isset($order->fulfilment_stage) ? (string) $order->fulfilment_stage : null;
    }

    /**
     * A machine-readable state key, or null when the raw column holds a value the state machine
     * cannot name (the literal `-` the storefront writes, or anything outside the nine). The null is
     * itself meaningful — it is exactly the `STATE_UNREADABLE` reason — so it is reported, not hidden.
     */
    private function stateKey($raw): ?int
    {
        $state = FulfilmentStateMachine::stateOf($raw);

        return $state === null ? null : (int) $state;
    }

    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
