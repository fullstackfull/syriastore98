<?php

namespace App\Support\Commerce;

use App\Models\Order;
use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Orders\OrderStateDimensions;
use App\Services\StockHolds;
use Illuminate\Support\Facades\DB;

/**
 * `INV-002` + `INV-009` — THE THREE QUANTITIES, FROM ONE SOURCE, WITH THE NEGATIVE CLAMPED.
 * =================================================================================================
 *
 * Plan text, verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md` §04-B:
 *
 *     INV-002  مصدر موحد للكميات الفعلية والمحجوزة والمتاحة.
 *              A single source for actual, reserved and available quantities
 *
 *     INV-009  عدم اعتبار المخزون السالب متاحاً للبيع الفوري.
 *              Negative stock is not available for immediate sale
 *
 * `Tests\Unit\Commerce\InventoryQuantitySourceAndWarehouseTest` measured `INV-002` as **one third
 * built** — the ACTUAL quantity has a single owner and RESERVED and AVAILABLE had *"no
 * representation, under any spelling"* — and asked that the first commit which starts one of them
 * fail there and update the disposition. This is that commit.
 *
 * -------------------------------------------------------------------------------------------------
 * THIS IS A PROJECTION. IT STORES NOTHING, IT RESERVES NOTHING, AND THAT IS THE WHOLE ARGUMENT
 * -------------------------------------------------------------------------------------------------
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` reserves *"`INV-002`'s reserved/available split"* to the
 * owner with an exact reason: *"a reservation changes **when** stock becomes unbuyable, i.e. oversell
 * behaviour"*. Nothing here changes when anything becomes unbuyable.
 *
 * Stock on this platform is already decremented at ORDER CONFIRMATION — that is `INV-005`, asserted
 * in both directions by `Tests\Unit\Commerce\Inv005ReservationPointTest`. So the committed units are
 * **already out of** `products.product_stock`, and the decision's three quantities are arithmetic
 * over data that exists today:
 *
 *     recorded   `products.product_stock` / `product_variants.stock`, exactly as stored. CAN be
 *                negative. The ONLY figure `ProductStockService`'s conditional
 *                `UPDATE ... WHERE product_stock >= ?` names, and therefore the only figure that
 *                decides whether a sale may proceed.
 *     available  `max(0, recorded)` — `INV-009`, at PRODUCT level.
 *     reserved   units on orders that took stock and whose goods PROVABLY have not left.
 *     on hand    `recorded + reserved` — the units physically still in the store (الفعلية).
 *
 * **NOTHING IS STORED AND NOTHING RECONCILES ANYTHING.** That is the same argument that let the
 * warehouse dimension be built without a decision: `products.product_stock` remains the single
 * authoritative sellable total, and no figure here can disagree with it because every figure here is
 * derived from it. A reservation LEDGER — a second column the sale gate had to consult — is the
 * thing the owner reserved, and it is not built.
 *
 * **`INV-009`'s clamp existed only inside the warehouse dimension before this.**
 * {@see \App\Services\WarehouseInventory::availableUnits()} clamps the per-warehouse breakdown, and
 * `WarehouseInventory::available()` is false for every store that has not configured a warehouse —
 * i.e. for every store on the platform as it stands. So at product level a negative column was read
 * as an available quantity by every screen that printed it.
 *
 * -------------------------------------------------------------------------------------------------
 * RESERVED IS DELIBERATELY A FLOOR, AND THE UNCOUNTABLE ORDERS ARE REPORTED RATHER THAN GUESSED
 * -------------------------------------------------------------------------------------------------
 *
 * `on_hand = recorded + reserved`, so **overcounting reserved overstates what the merchant
 * physically holds** — it would put units on the shelf that have already gone out of the door, which
 * is the harmful direction. So an order's units are counted only where
 * {@see OrderStateDimensions::forStatus()} reports the SHIPPING dimension as `NOT_REACHED`: its own
 * *"knowable negative"*, the two states it documents as PROVABLY preceding any shipping event.
 *
 * `delivered_status = 7` is a PAYMENT state that overwrote the order state and `8` is an order TYPE,
 * so neither says whether the goods are still here. They answer `UNKNOWN`, and an `UNKNOWN` is
 * never silently read as either answer: such orders are excluded from `reserved` and counted in
 * `undetermined_orders`, so a caller can say the figure is a floor instead of printing a guess.
 * Reusing `OrderStateDimensions` rather than re-deciding the vocabulary is deliberate — a second
 * reading of `delivered_status` is a second place this can disagree with `ORD-003`.
 *
 * A RETURNED LINE IS NOT RESERVED. {@see Order::lineStockAlreadyRestored()} and the line's `return` flag
 * both mean the units went back INTO `products.product_stock`, so counting them again would double
 * them. A partial return leaves the ORDER unshipped and stamps the LINE, which is why the line flag
 * is read and not only the order status.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY: THE STORE IS A PARAMETER AND EVERY READ NAMES IT
 * -------------------------------------------------------------------------------------------------
 *
 * `Product` carries a `StoreScope` and is **not** in `config/tenancy.php`'s `scoped_models`, so
 * `StoreScope::isActiveFor()` short-circuits and the scope adds **no predicate for any principal**.
 * `Product::find($id)` reaches every tenant's catalogue — that is the S19 stock drain. So the store
 * id is passed in by a caller that has already authorised it, and the `where('store_id', …)` on
 * every statement here is the whole tenancy control. `Order` is in no scoped list either.
 *
 * **IT HAS NO AUTHORIZATION OF ITS OWN AND MUST NOT BE GIVEN ANY.** It is a projection whose caller
 * decides the store; a second permission check here could never disagree with the one before it,
 * which is depth that cannot fail a test. `InventoryController` is the door.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY `DB::table()` FOR THE ORDER READ
 * -------------------------------------------------------------------------------------------------
 *
 * `Order` is `Cachable` and this read can span a store's whole open book, so caching the result set
 * would be both large and pointless. A `DB::table()` **read** is safe — CLAUDE.md's hazard is a raw
 * *write* leaving Eloquent reads stale, and nothing here writes. `chunkById` bounds the memory
 * regardless of how many orders a store has open.
 */
