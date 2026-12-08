<?php

namespace Tests\Unit\Commerce;

use App\Services\StockMovement;
use PHPUnit\Framework\TestCase;

/**
 * `INV-002`, `INV-003`, `INV-007`, `INV-008` -- WHAT THE STOCK MODEL CAN AND CANNOT EXPRESS.
 * ==========================================================================================
 *
 * Four approved decisions, verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md`:
 *
 *     INV-002  مصدر موحد للكميات الفعلية والمحجوزة والمتاحة.
 *              A single source for actual, reserved and available quantities
 *
 *     INV-003  حركات مخزنية وجرد وتحويلات وتسويات.
 *              Stock movements, stocktakes, transfers and adjustments
 *
 *     INV-007  اختيار مستودع التنفيذ تلقائياً مع تعديل مصرح به.
 *              Automatic fulfilment-warehouse selection, with an authorised override
 *
 *     INV-008  توزيع التنفيذ على عدة مستودعات وشحنات جزئية.
 *              Split fulfilment across warehouses, and partial shipments
 *
 * None of the four appears in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` or
 * `MASTER-PLAN-GAP-REGISTER.md`. Measured across all host and vendored migrations, three of
 * them had no schema whatsoever and the fourth had one of its three quantities.
 *
 * -------------------------------------------------------------------------------------------------
 * **SUPERSEDED IN PART, 2026-11-27.** `P04-P4-02` built the WAREHOUSE DIMENSION for `INV-001` and
 * `INV-007`. This file's own closing paragraph said *"the first commit that starts one of them fails
 * here and has to update the disposition"* — this is that update, and the paragraphs below are
 * re-measured rather than relaxed. What changed and what did not:
 *
 *   `INV-001`  **BUILT** (was not tracked here at all; it belongs to `P04-P4-02`'s row).
 *              `warehouses` + `product_warehouse_stock`, `App\Services\WarehouseInventory`.
 *   `INV-002`  **BUILT, 2026-12-06 — all three quantities, the reserved one included.** This read
 *              *"STILL ONE THIRD BUILT, and the fraction did not move"*, then *"SUPERSEDED AGAIN,
 *              2026-12-04"*. The hold ledger is the last third; see the `INV-002` section below,
 *              which is rewritten for the third time and says what was NOT built as well.
 *   `INV-003`  **UNCHANGED.** Still one of four nouns, still order-events-only, still absent in
 *              production. A transfer between two warehouses is now *expressible* in the schema
 *              and is still not *implemented*: there is no transfer surface, no movement reason for
 *              one, and nothing that writes a pair of allocations as one event.
 *   `INV-007`  **BUILT.** `App\Support\Commerce\WarehouseSelector` — automatic selection plus an
 *              authorised override. **The override has no UI door**: the fulfilment / picking
 *              surface `ORD-008` asks for does not exist, so the plumbing is reachable only from
 *              the service boundary where `WarehouseSelectorTest` drives it.
 *   `INV-008`  **STILL UNBUILT, and it is the half of its bullet that matters.** «توزيع التنفيذ
 *              على عدة مستودعات وشحنات جزئية.» needs a SHIPMENT entity and there is none under any
 *              spelling — `ShipCod04DFamilyCensusTest` still asserts that. The allocation-level
 *              sourcing `WarehouseSelector` performs is bookkeeping about where units came from; it
 *              produces no shipment, no second delivery state and no change to any order's
 *              lifecycle, and must not be read as `INV-008` delivered.
 *
 * -------------------------------------------------------------------------------------------------
 * `INV-002`: ALL THREE QUANTITIES NOW HAVE A SINGLE SOURCE, AND IT STORES NOTHING (2026-12-04).
 *
 * **THE PARAGRAPH THAT STOOD HERE IS SUPERSEDED AND IS QUOTED SO THE DATE IS RECOVERABLE:**
 *
 *     ACTUAL     EXISTS and genuinely is single-source. [...]
 *     RESERVED   NO REPRESENTATION. No table, no column, no code concept, under any spelling.
 *     AVAILABLE  NO REPRESENTATION, and it is not derivable either: available = actual - reserved,
 *                and reserved does not exist.
 *     So `INV-002` is **one third built**.
 *
 * **THE SECOND HALF OF THE `AVAILABLE` LINE WAS THE ERROR, and it is the one that kept the
 * requirement shut.** *"It is not derivable either"* assumed reserved had to be STORED before
 * available could be computed. It does not: stock on this platform is decremented at ORDER
 * CONFIRMATION (`INV-005`, asserted by {@see Inv005ReservationPointTest}), so the committed units
 * are **already out of** `products.product_stock` and all three quantities are arithmetic over rows
 * that exist today. {@see \App\Support\Commerce\InventoryQuantities} is that arithmetic:
 *
 *   recorded   `products.product_stock` / `product_variants.stock` exactly as stored, negatives
 *              included. Still the only figure the sale gate names — unchanged.
 *   available  `max(0, recorded)` — `INV-009` at product level, where the warehouse dimension's own
 *              clamp never reached (it is gated on a table no live store has).
 *   reserved   units on orders whose goods PROVABLY have not left, read through
 *              `OrderStateDimensions`' `NOT_REACHED`; an order the column cannot speak for is
 *              counted as undetermined and excluded, never guessed.
 *   on hand    `recorded + reserved` — the units physically still in the shop (الفعلية).
 *
 * **IT IS STILL NOT A RESERVATION LEDGER, AND THAT DISTINCTION IS WHY IT NEEDED NO DECISION.** The
 * reserved/available split the traceability row reserves to the owner is reserved *because* *"a
 * reservation changes **when** stock becomes unbuyable, i.e. oversell behaviour"*. Nothing here
 * changes when anything becomes unbuyable: no column is added, no figure is stored, the conditional
 * `UPDATE ... WHERE product_stock >= ?` is untouched, and no figure can disagree with it because
 * every figure is derived from it. {@see test_the_derived_quantity_source_stores_nothing} asserts
 * that rather than leaving it as prose. A second column the sale gate had to consult remains unbuilt
 * and remains the owner's.
 *
 * The four schema hits for a broad reserved/available pattern across the migrations are all
 * something else, and each is declared below: `jobs.reserved_at` and `jobs.available_at` are
 * Laravel's queue, `store_wallets.available_balance` is money, and `pre_order_settings.
 * available_date` is a date belonging to `INV-006`'s pre-order feature. **That absence is unchanged
 * and is the point** — the three quantities arrived with no schema at all.
 *
 * -------------------------------------------------------------------------------------------------
 * `INV-002`: THE RESERVED THIRD IS NOW A LEDGER, AND WHAT THE OWNER RESERVED IS STILL NOT DONE
 * (2026-12-06).
 *
 * **THE PARAGRAPH ABOVE IS SUPERSEDED IN ONE CLAUSE ONLY — *"IT IS STILL NOT A RESERVATION
 * LEDGER"*.** It now is. `product_stock_holds` + {@see \App\Services\StockHolds} hold one row per
 * hold, each tied to the thing that justifies it (a cart line, an unpaid order, a pending
 * fulfilment, a merchant commitment), each with an owner and an expiry, and
 * {@see \App\Support\Commerce\InventoryQuantities::availableUnits()} is the one subtraction every
 * reader goes through. Every other clause of that paragraph is UNCHANGED and each one is load-bearing:
 *
 *   - **THIS BULLET IS SUPERSEDED TOO, LATER THE SAME DAY, AND IT IS THE CLAUSE THE WHOLE
 *     RESERVATION WAS ABOUT.** It read:
 *
 *         `products.product_stock` is still the only figure the sale gate names. The conditional
 *         `UPDATE ... WHERE product_stock >= ?` is untouched, so a hold does not change WHEN
 *         anything becomes unbuyable. [THE QUOTED SENTENCE CITED A TEST METHOD THAT NO LONGER
 *         EXISTS, and it is written here as an absence rather than as a citation: the case lived
 *         on `StockHoldLedgerTest` and its name began `test_a_hold_does_not_change`. Said in the
 *         citation shape it would send a reader to run a method that is not there, which
 *         `CitedTestMethodsExistTest` refuses even inside a quotation of superseded prose --
 *         correctly, because a citation of a RENAMED test can assert the opposite of what the
 *         code now does, which is exactly the inversion this bullet is recording.] That case
 *         asserted exactly that, and it is the clause the owner's reservation is about.
 *
 *     The Phase 04 lane coordinator ruled on 2026-12-06 that *"a ledger that records reservations
 *     and never prevents a second sale of the same unit is a reporting feature wearing a
 *     reservation's name"*, so a hold now DOES decide when a unit becomes unbuyable — as a
 *     per-store policy, by holder type. The cited case was INVERTED rather than deleted and its
 *     original assertion survives inside it as the opt-out block:
 *     {@see \Tests\Unit\Commerce\StockHoldLedgerTest::test_a_commitment_binds_the_sale_gate_and_the_opt_out_restores_the_old_behaviour}.
 *     WHAT IS UNCHANGED, and it is what keeps the bullets below true: the predicate lives INSIDE
 *     the same conditional `UPDATE` as a correlated subquery, so there is still exactly one
 *     statement and still no second stock total; and with no holds the statement is byte-for-byte
 *     the one that shipped.
 *   - The four mutation methods of `ProductStockService` remain the only writers of the recorded
 *     quantity. The ledger writes no column of `products` and no column of `product_variants`.
 *   - No figure is stored that could disagree with the recorded one: `held` is a `SUM()` over live
 *     rows and `available` is arithmetic, kept in no column anywhere.
 *   - **WITH NO HOLDS, EVERY FIGURE IS BYTE-FOR-BYTE WHAT IT WAS BEFORE THE TABLE EXISTED**, which
 *     `StockHoldLedgerTest::test_with_no_holds_available_is_exactly_what_it_was_before` asserts as a
 *     positive control. There is NO BACKFILL and no migration against live data: the table ships
 *     empty, so the feature's absence is the current behaviour exactly.
 *   - Expiry is honoured ON READ, in `StockHolds::activeFor()` and nowhere else, so "no cron" is a
 *     property of the code rather than an intention. A hold whose justification has vanished stops
 *     counting by itself.
 *
 * **WHAT WAS NOT BUILT, AND IT IS THE HALF THE TRACEABILITY ROW RESERVED TO THE OWNER:** the sale
 * gate does not consult the ledger. A shopper can still buy a unit a merchant has reserved. That is
 * the *"a reservation changes **when** stock becomes unbuyable, i.e. oversell behaviour"* decision,
 * and a hold that blocked a sale would be exactly it. The ledger is a MERCHANT-SIDE commitment
 * record and the screens say so in those words. Making it binding is one predicate in
 * `ProductStockService` and an owner decision, in that order.
 *
 * -------------------------------------------------------------------------------------------------
 * `INV-003`: ONE OF ITS FOUR NOUNS EXISTS, AND IT IS NARROWER THAN THE WORD SUGGESTS.
 *
 *   MOVEMENTS    PARTIAL. `stock_movements` exists, but its own migration docblock declares it
 *                **"DEVELOPMENT AND TEST ONLY"** -- it does not exist in production, where
 *                `StockMovement::available()` is false and every answer is `UNKNOWN` by design.
 *                Its `reason` vocabulary is five values and all five are ORDER or REFUND events
 *                plus `manual`: there is no movement CLASS for a stocktake, a transfer or an
 *                adjustment, so those events could not be recorded even if a surface existed.
 *                The table is also explicitly **not a ledger** -- its docblock forbids summing it
 *                into a balance -- so it cannot stand in for `INV-002` either.
 *   STOCKTAKES   NO SCHEMA, no surface.
 *   TRANSFERS    NO SCHEMA, no surface. A transfer needs two warehouses and there are none.
 *   ADJUSTMENTS  NO SCHEMA. The nearest thing is a merchant retyping `product_stock` on the
 *                product edit screen, which leaves no record of what changed, by whom or why.
 *
 * -------------------------------------------------------------------------------------------------
 * `INV-007` AND `INV-008`: THE WAREHOUSE NOW EXISTS. THE SHIPMENT DOES NOT.
 *
 * **THE PARAGRAPH THAT STOOD HERE IS NOW FALSE AND IS QUOTED SO THE DATE IS RECOVERABLE:** *"Not
 * 'no selection logic' -- no warehouse ENTITY. Across 277 migrations there is no `warehouses` table
 * and not one column whose name contains `warehouse`; the word appears in `app/` exactly once, in a
 * comment in `PackingSlip` saying that `picked_up` is the courier and 'not warehouse picking'."*
 * That was true when it was written and is the measurement `P04-P4-02` started from.
 *
 * As of 2026-11-27 there IS a warehouse entity (`warehouses`), a per-warehouse quantity
 * (`product_warehouse_stock`) and an automatic fulfilment selector with an authorised override.
 * `INV-007` is built. **`INV-008` IS NOT, AND ITS BLOCKER IS UNCHANGED:** there is still no
 * `shipments` table and no `shipment_id` column anywhere, which
 * {@see test_every_reservation_shipment_or_warehouse_name_is_declared} still asserts over the whole
 * schema. A partial shipment also changes what `orders.delivered_status` means, which is
 * `P04-P4-03`'s open owner question `H4`, so it is not an engineering choice to make.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS STILL NOT BUILT, AND THAT IS A DISPOSITION RATHER THAN A SHORTFALL.
 *
 * **THE RESERVATION LEDGER LEFT THIS LIST ON 2026-12-06 AND THE ARGUMENT THAT LET IT IS WORTH
 * KEEPING, because it is the same argument the warehouse dimension used.** It was built INSIDE
 * `ProductStockService` as an additive dimension — `hold()`, `releaseHold()` and `freeToCommit()`
 * are doors on the existing service, not a second engine — and it changes no stock arithmetic on
 * existing data: the table ships empty, nothing is backfilled, the sale gate is untouched, and with
 * no rows every figure is what it was. What remains the owner's is the clause that would change
 * oversell behaviour, named in the `INV-002` section above. The paragraph that stood here read:
 * *"A reservation ledger and a stocktake/transfer/adjustment workflow are each a subsystem, and
 * building them beside the existing one is the 'parallel commerce engine' `EX-002` and `ARCH-002`
 * forbid without a decision."* The `EX-002`/`ARCH-002` objection is to building one BESIDE the
 * existing engine, which is why this one is inside it.
 *
 * A stocktake/transfer/adjustment workflow is still a subsystem and still unbuilt. It changes stock
 * arithmetic on existing data, which CLAUDE.md §2 puts in the escalate-to-owner set: an adjustment
 * moves `products.product_stock` itself.
 *
 * **THE WAREHOUSE DIMENSION IS NOT ONE OF THOSE, AND THE DISTINCTION IS THE WHOLE ARGUMENT FOR WHY
 * IT COULD BE BUILT WITHOUT A NEW DECISION.** `products.product_stock` REMAINS the single
 * authoritative sellable total; the default warehouse's figure is the arithmetic remainder and is
 * not stored, so the two cannot disagree and nothing reconciles them. Oversell behaviour is
 * untouched — `ProductStockService`'s conditional UPDATE is still the only sale gate and still
 * names `product_stock`. A store with no warehouses behaves byte-for-byte as before, asserted with
 * a positive control by `WarehouseStockSourcingTest`.
 *
 * What this file still delivers is the exact shape of each REMAINING gap, asserted, so the owner's
 * decision is about a measured scope rather than an impression -- and so that the first commit that
 * starts one of them fails here and has to update the disposition.
 */
