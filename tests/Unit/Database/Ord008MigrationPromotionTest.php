<?php

namespace Tests\Unit\Database;

use App\Support\Database\OrderFulfilmentStageSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * `ORD-008` — THE PROMOTED MIGRATION MUST REFUSE A TABLE THAT IS NOT THE ONE IT WOULD CREATE.
 * =================================================================================================
 *
 * The owner authorised promotion into the normal development and test migration sequence on
 * 2026-11-30, with five conditions to verify on real MySQL/MariaDB. **Production migration
 * execution is NOT authorised**, and nothing in this file performs any.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT A BLIND `hasTable()` EARLY RETURN COSTS, WHICH IS THE WHOLE REASON THIS FILE EXISTS
 * -------------------------------------------------------------------------------------------------
 *
 * Until promotion this migration opened with:
 *
 *     if (Schema::hasTable('order_fulfilment_stages')) {
 *         return;
 *     }
 *
 * `hasTable()` answers *"is there something by this name"*. The migration needs *"is it the table I
 * would have created"*. Those are different questions, and conflating them records the migration as
 * **Ran** against a structure nobody verified — so the wrong schema becomes permanent AND invisible,
 * which is `GateFSchemaGuard`'s own opening paragraph and `ThemeSchemaGuard`'s measured defect
 * (MySQL DDL is not transactional, so an interrupted `migrate` leaves the `CREATE TABLE` committed
 * and the constraints missing, and `migrate:status` then shows green).
 *
 * For THIS table the hazard is concrete rather than theoretical, in two shapes that have each
 * already existed in this workstream's own drafts:
 *
 *   1. **A `notes` column.** The first draft had one, `OrderFulfilment::record()` wrote it and no
 *      product surface ever read it; the migration's own header records its removal. A database
 *      still carrying it is a real pre-promotion shape.
 *   2. **The unique key.** `order_fulfilment_stages_order_unique` over `(store_id, order_id)` is not
 *      an optimisation: `OrderFulfilment::record()` issues `upsert()`, whose conflict target IS that
 *      key. Without it MySQL inserts a SECOND row for the same order and every reader then has to
 *      resolve a disagreement between two stages — and a unique key over `order_id` ALONE is worse
 *      still, because store A recording a stage would then block store B's order of the same id.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS ASSERTS THE MIGRATION AND NOT THE GUARD
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md records that a handler-level check behind an `abort()`ing middleware is invisible to an
 * HTTP test, and the general rule it stands for: assert the thing the caller actually reaches. The
 * caller here is `php artisan migrate`, so every test below drives `up()` or `down()` on the real
 * migration file, exactly as `AcknowledgementMigrationRollsBackTest` does. A guard that is correct
 * and uncalled protects nothing.
 *
 * SQLite is what the suite runs on, and the comparison it can make is narrower than MySQL's — types
 * there are affinity, which CLAUDE.md records as how P01-SEC-13 survived. What SQLite DOES report
 * accurately is the column set, nullability, and an EXPLICITLY created index with its columns
 * (measured: `Schema::getIndexes()` returns `order_fulfilment_stages_order_unique` with
 * `(store_id, order_id)` and `unique: true`). That is the opposite of the FK-implied index
 * `ThemeSchemaGuard` had to exempt, so the guard is really exercised here rather than skipped. The
 * deep comparison — types, defaults, engine, charset, collation — is measured on a real server by
 * `tests/Support/Security/bin/verify-ord008-migration-on-mysql.php`.
 */
