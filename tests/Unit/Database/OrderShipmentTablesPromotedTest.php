<?php

namespace Tests\Unit\Database;

use App\Support\Database\OrderShipmentSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * `INV-008` — THE TWO SHIPMENT MIGRATIONS MUST REFUSE A TABLE THAT IS NOT THE ONE THEY CREATE.
 * =================================================================================================
 *
 * The owner's ruling of 2026-12-05 authorises *"the necessary development/test migrations"* and ends
 * *"No production migration authorized."* Nothing in this file runs a migration anywhere but the
 * suite's own SQLite `:memory:` database.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT A BLIND `hasTable()` EARLY RETURN WOULD COST HERE
 * -------------------------------------------------------------------------------------------------
 *
 * `hasTable()` answers *"is there something by this name"*; a migration needs *"is it the table I
 * would have created"*. Conflating them records the migration as **Ran** against a structure nobody
 * verified, so the wrong schema becomes permanent AND invisible — `GateFSchemaGuard`'s opening
 * paragraph, and `ThemeSchemaGuard`'s measured defect on MariaDB 10.11.14 (MySQL DDL is not
 * transactional, so an interrupted `migrate` commits the CREATE, loses the constraints, and the blind
 * return then reports DONE in 0.54ms).
 *
 * For these two tables the hazard is concrete and it is the OVER-SHIP BOUND itself:
 *
 *   1. **`order_shipment_lines_line_unique` over `(shipment_id, line_key)`** is what stops one parcel
 *      holding the same line twice. Without it a parcel's stored quantity can exceed the bound the
 *      service checked inside its lock, and units that have already gone out are offered again.
 *   2. **`order_shipments_store_reference_unique` over `(store_id, reference)`** must be over the
 *      PAIR. A unique key on `reference` alone is a cross-tenant denial of service: one merchant
 *      using waybill number `1001` would refuse every other merchant's `1001`.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS ASSERTS THE MIGRATIONS AND NOT THE GUARD, AND WHAT SQLITE CAN REALLY ANSWER
 * -------------------------------------------------------------------------------------------------
 *
 * The caller is `php artisan migrate`, so every case below drives `up()` or `down()` on the real
 * migration file — `Ord008MigrationPromotionTest`'s position, and CLAUDE.md's general rule that a
 * guard which is correct and uncalled protects nothing.
 *
 * SQLite reports column names, nullability and an EXPLICITLY created index with its columns
 * accurately; types there are affinity, which CLAUDE.md records as how P01-SEC-13 survived. These two
 * tables have **no foreign keys at all**, so neither unique key is an FK side effect and
 * `Schema::getIndexes()` really does report both — the guard is exercised here rather than skipped.
 * The deep comparison, `quantity` being UNSIGNED, and the over-ship bound under a real race are
 * measured on a real server by
 * `tests/Support/Security/bin/verify-inv008-shipment-migrations-on-mysql.php` (55 checks, 0 failed on
 * 10.11.14-MariaDB).
 */
class OrderShipmentTablesPromotedTest extends TestCase
{
    use RefreshDatabase;

    private const SHIPMENTS_MIGRATION = '2026_12_05_000100_create_order_shipments_table';
    private const LINES_MIGRATION = '2026_12_05_000200_create_order_shipment_lines_table';

    /**
     * THE PREMISE FOR EVERY OTHER CASE HERE. Without it a "refused" assertion below could be passing
     * because the table was never built at all.
     */
    public function test_both_migrations_are_in_the_normal_development_and_test_sequence(): void
    {
        foreach ([self::SHIPMENTS_MIGRATION, self::LINES_MIGRATION] as $migration) {
            $this->assertFileExists(base_path('database/migrations/' . $migration . '.php'));

            $this->assertTrue(
                DB::table('migrations')->where('migration', $migration)->exists(),
                "the migration {$migration} is not recorded, so `migrate` did not run it"
            );
        }

        foreach ([OrderShipmentSchema::SHIPMENTS, OrderShipmentSchema::LINES] as $table) {
            $this->assertTrue(
                Schema::hasTable($table),
                "RefreshDatabase did not build `{$table}`, so the migration is not in the sequence"
            );
        }
    }