final class InventoryQuantities
{
    /** How many orders are read per pass. Bounds memory on a store with a large open book. */
    private const CHUNK = 500;

    /** The variant id a simple product's line carries. */
    public const NO_VARIANT = 0;

    /**
     * NO UNITS ARE HELD — passed EXPLICITLY by a caller that is answering a different question.
     *
     * {@see \App\Support\Commerce\SaleAvailability::forRow()} is the one such caller and the
     * reason is in its own comment: it answers *what the sale gate will do with this row right now*,
     * and the gate reads the stock column alone. A hold is a MERCHANT-side commitment, so
     * subtracting it there would make the shopper's page disagree with the gate that accepts their
     * order, and would add a ledger query to every row of every listing. The constant exists so that
     * choice is written at the call site instead of arriving as a silent default.
     */
    public const NO_HOLDS = 0;

    /**
     * THE THREE QUANTITIES FOR ONE PRODUCT, OR ONE VARIANT, IN ONE STORE.
     *
     * @param  int  $variantId  {@see self::NO_VARIANT} for the product's own stock column
     * @param  array<string, int>|null  $heldAcross  `INV-002`: a pre-fetched {@see StockHolds::heldAcross()}
     *         map, for a caller listing a whole catalogue. Null asks the ledger for this one line.
     *         It is a BATCHING parameter and not a second source: the arithmetic below is the same
     *         either way, and `InventoryController::figures()` asserts the two agree in the one place
     *         both numbers exist at once — the check it already makes for `reserved`.
     * @return array{
     *     recorded: int, available: int, held: int, over_committed: int, reserved: int,
     *     on_hand: int, undetermined_orders: int, tracked: bool, exists: bool
     * }
     */
    public static function forProduct(
        int $storeId,
        int $productId,
        int $variantId = self::NO_VARIANT,
        ?array $heldAcross = null
    ): array {
        [$recorded, $tracked, $exists] = self::recordedFor($storeId, $productId, $variantId);

        $reserved = self::reservedAcross($storeId)[self::key($productId, $variantId)]
            ?? ['reserved' => 0, 'undetermined_orders' => 0];

        /* `INV-002`'s LEDGER half, added 2026-12-06. Zero for a store with no holds, for a line
           whose holds have lapsed or been released, and for an installation where the ledger table
           does not exist -- so `available` below is `max(0, recorded)` exactly as before in all
           three cases. {@see \App\Services\StockHolds} */
        $held = $heldAcross === null
            ? StockHolds::heldFor($storeId, $productId, $variantId)
            : (int) ($heldAcross[StockHolds::lineKey($productId, $variantId)] ?? 0);

        return [
            'recorded' => $recorded,
            /* `INV-009`: «عدم اعتبار المخزون السالب متاحاً للبيع الفوري». A negative column is not
               an available quantity. The NEGATIVE ITSELF SURVIVES in `recorded`, because it is the
               merchant's only signal that the shop oversold -- the same reasoning the warehouse
               breakdown screen already carries for its derived remainder. Clamping the stored
               figure would hide the signal; calling it available is what the decision forbids. */
            'available' => self::availableUnits($recorded, $held),
            'held' => $held,
            /* `INV-002`, THE DISAGREEMENT NOBODY ELSE WOULD REPORT, added 2026-12-06 with the
               importer disposition.

               A catalogue write sets `product_stock` ABSOLUTELY -- the merchant's own product form
               and both channel importers (`WoocomProductController`, `ShopifyProductController`)
               all do, and each is a correct catalogue edit rather than a stock movement. So a
               merchant who corrects 10 down to 2 while 5 units are promised now holds MORE than
               they have.

               THE HOLDS ARE NOT TRIMMED, and that is the decision: a hold is the merchant's own
               record of a promise to a named person, nothing reconstructs it, and silently cutting
               it to fit a stocktake would delete the promise while leaving the customer. What
               `available` does is clamp to zero, which is honest and also SILENT -- "0 free" looks
               identical to "nothing is promised". This figure is the sentence instead: how many
               units are promised beyond what is now recorded.

               IT IS A DIFFERENT QUESTION FROM `available`, not a second answer to it. `available`
               asks how many units may still be promised and is computed by the one method every
               reader calls; this asks how far past the shelf the promises already go, which cannot
               be read off `available` because the clamp has thrown the magnitude away. */
            'over_committed' => max(0, $held - max(0, $recorded)),
            'reserved' => (int) $reserved['reserved'],
            /* `on_hand` DOES NOT SUBTRACT HELD UNITS, and that is the whole reason `held` is a
               separate figure rather than added to `reserved`. A hold is a PROMISE: the goods are
               still physically in the shop, so taking them off `on_hand` would put units on a
               shelf-count that are standing right there. `reserved` means something else here --
               units on orders that already took stock and whose goods provably have not left -- and
               merging the two would make one figure answer two questions. */
            'on_hand' => $recorded + (int) $reserved['reserved'],
            'undetermined_orders' => (int) $reserved['undetermined_orders'],
            'tracked' => $tracked,
            'exists' => $exists,
        ];
    }

