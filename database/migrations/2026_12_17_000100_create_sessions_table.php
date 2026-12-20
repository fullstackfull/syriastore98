<?php

use App\Support\Database\SessionTableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `GAP-367` — THE SHIPPED DEFAULTS POINT THE SESSION STORE AT A TABLE NOTHING CREATED.
 * =================================================================================================
 *
 * MEASURED, NOT REPORTED. `.env.example` ships `SESSION_DRIVER=database`; `config/session.php`
 * defaults `'driver'` to `database` and `'table'` to `sessions`; and before this file **no migration
 * anywhere in this repository or in any of the 70 vendored modules created a `sessions` table**. Its
 * two siblings do: `cache` and `cache_locks` come from `0001_01_01_000001_create_cache_table`, and
 * `jobs` / `job_batches` from `0001_01_01_000002_create_jobs_table`. The only `create('sessions')`
 * in the tree was Laravel's UNPUBLISHED stub — what `php artisan session:table` emits — and
 * `sessions` appears **zero** times in `GateFProductionSchema`, which is a measurement of the live
 * server's DDL.
 *
 * **So a deployment taken from the shipped configuration had a broken session store from its first
 * request**, and that is the defect this closes. Nothing more is claimed: see the two paragraphs
 * below for what this file deliberately does NOT do.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS DOES NOT TOUCH, AND WHY THE OPERATOR'S QUESTION IS STILL THE OPERATOR'S
 * -------------------------------------------------------------------------------------------------
 *
 * The live site evidently works, so production must be overriding `SESSION_DRIVER` in an `.env` this
 * repository does not contain, and **that override is documented nowhere here** — the shipped
 * configuration does not describe the running one. That is an operator question and it is left open
 * in `GAP-367`: `.env.example` is NOT edited by this change, and no default moves. Adding the table
 * is harmless under either answer — if production runs `file` or `redis` the table is simply unused,
 * and if it runs `database` with a hand-made table this migration refuses rather than touching it —
 * which is precisely why the table can be added without waiting for the answer and the DEFAULT
 * cannot.
 *
 * **PRODUCTION MIGRATION EXECUTION IS NOT AUTHORISED AND HAS NOT HAPPENED.** This file is added to
 * the development and test sequence under the same posture the owner set for `ORD-008` on
 * 2026-11-30; who may run a migration against production is the owner's decision and is not a
 * property of this file.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE GUARD, AND WHY `Schema::hasTable()` ALONE WOULD BE WORSE THAN NOTHING HERE
 * -------------------------------------------------------------------------------------------------
 *
 * A bare `if (Schema::hasTable('sessions')) { return; }` answers *"is there something by this name"*
 * when the migration needs *"is it the table I would have created"*. It would record this migration
 * as **Ran** against a structure nobody verified, and for a sessions table the consequence is
 * specific rather than theoretical: `payload` must be `longText`, because Laravel serialises the
 * whole session into it and a `text` column silently TRUNCATES at 64 KiB — which does not fail, it
 * corrupts the session and logs the person out at an unpredictable moment. `last_activity` must be
 * indexed or the garbage collector table-scans on every request that fires it.
 *
 * {@see MeasuredTableGuard::assertCompatible()} therefore compares the live structure against the
 * MEASURED `SHOW CREATE TABLE` in {@see SessionTableSchema} and **throws naming every disagreement**,
 * changing nothing. It is the shared comparator — a fourth private copy of a structural walk is the
 * hazard CLAUDE.md records as *wrong AND passing*.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * ASSERT COMPATIBILITY RATHER THAN TRUST THE NAME — see the header. Throws, naming every
         * disagreement, and changes nothing; quiet when the table is absent (nothing to compare) and
         * when it is already exactly this structure, which is what makes a re-run a true no-op
         * rather than a recorded assumption.
         */
        SessionTableSchema::assertCompatible();

        if (Schema::hasTable(SessionTableSchema::TABLE)) {
            return;
        }

        /*
         * THE SIX COLUMNS ARE LARAVEL'S OWN, COLUMN FOR COLUMN, and that is the decision: the
         * framework's `DatabaseSessionHandler` is the only reader and writer, so any divergence here
         * is a bug waiting for a framework upgrade. Taken from
         * `Illuminate/Session/Console/stubs/database.stub` of the pinned framework release and
         * re-read against `DatabaseSessionHandler` rather than copied on trust.
         *
         * `foreignId(...)->nullable()->index()` and NOT a real foreign key — the stub's own choice,
         * and the right one here for the reason `order_fulfilment_stages` states: a live FK changes
         * what a `DELETE` on `users` does for 70 vendored modules, and a session row outliving its
         * user is harmless because `DatabaseSessionHandler` reads the session by `id`.
         */
        Schema::create(SessionTableSchema::TABLE, function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    /**
     * A DOCUMENTED NO-OP, the same posture as every GATE F migration and
     * `create_order_fulfilment_stages_table`.
     *
     * **AND THE REASON IS NOT THE USUAL ONE, SO IT IS WORTH STATING.** The rows here are not a
     * human's record of anything and they ARE reconstructible — a session is ephemeral by
     * definition. What is not reconstructible is the EFFECT: dropping this table on a deployment
     * actually running `SESSION_DRIVER=database` signs out every merchant, every shopper and every
     * driver at once, mid-task, with no way to restore them. A rollback is run by someone trying to
     * make a problem smaller.
     *
     * Laravel's stub writes `Schema::dropIfExists('sessions')` and this deliberately does not. The
     * divergence is confined to `down()`; `up()` is the stub's structure column for column, so a
     * framework upgrade that changes the table changes it here too.
     *
     * The cost is stated rather than hidden: a rollback leaves the table in place while
     * un-recording the migration, so the next `migrate` runs `up()` again — which is why `up()`
     * must be, and is, a verified no-op against the structure it already built.
     * `SessionsTableMigrationTest::test_down_drops_nothing_and_keeps_every_row` runs this method
     * over a populated table and compares every row.
     */
    public function down(): void
    {
        // Intentionally empty. See the method docblock.
    }
};
