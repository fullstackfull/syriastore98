<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `P04-CH-01` / `CHAN-001`…`CHAN-004` OBLIGATION 2 — «مزامنة ثنائية محكومة», THE OUTBOUND LEDGER.
 *
 * *Governed two-way sync.* §04-G's second bullet. `ChannelOutboundSync` decides and sends; this
 * table is **what synced, when, what failed and why** — the half the obligation names and the
 * engine did not have.
 *
 * **DEVELOPMENT AND TEST ONLY**, exactly as `sales_channels`, `channel_order_imports`,
 * `product_warehouse_stock` and `order_return_inspections` are, and for the reason their headers
 * give: the restriction is on who may run a migration against production, which is the owner's
 * decision and not a property of this file. `ChannelSyncLedger::available()` answers false where
 * the table is absent and every reader degrades to "nothing recorded" rather than throwing.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHY A TABLE AND NOT A LOG LINE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `ChannelOutboundSync::push()` already writes two `Log::warning` lines, and that is the right
 * place for an operator to read a failure. It is the wrong place for a MERCHANT: a log is not
 * tenant-scoped, not readable from a screen, not in Arabic, and holds no state — so "this product
 * has never reached this channel" and "it reached it an hour ago" are indistinguishable. §04-G asks
 * for sync to be **governed**, and a governed process whose outcome nobody can read is the silent
 * failure the obligation exists to forbid.
 *
 * ONE ROW PER (store, channel, product) AND NOT AN APPEND-ONLY JOURNAL. The question a merchant
 * asks is *"is this product in step with that channel right now, and if not, why"* — which is a
 * CURRENT state, and a journal answers it only by sorting. `attempts` and `last_success_at` keep
 * the history that matters (a channel failing repeatedly is visible; a product that synced once and
 * then started failing still shows when it last succeeded), and a full journal is a reporting
 * feature nobody has asked for. Recorded so the next reader knows it was a choice.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE TENANT IS NOT NULLABLE HERE, UNLIKE `channel_order_imports`
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * That table's `store_id` is nullable because an INBOUND external order arrives from a channel
 * store that nothing ties to a tenant (`ChannelOrderConflicts`'s header; `J294`). An OUTBOUND push
 * is the opposite direction: it starts from a merchant pressing a button on their own screen, so
 * the tenant is known before anything is sent and a row with no tenant could only be a defect.
 * `store_id` is therefore `NOT NULL` and every read in `ChannelSyncLedger` names it — which is what
 * makes this one of the few channel surfaces a merchant may safely be shown.
 *
 * `channel_code` is recorded ALONGSIDE `channel_id` and is not redundant: `ChannelOutboundSync`
 * keys its provider capability on the code, the code is what the merchant sees in a refusal, and a
 * channel renamed in the registry (`setChannelState()` refuses a `code` edit, so this cannot drift)
 * leaves its history readable without a join.
 *
 * No foreign keys, matching `sales_channels`, `channel_order_imports`, `product_warehouse_stock`
 * and the GATE F tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('channel_sync_states')) {
            return;
        }

        Schema::create('channel_sync_states', function (Blueprint $table) {
            $table->id();

            // NOT NULL: see the header. An outbound push always knows its tenant.
            $table->unsignedBigInteger('store_id');

            $table->unsignedBigInteger('channel_id');
            $table->string('channel_code', 64);
            $table->unsignedBigInteger('product_id');

            /*
             * THE STATE MACHINE'S CURRENT STATE, as `ChannelSyncLedger::STATES` spells it:
             * `synced`, `failed` or `refused`. There is deliberately NO stored value for "never
             * attempted" -- the ABSENCE of a row is that state, for the same reason
             * `Order::SOURCES` gives for NULL: *"giving that absence a name would let it be
             * stored, compared and filtered as though somebody had established it"*.
             */
            $table->string('state', 20);

            /*
             * The engine's own outcome constant, stored verbatim -- `pushed`,
             * `refused_no_verified_credential`, `refused_channel_not_ready`, and the rest. The
             * merchant's SENTENCE is derived from it at render time by `ChannelSyncReason`, never
             * stored: a stored sentence is a sentence in one language, and this product ships in
             * two.
             */
            $table->string('outcome', 64);

            /*
             * The engine's `missing` field: WHAT is absent, in the engine's own English, for an
             * operator reading the row. The merchant reads the translated sentence instead. Never a
             * credential value -- `ChannelOutboundSync`'s header states that the token is handed to
             * the transport and never logged, and the same rule holds here.
             */
            $table->string('detail', 500)->nullable();

            // How many times this product has been pushed at this channel. A channel that fails
            // every time is visible as a figure rather than as a feeling.
            $table->unsignedInteger('attempts')->default(0);

            $table->timestamp('last_attempt_at')->nullable();

            // Kept across a later failure ON PURPOSE: "it last reached the channel on Tuesday and
            // has failed since" is the sentence a merchant needs, and a column that reset would
            // destroy it.
            $table->timestamp('last_success_at')->nullable();

            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            /*
             * ONE ROW PER PRODUCT PER CHANNEL PER STORE. `ChannelSyncLedger::record()` INSERTS and
             * reads a violation of this index as "update the existing row", the same
             * insert-and-let-it-fail shape `ExternalOrderImport::claim()` uses and for the same
             * reason: a read-then-insert passes every single-process test and races in production.
             * `store_id` leads the key so the index also serves the merchant's own read.
             */
            $table->unique(
                ['store_id', 'channel_id', 'product_id'],
                'channel_sync_states_store_channel_product_unique'
            );
        });
    }

    public function down(): void
    {
        // Created by this migration and present in no production database, so dropping it destroys
        // nothing live -- the opposite of the GATE F tables, whose down() is a documented no-op.
        Schema::dropIfExists('channel_sync_states');
    }
};