    /**
     * `INV-009` AT PRODUCT LEVEL: the units available for immediate sale, never below zero.
     *
     * The same clamp {@see \App\Services\WarehouseInventory::availableUnits()} applies to a
     * warehouse's figure, said once more where it reaches a store with no warehouses. Deliberately
     * NOT delegated to that class: it is gated on `WarehouseInventory::available()` in every caller
     * and this question has nothing to do with whether the dimension is installed.
     */
    public static function availableUnits(int $recorded, int $held = self::NO_HOLDS): int
    {
        /*
         * THE ONE SUBTRACTION IN THE CODEBASE, and `StockHoldLedgerTest` asserts by source census
         * that there is no second one. A reservation ledger fails by double-counting, and the way it
         * double-counts is a second reader doing its own arithmetic.
         *
         * `max(0, $held)` first, so a negative held figure -- which no writer can produce, the
         * column being UNSIGNED and `StockHolds::place()` refusing it in PHP as well -- could never
         * ADD availability. That is the direction that oversells.
         */
        return max(0, $recorded - max(0, $held));
    }

    /**
     * EVERY RESERVED FIGURE IN ONE STORE, IN ONE PASS, keyed by {@see self::key()}.
     *
     * One pass whatever the size of the catalogue, because order lines live in
     * `orders.product_json` and no portable SQL can aggregate them — `JSON_EXTRACT` is MySQL's and
     * the suite runs on SQLite, which CLAUDE.md records as the way MySQL-only constructs reach
     * production as an HTTP 500. The cost is therefore proportional to the store's OPEN order book
     * and not to its product count, which is the right size for the question.
     *
     * @return array<string, array{reserved: int, undetermined_orders: int}>
     */
    public static function reservedAcross(int $storeId): array
    {
        if ($storeId <= 0) {
            return [];
        }

        $reserved = [];

        DB::table('orders')
            ->select('id', 'delivered_status', 'payment_status', 'product_json')
            ->where('store_id', $storeId)
            ->orderBy('id')
            ->chunkById(self::CHUNK, function ($orders) use (&$reserved) {
                foreach ($orders as $order) {
                    self::foldOrder($order, $reserved);
                }
            });

        return $reserved;
    }

