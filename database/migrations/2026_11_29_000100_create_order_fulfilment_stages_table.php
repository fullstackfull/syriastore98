<?php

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
 * **DEVELOPMENT AND TEST ONLY, exactly as `order_return_inspections`, `module_payment_initiations`,
 * `plan_purchase_intents` and `orders.replaced_order_id` are, and for the reason their headers
 * give:** the restriction is on who may run a migration against production, which is the owner's,
 * and it is not a property of this file. **Nothing here has been run against production and
 * nothing may be without that decision.** `App\Services\OrderFulfilment::available()` answers
 * false where the table does not exist, and every entry point checks it first, so until an owner
 * runs this the workflow is simply absent and no order path behaves differently.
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
     */
    public function down(): void
    {
        // Intentionally empty. See the method docblock.
    }
};