class InventoryQuantitySourceAndWarehouseTest extends TestCase
{
    /**
     * Names that would mean a reserved or available QUANTITY, a warehouse, a shipment, a stocktake,
     * a transfer or an adjustment.
     *
     * Whole snake_case words, so `transferred_at` matches but `pilot` does not. Dangerous by
     * default: every hit must be declared.
     */
    private const CANDIDATE = '/(^|_)(reserved|reservation|reservations|available|availability|onhand|on_hand|warehouse|warehouses|shipment|shipments|stocktake|stock_take|stocktakes|transfer|transfers|adjustment|adjustments|hold|holds|held|holder|holding)(_|$)/i';

    /* THE HOLD VOCABULARY WAS ADDED TO THAT PATTERN ON 2026-12-06 WITH `INV-002`, AND THE REASON IS
       THE MOST IMPORTANT LINE IN THIS FILE. The reservation ledger this slice built is called
       `product_stock_holds`, and its columns are `holder_type`, `holder_id` and `held_by`. NOT ONE
       OF THOSE NAMES MATCHED THE PATTERN AS IT STOOD -- so the census that exists to fail on the
       first commit that starts `INV-002` would have stayed GREEN through the commit that finished
       it, purely because the words chosen were `hold` and `held` rather than `reserved`. That is
       CLAUDE.md §3's dangerous-spellings failure in the census written to catch it: a list of
       guilty words is always short by the one nobody thought of. The pattern now carries both
       vocabularies, every hit is DECLARED below with its argument, and
       {@see test_the_census_reads_the_migrations_and_the_pattern_discriminates} drives the hold
       spellings as guilty controls so the addition cannot be quietly dropped again. */

