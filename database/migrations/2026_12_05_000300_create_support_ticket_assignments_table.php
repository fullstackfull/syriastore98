<?php

use App\Support\Database\SupportTicketAssignmentSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `SUPPORT-001` — WHO OWNS A TICKET, AND BY WHEN. THE ASSIGNEE AND SLA HALVES OF GAP (a).
 * =================================================================================================
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `SUPPORT-001` row, measured per limb:
 *
 *     *"**Tickets**: two desks exist and **neither carries a team, an assignee or an SLA column**
 *      — the first-party `support_tickets` table and the vendored `packages/workdo/Helpdesk` one
 *      […]. *Teams* and *SLA*: absent."*
 *
 * Re-measured on this branch before a line was written: `assignee`, `assigned_to` and `sla` occur
 * in `app/` only in `CarrierPerformance`, `PlatformOperationsControls` and `OrderNotePolicy`, none
 * of which is the support desk. The premise held.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS MIGRATION IS NOT, AND THE BOUNDARY IS THE OWNER'S
 * -------------------------------------------------------------------------------------------------
 *
 * The row's gap (a) names THREE new tables — *"support teams, assignees and SLA; videos; a
 * platform→merchant knowledge base"*. This is **one** of them, and the other two are deliberately
 * absent:
 *
 *   - **VIDEOS and the KNOWLEDGE BASE** are gap (c), an explicit owner question: they *"overlap
 *     Phase 03's separately scoped bilingual Documentation Center, so ask which phase owns them
 *     before building either"*. Building either here would answer that question by a side effect.
 *   - **A SUPPORT TEAM** is a grouping — a name, a membership, and a routing rule that decides
 *     which team a ticket lands in. None of that vocabulary has been ruled on, and a team table
 *     invented here would have to be migrated again once it is.
 *
 * What is left is the part that needs no new vocabulary: **a ticket has an owner and a response
 * deadline**, both of which the requirement names («وفرق الدعم وSLA») and neither of which any
 * column could express.
 *
 * **PRODUCTION EXECUTION IS NOT AUTHORISED AND HAS NOT HAPPENED.** CLAUDE.md §2 lists persistent
 * migrations among the owner escalations. This has been run against SQLite and a throwaway MariaDB
 * 10.11.14 database and against nothing else, which is the standing `ORD-008` / `P04-COD-01` /
 * `INV-008` position and the one `SUPPORT-001`'s own `ticket_id` index migration takes.
 *
 * -------------------------------------------------------------------------------------------------
 *  ONE ROW PER TICKET, AND THE UNIQUE KEY IS THE GUARANTEE RATHER THAN THE SERVICE
 * -------------------------------------------------------------------------------------------------
 *
 * `support_ticket_assignments_ticket_unique` is what makes *"this ticket's assignee"* a question
 * with ONE answer. {@see \App\Services\SupportTicketAssignments::assign()} reads before it writes,
 * but two requests can both read "no row" and both insert — the argument `ExternalOrderImport` and
 * `SUPPORT-001`'s ticket-reference index both make, and the reason the index and not the check is
 * the control. Without it the screen would show whichever of two assignees the engine happened to
 * return first, and the merchant would have no way to tell there were two.
 *
 * **NOT `(store_id, support_ticket_id)`**, for the reason `SUPPORT-001`'s reference index records
 * in detail: `support_tickets.store_id` is `nullable()` and null-store rows demonstrably exist
 * (`AccountProfileController::ownedTicket()` reads `->orWhereNull('store_id')`), and MySQL permits
 * unlimited duplicate tuples where any member is NULL — so a composite would admit two assignments
 * on exactly the oldest tickets. A ticket id is globally unique by itself; the store is carried for
 * the tenant predicate every read makes, not to disambiguate the key.
 *
 * -------------------------------------------------------------------------------------------------
 *  NO FOREIGN KEYS, AND THE REASON IS THIS TABLE'S
 * -------------------------------------------------------------------------------------------------
 *
 * `order_shipments`, `order_fulfilment_stages` and `cod_collection_events` carry their parent ids
 * with no foreign key, and the argument transfers: this table is created by this repository and
 * exists in no production database, so the authority is this migration rather than a measurement of
 * production (the GATE F case).
 *
 * Here it is also the SAFER choice in both directions. `assigned_to` points at `users`, whose rows
 * merchants delete through the product (`P0-USER-DELETION-CASCADE`): a `cascadeOnDelete` would make
 * deleting a staff member silently un-assign their open tickets, and `RESTRICT` would make deleting
 * them fail in a way no door handles. An assignment naming a departed colleague is a fact a merchant
 * should see and re-assign, and the screen renders it as such.
 *
 * `support_ticket_id` is the one place a cascade would be defensible, and
 * `SupportTicketController::destroy()` deletes the row explicitly instead — asserted by
 * `TicketAssignmentAndSlaTest::test_deleting_a_ticket_removes_its_assignment`, which a database-level
 * cascade would satisfy on MySQL and NOT on SQLite, where foreign keys are off by default in this
 * application's connection. A guarantee that holds on one of the two engines the suite and
 * production run on is worse than an explicit delete that holds on both.
 *
 * @see \App\Support\Database\SupportTicketAssignmentSchema  the measured structure and the guard
 * @see \App\Services\SupportTicketAssignments               the only writer and reader
 * @see \Tests\Feature\Support\TicketAssignmentAndSlaTest
 * @see tests/Support/Security/bin/verify-support001-assignment-sla-on-mysql.php
 */
