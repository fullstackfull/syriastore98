<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\OrderPickListController;
use App\Models\User;
use App\Services\ReportAccess;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\OrderStatusAnalytics;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `ANA-002` — HOW MANY ORDERS ARE IN EACH STATUS, ON A PHONE. ONE STORE, NO MONEY.
 * =================================================================================================
 *
 * The merchant web panel has had the order-status report since `ANA-002`
 * ({@see \App\Http\Controllers\ReportController::showOrderStatusReport()}) — a count of the store's
 * orders by `delivered_status`, optionally within a period. The admin API had NO door and the admin
 * app NO screen. This is that door, and it reuses the web screen's own aggregation entirely
 * ({@see OrderStatusAnalytics::countsFor()}): the two surfaces call ONE reader, so the panel and the
 * phone cannot disagree about the count.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DATA, NOT THE DOCUMENT — AND NO MONEY TRAVELS ON IT
 * -------------------------------------------------------------------------------------------------
 *
 * A status is an operational fact, not a figure. This door counts rows by status and echoes the
 * window; it derives no revenue, refund or entitlement. `RefundIntegrityService` owns every money
 * question (`ARCH-002`), and a status count touches none of it. So this surface is safe for a client
 * that must carry no money, by the construction of the reader it calls.
 *
 * THE STATUS VALUES ARE RAW, AND LABELLING IS THE CLIENT'S. The web twin translates the nine status
 * values into the merchant's *web* locale; the admin app has its own status vocabulary and does not
 * run `SetLocate`. So this returns the integer `delivered_status` values and their counts, never
 * words — the app maps them, exactly as it already maps order statuses elsewhere. The out-of-range
 * bucket the web twin shows as "Other" travels as status {@see self::STATUS_OTHER} (`-1`), present
 * only when it is non-zero, so a healthy store carries no empty bucket but nothing is ever dropped.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION, LIMB FOR LIMB FROM THE WEB TWIN
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **THE SAME PREDICATE THE WEB TWIN USES, NOT A SUBSET OF IT.** The door calls
 *      {@see ReportAccess::permits()} — the one predicate `ReportPermission` has enforced for the
 *      web report since P1-SEC-09 — so the phone and the browser answer "may you read this report"
 *      identically. Its three limbs, in order: the platform OPERATOR
 *      (`permissions_as_gates => false`, so `isAbleTo()` alone refuses the one principal who reads
 *      every store), THEN the tenant OWNER (`creatorId() === id`, because a merchant whose seeded
 *      `admin` role predates a permission name would otherwise be locked out of their OWN report),
 *      THEN the named permission `Manage Order Reports` — the SAME name the web twin requires
 *      (`ReportPermission`'s `ORDERS` action, not the general `Manage Reports`). Re-implementing a
 *      two-limb subset here would have refused a legacy tenant owner the web admits; delegating to
 *      the one predicate is the rule this codebase records (`OtpIntegrationController`'s own
 *      docblock: not delegating to the shared predicate was the mistake).
 *   2. **THEN THE STORE, FROM THE PRINCIPAL AND NEVER FROM THE REQUEST.** {@see AdminApiStore::forPrincipal()}
 *      resolves the merchant's own store (and, for an operator, only a store the operator selected —
 *      never store 1 by a literal). `Order` carries no `StoreScope` and is in no `scoped_models`
 *      list, so the reader's `store_id` predicate is the WHOLE tenancy control; a predicate built
 *      from caller-supplied input would not be a tenant check.
 *
 * **`custom.auth` IS NOT THE GATE.** It logs a token's owner into the guard matching the tokenable
 * class, so a `Customer`'s and a `DeliveryBoy`'s token both PASS it while `auth('web')` stays null —
 * all three kinds are driven by `Tests\Feature\Commerce\OrderStatusAnalyticsApiDoorTest`.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, OPT-IN PERIOD, AND EVERY REFUSAL IS HTTP 200 + `status: 0`
 * -------------------------------------------------------------------------------------------------
 *
 * It writes nothing. The period is OPT-IN: with no `ss_period` in the query the door counts all time,
 * exactly as the screen does ({@see AnalyticsPeriod::DEFAULT} would silently narrow every reader to
 * the last 30 days, so it is applied only when asked for). **NEVER A 401 ON ANY PATH** — the shipped
 * app force-clears its session on one. Refusal sentences are the pick-list web twin's own order-read
 * refusals, translated into the merchant's language via {@see StockHoldPayload::phraseFor()} with
 * {@see AdminApiStore::locale()}.
 *
 * @see \App\Http\Controllers\ReportController::showOrderStatusReport()  the web twin this mirrors
 * @see \App\Support\Analytics\OrderStatusAnalytics                       the one reader both doors call
 */
