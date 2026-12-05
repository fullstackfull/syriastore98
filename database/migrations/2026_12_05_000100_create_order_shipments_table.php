<?php

use App\Support\Database\OrderShipmentSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `INV-008` — THE RECORDED SHIPMENT. AN INDEPENDENT DATA MODEL, NOT A DERIVED ORDER-STATUS LABEL.
 * =================================================================================================
 *
 * THE OWNER'S RULING OF 2026-12-05, verbatim and with its own limit:
 *
 *     "Approve implementing proper recorded shipments with an independent shipment data model. Do
 *      not substitute derived order-status labels for actual partial-shipment functionality.
 *      Authorize the necessary development/test migrations. Support shipment records linked to
 *      their order and tenant. Support order-line quantities and partial fulfilment. Prevent
 *      shipment quantities exceeding legitimate remaining quantities. Preserve inventory
 *      integrity, cancellation, return and exchange consistency. Derive or reconcile order-level
 *      fulfilment status from authoritative shipment transitions so the two cannot silently
 *      disagree. Complete the intended merchant-facing workflow and Flutter parity where required
 *      by the original plan. Preserve existing ORD-008 functionality. Use the existing fulfilment
 *      architecture. Do not create a parallel order engine. **No production migration authorized.**"
 *
 * The plan clause is `MASTER-PRODUCT-PLAN-v1.0-BASE.md` §04-B's «توزيع التنفيذ على عدة مستودعات
 * وشحنات جزئية», repeated in §04-D as «شحنات جزئية ومستودعات متعددة».
 *
 * **PRODUCTION EXECUTION IS NOT AUTHORISED AND HAS NOT HAPPENED.** What the ruling authorises is
 * this migration's standing in the DEVELOPMENT AND TEST sequence, in the words it uses. Nothing in
 * this repository runs a migration against production. `ORD-008`'s and `P04-COD-01`'s migrations
 * carry the same sentence for the same reason and are the precedents this one follows in every
 * structural respect.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS CLOSES, AND WHY IT COULD NOT BE DERIVED
 * -------------------------------------------------------------------------------------------------
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `P04-P4-02` row recorded `INV-008` as *"needs a
 * `shipments` entity, absent under every spelling"* and the owner's decision package put the two
 * readings side by side: derive shipments from `orders.delivered_status` — which *"cannot express a
 * partial shipment, which is what the requirement is about"* — or record them beside it. The ruling
 * takes the second and this is that record.
 *
 * It CANNOT be derived, and the measurement is the column's own vocabulary: `delivered_status` holds
 * nine values, of which `5 picked_up` and `6 shipped` are the whole of its shipping dimension
 * (`OrderStateDimensions`, `ORD-003`). One integer per ORDER cannot say *which two of five units
 * went out on Tuesday*, so any derivation is a label and not the functionality — which is the
 * substitution the ruling forbids by name.
 *
 * -------------------------------------------------------------------------------------------------
 *  NO FOREIGN KEYS, AND THE REASON IS THIS TABLE'S AND NOT A HOUSE STYLE
 * -------------------------------------------------------------------------------------------------
 *
 * `order_fulfilment_stages` and `cod_collection_events` carry `store_id` and `order_id` with no
 * foreign key either, and the argument is the one `cod_collection_events`' header sets out: this
 * table is created by this repository and exists in no production database, so the authority is
 * this migration rather than a measurement of production (the GATE F case). A `cascadeOnDelete`
 * would **delete the dispatch record when an order is deleted** — the record of a parcel that
 * physically left the premises, which nothing else in the schema reconstructs — and `RESTRICT`
 * would make order deletion fail in a way no door handles. An orphaned shipment is unreachable by
 * every reader here (each keys on `store_id` AND `order_id`, or on `store_id` and the shipment's own
 * id) and is preserved on purpose: evidence outlives the order it is about.
 *
 * `warehouse_id` could not have one in any case while `warehouses` is itself a development-and-test
 * table, and `recorded_by` points at `users`, whose rows merchants delete (`P0-USER-DELETION-CASCADE`).
 *
 * -------------------------------------------------------------------------------------------------
 *  THE EARLY RETURN IS NOT BLIND
 * -------------------------------------------------------------------------------------------------
 *
 * A bare `if (Schema::hasTable(...)) return;` answers *"is there something by this name"* when a
 * migration needs *"is it the table I would have created"* — so it records the migration as **Ran**
 * against a structure nobody verified, and the wrong schema becomes permanent AND invisible. That is
 * `GateFSchemaGuard`'s opening paragraph and `ThemeSchemaGuard`'s measured defect on MariaDB
 * 10.11.14, where an interrupted `migrate` commits the `CREATE TABLE`, loses the constraints, and a
 * blind early return then reports `DONE` in 0.54ms.
 * {@see OrderShipmentSchema::assertCompatible()} compares the live structure against a MEASURED
 * `SHOW CREATE TABLE` and throws naming every disagreement, changing nothing.
 *
 * @see \App\Support\Database\OrderShipmentSchema  the measured structure and the guard
 * @see \App\Services\OrderShipments               the only writer and the only reader a caller needs
 * @see \App\Support\Orders\ShipmentState           the state machine and the two derived answers
 * @see \Tests\Unit\Database\OrderShipmentTablesPromotedTest
 * @see tests/Support/Security/bin/verify-inv008-shipment-migrations-on-mysql.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('order_shipments')) {
            // Already there: prove it is the table this migration creates instead of assuming it.
            OrderShipmentSchema::assertShipmentsCompatible();

            return;
        }

        Schema::create('order_shipments', function (Blueprint $table) {
            $table->id();

            /*
             * THE TENANCY PREDICATE, and it is the only one there is. This table has **no Eloquent
             * model** — `OrderExchange`'s "NO ELOQUENT MODEL" section gives the three reasons and
             * all three apply here: most of `app/Models/` is `Cachable` and a row written and read
             * back in the same request can be served pre-write; `BelongsToStore` would register a
             * `StoreScope` that adds NO predicate while `getGlobalScopes()` reported one, because
             * `StoreScope::isActiveFor()` short-circuits for a model absent from
             * `config/tenancy.php`'s `scoped_models` (the `Product`/`Category` trap verbatim); and
             * joining `scoped_models` is a config decision outside this slice. A fourth, measured:
             * `ClaudeMdCachableModelClaimTest` asserts CLAUDE.md's figures against
             * `glob('app/Models/*.php')`, so a new file there reddens a required CI test.
             *
             * So `OrderShipments` writes `where('store_id', ...)` itself at **every** statement, and
             * every store id arrives from the ORDER row or from an authenticated principal — never
             * from request input, which CLAUDE.md records as having produced four separate defects.
             */
            $table->unsignedBigInteger('store_id');

            /** The order this parcel is part of. Never modified by the shipment. */
            $table->unsignedBigInteger('order_id');

            /*
             * THE MERCHANT'S OWN HANDLE FOR THE PARCEL, unique within the store. A waybill number,
             * a courier's consignment id, or whatever the store writes on the box. **Unique rather
             * than free text** because a merchant who records the same reference twice has either
             * made a mistake or created the ambiguity that makes a dispatch record unusable — and
             * the service catches the resulting write failure and says so rather than raising a 500,
             * because entering it twice is an ordinary thing to do.
             *
             * NOT NULL and no default: `OrderShipments::record()` generates one from the order when
             * the merchant gives none, so there is no such thing as a shipment nobody can name.
             */
            $table->string('reference', 64);

            /*
             * WHO IS CARRYING IT. Free text and nullable: `shipping_methods` is a per-store table
             * and a merchant may hand a parcel to a driver who is in no table at all. A foreign key
             * to a configuration row would make the dispatch record depend on that row still
             * existing, which is the cascade hazard this header already refuses.
             */
            $table->string('carrier', 191)->nullable();
            $table->string('tracking_number', 191)->nullable();

            /*
             * `draft` | `dispatched` | `delivered` | `cancelled` — `ShipmentState::RECORDED`, which
             * `ShipmentState::refusalFor()` enforces. **Not an enum**: the vocabulary lives with the
             * rules that read it, and `cancelled` is also the key the over-ship bound branches on
             * (`ShipmentState::commitsUnits()`), so widening the column would be widening the
             * arithmetic and must be one change in one place.
             */
            $table->string('state', 32);

            /*
             * THE MULTI-WAREHOUSE COORDINATION POINT, which is `INV-008`'s other half: §04-B's
             * clause is *split fulfilment ACROSS WAREHOUSES and partial shipments*, so a parcel may
             * name the depot it left. Checked against the ORDER's store through
             * `WarehouseInventory::ownsWarehouse()` — that workstream's own rule rather than a
             * second copy of it — and a foreign or unknown id is dropped rather than stored, the
             * direction `OrderFulfilment::warehouseOfThisStore()` takes.
             *
             * **IT MOVES NO STOCK.** The units left the shelf when the sale was committed, and
             * `WarehouseSelector::planFor()` had already chosen the depots `sourceFrom()` debited.
             * This column records WHERE THE PARCEL WENT OUT FROM and nothing reads it as an
             * allocation; `J170` is the owner question about re-attributing already-debited units
             * and this slice does not answer it.
             */
            $table->unsignedBigInteger('warehouse_id')->nullable();

            /*
             * THE THREE TRANSITION STAMPS. Derived from the state by `OrderShipments::transition()`
             * and never taken from the caller, so they cannot disagree with it — the rule
             * `OrderFulfilment::record()` applies to `picked_at`/`packed_at`, and for the same
             * measured reason: `updateOrInsert()` applies one array to both halves, which is how
             * `ReturnInspection` lost `created_at` on a re-inspection.
             *
             * NULLABLE `timestamp`, which also keeps `created_at` out of the
             * `explicit_defaults_for_timestamp` hazard `cod_collection_events`' header measures: a
             * `timestamp NOT NULL` with no default is promoted to `ON UPDATE CURRENT_TIMESTAMP` on a
             * server with that setting off, and an unrelated UPDATE would then rewrite the moment the
             * parcel left. Every timestamp here is nullable, so none is promoted.
             */
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();

            /**
             * `users.id` of whoever recorded it. The audit trail proper is `AuditLog::record()`.
             *
             * Nullable because an automated door may record a dispatch with no signed-in user
             * behind it, which is the case `cod_collection_events` closed in the opposite direction
             * — there the recorder is load-bearing for a settlement rule, and here nothing gates on
             * it.
             */
            $table->unsignedBigInteger('recorded_by')->nullable();

            /** Free text about this parcel. Not the Order Notes card, which is about the order. */
            $table->text('notes')->nullable();

            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            /*
             * ONE REFERENCE PER STORE, AND **(store_id, reference) RATHER THAN `reference` ALONE**,
             * which is a tenancy decision and not a style one. A global unique key would let one
             * merchant's waybill number refuse another merchant's — a cross-tenant denial of
             * service out of a column neither of them can see.
             */
            $table->unique(['store_id', 'reference'], 'order_shipments_store_reference_unique');

            /* The read every surface makes: this order's parcels, in this store. */
            $table->index(['store_id', 'order_id'], 'order_shipments_store_order_index');

            /*
             * THE DISPATCH BOARD'S QUERY — *what is in draft or in transit in this store* — which
             * the merchant list screen pages. `store_id` leads, so no separate index on it is needed
             * and declaring one would be write cost for nothing (`cod_collection_events`' item 3).
             */
            $table->index(['store_id', 'state'], 'order_shipments_store_state_index');
        });

        /*
         * AND THE RESULT IS VERIFIED, NOT ASSUMED — one step further than `ORD-008` goes, for the
         * reason `cod_collection_events` gives: asserting the shape just created turns a server that
         * would mangle it into a refusal naming the column, instead of a table that quietly differs
         * from the one every reader was written against. On a driver the guard cannot read deeply
         * (SQLite) it compares names, nullability and every key, which is all that driver can
         * honestly answer.
         */
        OrderShipmentSchema::assertShipmentsCompatible();
    }

    public function down(): void
    {
        // A DOCUMENTED NO-OP, which is this repository's convention for a migration whose table
        // holds a record nothing else reconstructs.
        //
        // Two of the original GATE F drafts had a `down()` that dropped a column BECAUSE it existed,
        // and a rollback against a copy of production destroyed all 45 `products.cost_price` values
        // and both `delivery_boys` commission columns with their data -- measured, not reasoned.
        //
        // THIS TABLE ADDS AN ARGUMENT OF ITS OWN AND IT POINTS THE SAME WAY. Dropping it destroys
        // the merchant's record of which parcels left, with which units in them, on which day --
        // and because the design deliberately never writes `orders`, there is nowhere else the
        // information exists. It also re-closes the gate: `OrderShipments::available()` would answer
        // false again, so every surface would say "shipments are not available on this installation"
        // and a merchant mid-dispatch would lose the only door they have.
        //
        // A `count() === 0` guard -- the shape one GATE F draft used -- is better than an
        // unconditional drop and still wrong in the direction that matters: it makes the same
        // command a no-op on one install and a data loss on the next. Drop this table by hand, on
        // purpose, with a backup, or not at all.
    }
};