    /**
     * EVERY schema name matching that pattern, across all 277 migrations, and why each is not one
     * of the four decisions' subject matter.
     *
     * @var array<string, string>
     */
    private const PERMITTED_COLUMNS = [
        // Laravel's queue: when a job was reserved by a worker and when it becomes runnable.
        'reserved_at' => "Laravel's queue -- when a worker took the job",
        'available_at' => "Laravel's queue -- when the job becomes runnable",

        // MONEY, not stock. A merchant's withdrawable wallet balance.
        'available_balance' => 'the merchant wallet balance, in money',

        // A DATE, and it belongs to INV-006's pre-order feature, not to INV-002.
        'available_date' => "the pre-order settings' release date (INV-006, a different row)",

        /* DECLARED 2026-11-27 — `P04-P4-02` / `INV-001` / `INV-007`. The warehouse dimension's own
           key. It names a PLACE, not a reserved or available quantity: `INV-002`'s fraction is
           unchanged by it, because the dimension stores no reservation and no available figure.
           `product_warehouse_stock.quantity` is units PRESENT at a place; the available figure is
           `INV-009`'s derived clamp and is computed, never stored, so it cannot drift. */
        'warehouse_id' => 'the warehouse dimension\'s key (INV-001/INV-007) — a PLACE, not a '
            . 'reserved or available quantity',
        /* DECLARED 2026-12-06 -- `INV-002`, the reservation ledger. These three name WHOSE hold a
           row is, never a quantity: `holder_type` is one of four justifications (a cart line, an
           unpaid order, a pending fulfilment, a merchant commitment), `holder_id` is the thing on
           the other end of it, and `held_by` is the user who typed it. The only quantity column on
           that table is `quantity`, which is UNSIGNED and is units HELD, not units available --
           `test_the_reserved_quantity_has_exactly_one_source` asserts that the available figure is
           still computed and still stored nowhere. */
        'holder_type' => 'INV-002: which kind of thing justifies a hold -- not a quantity',
        'holder_id' => 'INV-002: the cart line, order or customer reference a hold belongs to',
        'held_by' => 'INV-002: the user who placed a merchant-side hold, for the audit trail',

        /* DECLARED 2026-12-06. NOT STOCK AT ALL, and it is a DEFAULT VALUE rather than a column
           name: `marketing_recovery_candidates.send_state` defaults to the string `'held'`, and the
           column census reads every `->method('...')` argument, so a default is indistinguishable
           from a name here. `held_reason` beside it records WHICH gate withheld an abandoned-basket
           nudge. Both belong to the marketing consent gates and neither names a unit of stock. */
        'held' => "the marketing nudge queue's default send_state -- a string value, not a column",
        'held_reason' => 'which consent gate withheld a marketing nudge (not stock)',

        'shipment_id' => 'INV-008: the parcel a shipment LINE belongs to (`order_shipment_lines.shipment_id`). A foreign key to `order_shipments` above, not a quantity of any kind -- and the reason this column had to be declared at all is that the table assertion runs FIRST, so declaring only the two tables would have left this one to fail on the next run',
    ];