class OrderStatusAnalyticsApiController extends Controller
{
    use ApiResponser;

    /** The permission the web twin's report requires (`ReportPermission` `ORDERS` action). No new name. */
    public const PERMISSION = 'Manage Order Reports';

    /** The out-of-range bucket the web twin shows as "Other"; `-1` because no real status is negative. */
    public const STATUS_OTHER = -1;

    /** A caller who is not an authorised merchant/operator for this store. */
    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';

    /** An operator who has selected no store, or a principal that resolves to none. */
    private const OUTCOME_NO_STORE = 'no_store';

    /** The nine known order statuses, in the web twin's display order ({@see HomeController}). */
    private const KNOWN_STATUSES = [
        HomeController::ORDER_STATUS_PENDING,
        HomeController::ORDER_STATUS_DELIVERED,
        HomeController::ORDER_STATUS_CANCEL,
        HomeController::ORDER_STATUS_RETURN,
        HomeController::ORDER_STATUS_CONFIRMED,
        HomeController::ORDER_STATUS_PICKED_UP,
        HomeController::ORDER_STATUS_SHIPPED,
        HomeController::ORDER_STATUS_PARTIALLY_PAID,
        HomeController::ORDER_STATUS_PRE_ORDER,
    ];

    /**
     * `GET api/admin/order-status-report` — the store's order count by status.
     *
     *     ss_period   optional; an {@see AnalyticsPeriod} key (e.g. `last_30_days`, `this_month`,
     *                 `custom` with `ss_from`/`ss_to`). ABSENT means all time, not a 30-day default.
     *     store_id    optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     lang        optional; the language the refusal sentences come back in.
     *
     * READ ONLY.
     */
    public function index(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        /* The web twin's own predicate, as a boolean — operator, then tenant owner, then
           `Manage Order Reports`. A `Customer`/`DeliveryBoy` token never reaches here (it is not a
           `User` on the `web` guard), so the `?User` contract of `permits()` is honoured. */
        if (! ReportAccess::permits($principal, self::PERMISSION)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, OrderPickListController::REFUSED_NO_STORE);
        }

        /*
         * OPT-IN PERIOD. Only a request that CARRIES `ss_period` narrows the window; otherwise all
         * time. `AnalyticsPeriod::fromRequest([])` would fall through to `last_30_days`, so resolving
         * it unconditionally would answer a different question under the same figure — the exact trap
         * the web twin's docblock records for `GAP-221`.
         */
        $period = $request->query(AnalyticsPeriod::KEY_PERIOD) !== null
            ? AnalyticsPeriod::fromRequest($request->query())
            : null;

        $aggregate = OrderStatusAnalytics::countsFor($storeId, $period);
        $byStatus = $aggregate['counts'];

        $counts = [];
        $accounted = 0;
        foreach (self::KNOWN_STATUSES as $value) {
            $count = (int) ($byStatus[$value] ?? 0);
            $counts[] = ['status' => $value, 'count' => $count];
            $accounted += $count;
        }

        $total = $aggregate['total'];
        if ($total > $accounted) {
            // Never silently dropped; present only when non-zero.
            $counts[] = ['status' => self::STATUS_OTHER, 'count' => $total - $accounted];
        }

        return $this->success([
            'counts' => $counts,
            'total' => $total,
            'period' => [
                'key' => $period === null ? '' : $period->key(),
                'from' => $period === null ? '' : $period->from()->toDateString(),
                'to' => $period === null ? '' : $period->to()->toDateString(),
                'all_time' => $period === null,
                // Whether the requested span exceeded the clamp, as a fact the client can surface
                // without parsing prose. The web twin shows the note; the app decides how to say it.
                'clamped' => $period !== null && $period->clampNote() !== null,
            ],
        ], 'order_status_report');
    }

    /**
     * A refusal naming its reason in a field as well as in a sentence — a client must not branch on
     * translated prose. The phrase is the pick-list web twin's own generic order-read refusal,
     * translated into the reader's locale. A non-`User` principal is passed as null so no locale is
     * read from it.
     */
    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
