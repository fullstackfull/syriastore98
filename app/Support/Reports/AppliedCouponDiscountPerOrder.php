<?php

namespace App\Support\Reports;

use Illuminate\Support\Facades\DB;

/**
 * `P04-P2-03` / `P4-F120` — THE AUTHORITATIVE APPLIED COUPON DISCOUNT, PER ORDER, FOR A REPORT THAT
 * LOOPS OVER HYDRATED ORDERS.
 * =================================================================================================
 *
 * OWNER RULING (`P04-P2-03`, on `P4-F118`/`P4-F120`), verbatim in two parts:
 *
 *   1. *"Actual server-calculated monetary discounts are authoritative across orders, reports and
 *      customer-facing surfaces."*
 *   2. *"Preserve legacy API compatibility and historical records."*
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS ANSWERS, AND WHY IT IS A PER-ORDER FIGURE RATHER THAN A WINDOW TOTAL
 * -------------------------------------------------------------------------------------------------
 * `/analytics`' `Coupon discounts given` is {@see \App\Support\Metrics\CouponRedemption}, which sums
 * `COALESCE(order_coupon_details.applied_discount_amount, order_coupon_details.coupon_discount_amount)`
 * over one window and one scope in SQL. The merchant reports screen cannot call it: its five period
 * arms accumulate every money figure in PHP over orders they have already hydrated, bucketed per DAY
 * or per MONTH for the chart beside the tile, narrowed per order by
 * {@see ReportCurrencyNarrowing::accepts()} and narrowed as a population by `Order::newSales()`. A
 * window total cannot be split back into those buckets, and a second window query would answer for a
 * different population than the chart it sits above.
 *
 * So this class answers the SAME definition for ONE order, and the tile and the chart series are both
 * built from it. `Tests\Feature\Analytics\CouponValueAppliedDivergenceRecordTest` asserts the two
 * surfaces agree on one fixture, so the two readings of the one definition cannot drift apart
 * silently — which is the whole reason this is a named class and not an expression inlined
 * eighteen times.
 *
 * -------------------------------------------------------------------------------------------------
 * THE COALESCE IS REPLICATED EXACTLY, AND THAT IS A DELIBERATE DEPARTURE FROM `AppliedCouponDiscount`
 * -------------------------------------------------------------------------------------------------
 * {@see \App\Support\Commerce\AppliedCouponDiscount::capFor()} reads the same column and does two
 * further things: it refuses a non-numeric value (`is_numeric`, because `(float) "7abc"` is 7.0 and
 * would invent a figure out of unreadable bytes) and it floors at zero. Both are right THERE and
 * wrong here, and the reason is what each figure is for:
 *
 *   * `capFor()` serves a refund ENTITLEMENT CEILING. An unreadable byte must read as UNKNOWN, which
 *     keeps today's deduction; a negative must not raise a ceiling. It therefore also refuses to read
 *     `coupon_discount_amount` at all, because `GAP-413` leaves that column request-writable on one
 *     web branch and a money ceiling must not read a column a caller can write.
 *   * THIS serves a REPORT, whose requirement is to state the same number as `/analytics`. Any
 *     departure from `/analytics`' SQL is a divergence between the two surfaces — which is the
 *     defect being fixed. SQL `COALESCE` takes the first NON-NULL operand, whatever its value, so
 *     that is precisely what {@see self::amountOf()} does. A figure a caller could influence is
 *     already on this screen under the old basis (`orders.coupon_price` is written from
 *     `coupon_info` on the same branch), so the re-point does not widen anything; it is recorded
 *     here so the asymmetry with `capFor()` reads as a decision rather than an oversight.
 *
 * THE FALLBACK IS THE OWNER'S SECOND CLAUSE AS CODE. `applied_discount_amount` is NULL on every row
 * written before `2026_12_04_000100_add_applied_discount_amount_to_order_coupon_details`, and no
 * backfill is authorised, so a historical order keeps answering the legacy column exactly as it
 * always has. Without the fallback a store's whole pre-`GAP-1401` history would read 0.00, which is
 * a larger money error than the one being corrected.
 *
 * -------------------------------------------------------------------------------------------------
 * AN ORDER WITH NO REDEMPTION ROW CONTRIBUTES NOTHING, WHICH IS A CONSEQUENCE AND NOT AN OVERSIGHT
 * -------------------------------------------------------------------------------------------------
 * `CouponRedemption` JOINs `order_coupon_details`, so an order carrying a discount with no redemption
 * record is absent from `/analytics`' figure. That is `P4-F134` — a redemption that was never
 * recorded — and `CouponRedemption` discloses it through `MetricCaveat::COUPON_REDEMPTION_UNRELIABLE`
 * for any window reaching back before the recording fix. Answering `orders.coupon_price` for such an
 * order would make the tile a MIXTURE of two bases, agreeing with `/analytics` on some orders and not
 * others with nothing on the screen able to say which — worse than either basis alone. So a missing
 * row answers 0.00 here too.
 *
 * -------------------------------------------------------------------------------------------------
 * NO RAW SQL, AND A LOOKUP THAT IS CORRECT WITHOUT BEING PRIMED
 * -------------------------------------------------------------------------------------------------
 * The two columns are SELECTED and the `COALESCE` is taken in PHP rather than with `selectRaw`, for
 * two reasons: a raw projection in `app/` moves `BuilderRawQueryVisibilityTest`'s census, and
 * `Metric::sumByCurrency()`'s closed allowlist of amount expressions exists so that a second raw copy
 * of this expression is refused — which it should be, since a second copy is the drift this class
 * exists to prevent.
 *
 * {@see self::prime()} is an OPTIMISATION, not a precondition: {@see self::of()} loads a single
 * order's rows on a miss, so a future arm that forgets to prime is slower and still right. The two
 * chart handlers prime once per hydrated collection, which is one query per period arm (seven in the
 * seven-day arm, beside the seven it already runs).
 *
 * `order_coupon_details` HAS NO `store_id` COLUMN — measured, and `CouponRedemption` records the same
 * thing. Its rows are reached only by the `order_id` of orders the caller has already scoped, which
 * is where the tenant predicate comes from; nothing here reads a store.
 */