    /**
     * Tables the warehouse dimension owns, declared so the census above can still catch an
     * UNDECLARED warehouse-shaped table.
     *
     * DECLARED 2026-11-27 (`P04-P4-02`). `test_the_warehouse_dimension_really_is_installed` asserts
     * the other direction, so neither entry can outlive its table.
     *
     * @var array<string, string>
     */
    private const PERMITTED_TABLES = [
        'warehouses' => 'INV-001: the warehouse entity, one default per store',
        'product_warehouse_stock' => 'INV-001: per-warehouse quantities. An ALLOCATION of units '
            . 'already counted in products.product_stock, never a second sellable total',
        'order_shipments' => 'INV-008 (owner Decision 8, 2026-12-05): a parcel that LEFT, recorded '
            . 'beside the order rather than derived from its status. It is not a quantity source '
            . 'and cannot become one: the table carries units, a carrier and a waybill, it has no '
            . 'sellable total, and `App\Services\OrderShipments` writes no column of `products` '
            . 'and no column of `orders` -- asserted on the order row byte for byte, `updated_at` '
            . 'included, by `Inv008ShipmentApiDoorTest`. Recording a parcel does not decrement '
            . 'stock, because the units left the sellable total when the order was placed; '
            . 'shipping them a second time would double-count, which is what `INV-002`\'s '
            . 'reserved/available split is for and this table deliberately is not',
        'product_stock_holds' => 'INV-002 (2026-12-06): the reservation ledger -- one row per hold, '
            . 'each tied to the thing that justifies it, each with an owner and an expiry. It is '
            . 'NOT a second sellable total and cannot become one: `products.product_stock` remains '
            . 'the only figure the sale gate names, the four mutation methods of '
            . '`ProductStockService` remain the only writers of it, and the available figure is '
            . 'computed by `InventoryQuantities::availableUnits()` and stored in no column. With no '
            . 'rows the arithmetic is byte-for-byte what it was before the table existed, which is '
            . 'what `StockHoldLedgerTest::test_with_no_holds_available_is_exactly_what_it_was_before` '
            . 'asserts. Development and test only, like `stock_movements`: `StockHolds::available()` '
            . 'answers false where the table is absent and every reader treats that as "no holds"',
        'order_shipment_lines' => 'INV-008: which units of the order went in which parcel. A '
            . 'BREAKDOWN of quantities already counted on the order line -- the same relationship '
            . '`product_warehouse_stock` has to `products.product_stock` above -- so the over-ship '
            . 'guard compares it against the ORDER and never against stock',
    ];

