<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `J332` — THE FOUR COMPONENTS OF AN EXCHANGE, KEPT SEPARATE IN THE RECORD.
 *
 * The owner's `J332` of 2026-12-03, **option B approved**, verbatim on this point:
 *
 *   *"Keep these components separate: Original merchandise credit. Original shipping refund
 *   entitlement. Replacement merchandise price. Replacement shipping charge. ... Do not count the
 *   original delivery charge twice. ... No retrospective financial adjustments."*
 *
 * `order_exchanges` already carried two of the four — `original_refundable` and
 * `replacement_price`. This migration adds the other two, plus the provenance of the shipping
 * component and the `J371` confirmation state it rests on.
 *
 * **DEVELOPMENT AND TEST ONLY**, exactly as `2026_12_02_000100_create_order_exchanges_table` is,
 * and for the reason that file's header gives: the restriction is on who may run a migration
 * against production, which is the owner's, and it is not a property of this file. Nothing here has
 * been run against production and nothing may be without that decision. The table it extends was
 * created three days before this one and exists nowhere but development and test.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY FOUR COLUMNS AND NOT ONE WIDER FIGURE
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   `original_shipping_refundable`  the ORIGINAL order's shipping refund entitlement, as
 *                                   `RefundIntegrityService::refundEntitlementLimit()` computes it
 *                                   for the WHOLE order — the merchant's disclosed policy, the
 *                                   whole-order-return predicate and the paid bound all applied by
 *                                   that one method. **At most one exchange on an order may carry
 *                                   it**, which is the ruling's *"do not count the original
 *                                   delivery charge twice"*: the column is the record that says
 *                                   which one did.
 *   `original_shipping_source`      WHY this row carries the figure it does — one of the engine's
 *                                   own `SHIPPING_*` reasons, or `OrderExchange`'s
 *                                   `SHIPPING_ALREADY_GRANTED` / `SHIPPING_NO_HEADROOM`. Without
 *                                   it a 0.00 cannot be told from *"another exchange took it"*, and
 *                                   `J41`'s first clause is *"auditable"*.
 *   `replacement_shipping_charge`   the EXPLICITLY QUOTED carriage charge for sending the
 *                                   replacement. Never inferred from a shipping table or a zone:
 *                                   the same posture `replacement_price` has, for the same reason —
 *                                   `J41` reserved *"which price an exchange carries"* to the owner
 *                                   and a carriage charge is the same kind of value.
 *   `shipping_policy_confirmed`     whether the store's shipping-refund preference had been
 *                                   CONFIRMED when this row was written (`J371`). A money figure
 *                                   that rests on an unconfirmed preference is a different fact
 *                                   from one that rests on a confirmed one, and the ruling asks for
 *                                   the confirmation rather than for a guess.
 *
 * `decimal(15, 2)` for both money columns, matching `original_refundable`, `replacement_price` and
 * `difference` beside them. CLAUDE.md records that `$table->float()` emits a MySQL `double` and
 * round-trips money exactly on MariaDB 10.11 — so `float` is not the precision hazard it is often
 * assumed to be — but a money column that disagrees with its four neighbours about its own type is
 * a column somebody will compare across and be surprised by.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * ADDITIVE, AND **NO ROW IS REWRITTEN** — WHICH IS THE RULING'S OWN LAST CONSTRAINT
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * No existing column is altered and no stored figure is recomputed. A row written before this
 * change keeps its `original_refundable` and its `difference` exactly as they were and reads 0.00
 * for the two new money columns — which is the honest answer for it: whatever it credited, it
 * credited in one figure, and `OrderExchange` counts that figure against the order's own
 * entitlement rather than re-deriving it. `J332ExchangeEntitlementConsistencyTest::
 * test_a_legacy_row_is_honoured_rather_than_recomputed` drives exactly that.
 *
 * `Schema::hasColumn()` GUARDS EACH ADD, because CLAUDE.md's standing rule is that the migrations
 * are not the schema: a column may already be present in an environment this file has never run
 * in, and an unguarded `ALTER` would fail the whole migration run rather than reconcile.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('order_exchanges')) {
            /*
             * The create migration is guarded the same way and runs first by filename order. If the
             * table is absent, this environment has not installed exchanges at all and there is
             * nothing here to extend — reporting that by doing nothing is better than throwing,
             * because this migration is additive and an absent table is not a disagreement.
             */
            return;
        }

        Schema::table('order_exchanges', function (Blueprint $table) {
            if (! Schema::hasColumn('order_exchanges', 'original_shipping_refundable')) {
                $table->decimal('original_shipping_refundable', 15, 2)->default(0);
            }

            if (! Schema::hasColumn('order_exchanges', 'original_shipping_source')) {
                $table->string('original_shipping_source', 64)->nullable();
            }

            if (! Schema::hasColumn('order_exchanges', 'replacement_shipping_charge')) {
                $table->decimal('replacement_shipping_charge', 15, 2)->default(0);
            }

            if (! Schema::hasColumn('order_exchanges', 'shipping_policy_confirmed')) {
                $table->boolean('shipping_policy_confirmed')->default(false);
            }
        });
    }

    /**
     * A DOCUMENTED NO-OP, and the reason is this repository's most expensive rollback.
     *
     * Two GATE F drafts dropped a column *because* it existed, and one rollback destroyed 45
     * `cost_price` values. These four columns hold money and the provenance of money: an exchange
     * that recorded a 20.00 original shipping entitlement and a 15.00 replacement carriage charge
     * cannot be reconstructed from `difference` alone once they are gone, because `difference` is
     * their netting. So a rollback preserves the evidence and leaves the columns in place.
     *
     * UNLIKE the create migration beside it, whose `down()` IS a real drop: dropping a table that
     * exists nowhere but development returns the schema to exactly the state before `up()`. These
     * columns can live on rows that already carry figures, which is a different question.
     */
    public function down(): void
    {
        // Deliberately empty. See the note above.
    }
};
