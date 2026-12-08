<?php

use App\Support\Database\ProductStockHoldSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `INV-002` — THE RESERVATION LEDGER: UNITS COMMITTED TO SOMETHING THAT HAS NOT YET TAKEN THEM.
 * =================================================================================================
 *
 * Plan text, verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md` §04-B:
 *
 *     INV-002  مصدر موحد للكميات الفعلية والمحجوزة والمتاحة.
 *              A single source for actual, reserved and available quantities
 *
 * **PRODUCTION EXECUTION IS NOT AUTHORISED AND HAS NOT HAPPENED.** The coordinator's instruction of
 * 2026-12-06 authorises a development-and-test migration in those words and forbids a backfill:
 * *"no backfill and no migration against live data"*. Nothing in this repository runs a migration
 * against production, and this table exists in no production database. `order_shipments`,
 * `cod_collection_events` and `order_fulfilment_stages` carry the same sentence and are the
 * precedents this migration follows in every structural respect.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT WAS ALREADY BUILT, AND WHY THIS IS NOT A SECOND SOURCE
 * -------------------------------------------------------------------------------------------------
 *
 * {@see \App\Support\Commerce\InventoryQuantities} already answers all four of `INV-002`'s figures
 * from `products.product_stock` with **nothing stored** — because stock here is decremented at ORDER
 * CONFIRMATION (`INV-005`), so committed units are already out of the column. What it could not
 * answer is the question a ledger is for: **units promised to something that has not taken them
 * yet.** That is what this table holds, and it is the one piece of `INV-002` the traceability row
 * reserved, with an exact reason — *"a reservation changes **when** stock becomes unbuyable, i.e.
 * oversell behaviour"*.
 *
 * SO THE COMPOSITION IS DESIGNED AROUND THAT SENTENCE, AND IT IS THE WHOLE SAFETY ARGUMENT:
 *
 *   * `products.product_stock` REMAINS the single authoritative sellable total, and
 *     `ProductStockService`'s conditional `UPDATE ... WHERE product_stock >= ?` remains the only
 *     gate that decides whether a sale proceeds. **This table is not in that predicate.** A hold
 *     cannot fail a checkout that is already under way, and nothing here can disagree with the
 *     column, because no figure here is a stock total.
 *   * `available` becomes `max(0, recorded − held)` in ONE method
 *     ({@see \App\Support\Commerce\InventoryQuantities::availableUnits()}), which every reader
 *     calls. **With no holds that is `max(0, recorded)` — byte-identical to the behaviour before
 *     this table existed**, which is the requirement the instruction states: the absence of holds
 *     must mean available equals actual.
 *   * The four mutation methods of `ProductStockService` stay the only writers of the actual
 *     figure. This table is written only by {@see \App\Services\StockHolds}.
 *
 * -------------------------------------------------------------------------------------------------
 *  NO ELOQUENT MODEL, AND THE REASONS ARE MEASURED ONES
 * -------------------------------------------------------------------------------------------------
 *
 * `StockMovement` and `OrderShipments` give the three and all three apply: most of `app/Models/` is
 * `Cachable`, and a hold written and read back inside one request would be served pre-write — which
 * for a ledger whose whole purpose is "how much is already promised" is the difference between
 * refusing a second hold and granting it twice; `BelongsToStore` would register a `StoreScope` that
 * adds NO predicate while `getGlobalScopes()` reported one, because `StoreScope::isActiveFor()`
 * short-circuits for a model absent from `config/tenancy.php`'s `scoped_models` (the
 * `Product`/`Category` trap verbatim); and `ClaudeMdCachableModelClaimTest` asserts CLAUDE.md's
 * figures against `glob('app/Models/*.php')`, so a new file there reddens a required CI test.
 *
 * So `StockHolds` writes `where('store_id', …)` at **every** statement, and every store id arrives
 * from the authenticated principal or from the product row — never from request input, which
 * CLAUDE.md records as having produced four separate defects.
 *
 * -------------------------------------------------------------------------------------------------
 *  NO FOREIGN KEYS
 * -------------------------------------------------------------------------------------------------
 *
 * The argument `cod_collection_events` sets out: this table is created by this repository and exists
 * in no production database, so the authority is this migration rather than a measurement of
 * production. `product_id` and `variant_id` point at rows merchants delete, and a `cascadeOnDelete`
 * would be harmless there but `RESTRICT` would make a product deletion fail in a way no door
 * handles. An orphaned hold is unreachable by every reader here — each keys on `store_id` AND the
 * line — and {@see \App\Services\StockHolds::activeFor()} joins nothing, so a hold whose product is
 * gone counts against nothing and is collected on read like any other dead hold.
 *
 * @see \App\Services\StockHolds                     the only writer and the only reader
 * @see \App\Support\Database\ProductStockHoldSchema  the measured structure and the guard
 * @see \Tests\Unit\Commerce\StockHoldLedgerTest
 * @see \Tests\Feature\Commerce\StockHoldScreenTest
 * @see tests/Support/Security/bin/verify-inv002-stock-holds-on-mysql.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_stock_holds')) {
            /*
             * ALREADY THERE: PROVE IT IS THE TABLE THIS MIGRATION CREATES INSTEAD OF ASSUMING IT.
             *
             * A bare `if (Schema::hasTable(...)) return;` answers "is there something by this name"
             * when a migration needs "is it the table I would have created", so it records the
             * migration as Ran against a structure nobody verified. That is `ThemeSchemaGuard`'s
             * measured defect on MariaDB 10.11.14, where an interrupted `migrate` commits the
             * `CREATE TABLE`, loses the constraints, and a blind early return then reports DONE.
             */
            ProductStockHoldSchema::assertCompatible();

            return;
        }

        Schema::create('product_stock_holds', function (Blueprint $table) {
            $table->id();

            /** THE TENANCY PREDICATE, and it is the only one there is. See the header. */
            $table->unsignedBigInteger('store_id');

            /** The product whose units are held. */
            $table->unsignedBigInteger('product_id');

            /**
             * The variant, or NULL for a simple product's own stock column.
             *
             * Nullable rather than `0`, because `product_variants.id` is a real key and a sentinel
             * zero in a column that otherwise holds one would be a near-miss waiting to be joined.
             * The UNIQUE key below therefore keys on {@see line_key} and not on this column: in
             * MySQL two NULLs do not collide, so a unique over a nullable column would let a simple
             * product take the same hold twice.
             */
            $table->unsignedBigInteger('variant_id')->nullable();

            /**
             * `productId:variantId`, with `0` for no variant — {@see \App\Services\StockHolds::lineKey()}.
             *
             * It exists for the UNIQUE key above and for the one read every surface makes: *how many
             * units of this line are held in this store*. Denormalised on purpose and written by one
             * method, so the two columns and this string cannot disagree about which line a hold is
             * for.
             */
            $table->string('line_key', 64);

            /** How many units. Unsigned: a negative hold would mint availability. */
            $table->unsignedInteger('quantity');

            /**
             * WHAT JUSTIFIES THE HOLD — the vocabulary is
             * {@see \App\Services\StockHolds::HOLDER_TYPES}.
             *
             * A hold with no justification is the thing that rots a ledger: nobody can tell whether
             * it is still owed, so nobody dares release it and the shop slowly runs out of available
             * stock it physically has. So every row names the thing it is for, and
             * {@see \App\Services\StockHolds::release()} is keyed on that same pair.
             */
            $table->string('holder_type', 32);

            /** The id of that thing — an order id, a cart id, or the merchant's own reference. */
            $table->string('holder_id', 64);

            /**
             * WHO OWNS THE HOLD. `users.id` for a merchant-placed one, null for a hold placed by a
             * shopper-side door on behalf of a cart.
             *
             * Nullable and gated on by nothing: the audit trail proper is `AuditLog::record()`, and
             * a permission is checked at the door rather than re-derived from this column.
             */
            $table->unsignedBigInteger('held_by')->nullable();

            /** Free text the merchant sees on the screen. Never read by any decision. */
            $table->string('note', 191)->nullable();

            /**
             * WHEN THE HOLD STOPS COUNTING, AND THE INVERSION HERE IS DELIBERATE.
             *
             * Nullable in the SCHEMA, never null in practice — {@see \App\Services\StockHolds::place()}
             * refuses a hold with no expiry. Nullable because a `timestamp NOT NULL` with no default
             * is promoted to `ON UPDATE CURRENT_TIMESTAMP` on a server with
             * `explicit_defaults_for_timestamp` off, which `cod_collection_events`' header measures:
             * an unrelated UPDATE would then silently extend every hold it touched.
             *
             * **AND THE READ TREATS NULL AS EXPIRED, NOT AS FOREVER.** A row this code cannot create
             * therefore counts against nothing, so the schema's tolerance fails safe in the
             * direction that releases stock rather than the one that withholds it.
             */
            $table->timestamp('expires_at')->nullable();

            /**
             * WHEN THE EVENT THAT ENDED IT HAPPENED — a sale, a cancellation, a merchant releasing
             * it by hand.
             *
             * The row is kept and stamped rather than deleted, because *"the hold was released when
             * the order was paid"* and *"there was never a hold"* are different facts and a merchant
             * asking where their stock went needs the first. Every active-hold read filters on this
             * being null.
             */
            $table->timestamp('released_at')->nullable();

            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            /*
             * ONE HOLD PER JUSTIFICATION PER LINE, PER STORE — which is what makes placing a hold
             * IDEMPOTENT. A retried checkout, a double-submitted form or a webhook delivered twice
             * must not hold the same units twice; `place()` updates the existing row instead, and
             * this key is what guarantees it even if two requests race, because the second INSERT
             * fails rather than succeeding.
             *
             * `store_id` LEADS, which is a tenancy decision and not a style one: a key without it
             * would let one merchant's reference refuse another merchant's — a cross-tenant denial
             * of service out of a column neither of them can see. `order_shipments` records the same
             * reasoning for `(store_id, reference)`.
             */
            $table->unique(
                ['store_id', 'holder_type', 'holder_id', 'line_key'],
                'product_stock_holds_holder_line_unique'
            );

            /*
             * THE READ EVERY SURFACE MAKES: the active holds on this line in this store.
             * `store_id` leads, so no separate index on it is needed and declaring one would be
             * write cost for nothing.
             */
            $table->index(['store_id', 'line_key'], 'product_stock_holds_store_line_index');

            /* The merchant's list screen: every live hold in the store, soonest to expire first. */
            $table->index(['store_id', 'released_at', 'expires_at'], 'product_stock_holds_store_live_index');
        });

        /*
         * AND THE RESULT IS VERIFIED, NOT ASSUMED. On a driver the guard cannot read deeply
         * (SQLite) it compares names, nullability and every key, which is all that driver can
         * honestly answer.
         */
        ProductStockHoldSchema::assertCompatible();
    }

    public function down(): void
    {
        // A DOCUMENTED NO-OP, this repository's convention for a migration whose table holds a
        // record nothing else reconstructs.
        //
        // Two of the original GATE F drafts had a `down()` that dropped a column BECAUSE it existed,
        // and a rollback against a copy of production destroyed all 45 `products.cost_price` values
        // and both `delivery_boys` commission columns with their data -- measured, not reasoned.
        //
        // THIS TABLE'S OWN ARGUMENT POINTS THE SAME WAY, AND IT IS A MONEY ONE. Dropping it makes
        // every held unit available for sale at the same instant, with no record anywhere that it
        // was ever promised to anybody -- so the shop sells goods it has already committed and the
        // merchant cannot find out which. `StockHolds::available()` would answer false again and
        // every surface would correctly say holds are not available on this installation, which is
        // the safe state to RETURN to only if no hold was ever placed.
        //
        // A `count() === 0` guard is better than an unconditional drop and still wrong in the
        // direction that matters: it makes the same command a no-op on one install and a data loss
        // on the next. Drop this table by hand, on purpose, with a backup, or not at all.
    }
};