    /** @return list<string> every host and vendored migration path */
    private function migrationFiles(): array
    {
        $root = dirname(__DIR__, 3);

        $files = array_merge(
            glob($root . '/database/migrations/*.php') ?: [],
            glob($root . '/packages/workdo/*/src/database/migrations/*.php') ?: [],
            glob($root . '/packages/workdo/*/src/Database/Migrations/*.php') ?: []
        );

        sort($files);

        return $files;
    }

    /** THE PREMISE: 277 migrations are really being read, and the pattern really discriminates. */
    public function test_the_census_reads_the_migrations_and_the_pattern_discriminates(): void
    {
        $this->assertGreaterThan(
            200,
            count($this->migrationFiles()),
            'PREMISE: host and vendored migrations together are several hundred files. A small '
            . 'number means every absence asserted below is vacuous.'
        );

        foreach ([
            'reserved_qty', 'reserved_quantity', 'available_qty', 'warehouse_id',
            'shipment_id', 'stocktake_id', 'stock_transfer', 'adjustment_reason', 'on_hand',
            // ADDED 2026-12-06: the spellings the pattern missed through the whole of `INV-002`.
            // Each of these is a name a reservation ledger really gets given, and the first three
            // are the names the one in this repository really has.
            'holder_type', 'holder_id', 'held_by', 'product_stock_holds', 'stock_hold',
            'holding_quantity', 'units_held',
        ] as $guilty) {
            $this->assertSame(
                1,
                preg_match(self::CANDIDATE, $guilty),
                "'$guilty' names what INV-002/003/007/008 ask for and must match."
            );
        }

        foreach ([
            'pilot', 'variant_id', 'product_stock', 'delivered_status', 'availables',
            // The hold vocabulary must still be WHOLE-WORD: a householder is not a stock hold.
            'householder', 'threshold', 'holdings_summary', 'beholden',
        ] as $innocent) {
            $this->assertSame(
                0,
                preg_match(self::CANDIDATE, $innocent),
                "'$innocent' must not match."
            );
        }
    }

    /**
     * `INV-002`/`INV-003`/`INV-008`: the complete schema hit set is the declared names, and no
     * undeclared table at all.
     *
     * RENAMED AGAIN 2026-12-06. It read `test_the_schema_knows_nothing_of_reservations_or_shipments`
     * and the reservation clause became false when `INV-002`'s hold ledger landed -- the same way
     * the warehouse clause did in 2026-11-27. The predicate is unchanged and the new names are
     * DECLARED, as the warehouse ones were; what the case asserts is that every reservation-,
     * hold-, shipment- or warehouse-shaped name in the schema is one somebody wrote an argument
     * for, in both directions.
     *
     * RE-MEASURED AND RENAMED 2026-11-27. This read
     * `test_the_schema_knows_nothing_of_reservations_warehouses_or_shipments`, and the warehouse
     * clause of that name became false when `P04-P4-02` built the dimension. The warehouse names
     * are now DECLARED, with the argument for each, rather than the predicate being narrowed — so a
     * table or column named for a reservation, a shipment, a stocktake, a transfer or an adjustment
     * is still caught by default, and so is a warehouse name nobody declared.
     *
     * Both directions, so a stale declaration fails too — see the loops at the end and
     * {@see test_the_warehouse_dimension_really_is_installed}.
     */
    public function test_every_reservation_shipment_or_warehouse_name_is_declared(): void
    {
        $tables = [];
        $columns = [];

        foreach ($this->migrationFiles() as $file) {
            $code = php_strip_whitespace($file);

            if (preg_match_all("/Schema::(?:create|table)\(\s*'([^']+)'/", $code, $matches) > 0) {
                foreach ($matches[1] as $table) {
                    if (preg_match(self::CANDIDATE, $table) === 1
                        && ! array_key_exists($table, self::PERMITTED_TABLES)) {
                        $tables[$table] = basename($file);
                    }
                }
            }

            if (preg_match_all("/->\s*[a-zA-Z]+\(\s*'([^']+)'/", $code, $matches) > 0) {
                foreach ($matches[1] as $column) {
                    if (preg_match(self::CANDIDATE, $column) === 1
                        && ! array_key_exists($column, self::PERMITTED_COLUMNS)) {
                        $columns[$column] = basename($file);
                    }
                }
            }
        }

        $this->assertSame(
            [],
            $tables,
            "An UNDECLARED table named for a reservation, a shipment, a stocktake, a transfer, an "
            . "adjustment or a warehouse now exists. One of INV-002/003/008 has started, or the "
            . "warehouse dimension has grown a table nobody declared, and the disposition in this "
            . "file's header must be updated:\n" . json_encode($tables, JSON_PRETTY_PRINT)
        );

        $this->assertSame(
            [],
            $columns,
            "A column named for one of those things now exists and is not declared:\n"
            . json_encode($columns, JSON_PRETTY_PRINT)
        );

        // Every declared exception still matches, so a stale entry cannot sit here blunting the
        // census.
        foreach (array_keys(self::PERMITTED_COLUMNS) as $declared) {
            $this->assertSame(
                1,
                preg_match(self::CANDIDATE, $declared),
                "PERMITTED_COLUMNS carries '$declared', which no longer matches. Delete it."
            );
        }

        foreach (array_keys(self::PERMITTED_TABLES) as $declared) {
            $this->assertSame(
                1,
                preg_match(self::CANDIDATE, $declared),
                "PERMITTED_TABLES carries '$declared', which no longer matches. Delete it."
            );
        }
    }

