<?php

namespace App\Services;

use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Orders\ShipmentState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * `INV-008` — THE STORE OF RECORD FOR AN ORDER'S PARCELS. THE ONLY WRITER OF THE TWO TABLES.
 * =================================================================================================
 *
 * The owner's ruling of 2026-12-05 is quoted verbatim in
 * `database/migrations/2026_12_05_000100_create_order_shipments_table.php`'s header and in
 * {@see ShipmentState}, which carries the state machine, the derived order-level status and the
 * reconciliation. This class is the arithmetic and the writes.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE FOUR PROPERTIES THAT MAKE THE SLICE SAFE, AND WHERE EACH LIVES
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **1. NOTHING HERE WRITES `orders`.** Not `delivered_status`, not a date, not a column at all —
 * `ORD-008`'s compatibility property, preserved verbatim because the same measurement applies: the
 * shipped Flutter admin app renders `'status_unrecognised'.tr` for any value outside 0..8
 * (`order_status_badge.dart`'s `getOrderLabel` default), and a status this engine *moved* would be
 * the parallel order engine the ruling forbids in terms.
 * `Inv008OrderShipmentRecordTest::test_recording_a_shipment_writes_no_column_of_orders` asserts the
 * whole `orders` row byte-for-byte, read from the RAW table because `Order` is `Cachable` and
 * CLAUDE.md records three measured false readings from a stale cached row.
 *
 * **2. NO STOCK MOVES HERE.** `OrderExchange` section 6 — *"NO DOUBLE INVENTORY MOVEMENT — TWO
 * MOVEMENTS FOR THE PAIR, AND THE OTHER ONE IS NOT OURS"*. The units left the shelf when the sale
 * was committed: `ProductStockService`'s atomic conditional decrement, recorded by
 * `StockMovement::REASON_ORDER_PLACE`, and the depots debited by `WarehouseInventory::sourceFrom()`.
 * A shipment is the record of a parcel leaving the premises, which is a different event from the
 * units leaving inventory, and they are days apart. Crediting on a cancelled shipment would be the
 * second movement the `J41` ruling forbids AND would bypass `J40`'s inspection gate, putting goods
 * back on sale through a door `ReturnInspection` does not guard. **A grep of this file for
 * `ProductStockService`, `WarehouseInventory::sourceFrom` and `decrement` finds nothing outside this
 * paragraph**, and `test_recording_a_shipment_moves_no_stock` drives a dispatch and a cancellation
 * and reads the column.
 *
 * **3. THE OVER-SHIP BOUND IS SERIALISED BY A LOCK ON THE ORDER ROW, NOT BY A CONDITIONAL UPDATE —
 * AND THAT DEPARTURE FROM `ProductStockService` IS THE ONE DECISION IN THIS FILE MOST WORTH
 * READING.** That class's docblock argues, correctly, that `UPDATE ... WHERE stock >= ?` is atomic
 * by itself and that a `SELECT ... FOR UPDATE` plus a second statement would be *"strictly more code
 * holding a lock for strictly longer, to no benefit"*. **The shape of the bound here is different and
 * that argument does not transfer.** There is no counter column to compare: the bound is
 * `Σ(quantity) over the order's live shipment LINES`, an aggregate over a child table whose rows this
 * statement is about to INSERT. A conditional UPDATE cannot express it, and an `INSERT ... SELECT`
 * carrying the aggregate in its `WHERE` would be per-engine SQL that SQLite cannot run, so the suite
 * could never drive the production form. So {@see record()} takes a `lockForUpdate()` on the ORDER
 * row — one row, held for one short transaction, serialising every shipment write for that order —
 * computes the remaining units inside it, and inserts. **Two concurrent requests cannot both see the
 * same headroom.** `verify-inv008-shipment-migrations-on-mysql.php` proves it with two real
 * connections racing on MariaDB, because SQLite `:memory:` gives each connection its OWN database and
 * a race test there would pass for the wrong reason — CLAUDE.md's most-repeated failure mode.
 *
 * {@see transition()} IS the conditional-UPDATE pattern (`where('state', $from)->update(...)`,
 * "zero rows affected" being the authoritative answer that somebody else moved it first), because
 * there the bound really is one column of one row.
 *
 * **4. "LEGITIMATE REMAINING" ACCOUNTS FOR CANCELLATION, RETURN AND EXCHANGE — NOT JUST THE ORDERED
 * QUANTITY.** {@see shippableLines()} is where that lives, and the three subtractions are each read
 * from the record that owns them rather than re-derived here. See its docblock for the `max()` that
 * is not a sum and why.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * NO ELOQUENT MODEL, FOR THE THREE REASONS `OrderExchange` AND `OrderFulfilment` ALREADY GIVE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   1. Most models in `app/Models/` are `Cachable` (CLAUDE.md carries the measured figure; do not
 *      restate it here). These rows are written and then read back in the same request — the door
 *      writes a shipment and the screen it redirects to prints the remaining quantities — and a
 *      `Cachable` model can serve the pre-write row, so a merchant would record a parcel and be
 *      shown the headroom they just used.
 *   2. `BelongsToStore` would register a `StoreScope` that adds **no predicate**, because
 *      `StoreScope::isActiveFor()` short-circuits for a model absent from `config/tenancy.php`'s
 *      `scoped_models` — while `getGlobalScopes()` would report one. That is the `Product`/`Category`
 *      trap verbatim, and a reader checking the wrong question would conclude these tables were
 *      scoped.
 *   3. Joining `scoped_models` is a five-condition audit and a config decision outside this slice.
 *
 * A fourth, measured: `ClaudeMdCachableModelClaimTest` asserts CLAUDE.md's figures against
 * `count(glob('app/Models/*.php'))`, so a new file there turns a required CI test red, and putting
 * one in a subdirectory would evade a census whose whole purpose is to say which models are cached.
 *
 * So **every statement below names `store_id`**, and every store id arrives as an argument derived
 * from the ORDER row or from an authenticated principal — never from request input, which CLAUDE.md
 * records as having produced four separate defects.
 * `Feature\Tenancy\ServiceLayerRawQueryInventoryTest` counts them.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * FAILURE POSTURE: A READ THAT CANNOT ANSWER NARROWS, IT NEVER WIDENS
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * {@see available()} answers false where the tables do not exist — which is production until an
 * owner runs the migrations — and every entry point checks it first.
 *
 * The two reads that feed the bound fail in OPPOSITE directions on purpose, and the asymmetry is the
 * whole posture:
 *
 *   - **A failure to read what is ALREADY SHIPPED makes the order unreadable and refuses the write**
 *     ({@see ORDER_UNREADABLE}, {@see REFUSED_UNREADABLE_REMAINING}). Reporting "nothing shipped"
 *     would hand a merchant the entire order's headroom for units that have already gone — the
 *     direction `OrderExchange::REFUSED_ENTITLEMENT_UNREADABLE` exists because a sentinel standing in
 *     for a real figure recorded a credit of nothing.
 *   - **A failure to read the EXCHANGES also refuses**, rather than treating "no exchange found" as a
 *     fact. The missing TABLE, by contrast, is a complete answer and not a failure: with no
 *     `order_exchanges` no exchange can ever have been recorded, so nothing has been withdrawn — the
 *     distinction `OrderExchange::productsAlreadyExchanged()` draws in capitals, and failing closed on
 *     it would refuse every shipment on every installation that has not run that migration.
 */
class OrderShipments
{
    public const TABLE = 'order_shipments';
    public const LINES = 'order_shipment_lines';

    /* ───────────────────────────────────────────────────────────────────────────── OUTCOMES */

    /** The shipment was recorded. */
    public const RECORDED = 'recorded';

    /** The shipment's state was moved. */
    public const MOVED = 'moved';

    /** The tables are not installed. Development-and-test only, so an installation may lack them. */
    public const REFUSED_TABLE_ABSENT = 'table_absent';

    /**
     * No such order in this store, or no such shipment in this store.
     *
     * **ONE OUTCOME FOR BOTH, DELIBERATELY.** A caller must not be able to tell "there is no order
     * 4812" from "order 4812 belongs to someone else" — that difference is a cross-tenant
     * existence oracle, and `UserPolicy::sameTenant()`'s history is what this project pays for
     * leaking one.
     */
    public const REFUSED_NOT_FOUND = 'not_found';

    /** The order's lines are not a readable record — a POS order, or an unreadable `product_json`. */
    public const REFUSED_UNREADABLE_LINES = 'the_order_lines_are_not_a_readable_record';

    /** The request named no line. A shipment of nothing is not a shipment. */
    public const REFUSED_NO_LINES = 'no_line_was_selected';

    /** The request named a line this order does not carry. */
    public const REFUSED_LINE_NOT_ON_ORDER = 'a_named_line_is_not_on_this_order';

    /** A quantity that is not a positive whole number. */
    public const REFUSED_QUANTITY_NOT_POSITIVE = 'a_quantity_is_not_a_positive_whole_number';

    /** **THE BOUND.** A quantity exceeded what is legitimately left to ship on that line. */
    public const REFUSED_EXCEEDS_REMAINING = 'exceeds_the_units_still_available_to_ship';

    /** The order is cancelled or returned, so nothing of it may be shipped. */
    public const REFUSED_ORDER_CLOSED = 'the_order_is_closed';

    /** Another shipment in this store already carries that reference. */
    public const REFUSED_DUPLICATE_REFERENCE = 'that_shipment_reference_is_already_used';

    /** The move is not one the machine permits. {@see ShipmentState::refusalFor()} says why. */
    public const REFUSED_ILLEGAL_MOVE = 'illegal_shipment_transition';

    /** Somebody else moved the shipment between the read and the write. */
    public const REFUSED_CONCURRENT_MOVE = 'the_shipment_was_moved_by_somebody_else';

    /** What is already shipped, or already withdrawn, could not be read — so nothing is recorded. */
    public const REFUSED_UNREADABLE_REMAINING = 'the_units_still_available_could_not_be_read';

    /** The write itself failed. The caller must tell the merchant nothing was stored. */
    public const REFUSED_WRITE_FAILED = 'write_failed';

    /** The longest reference the column holds. */
    private const REFERENCE_MAX = 64;

    /* ─────────────────────────────────────────────────────────────────────────── AVAILABILITY */

    /**
     * Are BOTH tables installed?
     *
     * **BOTH, and the `&&` is the point.** `order_shipments` alone would let a parcel be recorded
     * with no contents, so every shipment would cover nothing, the bound would hand back the whole
     * order's headroom, and units already gone would be offered again — which is also why the line
     * table's `down()` is a no-op. The migrations' headers carry that argument.
     *
     * Deliberately not memoised, matching `OrderFulfilment::available()` and
     * `WarehouseInventory::available()`: a static memo would outlive a `RefreshDatabase` rollback and
     * answer for the previous test's schema.
     */
    public static function available(): bool
    {
        try {
            return Schema::hasTable(self::TABLE) && Schema::hasTable(self::LINES);
        } catch (\Throwable $theSchemaCouldNotBeRead) {
            return false;
        }
    }

    /* ────────────────────────────────────────────────────────────────────────────── READS */

    /**
     * EVERYTHING A SURFACE NEEDS ABOUT ONE ORDER'S SHIPPING, IN ONE ANSWER.
     *
     * The order-level status in `fulfilment` is **DERIVED HERE AND STORED NOWHERE**, which is the
     * strongest available reading of the ruling's *"so the two cannot silently disagree"*: there is
     * no second representation, so a disagreement is not a state the schema can hold.
     * `test_the_order_level_status_cannot_be_made_to_disagree_with_the_shipment_rows` proves it by
     * writing the rows behind this method's back and by inventorying every column name of all three
     * tables for a stored copy.
     *
     * `reconciliation` is the OTHER pair — this record against `orders.delivered_status`, which
     * nine other doors write and which `INV-008` is not authorised to change (open question `H4`).
     * That one really can disagree, so it is classified and reported rather than repaired.
     *
     * @param  mixed  $storeId  the ORDER's store, derived from the authenticated principal
     * @param  mixed  $orderId
     * @return array{
     *     available: bool, found: bool, readable: bool, order_status: mixed,
     *     lines: array<string, array<string, mixed>>,
     *     ordered: int, shippable: int, shipped: int, remaining: int,
     *     fulfilment: string, live_shipments: int, reconciliation: string, diverges: bool
     * }
     */
    public function remainingFor($storeId, $orderId): array
    {
        $empty = [
            'available' => self::available(),
            'found' => false,
            'readable' => false,
            'order_status' => null,
            'lines' => [],
            'ordered' => 0,
            'shippable' => 0,
            'shipped' => 0,
            'remaining' => 0,
            'fulfilment' => ShipmentState::ORDER_NOTHING_TO_SHIP,
            'live_shipments' => 0,
            'reconciliation' => ShipmentState::RECONCILED_AGREES,
            'diverges' => false,
        ];

        $key = $this->orderKey($storeId, $orderId);

        if ($key === null || ! $empty['available']) {
            return $empty;
        }

        $order = $this->orderRow($key['store_id'], $key['order_id']);

        if ($order === null) {
            /*
             * A MISSING ORDER IS A COMPLETE ANSWER AND NOT A READ FAILURE — the distinction
             * `OrderExchange::productsAlreadyExchanged()` draws for its missing table. There is
             * nothing to ship because there is no order, and `found => false` says which case this
             * is so no caller has to infer it from a zero.
             */
            return $empty;
        }

        return $this->answerFor($order);
    }

    /**
     * The shipments recorded against this order, newest last, each with its lines.
     *
     * @param  mixed  $storeId
     * @param  mixed  $orderId
     * @return list<object>
     */
    public function forOrder($storeId, $orderId): array
    {
        $key = $this->orderKey($storeId, $orderId);

        if ($key === null || ! self::available()) {
            return [];
        }

        try {
            $shipments = DB::table(self::TABLE)
                ->where('store_id', $key['store_id'])
                ->where('order_id', $key['order_id'])
                ->orderBy('id')
                ->get()
                ->all();

            if ($shipments === []) {
                return [];
            }

            $lines = DB::table(self::LINES)
                ->where('store_id', $key['store_id'])
                ->where('order_id', $key['order_id'])
                ->orderBy('id')
                ->get();
        } catch (\Throwable $theReadFailed) {
            Log::warning('The shipments recorded against an order could not be listed', [
                'store_id' => $key['store_id'],
                'order_id' => $key['order_id'],
                'error' => $theReadFailed->getMessage(),
            ]);

            return [];
        }

        $byShipment = [];

        foreach ($lines as $line) {
            $byShipment[(int) $line->shipment_id][] = $line;
        }

        foreach ($shipments as $shipment) {
            // Attached rather than queried per shipment: a list of parcels must not be an N+1, the
            // rule `OrderFulfilment::stagesFor()` exists for.
            $shipment->lines = $byShipment[(int) $shipment->id] ?? [];
        }

        return $shipments;
    }

    /**
     * One shipment of this store, or `null`.
     *
     * The `store_id` predicate is what makes this a tenancy control: `order_shipments` has no model
     * and is in no `scoped_models` list, so nothing filters it for free.
     *
     * @param  mixed  $storeId
     * @param  mixed  $shipmentId
     */
    public function shipmentFor($storeId, $shipmentId): ?object
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);
        $shipment = filter_var($shipmentId, FILTER_VALIDATE_INT);

        if ($store === false || $store <= 0 || $shipment === false || $shipment <= 0 || ! self::available()) {
            return null;
        }

        try {
            $row = DB::table(self::TABLE)
                ->where('store_id', $store)
                ->where('id', $shipment)
                ->first();
        } catch (\Throwable $theReadFailed) {
            Log::warning('A shipment could not be read', [
                'store_id' => $store,
                'shipment_id' => $shipment,
                'error' => $theReadFailed->getMessage(),
            ]);

            return null;
        }

        if ($row === null) {
            return null;
        }

        $row->lines = DB::table(self::LINES)
            ->where('store_id', $store)
            ->where('shipment_id', $shipment)
            ->orderBy('id')
            ->get()
            ->all();

        return $row;
    }

    /**
     * THE STORE'S PARCELS ACROSS EVERY ORDER, PAGED — WHAT THE `(store_id, state)` INDEX WAS FOR.
     *
     * `2026_12_05_000100_create_order_shipments_table.php` declares that index with the comment
     * *"THE DISPATCH BOARD'S QUERY — what is in draft or in transit in this store — which the
     * merchant list screen pages."* **Until this method there was no such reader**: measured on the
     * tree before this slice, `where('state', ...)` occurred exactly once in this file, inside
     * {@see transition()}'s conditional UPDATE, so the index paged nothing and the journey it names
     * did not exist. A merchant could record a parcel on an order and then had no way to find the
     * parcels waiting to be handed over except by opening every order in turn.
     *
     * -------------------------------------------------------------------------------------------
     * A READ AND NOTHING ELSE, AND IT DERIVES NO ORDER-LEVEL FIGURE
     * -------------------------------------------------------------------------------------------
     *
     * **It does not call {@see remainingFor()} and must not.** That answer needs the order's
     * products JSON parsed and the returned and exchanged units subtracted — four reads per order —
     * so a queue page holding 25 parcels would make a hundred of them. More importantly the queue
     * is a list of PARCELS, not of orders: its unit of work is "this box", whose own state is a
     * stored column and needs no derivation. The order-level `fulfilment` stays where it is
     * computed once, on the order screen. `ARCH-002` forbids a second engine and this is the cheap
     * half of not being one.
     *
     * **THE STORE PREDICATE IS THE WHOLE TENANCY CONTROL.** Neither table has a model, so neither
     * is in `config/tenancy.php`'s `scoped_models` and no global scope could filter them even if
     * they were (`null_tenant => 'open'`). Every statement below writes `where('store_id', $store)`
     * itself, the `orders` lookup included — `Order` carries no scope either, and the id list it is
     * given comes from rows of THIS store, so that predicate is what stops a shipment row whose
     * `order_id` has drifted from presenting another tenant's order.
     *
     * **AN ORDER THAT DOES NOT COME BACK IS REPORTED AS SUCH, NOT SUBSTITUTED.** `order_reference`
     * is `null` for a shipment whose order is missing or carries another store, and the screen says
     * so in a sentence. The shopper leg's fourth mutation — substituting the store id when the
     * order row carries none — survived its first test file, which is why this is stated here
     * rather than left to the reader.
     *
     * @param  mixed  $storeId  the store, derived from the authenticated principal
     * @param  list<string>  $states  narrow to these shipment states; anything outside
     *                                {@see ShipmentState::RECORDED} is DROPPED rather than refused,
     *                                and an empty ask means every recorded state
     * @param  int  $perPage  clamped to 1..100
     * @param  int  $page  clamped to 1 and up
     * @return array{
     *     available: bool, readable: bool, states: list<string>, rows: list<object>,
     *     total: int, counts: array<string, int>, page: int, per_page: int, pages: int
     * }
     */
    public function queueFor($storeId, array $states = [], int $perPage = 25, int $page = 1): array
    {
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);

        /*
         * THE ASKED STATES ARE NARROWED TO THE VOCABULARY AND NOT VALIDATED AWAY. A query string a
         * merchant edited, a stale bookmark or a link pasted between colleagues must show the
         * unfiltered queue rather than a refusal, and `ShipmentState::isState()` is the one place
         * that vocabulary lives.
         */
        $wanted = [];

        foreach ($states as $candidate) {
            if (ShipmentState::isState($candidate) && ! in_array($candidate, $wanted, true)) {
                $wanted[] = $candidate;
            }
        }

        $empty = [
            'available' => self::available(),
            'readable' => false,
            'states' => $wanted,
            'rows' => [],
            'total' => 0,
            'counts' => array_fill_keys(ShipmentState::RECORDED, 0),
            'page' => $page,
            'per_page' => $perPage,
            'pages' => 0,
        ];

        $store = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($store === false || $store <= 0 || ! $empty['available']) {
            return $empty;
        }

        try {
            /*
             * HOW MANY PARCELS OF THIS STORE SIT IN EACH STATE: one indexed `count()` per state,
             * and **no `selectRaw` with a `GROUP BY`**, which is what this started as.
             *
             * Four counts rather than one grouped projection, for two reasons that both point the
             * same way. `(store_id, state)` is exactly the index these four reads use, so each is a
             * key lookup and the engine never reads a row; and a raw projection would put this
             * method into `BuilderRawQueryVisibilityTest`'s ratcheted census for a figure that
             * needs no SQL expression at all. The vocabulary is fixed at four
             * ({@see ShipmentState::RECORDED}, asserted as an exact list), so this cannot become a
             * loop over an unbounded set.
             */
            $counts = $empty['counts'];

            foreach (ShipmentState::RECORDED as $state) {
                $counts[$state] = (int) DB::table(self::TABLE)
                    ->where('store_id', $store)
                    ->where('state', $state)
                    ->count();
            }

            $query = DB::table(self::TABLE)->where('store_id', $store);

            if ($wanted !== []) {
                $query->whereIn('state', $wanted);
            }

            $total = (clone $query)->count();

            /* NEWEST FIRST, BY `id` AND NOT BY `created_at`: that column is nullable on both
               tables, and two parcels recorded in the same second are ordered arbitrarily by it. */
            $rows = $query->orderByDesc('id')->forPage($page, $perPage)->get()->all();
        } catch (\Throwable $theReadFailed) {
            Log::warning('The store shipment queue could not be read', [
                'store_id' => $store,
                'error' => $theReadFailed->getMessage(),
            ]);

            return $empty;
        }

        if ($rows === []) {
            return array_merge($empty, [
                'readable' => true,
                'counts' => $counts,
                'total' => $total,
                'pages' => (int) ceil($total / $perPage),
            ]);
        }

        $shipmentIds = array_map(static fn ($row) => (int) $row->id, $rows);
        $orderIds = array_values(array_unique(array_map(static fn ($row) => (int) $row->order_id, $rows)));

        try {
            /*
             * THE PAGE'S UNITS IN ONE READ over the page's shipment ids rather than one per row —
             * the N+1 rule `forOrder()` already states — and **summed in PHP rather than by a
             * `SUM()` projection**, for the reason the state counts above give. The set is bounded
             * by `$perPage`, which is clamped to 100, so this is at most a hundred parcels' lines.
             */
            $units = [];

            foreach (
                DB::table(self::LINES)
                    ->where('store_id', $store)
                    ->whereIn('shipment_id', $shipmentIds)
                    ->get(['shipment_id', 'quantity']) as $line
            ) {
                $shipment = (int) $line->shipment_id;

                $units[$shipment] ??= ['units' => 0, 'lines' => 0];
                $units[$shipment]['units'] += (int) $line->quantity;
                $units[$shipment]['lines']++;
            }

            $orders = DB::table('orders')
                ->where('store_id', $store)
                ->whereIn('id', $orderIds)
                ->get(['id', 'product_order_id', 'delivered_status'])
                ->keyBy('id');
        } catch (\Throwable $theReadFailed) {
            Log::warning('A shipment queue page could not be completed', [
                'store_id' => $store,
                'error' => $theReadFailed->getMessage(),
            ]);

            return $empty;
        }

        foreach ($rows as $row) {
            $tally = $units[(int) $row->id] ?? ['units' => 0, 'lines' => 0];
            $order = $orders->get((int) $row->order_id);

            $row->units = (int) $tally['units'];
            $row->line_count = (int) $tally['lines'];

            /* `null` AND NOT THE ID: see the docblock. A reference the screen cannot vouch for is
               an absence, and the screen prints a sentence for it. */
            $row->order_reference = $order === null ? null : (string) $order->product_order_id;
            $row->order_status = $order === null ? null : $order->delivered_status;
            $row->targets = ShipmentState::targetsFrom($row->state ?? null);
        }

        return [
            'available' => true,
            'readable' => true,
            'states' => $wanted,
            'rows' => $rows,
            'total' => $total,
            'counts' => $counts,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => (int) ceil($total / $perPage),
        ];
    }

    /* ────────────────────────────────────────────────────────────────────────────── WRITES */

    /**
     * RECORD A PARCEL: the lines in it and how many units of each.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * THE BOUND, AND WHY THE LOCK IS THE SERIALISATION POINT
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * See property 3 in the class docblock. In one sentence: the bound is an aggregate over the
     * child table this statement is about to write, so there is no column for a conditional UPDATE
     * to compare, and the ORDER row's lock is what stops two requests reading the same headroom.
     * Held for one short transaction over one row, and taken with the store predicate already
     * applied so a caller cannot lock another tenant's order.
     *
     * **A REFUSAL IS WHOLE.** A request naming four lines of which one exceeds its remainder records
     * NONE of them. Writing the three good ones would leave a parcel that does not match the
     * merchant's packing list, and the merchant would have to work out which line was dropped from a
     * screen that now shows different figures. `test_over_shipping_beyond_the_ordered_quantity_is_refused`
     * asserts both tables are empty afterwards.
     *
     * @param  mixed  $storeId  the ORDER's store
     * @param  mixed  $orderId
     * @param  array<string, mixed>  $input  `lines` (line key => units), and optionally `reference`,
     *                                       `carrier`, `tracking_number`, `warehouse_id`, `notes`
     * @param  mixed  $actorId  `users.id` of whoever recorded it, or null
     * @return array{outcome: string, shipment_id: ?int, reference: ?string, message: ?string, lines: array<string, array<string, mixed>>}
     */
    public function record($storeId, $orderId, array $input, $actorId = null): array
    {
        $key = $this->orderKey($storeId, $orderId);

        if ($key === null) {
            return $this->refusal(self::REFUSED_NOT_FOUND);
        }

        if (! self::available()) {
            return $this->refusal(self::REFUSED_TABLE_ABSENT);
        }

        /*
         * THE REQUESTED QUANTITIES ARE PARSED BEFORE ANYTHING IS LOCKED, so a malformed request
         * never holds a row lock. `FILTER_VALIDATE_INT` and not `is_numeric`: the skill records that
         * `is_numeric` accepts `'5.9'` and rejects `'5abc'` while MySQL coerces `'5abc'` to 5 in a
         * comparison.
         */
        $requested = [];

        foreach ((array) ($input['lines'] ?? []) as $lineKey => $quantity) {
            $units = filter_var($quantity, FILTER_VALIDATE_INT);

            if ($units === false || $units <= 0) {
                return $this->refusal(self::REFUSED_QUANTITY_NOT_POSITIVE);
            }

            /*
             * `(string)` AND `+=`. The key is `orders.product_json`'s own array key and must stay a
             * string — see the line migration's header. The `+=` collapses a key repeated in the
             * request into ONE total before anything is counted, which is what stops a request
             * passing the bound while the stored rows exceed it; the unique index on
             * `(shipment_id, line_key)` is the engine's own second line of defence.
             */
            $slot = (string) $lineKey;
            $requested[$slot] = ($requested[$slot] ?? 0) + $units;
        }

        if ($requested === []) {
            return $this->refusal(self::REFUSED_NO_LINES);
        }

        DB::beginTransaction();

        try {
            /*
             * THE LOCK. One order row, with the tenant predicate applied, for the duration of this
             * transaction. On SQLite `lockForUpdate()` compiles to nothing, which is why the race is
             * proved on MariaDB by the harness rather than here.
             */
            $order = $this->orderRow($key['store_id'], $key['order_id'], true);

            if ($order === null) {
                DB::rollBack();

                return $this->refusal(self::REFUSED_NOT_FOUND);
            }

            $answer = $this->answerFor($order);

            if (! $answer['readable']) {
                DB::rollBack();

                return $this->refusal(
                    $answer['fulfilment'] === ShipmentState::ORDER_UNREADABLE
                        ? self::REFUSED_UNREADABLE_REMAINING
                        : self::REFUSED_UNREADABLE_LINES
                );
            }

            if (in_array($this->knownStatus($order->delivered_status), FulfilmentStateMachine::TERMINAL, true)) {
                /*
                 * REFUSED WITH ITS OWN REASON RATHER THAN AS AN OVER-SHIP. A cancelled or returned
                 * order has every unit withdrawn, so the quantity bound would refuse it anyway —
                 * and the merchant would read *"that exceeds what is left to ship"* about an order
                 * that was unwound, which is true and useless. CLAUDE.md's rule: key a refusal on
                 * the REASON, because two refusals with the same status are opposite facts.
                 */
                DB::rollBack();

                return $this->refusal(self::REFUSED_ORDER_CLOSED);
            }

            foreach ($requested as $slot => $units) {
                if (! isset($answer['lines'][$slot])) {
                    DB::rollBack();

                    return $this->refusal(self::REFUSED_LINE_NOT_ON_ORDER);
                }

                if ($units > (int) $answer['lines'][$slot]['remaining']) {
                    DB::rollBack();

                    Log::warning('A shipment was refused: it would exceed the units still available to ship', [
                        'store_id' => $key['store_id'],
                        'order_id' => $key['order_id'],
                        'line_key' => $slot,
                        'asked' => $units,
                        'remaining' => (int) $answer['lines'][$slot]['remaining'],
                        'ordered' => (int) $answer['lines'][$slot]['ordered'],
                        'withdrawn' => (int) $answer['lines'][$slot]['withdrawn'],
                        'already_shipped' => (int) $answer['lines'][$slot]['shipped'],
                        'decision' => 'INV-008',
                    ]);

                    return $this->refusal(self::REFUSED_EXCEEDS_REMAINING, null, null, $answer['lines']);
                }
            }

            $reference = $this->referenceFor($key['store_id'], $key['order_id'], $input['reference'] ?? null);

            if ($reference === null) {
                DB::rollBack();

                return $this->refusal(self::REFUSED_DUPLICATE_REFERENCE);
            }

            $now = now();

            $shipmentId = DB::table(self::TABLE)->insertGetId([
                'store_id' => $key['store_id'],
                'order_id' => $key['order_id'],
                'reference' => $reference,
                'carrier' => $this->text($input['carrier'] ?? null, 191),
                'tracking_number' => $this->text($input['tracking_number'] ?? null, 191),

                /*
                 * EVERY SHIPMENT STARTS AS A DRAFT, and the state is never taken from the caller.
                 * A request that could name `delivered` would record a delivery nobody dispatched;
                 * the machine's single steps are the only way through, and {@see transition()} is
                 * the only writer of this column after the insert.
                 */
                'state' => ShipmentState::DRAFT,
                'warehouse_id' => $this->warehouseOfThisStore($key['store_id'], $input['warehouse_id'] ?? null),
                'dispatched_at' => null,
                'delivered_at' => null,
                'cancelled_at' => null,
                'recorded_by' => is_numeric($actorId) && (int) $actorId > 0 ? (int) $actorId : null,
                'notes' => $this->text($input['notes'] ?? null, 16000),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $rows = [];

            foreach ($requested as $slot => $units) {
                $rows[] = [
                    'shipment_id' => $shipmentId,

                    // THE TWO DENORMALISED COLUMNS COME FROM THE SAME RESOLVED ORDER ROW the parent
                    // was written from, inside this transaction, so they cannot drift from it.
                    'store_id' => $key['store_id'],
                    'order_id' => $key['order_id'],
                    'line_key' => $slot,

                    /*
                     * RESOLVED FROM THE ORDER'S OWN LINE AND NEVER FROM THE REQUEST. A caller
                     * supplying `product_id` could attribute a parcel to a product the order does
                     * not carry — and a predicate built from caller-supplied values only compares
                     * the caller's own two numbers, which CLAUDE.md records four defects for.
                     */
                    'product_id' => (int) $answer['lines'][$slot]['product_id'],
                    'variant_id' => (int) $answer['lines'][$slot]['variant_id'],
                    'quantity' => $units,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::table(self::LINES)->insert($rows);

            DB::commit();
        } catch (\Throwable $theWriteFailed) {
            DB::rollBack();

            /*
             * `\Throwable` AND NOT `QueryException`, for the reason `OrderFulfilment::record()`
             * gives: a narrow catch defends against one CAUSE of the outcome rather than the
             * outcome. An absent column, a lost connection, a unique-key collision from a genuine
             * race and an `\Error` from the logger all end the same way, and the caller has to tell
             * the merchant nothing was stored.
             *
             * THE UNIQUE KEY IS CHECKED AGAIN HERE AND NOT ONLY ABOVE. `referenceFor()`'s SELECT is
             * the courteous answer; this is the authoritative one, because two requests inside their
             * own transactions can both pass that SELECT and only one can pass the index.
             */
            $duplicate = str_contains(strtolower($theWriteFailed->getMessage()), 'unique')
                || str_contains(strtolower($theWriteFailed->getMessage()), 'duplicate');

            Log::error('A shipment could not be recorded', [
                'store_id' => $key['store_id'],
                'order_id' => $key['order_id'],
                'lines' => count($requested),
                'duplicate_reference' => $duplicate,
                'error' => $theWriteFailed->getMessage(),
            ]);

            return $this->refusal($duplicate ? self::REFUSED_DUPLICATE_REFERENCE : self::REFUSED_WRITE_FAILED);
        }

        $this->reportAnyDivergence($key['store_id'], $key['order_id'], 'record');

        return [
            'outcome' => self::RECORDED,
            'shipment_id' => (int) $shipmentId,
            'reference' => $reference,
            'message' => null,
            'lines' => [],
        ];
    }

    /**
     * MOVE A SHIPMENT'S STATE. One legal step, by {@see ShipmentState::refusalFor()}.
     *
     * **THIS IS THE CONDITIONAL-UPDATE PATTERN, AND HERE IT FITS EXACTLY** — unlike
     * {@see record()}'s bound, which is an aggregate. The predicate carries the state the caller
     * read, so *"zero rows affected"* is the authoritative answer that somebody else moved it
     * first: a merchant and a courier webhook both dispatching the same parcel, or two taps on one
     * button. No lock is taken and none is needed, which is `ProductStockService`'s own argument.
     *
     * The three stamps are DERIVED from the target state and never taken from the caller, so they
     * cannot disagree with it.
     *
     * @param  mixed  $storeId
     * @param  mixed  $shipmentId
     * @param  mixed  $to
     * @param  mixed  $actorId
     * @return array{outcome: string, state: ?string, message: ?string}
     */
    public function transition($storeId, $shipmentId, $to, $actorId = null): array
    {
        if (! self::available()) {
            return ['outcome' => self::REFUSED_TABLE_ABSENT, 'state' => null, 'message' => null];
        }

        $shipment = $this->shipmentFor($storeId, $shipmentId);

        if ($shipment === null) {
            return ['outcome' => self::REFUSED_NOT_FOUND, 'state' => null, 'message' => null];
        }

        $from = is_string($shipment->state) ? $shipment->state : '';
        $refusal = ShipmentState::refusalFor($from, $to);

        if ($refusal !== null) {
            return ['outcome' => self::REFUSED_ILLEGAL_MOVE, 'state' => $from, 'message' => $refusal];
        }

        $now = now();
        $stamps = [
            ShipmentState::DISPATCHED => 'dispatched_at',
            ShipmentState::DELIVERED => 'delivered_at',
            ShipmentState::CANCELLED => 'cancelled_at',
        ];

        $update = ['state' => $to, 'updated_at' => $now];

        if (isset($stamps[$to])) {
            $update[$stamps[$to]] = $now;
        }

        try {
            $affected = DB::table(self::TABLE)
                ->where('store_id', (int) $shipment->store_id)
                ->where('id', (int) $shipment->id)
                ->where('state', $from)
                ->update($update);
        } catch (\Throwable $theWriteFailed) {
            Log::error('A shipment state could not be moved', [
                'store_id' => $shipment->store_id ?? null,
                'shipment_id' => $shipment->id ?? null,
                'from' => $from,
                'to' => $to,
                'error' => $theWriteFailed->getMessage(),
            ]);

            return ['outcome' => self::REFUSED_WRITE_FAILED, 'state' => $from, 'message' => null];
        }

        if ($affected < 1) {
            return [
                'outcome' => self::REFUSED_CONCURRENT_MOVE,
                'state' => $from,
                'message' => __('That shipment was changed by somebody else. Reload the order and try again.'),
            ];
        }

        $this->attribute($shipment, $from, $to, $actorId);
        $this->reportAnyDivergence((int) $shipment->store_id, (int) $shipment->order_id, 'transition');

        return ['outcome' => self::MOVED, 'state' => (string) $to, 'message' => null];
    }

    /* ─────────────────────────────────────────────────────────────────── THE ARITHMETIC */

    /**
     * The whole answer for a resolved order row.
     *
     * Private, and taking the ROW rather than the ids, so that {@see record()} computes the figures
     * from the row it has already locked rather than issuing a second, unlocked read of the same
     * order — which is where a race would reappear after all the trouble of taking the lock.
     *
     * @return array<string, mixed>
     */
    private function answerFor(object $order): array
    {
        $storeId = (int) $order->store_id;
        $orderId = (int) $order->id;

        $lines = $this->shippableLines($order);

        if ($lines === null) {
            return [
                'available' => true,
                'found' => true,
                'readable' => false,
                'order_status' => $order->delivered_status ?? null,
                'lines' => [],
                'ordered' => 0,
                'shippable' => 0,
                'shipped' => 0,
                'remaining' => 0,
                'fulfilment' => ShipmentState::ORDER_UNSHIPPED,
                'live_shipments' => 0,
                'departed_shipments' => 0,
                'reconciliation' => ShipmentState::RECONCILED_AGREES,
                'diverges' => false,
            ];
        }

        $committed = $this->committedUnits($storeId, $orderId);

        if ($committed === null) {
            /*
             * FAILS CLOSED. See the class docblock's failure posture: reporting "nothing shipped"
             * for a read that could not answer would hand back the whole order's headroom for units
             * that may already have gone.
             */
            return [
                'available' => true,
                'found' => true,
                'readable' => false,
                'order_status' => $order->delivered_status ?? null,
                'lines' => [],
                'ordered' => 0,
                'shippable' => 0,
                'shipped' => 0,
                'remaining' => 0,
                'fulfilment' => ShipmentState::ORDER_UNREADABLE,
                'live_shipments' => 0,
                'departed_shipments' => 0,
                'reconciliation' => ShipmentState::RECONCILED_UNREADABLE,
                'diverges' => true,
            ];
        }

        $ordered = 0;
        $shippable = 0;
        $shipped = 0;

        foreach ($lines as $slot => $line) {
            $onLine = (int) ($committed['lines'][$slot] ?? 0);

            $lines[$slot]['shipped'] = $onLine;
            $lines[$slot]['remaining'] = max(0, $line['shippable'] - $onLine);

            $ordered += $line['ordered'];
            $shippable += $line['shippable'];
            $shipped += $onLine;
        }

        $fulfilment = ShipmentState::fulfilmentOf($shippable, $shipped);
        $reconciliation = ShipmentState::reconcile(
            $fulfilment,
            $order->delivered_status ?? null,
            $committed['live_shipments'],
            $committed['departed_shipments']
        );

        return [
            'available' => true,
            'found' => true,
            'readable' => true,
            'order_status' => $order->delivered_status ?? null,
            'lines' => $lines,
            'ordered' => $ordered,
            'shippable' => $shippable,
            'shipped' => $shipped,
            'remaining' => max(0, $shippable - $shipped),
            'fulfilment' => $fulfilment,
            'live_shipments' => $committed['live_shipments'],
            'departed_shipments' => $committed['departed_shipments'],
            'reconciliation' => $reconciliation,
            'diverges' => ShipmentState::isDivergence($reconciliation),
        ];
    }

    /**
     * WHAT EACH LINE OF THIS ORDER LEGITIMATELY HAS LEFT TO SHIP, BEFORE SHIPMENTS.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * THE RULING'S *"legitimate remaining quantities"*, AND THE THREE SUBTRACTIONS
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * `ordered` IS `qty + refunded_qty`, NOT `qty`. The two shipped return doors write the line
     * differently and both shapes are live: `Order::performProductReturn()` keeps `qty` and sets
     * `return = 1`, while a refund request MOVES units off `qty` into `refunded_qty` — which
     * `Order::creditableReturnQty()`'s docblock describes as *"a line whose units a refund request
     * has already taken off (`qty` 0, `refunded_qty` N)"*. So the quantity the customer BOUGHT is
     * the sum, and reading `qty` alone would silently shrink the order as returns were recorded.
     *
     * `withdrawn` IS `max(returned, exchanged)` AND NOT THEIR SUM, which is the one piece of
     * arithmetic here that is easy to get wrong in the expensive direction. `OrderExchange::record()`
     * bounds its `units` by what the line records as returned
     * (`REFUSED_UNITS_EXCEED_RETURN`), so **exchanged units are a SUBSET of returned units and are
     * never additional**. Summing them would double-subtract: a line of 5 with 2 returned and an
     * exchange of those same 2 would report 1 shippable where 3 really remain, and a merchant would
     * be refused a shipment they are entitled to make. The `max()` is exact for the ordinary case
     * AND still refuses a hand-written exchange row claiming more units than the return banked,
     * which is the only way the two figures can диverge — `test_over_shipping_beyond_what_an_exchange_left_is_refused`
     * drives exactly that shape.
     *
     * A CANCELLED OR RETURNED ORDER WITHDRAWS EVERY UNIT OF EVERY LINE, from the order's own
     * `delivered_status`. `FulfilmentStateMachine::TERMINAL` is the published set — reused rather
     * than re-listed, so the two cannot drift.
     *
     * **THE EXCHANGE MATCH IS ON `(product_id, variant_id)` AND NOT ON `line_key`, WHICH IS
     * CONSERVATIVE AND IS SAID SO RATHER THAN HIDDEN.** `order_exchanges` records no line key — its
     * unique index is `(store, order, product, variant)` — so where an order carries the same
     * product and variant on two lines, an exchange against it is subtracted from BOTH. That
     * narrows the headroom and never widens it, which is the direction a bound must err in, and
     * closing it properly means a line key on that table, i.e. a change to `order_exchanges`.
     *
     * @return array<string, array<string, mixed>>|null  `null` when the lines or the exchanges
     *                                                   could not be read — see the failure posture
     */
    private function shippableLines(object $order): ?array
    {
        $stored = json_decode((string) ($order->product_json ?? ''), true);

        if (! is_array($stored) || $stored === []) {
            return null;
        }

        /*
         * `Order::order_detail()` wraps an order whose `product_json` decoded to a single
         * ASSOCIATIVE line into a list, and this has to agree with it or the keys the screen offers
         * and the keys stored here would be different lists.
         */
        if (isset($stored['id']) || isset($stored['product_id'])) {
            $stored = [$stored];
        }

        $closed = in_array($this->knownStatus($order->delivered_status), FulfilmentStateMachine::TERMINAL, true);

        $exchanged = $this->exchangedUnits((int) $order->store_id, (int) $order->id);

        if ($exchanged === null) {
            return null;
        }

        $lines = [];

        foreach ($stored as $slot => $line) {
            if (! is_array($line)) {
                return null;
            }

            $productId = filter_var($line['product_id'] ?? ($line['id'] ?? null), FILTER_VALIDATE_INT);

            /*
             * A LINE WITH NO PRODUCT IS NOT A READABLE RECORD, and the whole order is refused rather
             * than the line skipped. `Order::linesAreReturnable()` takes the same posture for the
             * same reason: a POS order's lines are `{name, quantity, ...}` with no `product_id`, and
             * half-shipping such an order would record a parcel against lines nobody can identify.
             */
            if ($productId === false || $productId <= 0) {
                return null;
            }

            $quantity = $line['qty'] ?? ($line['quantity'] ?? null);
            $onLine = is_numeric($quantity) ? max(0, (int) $quantity) : null;

            if ($onLine === null) {
                return null;
            }

            $variantId = filter_var($line['variant_id'] ?? 0, FILTER_VALIDATE_INT);
            $variantId = $variantId === false ? 0 : max(0, $variantId);

            $banked = isset($line['refunded_qty']) && is_numeric($line['refunded_qty'])
                ? max(0, (int) $line['refunded_qty'])
                : 0;

            $ordered = $onLine + $banked;

            // `return = 1` flags the units still on the line as returned -- the shape
            // `OrderExchange::returnedUnitsOnLine()` reads.
            $returned = $banked + ((int) ($line['return'] ?? 0) === 1 ? $onLine : 0);

            $swapped = (int) ($exchanged[$productId . '|' . $variantId] ?? 0);

            $withdrawn = $closed ? $ordered : max($returned, $swapped);

            $lines[(string) $slot] = [
                'line_key' => (string) $slot,
                'product_id' => $productId,
                'variant_id' => $variantId,
                'name' => is_string($line['name'] ?? null) ? $line['name'] : null,
                'ordered' => $ordered,
                'withdrawn' => min($ordered, $withdrawn),
                'shippable' => max(0, $ordered - $withdrawn),

                // Filled in by `answerFor()` once the committed units are known.
                'shipped' => 0,
                'remaining' => 0,
            ];
        }

        return $lines === [] ? null : $lines;
    }

    /**
     * UNITS OF THIS ORDER ON SHIPMENTS THAT HOLD THEM, per line, and how many such shipments.
     *
     * **THE STATE PREDICATE IS `(state IS NULL OR state <> 'cancelled')` AND NOT `<> 'cancelled'`,
     * WHICH IS NOT PEDANTRY.** `ShipmentState::commitsUnits()` answers true for every value except
     * `cancelled`, including a value it does not recognise, because an unknown state must REDUCE the
     * headroom rather than widen it. In SQL `NULL <> 'cancelled'` evaluates to NULL and the row is
     * excluded — the exact inversion of that rule. The column is `NOT NULL`, but production's
     * connection is `'strict' => false`, so a write could coerce one in, and the two predicates
     * disagreeing is how a NULL state would become free shipping capacity.
     *
     * @return array{lines: array<string, int>, live_shipments: int}|null  null when it cannot be read
     */
    private function committedUnits(int $storeId, int $orderId): ?array
    {
        try {
            $rows = DB::table(self::LINES . ' as l')
                ->join(self::TABLE . ' as s', 's.id', '=', 'l.shipment_id')
                ->where('l.store_id', $storeId)
                ->where('l.order_id', $orderId)
                ->where('s.store_id', $storeId)
                ->where(function ($live) {
                    $live->whereNull('s.state')->orWhere('s.state', '<>', ShipmentState::CANCELLED);
                })
                ->get(['l.line_key', 'l.quantity', 'l.shipment_id']);
        } catch (\Throwable $theReadFailed) {
            Log::warning('The shipped units of an order could not be read, so no shipment may be recorded against it', [
                'store_id' => $storeId,
                'order_id' => $orderId,
                'error' => $theReadFailed->getMessage(),
                'decision' => 'INV-008',
            ]);

            return null;
        }

        $lines = [];
        $shipments = [];

        foreach ($rows as $row) {
            $slot = (string) $row->line_key;
            $lines[$slot] = ($lines[$slot] ?? 0) + max(0, (int) $row->quantity);
            $shipments[(int) $row->shipment_id] = true;
        }

        /*
         * A LIVE SHIPMENT WITH NO LINES IS STILL A LIVE SHIPMENT, so the two counts below are taken
         * from the PARENT table rather than from the join above. `reconcile()` reads both, and a
         * parcel whose line rows were lost is exactly the case a merchant most needs told about.
         *
         * **THE STATES ARE PULLED ONCE AND COUNTED IN PHP, not asked for as two `count()` queries**,
         * for the same reason the join above is one statement: two reads of one table in one answer
         * can disagree with each other, and the second would be a second place to forget the store
         * predicate.
         *
         * LIVE and DEPARTED ARE DIFFERENT QUESTIONS and this is where that distinction is measured:
         * live is *not cancelled* (a `draft` counts, because its units are committed), departed is
         * *dispatched or delivered* (a `draft` does not, because the box is still on the bench).
         * `ShipmentState::DEPARTED`'s own docblock records what conflating them cost.
         */
        try {
            $states = DB::table(self::TABLE)
                ->where('store_id', $storeId)
                ->where('order_id', $orderId)
                ->pluck('state')
                ->all();
        } catch (\Throwable $theCountFailed) {
            return null;
        }

        $live = 0;
        $departed = 0;

        foreach ($states as $state) {
            /*
             * FAIL-CLOSED ON AN UNKNOWN STATE, matching `ShipmentState::commitsUnits()`: anything
             * that is not the cancelled literal counts as live. `null` included — in SQL
             * `NULL <> 'cancelled'` is NULL, so a predicate would have EXCLUDED such a row, which is
             * the exact inversion of the rule.
             */
            if (! is_string($state) || $state !== ShipmentState::CANCELLED) {
                $live++;
            }

            if (is_string($state) && in_array($state, ShipmentState::DEPARTED, true)) {
                $departed++;
            }
        }

        return ['lines' => $lines, 'live_shipments' => $live, 'departed_shipments' => $departed];
    }

    /**
     * Units withdrawn from this order's lines by a recorded exchange, keyed `productId|variantId`.
     *
     * **THE MISSING TABLE IS `[]` AND A FAILED READ IS `null`, AND THE DISTINCTION IS THE WHOLE
     * POINT** — `OrderExchange::productsAlreadyExchanged()` states it in capitals for its own
     * caller. With no `order_exchanges` table no exchange can ever have been recorded, so nothing is
     * withdrawn and this is a complete answer; failing closed on it would refuse every shipment on
     * every installation that has not run that migration, a lockout dressed as caution.
     *
     * @return array<string, int>|null
     */
    private function exchangedUnits(int $storeId, int $orderId): ?array
    {
        if (! OrderExchange::available()) {
            return [];
        }

        try {
            $rows = DB::table(OrderExchange::TABLE)
                ->where('store_id', $storeId)
                ->where('original_order_id', $orderId)
                ->get(['product_id', 'variant_id', 'units']);
        } catch (\Throwable $theReadFailed) {
            Log::warning('The units an exchange withdrew from an order could not be read; no shipment may be recorded against it', [
                'store_id' => $storeId,
                'order_id' => $orderId,
                'error' => $theReadFailed->getMessage(),
                'decision' => 'INV-008',
            ]);

            return null;
        }

        $units = [];

        foreach ($rows as $row) {
            $slot = (int) $row->product_id . '|' . (int) $row->variant_id;
            $units[$slot] = ($units[$slot] ?? 0) + max(0, (int) $row->units);
        }

        return $units;
    }

    /* ────────────────────────────────────────────────────────── THE RECONCILIATION REPORT */

    /**
     * SAY OUT LOUD WHEN THIS ORDER'S SHIPMENTS AND ITS `delivered_status` DISAGREE.
     *
     * The second half of the ruling's *"so the two cannot silently disagree"*. The screen prints the
     * verdict on every view; this logs it at the two moments something CHANGED, which is bounded
     * (one line per write, never one per page view) and is the moment a human can act.
     *
     * **IT REPAIRS NOTHING AND WRITES NOTHING TO `orders`.** Choosing which side is authoritative is
     * open question `H4` and the owner's; a reconciliation that moved `delivered_status` would be the
     * parallel order engine the ruling forbids, and would do it on a column the shipped Flutter app
     * renders.
     */
    private function reportAnyDivergence(int $storeId, int $orderId, string $door): void
    {
        try {
            $answer = $this->remainingFor($storeId, $orderId);
        } catch (\Throwable $theCheckFailed) {
            // The write already stands. A reporting failure must not undo it, nor raise: the
            // direction `OrderEntitlementReversal::reverseOrLog()` argues for at length.
            return;
        }

        if (empty($answer['diverges'])) {
            return;
        }

        Log::warning('The recorded shipments of an order and its order status disagree', [
            'store_id' => $storeId,
            'order_id' => $orderId,
            'door' => $door,
            'verdict' => $answer['reconciliation'],
            'shipment_fulfilment' => $answer['fulfilment'],
            'delivered_status' => $answer['order_status'],
            'shippable' => $answer['shippable'],
            'shipped' => $answer['shipped'],
            'decision' => 'INV-008',
        ]);
    }

    /* ───────────────────────────────────────────────────────────────────────────── HELPERS */

    /**
     * The order row of THIS store, raw, optionally locked.
     *
     * **A RAW `DB::table('orders')` READ AND NOT `Order::find()`**, for two reasons that agree:
     * `Order` is `Cachable`, so a model read can serve a row from before another door's write — and
     * `Order` registers no `StoreScope` and is absent from `config/tenancy.php`'s `scoped_models`, so
     * `find()` would reach every tenant's orders and the predicate has to be written anyway.
     * `lockForUpdate()` needs the builder in any case.
     */
    private function orderRow(int $storeId, int $orderId, bool $lock = false): ?object
    {
        try {
            $query = DB::table('orders')
                ->where('store_id', $storeId)
                ->where('id', $orderId);

            if ($lock) {
                $query->lockForUpdate();
            }

            return $query->first(['id', 'store_id', 'product_json', 'delivered_status', 'product_order_id']);
        } catch (\Throwable $theReadFailed) {
            Log::warning('An order could not be read for its shipments', [
                'store_id' => $storeId,
                'order_id' => $orderId,
                'error' => $theReadFailed->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The reference to store, or `null` when the merchant's own is already taken in this store.
     *
     * A GENERATED REFERENCE IS NOT A FALLBACK TO SILENCE: it is what a merchant who does not use
     * waybill numbers gets, and it has to be unique too, so the generator counts this order's
     * existing parcels and then verifies. The courteous SELECT here is not the control — the unique
     * index is, and {@see record()}'s catch reads it.
     *
     * @param  mixed  $wanted
     */
    private function referenceFor(int $storeId, int $orderId, $wanted): ?string
    {
        $given = is_scalar($wanted) ? trim((string) $wanted) : '';

        if ($given !== '') {
            $reference = mb_substr($given, 0, self::REFERENCE_MAX);

            return $this->referenceIsFree($storeId, $reference) ? $reference : null;
        }

        $existing = DB::table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('order_id', $orderId)
            ->count();

        for ($attempt = 1; $attempt <= 50; $attempt++) {
            $candidate = 'SH-' . $orderId . '-' . ($existing + $attempt);

            if ($this->referenceIsFree($storeId, $candidate)) {
                return $candidate;
            }
        }

        // Fifty collisions on a generated name means something is wrong with the store's data
        // rather than with this request; the merchant's own reference still works.
        return null;
    }

    private function referenceIsFree(int $storeId, string $reference): bool
    {
        return ! DB::table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('reference', $reference)
            ->exists();
    }

    /**
     * THE MULTI-WAREHOUSE COORDINATION POINT. The warehouse id, only if it is this store's.
     *
     * `INV-008`'s plan clause is *split fulfilment ACROSS WAREHOUSES and partial shipments*, so a
     * parcel may name the depot it left from. The ownership question is asked through
     * {@see WarehouseInventory::ownsWarehouse()} — that workstream's own rule rather than a second
     * copy of it — of the ORDER's store, which arrives as an argument from the order row.
     *
     * A foreign or unknown warehouse answers `null`: the attribution is dropped and the shipment the
     * merchant actually made still lands, the direction `OrderFulfilment::warehouseOfThisStore()`
     * and `WarehouseInventory::sourceFrom()` both take. **It moves no stock** — see the class
     * docblock's property 2.
     *
     * @param  mixed  $warehouseId
     */
    private function warehouseOfThisStore(int $storeId, $warehouseId): ?int
    {
        $id = filter_var($warehouseId, FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0 || ! WarehouseInventory::available()) {
            return null;
        }

        return WarehouseInventory::ownsWarehouse($storeId, $id) ? $id : null;
    }

    /** Trim, collapse an empty string to null, and cut to the column's width. */
    private function text($value, int $max): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    /**
     * `delivered_status` as one of the nine integers, or null.
     *
     * `ShipmentState::reconcile()` asks the same question of the same column and both have to agree,
     * so neither casts: CLAUDE.md records that `(int) '-'` is 0 while `'-' == 0` is false under PHP
     * 8, and `Api\ApiController` writes that literal into this column.
     *
     * @param  mixed  $deliveredStatus
     */
    private function knownStatus($deliveredStatus): ?int
    {
        $status = filter_var($deliveredStatus, FILTER_VALIDATE_INT);

        return $status === false ? null : $status;
    }

    /** The audit trail. A failure to attribute never undoes the move it was attributing. */
    private function attribute(object $shipment, string $from, string $to, $actorId): void
    {
        try {
            \App\Models\AuditLog::record(
                'order.shipment_state',
                null,
                ['state' => $from],
                [
                    'state' => $to,
                    'shipment_id' => (int) $shipment->id,
                    'reference' => $shipment->reference ?? null,
                    'order_id' => (int) $shipment->order_id,
                    'store_id' => (int) $shipment->store_id,
                    'actor_id' => is_numeric($actorId) ? (int) $actorId : null,
                ]
            );
        } catch (\Throwable $theAttributionFailed) {
            Log::error('A shipment state change could not be attributed; the move itself stands', [
                'shipment_id' => $shipment->id ?? null,
                'error' => $theAttributionFailed->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $lines
     * @return array{outcome: string, shipment_id: ?int, reference: ?string, message: ?string, lines: array<string, array<string, mixed>>}
     */
    private function refusal(string $outcome, ?int $shipmentId = null, ?string $message = null, array $lines = []): array
    {
        return [
            'outcome' => $outcome,
            'shipment_id' => $shipmentId,
            'reference' => null,
            'message' => $message,
            'lines' => $lines,
        ];
    }

    /**
     * The two key values as positive integers, or `null` when either is not one.
     *
     * @param  mixed  $storeId
     * @param  mixed  $orderId
     * @return array{store_id: int, order_id: int}|null
     */
    private function orderKey($storeId, $orderId): ?array
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);
        $order = filter_var($orderId, FILTER_VALIDATE_INT);

        if ($store === false || $store <= 0 || $order === false || $order <= 0) {
            return null;
        }

        return ['store_id' => $store, 'order_id' => $order];
    }
}
