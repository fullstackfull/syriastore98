<?php

namespace App\Support\Orders;

use App\Models\Order;
use App\Services\RefundPolicy;
use App\Services\ReturnInspection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * `RET-002` — THE RETURNED LINES OF THIS STORE AWAITING INSPECTION, ACROSS ORDERS.
 * =================================================================================================
 *
 * The plan's §04-F clause is «فحص حالة المنتج قبل إعادته للبيع» / *inspect the item's condition
 * before returning it to sale*, and `RET-002` delivered the DOOR
 * (`OrderController::order_return_inspection`) and the GATE
 * (`ReturnInspection::restockEligibility()`). What it did not deliver is the worklist, and the
 * measurement is what makes this a journey gap rather than a nicety:
 *
 *   1. **THE ONLY INSPECTION CONTROL IN THE PRODUCT IS ON `order/refund_details.blade.php`** — the
 *      refund-request detail screen, reached from `refund-request.index`. Measured: the string
 *      `return.inspection` occurs in exactly one view. So inspection is reachable only through a
 *      REFUND REQUEST, and a return approved through `order.return.request` without one has no
 *      inspection surface at all.
 *   2. **THE ORDER LIST'S RETURN FILTER CANNOT REACH THE WORK.** `OrderDataTable::applyFilters()`
 *      narrows on `return_status = 1` only, so an APPROVED return — `2`, the state in which the
 *      goods are physically back and awaiting a verdict — is not offered as a filter value at all.
 *   3. **FOR A STORE THAT OPTED IN, AN UNINSPECTED LINE IS STOCK HELD FROM SALE.** With
 *      `RefundPolicy::REQUIRE_INSPECTION` on, `restockEligibility()` answers
 *      `INELIGIBLE_INSPECTION_REQUIRED` for a line with no verdict, and all three restock doors
 *      withhold it. So the lines this class lists are not paperwork: they are units the merchant
 *      physically holds and cannot sell, with no list of them anywhere.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT COUNTS AS A RETURNED LINE IS THE DOORS' OWN READING AND NOT A NEW RULE
 * -------------------------------------------------------------------------------------------------
 *
 * `OrderController::restoreReturnedStock()` loops EVERY line of the order with a usable product id
 * and a positive `qty`, and consults the inspection gate for each — it does not look at a per-line
 * `return` flag. So for an order in a return state, every such line is one the gate will be asked
 * about, and that is the set here.
 *
 * A line's own `return` flag and `refunded_qty` ARE carried on each row, because a shopper who
 * flagged one line of five is telling the merchant where to look — but they do NOT narrow the set,
 * deliberately. Narrowing on them would list fewer lines than the restock door will ask about, and
 * the lines left out would be exactly the ones nobody inspects and nobody can sell.
 *
 * -------------------------------------------------------------------------------------------------
 * IT DERIVES NO ORDER-LEVEL MONEY FIGURE, AND IT PAGES OVER ORDERS RATHER THAN LINES
 * -------------------------------------------------------------------------------------------------
 *
 * No refund total, no credit, no entitlement: `RefundIntegrityService` owns those and a second
 * answer to a money question is `ARCH-002`'s parallel engine. This class answers one question —
 * which lines have no verdict.
 *
 * **THE PAGE IS A PAGE OF ORDERS AND THE SCREEN SAYS SO.** The awaiting set cannot be filtered in
 * SQL: an order's lines live in a JSON column, so "has an uninspected line" is not a predicate.
 * Paging over orders in a return state IS a predicate, and the lines are expanded within the page.
 * The honest consequence, stated here and on the screen rather than papered over: a page can hold
 * an order whose every line is already inspected. `awaiting` on each order is what a reader scans,
 * and {@see forStore()} reports the store-wide ORDER count — which is exact and costs one indexed
 * `count()` — and deliberately no store-wide LINE count, which would require reading every such
 * order's JSON on every page view.
 */
final class ReturnInspectionQueue
{
    /** A return the shopper or merchant has asked for; the goods may not be back yet. */
    public const RETURN_REQUESTED = 1;

    /** An approved return: the goods are back and the gate will be asked about every line. */
    public const RETURN_APPROVED = 2;

