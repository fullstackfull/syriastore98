<?php

namespace Tests\Unit\Database;

use App\Support\Database\SessionTableSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * `GAP-367` — THE SESSIONS TABLE THE SHIPPED DEFAULTS ALREADY POINTED AT.
 * =================================================================================================
 *
 * `.env.example` ships `SESSION_DRIVER=database`, `config/session.php` defaults `'driver'` to
 * `database` and `'table'` to `sessions`, and until `2026_12_17_000100_create_sessions_table` nothing
 * in this repository or in any of the 70 vendored modules created that table. A deployment taken
 * from the shipped configuration therefore had a broken session store from its first request.
 *
 * **THE FIRST CASE IS A PREMISE AND IT IS THE ONE THAT MATTERS MOST**, for the reason this
 * repository keeps re-learning: every other case here would pass just as happily if the migration
 * were not in the sequence at all. `assertFileExists` is not that premise — a migration file can sit
 * in `database/migrations` and still be excluded by a path config — so the premise asserts the
 * `migrations` TABLE recorded it, which is what `migrate` actually did.
 *
 * **WHAT THIS CANNOT ASSERT, STATED RATHER THAN IMPLIED.** These cases run on SQLite, where
 * {@see \App\Support\Database\MeasuredTableGuard::differences()} compares column names, nullability,
 * the primary key and every index — and NOT types. So the `longtext`-versus-`text` disagreement that
 * {@see SessionTableSchema::RECONCILE} names as the dangerous one is **invisible here** and is
 * measured on a real server by `tests/Support/Security/bin/verify-gap367-sessions-table-on-mysql.php`
 * instead. Saying so is the point: a reader who took this file as the whole proof would believe the
 * truncation hazard was covered.
 */
class SessionsTableMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_17_000100_create_sessions_table.php';
    private const RECORDED = '2026_12_17_000100_create_sessions_table';

    /**
     * THE PREMISE. Without it every case below could pass because the table was never there.
     */
    public function test_the_migration_is_in_the_normal_development_and_test_sequence(): void
    {
        $this->assertFileExists(base_path(self::MIGRATION));

        $this->assertTrue(
            Schema::hasTable(SessionTableSchema::TABLE),
            'RefreshDatabase did not build the sessions table, so the migration is not in the sequence'
        );

        $this->assertTrue(
            DB::table('migrations')->where('migration', self::RECORDED)->exists(),
            'the migration is not recorded, so `migrate` did not run it'
        );
    }

    /**
     * THE DEFECT THIS CLOSES, asserted from the configuration rather than from the migration.
     *
     * If someone ever changes the default driver or the table name, this case says so — and it is
     * the only place that connects the two facts the gap row put together.
     */
    public function test_the_shipped_configuration_still_points_the_session_store_at_this_table(): void
    {
        $this->assertSame(
            'sessions',
            (string) config('session.table'),
            'config/session.php no longer names `sessions`, so this migration may be building a '
            . 'table nothing reads. Re-point or withdraw it.'
        );

        $example = (string) file_get_contents(base_path('.env.example'));

        $this->assertMatchesRegularExpression(
            '/^SESSION_DRIVER=database$/m',
            $example,
            '`.env.example` no longer ships `SESSION_DRIVER=database`. That is not a failure of this '
            . 'migration -- the table is harmless under any driver -- but `GAP-367` records that '
            . 'changing the shipped default is the OPERATOR\'s question, so a change here wants a '
            . 'decision beside it.'
        );
    }

    /** The control: a table that IS what the migration creates is accepted, silently, unchanged. */
    public function test_a_second_run_against_its_own_table_changes_nothing(): void
    {
        $migration = require base_path(self::MIGRATION);

        $before = $this->shape();

        $migration->up();

        $this->assertSame($before, $this->shape(), 'a second up() against its own table changed it');
    }

    /**
     * THE REFUSAL. A hand-made sessions table — the shape an operator running
     * `SESSION_DRIVER=database` may well have created before this migration existed — must be
     * REFUSED by name rather than recorded as Ran.
     *
     * The planted table drops the `last_activity` index and adds a column, both of which SQLite can
     * see. The `text`-payload truncation is NOT asserted here; see the class docblock.
     */
    public function test_an_incompatible_existing_table_is_refused_and_the_disagreements_are_named(): void
    {
        Schema::drop(SessionTableSchema::TABLE);

        Schema::create(SessionTableSchema::TABLE, function ($table) {
            $table->string('id')->primary();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity');          /* the index an operator would omit */
            $table->string('device_label')->nullable(); /* a column nobody here would create */
        });

        $migration = require base_path(self::MIGRATION);

        /*
         * `$this->fail()` IS NOT USABLE INSIDE THE `try`: PHPUnit's `AssertionFailedError` extends
         * `RuntimeException`, so this very `catch` would swallow it and the failure would be
         * reported as a confusing assertion about an empty message.
         */
        $message = null;

        try {
            $migration->up();
        } catch (RuntimeException $refused) {
            $message = $refused->getMessage();
        }

        $this->assertNotNull(
            $message,
            'the migration ACCEPTED a sessions table it did not create. Recorded as Ran, that '
            . 'structure becomes permanent AND invisible -- which for this table means people being '
            . 'signed out at unpredictable moments with nothing in any log naming a column.'
        );

        $this->assertStringContainsString(SessionTableSchema::TABLE, $message,
            'the refusal does not name the table');
        $this->assertStringContainsString('device_label', $message,
            'the refusal does not name the extra column');
        $this->assertStringContainsString('sessions_last_activity_index', $message,
            'the refusal does not name the missing index, which is what the garbage collector needs');

        /* NOTHING WAS CHANGED, which is the point of throwing from `up()` rather than repairing. */
        $this->assertTrue(Schema::hasColumn(SessionTableSchema::TABLE, 'device_label'));
    }

    /**
     * `down()` IS A NO-OP AND THAT IS DELIBERATE — dropping this table signs out every merchant,
     * shopper and driver at once, mid-task, with nothing to restore them.
     */
    public function test_down_drops_nothing_and_keeps_every_row(): void
    {
        DB::table(SessionTableSchema::TABLE)->insert([
            'id' => 'probe-session-id',
            'user_id' => null,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'probe',
            'payload' => base64_encode(serialize(['_token' => 'x'])),
            'last_activity' => 1766000000,
        ]);

        $before = DB::table(SessionTableSchema::TABLE)->orderBy('id')->get()->toArray();

        $migration = require base_path(self::MIGRATION);
        $migration->down();

        $this->assertTrue(Schema::hasTable(SessionTableSchema::TABLE),
            'down() dropped the sessions table: a rollback would sign out everyone currently signed in');

        $this->assertEquals($before, DB::table(SessionTableSchema::TABLE)->orderBy('id')->get()->toArray(),
            'down() changed the rows');
    }

    /**
     * THE RECORDED STRUCTURE IS THE TABLE THE MIGRATION BUILDS — the column set and the index set,
     * read off the live table and compared with the measured DDL's own text.
     *
     * This is the half that keeps {@see SessionTableSchema::MEASURED} from drifting away from the
     * `Schema::create()` closure beside it. It cannot check types on SQLite, and does not pretend to.
     */
    public function test_the_recorded_structure_names_the_columns_and_indexes_the_migration_builds(): void
    {
        $live = Schema::getColumnListing(SessionTableSchema::TABLE);
        sort($live);

        $recorded = [];
        foreach (explode("\n", SessionTableSchema::MEASURED) as $line) {
            if (preg_match('/^\s+`([a-z_]+)` /', $line, $m) === 1) {
                $recorded[] = $m[1];
            }
        }
        sort($recorded);

        $this->assertSame($recorded, $live, 'the measured DDL and the live table disagree about the '
            . 'column set. Re-measure on a real server; do not hand-edit the constant.');

        $this->assertStringContainsString('`payload` longtext', SessionTableSchema::MEASURED,
            'the measured DDL no longer records `payload` as longtext. A `text` payload TRUNCATES a '
            . 'session at 64 KiB, which signs the person out with nothing in any log naming a column '
            . '-- and SQLite cannot see the difference, so this string IS the assertion.');

        foreach (['sessions_user_id_index', 'sessions_last_activity_index'] as $index) {
            $this->assertStringContainsString($index, SessionTableSchema::MEASURED,
                'the measured DDL no longer records ' . $index);
        }
    }

    /** @return array<string, mixed> the column listing and index names, for a before/after compare */
    private function shape(): array
    {
        $indexes = array_map(
            static fn (array $i): string => (string) $i['name'],
            Schema::getIndexes(SessionTableSchema::TABLE)
        );
        sort($indexes);

        $columns = Schema::getColumnListing(SessionTableSchema::TABLE);
        sort($columns);

        return ['columns' => $columns, 'indexes' => $indexes];
    }
}
