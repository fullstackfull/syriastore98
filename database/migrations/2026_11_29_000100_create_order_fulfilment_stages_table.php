<?php

use App\Support\Database\OrderFulfilmentStageSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ORD-008` — THE PICKED AND PACKED FULFILMENT STAGES, AS A SEPARATE DIMENSION.
 *
 * The plan's §04-C clause, verbatim: *«Picking وPacking والباركود والملصقات والفواتير»* —
 * `MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md:287`, tracked as `ORD-008` / `GAP-185`. Four of its
 * five nouns were already delivered; the fulfilment **stage** was the fifth, and
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s own row says so: *"**no picked/packed fulfilment
 * STAGE**"*, with the next action *"put the fulfilment-stage question to the owner"*. The owner
 * answered on 2026-11-29: **add the stages, additively**, and use a backward-compatible additive
 * representation if extending `delivered_status` cannot preserve compatibility and clear state
 * semantics. It cannot, for two measured reasons recorded in {@see \App\Support\Orders\FulfilmentStage}.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * PROMOTED INTO THE NORMAL DEVELOPMENT AND TEST SEQUENCE — OWNER DECISION, 2026-11-30, VERBATIM
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 *     ORD-008 migration: Authorize migration promotion into the normal development and test
 *     migration sequence. Verify fresh installation, upgrade compatibility, rollback safety,
 *     existing order integrity and backward API compatibility on real MySQL/MariaDB.
 *     Production migration execution is NOT authorized.
 *
 * **PRODUCTION EXECUTION REMAINS UNAUTHORISED AND HAS NOT HAPPENED.** The promotion is of the
 * migration's standing in the DEVELOPMENT AND TEST sequence, exactly as the decision words it; the
 * restriction on who may run a migration against production is the owner's and is not a property of
 * this file. `App\Services\OrderFulfilment::available()` answers false where the table does not
 * exist, and every entry point checks it first, so where this has not been run the workflow is
 * simply absent and no order path behaves differently. Its two siblings in that posture —
 * `order_return_inspections` and the `module_payment_initiations` / `plan_purchase_intents` pair —
 * are unchanged by this decision, which names ORD-008 only.
 *
 * The five conditions are measured on a real server by
 * `tests/Support/Security/bin/verify-ord008-migration-on-mysql.php` (on the roster in
 * `run-mysql-verifications.sh`), which creates and drops its own throwaway databases and never
 * touches one it did not create. Each condition is named in that script's output: FRESH
 * INSTALLATION, UPGRADE COMPATIBILITY, ROLLBACK SAFETY, EXISTING ORDER INTEGRITY, BACKWARD API
 * COMPATIBILITY. `tests/Unit/Database/Ord008MigrationPromotionTest` holds the part the suite can
 * assert on SQLite, driving this file's own `up()` and `down()`.
 *
 * **AND THE BLIND EARLY RETURN IS GONE, which is what promotion actually costs.** `up()` still
 * returns early when the table is there — that is what makes a re-run a no-op — but it no longer
 * does so on the NAME ALONE. A bare `if (Schema::hasTable(...)) return;` answers *"is there
 * something by this name"* when a migration needs *"is it the table I would have created"* — so it
 * records the migration as **Ran** against a structure nobody verified and the wrong schema becomes
 * permanent AND invisible. That is
 * `GateFSchemaGuard`'s opening paragraph and `ThemeSchemaGuard`'s measured defect, and for this
 * table the hazard is concrete: a first draft of it carried a `notes` column (see below), and
 * without `order_fulfilment_stages_order_unique` the `upsert()` in `OrderFulfilment::record()` has
 * no conflict target and MySQL writes a second row for the same order.
 * {@see OrderFulfilmentStageSchema::assertCompatible()} compares the live structure against a
 * MEASURED `SHOW CREATE TABLE` and **throws naming every disagreement**, changing nothing.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * A NEW TABLE, AND NOT A COLUMN ON `orders` — THREE REASONS, EACH MEASURED
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   1. `orders.delivered_status` already carries a fulfilment state, a PAYMENT state (7) and an
 *      order TYPE (8) in one integer, two of which duplicate a dedicated column
 *      (`App\Support\Orders\OrderStateDimensions`, `ORD-003`). Two more values would deepen the
 *      conflation the owner's "clear state semantics" condition rules out.
 *   2. The shipped Flutter admin app reads the INTEGER — a grep of the whole client for
 *      `order_status_key` returns **zero** hits — and renders `'status_unrecognised'.tr` for a
 *      value outside 0..8 (`order_status_badge.dart`, `getOrderLabel`'s `default:`). A merchant
 *      would read "status unrecognised" on their own order.
 *   3. `orders.product_order_status` is NOT free for this: `packages/workdo/LotteryPrizes` writes
 *      and queries the literal `'lottery_order'` in it (`LotteryResultController`,
 *      `LotteryOrderController`, `LotteryOrderData`). Reusing it would collide with a live module.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * UNIQUE (store_id, order_id) — ONE CURRENT STAGE PER ORDER
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A stage change REPLACES the row rather than appending a second one, so nothing that reads this
 * table ever has to resolve a disagreement between two rows. `RefundPolicy::allows()` documents
 * what the alternative costs: `order_refund_settings` permits duplicate rows, three reads of it
 * carry no `ORDER BY`, and the screen and the gate **can** therefore disagree about the same store.
 * The trail of who changed a stage and when is `AuditLog::record()`'s, which is where this codebase
 * already keeps actor history — the same split `order_return_inspections` made.
 *
 * `store_id` leads the key because it is the tenancy predicate and every statement in
 * `OrderFulfilment` names it: `Order` is not in `config/tenancy.php`'s `scoped_models`, so **no
 * global scope would supply a predicate even if a model existed**, and `null_tenant => 'open'`
 * means none is added when no tenant resolves.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * `picked_at` AND `packed_at` BESIDE `stage`, NOT INSTEAD OF IT
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `stage` is the single source of the current state; the two stamps answer *when each of the
 * plan's two events happened*, which `updated_at` cannot — it holds only the last write. The
 * service is the only writer and derives both from the stage, so they cannot disagree with it:
 * a pack keeps the pick's stamp, and reverting to `picked` clears `packed_at`. (Keeping a stamp
 * that outlived its stage is how `order_return_inspections` nearly shipped a `created_at` equal to
 * `updated_at` on every row — a column that says nothing while looking as though it says when the
 * goods were first examined.)
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * `warehouse_id` IS THE MULTI-WAREHOUSE COORDINATION POINT, AND IT IS NULLABLE FOR A REASON
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The owner's decision says *"Coordinate this implementation with the multi-warehouse merchant
 * workflow"*. Picking is a warehouse activity, so a pick may name the warehouse the goods came off
 * — validated against `App\Services\WarehouseInventory::ownsWarehouse($order->store_id, $id)`,
 * which is that workstream's own rule rather than a second copy of it, asked of the ORDER's store
 * and never of request input. It is NULLABLE because `WarehouseInventory::available()` is false
 * where the warehouse tables have not been installed either, and a store that has recorded no
 * warehouses still picks parcels. **No foreign key**, for `orders.replaced_order_id`'s reason:
 * `orders` is read by 70 vendored modules, a real FK changes what a `DELETE` does for all of them,
 * and the integrity this needs is *"the row belongs to this store"* — which a FK cannot express and
 * `OrderFulfilment` writes in PHP, where the store predicate can be written.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * ASSERT COMPATIBILITY RATHER THAN TRUST THE NAME — see the header. This THROWS, naming
         * every disagreement, and changes nothing; it returns quietly when the table is absent
         * (there is then nothing to compare) and when it is already exactly this structure, which
         * is what makes a re-run a true no-op rather than a recorded assumption.
         */
        OrderFulfilmentStageSchema::assertCompatible();

        if (Schema::hasTable('order_fulfilment_stages')) {
            return;
        }

        Schema::create('order_fulfilment_stages', function (Blueprint $table) {
            $table->bigIncrements('id');

            /* The tenancy predicate. Not inherited from a scope — see the header. */
            $table->unsignedBigInteger('store_id')->index();

            $table->unsignedBigInteger('order_id');

            /*
             * One of `App\Support\Orders\FulfilmentStage::RECORDED`. A plain string, like
             * `order_return_inspections.verdict`, and for the same reason: a database enum would
             * have to be migrated to add a stage, and the vocabulary is the application's.
             *
             * NOT NULLABLE and with no default: `not_started` is the ABSENCE of a row, so a row
             * with no stage would be a third reading of the same fact.
             */
            $table->string('stage', 32);

            /* The warehouse the goods were picked from, when the store records warehouses. */
            $table->unsignedBigInteger('warehouse_id')->nullable();

            $table->timestamp('picked_at')->nullable();
            $table->timestamp('packed_at')->nullable();

            /* `users.id` of whoever recorded it. Nullable: a row written by a future automated
               path would have no user, and inventing one would be a false attribution. */
            $table->unsignedBigInteger('recorded_by')->nullable();

            /*
             * NO `notes` COLUMN, AND THAT IS A DECISION RATHER THAN AN OMISSION. A first draft had
             * one, `OrderFulfilment::record()` wrote it and the door accepted it -- and NOTHING
             * collected or displayed it, which is the F237 shape this repository keeps re-finding:
             * a field that exists and no product surface reaches. Adding a textarea for it would
             * also have put a SECOND place for order text on a screen that already has the Order
             * Notes card, with its own `Manage Order Note` permission and its own model. If
             * picking notes are wanted, `OrderNote` is where they belong.
             */

            $table->timestamps();

            $table->unique(['store_id', 'order_id'], 'order_fulfilment_stages_order_unique');
        });
    }

    /**
     * A DOCUMENTED NO-OP, the same posture as `create_order_return_inspections_table` and every
     * GATE F migration.
     *
     * The rows here are a HUMAN'S RECORD of physical work: which parcels a warehouse has picked and
     * packed, and when. Nothing reconstructs that from anywhere else — `orders.delivered_status` is
     * deliberately untouched by this workflow, which is the whole point of it — so a `down()` that
     * dropped this table would silently destroy a merchant's live fulfilment queue.
     *
     * Two GATE F drafts dropped a column *because* it existed and a rollback destroyed 45
     * `cost_price` values; the lesson this repository took is that a reversible-looking `down()` on
     * a data table is a loaded gun. Removing this table is a deliberate operator action, not a
     * rollback.
     *
     * **PROMOTION DID NOT CHANGE THIS, AND THE DISPOSITION IS NOW MEASURED RATHER THAN READ.** The
     * owner's 2026-11-30 decision asks for *rollback safety* to be verified, and the safe
     * behaviour of a table holding a human's record of physical work is to survive a rollback —
     * not to be reversible. So the no-op stands, and two instruments assert it instead of the
     * reader taking the docblock's word:
     * `Ord008MigrationPromotionTest::test_down_drops_nothing_and_keeps_every_row` runs this method
     * over a populated table and compares every row, and the MySQL script's ROLLBACK SAFETY section
     * runs `php artisan migrate:rollback` on a real server and reports what the table and its rows
     * look like afterwards. **The cost of the no-op is stated rather than hidden:** a rollback
     * leaves the table in place while un-recording the migration, so the next `migrate` runs `up()`
     * again — which is why `up()` must be, and is, a verified no-op against the structure it
     * already built. That is the behaviour the script's UPGRADE COMPATIBILITY section measures.
     */
    public function down(): void
    {
        // Intentionally empty. See the method docblock.
    }
};