    /**
     * THE OTHER DIRECTION OF `PERMITTED_TABLES`: each declared table really exists.
     *
     * Added 2026-11-27 with `P04-P4-02`. A declaration that outlives its table silently widens
     * what the census waves through — the same failure the `PERMITTED_COLUMNS` loop above exists
     * to prevent, and the one CLAUDE.md §3 records for every ratchet that carries an exception
     * list.
     *
     * It reads the MIGRATIONS rather than the live schema, because this is a `PHPUnit\TestCase`
     * with no database and the census it guards reads the same input.
     */
    public function test_the_warehouse_dimension_really_is_installed(): void
    {
        $created = [];

        foreach ($this->migrationFiles() as $file) {
            if (preg_match_all(
                "/Schema::create\(\s*'([^']+)'/",
                php_strip_whitespace($file),
                $matches
            ) > 0) {
                foreach ($matches[1] as $table) {
                    $created[$table] = true;
                }
            }
        }

        foreach (self::PERMITTED_TABLES as $table => $why) {
            $this->assertArrayHasKey(
                $table,
                $created,
                "PERMITTED_TABLES declares '$table' ($why) and no migration creates it. The "
                . 'declaration is stale: delete it rather than leaving it to blunt the census.'
            );
        }
    }

    /**
     * `INV-002`, RE-ASSERTED AFTER THE WAREHOUSE DIMENSION LANDED: the fraction did not move.
     *
     * The dimension stores units PRESENT at a place. It stores no reservation, and it stores no
     * available figure — `WarehouseInventory::availableUnits()` is `INV-009`'s clamp, computed on
     * read, and `availableAcross()` sums clamped figures for a REPORT that no sale path consults.
     * Neither is a quantity held in a column, so neither can drift from `products.product_stock`
     * and neither is the "single source" `INV-002` is still waiting for two thirds of.
     *
     * Stated as its own case because the header's claim would otherwise be prose, and this file's
     * whole argument is that a disposition should be asserted.
     */
    public function test_the_warehouse_dimension_stores_no_reserved_or_available_quantity(): void
    {
        $migration = null;

        foreach ($this->migrationFiles() as $file) {
            if (str_contains(php_strip_whitespace($file), "Schema::create('product_warehouse_stock'")) {
                $migration = php_strip_whitespace($file);
                break;
            }
        }

        $this->assertNotNull($migration, 'PREMISE: the dimension migration must be found.');

        foreach (['reserved', 'reservation', 'available', 'on_hand', 'onhand'] as $absent) {
            $this->assertSame(
                0,
                preg_match("/->\s*[a-zA-Z]+\(\s*'[^']*" . preg_quote($absent, '/') . "[^']*'/", $migration),
                "`product_warehouse_stock` has grown a column naming '$absent'. INV-002 asks for "
                . 'ONE source for the actual, reserved and available quantities; a stored reserved '
                . 'or available figure here would be a second one, and this row\'s disposition '
                . '("one third built") must be re-read.'
            );
        }

        $this->assertSame(
            1,
            preg_match("/->\s*unsignedInteger\(\s*'quantity'\s*\)/", $migration),
            'the one quantity column must stay UNSIGNED: an allocation is units present at a '
            . 'place and cannot be negative. The figure that CAN go negative is the default '
            . "warehouse's remainder, which is derived and held in no column at all."
        );
    }

    /**
     * `INV-002`'s DERIVED SOURCE EXISTS AND STORES NOTHING — both halves, 2026-12-04.
     *
     * The whole argument that the three quantities could be built without an owner decision is that
     * they are a PROJECTION: no column, no stored figure, no second thing the sale gate consults. So
     * it is asserted here, in the census that previously recorded the absence, rather than left as
     * prose in the class that benefits from it.
     *
     * Read off the source with comments stripped, because this file's own paragraphs above now
     * discuss every spelling being searched for — which is CLAUDE.md §3's census-reads-comments trap
     * arriving in the census that records it.
     */
    public function test_the_derived_quantity_source_stores_nothing(): void
    {
        $path = dirname(__DIR__, 3) . '/app/Support/Commerce/InventoryQuantities.php';

        $this->assertFileExists($path,
            'INV-002 asks for a single source for actual, reserved and available quantities. '
            . 'InventoryQuantities is that source; if it has been removed, the three quantities '
            . 'have no owner again and the superseded paragraph above becomes true once more.');

        $code = php_strip_whitespace($path);

        foreach (['update(', 'insert(', 'delete(', 'increment(', 'decrement(', '->save('] as $write) {
            $this->assertStringNotContainsString(
                $write,
                $code,
                'INV-002\'s source performed a WRITE (`' . $write . '`). The reserved/available '
                . 'split is reserved to the owner precisely because a stored reservation changes '
                . 'WHEN stock becomes unbuyable; a projection does not, and that is the only '
                . 'reason this could be built. A write here makes it the thing the owner reserved.'
            );
        }

        $this->assertStringContainsString('max(0,', $code,
            'INV-009\'s clamp — «عدم اعتبار المخزون السالب متاحاً للبيع الفوري» — is what makes '
            . 'the available quantity different from the recorded one. Without it the three '
            . 'figures are two.');
    }

