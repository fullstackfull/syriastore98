<?php

namespace App\Services;

use App\Support\Orders\CodCollectionState;
use Illuminate\Support\Facades\DB;

/**
 * `P04-COD-01` — THE CASH-ON-DELIVERY RECONCILIATION READ: WHAT WAS COLLECTED, WHAT WAS SETTLED,
 * AND WHAT IS STILL IN SOMEBODY ELSE'S POCKET.
 * =================================================================================================
 *
 * WHAT WAS MISSING, MEASURED RATHER THAN ASSUMED. Before this class every reader of
 * `cod_collection_events` in the application was PER ORDER — the order-detail partial, the two API
 * doors, the credit guard, the state projection. Grepping the table name across `app/` finds no
 * aggregate and no list, so a merchant could see that *this* parcel's cash was recorded and had no
 * way to answer the question the workflow exists for: *is the cash I am holding the cash my orders
 * say I should be holding, and which parcels are still outstanding?* The owner's decision of
 * 2026-10-24 names reconciliation as the reason the event carries a time and an amount at all —
 * *"recording the collector (merchant, courier or delivery company), collection amount, time and
 * supporting evidence"* — and a record nobody can total is not a reconciliation.
 *
 * -------------------------------------------------------------------------------------------------
 * IT CLASSIFIES NOTHING ITSELF. EVERY STATE IS `CodCollectionState::fields()`'S.
 * -------------------------------------------------------------------------------------------------
 * `CodCollectionState` is already the one projection of six COD states, shared by the order screen,
 * the Flutter payload and the recording door (`P04-FL-03`). This class asks it once per order and
 * counts the answers. That is deliberate and it is the expensive choice: a SQL `CASE` over
 * `payment_status` and a `LEFT JOIN` would be one query, and it would be a SECOND definition of
 * settlement — `CodSettlementRule::refusalForCredit()` asks five questions, three of which
 * (authoritative evidence, an evidence reference, collector attribution under `J270`) are not
 * expressible in a join at all. A reconciliation screen that disagreed with the order screen about
 * which parcels are settled would be worse than no screen.
 *
 * SO THE WINDOW IS BOUNDED AND THE BOUND IS VISIBLE. The read is one row per COD order in the
 * requested date window, and {@see MAX_ORDERS} caps it. Past the cap the report says
 * `truncated => true` and the screen tells the merchant to narrow the window **instead of showing a
 * total that is missing rows**. A partial total on a cash reconciliation is the one output this
 * class must never produce quietly.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY: THE STORE COMES FROM THE PRINCIPAL AND THE PREDICATE IS WRITTEN HERE
 * -------------------------------------------------------------------------------------------------
 * `Order` is **not** in `config/tenancy.php`'s `scoped_models`, so `Order::where(...)` adds no
 * predicate for any principal, and `null_tenant => 'open'` means the scope would add none even if
 * it were. The `store_id` predicate below is therefore the only tenant check, and `$storeId` is the
 * caller's resolved store — never a `store_id` the caller also supplies, which would compare the
 * caller's own two values with each other (four defects in this codebase).
 *
 * `DB::table()` AND NOT ELOQUENT, for the reason `CodCollectionService::verifiedCollectionForOrder()`
 * gives: a raw read is invisible to the global scope either way, and `Order` is `Cachable`, so an
 * Eloquent read in a reporting pass can serve a mutated in-memory instance. The rows this report
 * prints are the rows in the table.
 *
 * -------------------------------------------------------------------------------------------------
 * THE VARIANCE COLUMN IS A REAL FINDING AND NOT DECORATION
 * -------------------------------------------------------------------------------------------------
 * `CodCollectionService::refusalFor()` refuses an amount that does not settle the order total within
 * 0.005, so at the moment of recording the cash and the total AGREE by construction. They can stop
 * agreeing afterwards: `Order::performProductReturn()` lowers `final_price` on a return, and a
 * refund adjusts it. The variance is therefore *"the recorded cash no longer equals what this order
 * now says it is worth"* — exactly the row a merchant must look at before handing a driver's bag to
 * the bank. It is reported per order and in total, never corrected here.
 *
 * `orders.final_price` is `$table->float()`, which emits a MySQL `double` and round-trips money of
 * this magnitude exactly (`CLAUDE.md` §1 records a float-precision caveat being attached to such a
 * column and withdrawn), while `cod_collection_events.amount` is `decimal(15,2)`. So the variance
 * is a real comparison and not an artefact of the column types; it is rounded to two places at the
 * point of comparison because that is the precision the event column stores.
 */