final class AppliedCouponDiscountPerOrder
{
    /**
     * `order_id => the applied discount summed over that order's redemption rows`.
     *
     * An id present with 0.0 means ASKED AND NOTHING FOUND, which is why a miss is told apart from a
     * zero by `array_key_exists` rather than by the value.
     *
     * @var array<int, float>
     */
    private array $byOrder = [];

    /**
     * Chunked so the `whereIn` cannot outgrow a driver's bound-parameter limit on a year's orders —
     * SQLite's `SQLITE_MAX_VARIABLE_NUMBER` is 999 on older builds, and a year of orders is bigger
     * than that on any real store.
     */
    private const CHUNK = 500;

    public static function make(): self
    {
        return new self();
    }

    /**
     * Load the redemption rows for a whole hydrated collection in one query per chunk.
     *
     * @param  iterable<mixed>  $orders  orders (anything with an `id`) or bare order ids
     */
    public function prime(iterable $orders): self
    {
        $ids = [];

        foreach ($orders as $order) {
            $id = is_object($order) ? (int) ($order->id ?? 0) : (int) $order;

            if ($id > 0) {
                $ids[] = $id;
            }
        }

        $this->load($ids);

        return $this;
    }

    /** The authoritative applied coupon discount recorded against one order. */
    public function of(int $orderId): float
    {
        if (! array_key_exists($orderId, $this->byOrder)) {
            $this->load([$orderId]);
        }

        return $this->byOrder[$orderId] ?? 0.0;
    }

    /** @param  list<int>  $orderIds */
    private function load(array $orderIds): void
    {
        $missing = array_values(array_unique(array_filter(
            $orderIds,
            fn (int $id): bool => $id > 0 && ! array_key_exists($id, $this->byOrder)
        )));

        if ($missing === []) {
            return;
        }

        /* Recorded BEFORE the query so an order with no redemption row is a known 0.00 rather than a
           permanent miss that re-queries on every read. */
        foreach ($missing as $id) {
            $this->byOrder[$id] = 0.0;
        }

        foreach (array_chunk($missing, self::CHUNK) as $chunk) {
            $rows = DB::table('order_coupon_details')
                ->whereIn('order_id', $chunk)
                ->get(['order_id', 'applied_discount_amount', 'coupon_discount_amount']);

            foreach ($rows as $row) {
                $id = (int) $row->order_id;

                /* SUMMED over the order's rows, not taken from the first. `order_coupon_details`
                   carries `product_order_id` beside `order_id`, so its shape permits more than one
                   row per order and `CouponRedemption` sums detail rows for the same reason: two
                   rows are two discounts. */
                $this->byOrder[$id] = ($this->byOrder[$id] ?? 0.0) + self::amountOf($row);
            }
        }
    }

    /** SQL `COALESCE(applied_discount_amount, coupon_discount_amount)`, in PHP, exactly. */
    private static function amountOf(object $row): float
    {
        return $row->applied_discount_amount === null
            ? (float) $row->coupon_discount_amount
            : (float) $row->applied_discount_amount;
    }
}