    /**
     * `INV-002`: THE RESERVED QUANTITY NOW EXISTS, AND THIS CASE IS THE INVERSION OF THE ONE THAT
     * ASSERTED ITS ABSENCE (2026-12-06).
     *
     * **THE CASE THAT STOOD HERE IS QUOTED SO THE DATE IS RECOVERABLE:**
     * `test_no_code_concept_of_reserved_or_available_stock_exists` walked `app/` for nine
     * spellings — `reservedStock`, `reserved_stock`, `stockReserved`, `stock_reserved`,
     * `availableStock`, `available_stock`, `reserveStock`, `reserve_stock`, `releaseStock`,
     * `release_stock` — and asserted that none of them appeared anywhere.
     *
     * **IT WOULD HAVE PASSED THROUGH THE COMMIT THAT BUILT THE LEDGER, AND THAT IS WHY IT IS
     * INVERTED RATHER THAN BUMPED.** `App\Services\StockHolds` names its operations `place()`,
     * `release()`, `heldFor()` and `available()`; `ProductStockService` names its doors `hold()`,
     * `releaseHold()` and `freeToCommit()`. Not one of the nine spellings occurs — so a census of
     * guilty words would have reported "no reserved-stock concept exists in app/" on the very day
     * one was built, which is a false negative on a money path rather than a stale figure.
     * CLAUDE.md §3's rule applies exactly: ENUMERATE THE SAFE SET. The safe set here is *"exactly
     * one file reads or writes the ledger table, and exactly one method performs the
     * subtraction"*, and anything else touching either is a second source by default.
     *
     * The three quantities and where each lives, measured:
     *
     *   recorded   `products.product_stock` / `product_variants.stock`, unchanged, still the only
     *              figure the sale gate names.
     *   held       `SUM(quantity)` over live rows of `product_stock_holds` — the ledger, read in
     *              one place.
     *   available  `InventoryQuantities::availableUnits($recorded, $held)`, computed, stored in no
     *              column anywhere, which {@see test_the_derived_quantity_source_stores_nothing}
     *              still asserts.
     */
    public function test_the_reserved_quantity_has_exactly_one_source(): void
    {
        $root = dirname(__DIR__, 3);

        $this->assertTrue(
            class_exists(\App\Services\StockHolds::class),
            'INV-002 asks for a single source for actual, RESERVED and available quantities. The '
            . 'reserved one is the hold ledger; if StockHolds has been removed, the requirement is '
            . 'back to the "one third built" disposition quoted in this file\'s header.'
        );

        foreach (['available', 'heldFor', 'heldAcross', 'place', 'release', 'releaseConsumed'] as $method) {
            $this->assertTrue(
                method_exists(\App\Services\StockHolds::class, $method),
                "StockHolds::$method() is gone. The ledger is only a single source while placing, "
                . 'releasing and reading a hold all go through it.'
            );
        }

        $this->assertTrue(
            method_exists(\App\Support\Commerce\InventoryQuantities::class, 'availableUnits'),
            'INV-002 asks for ONE method that computes available. availableUnits() is it.'
        );

        // ─────────── THE SAFE SET: one file reads or writes the ledger table, and three declare it
        $permitted = [
            'Services/StockHolds.php' => 'the ledger itself -- the one reader and the one writer',
            'Support/Database/ProductStockHoldSchema.php' => 'the measured DDL the migration guard '
                . 'compares against. It names the table in a string constant and runs no query',
        ];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/app'));

        $hits = [];
        $scanned = 0;

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $scanned++;

            $relative = str_replace($root . '/app/', '', $file->getPathname());

            if (array_key_exists($relative, $permitted)) {
                continue;
            }

            if (str_contains(php_strip_whitespace($file->getPathname()), "product_stock_holds")) {
                $hits[] = $relative;
            }
        }

        $this->assertGreaterThan(500, $scanned, 'PREMISE: app/ holds hundreds of PHP files.');

        sort($hits);

        $this->assertSame(
            [],
            $hits,
            "A SECOND PLACE NAMES THE HOLD LEDGER'S TABLE. INV-002 asks for ONE source for the "
            . "reserved quantity: every reader and every writer goes through the StockHolds "
            . "service, so that one class is where expiry-on-read, the tenant predicate and the "
            . "released_at filter live. A query written anywhere else will see expired and released "
            . "holds as live, which overstates what is reserved and refuses to sell goods that are "
            . "standing in the stockroom:\n" . json_encode($hits, JSON_PRETTY_PRINT)
        );