    /**
     * The return states whose lines the restock doors will ask the gate about.
     *
     * **`3` (cancelled) IS DELIBERATELY ABSENT.** `Order::return_status_message()` renders it as
     * *"Return cancelled"*, and nothing comes back, so there is nothing to inspect; listing it
     * would put permanent rows in a worklist that can never be cleared.
     *
     * @var list<int>
     */
    public const STATES = [self::RETURN_REQUESTED, self::RETURN_APPROVED];

    /** A line with no verdict recorded against it. */
    public const LINE_AWAITING = 'awaiting';

    /** A line whose recorded verdict says it may go back on sale. */
    public const LINE_RESELLABLE = 'resellable';

    /** A line whose recorded verdict withholds it from sale. */
    public const LINE_WITHHELD = 'withheld';

    /**
     * THE WORKLIST FOR ONE STORE.
     *
     * @param  mixed  $storeId  the store, derived from the authenticated principal and never from
     *                          request input
     * @param  mixed  $askedState  narrow to one return state; anything outside {@see STATES} is
     *                             DROPPED rather than refused, so an edited url or a stale bookmark
     *                             shows the unfiltered worklist instead of an error
     * @return array{
     *     available: bool, readable: bool, inspection_required: bool, state: ?int,
     *     orders: list<array<string, mixed>>, total_orders: int, awaiting_on_this_page: int,
     *     page: int, per_page: int, pages: int
     * }
     */
    public function forStore($storeId, $askedState = null, int $perPage = 25, int $page = 1): array
    {
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);

        $state = null;

        foreach (self::STATES as $candidate) {
            if (is_numeric($askedState) && (int) $askedState === $candidate) {
                $state = $candidate;
            }
        }

        $empty = [
            'available' => self::available(),
            'readable' => false,
            'inspection_required' => false,
            'state' => $state,
            'orders' => [],
            'total_orders' => 0,
            'awaiting_on_this_page' => 0,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => 0,
        ];

        $store = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($store === false || $store <= 0 || ! $empty['available']) {
            return $empty;
        }

        /* THE STORE'S OWN POLICY, which decides what SILENCE means — and therefore whether the
           lines below are held from sale or merely unrecorded. The screen says which, because the
           two are different news. */
        $empty['inspection_required'] = RefundPolicy::allows(RefundPolicy::REQUIRE_INSPECTION, $store);

        try {
            /*
             * THROUGH ELOQUENT AND EXPLICITLY STORE-SCOPED. `Order` carries no `StoreScope` and is
             * in no `scoped_models` list, so the predicate here is the whole tenancy control; and
             * `Order` IS `Cachable`, so an Eloquent read is flushed by an Eloquent write while a
             * `DB::table()` read would serve a pre-write row for the rest of a test run.
             */
            $query = Order::query()
                ->where('store_id', $store)
                ->whereIn('return_status', $state === null ? self::STATES : [$state]);

            $totalOrders = (clone $query)->count();

            /* NEWEST FIRST BY `id`: `return_date` is nullable and `order_date` is the sale, not the
               return, so neither orders this worklist the way a merchant reads it. */
            $orders = $query->orderByDesc('id')
                ->forPage($page, $perPage)
                ->get(['id', 'product_order_id', 'product_json', 'return_status', 'delivered_status']);
        } catch (\Throwable $theReadFailed) {
            Log::warning('The return inspection worklist could not be read', [
                'store_id' => $store,
                'error' => $theReadFailed->getMessage(),
            ]);

            return $empty;
        }

        $recorded = app(ReturnInspection::class)->forOrders($store, $orders->pluck('id')->all());

        $rows = [];
        $awaiting = 0;