return new class extends Migration
{
    private const TABLE = 'support_ticket_assignments';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            /*
             * NOT A BLIND EARLY RETURN. `hasTable()` answers "is there something by this name" when
             * a migration needs "is it the table I would have created" -- so returning here on the
             * name alone records the migration as **Ran** against a structure nobody verified, and
             * the wrong schema becomes permanent AND invisible. That is `GateFSchemaGuard`'s opening
             * paragraph, and `ThemeSchemaGuard`'s measured defect on MariaDB 10.11.14: MySQL DDL is
             * not transactional, so an interrupted `migrate` commits the `CREATE TABLE`, loses the
             * keys, and a blind return then reports DONE in under a millisecond.
             *
             * A MISSING UNIQUE KEY IS THE DANGEROUS CASE HERE: without it one ticket can hold two
             * assignments, and the desk shows whichever the engine returns first.
             */
            SupportTicketAssignmentSchema::assertCompatible();

            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();

            /*
             * THE TENANT PREDICATE, COPIED FROM THE TICKET AND NEVER FROM THE ACTOR.
             *
             * NULLABLE because `support_tickets.store_id` is, and a row about a null-store ticket
             * must be storable or the desk would refuse to assign precisely the oldest tickets.
             *
             * `getCurrentStore()` is NOT its source, and that is a measured lesson rather than a
             * preference: `conversion_store()` filed a reply under the ACTOR's store -- `null` for
             * an unresolved staff member and the hardcoded `1` for the platform operator -- so an
             * operator's reply on tenant B's ticket landed in store 1, invisible to B's merchant.
             */
            $table->unsignedBigInteger('store_id')->nullable();

            /** `support_tickets.id` -- the primary key, which is what every door resolves by. */
            $table->unsignedBigInteger('support_ticket_id');

            /*
             * `users.id` OF THE PERSON WHO OWNS THE REPLY. NOT NULL: an assignment with no assignee
             * is an unassigned ticket, which is the ABSENCE of a row here rather than a row with a
             * hole in it. Un-assigning therefore deletes, and the screen has one state to render.
             *
             * The candidate is checked against the acting principal's own tenant root before it is
             * written -- `SupportTicketController::assignableUserIds()`. A user id from request
             * input is CLAUDE.md's most productive defect shape in this codebase, and the column
             * cannot defend itself.
             */
            $table->unsignedBigInteger('assigned_to');

            /** Who assigned it. Nullable: nothing gates on it, and the audit trail is `AuditLog`. */
            $table->unsignedBigInteger('assigned_by')->nullable();

            /*
             * WHEN THE FIRST MERCHANT REPLY IS DUE -- the SLA, stored as an ABSOLUTE MOMENT rather
             * than as a window in hours.
             *
             * A stored window would have to be re-applied to some origin at every read, and the two
             * candidates disagree: the ticket's `created_at` (so re-assigning a week-old ticket
             * starts it already breached) or the assignment's (so re-assigning resets a deadline
             * the shopper was already waiting on). Storing the moment makes the question
             * unambiguous and lets the window change without rewriting history.
             *
             * NULLABLE `timestamp`, like every stamp on `order_shipments`, and for the reason that
             * header measures: a `timestamp NOT NULL` with no default is promoted to
             * `ON UPDATE CURRENT_TIMESTAMP` on a server with `explicit_defaults_for_timestamp` off,
             * so an unrelated UPDATE would silently move the deadline.
             */
            $table->timestamp('response_due_at')->nullable();

            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            /* ONE ASSIGNEE PER TICKET -- an integrity guarantee, not an optimisation. */
            $table->unique('support_ticket_id', 'support_ticket_assignments_ticket_unique');

            /* "What is on this person's desk, in this store" -- the merchant's own first question. */
            $table->index(['store_id', 'assigned_to'], 'support_ticket_assignments_store_assignee_index');

            /*
             * "What is due, or overdue, in this store" -- the SLA read. `store_id` leads, so no
             * separate index on it is declared: that would be write cost for a prefix this one
             * already serves.
             */
            $table->index(['store_id', 'response_due_at'], 'support_ticket_assignments_store_due_index');
        });

        /*
         * THE RESULT IS VERIFIED RATHER THAN ASSUMED, which is `cod_collection_events`' and
         * `order_shipments`' step: a server that would mangle the shape becomes a refusal naming the
         * column, instead of a table that quietly differs from the one every reader was written
         * against. On SQLite the guard compares names, nullability and every key -- all that driver
         * can honestly answer.
         */
        SupportTicketAssignmentSchema::assertCompatible();
    }

    public function down(): void
    {
        /*
         * A DOCUMENTED NO-OP, this repository's convention for a table holding a record nothing else
         * reconstructs.
         *
         * Two original GATE F drafts had a `down()` that dropped a column BECAUSE it existed, and a
         * rollback against a copy of production destroyed all 45 `products.cost_price` values.
         *
         * THIS TABLE'S OWN ARGUMENT POINTS THE SAME WAY. Dropping it destroys every open ticket's
         * owner and deadline, and nothing derives them: `support_tickets` has no such column, which
         * is the whole of `SUPPORT-001`'s gap (a). It also re-closes the gate --
         * `SupportTicketAssignments::available()` would answer false, so the desk would say the
         * capability is not installed and a merchant mid-triage would lose the only door they have.
         *
         * A `count() === 0` guard -- the shape one GATE F draft used -- is better than an
         * unconditional drop and still wrong in the direction that matters: it makes the same
         * command a no-op on one install and a data loss on the next. Drop this table by hand, on
         * purpose, with a backup, or not at all.
         */
    }
};