class CodReconciliationReport
{
    /**
     * The most COD orders one report may classify.
     *
     * Chosen so the per-order pass stays within a web request: each row costs the state projection
     * one `cod_collection_events` read plus, where an event exists, the credit rule's own reads.
     * Past this the report refuses to total rather than totalling some of them.
     */
    public const MAX_ORDERS = 500;

    /** The window a merchant gets without asking: long enough to cover a payout cycle. */
    public const DEFAULT_WINDOW_DAYS = 30;

    /**
     * The case- and whitespace-insensitive read of the free-text `payment_type` column.
     *
     * A CONSTANT, so the only text that reaches `DB::raw()` here is this literal: the
     * dynamic-raw-SQL census whitelists constant strings joined only by `.` and treats anything
     * else as dynamic by default (`GAP-338`/`GAP-341`), and a column name assembled at run time is
     * what that inversion exists to catch. The expression itself is
     * `App\Support\Metrics\UnpaidOrders`' -- the same question about the same column, asked the
     * same way, because `ReportController` records that the column really holds `cod` and `COD` as
     * two spellings and a case-sensitive comparison splits one payment method into several.
     */
    private const PAYMENT_TYPE_SQL = 'LOWER(TRIM(payment_type))';

    /**
     * The buckets, which are `CodCollectionState`'s own states grouped by what a merchant must DO.
     *
     * `not_applicable` is absent on purpose: a non-COD order never reaches this report, and
     * `unavailable` means the mechanism is off, which the report answers once at the top rather
     * than per row.
     */
    public const BUCKETS = [
        'awaiting' => CodCollectionState::AWAITING_COLLECTION,
        'pending' => CodCollectionState::PENDING_CONFIRMATION,
        'verified' => CodCollectionState::COLLECTION_VERIFIED,
        'settled' => CodCollectionState::SETTLED,
    ];

    public function __construct(
        private PaymentVerificationService $verification,
    ) {
    }

    /**
     * Whether the recording mechanism exists in this environment.
     *
     * Asked through `CodSettlementRule::mechanismIsAvailable()` — the SAME switch both write doors
     * and the state projection read, because `GAP-1409`'s authorisation requires recording and
     * enforcement to *"become available coherently"* and a read surface answering a third
     * `Schema::hasTable()` is how three predicates drift apart.
     */
    public function isAvailable(): bool
    {
        return CodSettlementRule::mechanismIsAvailable();
    }

