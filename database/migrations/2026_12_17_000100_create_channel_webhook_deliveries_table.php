<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `GAP-925` / `CHAN-001`…`CHAN-004` — DELIVERY-LEVEL IDEMPOTENCY FOR AN INBOUND CHANNEL WEBHOOK.
 * =================================================================================================
 *
 * **DEVELOPMENT AND TEST ONLY**, exactly as `channel_order_imports`, `sales_channels` and
 * `product_warehouse_stock` are, and for the reason their headers give: the restriction is on who
 * may run a migration against production, which is the owner's decision and not a property of this
 * file. `ChannelWebhookDelivery::available()` answers false where the table is absent, and the
 * webhook then behaves exactly as it does today — see that class for why the absent case must FAIL
 * OPEN rather than refuse.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHY A NEW TABLE AND **NOT** A COLUMN ON `zid_events` — MEASURED, NOT PREFERRED
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `GAP-925`'s obvious shape is a nullable `delivery_id` on `zid_events` with a unique index over it.
 * That table is one of GATE F's fifteen: its structure is a MEASUREMENT OF PRODUCTION, held
 * verbatim in `App\Support\Database\GateFProductionSchema` from `docs/GATE-F-VERIFIED-SCHEMA.md`
 * §2, and `GateFSchemaGuard` reports an EXTRA column as an incompatibility in BOTH of its
 * comparison paths — `compareDeep()` on MySQL/MariaDB and `compareColumnNames()` on every other
 * driver.
 *
 * Measured with the guard's own parser and its own `compareDeep()`, the way
 * `tests/Support/Security/bin/verify-gate-f-migrations-on-mysql.php` check A does it, on a doctored
 * copy of the measured DDL carrying that exact column and index:
 *
 *     CONTROL (measured vs measured): 0 difference(s)
 *     WITH THE PROPOSED COLUMN:       2 difference(s)
 *       - column `delivery_id` exists on the live table but not in the measured structure of production
 *       - UNIQUE KEY `zid_events_delivery_id_unique` (delivery_id) exists on the live table but not
 *         in the measured structure of production
 *
 * So the column would redden check A — *"does a NEW environment get the schema production already
 * has?"* — and there is no legitimate way to reconcile it from this repository:
 * `GateFProductionSchema`'s own header says *"A definition that needs changing is changed in the
 * document first, measured against a restored copy"*, and incident #120 forbids bringing a restored
 * production copy here. `App\Models\AuditLog` records the identical decision being taken on the
 * identical grounds for `audit_logs` — *"so it is a GATE F decision, which is exactly what GATE F
 * exists to stop anybody taking in passing"* — and no migration in this repository alters any of the
 * fifteen.
 *
 * The SHAPE of the fix is unchanged by moving it: a nullable provider key, a unique index, and
 * `insertOrIgnore` so a redelivery is a no-op rather than an error. Only its address changes.
 * `database/migrations/2026_10_30_000100_create_order_gateway_references_table.php` makes the same
 * new-table-not-a-column argument for the same reason — *"a replayed gateway return or a
 * re-delivered webhook carrying the same reference cannot create a second row"*.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHY `delivery_key` IS NULLABLE, AND WHY THAT IS LOAD-BEARING RATHER THAN DEFENSIVE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **NO DELIVERY IDENTIFIER FROM ZID IS ESTABLISHED IN THIS REPOSITORY.** `ZidOAuthController`
 * registers the webhook with nothing but `event`, `target_url`, `original_id`, `conditions` and a
 * basic-auth pair; the handler knows exactly one Zid header, `X-Zid-Event`, which carries an event
 * TYPE and not a delivery; `ZidProcessEvents::saveNewEvents()` reads the payload ROOT and finds the
 * ORDER's `id` there, never an event id; and `docs/security/P01-SECURITY-WORK-QUEUE.md` already
 * records that *"Nothing in this repository states Zid's uninstall payload shape"*. So a delivery
 * key is present only when a caller sends one, and **every row written today carries NULL**.
 *
 * A NULL key must therefore collide with nothing — otherwise the fix would DROP real events, which
 * is strictly worse than recording a duplicate of an idempotent one. Both engines permit any number
 * of NULLs in a unique index; MySQL's half is already measured in this repository by
 * `tests/Support/Security/bin/verify-chan004-import-idempotence-on-mysql.php` §[2] (5 of 5 accepted)
 * and SQLite's by `ZidWebhookDeliveryIdempotencyTest`, which asks the ENGINE rather than reading
 * this file.
 *
 * `delivery_key_source` names WHICH header supplied the key, so a reader can tell *"no key was
 * sent"* from *"a key was sent under this name"* — the measurement that will settle the open
 * provider question from production data rather than from a guess.
 *
 * NO CONTENT HASH, DELIBERATELY. Two legitimately identical events — the same order status reported
 * twice — hash the same, and deduplicating on that discards a real provider event silently.
 * `ZidWebhookDeliveryIdempotencyTest::test_two_identical_bodies_under_different_delivery_keys_are_both_recorded`
 * is the control that fails if anybody ever keys this on the body.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('channel_webhook_deliveries')) {
            return;
        }

        Schema::create('channel_webhook_deliveries', function (Blueprint $table) {
            $table->id();

            // The channel whose webhook this was. Spelled `channel_code` to match the sibling
            // `channel_order_imports`, which answers the ORDER-identity question; this one answers
            // the DELIVERY-identity question and the two must stay distinguishable by name.
            $table->string('channel_code', 32);

            /*
             * THE PROVIDER'S OWN IDENTIFIER FOR THIS DELIVERY, verbatim, and NULL when the caller
             * sent none -- which is every delivery today. See the header for why nullable is the
             * load-bearing choice and not a hedge.
             *
             * 191 rather than 255: with utf8mb4 the unique index below spans 32*4 + 191*4 = 892
             * bytes, comfortably inside InnoDB's 3072-byte key limit, and 191 is this project's
             * established ceiling for an indexed string (`order_gateway_references.reference`).
             */
            $table->string('delivery_key', 191)->nullable();

            // WHICH header carried the key, so "none was sent" and "one was sent under this name"
            // are different facts in the table rather than the same NULL.
            $table->string('delivery_key_source', 64)->nullable();

            // The event name the handler itself resolved, so an operator reading a deduplicated
            // delivery can see what kind it was without a join that does not exist.
            $table->string('event', 191)->nullable();

            // The CHANNEL's own store identifier -- for Zid a varchar merchant id from
            // api.zid.sa, NOT a `stores.id`. `GAP-924` records that no column ties a Zid shop to a
            // StoreSyria tenant, which is why there is no `store_id` here to scope.
            $table->string('channel_store_id', 255)->nullable();

            $table->timestamp('received_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            /*
             * THE GUARANTEE ITSELF, AND IT IS THE ENGINE'S RATHER THAN A BRANCH'S. The handler
             * `insertOrIgnore`s and reads "no row written" as "this delivery has been handled".
             * A read-then-insert passes every single-process test and races in production: two
             * concurrent redeliveries both read "absent" and both proceed, which is the exact
             * failure `ExternalOrderImport`'s header calls "the obvious reinvention".
             *
             * It carries NO `store_id`, and that is the same reading `channel_order_imports` has:
             * the namespace is platform-global because a provider's delivery identifier is unique
             * in the provider's namespace, not in a tenant's.
             *
             * AND WIDENING IT WITH `channel_store_id` WAS THE OTHER CANDIDATE, WHICH IS A TRAP FOR
             * A REASON THIS REPOSITORY HAS ALREADY MEASURED. That column is NULLABLE, and both
             * engines permit any number of NULLs in a unique index -- the very property the NULL
             * key above depends on. Adding it would therefore make the duplicate check VANISH for
             * exactly the deliveries whose payload carries no store id, which is every delivery
             * whose shape nothing here establishes: a control that silently switches itself off on
             * the inputs it was built for. `ExternalOrderImport`'s header records the identical
             * trade-off resolved the identical way, for the identical reason.
             *
             * It would buy no tenant isolation either, and that is worth saying plainly because
             * the column LOOKS like a tenant discriminator: `store_id` is read from the REQUEST
             * BODY, so a caller who can reach this endpoint supplies both halves of such a key and
             * could vary one to evade the other. CLAUDE.md: a predicate built from caller-supplied
             * input is not a tenant check. Nothing in this slice compares this column to anything;
             * it is recorded for an operator to read and for no other purpose.
             */
            $table->unique(['channel_code', 'delivery_key'], 'channel_webhook_deliveries_delivery_unique');
        });
    }

    public function down(): void
    {
        // Created by this migration and present in no production database, so dropping it destroys
        // nothing live -- the opposite of the GATE F tables, whose down() is a documented no-op
        // because all fifteen exist in production WITH LIVE DATA and two early drafts destroyed 45
        // real `products.cost_price` values by dropping what they found. Verbatim the same posture
        // as `2026_12_02_000200_create_channel_order_imports_table.php`.
        //
        // WHAT A ROLLBACK COSTS, stated rather than implied: the delivery keys already recorded go
        // with the table, so a redelivery arriving after a rollback-and-re-migrate is treated as
        // new. That is the safe direction -- an event recorded twice, never one dropped -- and it
        // is why this is a drop rather than a no-op.
        Schema::dropIfExists('channel_webhook_deliveries');
    }
};
