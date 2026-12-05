<?php

use App\Support\Database\CodCollectionEventSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `P04-COD-01` / `GAP-1409` — THE VERIFIED CASH-COLLECTION EVENT TABLE.
 * =================================================================================================
 *
 * THE OWNER'S DECISION OF 2026-10-24, which is what this table is:
 *
 *     "Require a separate verified cash collection event, recording the collector (merchant,
 *      courier or delivery company), collection amount, time and supporting evidence."
 *
 * AND THE AUTHORISATION THAT PUT IT HERE, 2026-12-04, verbatim and with its own limit:
 *
 *     "Development and test preparation of the COD collection-evidence table and surface is
 *      authorized. No production execution is authorized."
 *
 * **PRODUCTION EXECUTION REMAINS UNAUTHORISED AND HAS NOT HAPPENED.** What is promoted is this
 * migration's standing in the DEVELOPMENT AND TEST sequence, exactly as the authorisation words it.
 * Nothing in this repository runs a migration against production, and the restriction on who may is
 * the owner's rather than a property of this file. `ORD-008`'s migration carries the same sentence
 * for the same reason and is the precedent this one follows in every structural respect.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THIS IS NOT A PROMOTION OF THE GATE F DRAFT, WHICH THE AUTHORISATION FORBIDS IN TERMS
 * -------------------------------------------------------------------------------------------------
 *
 * *"Do not blindly promote the historical GATE F draft."* `database/migrations/_gate_f_pending/
 * 0009_draft_create_cod_collection_events_table.php.draft` stays parked as the RECORD of what the
 * definition looked like before the rules that read it were written, and it is still the only place
 * the column-by-column argument of 2026-10-24 is set out. This file's structure is derived from the
 * **current implementation** instead, and **four disagreements with that draft are resolved here
 * rather than inherited**:
 *
 *   1. `recorded_by_type` IS `NOT NULL`. The draft made it nullable, arguing that "no historical
 *      population exists, so the column's nullability costs nothing" while
 *      `CodCollectionService::rejectionReason()` refuses an event without it. That argument is the
 *      reason to go the other way: there is nothing to be permissive FOR, both writers set the
 *      value as a literal (`'user'` / `'deliveryboy'`), and the rule that makes a NULL read as
 *      `REASON_RECORDER_UNKNOWN` stays as the second line of defence for a row written by anything
 *      else. Under production's `strict => false` connection a NULL is coerced to `''`, which that
 *      same rule refuses — so the fail-closed direction is preserved on both engines, and
 *      `verify-cod-collection-events-migration-on-mysql.php` measures it rather than reasoning it.
 *   2. `recorded_by` IS `NOT NULL` TOO, and the service now requires it. The draft made it nullable
 *      for "a future API or courier app [that] may record an event with no signed-in user behind
 *      it". That future arrived and does the opposite:
 *      `Api\CodCourierConfirmationController` writes the courier's own id. Meanwhile
 *      `CodSettlementRule::collectorAuthorityRefusal()` requires `recorded_by > 0` on the COURIER
 *      arm only, so a MERCHANT event with a null recorder would have settled with nobody named —
 *      the collector-liability trail the 2026-10-24 decision asks to preserve, with a hole in it.
 *      Not reachable through either shipped door (both are behind `auth`), so this is a latent
 *      defect closed at the schema AND at the rule.
 *   3. NO STANDALONE INDEX ON `store_id`. The draft declared both `index('store_id')` and
 *      `index(['store_id', 'collected_at'])`; the first is a prefix of the second, so it serves no
 *      query the composite does not, and a redundant index on a money table is write cost and space
 *      for nothing. The composite is kept because it is the reconciliation query the draft names
 *      ("what was collected in this store last week").
 *   4. NO FOREIGN KEYS, which is a departure from the sibling `store_order_financials` and is
 *      deliberate. That table is a GATE F table that exists in production, and its
 *      `cascadeOnDelete` to `orders` and `stores` reproduces production. This table is created by
 *      this repository and exists in no production database, so the authority is this migration —
 *      the `ORD-008` case exactly, and `order_fulfilment_stages` carries `store_id` and `order_id`
 *      with no foreign key either. The reason to follow IT rather than the financial table is
 *      specific to what this table holds: **a cascade would delete collection evidence when an
 *      order is deleted**, which is the one thing this table exists to hold, and `RESTRICT` would
 *      make order deletion fail in a way no door handles. An orphaned event is unreachable by both
 *      readers (each keys on `order_id` AND `store_id`) and is preserved on purpose: evidence
 *      outlives the order it is about. `collector_id` could not have one in any case — the three
 *      collector types live in `users`, `delivery_boys` and a delivery-company table that does not
 *      exist, which is the draft's own argument and still correct.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS ACTIVATES, STATED BECAUSE IT IS THE POINT AND NOT A SIDE EFFECT
 * -------------------------------------------------------------------------------------------------
 *
 * `CodSettlementRule::mechanismIsAvailable()` is `Schema::hasTable('cod_collection_events')`, so
 * every gate keyed on it changes state the moment this runs:
 *
 *   - **COD wallet credit becomes RELEASABLE.** `refusalForCredit()` refused every terminal COD
 *     order for want of an event, and no event could exist, so `GAP-1409` recorded that deploying
 *     the previous candidate "HOLDS the wallet credit on every cash-on-delivery order, and nothing
 *     in the deploy can release it". A merchant can now record the collection and the credit runs.
 *   - **AND THE `payment_status` DOOR STARTS REQUIRING AN EVENT.** `refusalForAssertedSettlement()`
 *     returned null while the mechanism was unavailable — by design, because a gate with no
 *     recordable evidence could only refuse the transition outright and that is a worse product
 *     than the hole (`CodPaidAfterCreationTest`'s own argument, now inverted). With the table
 *     present, `OrderController::order_payment_status()` and its admin-API twin refuse `Paid` on a
 *     COD order with no authoritative collection. **That order is NOT refused a status: it stays
 *     `Pending`**, which is the owner's *"an unconfirmed collection may remain pending, but must
 *     not be represented as settled."*
 *
 * The two are one decision and arrive together on purpose. Creating the table without the second
 * would release money on an asserted status; gating the door without the table would close the
 * merchant's only legitimate action — which is why `P04-COD-01` says in terms not to gate that door
 * before the table exists.
 *
 * **NO HISTORICAL ROW IS TOUCHED, READ, REWRITTEN OR BACK-FILLED.** This creates a table and alters
 * nothing. The COD orders already marked `Paid` by the withdrawn Delivered trigger keep that status
 * and acquire no invented event — `GATE-F-RECONCILIATION-ITEMS.md` R2's seventeen orders stay
 * exactly as they are, unevidenced, which is the true state and not a thing to manufacture evidence
 * for.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE EARLY RETURN IS NOT BLIND, AND NEITHER IS THE CREATE
 * -------------------------------------------------------------------------------------------------
 *
 * A bare `if (Schema::hasTable(...)) return;` answers *"is there something by this name"* when a
 * migration needs *"is it the table I would have created"* — so it records the migration as **Ran**
 * against a structure nobody verified, and the wrong schema becomes permanent AND invisible. That is
 * `GateFSchemaGuard`'s opening paragraph and `ThemeSchemaGuard`'s measured defect.
 * {@see CodCollectionEventSchema::assertCompatible()} compares the live structure against a MEASURED
 * `SHOW CREATE TABLE` and throws naming every disagreement, changing nothing.
 *
 * **AND THE CREATE IS VERIFIED TOO, WHICH IS ONE STEP FURTHER THAN `ORD-008` GOES, FOR A MEASURED
 * REASON.** `collected_at` is a `timestamp NOT NULL` with no explicit default, and it is the FIRST
 * timestamp column in the table. On a server with `explicit_defaults_for_timestamp` **OFF** — the
 * default on MySQL 5.7 and on MariaDB before 10.10 — MySQL promotes exactly that column to
 * `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`, so **any later UPDATE of the row would
 * rewrite the time the cash changed hands**: the one field this class's own comments say
 * reconciliation keys on, silently falsified by an unrelated edit. Measured on this MariaDB
 * 10.11.14, where the setting is ON and the column is clean. The create therefore asserts its own
 * result, so a server that would mangle the shape is REPORTED rather than migrated — and the remedy
 * is one server setting, not a column change.
 *
 * -------------------------------------------------------------------------------------------------
 *  `collected_at` IS A `timestamp` ON PURPOSE, WITH A DISCLOSED BOUND
 * -------------------------------------------------------------------------------------------------
 *
 * A MySQL `timestamp` spans 1970-01-01 00:00:01 .. 2038-01-19 03:14:07 UTC, and
 * `CodCollectionService::COLLECTED_AT_EARLIEST` / `::COLLECTED_AT_LATEST` are that range: the rule
 * refuses a value outside it so that production's non-strict connection cannot coerce an
 * out-of-range date to a zero date — "a collection that happened at no time". Widening the column to
 * `datetime` would remove the 2038 bound and would make the rule CONSERVATIVE rather than exact,
 * refusing values the column could hold, and it would invalidate a range that has been verified on a
 * real engine. So the type is kept and **the 2038 bound is disclosed rather than discovered**: a
 * platform still recording cash collections in 2038 widens this column and relaxes those two
 * constants together, as one change, with the harness re-run.
 *
 * @see \App\Support\Database\CodCollectionEventSchema      the measured structure and the guard
 * @see \App\Services\CodCollectionService                  the write rules and the one read
 * @see \App\Services\CodSettlementRule                     what the presence of this table unlocks
 * @see \Tests\Unit\Database\CodCollectionEventsTablePromotedTest
 * @see tests/Support/Security/bin/verify-cod-collection-events-migration-on-mysql.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cod_collection_events')) {
            // Already there: prove it is the table this migration creates instead of assuming it.
            CodCollectionEventSchema::assertCompatible();

            return;
        }

        Schema::create('cod_collection_events', function (Blueprint $table) {
            $table->id();

            /*
             * ONE EVENT PER ORDER, AND THIS IS THE REPLAY AND DUPLICATE-COLLECTION GUARD THE
             * OWNER'S RULING NAMES (*"Prevent replay, duplicate collection, cross-tenant
             * attribution and collector-type substitution."*). A second collection against the same
             * order is either a duplicate or a partial collection, and partial collection is a
             * concept this product does not have -- so it is refused at the schema rather than
             * written as a second full settlement. `CodCollectionService::record()` catches the
             * resulting write failure and reports it, because a merchant entering the same
             * collection twice is an ordinary thing to do and must not be an HTTP 500.
             *
             * ON `order_id` ALONE AND NOT ON `(store_id, order_id)`, WHICH IS A CROSS-TENANT
             * DECISION AND NOT A STYLE ONE. `orders.id` is globally unique, so the pair would admit
             * one more row than this does: store B writing an event for store A's order under B's
             * own `store_id`. The application refuses that (the event's `store_id` is the ORDER's
             * and never the caller's) and this index refuses it at the engine as well.
             *
             * WHEN PARTIAL COLLECTION IS DESIGNED, THIS LINE IS THE ONE THAT HAS TO CHANGE, and
             * `CodCollectionService::verifiedCollectionForOrder()`'s `orderBy('id')` becomes
             * load-bearing at the same moment.
             */
            $table->unsignedBigInteger('order_id')->unique('cod_collection_events_order_id_unique');

            $table->unsignedBigInteger('store_id');

            // merchant | courier | delivery_company -- CodCollectionService::COLLECTOR_TYPES, which
            // rejectionReason() enforces. Not an enum: the vocabulary lives with the rules that read
            // it, and `collector_type` is also the key the evidence policy is looked up under.
            $table->string('collector_type', 32);

            // WHICH merchant, courier or delivery company. No foreign key is possible -- see the
            // class docblock, item 4. Resolved against the ORDER's store by
            // CodCollectionService::collectorDoesNotBelongToThisStore() for the two types that have
            // a table.
            $table->unsignedBigInteger('collector_id');

            /*
             * THE SCALE IS LOAD-BEARING. `PaymentVerificationService::codMayBeSettled()` compares
             * this against `orders.final_price` with a 0.005 tolerance, and `decimal(15,2)` is the
             * money scale production really uses across `store_wallets`,
             * `store_wallet_transactions` and `store_order_financials` (measured 2026-10-24). A
             * mismatch here is a settlement that silently refuses. NOT nullable and no default: an
             * event with no amount is not a collection.
             */
            $table->decimal('amount', 15, 2);

            // WHEN THE CASH CHANGED HANDS, which is not `created_at` -- they differ whenever an
            // event is entered after the fact, the normal case on a courier round, and
            // reconciliation keys on this one. See the docblock for the `timestamp` bound and for
            // why the create verifies its own result.
            $table->timestamp('collected_at');

            // Free text, NOT NULL: a photo reference, a signature id, a receipt number, whatever
            // the store uses. What counts as sufficient is configuration (`config/cod.php`); that it
            // EXISTS and carries a traceable reference is enforced. A `text` holds 65,535 BYTES and
            // the door's limit is 16,000 CHARACTERS for that reason -- Laravel's `max` counts
            // characters and utf8mb4's worst case is 4 bytes, so 16,000 x 4 < 65,535.
            $table->text('evidence');

            // WHO entered it, which is not necessarily who took the money -- collapsing the two
            // destroys the collector-liability trail. NOT NULL since 2026-12-04; see item 2.
            $table->unsignedBigInteger('recorded_by');

            // WHICH KIND of principal that id names, because the id spaces collide: a courier is a
            // `delivery_boys` row and every other principal is a `users` row, so `recorded_by = 7`
            // names two different people depending on which door wrote it. The shape is
            // `marketing_consent_events`'s `actor_type` beside `actor_id`. Values are
            // CodCollectionService::RECORDER_TYPES. NOT NULL since 2026-12-04; see item 1.
            $table->string('recorded_by_type', 20);

            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            // The reconciliation query this table exists to answer: what was collected in this
            // store, over a period. `store_id` leads, so no separate index on it is needed.
            $table->index(['store_id', 'collected_at'], 'cod_collection_events_store_collected_index');

            // THE COLLECTOR-LIABILITY TRAIL, which is the 2026-10-24 decision's own words for why
            // the collector is recorded at all: "what has this courier collected, and is it
            // remitted". **IT HAS NO READER IN THIS CODEBASE YET AND THAT IS STATED RATHER THAN
            // implied** -- it is here because it is the query the decision names and because adding
            // an index to a populated money table later is a separate migration; if a reader never
            // arrives, dropping it is one line.
            $table->index(['collector_type', 'collector_id'], 'cod_collection_events_collector_index');
        });

        /*
         * AND THE RESULT IS VERIFIED, NOT ASSUMED. See the class docblock: `collected_at` is the
         * first `timestamp NOT NULL` column, and a server with `explicit_defaults_for_timestamp`
         * OFF promotes it to `ON UPDATE CURRENT_TIMESTAMP`, which would let an unrelated UPDATE
         * rewrite the time the cash changed hands. Asserting the shape we just created turns that
         * into a refusal naming the column instead of an evidence table that quietly rewrites
         * itself. On a driver the guard cannot read deeply (SQLite) it compares column names, which
         * is all that driver can honestly answer.
         */
        CodCollectionEventSchema::assertCompatible();
    }

    public function down(): void
    {
        // A DOCUMENTED NO-OP, which is the convention across this repository's money-table
        // migrations and is the right answer here for a reason of its own.
        //
        // Two of the original GATE F drafts had a `down()` that dropped a column BECAUSE it existed,
        // and a rollback against a copy of production destroyed all 45 `products.cost_price` values
        // and both `delivery_boys` commission columns with their data -- measured, not reasoned. So
        // every `down()` in that set is a no-op.
        //
        // THIS TABLE ADDS A SECOND ARGUMENT, AND IT POINTS THE SAME WAY. Dropping it destroys cash
        // collection evidence, which is the one thing it exists to hold, and it also re-closes the
        // gate: `mechanismIsAvailable()` would answer false again, so every COD merchant's wallet
        // credit would be held once more with no in-product way to release it -- `GAP-1409`
        // reappearing as the result of a routine `migrate:rollback`.
        //
        // The parked draft's own `down()` guarded on `count() === 0` instead. That is better than an
        // unconditional drop and still wrong in the direction that matters: it makes a rollback's
        // effect depend on whether anybody has recorded a collection yet, so the same command is a
        // no-op on one install and a gate closure on the next. Drop this table by hand, on purpose,
        // with a backup, or not at all.
    }
};
