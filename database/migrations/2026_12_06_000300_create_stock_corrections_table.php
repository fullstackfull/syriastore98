<?php

use App\Support\Database\StockCorrectionSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `INV-003` — THE ABSOLUTE-CORRECTION RECORD: WHAT A MERCHANT OR AN IMPORT *SET* THE SHELF TO.
 * =================================================================================================
 *
 * Plan text, verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md` §04-B:
 *
 *     INV-003  سجل حركات المخزون.
 *              A record of stock movements
 *
 * **PRODUCTION EXECUTION IS NOT AUTHORISED AND HAS NOT HAPPENED.** Development and test only, the
 * same sentence `stock_movements`, `product_stock_holds`, `order_shipments` and
 * `cod_collection_events` carry, and the same precedents in every structural respect. No backfill:
 * the table ships empty and every reader treats its absence as *"there is no record"* and never as
 * *"nothing happened"*.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY A SECOND TABLE RATHER THAN A `kind` COLUMN ON `stock_movements`
 * -------------------------------------------------------------------------------------------------
 *
 * The lane coordinator's instruction of 2026-12-06 is the requirement this answers:
 *
 *     "Make every path that changes sellable stock leave a readable row -- including the absolute
 *      writes, recorded AS absolute corrections and distinguishable from movements, so the event
 *      log stays honest and nothing becomes summable by accident."
 *
 * A `kind` column on `stock_movements` would have satisfied *distinguishable* and failed
 * *unsummable*, for two separate measured reasons:
 *
 *   1. **THE EXISTING READERS WOULD HAVE HAD TO LEARN TO EXCLUDE IT, AND ONE OF THEM COUNTS ROWS
 *      TO DECIDE A RESTORE.** {@see \App\Services\StockMovement::movedOutFor()}'s fallback asks
 *      whether the order was *observed at all* by looking for an `out` row, and its own docblock
 *      records the defect that question already caused once (a multi-line cancellation where one
 *      line's restore made the order look observed and the second line's stock was never given
 *      back). A correction row in that table is a row every one of those predicates would have to
 *      remember to filter. A reader that forgets is a stock defect, not a reporting one.
 *   2. **A CORRECTION HAS NO DELTA, SO IT MUST NOT HAVE A `quantity` COLUMN.** `stock_movements`
 *      is `direction` + `quantity` precisely so that nothing can `SUM()` it into a balance --
 *      D-15's prohibition, stated in that migration's own header. An absolute write says *"the
 *      shelf holds 7"*; the delta is only knowable if the prior figure is known, and it is
 *      recorded here as {@see quantity_before} / {@see quantity_after} rather than as a number
 *      somebody could add up. **The protection is structural: this table HAS NO `direction` AND NO
 *      `quantity` COLUMN AT ALL.** You cannot accidentally sum a column that does not exist, and
 *      `nothing becomes summable by accident` is a property of the schema here rather than a
 *      convention a future reader has to be told about.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IT IS NOT
 * -------------------------------------------------------------------------------------------------
 *
 * It is NOT authoritative and it is NOT a ledger. `products.product_stock` and
 * `product_variants.stock` remain the only sellable totals and `ProductStockService`'s conditional
 * `UPDATE ... WHERE product_stock >= ?` remains the only gate that decides a sale. Nothing here is
 * read by that predicate, by `InventoryQuantities`, or by any availability figure. It answers one
 * question, the one a merchant actually asks: **why is this number 7 and not 9.**
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_corrections')) {
            /*
             * ALREADY THERE: PROVE IT IS THE TABLE THIS MIGRATION CREATES INSTEAD OF ASSUMING IT.
             * `ThemeSchemaGuard`'s measured defect on MariaDB 10.11.14 is the precedent -- an
             * interrupted `migrate` commits the `CREATE TABLE`, loses the constraints, and a blind
             * early return then records the migration as Ran against a structure nobody verified.
             */
            StockCorrectionSchema::assertCompatible();

            return;
        }

        Schema::create('stock_corrections', function (Blueprint $table) {
            $table->id();

            /** THE TENANCY PREDICATE, and it is the only one there is. `Product` is in no
                `scoped_models` list, so nothing supplies one for free and every read names it. */
            $table->unsignedBigInteger('store_id');

            /** The product whose figure was set. NOT nullable: a correction that cannot name the
                row it corrected is not evidence of anything. */
            $table->unsignedBigInteger('product_id');

            /** The variant, or NULL for the product's own column. Nullable rather than `0` for the
                reason `product_stock_holds` gives: a sentinel zero in a column that otherwise holds
                a real key is a near-miss waiting to be joined. */
            $table->unsignedBigInteger('variant_id')->nullable();

            /**
             * THE FIGURE BEFORE, AND IT IS NULLABLE BECAUSE "THERE WAS NO FIGURE" IS A REAL STATE.
             *
             * A product being CREATED has no prior stock, and writing `0` there would assert that
             * the shelf was empty a moment earlier -- an invented fact, and exactly the inference
             * D-15 forbids. NULL says *"no prior figure was observed"*.
             *
             * **SIGNED, DELIBERATELY, AND THIS IS NOT THE SAME CHOICE `stock_movements` MADE.**
             * `products.product_stock` CAN BE NEGATIVE -- that is `INV-009`'s entire subject, and
             * `ProductStockService` logs `Log::critical` when an order path drives it below zero
             * rather than refusing. An unsigned column here would have silently stored a negative
             * prior figure as 0 on MySQL in a non-strict mode, which turns the one record that
             * could explain an oversold shelf into a record that hides it.
             */
            $table->integer('quantity_before')->nullable();

            /** THE FIGURE AFTER. Not nullable: this is the statement the row exists to make.
                Signed for the same reason as above. */
            $table->integer('quantity_after');

            /**
             * WHICH DOOR SET IT — the vocabulary is {@see \App\Services\StockCorrections::SOURCES}.
             *
             * `merchant_form`, `admin_api`, `shopify_import`, `woocommerce_import`. A merchant
             * reading *"why is this 7"* needs to know whether they typed it or an import overwrote
             * it, and those two have completely different remedies.
             */
            $table->string('source', 32);

            /** WHAT HAPPENED AT THAT DOOR — {@see \App\Services\StockCorrections::EVENTS}. A create
                and an update are different facts and the second one has a prior figure. */
            $table->string('event', 32);

            /**
             * WHO. `users.id`, nullable: an import can run with no panel session behind it, and a
             * NULL here says *"no actor was observed"* rather than naming the wrong one.
             *
             * The audit trail proper is `AuditLog::record()`; this column is for the merchant's own
             * reading of their own stock screen, and no permission is derived from it.
             */
            $table->unsignedBigInteger('actor_id')->nullable();

            /** Free text for the door: the external id an import copied from, the variant label a
                matrix row carried. Never parsed, only shown. */
            $table->string('note', 191)->nullable();

            $table->timestamps();

            /* THE ONE READ EVERY SURFACE MAKES: this line's corrections, newest first. */
            $table->index(['store_id', 'product_id', 'variant_id'], 'stock_corrections_line_index');

            /* The store's whole recent history, for the batched read behind a paged catalogue. */
            $table->index(['store_id', 'id'], 'stock_corrections_store_recent_index');
        });
    }

    /**
     * A DOCUMENTED NO-OP, like every GATE F `down()` and like `product_stock_holds`'.
     *
     * Dropping this table destroys the only record of who set a stock figure and to what, and two
     * GATE F drafts dropped a column *because* it existed and a rollback destroyed 45 real
     * `cost_price` values. A reversal is a human decision taken with the rows in front of you.
     */
    public function down(): void
    {
        // Deliberately empty. See the docblock above.
    }
};
