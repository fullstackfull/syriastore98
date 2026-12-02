<?php

namespace Tests\Feature\Commerce;

use App\Support\Commerce\CartProductSnapshot;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Feature\Security\SecurityTestCase;

/**
 * OWNER DECISION `J8` — THE MIGRATION'S OWN `up()` AND `down()`, DRIVEN.
 * ==================================================================================================
 *
 * `2026_12_02_000100_add_product_name_snapshot_to_carts_table` is promoted into the normal
 * development and test sequence, and **production execution is not authorised** — the same posture
 * as `ORD-008`'s promotion.
 *
 * WHY THIS FILE EXISTS RATHER THAN RESTING ON `RefreshDatabase`. Under `RefreshDatabase` the column
 * never pre-exists, so `up()`'s compatibility guard is **never executed** — it is the untested half
 * of a file whose whole job is to refuse rather than assume. CLAUDE.md records what that costs:
 * two GATE F drafts dropped a column *because* it existed and a rollback destroyed 45 `cost_price`
 * values, and the promoted `ORD-008` migration's negative control shows its pre-promotion revision
 * *"accepting four corrupted tables and recording itself as Ran"*.
 *
 * So the migration object is instantiated and driven directly, against a schema this file arranges:
 * the column absent, the column already correct, and the column present but WRONG in each of the
 * two ways the guard checks.
 *
 * NO REAL MySQL WAS AVAILABLE. Re-measured in this container on 2026-12-02: no `mysqld`,
 * `mariadbd`, `mysql` or `mysqladmin` on `PATH` or in `/usr/sbin`, and no `/var/lib/mysql`. So the
 * column's real-engine structure is **unverified**, which the migration's own docblock states as an
 * explicit residual rather than implying a measurement that was not taken. What IS verified here is
 * the decision logic, which is engine-independent.
 */
class CartSnapshotMigrationPromotionTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The memo is per process and this file changes the schema under it. See the sibling file. */
    protected function tearDown(): void
    {
        CartProductSnapshot::forget();

        parent::tearDown();
    }

    private function migration(): object
    {
        return require base_path(
            'database/migrations/2026_12_02_000100_add_product_name_snapshot_to_carts_table.php'
        );
    }

    private function dropTheColumn(): void
    {
        if (Schema::hasColumn('carts', CartProductSnapshot::COLUMN)) {
            Schema::table('carts', function (Blueprint $table) {
                $table->dropColumn(CartProductSnapshot::COLUMN);
            });
        }

        CartProductSnapshot::forget();

        $this->assertFalse(Schema::hasColumn('carts', CartProductSnapshot::COLUMN),
            'premise: the column could not be dropped, so nothing below arranges what it claims');
    }

    // ═══════════════════════════════════════════════════════════════════════════════════ UP

    /** On a schema without the column, `up()` adds it — and adds nothing else. */
    public function test_up_adds_the_column_to_a_schema_without_it(): void
    {
        $before = Schema::getColumnListing('carts');
        $this->dropTheColumn();

        $this->migration()->up();
        CartProductSnapshot::forget();

        $this->assertTrue(Schema::hasColumn('carts', CartProductSnapshot::COLUMN),
            'up() did not add the column');

        $after = Schema::getColumnListing('carts');

        sort($before);
        sort($after);

        $this->assertSame($before, $after,
            'up() changed the column SET of `carts` beyond adding its own column');
    }

    /** It is nullable, so every pre-existing basket row reads NULL and takes the nameless message. */
    public function test_the_column_is_nullable_and_defaults_to_nothing(): void
    {
        $found = null;

        foreach (Schema::getColumns('carts') as $column) {
            if ($column['name'] === CartProductSnapshot::COLUMN) {
                $found = $column;
                break;
            }
        }

        $this->assertNotNull($found, 'the column is not on the table at all');

        $this->assertTrue((bool) $found['nullable'],
            'the column is NOT NULL, so every basket row written before it existed would have had '
            . 'to be given a name nobody recorded');

        $this->assertNull($found['default'] ?? null,
            'the column has a default, so a row nobody snapshotted would claim a name');
    }

    /** Running `up()` twice changes nothing and throws nothing — the column is already correct. */
    public function test_up_is_idempotent_against_the_column_it_created(): void
    {
        $this->assertTrue(Schema::hasColumn('carts', CartProductSnapshot::COLUMN),
            'premise: the column is absent, so the second run is the FIRST run');

        $this->migration()->up();
        $this->migration()->up();

        $this->assertTrue(Schema::hasColumn('carts', CartProductSnapshot::COLUMN));
    }

    /**
     * `up()` DOES NOT TRUST `hasColumn()` — A WRONG COLUMN IS REFUSED, NAMED, AND NOTHING CHANGES.
     *
     * The guard checks two properties. This is the nullability one: a NOT NULL column cannot hold
     * the NULL every pre-existing basket row needs.
     */
    public function test_up_refuses_a_not_null_column_and_names_the_disagreement(): void
    {
        $this->dropTheColumn();

        Schema::table('carts', function (Blueprint $table) {
            $table->string(CartProductSnapshot::COLUMN, 191)->default('');
        });

        $rows = DB::table('carts')->count();
        $thrown = null;

        /*
         * `fail()` IS OUTSIDE THE `try`, AND A RED RUN OF THIS FILE IS WHY.
         *
         * PHPUnit's `fail()` throws, and the sibling case below had it INSIDE a
         * `catch (RuntimeException)` broad enough to catch it — so "up() did not throw at all" was
         * reported as "it threw the wrong message", pointing at the message assertion instead of
         * at the missing refusal. The exception is captured and judged afterwards instead.
         */
        try {
            $this->migration()->up();
        } catch (RuntimeException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown,
            'up() accepted a NOT NULL column. A blind early return records the migration as Ran '
            . 'against a structure nobody verified — the exact failure the ORD-008 promotion\'s '
            . 'negative control demonstrates.');

        $this->assertStringContainsString('NOT NULL', $thrown->getMessage(),
            'the refusal does not name WHICH disagreement it found, so a reader cannot act on it — '
            . 'and "it threw" is also what a crash looks like');

        $this->assertStringContainsString(CartProductSnapshot::COLUMN, $thrown->getMessage(),
            'the refusal does not name the column');

        $this->assertSame($rows, DB::table('carts')->count(),
            'the refused migration changed the table it refused');
    }

    /**
     * THE LENGTH HALF OF THE GUARD CANNOT FIRE ON SQLITE, AND THIS CASE STATES THAT RATHER THAN
     * ASSERTING A REFUSAL THAT NEVER COMES.
     *
     * MEASURED on 2026-12-02, not inferred: `Schema::getColumns('carts')` on SQLite reports
     * `type` and `type_name` as the bare string `'varchar'` for `$table->string($name, 20)` — no
     * length at all — while a `text()` column reports `'text'`. So the guard's
     * `^(var)?char\((\d+)\)` branch matches nothing here and a 20-character column is ACCEPTED.
     *
     * The first version of this case asserted the refusal and went red, which is the right outcome
     * for the wrong reason: the guard is not broken, the ENGINE does not report what it needs. The
     * length branch is therefore **MySQL-only and unverified in this container** — re-measured the
     * same day: no `mysqld`, `mariadbd`, `mysql` or `mysqladmin` on `PATH` or in `/usr/sbin`, and
     * no `/var/lib/mysql`. It belongs in a `verify-*-on-mysql.php` harness with the next real
     * engine, and the migration's own docblock says so.
     *
     * WHAT IS ASSERTED HERE IS THE CONSEQUENCE, so nobody later reads the acceptance as a bug: on
     * an engine that does not report a length, a short column is accepted and
     * `CartProductSnapshot::MAX_LENGTH` is the only bound — which is correct, because the service
     * cuts to 191 before the column ever sees the value. The engine-side cut the guard exists to
     * prevent is a MySQL strict-mode concern and cannot arise here.
     */
    public function test_the_length_guard_is_mysql_only_and_says_so(): void
    {
        $this->dropTheColumn();

        Schema::table('carts', function (Blueprint $table) {
            $table->string(CartProductSnapshot::COLUMN, 20)->nullable();
        });

        $reported = null;

        foreach (Schema::getColumns('carts') as $column) {
            if ($column['name'] === CartProductSnapshot::COLUMN) {
                $reported = (string) $column['type'];
                break;
            }
        }

        $this->assertSame('varchar', $reported,
            'this engine now reports a LENGTH in the column type, so the guard\'s length branch '
            . 'CAN fire here and this case should be rewritten to assert the refusal instead of '
            . 'the limitation');

        $thrown = null;

        try {
            $this->migration()->up();
        } catch (RuntimeException $e) {
            $thrown = $e;
        }

        $this->assertNull($thrown,
            'up() refused a column this engine reports no length for, which means it is refusing '
            . 'on something other than the length and the refusal would fire in production too');

        $this->assertTrue(Schema::hasColumn('carts', CartProductSnapshot::COLUMN));

        /* AND THE BRANCH EXISTS, so a reader does not conclude it was never written. */
        $this->assertMatchesRegularExpression(
            '~\(var\)\?char~',
            (string) file_get_contents(base_path(
                'database/migrations/2026_12_02_000100_add_product_name_snapshot_to_carts_table.php'
            )),
            'the length branch is gone from the migration, so nothing checks the column width on '
            . 'any engine'
        );
    }

    /** A correct column that this migration did not create is ACCEPTED, not refused. */
    public function test_up_accepts_an_equivalent_column_it_did_not_create(): void
    {
        $this->dropTheColumn();

        Schema::table('carts', function (Blueprint $table) {
            $table->text(CartProductSnapshot::COLUMN)->nullable();
        });

        $this->migration()->up();

        $this->assertTrue(Schema::hasColumn('carts', CartProductSnapshot::COLUMN),
            'a TEXT column holds more than 191 characters and is nullable, which is the whole '
            . 'requirement. Refusing it would break an environment that is functionally correct.');
    }

    // ═════════════════════════════════════════════════════════════════════════════════ DOWN

    /**
     * `down()` IS A DOCUMENTED NO-OP AND THAT IS ASSERTED, NOT READ.
     *
     * A snapshot is unreconstructable by construction: it is a copy of a name that may no longer
     * exist anywhere else. Dropping the column on rollback destroys every one of them, which is
     * exactly what two GATE F drafts did to 45 `cost_price` values.
     */
    public function test_down_drops_nothing_and_loses_no_snapshot(): void
    {
        $this->assertTrue(Schema::hasColumn('carts', CartProductSnapshot::COLUMN),
            'premise: the column is absent, so "down() did not drop it" holds either way');

        [, $store] = $this->makeTenant();

        $cartId = DB::table('carts')->insertGetId([
            'customer_id' => 0,
            'product_id' => 1,
            'variant_id' => 0,
            'qty' => 1,
            'price' => 100,
            'store_id' => $store->id,
            CartProductSnapshot::COLUMN => 'J8 Survives A Rollback',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->migration()->down();

        $this->assertTrue(Schema::hasColumn('carts', CartProductSnapshot::COLUMN),
            'down() dropped the column. Every stored snapshot is a copy of a name that may no '
            . 'longer exist anywhere else, so a rollback would destroy data nothing can rebuild.');

        $this->assertSame('J8 Survives A Rollback',
            DB::table('carts')->where('id', $cartId)->value(CartProductSnapshot::COLUMN),
            'the stored snapshot did not survive down()');
    }

    /** And `up()` after `down()` is still a no-op, since nothing was undone. */
    public function test_up_after_down_changes_nothing(): void
    {
        $before = Schema::getColumnListing('carts');

        $this->migration()->down();
        $this->migration()->up();

        $after = Schema::getColumnListing('carts');

        sort($before);
        sort($after);

        $this->assertSame($before, $after);
    }
}