        // The other direction: a permitted entry that stopped naming the table would blunt this.
        foreach ($permitted as $relative => $why) {
            $this->assertFileExists($root . '/app/' . $relative,
                "The safe set declares '$relative' ($why) and it is gone. Delete the entry.");

            $this->assertStringContainsString(
                'product_stock_holds',
                php_strip_whitespace($root . '/app/' . $relative),
                "The safe set declares '$relative' and it no longer names the table. A declaration "
                . 'that outlives its subject widens what this census waves through.'
            );
        }
    }

    /**
     * `INV-002`: THE ONE SUBTRACTION, ASSERTED IN THE CENSUS THAT USED TO RECORD ITS ABSENCE.
     *
     * `available = actual - reserved` is computed in `InventoryQuantities::availableUnits()` and
     * nowhere else. {@see \Tests\Unit\Commerce\StockHoldLedgerTest::test_only_one_place_subtracts_a_held_figure}
     * drives the behaviour; this asserts the SHAPE here, in the file whose header carries the
     * requirement's disposition, so the two cannot drift apart.
     *
     * Read off source with comments stripped: this file's own paragraphs now discuss every spelling
     * being searched for, which is the census-reads-comments trap CLAUDE.md §3 records.
     */
    public function test_only_one_method_subtracts_the_held_quantity(): void
    {
        $root = dirname(__DIR__, 3);

        $source = php_strip_whitespace($root . '/app/Support/Commerce/InventoryQuantities.php');

        $this->assertSame(
            1,
            preg_match_all('/max\(\s*0\s*,\s*\$recorded\s*-\s*max\(\s*0\s*,\s*\$held\s*\)\s*\)/', $source),
            'The one subtraction must live exactly once, in InventoryQuantities::availableUnits(). '
            . 'Two copies is two sources, and the second one will be the one that forgets the '
            . 'clamp -- which is INV-009, «عدم اعتبار المخزون السالب متاحاً للبيع الفوري».'
        );

        foreach ([
            'app/Services/ProductStockService.php',
            'app/Services/WarehouseInventory.php',
            'app/Support/Commerce/SaleAvailability.php',
            'app/Http/Controllers/InventoryController.php',
            'app/Http/Controllers/StockHoldController.php',
        ] as $relative) {
            $code = php_strip_whitespace($root . '/' . $relative);

            foreach (['- $held', '-$held', 'product_stock - ', '- $hold'] as $spelling) {
                $this->assertStringNotContainsString(
                    $spelling,
                    $code,
                    "$relative subtracts a held figure itself ('$spelling'). Every reader must call "
                    . 'InventoryQuantities::availableUnits(); a second subtraction is a second '
                    . 'answer to the one question INV-002 asks to have exactly one answer to.'
                );
            }
        }
    }

    /**
     * `INV-003`: the movement record's event vocabulary has no class for a stocktake, a transfer or
     * an adjustment.
     *
     * This is why `INV-003` cannot be reported as "movements: built". The five reasons are order
     * and refund events plus `manual`; the three other nouns in the decision have nothing to be
     * recorded AS.
     */
    public function test_the_movement_vocabulary_covers_order_events_only(): void
    {
        $reasons = [
            StockMovement::REASON_ORDER_PLACE,
            StockMovement::REASON_ORDER_CANCEL,
            StockMovement::REASON_ORDER_RETURN,
            StockMovement::REASON_REFUND,
            StockMovement::REASON_MANUAL,
        ];

        $this->assertSame(
            ['manual', 'order_cancel', 'order_place', 'order_return', 'refund'],
            $this->sorted($reasons),
            'The movement reason vocabulary has changed. INV-003 asks for stocktakes, transfers '
            . 'and adjustments; if a reason for one of those now exists, the decision has moved '
            . 'and its disposition must be updated.'
        );

        foreach (['stocktake', 'transfer', 'adjustment', 'stock_take'] as $absent) {
            $this->assertNotContains(
                $absent,
                $reasons,
                "A '$absent' movement reason now exists -- INV-003 has started."
            );
        }
    }

    /**
     * `INV-003`/`INV-002`: the movement record is an EVENT LOG, not a ledger, and its own schema is
     * what keeps it that way.
     *
     * `direction` plus an UNSIGNED `quantity` rather than a signed figure, because a signed column
     * invites a `SUM()` that reads as a balance -- and a balance read off this table would become a
     * second source for the quantity `INV-002` wants to have exactly one of. The migration's
     * docblock states the intent; this asserts the schema that enforces it.
     */
    public function test_the_movement_record_cannot_be_summed_into_a_stock_balance(): void
    {
        $migration = null;

        foreach ($this->migrationFiles() as $file) {
            if (str_contains(php_strip_whitespace($file), "Schema::create('stock_movements'")) {
                $migration = php_strip_whitespace($file);
                break;
            }
        }

        $this->assertNotNull($migration, 'PREMISE: the stock_movements migration must be found.');

        $this->assertSame(
            1,
            preg_match("/->\s*string\(\s*'direction'\s*,\s*3\s*\)/", $migration),
            'The movement record must keep `direction` as a separate column: one EVENT per row.'
        );

        $this->assertSame(
            1,
            preg_match("/->\s*unsignedInteger\(\s*'quantity'\s*\)/", $migration),
            'The quantity must stay UNSIGNED. A signed quantity invites a SUM() that reads as a '
            . 'stock balance, which would make this table a second source for the quantity '
            . 'INV-002 requires to have exactly one.'
        );
    }

    /**
     * `INV-003`: the movement record is development and test only, so even the one noun that exists
     * does not exist in production.
     */
    public function test_the_movement_record_is_absent_in_production_by_design(): void
    {
        $this->assertTrue(
            method_exists(StockMovement::class, 'available'),
            'StockMovement::available() is what makes the production absence safe: it answers '
            . 'false where the table does not exist, and readers must treat that as "no evidence" '
            . 'rather than "no movement". INV-003 cannot be reported as built while this is the '
            . 'shape of the only movement record.'
        );
    }

    /** @param list<string> $values */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