        foreach ($orders as $order) {
            $lines = $this->linesOf($order, $recorded[(int) $order->id] ?? []);

            $awaitingHere = 0;

            foreach ($lines ?? [] as $line) {
                if ($line['condition'] === self::LINE_AWAITING) {
                    $awaitingHere++;
                }
            }

            $awaiting += $awaitingHere;

            $rows[] = [
                'order_id' => (int) $order->id,
                'order_reference' => (string) $order->product_order_id,
                'return_status' => (int) $order->return_status,
                'lines' => $lines ?? [],
                'awaiting' => $awaitingHere,
                /* `readable => false` ON A LINE SET THAT COULD NOT BE PARSED, rather than an empty
                   one: an order whose `product_json` is not a readable record has lines the gate
                   will still be asked about, and reporting "nothing to inspect" for it is a
                   positive answer to a question that could not be asked. */
                'readable' => $lines !== null,
            ];
        }

        return [
            'available' => true,
            'readable' => true,
            'inspection_required' => $empty['inspection_required'],
            'state' => $state,
            'orders' => $rows,
            'total_orders' => $totalOrders,
            'awaiting_on_this_page' => $awaiting,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => (int) ceil($totalOrders / $perPage),
        ];
    }

    /** Are the inspection records readable at all on this installation? */
    public static function available(): bool
    {
        try {
            return Schema::hasTable(ReturnInspection::TABLE);
        } catch (\Throwable $theSchemaCouldNotBeRead) {
            return false;
        }
    }

    /**
     * ONE ORDER'S RETURNED LINES, each with the verdict recorded against it or `awaiting`.
     *
     * The key spellings are the ones `OrderShipments::shippableLines()` and
     * `OrderController::orderCarriesLine()` already accept — `product_id` OR `id`, `qty` OR
     * `quantity`, `variant_id` collapsing to 0 — because a line this reader skips is a line the
     * restock door will still ask the gate about, and the two must agree about what a line IS.
     *
     * **`null` AND NOT AN EMPTY LIST WHEN THE RECORD CANNOT BE READ**, which is the distinction
     * `ShipmentState::ORDER_UNREADABLE` exists for: an order whose `product_json` is a non-empty
     * string that is not a readable array still has lines the restock door will ask the gate about,
     * so reporting "nothing to inspect" would be a positive answer to a question that could not be
     * asked. An order whose `product_json` is genuinely empty is an empty list, not a failure.
     *
     * @param  array<string, array<string, mixed>>  $recorded  `productId:variantId` => verdict row
     * @return list<array<string, mixed>>|null
     */
    private function linesOf(Order $order, array $recorded): ?array
    {
        $raw = (string) $order->product_json;
        $decoded = json_decode($raw, true);

        if (! is_array($decoded) && trim($raw) !== '') {
            return null;
        }

        $lines = [];

        foreach (is_array($decoded) ? $decoded : [] as $line) {
            if (! is_array($line)) {
                continue;
            }

            $productId = filter_var($line['product_id'] ?? ($line['id'] ?? null), FILTER_VALIDATE_INT);
            $quantity = filter_var($line['qty'] ?? ($line['quantity'] ?? null), FILTER_VALIDATE_INT);

            if ($productId === false || $productId <= 0 || $quantity === false || $quantity <= 0) {
                continue;
            }

            $variantId = filter_var($line['variant_id'] ?? 0, FILTER_VALIDATE_INT);
            $variantId = $variantId === false ? 0 : max(0, $variantId);

            $verdict = $recorded[$productId . ':' . $variantId] ?? null;

            $lines[] = [
                'product_id' => $productId,
                'variant_id' => $variantId,
                'quantity' => $quantity,
                'name' => is_string($line['name'] ?? null) && trim($line['name']) !== ''
                    ? $line['name']
                    : null,
                'variant_name' => is_string($line['variant_name'] ?? null) && trim($line['variant_name']) !== ''
                    ? $line['variant_name']
                    : null,
                /* CARRIED AND NOT USED AS A FILTER — see the class header. A shopper who flagged one
                   line of five is telling the merchant where to look first. */
                'shopper_flagged' => ((int) ($line['return'] ?? 0) === 1)
                    || (is_numeric($line['refunded_qty'] ?? null) && (int) $line['refunded_qty'] > 0),
                'verdict' => $verdict === null ? null : $verdict['verdict'],
                'condition' => $verdict === null
                    ? self::LINE_AWAITING
                    : ($verdict['resellable'] ? self::LINE_RESELLABLE : self::LINE_WITHHELD),
            ];
        }

        return $lines;
    }
}
