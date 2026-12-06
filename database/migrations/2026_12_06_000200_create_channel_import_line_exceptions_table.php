<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `P04-CH-01` / `CHAN-001`…`CHAN-004` OBLIGATION 4 — THE LINES AN IMPORT COULD NOT MATCH.
 *
 * *«استيراد الطلبات الخارجية دون تكرار»* — importing external orders without duplication. §04-G's
 * fourth bullet. `channel_order_imports` is the DEDUPLICATION claim; this table is the other half
 * nothing had: **what the import could not understand, so a merchant can resolve it.**
 *
 * **DEVELOPMENT AND TEST ONLY**, as `sales_channels`, `channel_order_imports`, `channel_sync_states`,
 * `product_warehouse_stock` and `order_return_inspections` are, and for the reason their headers
 * give: the restriction is on who may run a migration against production, which is the owner's
 * decision and not a property of this file. `ChannelImportExceptions::available()` answers false
 * where the table is absent.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THIS TABLE EXISTS: THE ALTERNATIVE IS A WRONG ORDER OR A LOST ONE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * An external order names products in the CHANNEL's vocabulary — a SKU, a title — and a store's own
 * catalogue may not hold a match. There are only three things an importer can do with a line it
 * cannot match, and two of them are defects:
 *
 *   **DROP IT.** The order is created missing a line, so its total disagrees with what the shopper
 *   paid, the missing goods are never picked, and nothing anywhere says so. A financially wrong
 *   order that ships.
 *   **REFUSE THE WHOLE ORDER AND FORGET IT.** The shopper has paid on the channel and the merchant
 *   never hears about the order. CLAUDE.md records this exact direction as the worse failure in this
 *   feature already — *"a silently dropped external order, not a duplicate … because a duplicate is
 *   visible and a missing order is not"* (`ExternalOrderImport::claim()`, fixed 2026-12-03).
 *   **HOLD THE ORDER AND SURFACE THE LINE.** This table. The claim in `channel_order_imports` is
 *   kept with no `local_id`, which that table's own header already calls *"an import that was seen
 *   and not finished, which is a state worth being able to see"*, and every line the importer could
 *   not match becomes a row here for the merchant to answer.
 *
 * **NO PARTIAL ORDER IS EVER WRITTEN**, which is the decision this shape encodes: a partial order's
 * total is wrong and a wrong total is worse than a late order, because the first ships and the
 * second waits.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * A RESOLUTION IS DURABLE, SO THE SECOND ORDER WITH THAT SKU MATCHES ITSELF
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `resolved_product_id` is the merchant's answer to *"which of my products is this"*, and
 * `ChannelOrderImporter` consults resolved rows for the same `(store, channel, sku)` when it
 * matches a LATER order's lines. So a merchant answers a SKU once rather than once per order, which
 * is the difference between a feature and a chore. That is also why the SKU is stored even on a row
 * that is resolved: the row is the mapping as well as the exception.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE TENANT IS NOT NULLABLE, AND `external_line_ref` IS NOT EITHER
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `store_id` is `NOT NULL`, unlike `channel_order_imports`'s. That table's is nullable because a
 * Zid delivery arrives with no column tying the channel store to a tenant (`J294`). This table is
 * only ever written by an import whose tenant was RESOLVED from the authenticated merchant, so a row
 * with no tenant could only be a defect — and it is a merchant-facing table, where a NULL tenant
 * would mean a row shown either to nobody or to everybody.
 *
 * `external_line_ref` is `NOT NULL` because it is part of the unique key and **MySQL allows any
 * number of NULLs in a unique index**: a nullable column there would let the same line be recorded
 * again on every retry, so the merchant's list would grow by one row per attempt. A channel that
 * gives no line identifier gets the line's 0-based POSITION, written by
 * `ExternalOrderPayload::lines()`, which is stable for a payload that has not changed.
 *
 * No foreign keys, matching `sales_channels`, `channel_order_imports`, `channel_sync_states`,
 * `product_warehouse_stock` and the GATE F tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('channel_import_line_exceptions')) {
            return;
        }

        Schema::create('channel_import_line_exceptions', function (Blueprint $table) {
            $table->id();

            // NOT NULL: see the header. Only a resolved tenant ever writes here.
            $table->unsignedBigInteger('store_id');

            $table->string('channel_code', 64);

            // The CHANNEL's own identifier for the shop, as in `channel_order_imports`. A string,
            // because a provider's shop id is not necessarily a number.
            $table->string('channel_store_id', 191);
            $table->string('external_order_id', 191);

            // NOT NULL, and the line's position when the channel supplies no id. See the header:
            // a nullable column in a unique index lets the same line be recorded on every retry.
            $table->string('external_line_ref', 191);

            /*
             * WHAT THE CHANNEL CALLED IT. Both nullable, because a channel may give one, the other
             * or neither -- and "it gave us nothing to match on" is itself one of the reasons below.
             * Kept verbatim and never normalised: this is the text the merchant has to recognise.
             */
            $table->string('external_sku', 191)->nullable();
            $table->string('external_name', 191)->nullable();

            $table->unsignedInteger('quantity')->default(1);

            /*
             * `decimal(14,4)`, matching `channel_product_rules.price_override` and NOT
             * `products.price`'s float. This is the figure the shopper was charged on the channel
             * and it is kept so the merchant can see what the line was worth before they resolve it.
             */
            $table->decimal('unit_price', 14, 4)->default(0);

            // Which of `ChannelImportExceptions::REASONS` this is. A vocabulary, not free text:
            // the merchant's next action differs per reason and the screen says which.
            $table->string('reason', 40);

            // The merchant's answer. NULL while the line is unresolved, which is what the
            // merchant-facing reader selects on.
            $table->unsignedBigInteger('resolved_product_id')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();

            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            /*
             * ONE ROW PER LINE OF ONE EXTERNAL ORDER IN ONE STORE. `record()` INSERTS and reads a
             * violation as "already recorded", the insert-and-let-it-fail shape
             * `ExternalOrderImport::claim()` and `ChannelSyncLedger::record()` both use: a
             * read-then-insert passes every single-process test and races in production. Without
             * this index a retried import would add the whole order's unmatched lines again.
             */
            $table->unique(
                ['store_id', 'channel_code', 'channel_store_id', 'external_order_id', 'external_line_ref'],
                'channel_import_line_exceptions_line_unique'
            );

            // The merchant's own list: their unresolved lines on one channel.
            $table->index(
                ['store_id', 'channel_code', 'resolved_product_id'],
                'channel_import_line_exceptions_store_channel_index'
            );
        });
    }

    public function down(): void
    {
        // Created by this migration and present in no production database, so dropping it destroys
        // nothing live -- the opposite of the GATE F tables, whose down() is a documented no-op.
        Schema::dropIfExists('channel_import_line_exceptions');
    }
};
