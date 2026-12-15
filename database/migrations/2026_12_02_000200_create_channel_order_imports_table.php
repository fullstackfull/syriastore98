<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `P04-CH-01` / `CHAN-001`…`CHAN-004` OBLIGATION 4 — «استيراد الطلبات الخارجية دون تكرار.»
 *
 * *Importing external orders WITHOUT DUPLICATION.* §04-G's fourth bullet, verbatim from
 * `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md` and `DECISION-ID-REGISTER.md`.
 *
 * **DEVELOPMENT AND TEST ONLY**, exactly as `sales_channels`, `product_warehouse_stock` and
 * `order_return_inspections` are, and for the reason their headers give: the restriction is on who
 * may run a migration against production, which is the owner's decision and not a property of this
 * file. `ExternalOrderImport::available()` answers false where the table is absent.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT ALREADY WORKED, MEASURED, AND WHY A TABLE IS STILL THE RIGHT ADDITION
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * This is the one §04-G obligation with real coverage, and `P04-CH-01`'s row is right about it:
 * `ZidProcessEvents::saveNewEvents()` takes only `zid_events` rows with a NULL `processed_at` and
 * stamps it after handling, so an event is acted on once; `saveOrder()` then keys on the EXTERNAL
 * id — `zid_orders.zid_order_id` — and updates when it exists rather than inserting again. The
 * `2026_11_02_001400` migration puts a **UNIQUE index** on that column, so the guarantee is at the
 * schema level and not only in the branch.
 *
 * **BUT NOTHING ASSERTED ANY OF IT** (measured: no test named `zid` outside the OAuth install and
 * the conflict detector), and the guarantee is one integration's property rather than the
 * platform's. A second channel that imports orders — Shopify and WooCommerce import catalogue
 * objects today, so the obligation does not arise for them YET — would have to reinvent it, and the
 * obvious reinvention is the broken one: read, then insert if absent, which races.
 *
 * So this table is the CLAIM POINT, and it is deliberately NOT a second duplicate-decider for Zid:
 *
 *   - **Zid's unique index still decides.** `ExternalOrderImport` records what was imported and
 *     answers "have we seen this external order before"; it does not gate `saveOrder()`.
 *     `ARCH-002` («عدم تكرار محركات ... الطلبات ...» / no duplicate order engines) and `EX-002`
 *     forbid the alternative, and two deciders that can disagree need a reconciler.
 *   - **A new importer gets the guarantee from the index here**, through an INSERT that is allowed
 *     to fail rather than a read-then-write. That is the whole reason it is a table and not an
 *     in-memory set.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE KEY, AND WHY `store_id` IS NULLABLE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The unique key is `(channel_code, channel_store_id, external_order_id)`. `channel_store_id` is
 * the CHANNEL's own identifier for the shop — Zid's `varchar` store id, not a `stores.id` — because
 * an external order id is only unique inside the channel's own namespace, and keying on
 * `(channel, external_id)` alone would make two shops' order #1 collide.
 *
 * `store_id` is the StoreSyria tenant and is **NULLABLE**, which is a recorded limitation and not
 * laziness: `zid_stores` links a Zid store to a Delivery Syria account rather than to a tenant, so
 * for the one channel that imports orders today there is no tenant to write.
 * `ChannelOrderConflicts`'s header records the same gap and the consequence —
 * **a surface over rows whose `store_id` is NULL must be operator-only**, because nothing ties them
 * to a merchant. `ExternalOrderImportTest` asserts that the service refuses to answer a
 * merchant-scoped question about such a row rather than guessing.
 *
 * `local_table`/`local_id` are nullable too: an import is claimed BEFORE the local row exists, and
 * {@see ExternalOrderImport::linkTo()} fills them afterwards. A claim with no link is an import
 * that was seen and not finished, which is a state worth being able to see.
 *
 * No foreign keys, matching `product_warehouse_stock`, `sales_channels` and the GATE F tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('channel_order_imports')) {
            return;
        }

        Schema::create('channel_order_imports', function (Blueprint $table) {
            $table->id();

            // The StoreSyria tenant, where one is known. See the header: NULL for a channel store
            // that nothing ties to a tenant, and a NULL here forbids a merchant-facing read.
            $table->unsignedBigInteger('store_id')->nullable()->index();

            $table->string('channel_code', 64);

            // The CHANNEL's own identifier for the shop. A string, because Zid's is a varchar.
            $table->string('channel_store_id', 191);

            // The channel's own order id. A string so a provider that uses a non-numeric reference
            // needs no migration -- `zid_orders.zid_order_id` is a bigint and is cast here.
            $table->string('external_order_id', 191);

            $table->string('local_table', 64)->nullable();
            $table->unsignedBigInteger('local_id')->nullable();

            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            /*
             * THE GUARANTEE ITSELF. `claim()` INSERTS and treats a violation of this index as
             * "already imported", so two concurrent importers cannot both decide an order is new.
             * A read-then-insert would pass every single-process test and race in production, which
             * is why the constraint is here rather than in PHP.
             */
            $table->unique(
                ['channel_code', 'channel_store_id', 'external_order_id'],
                'channel_order_imports_external_unique'
            );
        });
    }

    public function down(): void
    {
        // Created by this migration and present in no production database, so dropping it destroys
        // nothing live -- the opposite of the GATE F tables, whose down() is a documented no-op.
        Schema::dropIfExists('channel_order_imports');
    }
};
