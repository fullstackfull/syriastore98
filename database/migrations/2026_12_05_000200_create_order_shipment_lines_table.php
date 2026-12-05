<?php

use App\Support\Database\OrderShipmentSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `INV-008` — WHICH UNITS OF WHICH LINES ARE IN THE PARCEL. THE HALF THAT MAKES IT PARTIAL.
 * =================================================================================================
 *
 * The owner's ruling of 2026-12-05 asks for *"order-line quantities and partial fulfilment"* and
 * forbids substituting *"derived order-status labels for actual partial-shipment functionality"*.
 * `order_shipments` records the parcel; this table records what is in it, and without it the whole
 * feature is one more order-level label. **No production migration is authorized** — see the
 * sibling migration's header, which carries the ruling verbatim.
 *
 * -------------------------------------------------------------------------------------------------
 *  `line_key` IS THE LINE'S IDENTITY, AND IT IS A STRING FOR A MEASURED REASON
 * -------------------------------------------------------------------------------------------------
 *
 * **AN ORDER LINE IN THIS SCHEMA IS AN ENTRY IN THE `orders.product_json` BLOB. There is no
 * `order_products` table — measured: the string occurs in no migration, in no model and in no
 * vendored package's schema** (the one grep hit in the tree is a Blade view name,
 * `reports/order_product_chart.blade.php`). So a line has no primary key of its own, and a shipment
 * line has to name one somehow.
 *
 * `line_key` is the blob's own array key, stored as the string it is in JSON. **Not an integer**,
 * because `json_decode(..., true)` gives `'0'`, `'1'` for a list and arbitrary string keys for an
 * object — `Order::order_detail()` already handles an order whose `product_json` decoded to a single
 * ASSOCIATIVE line rather than a list, and `Order::linesWithStockRestoredStamp()` compares its keys
 * with `(string)` for exactly that reason. An integer column would coerce a string key to 0 and
 * attribute the parcel to the wrong line.
 *
 * `product_id` and `variant_id` are stored **beside** it rather than instead of it, and the division
 * of labour is deliberate:
 *
 *   - `line_key` is the IDENTITY. An order may legitimately carry the same product and variant on
 *     two lines (two price tiers, two customisations), and `(product_id, variant_id)` cannot tell
 *     them apart — `OrderController::order_view()`'s availability merge documents that exact
 *     collision and tolerates it because both entries hold the same value. A shipment cannot
 *     tolerate it: the two lines have different quantities.
 *   - `product_id` / `variant_id` are the READABLE record and the cross-check. They are what a
 *     merchant sees on a packing list, and what lets a reader of this table alone see what moved.
 *     `OrderShipments::record()` resolves them FROM the order's own line and never from the request,
 *     so they cannot name a product the order does not carry.
 *
 * -------------------------------------------------------------------------------------------------
 *  `order_id` AND `store_id` ARE DENORMALISED ONTO THIS TABLE, ON PURPOSE
 * -------------------------------------------------------------------------------------------------
 *
 * Both are derivable through `shipment_id`. They are repeated here because the over-ship bound's
 * read is *"how many units of this order are on live shipments"*, and with them it is one indexed
 * query against this table joined to the parent's state — without them every remaining-quantity
 * read would start from the parent, and a surface that forgot the join would get another store's
 * figures. `store_id` in particular is the tenancy predicate: with no Eloquent model and no entry in
 * `config/tenancy.php`'s `scoped_models`, **nothing supplies one for free**, and with
 * `null_tenant => 'open'` an unresolved scope adds no predicate at all. So the column has to be here
 * for the service to be able to name it, which is also what
 * `Feature\Tenancy\ServiceLayerRawQueryInventoryTest` counts.
 *
 * The cost of the denormalisation is that the two could drift from the parent's. They cannot: this
 * table has one writer, `OrderShipments::record()`, which takes both values from the SAME resolved
 * order row it writes the parent from, inside one transaction.
 *
 * @see \App\Support\Database\OrderShipmentSchema
 * @see \App\Services\OrderShipments
 * @see \Tests\Unit\Database\OrderShipmentTablesPromotedTest
 * @see tests/Support/Security/bin/verify-inv008-shipment-migrations-on-mysql.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('order_shipment_lines')) {
            OrderShipmentSchema::assertLinesCompatible();

            return;
        }

        Schema::create('order_shipment_lines', function (Blueprint $table) {
            $table->id();

            /** The parcel. No foreign key — the sibling migration's header gives the reasons. */
            $table->unsignedBigInteger('shipment_id');

            /** Denormalised from the parent, inside the same transaction. See the class header. */
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('order_id');

            /** The `orders.product_json` array key, as the string JSON gives it. See the header. */
            $table->string('line_key', 64);

            /** Resolved from the order's own line, never from the request. The readable record. */
            $table->unsignedBigInteger('product_id');

            /*
             * `0` for a line with no variant, which is `WarehouseInventory::NO_VARIANT`'s value and
             * the shape `order_exchanges.variant_id` already uses. NOT nullable: a nullable column
             * would make `variant_id IS NULL` and `variant_id = 0` two spellings of the same fact,
             * and some reader would eventually use the wrong one.
             */
            $table->unsignedBigInteger('variant_id')->default(0);

            /*
             * HOW MANY UNITS OF THAT LINE ARE IN THIS PARCEL.
             *
             * **UNSIGNED, which is a bound the engine cannot be talked out of.** A negative quantity
             * would ADD headroom to the over-ship guard — the sum of committed units would fall —
             * so the one shape that defeats the whole control is refused at the column. The service
             * refuses it too (`FILTER_VALIDATE_INT` and `> 0`), and both are wanted: CLAUDE.md
             * records that `products.product_stock` being a SIGNED integer is how a subtraction went
             * negative with no concurrency required at all.
             *
             * NOT NULL and no default: a shipment line with no quantity is not a shipment line.
             */
            $table->unsignedInteger('quantity');

            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            /*
             * ONE ROW PER LINE PER PARCEL, enforced at the engine.
             *
             * Not an optimisation: without it a single `record()` call carrying the same line twice
             * would write two rows whose quantities both count, so the request's own total would be
             * checked against the bound while the stored total exceeded it. The service collapses a
             * repeated key before it counts anything, and this is the second line of defence for the
             * day somebody writes a second door.
             */
            $table->unique(['shipment_id', 'line_key'], 'order_shipment_lines_line_unique');

            /*
             * THE OVER-SHIP BOUND'S OWN READ: every line row of this order, in this store. `store_id`
             * leads so a tenant-scoped read is a prefix of the index, and no separate index on it is
             * needed.
             */
            $table->index(['store_id', 'order_id'], 'order_shipment_lines_store_order_index');

            /* The parcel's own contents, for the packing list and the detail screen. */
            $table->index(['shipment_id'], 'order_shipment_lines_shipment_index');
        });

        OrderShipmentSchema::assertLinesCompatible();
    }

    public function down(): void
    {
        // A DOCUMENTED NO-OP, for the sibling migration's reasons and one more that is specific to
        // this table: dropping it alone would leave `order_shipments` standing with every parcel's
        // CONTENTS gone, so each shipment would read as covering nothing and the over-ship bound
        // would hand a merchant the whole order's headroom again -- units that have already left the
        // premises, offered for shipping a second time. A partial rollback of this pair is worse
        // than either whole state.
        //
        // Two GATE F drafts dropped a column BECAUSE it existed and a rollback destroyed 45 real
        // `products.cost_price` values. Drop this table by hand, on purpose, with a backup, or not
        // at all.
    }
};
