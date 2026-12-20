<?php

namespace App\Support\Analytics;

use App\Models\Order;
use Illuminate\Support\Collection;

/**
 * ANA-002 — THE ONE DEFINITION OF "HOW MANY ORDERS ARE IN EACH STATUS", for one store.
 * =================================================================================================
 *
 * The web panel's order-status report ({@see \App\Http\Controllers\ReportController::showOrderStatusReport()})
 * and the admin-API door ({@see \App\Http\Controllers\Api\OrderStatusAnalyticsApiController}) must not
 * disagree about how many orders a store has in each `delivered_status`. Both call THIS, so there is
 * one aggregation and no second engine — the same discipline `ReturnInspectionQueue` applies to the
 * return worklist and `RefundIntegrityService` to money.
 *
 * READ ONLY, AND NO MONEY. It counts rows by `delivered_status`; it derives no revenue, refund or
 * entitlement. A status is an operational fact, not a figure, so this reader is safe for a surface
 * that must not carry money.
 *
 * TENANCY. The `store_id` predicate is the whole control: `Order` is in no `config/tenancy.php`
 * `scoped_models` list, so nothing else would confine this. The optional period window JOINS that
 * predicate, it never replaces it.
 */
class OrderStatusAnalytics
{
    /**
     * Order counts by `delivered_status` for one store, optionally within an {@see AnalyticsPeriod}
     * window. With `$period === null` it counts all time, exactly as the screen did before a period
     * was opt-in (`ANA-002`/`GAP-221`).
     *
     * The returned `counts` is keyed by the raw integer `delivered_status` — labelling is the
     * caller's, because the web screen translates in the merchant's web locale and the admin app
     * labels with its own status vocabulary (the admin API does not run `SetLocate`).
     *
     * @return array{counts: Collection<int,int>, total: int}
     */
    public static function countsFor(int $storeId, ?AnalyticsPeriod $period): array
    {
        $byStatus = Order::where('store_id', $storeId)
            // The window JOINS the store predicate, it does not replace it.
            ->when($period !== null, fn ($query) => $query->whereBetween('order_date', [$period->from(), $period->to()]))
            ->selectRaw('delivered_status, COUNT(*) as aggregate')
            ->groupBy('delivered_status')
            ->pluck('aggregate', 'delivered_status');

        return [
            'counts' => $byStatus,
            'total' => (int) $byStatus->sum(),
        ];
    }
}
