<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `DATA-010` — «منع إعادة تنفيذ الأحداث المالية والمخزنية.»
 * *Prevent re-execution of financial and inventory events.*
 *
 * **DEVELOPMENT AND TEST ONLY**, exactly as `channel_order_imports`, `sales_channels`,
 * `product_warehouse_stock` and `order_return_inspections` are, and for the reason their headers
 * give: the restriction is on who may run a migration against production, which is the owner's
 * decision and not a property of this file. `FinancialEventClaim::available()` answers false where
 * the table is absent, so nothing breaks on a database that has not had it.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  WHAT ALREADY WORKS, MEASURED — AND THEREFORE WHAT THIS IS AND IS NOT FOR
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `DATA-010`'s instances are COVERED, one at a time, each by its own correct mechanism. Measured
 * at this commit, and none of them is touched by this table:
 *
 *   | event | how re-execution is already prevented |
 *   |---|---|
 *   | COD cash collection | `cod_collection_events` carries `unique('order_id')` — one event per order |
 *   | an external channel order | `channel_order_imports` unique `(channel_code, channel_store_id, external_order_id)`; Zid additionally keys `zid_orders.zid_order_id` unique and stamps `zid_events.processed_at` |
 *   | a plan payment completion | `module_payment_initiations`' completion claim — a conditional UPDATE carrying the old state |
 *   | an operator approval executing | `operator_action_approvals`' `pending → approved` conditional UPDATE, one row affected or nothing runs |
 *   | stock restored on a cancel | `RestoresCancelledOrderStock` consults two line markers AND every caller guards on the order's pre-write state |
 *   | a commission reversal | `OrderObserver` keys on the TRANSITION (`wasChanged`) and `reverse()` is idempotent in itself |
 *
 * So the rule is not unenforced. What is missing is a **shared primitive**, and the cost of its
 * absence is stated by `channel_order_imports`' own header: *"A second channel that imports orders
 * would have to reinvent it, and the obvious reinvention is the broken one: read, then insert if
 * absent, which races."* Six mechanisms is six chances to reinvent it wrongly, and a read-then-write
 * passes every test ever written for it because a test does not race.
 *
 * **THIS TABLE RE-DECIDES NOTHING.** `ARCH-002` («عدم تكرار محركات ... الطلبات») and `EX-002` forbid
 * a parallel engine, and two deciders that can disagree need a reconciler. Each mechanism above
 * stays the authority for its own event; this is the claim point for the NEXT one, and the first
 * caller it is built for is the historical-order import `DATA-005` approves and nothing has written
 * yet — which is also why no existing call site changes in the commit that adds it.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  THE KEY
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * UNIQUE `(event_type, event_key)`. Two columns rather than one concatenated string, because a
 * single column would make `cod.collection|17` and `cod|collection.17` the same claim for any
 * separator somebody chose, and because the type is what a human reads when auditing the ledger.
 *
 * `store_id` IS NULLABLE AND IS **NOT** PART OF THE KEY, and that is deliberate rather than an
 * oversight. An event key must already be unique inside its own type — `order:1839` names one
 * order, and `orders.id` is global — so adding the tenant would let the SAME event be claimed once
 * per store, which is precisely the re-execution this table exists to refuse. It is recorded for
 * attribution and for the operator-facing read, and it is nullable because
 * `channel_order_imports`' header records a real case with no tenant to write (`zid_stores` links a
 * Zid store to a Delivery Syria account rather than to a StoreSyria tenant).
 *
 * **A CALLER MUST THEREFORE NAMESPACE ITS KEY AND MUST NOT USE A PER-TENANT COUNTER.** A key built
 * from a sequence that restarts per store (an invoice number, a per-store import row number) would
 * collide across tenants and silently refuse a second merchant's real event as a duplicate. That is
 * the one way to use this table wrongly, so it is stated here and `FinancialEventClaim`'s docblock
 * states it again at the method a caller actually reads.
 *
 * `varchar(190)` on `event_key`, matching `channel_order_imports`' `varchar(191)` idiom and leaving
 * the composite key comfortably inside InnoDB's 3072-byte index limit under `utf8mb4`.
 *
 * No foreign keys, matching `channel_order_imports`, `product_warehouse_stock`, `sales_channels`
 * and the GATE F tables. A claim must OUTLIVE the row it refers to: a cascade would delete the
 * evidence that an event already ran, which would re-arm the very re-execution this prevents.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('financial_event_claims')) {
            return;
        }

        Schema::create('financial_event_claims', function (Blueprint $table) {
            $table->id();

            $table->string('event_type', 50);
            $table->string('event_key', 190);

            $table->unsignedBigInteger('store_id')->nullable();

            /*
             * `claimed_at` is when the right to run was taken; `completed_at` when the effect was
             * reported finished. A claim with no completion is an event that was STARTED and never
             * reported — which `TwoPersonApproval`'s own history says is the state worth being able
             * to see: an executor that threw used to leave a row that could be neither retried nor
             * rejected, and it was invisible because nothing distinguished it from a decided one.
             */
            $table->dateTime('claimed_at');
            $table->dateTime('completed_at')->nullable();

            /* What the effect reported. Nullable because a claim is written BEFORE the effect. */
            $table->string('outcome', 50)->nullable();

            /* Who claimed it and anything the caller wants a human to see while auditing. Never
               money: the amount lives on the ledger the event writes, and a second copy here would
               be a second figure nothing reconciles. */
            $table->text('context')->nullable();

            $table->timestamps();

            /* THE GUARANTEE. Not an application check: the engine refuses the second INSERT, so two
               concurrent claimants produce one winner without either of them reading first. */
            $table->unique(['event_type', 'event_key'], 'uniq_financial_event_claim');

            /* The operator-facing read: what has this store claimed, most recent first. */
            $table->index(['store_id', 'event_type'], 'idx_financial_event_claim_store');
        });
    }

    /**
     * A NO-OP, DELIBERATELY, AND THE PRECEDENT IS NOT STYLISTIC.
     *
     * CLAUDE.md records that two GATE F drafts dropped a column BECAUSE it existed and a rollback
     * destroyed 45 `cost_price` values. Dropping this table would delete the record of which
     * financial and inventory events have already run — so a rollback followed by a replay would
     * execute every one of them a second time, which is the exact harm `DATA-010` names. Removing
     * it is a decision for whoever is authorised to run migrations, taken knowingly, not something
     * a `migrate:rollback` should do on the way past.
     */
    public function down(): void
    {
        // Intentionally empty. See the docblock above.
    }
};