    /** The map key for a product / variant pair. */
    public static function key(int $productId, int $variantId = self::NO_VARIANT): string
    {
        return $productId . ':' . $variantId;
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * Add one order's lines to the running map.
     *
     * @param  array<string, array{reserved: int, undetermined_orders: int}>  $reserved
     */
    private static function foldOrder(object $order, array &$reserved): void
    {
        $lines = json_decode((string) ($order->product_json ?? ''), true);

        if (! is_array($lines) || $lines === []) {
            return;
        }

        $state = FulfilmentStateMachine::stateOf($order->delivered_status ?? null);

        /*
         * A DEAD ORDER RESERVES NOTHING, AND THAT IS A FACT RATHER THAN AN INFERENCE ABOUT SHIPPING.
         *
         * `OrderStateDimensions` is deliberately silent about whether a cancelled or returned order
         * ever shipped — its own note says reading *"cancelled, therefore never shipped"* off a
         * recently-introduced state machine would be *"an inference about historical data dressed as
         * a fact"*. That caution is about the SHIPPING dimension and this is a different question:
         * whatever happened to the parcel, **no unit is committed to an order that is cancelled or
         * returned**, because the order is over. The restore doors put whatever came back into
         * `products.product_stock`, so counting those units again would double them.
         *
         * Asked FIRST, and separately, because routing these two through the shipping projection
         * puts them in `UNKNOWN` — measured: a store's cancelled orders then inflated
         * `undetermined_orders`, which told a merchant their reserved figure was unreliable when it
         * was exact. `test_a_cancelled_or_returned_order_is_not_counted_as_undetermined_either`
         * holds both halves.
         */
        if ($state === FulfilmentStateMachine::STATE_CANCELLED || $state === FulfilmentStateMachine::STATE_RETURN) {
            return;
        }

        /*
         * ONE PROJECTION FOR THE SHIPPING QUESTION, NOT A SECOND READING OF `delivered_status`.
         * `ORD-003`'s dimensions live in `OrderStateDimensions`, and its `NOT_REACHED` is documented
         * as a KNOWABLE NEGATIVE — the two states that provably precede any shipping event.
         */
        $shipping = OrderStateDimensions::forStatus(
            $order->delivered_status ?? null,
            $order->payment_status ?? null
        )[OrderStateDimensions::SHIPPING] ?? OrderStateDimensions::UNKNOWN;

        $stillHere = $shipping === OrderStateDimensions::NOT_REACHED;
        $cannotSay = $shipping === OrderStateDimensions::UNKNOWN;

        if (! $stillHere && ! $cannotSay) {
            /* Delivered, collected or shipped: the units are not in the store, so counting them as
               on hand would tell the merchant they have stock they posted. */
            return;
        }

        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            /*
             * A RETURNED OR RESTORED LINE IS NOT RESERVED. Both flags mean the units went back INTO
             * `products.product_stock` via a restore door, so reserving them again counts the same
             * unit twice. Read at LINE level and not only at order level, because a partial return
             * leaves the order unshipped and stamps only the line.
             */
            if (Order::lineStockAlreadyRestored($line) || ! empty($line['return'])) {
                continue;
            }

            $productId = self::id($line['product_id'] ?? null);

            if ($productId === null) {
                continue;
            }

            $variantId = self::id($line['variant_id'] ?? null) ?? self::NO_VARIANT;
            $quantity = self::quantity($line);

            if ($quantity <= 0) {
                continue;
            }

            $key = self::key($productId, $variantId);
            $reserved[$key] ??= ['reserved' => 0, 'undetermined_orders' => 0];

            if ($cannotSay) {
                /* COUNTED, NOT GUESSED. `delivered_status` 7 is a payment state that overwrote the
                   order state and 8 is an order TYPE, so neither says whether the goods left.
                   Adding the units would overstate what the merchant holds; dropping them silently
                   would understate it with no notice. The caller is told instead. */
                $reserved[$key]['undetermined_orders']++;

                continue;
            }

            $reserved[$key]['reserved'] += $quantity;
        }
    }

