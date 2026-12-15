<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PHASE 05 `ANA-003`(b) — WHICH REPORT A SCHEDULE SENDS, WHEN IT IS NOT THE FIXED ONE.
 * =================================================================================================
 *
 * APPROVED FOR DEVELOPMENT AND ISOLATED DATABASE TESTING. **Not applied to production, and applying
 * it needs the owner's separate authorisation** — the same posture, and the same words, as
 * `2026_11_21_000200_create_analytics_report_schedules_table.php`, which this extends and which is
 * itself unapplied. CLAUDE.md reserves a persistent migration to the owner.
 *
 * WHY A COLUMN AT ALL. That table's own docblock says, of what it deliberately was not: *"It is NOT
 * a report definition language -- the report is the existing `/analytics` export."* `ANA-003`(b)
 * made a report definition language, so a schedule now has two things it could mean and the row
 * cannot tell them apart. The distinction has to be ON THE ROW: the runner reads it with no
 * session, so there is nowhere else it could come from.
 *
 * NULL IS THE FIXED ANALYTICS EXPORT, AND THAT IS WHAT MAKES THIS BACKWARD-COMPATIBLE IN THE ONLY
 * SENSE THAT MATTERS HERE. Every existing row — in a developer's database, in a test fixture — keeps
 * sending exactly the file it sent before, because `nullable()` with no default means every one of
 * them reads NULL and `ScheduledReportRunner::send()` branches on exactly that. A non-nullable
 * column with a sentinel would have required a backfill and a second spelling of "the fixed one".
 *
 * IT IS A NAME AND NOT A FOREIGN KEY, because a custom report definition is not a row. It lives in
 * a per-store `settings` JSON document keyed by its name — see `CustomReportDefinitions`, which
 * records the three reasons that storage was chosen over a table. So the reference is the key of
 * that document, 60 characters to match `CustomReportDefinition::MAX_NAME` and the `name` column
 * beside it.
 *
 * THE DANGLING REFERENCE IS A DESIGNED STATE, NOT AN INTEGRITY FAULT. A merchant may delete a
 * definition that a schedule names, and nothing should stop them: the alternative is a delete
 * control that refuses with a reason about a row the merchant cannot see. So the runner answers
 * `OUTCOME_SKIPPED_NO_REPORT`, the merchant's own list prints that sentence, and the schedule stays
 * there to be re-pointed. A foreign key would have made the delete fail instead, which is a worse
 * answer to the same event — and there is no table to point one at.
 *
 * NOT INDEXED. Nothing queries by this column: the runner selects by `next_due_at` and the screen
 * by `(store_id, created_by)`, both of which the create migration already serves. An index here
 * would be paid for on every write and read by nobody.
 *
 * `down()` DROPS ONLY WHAT `up()` ADDED, and only if it is there. CLAUDE.md records two GATE F
 * drafts that dropped a column *because* it existed and a rollback that destroyed 45 `cost_price`
 * values; the column guarded here is one this migration created, so dropping it loses only the
 * schedule-to-report pointers, and `hasColumn()` keeps a re-run from throwing.
 */
return new class extends Migration
{
    private const TABLE = 'analytics_report_schedules';

    private const COLUMN = 'custom_report_name';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            /*
             * The create migration is unapplied in production by design, so this one must be able
             * to run in an environment where the table does not exist yet without aborting the
             * whole migration run. Laravel runs migrations in filename order, so in any environment
             * where BOTH are applied the table is already there.
             */
            return;
        }

        if (Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->string(self::COLUMN, 60)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropColumn(self::COLUMN);
        });
    }
};
