<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `SUPPORT-001`'s STRUCTURAL HALF — A UNIQUE INDEX ON `support_tickets.ticket_id`.
 * =================================================================================================
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `SUPPORT-001` row, verbatim:
 *
 *     *"**(b) A structural defect, OPEN:** `support_tickets.ticket_id` still has no unique index —
 *     the generator now carries entropy, which makes a collision improbable rather than impossible,
 *     and the index is the structural fix and the same owner escalation."*
 *
 * Its *Next action* bundles this with three NEW TABLES (support teams, assignees and SLA; videos; a
 * platform→merchant knowledge base) as one migration question. **The bundle is wrong and this file
 * is the split.** Those three tables are new product scope and stay the owner's. A uniqueness
 * constraint on an identifier the product ALREADY prints to shoppers and merchants as
 * `#<ticket_id>` is data integrity on an existing column, and is prepared here.
 *
 * **NOT RUN AGAINST PRODUCTION, AND THIS FILE CANNOT MAKE THAT DECISION.** Whether a migration runs
 * against production is the owner's — CLAUDE.md §2 lists persistent migrations among the
 * escalations. Prepared and verified against SQLite and a real MariaDB 10.11.14; executed against
 * nothing else.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE DATA QUESTION, WHICH IS THE OWNER'S AND IS WHY THIS MIGRATION MEASURES BEFORE IT WRITES
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **A TABLE THAT ALREADY HOLDS DUPLICATES CANNOT TAKE THIS INDEX, AND DECIDING THE FATE OF THOSE
 * ROWS IS DESTRUCTIVE.** `SUPPORT-003`'s review records the superseded generator in plain terms:
 * *"`ticket_id = time()` gave two shoppers in one second one number"*. Rows written under it are
 * still in the table, so duplicates in a live database are LIKELY rather than hypothetical.
 *
 * Renumbering such a row changes a reference a shopper has already been shown and a merchant may
 * have already quoted; deleting one destroys a support request. Neither is engineering's to choose.
 * So this migration does not choose: it COUNTS, and if it finds any it **throws, naming them**.
 *
 * WHY A THROW RATHER THAN A SKIP. A skip leaves a database that looks migrated and has no index, so
 * the next reader believes the constraint is there — and the write path below is relying on it. A
 * throw stops the deployment and says which references need a decision, which is the GATE F
 * pattern: *"Each migration calls `GateFSchemaGuard::assertCompatible()` rather than trusting
 * `hasTable()` and THROWS naming every disagreement."*
 *
 * WHY NOT AN ENGINE ERROR. Letting `CREATE UNIQUE INDEX` fail by itself would also stop the
 * deployment, and with a message that names neither the column's duplicates nor what to do. MySQL
 * answers `SQLSTATE 23000 Duplicate entry '1706...' for key ...` — one example value, and SQLite
 * answers something else again. The count and the list are the useful output.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THE INDEX IS GLOBAL AND NOT `(store_id, ticket_id)`
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The composite looks more tenant-aware and is **weaker in exactly the population that has the
 * problem.** `support_tickets.store_id` is `nullable()` and null-store rows demonstrably exist —
 * `AccountProfileController::ownedTicket()` reads
 * `->where(fn ($q) => $q->where('store_id', $store->id)->orWhereNull('store_id'))` — and MySQL
 * permits unlimited duplicate tuples where any member is NULL. A composite index would admit every
 * duplicate among precisely the oldest rows, which are the ones the superseded generator wrote.
 *
 * `ticket_id` is also not a lookup key: `ownedTicket()` resolves by `id`, the primary key. It is a
 * human-facing reference, so the property worth guaranteeing is that one reference has one answer —
 * and that is global.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * NULLS
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The column stays `nullable()` and a unique index treats NULLs as distinct on both MySQL and
 * SQLite, so any number of null-referenced rows remain admissible. That is a premise rather than a
 * hope and `TicketReferenceUniquenessTest::test_several_tickets_with_no_reference_at_all_are_admitted`
 * asserts it on the engine the suite runs on;
 * `verify-support001-ticket-reference-index-on-mysql.php` asserts it on a real MariaDB, because
 * SQLite's affinity and index behaviour are not MySQL's.
 */
return new class extends Migration
{
    private const TABLE = 'support_tickets';

    private const INDEX = 'support_tickets_ticket_id_unique';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, 'ticket_id')) {
            // Nothing to constrain. A fresh install runs the creating migration first, so this
            // branch is for a tree where the desk is absent, not a silent skip of real work.
            return;
        }

        if ($this->indexExists()) {
            return;
        }

        $this->refuseIfDuplicatesExist();

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->unique('ticket_id', self::INDEX);
        });
    }

    public function down(): void
    {
        /*
         * DROPPING AN INDEX DESTROYS NO ROWS, so unlike the GATE F migrations this `down()` is a
         * real rollback rather than a documented no-op — their reason for refusing was that two
         * drafts dropped a COLUMN because it existed and a rollback destroyed 45 `cost_price`
         * values. There is no such exposure here: the data is untouched either way.
         *
         * IT STILL DROPS ONLY WHAT `up()` CREATED. The name is this migration's own, so a
         * differently-named unique index somebody else added is left alone, and a tree that never
         * had the index rolls back without an error.
         */
        if (! Schema::hasTable(self::TABLE) || ! $this->indexExists()) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropUnique(self::INDEX);
        });
    }

    /**
     * Throw, naming the duplicates, rather than let the engine fail with one example value.
     */
    private function refuseIfDuplicatesExist(): void
    {
        $duplicates = DB::table(self::TABLE)
            ->select('ticket_id')
            ->whereNotNull('ticket_id')
            ->groupBy('ticket_id')
            ->havingRaw('COUNT(*) > 1')
            ->limit(25)
            ->pluck('ticket_id')
            ->all();

        if ($duplicates === []) {
            return;
        }

        throw new RuntimeException(
            'support_tickets.ticket_id cannot take a unique index while duplicates exist. '
            . 'What happens to an already-issued duplicate reference is a DATA decision and a '
            . 'destructive one -- renumbering changes a reference a shopper has been shown, and '
            . 'deleting destroys a support request -- so it is the owner\'s, not this '
            . 'migration\'s. Duplicated references (first 25): '
            . implode(', ', array_map(static fn ($v) => (string) $v, $duplicates))
        );
    }

    /**
     * Asked of the SCHEMA BUILDER rather than of `information_schema`, so the question is the same
     * one on MySQL and on SQLite. `Schema::getIndexes()` is Laravel 11's own reader.
     */
    private function indexExists(): bool
    {
        foreach (Schema::getIndexes(self::TABLE) as $index) {
            if (($index['name'] ?? null) === self::INDEX) {
                return true;
            }
        }

        return false;
    }
};
