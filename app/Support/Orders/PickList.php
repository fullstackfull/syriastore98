<?php

namespace App\Support\Orders;

use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * ONE PICK LIST ACROSS SEVERAL ORDERS, AGGREGATED BY SKU.
 * =============================================================================================
 *
 * `ORD-008` asks for «Picking وPacking والباركود والملصقات والفواتير» — picking, packing,
 * barcodes, labels and invoices. **Four of those five were already built and this class does not
 * touch them**, which is the first thing to know before reading further, because this row has
 * misdirected two assignments already (`PROJECT-STATE.md` calls one of its lines *"the most
 * expensive stale line in this document"*). Measured 2026-12-06 on this head: `FulfilmentStage`
 * and `OrderFulfilment` carry picked/packed as recorded stages with a merchant surface
 * (`resources/views/order/partials/fulfilment-stage.blade.php`), `PackingSlip` +
 * `order-packing-list/{id}` is the per-order picking and packing DOCUMENT, barcodes come from the
 * vendored `ProductBarCode` module via `products.product_code`, and
 * `OrderController::shippinglabel()` and `::order_receipt()` are the label and the invoice.
 *
 * WHAT WAS GENUINELY ABSENT, AND IT IS THE ONLY THING THIS CLASS ADDS: every one of those
 * surfaces is **per order**. A warehouse does not pick one order at a time — it picks a wave, and
 * a picker wants one line per SKU with the total units on it, not the same SKU printed on nine
 * separate slips. Measured absent: no `pick-list`, `picklist`, `pick_list` or batch-picking
 * surface anywhere in `app/`, `resources/views/` or `routes/`, and `PackingSlip::forLines()` takes
 * exactly one order's lines.
 *
 * WHAT "THE SHORTEST PATH THE DATA SUPPORTS" HONESTLY REDUCES TO, because the brief asked for a
 * walking order and a capability must not be claimed beyond its data. MEASURED: nothing in this
 * schema records a physical location. `products` has no bin, shelf, aisle, rack or location
 * column (its only near match is `track_stock`); `warehouses` carries `name`, `code`, `is_default`,
 * `is_active`, `priority` and a free-text `address`, and nothing ties an order LINE to a
 * warehouse at all — `order_shipments.warehouse_id` is recorded when a parcel LEAVES, which is
 * after picking. So a shortest-path ordering cannot be computed from this data, and this class
 * does not pretend to compute one. It orders by `code` (the vendored module's `product_code` or a
 * variant SKU) and then by the recorded name, both ascending and stable. That is a documented
 * proxy — shelf labels are usually the code — **not** a route optimisation, and the view says the
 * same in words so a merchant is not told the walk was optimised. Giving this class a bin column
 * to sort on is a schema decision for `INV-*`, not something a picking document should invent.
 *
 * IT SCOPES BY TENANT, AND THAT IS THE OPPOSITE POSTURE FROM `PackingSlip`, DELIBERATELY.
 * `PackingSlip`'s docblock says it must NOT be given a predicate of its own, because its lines
 * come from a row `OrderDocumentAccessGuard` has already authorised, and a second check that can
 * never disagree with the first is depth that cannot fail a test. **Here the order ids come from
 * the CALLER** — a query string naming a wave of orders — so there is no earlier decision to lean
 * on: `OrderDocumentAccessGuard::TARGETS` is keyed on a URI carrying ONE `{id}` and cannot answer
 * for a list. CLAUDE.md's rule is that a predicate built from caller-supplied input is not a
 * tenant check, so the store id handed in here must be the authenticated principal's resolved
 * store and never a request value; the caller carries that responsibility and
 * `OrderPickListController::index()` is where it is discharged.
 *
 * AN ID THAT IS NOT THIS STORE'S IS REPORTED, NOT SILENTLY DROPPED. `refused` carries the count,
 * because a picker handed a list silently missing two orders packs a wave short and finds out at
 * dispatch. It carries a COUNT and not the ids: echoing back an id that belongs to another tenant
 * confirms its existence, and the merchant can neither act on nor verify a number they do not own.
 *
 * IT CARRIES NO MONEY. Same definition as `PackingSlip`: no price, no total, no payment state. The
 * priced document for an order is the receipt. So no figure on this surface can disagree with the
 * order's own totals, which is the only way a second document can be wrong about money.
 *
 * RETURNED LINES ARE EXCLUDED FROM THE UNITS TO PICK and counted separately: a line the customer
 * sent back is not on the shelf to be fetched. `PackingSlip` prints it with a `returned` marker
 * because a packing slip describes what the parcel held; a pick list describes what to go and get,
 * which is a different question about the same row.
 *
 * No model, no migration, no raw-SQL string: the two reads are query-builder statements, each
 * carrying its own `store_id`.
 */
final class PickList
{
    /** The most orders one wave may name, so a hand-edited query string cannot ask for the table. */
    public const MAX_ORDERS = 50;

    /** @var array{orders: list<mixed>, skus: list<mixed>, units: int, distinct: int, returned: int, refused: int} */
    private const NOTHING = [
        'orders' => [],
        'skus' => [],
        'units' => 0,
        'distinct' => 0,
        'returned' => 0,
        'refused' => 0,
    ];

    /**
     * The wave's lines, one row per SKU.
     *
     * @param  iterable<array-key, mixed>  $orderIds  the caller's requested order ids, unparsed.
     * @param  mixed  $storeId  the AUTHENTICATED principal's store. Never a request value.
     * @return array{
     *     orders: list<array{id: int, reference: string}>,
     *     skus: list<array{product_id: ?int, variant_id: ?int, name: string, variant_name: ?string, code: ?string, quantity: int, backorder: bool, orders: list<string>}>,
     *     units: int,
     *     distinct: int,
     *     returned: int,
     *     refused: int
     * }
     */
    public static function forOrders(iterable $orderIds, $storeId): array
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($store === false || $store <= 0) {
            return self::NOTHING;
        }

        $requested = self::requestedIds($orderIds);

        if ($requested === []) {
            return self::NOTHING;
        }

        /*
         * THE TENANT PREDICATE. `Order` is in no `scoped_models` list, so `StoreScope` adds
         * nothing for any principal and this `where` is the whole of the isolation. Read through
         * the query builder rather than Eloquent so a `Cachable` read cannot answer from a cache
         * warmed for another request, and ordered by id so a wave prints in the order it was taken.
         */
        $owned = DB::table('orders')
            ->where('store_id', $store)
            ->whereIn('id', $requested)
            ->orderBy('id')
            ->get(['id', 'product_order_id']);

        $refused = count($requested) - $owned->count();

        if ($owned->isEmpty()) {
            return ['refused' => $refused] + self::NOTHING;
        }

        $orders = [];
        $bySku = [];
        $units = 0;
        $returned = 0;

        foreach ($owned as $row) {
            $orderId = (int) $row->id;
            /*
             * `product_order_id`, PREFIXED, AND NOT `orders.order_id` — a defect this class had
             * until its own test caught it. `orders` carries BOTH columns and they are different
             * facts: `order_id` is a plain per-store counter, while the reference every other
             * merchant surface shows is `Order::order_detail()`'s
             * `$order_array['order_id'] = '#' . $order->product_order_id`. Reading the wrong one
             * printed `1` on the pick list where the packing slip for the same order printed
             * `#ORD-7Q2`, so a picker matching one document against the other would have seen two
             * references for one order — the one failure a wave document must not have. The `#` is
             * reproduced here rather than imported because `order_detail()` builds it inline; the
             * ratchet is `test_the_reference_is_the_one_every_other_order_surface_shows`.
             */
            $printed = trim((string) ($row->product_order_id ?? ''));
            $reference = $printed !== '' ? '#' . $printed : (string) $orderId;

            $orders[] = ['id' => $orderId, 'reference' => $reference];

            $detail = Order::order_detail($orderId);

            if (! is_array($detail) || ! empty($detail['message']) || ! is_array($detail['product'] ?? null)) {
                /*
                 * An order whose lines cannot be read is listed in the wave and contributes no
                 * SKU, rather than being dropped from both: the picker can see that order 1234 is
                 * in the wave and has nothing against it, which is a question they can ask.
                 */
                continue;
            }

            $slip = PackingSlip::forLines($detail['product'], $store);

            foreach ($slip['lines'] as $line) {
                if (! empty($line['returned'])) {
                    $returned++;

                    continue;
                }

                if ($line['quantity'] < 1) {
                    continue;
                }

                $key = ($line['product_id'] ?? 0) . ':' . ($line['variant_id'] ?? 0) . ':' . $line['name'];

                if (! isset($bySku[$key])) {
                    $bySku[$key] = [
                        'product_id' => $line['product_id'],
                        'variant_id' => $line['variant_id'],
                        'name' => $line['name'],
                        'variant_name' => $line['variant_name'],
                        'code' => $line['code'],
                        'quantity' => 0,
                        'backorder' => false,
                        'orders' => [],
                    ];
                }

                $bySku[$key]['quantity'] += $line['quantity'];
                $units += $line['quantity'];

                // ONE BACKORDERED LINE MAKES THE SKU BACKORDERED. The picker is being told that
                // some of these units may not be on the shelf, which is true of the aggregate as
                // soon as it is true of any line in it. `INV-006`, through `SaleAvailability`.
                $bySku[$key]['backorder'] = $bySku[$key]['backorder'] || ! empty($line['backorder']);

                if (! in_array($reference, $bySku[$key]['orders'], true)) {
                    $bySku[$key]['orders'][] = $reference;
                }
            }
        }

        $skus = array_values($bySku);

        usort($skus, static function (array $a, array $b): int {
            // Codeless SKUs last: a blank sorts before every code and would put the rows a picker
            // cannot find by label at the top of the walk.
            $aCode = (string) ($a['code'] ?? '');
            $bCode = (string) ($b['code'] ?? '');

            if (($aCode === '') !== ($bCode === '')) {
                return $aCode === '' ? 1 : -1;
            }

            return [$aCode, $a['name'], (int) $a['product_id'], (int) $a['variant_id']]
                <=> [$bCode, $b['name'], (int) $b['product_id'], (int) $b['variant_id']];
        });

        return [
            'orders' => $orders,
            'skus' => $skus,
            'units' => $units,
            'distinct' => count($skus),
            'returned' => $returned,
            'refused' => $refused,
        ];
    }

    /**
     * The caller's ids, as positive integers, de-duplicated, capped.
     *
     * `filter_var` rather than `is_numeric` for the reason the skill records: `is_numeric` accepts
     * `'5.9'` and rejects `'5abc'`, while MySQL reads `'5abc'` as 5 — so a junk-suffixed id must be
     * dropped here and not handed to a `whereIn`.
     *
     * @param  iterable<array-key, mixed>  $orderIds
     * @return list<int>
     */
    private static function requestedIds(iterable $orderIds): array
    {
        $ids = [];

        foreach ($orderIds as $raw) {
            if (is_array($raw) || is_object($raw)) {
                continue;
            }

            $id = filter_var($raw, FILTER_VALIDATE_INT);

            if ($id === false || $id <= 0 || in_array($id, $ids, true)) {
                continue;
            }

            $ids[] = $id;

            if (count($ids) >= self::MAX_ORDERS) {
                break;
            }
        }

        return $ids;
    }
}