    /**
     * The recorded figure, whether the row counts stock at all, and whether it exists in this store.
     *
     * @return array{0: int, 1: bool, 2: bool}
     */
    private static function recordedFor(int $storeId, int $productId, int $variantId): array
    {
        if ($storeId <= 0 || $productId <= 0) {
            return [0, false, false];
        }

        if ($variantId > self::NO_VARIANT) {
            /*
             * THE VARIANT'S OWN COLUMN, CONFINED THROUGH ITS PARENT PRODUCT.
             *
             * **THIS READ `->where('store_id', $storeId)` ON THE VARIANT ROW UNTIL 2026-12-06 AND
             * THAT WAS A WRONG FIGURE ON A SCREEN, NOT MERELY AN INCONSISTENCY.**
             * `product_variants.store_id` is `->nullable()` and rows written by other paths leave
             * it NULL, so for such a variant this arm found nothing and reported `0 recorded` for
             * stock that exists -- while `StockHolds::lockedTarget()` confined the SAME variant
             * through its parent product and happily held units against it. One of the two had to
             * move, and the coordinator's instruction of 2026-12-06 says which: *"confine through
             * the parent product, which is both the safer predicate and the one your own holds path
             * already uses"*. `StockHoldLedgerTest::test_a_variant_with_no_store_of_its_own_still_
             * reports_the_stock_it_has` is the row that read 0.
             *
             * SAFER, NOT MERELY DIFFERENT: the parent's `store_id` is NOT NULL in practice and is
             * the column every product-side predicate in this codebase already uses, and the pair
             * `(id, product_id)` then makes another product's variant unreachable -- so a variant
             * of another store's product resolves to nothing even though no store predicate is
             * written on the variant table itself. `StockHolds::storeForProduct()` is the one place
             * the rule lives; a second copy of it here would be a second tenancy predicate for one
             * question.
             *
             * `product_variants` has no `track_stock` column at all (measured in its migration, and
             * `BackorderPolicy::permitsOversell()`'s `is_numeric` test exists for exactly that), so
             * a variant always counts stock.
             */
            if (StockHolds::storeForProduct($productId) !== $storeId) {
                return [0, false, false];
            }

            $row = DB::table('product_variants')
                ->where('product_id', $productId)
                ->where('id', $variantId)
                ->first(['stock']);

            return $row === null ? [0, false, false] : [(int) $row->stock, true, true];
        }

        $row = DB::table('products')
            ->where('store_id', $storeId)
            ->where('id', $productId)
            ->first(['product_stock', 'track_stock']);

        if ($row === null) {
            return [0, false, false];
        }

        /*
         * `track_stock = 0` IS THE MERCHANT SAYING *do not count this product's units*, and
         * `BackorderPolicy::permitsOversell()`'s untracked clause exists because treating those rows
         * as counted would stop every sale of them. A screen that printed `0 available` for one
         * would be making the same mistake in the display layer, so the flag is reported and the
         * caller says so in words.
         */
        return [(int) $row->product_stock, (int) ($row->track_stock ?? 0) !== 0, true];
    }

    /**
     * The line's quantity, from whichever key this order's writer used.
     *
     * A POS order's line carries `quantity` and every other order's carries `qty` —
     * {@see \App\Support\Orders\PackingSlip} records the measurement, and a reader that took one key
     * alone would report every till order as reserving nothing. `filter_var` and not `is_numeric`:
     * `is_numeric('5.9')` is true and `(int) '5.9'` is 5, so a near-miss would silently become a
     * different quantity.
     *
     * @param  array<string, mixed>  $line
     */
    private static function quantity(array $line): int
    {
        foreach (['quantity', 'qty'] as $key) {
            if (! array_key_exists($key, $line)) {
                continue;
            }

            $value = $line[$key];

            if (is_int($value) || is_float($value) || (is_string($value) && trim($value) !== '')) {
                $parsed = filter_var(trim((string) $value), FILTER_VALIDATE_INT);

                if ($parsed !== false && $parsed > 0) {
                    return $parsed;
                }
            }
        }

        return 0;
    }

    /** A positive id, or null. */
    private static function id(mixed $value): ?int
    {
        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && trim($value) !== '')) {
            return null;
        }

        $parsed = filter_var(trim((string) $value), FILTER_VALIDATE_INT);

        return $parsed !== false && $parsed > 0 ? $parsed : null;
    }
}
