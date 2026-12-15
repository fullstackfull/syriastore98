<?php

namespace Tests\Unit\Commerce;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `SHIP-001…004` + `COD-001…004` — SECTION 04-D RECONCILED AS A FAMILY, BULLET BY BULLET.
 * =================================================================================================
 *
 * **THE UNIT OF RECONCILIATION IS THE FAMILY, AND THAT IS THE REGISTER'S OWN RULING.**
 * `DECISION-ID-REGISTER.md` records both families as **"FAMILY-LEVEL ONLY"**, cites all eight ids
 * against ONE section (**04-D**) of **TEN** bullets, and says in as many words:
 *
 *   > *"The plan cites these ids against a section whose bullet count (10) does not equal the id
 *   > count (4), so no per-id pairing is derivable. The family's obligations are recovered in full;
 *   > which id carries which is not."*
 *
 * So nothing here is labelled `SHIP-002` or `COD-003`. Assigning one would be inventing a decision
 * text out of a family sentence, which `CLAUDE.md` §4.1 forbids. Each case below names its BULLET.
 *
 * **AND THE INTERLEAVING IS ITSELF AN OBLIGATION.** The register cites SHIP and COD against the
 * *same* section, interleaved — so the plan treats delivery and payment-on-delivery as ONE flow.
 * Bullets 6 and 7 are where that bites, and they are the two that read as satisfied per-half and
 * fail as a whole.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TEN BULLETS, MEASURED. 0 of 8 ids appear in the matrix, the gap register or the
 * source-verification document, so nothing had been reconciled before this.
 * -------------------------------------------------------------------------------------------------
 *  1. تكامل شركات توصيل متعددة — multiple delivery-company integrations.
 *     **ONE carrier**, `DeliverySyria`, plus the in-house `delivery_boys`. Not "multiple".
 *  2. اقتراح شركة التوصيل آلياً مع تعديل مصرح به — suggest the carrier automatically, with an
 *     authorised override. **The override exists and the suggestion does not**:
 *     `OrderController::order_assign()` validates `delivery_boy` as `required`, so a human always
 *     names the driver. There is nothing to override.
 *  3. شحنات جزئية ومستودعات متعددة — partial shipments, multiple warehouses. **BOTH HALVES NOW
 *     HAVE A MECHANISM, as of 2026-12-05, and this bullet has been re-read twice — it read "no
 *     mechanism" for both halves when written (2026-11-27) and "half built" until today.** The
 *     WAREHOUSE half: `warehouses` and `product_warehouse_stock`, delivered for `INV-001`/`INV-007`
 *     under `P04-P4-02`, with per-warehouse quantities and automatic fulfilment selection
 *     (`App\Support\Commerce\WarehouseSelector`). The PARTIAL-SHIPMENT half: `order_shipments`
 *     and `order_shipment_lines`, delivered for `INV-008` under the owner's **Decision 8** of
 *     2026-12-05 — *recorded beside the order, not derived from its status* — read and written only
 *     by `App\Services\OrderShipments` behind two admin API doors, with per-parcel line rows and
 *     an over-ship guard measured against the ORDER. So the bullet's own words are now met: an
 *     order's units may leave in several parcels, each recorded.
 *  4. بيانات تتبع وتكلفة وناقل لكل شحنة — tracking, cost and carrier PER SHIPMENT. **TWO OF THE
 *     THREE ARE NOW BUILT AND THE THIRD IS NOT, 2026-12-05 — and the bullet names three things, so
 *     it is NOT satisfied.** `order_shipments` carries `carrier` and `tracking_number` PER PARCEL,
 *     which is exactly the granularity this bullet asks for and which `orders` could never express.
 *     **COST IS ABSENT**: the table has `carrier`, `tracking_number`, `state`, `warehouse_id`,
 *     `dispatched_at`, `delivered_at`, `cancelled_at`, `recorded_by` and `notes`, and **no cost or
 *     charge column of any kind** — measured off the migration, not inferred. So a per-shipment
 *     carrier charge cannot be recorded, and this bullet stays open on that third. It is named here
 *     rather than folded into bullet 3's delivery because two thirds of a three-part obligation is
 *     not the obligation. (The one `parcel_tracking` column that predates this belongs to
 *     `zid_orders`, a channel table, and is still not the platform's own orders.)
 *  5. الحفاظ على فاتورة الطلب الأصلية الموحدة — preserve the order's original unified invoice.
 *     **HELD, AND NO LONGER VACUOUSLY — the reason changed on 2026-12-05 even though the answer did
 *     not, which is why it is restated rather than left alone.** It used to hold because an order
 *     *could not* be split; an order can now leave in several parcels, so the obligation is live
 *     for the first time. It is met by construction: `order_shipments` writes no column of `orders`
 *     — asserted on the order row byte for byte, `updated_at` included, by
 *     `Inv008ShipmentApiDoorTest` — so splitting the SHIPMENT does not split the invoice, and the
 *     order keeps the single unified invoice it had. A reader who left this bullet reading
 *     "vacuously held" would be citing an absence that is gone.
 *  6. منع تكرار خصم المخزون أو التحصيل بسبب تقسيم الشحنة — prevent duplicate stock deduction or
 *     duplicate COLLECTION caused by splitting a shipment. **TWO HALVES, DIFFERENT ANSWERS.**
 *     Duplicate collection is genuinely guarded (`CodStateMachineTest`). The *shipment-split*
 *     cause **BECAME REACHABLE ON 2026-12-05 AND IS ANSWERED — it read "UNREACHABLE, NOT
 *     SATISFIED" until then, and that is the single most important line in this re-read**: the
 *     bullet's premise now exists, so the control has to be a real one and not an absence.
 *     Measured: recording or moving a parcel writes **no stock column at all**. The decrement
 *     stays where it was, `ProductStockService`'s atomic conditional UPDATE on
 *     `products.product_stock` at order placement, and a grep for `ProductStockService`,
 *     `WarehouseInventory::sourceFrom` and `decrement` finds nothing in `App\Services\OrderShipments`
 *     outside its own prose. So splitting a shipment cannot deduct twice, because shipping is not
 *     what deducts — the units left the sellable total when the order was placed. What stops the
 *     parcels themselves exceeding the order is a separate guard measured against the ORDER's own
 *     lines, driven as an over-ship refusal that writes nothing.
 *  7. الفصل بين التسليم والتحصيل والتحويل للتاجر — separate delivery, collection, remittance.
 *     **TWO-WAY, NOT THREE-WAY.** Driven in `CodCollectionAndRemittanceSeparationTest`.
 *  8. استيراد كشوف COD والمطابقة واكتشاف الفروقات — import COD statements, reconcile, detect
 *     discrepancies. **DESIGNED AND DELIBERATELY DISABLED** under owner decision **D-15**:
 *     `cod_collection_events` is migrated as of 2026-12-04 (`CodCollectionEventsTablePromotedTest`); the IMPORTER is still absent. Not a gap
 *     to close — an owner decision to respect.
 *  9. تسويات جزئية ومبالغ معلقة وسجلات قابلة للتدقيق — partial settlements, pending amounts,
 *     auditable records. **Auditable records YES** (driven); **pending amounts NO** (driven);
 *     **partial settlements** share bullet 8's D-15 gate.
 * 10. تقارير أداء لشركات التوصيل من بيانات فعلية — carrier performance reports from actual data.
 *     **HALF BUILT as of 2026-12-05, and it read "NO mechanism" until then.** The CARRIER half
 *     exists: `ReportController::deliveryPerformanceReport()` and
 *     `App\Support\Shipping\CarrierPerformance` group a store's own orders by
 *     `orders.delivery_id` — the `shipping_methods` row the order was placed with — and report
 *     volume, delivered/cancelled/returned counts and the day counts from `order_date` to
 *     `shipped_date` and `delivery_date`. The DRIVER half does not: no report names
 *     `delivery_boys`, and the `delivery_earnings` columns that would feed one
 *     (`delivery_boy_id`, `shipping_cost`, `commission_amount`, `status`, `paid_at`) are still
 *     unread by any report. **AND THE BULLET'S OWN CLAUSE BOUNDS WHAT CAN EVER BE BUILT**: "from
 *     actual data" rules out an ON-TIME RATE, because `orders` carries six dates recording when
 *     things HAPPENED (`delivery_date`, `confirmed_date`, `picked_date`, `shipped_date`,
 *     `return_date`, `cancel_date`) and none recording when anything was DUE. So a punctuality
 *     figure would have to invent its deadline, and the reader deliberately offers none.
 *
 * -------------------------------------------------------------------------------------------------
 * A SOURCE AND SCHEMA CENSUS, NOT A DRIVEN MEASUREMENT, and it says so.
 * -------------------------------------------------------------------------------------------------
 * Absences are asserted by enumerating what the schema HAS and checking the concepts are not in
 * it — the safe-set direction `CLAUDE.md` requires, so a spelling nobody thought of is caught.
 * Every absence is also paired with a presence from the same census input, so none of them can be
 * a reading of an empty string. The driven figures live in the Feature files named above; nothing
 * here claims one.
 *
 * @see \Tests\Feature\Commerce\CodCollectionAndRemittanceSeparationTest  bullets 7 and 9, driven
 * @see \Tests\Feature\Commerce\CodStateMachineTest                       bullet 6's collection half
 * @see \Tests\Unit\Database\CodCollectionEventsTablePromotedTest           bullets 8-9, D-15
 * @see \Tests\Feature\Commerce\DeliverySyriaReturnRestockTest             bullet 1's one carrier
 */
final class ShipCod04DFamilyCensusTest extends TestCase
{
    use StripsSourceComments;

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * Every table name the repository's migrations create — host and all vendored modules.
     *
     * @return list<string>
     */
    /**
     * The column names the two `INV-008` shipment migrations declare.
     *
     * Read off the migrations rather than a booted schema because this whole file is a source
     * census and says so: nothing here boots the application or asserts a driven figure.
     *
     * @return list<string>
     */
    private function shipmentColumnNames(): array
    {
        $names = [];

        foreach (['order_shipments', 'order_shipment_lines'] as $table) {
            $files = glob($this->root() . '/database/migrations/*create_' . $table . '_table.php') ?: [];

            $this->assertNotSame([], $files,
                "premise: the migration creating `$table` was not found, so the cost-column "
                . 'assertion below would be vacuous.');

            foreach ($files as $file) {
                preg_match_all(
                    "/->\s*[a-zA-Z]+\(\s*'([a-z0-9_]+)'/",
                    (string) file_get_contents($file),
                    $matches
                );

                foreach ($matches[1] as $column) {
                    $names[$column] = true;
                }
            }
        }

        $names = array_keys($names);
        sort($names);

        return $names;
    }

    private function tableNames(): array
    {
        $files = glob($this->root() . '/database/migrations/*.php') ?: [];

        foreach (glob($this->root() . '/packages/workdo/*/src/database/migrations/*.php') ?: [] as $packageFile) {
            $files[] = $packageFile;
        }

        $this->assertGreaterThan(100, count($files),
            'premise: the migration scan found the migrations. A scan that found none would make '
            . 'every absence below vacuous.');

        $names = [];

        foreach ($files as $file) {
            preg_match_all("/Schema::create\('([a-z0-9_]+)'/", (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $name) {
                $names[$name] = true;
            }
        }

        $names = array_keys($names);
        sort($names);

        return $names;
    }

    /*
    |--------------------------------------------------------------------------
    | BULLET 3 and 4 — partial shipments, multiple warehouses, per-shipment data
    |--------------------------------------------------------------------------
    */

    /**
     * **NO SHIPMENT EXISTS AS A THING. A WAREHOUSE NOW DOES.**
     *
     * RE-MEASURED AND RENAMED 2026-11-27. This method read
     * `test_bullets_3_and_4_no_shipment_or_warehouse_entity_exists_in_the_whole_schema` and
     * asserted both absences together. `P04-P4-02` delivered the warehouse half for `INV-001` /
     * `INV-007`, so the old name stated something false and the old assertion had to be re-read
     * rather than relaxed — the method is narrowed to the SHIPMENT concept and the two warehouse
     * tables are declared below with the argument for why their arrival does not touch bullet 3's
     * partial-shipment half or bullet 4 at all.
     *
     * The census still enumerates the tables the schema HAS and asserts that none of them is a
     * shipment, rather than searching for a list of hoped-for names — so a table called
     * `consignments` or `parcels` would be caught by the same predicate. The warehouse tables are
     * subtracted BY NAME, and {@see test_bullets_3_and_4_the_warehouse_half_really_does_exist_now}
     * asserts the other direction, so a stale declaration fails too.
     *
     * **RENAMED 2026-12-05, BECAUSE THE OLD NAME STATED SOMETHING FALSE.** It was
     * `test_bullets_3_and_4_no_shipment_entity_exists_in_the_whole_schema`, and `INV-008`
     * (owner Decision 8) built one. This is the second time this method has had to be re-read
     * rather than relaxed -- `P04-P4-02` did it for the warehouse half -- and the pattern is the
     * point: the census enumerates what the schema HAS and requires every shipment-shaped table
     * to be DECLARED with its argument, so a table called `consignments` or `parcels` still
     * fails by default and the arrival of a real mechanism forces the reconciliation above to be
     * re-read instead of a number being moved.
     */
    public function test_bullets_3_and_4_every_shipment_shaped_table_is_declared(): void
    {
        $tables = $this->tableNames();

        $suspects = array_values(array_filter($tables, fn (string $t) => (bool) preg_match(
            '/shipment|warehouse|consign|manifest|parcel|stock_location|inventory_location|fulfil/',
            $t
        )));

        /*
         * DECLARED 2026-11-27 (`P04-P4-02`, `INV-001` / `INV-007`). These two tables are the
         * warehouse half of bullet 3, and they change NOTHING about the rest of this family:
         *
         *   - they carry no carrier, tracking, cost or shipment column, so bullet 4 is untouched;
         *   - nothing splits an order, so bullet 5 (one unified invoice) is still vacuously held
         *     for the same reason it was, and bullet 6's shipment-split cause is still UNREACHABLE
         *     rather than satisfied;
         *   - the order path writes to them only to record WHERE units came from. The oversell
         *     control is still `ProductStockService`'s conditional UPDATE on
         *     `products.product_stock`, so bullet 6's "duplicate stock deduction" half is not
         *     affected either.
         */
        $declaredWarehouseTables = ['product_warehouse_stock', 'warehouses'];

        /*
         * DECLARED 2026-12-05 (`INV-008`, the owner's Decision 8 of the same day). UNLIKE the two
         * declarations around it, THIS ONE DOES CHANGE THE FAMILY, and bullets 3, 4, 5 and 6 above
         * were rewritten in the same change rather than being left to read as they did:
         *
         *   - bullet 3's partial-shipment half now HAS a mechanism, so the bullet is met;
         *   - bullet 4 is TWO THIRDS met -- `carrier` and `tracking_number` per parcel -- and stays
         *     OPEN, because the table carries no cost or charge column and the bullet names three
         *     things. Measured off the migration;
         *   - bullet 5 still holds but NO LONGER VACUOUSLY: an order can now be split into parcels,
         *     and the invoice survives because these tables write no column of `orders`;
         *   - bullet 6's shipment-split cause became REACHABLE and is answered: shipping deducts no
         *     stock, so splitting cannot double-deduct.
         *
         * A declaration here is a redirection to that reading, never an exemption from it.
         */
        $declaredShipmentTables = ['order_shipment_lines', 'order_shipments'];

        /*
         * DECLARED 2026-11-29 (`ORD-008`, the owner's decision of the same day). It matches the
         * predicate on `fulfil`, and THE WHOLE RECONCILIATION ABOVE WAS RE-READ BEFORE IT WAS
         * DECLARED, which is what this test's own message asks for. It changes nothing in this
         * family, and each clause is the reason rather than a reassurance:
         *
         *   - IT IS NOT A SHIPMENT ENTITY AND CANNOT BECOME ONE BY DEGREE. The table is UNIQUE on
         *     `(store_id, order_id)` -- one current stage per ORDER, by construction -- so it
         *     cannot represent two parts of one order. Bullet 3's partial-shipment half therefore
         *     still has NO mechanism, and reading this table as one would be marking partial
         *     shipments delivered on the strength of a per-order column, which is the exact error
         *     the warehouse declaration above warns about.
         *   - IT CARRIES NO CARRIER, TRACKING OR COST COLUMN. Its columns are `store_id`,
         *     `order_id`, `stage`, `warehouse_id`, `picked_at`, `packed_at`, `recorded_by` and the
         *     timestamps. So bullet 4 is untouched; `zid_orders.parcel_tracking` is still the only
         *     tracking column in the schema and still belongs to a channel table.
         *   - NOTHING SPLITS AN ORDER, so bullet 5 (one unified invoice) is still vacuously held
         *     for the reason it always was, and bullet 6's shipment-split cause is still
         *     UNREACHABLE rather than satisfied.
         *   - IT TOUCHES NO STOCK AND NO MONEY. `App\Services\OrderFulfilment` writes only this
         *     table -- asserted on the whole `orders` row, byte for byte, by
         *     `Ord008FulfilmentStageRecordTest::test_recording_a_stage_writes_nothing_to_delivered_status`
         *     -- so bullet 6's "duplicate stock deduction" half is unaffected and the oversell
         *     control is still `ProductStockService`'s conditional UPDATE.
         *   - AND IT IS NOT BULLET 1, 2 OR 10 EITHER: it records what the merchant's own warehouse
         *     did, names no delivery company, and adds no carrier dimension to any report.
         *
         * What it IS: `ORD-003`'s fourth dimension (التجهيز), which `OrderStateDimensions` records
         * as having had no representation in the schema at all. That is section 04-C's business,
         * not 04-D's.
         */
        $declaredFulfilmentStageTables = ['order_fulfilment_stages'];

        $suspects = array_values(array_diff(
            $suspects,
            $declaredWarehouseTables,
            $declaredFulfilmentStageTables,
            $declaredShipmentTables
        ));

        $this->assertSame([], $suspects, sprintf(
            'bullet 3 asks for partial SHIPMENTS and bullet 4 for tracking/cost/carrier PER '
            . 'SHIPMENT. A table matching one of those concepts has appeared, so the mechanism may '
            . 'now exist and this whole reconciliation must be re-read before the family is '
            . 'disposed. Candidates: %s', implode(', ', $suspects)
        ));

        // PREMISE, the other direction: the census input really is this repository's schema, so
        // the absence above is a reading of 213 tables and not of an empty list.
        $this->assertContains('orders', $tables, 'premise: the census read the real schema.');
        $this->assertContains('shipping_methods', $tables,
            'premise: and it DOES contain the shipping vocabulary that exists -- a method and a '
            . 'zone. The gap is the shipment, not the word "shipping".');

        $this->assertContains('shippings', $tables,
            'premise, and a trap worth naming: a table called `shippings` EXISTS, and it is a '
            . 'name/description/slug lookup of shipping providers -- not a shipment record. A '
            . 'census keyed on the word "shipping" would read it as shipment support and be '
            . 'wrong, which is why the predicate above keys on the CONCEPT.');
    }

    /**
     * THE OTHER DIRECTION OF THE DECLARATION ABOVE: bullet 3's warehouse half really does exist.
     *
     * Added 2026-11-27 with `P04-P4-02`. Without it the subtraction in the method above could
     * outlive the tables it names — a declaration that blunts a census for a table that is no
     * longer there, which is the failure `InventoryQuantitySourceAndWarehouseTest`'s own
     * `PERMITTED_COLUMNS` loop exists to prevent.
     *
     * It deliberately asserts only the SCHEMA. What those tables do, and the per-warehouse
     * quantities and automatic fulfilment selection built on them, are driven by
     * `WarehouseDimensionTest`, `WarehouseSelectorTest` and `WarehouseStockSourcingTest`; this file
     * is a census and says so in its header.
     */
    public function test_bullets_3_and_4_the_warehouse_half_really_does_exist_now(): void
    {
        $tables = $this->tableNames();

        foreach (['warehouses', 'product_warehouse_stock'] as $declared) {
            $this->assertContains(
                $declared,
                $tables,
                "The shipment census above subtracts `$declared` by name as bullet 3's warehouse "
                . 'half. That table is gone, so the subtraction is stale: delete it rather than '
                . 'leaving a declaration that silently widens what the census would wave through.'
            );
        }

        /*
         * AND THE PARTIAL-SHIPMENT HALF EXISTS TOO, as of 2026-12-05 -- so this clause now asserts
         * the OPPOSITE of what it did, and the way the old one failed is worth keeping.
         *
         * **IT WAS `assertNotContains('shipments', $tables)` AND IT PASSED WHILE THE THING IT
         * WATCHES FOR ARRIVED.** `INV-008` named the tables `order_shipments` and
         * `order_shipment_lines`, and an exact-name check for `shipments` matches neither. The
         * census above -- which enumerates every table and tests each against a CONCEPT pattern --
         * caught them and failed correctly; this guard, keyed on the one spelling somebody thought
         * of, waved them through. That is `CLAUDE.md`'s dangerous-spellings trap landing inside the
         * guard built to catch this very arrival, which is why both halves are now asserted by
         * presence against the declared names the census subtracts.
         */
        foreach (['order_shipments', 'order_shipment_lines'] as $declared) {
            $this->assertContains(
                $declared,
                $tables,
                "The census above subtracts `$declared` by name as bullet 3's partial-shipment "
                . 'half. That table is gone, so the subtraction is stale: delete it, and re-read '
                . 'bullets 3 to 6, which now rest on it existing.'
            );
        }

        /*
         * WHAT IS STILL OPEN HERE, so the bullet is not read as finished: bullet 4's COST third
         * (no cost or charge column on `order_shipments`), and what a partial shipment makes
         * `orders.delivered_status` mean -- `P04-P4-03`'s owner question `H4`, which Decision 8
         * did not answer.
         */
        $moneyish = array_values(array_filter(
            $this->shipmentColumnNames(),
            fn (string $c): bool => (bool) preg_match('/cost|charge|price|amount|fee|freight/', $c)
        ));

        $this->assertSame([], $moneyish,
            'A money-shaped column has appeared on the shipment tables: '
            . implode(', ', $moneyish) . ". Bullet 4 asks for tracking, COST and carrier per "
            . 'shipment and is recorded above as two thirds met precisely because no such column '
            . 'existed. Re-read that bullet rather than leaving it understating what is built. '
            . 'Keyed on the money CONCEPT and not on one spelling, which is the mistake the clause '
            . 'above this one records making.');
    }

    /**
     * AND THE ORDER CARRIES NO PER-SHIPMENT DATA EITHER — bullet 4 from the other side.
     *
     * `orders` has `delivery_id` and `deliveryboy_id` (who delivers) but no carrier name, no
     * tracking number and no shipment reference. The only `parcel_tracking` column in the schema
     * is on `zid_orders`, a sales-channel table, so it serves that channel and not the platform's
     * own fulfilment.
     */
    public function test_bullet_4_the_orders_table_has_no_carrier_tracking_or_shipment_column(): void
    {
        $migrations = array_merge(
            glob($this->root() . '/database/migrations/*orders_table.php') ?: [],
            glob($this->root() . '/database/migrations/*to_orders_table.php') ?: []
        );

        $this->assertNotSame([], $migrations, 'premise: the orders migrations were found.');

        $columns = [];

        foreach ($migrations as $file) {
            $isPlatformOrders = ! str_contains(basename($file), 'zid')
                && ! str_contains(basename($file), 'plan_orders');

            if (! $isPlatformOrders) {
                continue;
            }

            preg_match_all("/table->[a-zA-Z]+\('([a-z0-9_]+)'/", (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $column) {
                $columns[$column] = true;
            }
        }

        $this->assertArrayHasKey('delivered_status', $columns,
            'premise: the census read the platform orders table, which carries ONE delivery state '
            . 'for the WHOLE order.');

        foreach (['tracking_number', 'parcel_tracking', 'carrier', 'carrier_name', 'shipment_id', 'awb'] as $absent) {
            $this->assertArrayNotHasKey($absent, $columns, sprintf(
                'bullet 4 asks for tracking, cost and carrier per shipment. `orders.%s` has '
                . 'appeared, so per-shipment data may now exist. Columns found: %s',
                $absent, implode(', ', array_keys($columns))
            ));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | BULLET 6 — and this is the one a naive reconciliation marks green
    |--------------------------------------------------------------------------
    */

    /**
     * **BULLET 6's SHIPMENT-SPLIT CAUSE IS UNREACHABLE, WHICH IS NOT THE SAME AS SATISFIED.**
     *
     * *"Prevent duplicate stock deduction or duplicate collection caused by splitting a shipment."*
     * There is no shipment entity (above) and `orders.delivered_status` is a single value for the
     * whole order, so an order cannot be partially shipped and the stated CAUSE cannot occur.
     *
     * A reconciliation that recorded "no duplicate deduction observed" would be reading an absence
     * as a control. The honest disposition is: the prohibition holds today **because the feature it
     * constrains does not exist**, and it becomes a live requirement the moment bullet 3 is built.
     * This test exists to make that conditional explicit — if a shipment table ever arrives, the
     * test above reddens and a reader lands here.
     */
    /**
     * **RENAMED 2026-12-05 AND THE ASSERTIONS DELIBERATELY LEFT ALONE.** The old name was
     * `test_bullet_6_the_split_shipment_cause_cannot_occur_because_the_order_has_one_delivery_state`,
     * and `INV-008` made its first clause false: parcels exist, so the cause CAN occur. What this
     * method actually measures was true before and is true now -- that `FulfilmentStateMachine`,
     * which governs the ORDER's delivery progress, knows nothing of shipments or per-line states --
     * and that is why it still passes. So the assertions stand and the NAME was the stale part,
     * which is this file's recurring lesson in its smallest form.
     *
     * The two machines are separate on purpose: order progress stays single-state here, while a
     * parcel's own lifecycle lives in `ShipmentState`. Bullet 6's stock half is answered elsewhere
     * (shipping deducts nothing; see the bullet above), so this method is now one of two controls
     * rather than the whole of one -- and it is the control that would fail first if order-level
     * progress ever became per-shipment, which is the change that would give bullet 6 a live money
     * consequence.
     */
    public function test_bullet_6_order_level_delivery_progress_is_still_single_state(): void
    {
        $machine = $this->sourceWithoutComments('app/Support/Orders/FulfilmentStateMachine.php');

        foreach (['STATE_DELIVERED', 'STATE_SHIPPED', 'STATE_PICKED_UP'] as $state) {
            $this->assertStringContainsString($state, $machine, sprintf(
                'premise: the fulfilment state machine declares %s, so it really is what governs '
                . 'delivery progress.', $state
            ));
        }

        foreach (['shipment', 'per_line', 'partial_shipment', 'line_status'] as $absent) {
            $this->assertStringNotContainsString($absent, $machine, sprintf(
                'the fulfilment state machine now names `%s`. If delivery progress has become '
                . 'per-line or per-shipment, bullet 6\'s prohibition stops being vacuous and '
                . 'becomes a live requirement with a MONEY consequence (duplicate collection). '
                . 'Read this docblock before relaxing this.', $absent
            ));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | BULLETS 1, 2 and 10
    |--------------------------------------------------------------------------
    */

    /**
     * BULLET 1: **one** carrier integration, not "multiple delivery companies".
     *
     * Counted from the host's own controllers rather than from a module list, because the one
     * integration that exists is host-side and a module census would miss it.
     */
    public function test_bullet_1_exactly_one_external_carrier_integration_exists(): void
    {
        $controllers = glob($this->root() . '/app/Http/Controllers/*.php') ?: [];

        $this->assertGreaterThan(50, count($controllers), 'premise: the controller scan found them.');

        $carriers = [];

        foreach (array_merge($controllers, glob($this->root() . '/app/Http/Controllers/Api/*.php') ?: []) as $file) {
            if (preg_match('/^(DeliverySyria|Aramex|DHL|Fedex|Bosta|Shipox|Mylerz)/', basename($file), $m)) {
                $carriers[$m[1]] = true;
            }
        }

        $this->assertSame(['DeliverySyria'], array_keys($carriers), sprintf(
            'bullet 1 asks for integration with MULTIPLE delivery companies. Exactly one exists. '
            . 'A second arriving is progress and must be recorded against the family rather than '
            . 'absorbed. Found: %s', implode(', ', array_keys($carriers))
        ));
    }

    /**
     * BULLET 2: the **authorised override exists and the automatic suggestion does not**, which is
     * the half of the bullet that is easy to miss.
     *
     * `order_assign` validates `delivery_boy` as `required|integer|exists:delivery_boys,id` and
     * then calls `$this->authorize('assign', $order)`. So a human always names the driver, under a
     * policy — the override is built, and there is nothing for it to override.
     */
    public function test_bullet_2_driver_assignment_is_manual_and_authorised_with_no_automatic_suggestion(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/OrderController.php');

        $start = strpos($source, 'function order_assign');
        $this->assertNotFalse($start, 'premise: the assignment handler exists.');

        $handler = substr($source, $start, 2500);

        $this->assertStringContainsString("'delivery_boy' => 'required", $handler,
            'MEASURED: the driver is a REQUIRED request parameter, so assignment is manual. '
            . 'Bullet 2 asks for an automatic suggestion with an authorised override.');

        $this->assertStringContainsString("authorize('assign'", $handler,
            'and the override half IS built: the assignment is policy-gated. So bullet 2 is '
            . 'half-satisfied, not unsatisfied, and saying only "no auto-assignment" would '
            . 'understate what exists.');

        foreach (['suggest', 'recommend', 'auto_assign', 'autoAssign'] as $absent) {
            $this->assertStringNotContainsString($absent, $handler, sprintf(
                'a suggestion mechanism (`%s`) has appeared in the assignment handler; bullet 2 '
                . 'may now be satisfiable and the family disposition must be re-read.', $absent
            ));
        }
    }

    /**
     * BULLET 10: the CARRIER half is built, the DRIVER half is not, and no punctuality figure
     * exists anywhere.
     *
     * **THIS CASE USED TO ASSERT A FLAT ABSENCE AND IT WAS CORRECT UNTIL 2026-12-05.** It read
     * `delivery_boy`, `deliveryboy_id`, `carrier` and `delivery_company` out of
     * `ReportController` and required all four to be missing, with the message *"so this bullet is
     * buildable rather than blocked"*. The carrier half was then built, which is what that message
     * invited, and the word `carrier` appeared in the controller — so the case failed against
     * PROGRESS. It is converted rather than exempted: adding `carrier` to an exception list would
     * have left the census asserting an absence that is no longer true and said nothing about what
     * replaced it, and deleting the case would have removed the only instrument watching the
     * driver half. The three driver spellings are still asserted ABSENT, in the same safe
     * direction, paired with the presences below.
     *
     * **THE OLD DOCBLOCK'S REASON FOR BEING A SOURCE CENSUS IS NOW HISTORICAL AND IS CORRECTED
     * HERE RATHER THAN REPEATED.** It said *"most of that controller cannot run under the suite
     * (37 `MONTH(` / 10 `YEAR(` in `selectRaw`, absent from SQLite)"*. Those constructs were
     * removed on 2026-12-01: `MONTH(`, `YEAR(`, `DATE_FORMAT(` and `DAYNAME(` occur ZERO times in
     * that file once comments are stripped (`CLAUDE.md` §1, re-measured three times that day), and
     * `ChartReportsSuiteReachabilityTest` drives its chart handlers on SQLite. This stays a source
     * census because it is asking a question about the WHOLE 4,800-line file — which dimensions
     * any report names — and that is not a question a driven test can answer. The new handler
     * itself IS driven, by `Tests\Feature\Merchant\DeliveryPerformanceReportScreenTest` and
     * `Tests\Feature\Commerce\CarrierPerformanceTest`.
     */
    public function test_bullet_10_the_carrier_half_is_built_and_the_driver_half_is_not(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/ReportController.php');

        $this->assertStringContainsString('function', $source, 'premise: the file was read.');
        $this->assertGreaterThan(50000, strlen($source),
            'premise: and it is the real report controller, not a stub.');

        /* THE CARRIER HALF, AS PRESENCES. A dimension that exists only in a support class is not a
           report; the handler is what makes it reachable, and `ReportPermission::ACTIONS` is what
           gates it (asserted in both directions by `ReportAuthorizationTest`). */
        $this->assertStringContainsString('function deliveryPerformanceReport', $source,
            'bullet 10\'s carrier report handler has left ReportController; if it moved, this '
            . 'census must follow it rather than reporting the bullet unbuilt again.');

        $reader = $this->sourceWithoutComments('app/Support/Shipping/CarrierPerformance.php');

        $this->assertStringContainsString('shipping_methods', $reader,
            'the carrier dimension is the shipping method the order was placed with.');
        $this->assertStringContainsString('orders.store_id', $reader,
            '`Order` is outside `scoped_models`, so the reader names its own tenant predicate.');

        /* THE DRIVER HALF, AS ABSENCES — the same three spellings the flat version used, minus
           `carrier`, which is now a presence above. `delivery_earnings` still holds
           `delivery_boy_id`, `shipping_cost`, `commission_amount`, `status` and `paid_at`, so this
           half remains buildable rather than blocked. */
        foreach (['delivery_boy', 'deliveryboy_id', 'delivery_company'] as $absent) {
            $this->assertStringNotContainsString($absent, $source, sprintf(
                'bullet 10\'s DRIVER half: `%s` has appeared in ReportController, so a per-driver '
                . 'performance dimension may now exist and the family disposition must be '
                . 're-read. The carrier half is already built and is asserted above.', $absent
            ));
        }

        /* AND THE CLAUSE THAT BOUNDS THE BULLET. "From actual data" forbids a punctuality figure,
           because no expected delivery date is recorded anywhere; a later change that approximated
           one would satisfy the bullet's words and break its meaning. The schema half of this is
           in `CarrierPerformanceTest::test_the_reader_offers_no_on_time_or_sla_figure`. */
        foreach (['on_time', 'onTime', 'sla_', 'promised_date'] as $invented) {
            $this->assertStringNotContainsString($invented, $reader, sprintf(
                '`%s` has appeared in the carrier reader. No order carries an expected delivery '
                . 'date, so any punctuality figure is an invented deadline.', $invented
            ));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | BULLET 8 — the one that must NOT be built
    |--------------------------------------------------------------------------
    */

    /**
     * BULLET 8 IS GATED BY AN OWNER DECISION AND IS NOT A GAP TO CLOSE.
     *
     * *"Import COD statements, reconcile, detect discrepancies."* The machinery is designed:
     * `CodCollectionService` guards on its own `TABLE` constant and
     * `PaymentVerificationService::codMayBeSettled()` returns false without an event. The table is
     * **deliberately absent under decision D-15**, and `GATE-F-RECONCILIATION-ITEMS.md` R2 (17 COD
     * orders recorded paid with no collection evidence) depends on that absence for its premise.
     *
     * This test asserts the SERVICES still exist and still guard, which is the half a reader needs
     * in order to understand that bullet 8 is **blocked, not missing**. The absence of the table
     * itself is `CodCollectionEventsTablePromotedTest`'s subject and is not duplicated here.
     */
    public function test_bullet_8_the_settlement_machinery_exists_and_is_gated_rather_than_absent(): void
    {
        $service = $this->sourceWithoutComments('app/Services/CodCollectionService.php');

        $this->assertStringContainsString('cod_collection_events', $service,
            'premise: the service names the table its own guard is keyed on, so bullet 8 is '
            . 'DESIGNED. Reporting it as "missing functionality" and building it would silently '
            . 'activate settlement behaviour against decision D-15.');

        $verification = $this->sourceWithoutComments('app/Services/PaymentVerificationService.php');

        $this->assertStringContainsString('codMayBeSettled', $verification,
            'and the predicate that consumes it exists too. Both halves are written; only the '
            . 'table is withheld, and withholding it is the decision.');
    }
}