class Ord008MigrationPromotionTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_11_29_000100_create_order_fulfilment_stages_table.php';

    private const TABLE = 'order_fulfilment_stages';

    /**
     * THE PREMISE FOR EVERY OTHER TEST HERE: the migration is in the normal sequence, so
     * `RefreshDatabase` has already built the table. Without this, a "refused" assertion below
     * could be passing because the table was never there at all.
     */
    public function test_the_migration_is_in_the_normal_development_and_test_sequence(): void
    {
        $this->assertFileExists(base_path(self::MIGRATION));

        $this->assertTrue(
            Schema::hasTable(self::TABLE),
            'RefreshDatabase did not build the table, so the migration is not in the sequence'
        );

        $this->assertTrue(
            DB::table('migrations')->where('migration', '2026_11_29_000100_create_order_fulfilment_stages_table')->exists(),
            'the migration is not recorded, so `migrate` did not run it'
        );
    }

    /** The control: a table that IS what the migration creates is accepted, silently, unchanged. */
    public function test_a_compatible_existing_table_is_accepted_and_nothing_changes(): void
    {
        $migration = require base_path(self::MIGRATION);

        $before = $this->shape();

        $migration->up();

        $this->assertSame($before, $this->shape(), 'a second up() against its own table changed it');
    }

    /**
     * THE DEFECT CASE. A first-draft table — with `notes`, without the unique key — must be
     * REFUSED by name, not recorded as Ran.
     */
    public function test_an_incompatible_existing_table_is_refused_and_every_disagreement_named(): void
    {
        $this->putTheFirstDraftTableInPlace();

        $migration = require base_path(self::MIGRATION);

        /*
         * `$this->fail()` IS NOT USABLE INSIDE THE `try`, and that is a measured trap rather than
         * style: PHPUnit's `AssertionFailedError` extends `RuntimeException`, so a `fail()` in the
         * body would be swallowed by this very `catch` and the test would then report a confusing
         * assertion about an empty message instead of "the migration accepted it".
         */
        $message = null;

        try {
            $migration->up();
        } catch (RuntimeException $refused) {
            $message = $refused->getMessage();
        }

        $this->assertNotNull(
            $message,
            'the migration ACCEPTED a table it did not create: a `notes` column and no unique key. '
            . 'Recorded as Ran, that structure becomes permanent and invisible.'
        );

        $this->assertStringContainsString(self::TABLE, $message, 'the refusal does not name the table');
        $this->assertStringContainsString('notes', $message, 'the refusal does not name the extra column');
        $this->assertStringContainsString(
            'order_fulfilment_stages_order_unique',
            $message,
            'the refusal does not name the missing unique key, which is what `upsert()` conflicts on'
        );

        /* NOTHING WAS CHANGED, which is the point of throwing from `up()` rather than repairing. */
        $this->assertTrue(Schema::hasColumn(self::TABLE, 'notes'));
    }

    /**
     * A UNIQUE KEY OVER THE WRONG COLUMNS IS NOT A PRESENT UNIQUE KEY. Asserted separately because a
     * guard that checked index NAMES only would pass this, and this shape is a cross-tenant denial:
     * store A's row would block store B's order of the same id.
     */
    public function test_a_unique_key_over_the_wrong_columns_is_refused(): void
    {
        Schema::drop(self::TABLE);
        Schema::create(self::TABLE, function ($table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('store_id')->index('order_fulfilment_stages_store_id_index');
            $table->unsignedBigInteger('order_id');
            $table->string('stage', 32);
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->timestamp('picked_at')->nullable();
            $table->timestamp('packed_at')->nullable();
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamps();
            $table->unique(['order_id'], 'order_fulfilment_stages_order_unique');
        });

        $migration = require base_path(self::MIGRATION);

        /*
         * MATCHED ON THE COLUMN LISTS, not on the key's name: the name is PRESENT here, so a message
         * assertion keyed on it alone would pass against a guard that only checked names -- which is
         * the whole thing this case exists to rule out.
         */
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches(
            '/UNIQUE KEY `order_fulfilment_stages_order_unique`: this migration creates it over '
            . '\(store_id, order_id\), the live table covers \(order_id\)/'
        );

        $migration->up();
    }

    /**
     * THE TOKEN SUBSTITUTION IS PINNED TO THE MEASUREMENT, in both directions.
     *
     * The recorded structure carries the table's charset and collation as tokens, because
     * `config/database.php` reads them from `DB_CHARSET`/`DB_COLLATION` and Laravel writes the
     * CONNECTION's configured value into the `CREATE TABLE` -- measured: a database whose own default
     * collation is `utf8mb4_general_ci` still receives this table at `utf8mb4_unicode_ci`. A literal
     * would therefore make the guard refuse a correctly built table wherever `DB_COLLATION` is set.
     *
     * So the template is the thing the guard uses and the MEASUREMENT is the authority, and this
     * asserts they agree: filled with the shipped defaults, the template IS the verbatim
     * `SHOW CREATE TABLE`. Without it the template could drift from the measurement and the drift
     * would only ever show up on a real server.
     */
    public function test_the_recorded_template_filled_with_the_shipped_defaults_is_the_measurement(): void
    {
        $this->assertSame(
            (string) config('database.connections.mysql.charset'),
            'utf8mb4',
            'PREMISE: the shipped mysql charset is no longer what the measurement was taken at'
        );
        $this->assertSame(
            (string) config('database.connections.mysql.collation'),
            'utf8mb4_unicode_ci',
            'PREMISE: the shipped mysql collation is no longer what the measurement was taken at'
        );

        $this->assertSame(
            OrderFulfilmentStageSchema::MEASURED,
            OrderFulfilmentStageSchema::render('utf8mb4', 'utf8mb4_unicode_ci'),
            'the charset/collation template no longer reproduces the recorded measurement'
        );

        /* AND THE TOKENS REALLY ARE TOKENS -- a different collation produces a different DDL. */
        $this->assertStringContainsString(
            'COLLATE=utf8mb4_general_ci',
            OrderFulfilmentStageSchema::render('utf8mb4', 'utf8mb4_general_ci'),
            'the collation is hard-coded, so the guard would refuse a correctly built table '
            . 'wherever DB_COLLATION is set'
        );
    }

    /**
     * ROLLBACK SAFETY. `down()` is a documented no-op, and this asserts it rather than reading it:
     * two GATE F drafts dropped a column *because* it existed and a rollback destroyed 45 real
     * `cost_price` values. The rows here are a human's record of physical work and nothing
     * reconstructs them.
     */
    public function test_down_drops_nothing_and_keeps_every_row(): void
    {
        DB::table(self::TABLE)->insert([
            'store_id' => 7, 'order_id' => 11, 'stage' => 'packed',
            'warehouse_id' => null, 'picked_at' => '2026-11-30 09:00:00',
            'packed_at' => '2026-11-30 10:00:00', 'recorded_by' => 3,
            'created_at' => '2026-11-30 09:00:00', 'updated_at' => '2026-11-30 10:00:00',
        ]);

        $rows = DB::table(self::TABLE)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertCount(1, $rows, 'premise: there is a row to lose');

        $migration = require base_path(self::MIGRATION);
        $migration->down();

        $this->assertTrue(Schema::hasTable(self::TABLE), 'down() DROPPED the table');
        $this->assertSame(
            $rows,
            DB::table(self::TABLE)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'down() altered or lost a row'
        );
    }

    /**
     * THE RECORDED STRUCTURE AND THE MIGRATION CANNOT DRIFT. The guard compares a live table against
     * a MEASURED `SHOW CREATE TABLE`; if somebody edits the migration without re-measuring, the two
     * disagree and every future environment gets a structure the guard would refuse. This asserts
     * they agree today, against the table `migrate` actually built.
     */
    public function test_the_recorded_structure_matches_the_table_the_migration_builds(): void
    {
        $this->assertSame(
            [],
            OrderFulfilmentStageSchema::differences(),
            'the recorded structure and the migration have drifted apart'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Fixture
    |--------------------------------------------------------------------------
    */

    /** The first draft: a `notes` column, and no unique key at all. */
    private function putTheFirstDraftTableInPlace(): void
    {
        Schema::drop(self::TABLE);
        Schema::create(self::TABLE, function ($table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('store_id')->index('order_fulfilment_stages_store_id_index');
            $table->unsignedBigInteger('order_id');
            $table->string('stage', 32);
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->timestamp('picked_at')->nullable();
            $table->timestamp('packed_at')->nullable();
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    /** @return array<string, mixed> */
    private function shape(): array
    {
        return [
            'columns' => array_map(
                fn (array $c) => [$c['name'], $c['nullable']],
                Schema::getColumns(self::TABLE)
            ),
            'indexes' => array_map(
                fn (array $i) => [$i['name'], $i['columns'], $i['unique'], $i['primary']],
                Schema::getIndexes(self::TABLE)
            ),
        ];
    }
}