    /**
     * The report for one store and one window.
     *
     * @param  int|string|null  $storeId  the caller's RESOLVED store; never request input
     * @param  string|null  $from  inclusive, `Y-m-d`; defaults to {@see DEFAULT_WINDOW_DAYS} ago
     * @param  string|null  $to    inclusive, `Y-m-d`; defaults to today
     * @return array{available: bool, from: string, to: string, truncated: bool, rows: list<array<string, mixed>>, totals: array<string, float|int>}
     */
    public function forStore($storeId, ?string $from = null, ?string $to = null): array
    {
        [$from, $to] = $this->window($from, $to);

        $empty = [
            'available' => $this->isAvailable(),
            'from' => $from,
            'to' => $to,
            'truncated' => false,
            'rows' => [],
            'totals' => $this->zeroTotals(),
        ];

        if ($storeId === null || $storeId === '') {
            /*
             * NO STORE MEANS NO REPORT, not "every store". `getCurrentStore()` can answer null for
             * a staff member whose `current_store` is unset, and Laravel compiles
             * `where('store_id', null)` to `IS NULL` — which would silently report the orders
             * carrying no store rather than refusing. The caller refuses above this; this is the
             * second line, because a reporting read that fails open is a cross-tenant disclosure.
             */
            return $empty;
        }

        $orders = DB::table('orders')
            ->select([
                'id', 'product_order_id', 'order_date', 'final_price',
                'payment_type', 'payment_status', 'store_id', 'customer_id', 'is_guest',
            ])
            ->where('store_id', $storeId)
            ->whereIn(DB::raw(self::PAYMENT_TYPE_SQL), PaymentVerificationService::COD_PAYMENT_TYPES)
            ->whereNotNull('order_date')
            ->whereBetween('order_date', [$from . ' 00:00:00', $to . ' 23:59:59'])
            ->orderByDesc('order_date')
            ->orderByDesc('id')
            ->limit(self::MAX_ORDERS + 1)
            ->get();

        if ($orders->count() > self::MAX_ORDERS) {
            /*
             * ONE MORE THAN THE CAP WAS FETCHED SO THAT "there are more" is a measurement and not a
             * guess from `count() === MAX`. Nothing is totalled: see the class note.
             */
            $empty['truncated'] = true;

            return $empty;
        }

        $rows = [];
        $totals = $this->zeroTotals();

        foreach ($orders as $order) {
            /*
             * A SECOND PREDICATE ON THE ROW ITSELF, through the service's own method rather than
             * trusting the SQL `lower(trim(...))` above. The two spellings `cash_on_delivery` and
             * `cash` are in `COD_PAYMENT_TYPES`, and a collation that folded something unexpected
             * into one of them would widen the report; `isCashOnDelivery()` is the definition every
             * other reader uses.
             */
            if (! $this->verification->isCashOnDelivery((string) ($order->payment_type ?? ''))) {
                continue;
            }

            $state = CodCollectionState::fields($order);

            $owed = round((float) ($order->final_price ?? 0), 2);
            $recorded = $state['cod_collection_amount'] === null
                ? null
                : round((float) $state['cod_collection_amount'], 2);

            $variance = $recorded === null ? null : round($recorded - $owed, 2);

            $bucket = array_search($state['cod_collection_state'], self::BUCKETS, true) ?: null;

            $rows[] = [
                'order_id' => (int) $order->id,
                'reference' => (string) ($order->product_order_id ?? ''),
                'order_date' => $order->order_date,
                'owed' => $owed,
                'recorded' => $recorded,
                'variance' => $variance,
                'bucket' => $bucket,
                'state' => $state['cod_collection_state'],
                'state_label' => $state['cod_collection_state_label'],
                'collector_type' => $state['cod_collector_type'],
                'collector_label' => $state['cod_collector_type_label'],
                'attribution' => $state['cod_collector_attribution'],
                'collected_at' => $state['cod_collection_collected_at'],
                'pending_reason' => $state['cod_collection_settlement_pending_reason'],
            ];

            $totals['orders']++;
            $totals['orders_amount'] = round($totals['orders_amount'] + $owed, 2);

            if ($bucket !== null) {
                $totals[$bucket]++;
                $totals[$bucket . '_amount'] = round($totals[$bucket . '_amount'] + $owed, 2);
            }

            if ($recorded !== null) {
                $totals['recorded_amount'] = round($totals['recorded_amount'] + $recorded, 2);
                $totals['variance_amount'] = round($totals['variance_amount'] + (float) $variance, 2);
            }
        }

        return [
            'available' => $this->isAvailable(),
            'from' => $from,
            'to' => $to,
            'truncated' => false,
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * The window, parsed defensively.
     *
     * A merchant's two date fields reach this as request input, so each is accepted only in
     * `Y-m-d` and only if it round-trips through `DateTime` unchanged — `strtotime()` would accept
     * `'now'`, `'+1 year'` and `'1900-01-01'`, and the collection table's own
     * `COLLECTED_AT_EARLIEST`/`LATEST` constants exist because a parseable date is not the same as
     * a storable one. An unreadable value falls back to the default rather than refusing: this is
     * a read-only screen and a merchant who mistypes a date should see the default window, not an
     * error page.
     *
     * REVERSED DATES ARE SWAPPED, not refused. `whereBetween` with the bounds the wrong way round
     * matches NOTHING, and an empty reconciliation reads as *"no COD orders"* — a false statement
     * about money. Swapping is the only answer that cannot mislead.
     *
     * @return array{0: string, 1: string}
     */
    private function window(?string $from, ?string $to): array
    {
        $parse = static function (?string $value): ?string {
            if ($value === null || trim($value) === '') {
                return null;
            }

            $parsed = \DateTime::createFromFormat('!Y-m-d', trim($value));

            return $parsed !== false && $parsed->format('Y-m-d') === trim($value)
                ? $parsed->format('Y-m-d')
                : null;
        };

        $toDate = $parse($to) ?? now()->format('Y-m-d');
        $fromDate = $parse($from) ?? now()->subDays(self::DEFAULT_WINDOW_DAYS)->format('Y-m-d');

        return $fromDate <= $toDate ? [$fromDate, $toDate] : [$toDate, $fromDate];
    }

    /** @return array<string, float|int> */
    private function zeroTotals(): array
    {
        $totals = [
            'orders' => 0,
            'orders_amount' => 0.0,
            'recorded_amount' => 0.0,
            'variance_amount' => 0.0,
        ];

        foreach (array_keys(self::BUCKETS) as $bucket) {
            $totals[$bucket] = 0;
            $totals[$bucket . '_amount'] = 0.0;
        }

        return $totals;
    }
}