    /** The control: a table that IS what the migration creates is accepted, silently, unchanged. */
    public function test_a_compatible_existing_table_is_accepted_and_nothing_changes(): void
    {
        foreach ([
            OrderShipmentSchema::SHIPMENTS => self::SHIPMENTS_MIGRATION,
            OrderShipmentSchema::LINES => self::LINES_MIGRATION,
        ] as $table => $file) {
            $before = $this->shape($table);

            $this->migration($file)->up();

            $this->assertSame($before, $this->shape($table), "a second up() against `{$table}` changed it");
        }
    }

    /**
     * THE DEFECT CASE FOR THE CHILD TABLE: no `unique(shipment_id, line_key)`. It must be refused by
     * name rather than recorded as Ran, because that key is the engine's half of the over-ship bound.
     */
    public function test_a_lines_table_without_its_unique_key_is_refused_and_the_key_is_named(): void
    {
        Schema::drop(OrderShipmentSchema::LINES);
        Schema::create(OrderShipmentSchema::LINES, function ($table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('shipment_id');
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('order_id');
            $table->string('line_key', 64);
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->default(0);
            $table->unsignedInteger('quantity');
            $table->timestamps();
            $table->index(['store_id', 'order_id'], 'order_shipment_lines_store_order_index');
            $table->index(['shipment_id'], 'order_shipment_lines_shipment_index');
        });

        /*
         * `$this->fail()` IS NOT USABLE INSIDE THE `try`, and that is a measured trap rather than
         * style: PHPUnit's `AssertionFailedError` extends `RuntimeException`, so a `fail()` in the
         * body would be swallowed by this very `catch`.
         */
        $message = null;

        try {
            $this->migration(self::LINES_MIGRATION)->up();
        } catch (RuntimeException $refused) {
            $message = $refused->getMessage();
        }

        $this->assertNotNull(
            $message,
            'the migration ACCEPTED a lines table with no unique key. Recorded as Ran, one parcel '
            . 'could then hold the same line twice and the stored quantity would exceed the bound '
            . 'the service checked inside its lock.'
        );

        $this->assertStringContainsString(OrderShipmentSchema::LINES, $message);
        $this->assertStringContainsString('order_shipment_lines_line_unique', $message);
        $this->assertStringContainsString(
            'INTEGRITY GUARANTEE',
            $message,
            'the refusal does not say a unique key is an integrity guarantee, so a reader may take '
            . 'it for an index they can add later'
        );

        /* NOTHING WAS CHANGED, which is the point of throwing from `up()` rather than repairing. */
        $this->assertSame(
            [],
            array_values(array_filter(
                Schema::getIndexes(OrderShipmentSchema::LINES),
                fn (array $i) => $i['unique'] && ! $i['primary']
            )),
            'up() repaired the table instead of refusing: two GATE F drafts did that and a rollback '
            . 'destroyed 45 real `cost_price` values'
        );
    }

    /**
     * A UNIQUE KEY OVER THE WRONG COLUMNS IS NOT A PRESENT UNIQUE KEY — and for the parent table this
     * shape is a CROSS-TENANT DENIAL OF SERVICE, which is why it has its own case: a key on
     * `reference` alone lets one merchant's waybill number refuse every other merchant's.
     */
    public function test_a_reference_unique_key_over_the_wrong_columns_is_refused(): void
    {
        Schema::drop(OrderShipmentSchema::SHIPMENTS);
        Schema::create(OrderShipmentSchema::SHIPMENTS, function ($table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('order_id');
            $table->string('reference', 64);
            $table->string('carrier', 191)->nullable();
            $table->string('tracking_number', 191)->nullable();
            $table->string('state', 32);
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            // THE NAME IS RIGHT AND THE COLUMNS ARE WRONG, which is the shape a name-only check passes.
            $table->unique(['reference'], 'order_shipments_store_reference_unique');
            $table->index(['store_id', 'order_id'], 'order_shipments_store_order_index');
            $table->index(['store_id', 'state'], 'order_shipments_store_state_index');
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches(
            '/UNIQUE KEY `order_shipments_store_reference_unique`: this migration creates it over '
            . '\(store_id, reference\), the live table covers \(reference\)/'
        );

        $this->migration(self::SHIPMENTS_MIGRATION)->up();
    }

    /**
     * THE TOKEN SUBSTITUTION IS PINNED TO THE MEASUREMENT, IN BOTH DIRECTIONS.
     *
     * The recorded structure carries the table's charset and collation as tokens, because
     * `config/database.php` reads them from `DB_CHARSET`/`DB_COLLATION` and Laravel writes the
     * CONNECTION's configured value into the `CREATE TABLE` — measured in both directions, a database
     * whose own default collation is `utf8mb4_general_ci` still receives a table at
     * `utf8mb4_unicode_ci`. A literal would make the guard refuse a correctly built table wherever
     * either variable is set, which is a guard that cries wolf and then gets suppressed.
     *
     * `OrderShipmentSchema::render()` substitutes into the ONE measured text rather than holding a
     * second TEMPLATE constant, so it cannot drift from the measurement the way two heredocs can —
     * but it CAN stop matching, which is the half this case closes: a measured text that no longer
     * ends in the clause would silently return itself and compare a literal.
     */
    public function test_the_substitution_reproduces_the_measurement_and_really_substitutes(): void
    {
        $this->assertSame(
            'utf8mb4',
            (string) config('database.connections.mysql.charset'),
            'PREMISE: the shipped mysql charset is no longer what the measurement was taken at'
        );
        $this->assertSame(
            'utf8mb4_unicode_ci',
            (string) config('database.connections.mysql.collation'),
            'PREMISE: the shipped mysql collation is no longer what the measurement was taken at'
        );

        foreach ([
            OrderShipmentSchema::SHIPMENTS => OrderShipmentSchema::SHIPMENTS_MEASURED,
            OrderShipmentSchema::LINES => OrderShipmentSchema::LINES_MEASURED,
        ] as $table => $measured) {
            $this->assertSame(
                $measured,
                OrderShipmentSchema::render($table, 'utf8mb4', 'utf8mb4_unicode_ci'),
                "the substitution no longer reproduces the recorded measurement of `{$table}`"
            );

            $other = OrderShipmentSchema::render($table, 'utf8mb4', 'utf8mb4_general_ci');

            $this->assertStringContainsString(
                'COLLATE=utf8mb4_general_ci',
                $other,
                "the collation is effectively hard-coded for `{$table}`: the substitution changed "
                . 'nothing, so the guard would refuse a correctly built table wherever DB_COLLATION '
                . 'is set'
            );
            $this->assertNotSame($measured, $other);

            $this->assertStringContainsString(
                'ENGINE=InnoDB',
                OrderShipmentSchema::render($table, 'utf8mb4', 'utf8mb4_general_ci'),
                'ENGINE was tokenised away with the charset: it is NOT deployer configuration here, '
                . 'and a MyISAM table would silently have no transactions — which is what the '
                . 'over-ship bound is held by'
            );
        }
    }

    /**
     * ROLLBACK SAFETY, ASSERTED RATHER THAN READ. Two GATE F drafts dropped a column *because* it
     * existed and a rollback destroyed 45 real `cost_price` values. These rows are a merchant's own
     * record of which parcels left with which units in them and the design deliberately never writes
     * `orders`, so nothing reconstructs them — and dropping the CHILD alone would hand back headroom
     * for units already shipped.
     */
    public function test_neither_down_drops_anything_and_every_row_survives(): void
    {
        $shipmentId = DB::table(OrderShipmentSchema::SHIPMENTS)->insertGetId([
            'store_id' => 7, 'order_id' => 11, 'reference' => 'SH-11-1', 'carrier' => 'Syria Post',
            'tracking_number' => 'TRK-9', 'state' => 'dispatched', 'warehouse_id' => null,
            'dispatched_at' => '2026-12-05 09:00:00', 'delivered_at' => null, 'cancelled_at' => null,
            'recorded_by' => 3, 'notes' => null,
            'created_at' => '2026-12-05 09:00:00', 'updated_at' => '2026-12-05 09:00:00',
        ]);

        DB::table(OrderShipmentSchema::LINES)->insert([
            'shipment_id' => $shipmentId, 'store_id' => 7, 'order_id' => 11, 'line_key' => '0',
            'product_id' => 501, 'variant_id' => 0, 'quantity' => 2,
            'created_at' => '2026-12-05 09:00:00', 'updated_at' => '2026-12-05 09:00:00',
        ]);

        $rows = [];

        foreach ([OrderShipmentSchema::SHIPMENTS, OrderShipmentSchema::LINES] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
            $this->assertCount(1, $rows[$table], "premise: there is a row in `{$table}` to lose");
        }

        /* Reverse order, as `migrate:rollback` would run them. */
        $this->migration(self::LINES_MIGRATION)->down();
        $this->migration(self::SHIPMENTS_MIGRATION)->down();

        foreach ([OrderShipmentSchema::SHIPMENTS, OrderShipmentSchema::LINES] as $table) {
            $this->assertTrue(Schema::hasTable($table), "down() DROPPED `{$table}`");
            $this->assertSame(
                $rows[$table],
                DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
                "down() altered or lost a row in `{$table}`"
            );
        }
    }

    /**
     * THE RECORDED STRUCTURE AND THE MIGRATIONS CANNOT DRIFT. If somebody edits a migration without
     * re-measuring, the two disagree and every future environment gets a structure the guard would
     * refuse — on MySQL, where nobody in the suite would see it.
     */
    public function test_the_recorded_structure_matches_the_tables_the_migrations_build(): void
    {
        foreach ([OrderShipmentSchema::SHIPMENTS, OrderShipmentSchema::LINES] as $table) {
            $this->assertSame(
                [],
                OrderShipmentSchema::differences($table),
                "the recorded structure and the migration for `{$table}` have drifted apart"
            );
        }
    }

    /**
     * WHAT THE COMPARISON COVERED IS STATED, NOT IMPLIED — and the note is what stops a reader taking
     * a green SQLite run for a type check. CLAUDE.md records three measured false readings from
     * exactly that kind of silence.
     */
    public function test_the_guard_says_what_this_driver_could_not_compare(): void
    {
        OrderShipmentSchema::differences(OrderShipmentSchema::LINES);

        $notes = implode(' ', OrderShipmentSchema::notes());

        $this->assertStringContainsString('sqlite', $notes);
        $this->assertStringContainsString('UNIQUE', $notes);
        $this->assertStringContainsString('TYPES', $notes);
    }

    /** A table this guard never measured must say so rather than answer "compatible". */
    public function test_the_guard_refuses_a_table_it_never_measured(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/is not one of this guard\'s two tables/');

        OrderShipmentSchema::differences('orders');
    }

    /*
    |--------------------------------------------------------------------------
    | Fixture
    |--------------------------------------------------------------------------
    */

    private function migration(string $file): object
    {
        return require base_path('database/migrations/' . $file . '.php');
    }

    /** @return array<string, mixed> */
    private function shape(string $table): array
    {
        return [
            'columns' => array_map(
                fn (array $c) => [$c['name'], $c['nullable']],
                Schema::getColumns($table)
            ),
            'indexes' => array_map(
                fn (array $i) => [$i['name'], $i['columns'], $i['unique'], $i['primary']],
                Schema::getIndexes($table)
            ),
        ];
    }
}
