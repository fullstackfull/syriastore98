<?php

/**
 * `INV-008` — THE SHIPMENT MIGRATIONS AND THE OVER-SHIP BOUND, AGAINST A REAL MySQL.
 * =================================================================================================
 *
 * The owner's ruling of 2026-12-05 authorises *"the necessary development/test migrations"* and ends
 * *"No production migration authorized."* This script creates and drops **its own throwaway
 * database** and promotes nothing. It touches no development or production server.
 *
 * WHY THIS IS A SCRIPT AND NOT A PHPUNIT TEST. The suite runs on SQLite `:memory:` and
 * `tests/Support/TestDatabaseGuard.php` aborts any PHPUnit run whose connection is not sqlite,
 * because `RefreshDatabase` would `migrate:fresh` and drop every table in the target database. A test
 * needing MySQL would have to SKIP where there is none, and `.github/known-test-outcomes.json`
 * declares the exact skip set in BOTH directions — so a conditionally-skipped test would turn the
 * known-outcome gate red. Same convention as `verify-sec13-migration-on-mysql.php`.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IT ESTABLISHES BY EXECUTION, EACH ONE INVISIBLE TO THE SUITE
 * -------------------------------------------------------------------------------------------------
 *
 *  [1] FRESH INSTALLATION. Both migrations' own `up()` build tables whose `SHOW CREATE TABLE` is
 *      BYTE-IDENTICAL to `OrderShipmentSchema::SHIPMENTS_MEASURED` / `LINES_MEASURED`. Those two
 *      constants are the authority the guard compares against, so if they were a transcription of
 *      the migration rather than a measurement of a server, every other check here would be
 *      comparing the migration with itself. **This is also the step that WROTE them**: the first run
 *      printed the live DDL and the constants were corrected from it.
 *  [2] NO TIMESTAMP COLUMN ACQUIRED AN `ON UPDATE`. `dispatched_at`, `delivered_at` and
 *      `cancelled_at` are the three stamps a merchant's dispute rests on. A server with
 *      `explicit_defaults_for_timestamp` OFF promotes the first `timestamp NOT NULL` column with no
 *      default to `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP` — so an unrelated UPDATE
 *      would rewrite the moment a parcel left, with no error anywhere. Asserted as a column fact AND
 *      driven: a real UPDATE of `carrier` must leave `dispatched_at` alone.
 *  [3] `quantity` IS UNSIGNED, AND THAT IS THE ONE COLUMN FACT SQLITE CANNOT SHOW. SQLite accepts a
 *      negative integer in it, and a negative quantity is the single shape that would ADD headroom
 *      to the over-ship bound: `SUM(quantity)` would fall, so units already gone would be offered
 *      again. Measured here on both the strict and the production-shaped non-strict connection,
 *      because `config/database.php` ships `'strict' => false` and coerces where strict refuses.
 *  [4] THE GUARDS ARE NOT VACUOUS. Each unique key is DROPPED and `assertCompatible()` must throw
 *      naming it. Without this, [1]'s agreement could be an agreement about nothing.
 *  [5] RE-RUNNING `up()` IS A NO-OP THAT GOES THROUGH THE GUARD, not an early return on the table's
 *      name alone — `ThemeSchemaGuard`'s measured defect: MySQL DDL is not transactional, so an
 *      interrupted `migrate` commits the CREATE, loses the constraints, and a blind `hasTable()`
 *      return then reports DONE in 0.54ms against a table missing the keys.
 *  [6] ROLLBACK SAFETY. Both `down()`s leave both tables and every row. These rows are a merchant's
 *      own record of which parcels left with which units in them, reconstructable from nowhere — the
 *      design deliberately never writes `orders` — and dropping the CHILD alone would hand back
 *      headroom for units already shipped.
 *  [7] THE UNIQUE KEYS ARE ENGINE GUARANTEES, on the non-strict connection too: one reference per
 *      STORE (so one merchant's waybill number cannot refuse another's), and one row per line per
 *      parcel, which is what stops a single parcel double-counting a line.
 *  [8] `line_key` IS A STRING COLUMN AND THE DISTINCTION SURVIVES. `json_decode($json, true)` gives
 *      `'0'`/`'1'` for a JSON list and arbitrary strings for an object, so `'0'`, `'00'` and
 *      `'sku-7'` are three different lines; an integer column would coerce all three to 0 and the
 *      unique key would then refuse two legitimate lines of one parcel.
 *  [9] THE OVER-SHIP BOUND UNDER A REAL RACE — the reason the coordinator asked for this script.
 *      `OrderShipments::record()` enforces the bound inside a transaction that holds
 *      `lockForUpdate()` on the ORDER row. **On SQLite `lockForUpdate()` compiles to nothing and each
 *      `:memory:` connection is a different database, so a race test there proves nothing** and
 *      would be exactly the "passes for the wrong reason" failure this project keeps hitting. Here
 *      two real connections race: one transaction records 3 of 3 units and is held open, a SECOND
 *      PHP PROCESS asks for 3 more and BLOCKS on the lock, the first commits, and the second then
 *      re-reads inside its own lock and refuses with `REFUSED_EXCEEDS_REMAINING`. With a positive
 *      control (the same child succeeds when no parent holds the row) and a partial case (a child
 *      asking for the 1 unit that really is left is ACCEPTED), so the refusal is attributable to the
 *      race and not to a child that cannot ship anything.
 * [10] AND THE SUM IS THE INVARIANT, not the refusal: after every race the recorded units for the
 *      line are read back and must never exceed what the order legitimately has.
 *
 * -------------------------------------------------------------------------------------------------
 *  HOW TO RUN
 * -------------------------------------------------------------------------------------------------
 *
 *   INV008_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   INV008_MYSQL_DATABASE=inv008_verify \
 *   INV008_MYSQL_USERNAME=root INV008_MYSQL_PASSWORD= \
 *   php tests/Support/Security/bin/verify-inv008-shipment-migrations-on-mysql.php
 *
 * MariaDB's `root` often authenticates by unix socket, so the socket form is the one that works
 * where the CLI does and PDO over 127.0.0.1 answers *"Access denied for user 'root'@'localhost'"* — a
 * failure that reads like a permissions problem and is not.
 *
 * NEVER POINT IT AT THE DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and DROP
 * DATABASE and refuses a database name that says nothing about being throwaway.
 *
 * Exit codes: 0 every assertion held · 1 an assertion failed · 2 refused on the database name ·
 * 3 no MySQL reachable (NOTHING WAS MEASURED — this is not a pass).
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\OrderShipments;
use App\Support\Database\OrderShipmentSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// -------------------------------------------------------------------------------------------------
// CONNECTION CONFIGURATION, shared by this process and the CHILD it spawns for section [9].
// -------------------------------------------------------------------------------------------------

$database = getenv('INV008_MYSQL_DATABASE') ?: 'inv008_verify';

if (! str_contains($database, 'inv008') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'inv008' nor 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

/*
 * AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST. Laravel's `MySqlConnector::hasSocket()` is
 * `isset && ! empty` and `getDsn()` then ignores `host` and `port` ENTIRELY — so without this guard,
 * naming a remote host on a box with a local socket measures the LOCAL server while the operator
 * believes otherwise. Found in two sibling scripts by an independent review on 2026-12-01.
 */
$socket = getenv('INV008_MYSQL_SOCKET');
$hostWasNamed = getenv('INV008_MYSQL_HOST') !== false && getenv('INV008_MYSQL_HOST') !== '';

if ($socket === false && ! $hostWasNamed) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock'] as $candidate) {
        if (file_exists($candidate)) {
            $socket = $candidate;
            break;
        }
    }
}

$base = [
    'driver' => 'mysql',
    'url' => null,
    'host' => getenv('INV008_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('INV008_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket ?: '',
    'database' => $database,
    'username' => getenv('INV008_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('INV008_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'prefix_indexes' => true,
    'engine' => null,
];

config([
    // PRODUCTION'S SETTING: config/database.php ships `strict => false` for mysql, and [3] exists
    // precisely because that connection coerces where a strict one refuses.
    'database.connections.inv008' => array_merge($base, ['strict' => false]),
    'database.connections.inv008_strict' => array_merge($base, ['strict' => true]),
    'database.connections.inv008_root' => array_merge($base, ['database' => null, 'strict' => false]),
]);

config(['database.default' => 'inv008']);
DB::setDefaultConnection('inv008');
Schema::clearResolvedInstances();
DB::clearResolvedInstances();
app()->forgetInstance('db.schema');

$STORE = 31;
$OTHER_STORE = 42;
$RACE_ORDER = 7001;

// -------------------------------------------------------------------------------------------------
// CHILD MODE. Section [9] needs a SECOND PHP PROCESS, because the parent must hold an open
// transaction while the second principal calls the real service and BLOCKS on its lock. One process
// cannot do that: `lockForUpdate()` from the same process would simply wait for a transaction that
// only this process can commit. The child re-enters THIS file with the same environment, so there is
// no second copy of the connection configuration to drift.
// -------------------------------------------------------------------------------------------------

if (getenv('INV008_RACE_CHILD') !== false) {
    $units = (int) (getenv('INV008_RACE_UNITS') ?: 1);
    $line = (string) (getenv('INV008_RACE_LINE') ?: '0');

    /*
     * THE CHILD NAMES ITS OWN REFERENCE, AND THAT IS NOT A DETAIL -- IT IS WHAT MAKES [9] MEASURE
     * THE BOUND RATHER THAN SOMETHING ELSE. Measured on 2026-12-05 with `lockForUpdate()` mutated
     * away: a child using a GENERATED reference counts the parent's parcels from a snapshot that
     * does not hold the parent's uncommitted row, produces the same `SH-<order>-1`, and is then
     * refused by the unique key on `(store_id, reference)` -- so the run still showed the invariant
     * holding and the refusal arrived for the WRONG REASON. A distinct reference removes that
     * second line of defence from the measurement, leaving only the lock and the bound. The unique
     * key is still a real defence and section [7] is where it is measured.
     */
    $outcome = (new OrderShipments())->record($STORE, $RACE_ORDER, [
        'lines' => [$line => $units],
        'carrier' => 'child',
        'reference' => 'CHILD-' . getmypid() . '-' . $units,
    ]);

    echo json_encode([
        'outcome' => $outcome['outcome'] ?? '?',
        'shipment_id' => $outcome['shipment_id'] ?? null,
    ]);

    exit(0);
}

// -------------------------------------------------------------------------------------------------
// REPORTING
// -------------------------------------------------------------------------------------------------

$failures = [];
$checks = 0;

$ok = function (string $what) use (&$checks): void {
    $checks++;
    echo "  PASS  {$what}\n";
};

$bad = function (string $what, string $detail = '') use (&$checks, &$failures): void {
    $checks++;
    $failures[] = $what . ($detail !== '' ? " -- {$detail}" : '');
    echo "  FAIL  {$what}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
};

$check = function (bool $condition, string $what, string $detail = '') use ($ok, $bad): void {
    $condition ? $ok($what) : $bad($what, $detail);
};

echo "INV-008 -- THE SHIPMENT MIGRATIONS AND THE OVER-SHIP BOUND, ON A REAL MySQL\n";
echo str_repeat('=', 92) . "\n";

try {
    $version = DB::connection('inv008_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nPRECONDITION NOT MET: could not reach MySQL: " . $e->getMessage() . "\n"
        . "Set INV008_MYSQL_SOCKET (or INV008_MYSQL_HOST/PORT) to a throwaway server.\n"
        . "NOTHING WAS MEASURED. This is not a pass.\n");
    exit(3);
}

DB::connection('inv008_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('inv008_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$sqlMode = DB::connection('inv008')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;
$explicitDefaults = DB::connection('inv008')->selectOne("SHOW VARIABLES LIKE 'explicit_defaults_for_timestamp'");

echo "server            : {$version}\n";
echo "database          : {$database}  (created by this script, dropped at the end)\n";
echo "socket            : " . ($socket ?: '(none -- TCP)') . "\n";
echo "sql_mode          : {$sqlMode}\n";
echo "strict?           : " . (str_contains($sqlMode, 'STRICT_TRANS_TABLES') ? 'YES' : 'no -- this is the production setting') . "\n";
echo "explicit_defaults : " . ($explicitDefaults->Value ?? '?') . "\n";
echo str_repeat('-', 92) . "\n";

$check(! str_contains($sqlMode, 'STRICT_TRANS_TABLES'),
    'the `inv008` connection is NOT strict, which is what config/database.php ships for mysql',
    "sql_mode is {$sqlMode}");

$check(DB::connection()->getDriverName() === 'mysql',
    'the default connection resolves to MySQL, so the migrations under test run against it',
    'driver is ' . DB::connection()->getDriverName());

$migrations = [
    OrderShipmentSchema::SHIPMENTS => __DIR__ . '/../../../../database/migrations/2026_12_05_000100_create_order_shipments_table.php',
    OrderShipmentSchema::LINES => __DIR__ . '/../../../../database/migrations/2026_12_05_000200_create_order_shipment_lines_table.php',
];

foreach ($migrations as $table => $path) {
    $check(is_file($path), "the `{$table}` migration is on disk and discoverable by name", $path);
}

// -------------------------------------------------------------------------------------------------
// [1] FRESH INSTALLATION
// -------------------------------------------------------------------------------------------------

echo "\n[1] FRESH INSTALLATION -- each migration's own up() against an empty database\n";

$loaded = [];

foreach ($migrations as $table => $path) {
    $loaded[$table] = require $path;

    try {
        $loaded[$table]->up();
        $ok("`{$table}`: up() completed, and its own post-create assertCompatible() raised nothing");
    } catch (\Throwable $e) {
        $bad("`{$table}`: up() threw", $e->getMessage());
    }

    $check(Schema::hasTable($table), "`{$table}` exists, built by the migration rather than by this script");

    $liveDdl = trim((string) (((array) DB::selectOne("SHOW CREATE TABLE `{$table}`"))['Create Table'] ?? ''));

    /*
     * BYTE-IDENTICAL, NOT "COMPATIBLE". The guard's own comparison is structural and normalises away
     * server-version quirks, which is right for judging a LIVE table and wrong for judging whether
     * the constant is a MEASUREMENT. If it were a hand transcription of the migration, every other
     * check in this file would be comparing the migration against itself.
     */
    $expectedDdl = trim(OrderShipmentSchema::render($table, 'utf8mb4', 'utf8mb4_unicode_ci'));

    $check($liveDdl === $expectedDdl,
        "the live SHOW CREATE TABLE of `{$table}` is BYTE-IDENTICAL to OrderShipmentSchema, so that "
        . 'constant is a measurement of this server and not a transcription of the migration',
        $liveDdl === $expectedDdl ? '' : "live:\n{$liveDdl}\n\nexpected:\n{$expectedDdl}");

    $differences = OrderShipmentSchema::differences($table);

    $check($differences === [],
        "the guard finds no disagreement between the live `{$table}` and the measured structure",
        implode(' | ', $differences));
}

// -------------------------------------------------------------------------------------------------
// [2] NO TIMESTAMP ACQUIRED AN `ON UPDATE`
// -------------------------------------------------------------------------------------------------

echo "\n[2] No stamp column carries an implicit ON UPDATE -- as a column fact and as behaviour\n";

foreach (['dispatched_at', 'delivered_at', 'cancelled_at', 'created_at', 'updated_at'] as $stamp) {
    $column = DB::selectOne(
        'SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$database, OrderShipmentSchema::SHIPMENTS, $stamp]
    );

    $check($column !== null && stripos((string) $column->EXTRA, 'on update') === false,
        "`order_shipments`.`{$stamp}` carries NO `on update` clause, so an unrelated UPDATE cannot "
        . 'rewrite when a parcel moved',
        $column ? "EXTRA is '{$column->EXTRA}' -- explicit_defaults_for_timestamp is probably OFF on "
            . 'this server; turn it ON rather than changing the column' : 'column missing');

    $check($column !== null && $column->IS_NULLABLE === 'YES',
        "`{$stamp}` is NULLABLE, because a parcel that has not been dispatched has no dispatch time "
        . 'and the zero date is not the same fact',
        $column ? "IS_NULLABLE is {$column->IS_NULLABLE}" : 'column missing');
}

DB::table(OrderShipmentSchema::SHIPMENTS)->insert([
    'store_id' => $STORE,
    'order_id' => 9100,
    'reference' => 'STAMP-1',
    'carrier' => 'before',
    'state' => 'dispatched',
    'dispatched_at' => '2026-12-01 09:00:00',
    'created_at' => '2026-12-01 09:00:00',
    'updated_at' => '2026-12-01 09:00:00',
]);

DB::table(OrderShipmentSchema::SHIPMENTS)->where('reference', 'STAMP-1')->update(['carrier' => 'after']);

$afterUpdate = DB::table(OrderShipmentSchema::SHIPMENTS)->where('reference', 'STAMP-1')->value('dispatched_at');

$check((string) $afterUpdate === '2026-12-01 09:00:00',
    'updating an unrelated column left `dispatched_at` exactly as recorded -- DRIVEN, not inferred '
    . 'from the column definition alone',
    'dispatched_at is now ' . var_export($afterUpdate, true));

DB::table(OrderShipmentSchema::SHIPMENTS)->where('reference', 'STAMP-1')->delete();

// -------------------------------------------------------------------------------------------------
// [3] `quantity` IS UNSIGNED -- THE ONE COLUMN FACT SQLITE CANNOT SHOW
// -------------------------------------------------------------------------------------------------

echo "\n[3] quantity is UNSIGNED: a negative unit count cannot be stored\n";

$quantity = DB::selectOne(
    'SELECT COLUMN_TYPE FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
    [$database, OrderShipmentSchema::LINES, 'quantity']
);

$check($quantity !== null && stripos((string) $quantity->COLUMN_TYPE, 'unsigned') !== false,
    '`order_shipment_lines`.`quantity` is UNSIGNED -- a negative quantity is the one shape that '
    . 'would ADD headroom to the over-ship bound, because SUM(quantity) would fall and units '
    . 'already gone would be offered again',
    $quantity ? "COLUMN_TYPE is {$quantity->COLUMN_TYPE}" : 'column missing');

$variant = DB::selectOne(
    'SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
    [$database, OrderShipmentSchema::LINES, 'variant_id']
);

$check($variant !== null && $variant->IS_NULLABLE === 'NO' && (string) $variant->COLUMN_DEFAULT === '0',
    '`variant_id` is NOT NULL DEFAULT 0, so `IS NULL` and `= 0` are not two spellings of "no '
    . 'variant" -- a nullable column would split one line into two in every GROUP BY',
    $variant ? "IS_NULLABLE={$variant->IS_NULLABLE} DEFAULT=" . var_export($variant->COLUMN_DEFAULT, true) : 'column missing');

$lineRow = [
    'shipment_id' => 9999,
    'store_id' => $STORE,
    'order_id' => 9100,
    'line_key' => 'neg',
    'product_id' => 1,
    'variant_id' => 0,
    'quantity' => -1,
    'created_at' => '2026-12-01 09:00:00',
    'updated_at' => '2026-12-01 09:00:00',
];

$attempt = function (callable $write): ?string {
    try {
        $write();

        return null;
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
};

$strictRefusal = $attempt(static function () use ($lineRow) {
    DB::connection('inv008_strict')->table(OrderShipmentSchema::LINES)->insert($lineRow);
});

$check($strictRefusal !== null,
    'the STRICT connection REFUSES a negative quantity at the engine',
    'nothing was thrown; the row went in');

$looseRefusal = $attempt(static function () use ($lineRow) {
    DB::connection('inv008')->table(OrderShipmentSchema::LINES)->insert(array_merge($lineRow, ['line_key' => 'neg2']));
});

$stored = DB::table(OrderShipmentSchema::LINES)->where('line_key', 'neg2')->value('quantity');

/*
 * THE PRODUCTION-SHAPED CONNECTION IS THE INTERESTING ONE AND THE ANSWER IS STATED RATHER THAN
 * ASSUMED: whichever way it goes, no NEGATIVE value is in the column. If it refused, the engine is
 * the control; if it coerced to 0, the value is harmless to the bound (0 adds no headroom) and
 * `OrderShipments::record()`'s own `filter_var(..., FILTER_VALIDATE_INT) <= 0` refusal is what keeps
 * a zero-unit line out in the first place. What must never be true is a stored -1.
 */
$check($looseRefusal !== null || (int) $stored >= 0,
    'the production-shaped NON-STRICT connection stores no negative quantity either'
    . ($looseRefusal !== null ? ' (it refused)' : ' (it coerced to ' . var_export($stored, true) . ')'),
    'stored ' . var_export($stored, true));

DB::table(OrderShipmentSchema::LINES)->whereIn('line_key', ['neg', 'neg2'])->delete();

// -------------------------------------------------------------------------------------------------
// [4] THE GUARDS ARE NOT VACUOUS
// -------------------------------------------------------------------------------------------------

echo "\n[4] The guards are not vacuous: each unique key is dropped and must be named\n";

foreach ([
    OrderShipmentSchema::SHIPMENTS => 'order_shipments_store_reference_unique',
    OrderShipmentSchema::LINES => 'order_shipment_lines_line_unique',
] as $table => $key) {
    DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$key}`");

    $mangled = OrderShipmentSchema::differences($table);

    $check($mangled !== [],
        "the guard reports `{$table}` once `{$key}` is gone, so [1]'s agreement is a real comparison");

    $check(stripos(implode(' | ', $mangled), $key) !== false,
        "the guard NAMES `{$key}`, so an operator is told which object is missing",
        implode(' | ', $mangled));

    $threw = null;

    try {
        $table === OrderShipmentSchema::SHIPMENTS
            ? OrderShipmentSchema::assertShipmentsCompatible()
            : OrderShipmentSchema::assertLinesCompatible();
    } catch (\Throwable $e) {
        $threw = $e;
    }

    $check($threw !== null, "assertCompatible() THROWS for `{$table}` rather than returning");

    $check($threw !== null && stripos($threw->getMessage(), 'INTEGRITY GUARANTEE') !== false,
        'the refusal says a unique key is an INTEGRITY GUARANTEE and not an optimisation, so nobody '
        . 'reads the remedy as "add it later"',
        $threw ? substr($threw->getMessage(), 0, 400) : 'nothing thrown');

    $columns = $table === OrderShipmentSchema::SHIPMENTS ? '`store_id`,`reference`' : '`shipment_id`,`line_key`';
    DB::statement("ALTER TABLE `{$table}` ADD UNIQUE KEY `{$key}` ({$columns})");

    $check(OrderShipmentSchema::differences($table) === [],
        "`{$table}` is restored, so the checks below measure the real structure",
        implode(' | ', OrderShipmentSchema::differences($table)));
}

// -------------------------------------------------------------------------------------------------
// [5] RE-RUNNING up() IS A NO-OP THROUGH THE GUARD
// -------------------------------------------------------------------------------------------------

echo "\n[5] Running up() again goes through the guard instead of returning on the name alone\n";

foreach ($migrations as $table => $path) {
    try {
        $loaded[$table]->up();
        $ok("`{$table}`: a second up() completed without touching the table");
    } catch (\Throwable $e) {
        $bad("`{$table}`: a second up() threw against the table it had just built", $e->getMessage());
    }
}

// -------------------------------------------------------------------------------------------------
// [6] ROLLBACK SAFETY
// -------------------------------------------------------------------------------------------------

echo "\n[6] down() destroys nothing -- the rows exist in no other table\n";

DB::table(OrderShipmentSchema::SHIPMENTS)->insert([
    'id' => 5001, 'store_id' => $STORE, 'order_id' => 9200, 'reference' => 'KEEP-1',
    'state' => 'dispatched', 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
]);
DB::table(OrderShipmentSchema::LINES)->insert([
    'shipment_id' => 5001, 'store_id' => $STORE, 'order_id' => 9200, 'line_key' => '0',
    'product_id' => 1, 'variant_id' => 0, 'quantity' => 2,
    'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
]);

foreach ($migrations as $table => $path) {
    $loaded[$table]->down();
}

$check(Schema::hasTable(OrderShipmentSchema::SHIPMENTS) && Schema::hasTable(OrderShipmentSchema::LINES),
    'both tables still exist after both down()s -- each is a DOCUMENTED NO-OP, because dropping the '
    . 'child alone would hand back headroom for units already shipped and dropping the parent would '
    . 'destroy a merchant\'s own record of which parcels left');

$check((int) DB::table(OrderShipmentSchema::SHIPMENTS)->where('id', 5001)->count() === 1
    && (int) DB::table(OrderShipmentSchema::LINES)->where('shipment_id', 5001)->count() === 1,
    'and every row survived the rollback');

DB::table(OrderShipmentSchema::LINES)->where('shipment_id', 5001)->delete();
DB::table(OrderShipmentSchema::SHIPMENTS)->where('id', 5001)->delete();

// -------------------------------------------------------------------------------------------------
// [7] THE UNIQUE KEYS ARE ENGINE GUARANTEES
// -------------------------------------------------------------------------------------------------

echo "\n[7] The unique keys refuse at the engine, on the non-strict connection too\n";

DB::table(OrderShipmentSchema::SHIPMENTS)->insert([
    'id' => 5100, 'store_id' => $STORE, 'order_id' => 9300, 'reference' => 'WAYBILL-7',
    'state' => 'draft', 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
]);

$sameStore = $attempt(static function () use ($STORE) {
    DB::connection('inv008')->table(OrderShipmentSchema::SHIPMENTS)->insert([
        'id' => 5101, 'store_id' => $STORE, 'order_id' => 9301, 'reference' => 'WAYBILL-7',
        'state' => 'draft', 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
    ]);
});

$check($sameStore !== null,
    'a second parcel with the SAME reference in the SAME store is refused by the engine');

$otherStore = $attempt(static function () use ($OTHER_STORE) {
    DB::connection('inv008')->table(OrderShipmentSchema::SHIPMENTS)->insert([
        'id' => 5102, 'store_id' => $OTHER_STORE, 'order_id' => 9302, 'reference' => 'WAYBILL-7',
        'state' => 'draft', 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
    ]);
});

$check($otherStore === null,
    'and ANOTHER STORE may use the same reference -- the key is on (store_id, reference), so one '
    . 'merchant\'s waybill number cannot refuse another merchant\'s',
    (string) $otherStore);

DB::table(OrderShipmentSchema::LINES)->insert([
    'shipment_id' => 5100, 'store_id' => $STORE, 'order_id' => 9300, 'line_key' => '0',
    'product_id' => 1, 'variant_id' => 0, 'quantity' => 1,
    'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
]);

$sameLine = $attempt(static function () use ($STORE) {
    DB::connection('inv008')->table(OrderShipmentSchema::LINES)->insert([
        'shipment_id' => 5100, 'store_id' => $STORE, 'order_id' => 9300, 'line_key' => '0',
        'product_id' => 1, 'variant_id' => 0, 'quantity' => 1,
        'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
    ]);
});

$check($sameLine !== null,
    'ONE PARCEL CANNOT HOLD THE SAME LINE TWICE -- without this a parcel\'s stored quantity could '
    . 'exceed the bound the engine checked, and units already gone would be offered again');

// -------------------------------------------------------------------------------------------------
// [8] `line_key` IS A STRING COLUMN
// -------------------------------------------------------------------------------------------------

echo "\n[8] line_key keeps three JSON keys apart that an integer column would collapse\n";

foreach (['00', 'sku-7'] as $i => $key) {
    DB::table(OrderShipmentSchema::LINES)->insert([
        'shipment_id' => 5100, 'store_id' => $STORE, 'order_id' => 9300, 'line_key' => $key,
        'product_id' => 2 + $i, 'variant_id' => 0, 'quantity' => 1,
        'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
    ]);
}

$keys = DB::table(OrderShipmentSchema::LINES)->where('shipment_id', 5100)->orderBy('id')->pluck('line_key')->all();

$check($keys === ['0', '00', 'sku-7'],
    "`'0'`, `'00'` and `'sku-7'` are three distinct lines of one parcel -- `json_decode(\$json, true)` "
    . 'gives string keys, and an integer column would coerce all three to 0 and then REFUSE two '
    . 'legitimate lines on the unique key',
    implode(', ', array_map('var_export', $keys, array_fill(0, count($keys), true))));

DB::table(OrderShipmentSchema::LINES)->where('shipment_id', 5100)->delete();
DB::table(OrderShipmentSchema::SHIPMENTS)->whereIn('id', [5100, 5102])->delete();

// -------------------------------------------------------------------------------------------------
// [9] THE OVER-SHIP BOUND UNDER A REAL RACE
// -------------------------------------------------------------------------------------------------

echo "\n[9] THE OVER-SHIP BOUND UNDER A REAL RACE -- two connections, two processes, one order row\n";

/*
 * A MINIMAL `orders` TABLE, and only the five columns `OrderShipments::orderRow()` selects. The
 * subject here is the shipment tables and the lock; building 162 tables would measure a migration
 * run instead. The columns are the ones the service names, so a rename there breaks this script
 * rather than letting it pass against a table the service cannot read.
 */
DB::statement('CREATE TABLE `orders` (
  `id` bigint(20) unsigned NOT NULL,
  `store_id` bigint(20) unsigned NOT NULL,
  `product_json` longtext DEFAULT NULL,
  `delivered_status` varchar(32) DEFAULT NULL,
  `product_order_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

$seedOrder = function (int $qty) use ($STORE, $RACE_ORDER) {
    DB::table(OrderShipmentSchema::LINES)->where('order_id', $RACE_ORDER)->delete();
    DB::table(OrderShipmentSchema::SHIPMENTS)->where('order_id', $RACE_ORDER)->delete();
    DB::table('orders')->where('id', $RACE_ORDER)->delete();
    DB::table('orders')->insert([
        'id' => $RACE_ORDER,
        'store_id' => $STORE,
        'product_json' => json_encode([[
            'product_id' => 501, 'variant_id' => 0, 'name' => 'Raced line', 'quantity' => $qty,
        ]]),
        'delivered_status' => '4',
        'product_order_id' => null,
    ]);
};

$childEnvironment = static function (int $units): array {
    $environment = [
        'INV008_RACE_CHILD' => '1',
        'INV008_RACE_UNITS' => (string) $units,
        'INV008_RACE_LINE' => '0',
    ];

    foreach (['DATABASE', 'SOCKET', 'HOST', 'PORT', 'USERNAME', 'PASSWORD'] as $name) {
        $value = getenv('INV008_MYSQL_' . $name);

        if ($value !== false) {
            $environment['INV008_MYSQL_' . $name] = $value;
        }
    }

    return $environment;
};

$runChild = function (int $units) use ($childEnvironment): array {
    $process = proc_open(
        [PHP_BINARY, __FILE__],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__, 4),
        $childEnvironment($units) + ['PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'HOME' => getenv('HOME') ?: '/root']
    );

    return [$process, $pipes];
};

$shippedUnits = fn () => (int) DB::table(OrderShipmentSchema::LINES)
    ->join(OrderShipmentSchema::SHIPMENTS . ' as s', 's.id', '=', OrderShipmentSchema::LINES . '.shipment_id')
    ->where(OrderShipmentSchema::LINES . '.order_id', $RACE_ORDER)
    ->where('s.state', '<>', 'cancelled')
    ->sum(OrderShipmentSchema::LINES . '.quantity');

$service = new OrderShipments();

// --- POSITIVE CONTROL. The child can ship when nobody holds the row, so every refusal below is
//     attributable to the race rather than to a child that cannot ship anything at all.
$seedOrder(3);

[$process, $pipes] = $runChild(3);
$control = json_decode(stream_get_contents($pipes[1]) ?: '{}', true);
$controlErrors = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($process);

$check(($control['outcome'] ?? null) === OrderShipments::RECORDED,
    'POSITIVE CONTROL: with nobody holding the order row, the child process records 3 of 3 units '
    . 'through the real service',
    'child said ' . json_encode($control) . ' ' . substr((string) $controlErrors, 0, 300));

$check($shippedUnits() === 3, 'and the recorded units are 3', 'recorded ' . $shippedUnits());

// --- THE RACE ITSELF.
$seedOrder(3);

/*
 * THE PARENT'S OUTER TRANSACTION IS WHAT HOLDS THE LOCK PAST `record()`. Laravel nests, so the
 * service's own `beginTransaction`/`commit` move to level 2 and back to level 1 -- a SAVEPOINT
 * release, not an engine COMMIT. So the parent's 3 units are written and INVISIBLE to the child,
 * and the order row stays locked, which is exactly the window a stale read would live in.
 */
DB::beginTransaction();
$parent = $service->record($STORE, $RACE_ORDER, ['lines' => ['0' => 3], 'carrier' => 'parent']);

$check(($parent['outcome'] ?? null) === OrderShipments::RECORDED,
    'the parent records 3 of 3 units inside a transaction it has NOT committed',
    'parent said ' . json_encode($parent['outcome'] ?? null));

[$process, $pipes] = $runChild(3);

// The child is now blocked on `lockForUpdate()`. Give it time to reach the lock, then commit.
usleep(1500000);
DB::commit();

$childSaid = json_decode(stream_get_contents($pipes[1]) ?: '{}', true);
$childErrors = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($process);

$check(($childSaid['outcome'] ?? null) === OrderShipments::REFUSED_EXCEEDS_REMAINING,
    'THE RACE IS LOST BY THE SECOND PRINCIPAL AND IT IS REFUSED: it blocked on the order-row lock, '
    . 're-read the remaining units inside its OWN lock after the parent committed, and answered '
    . 'REFUSED_EXCEEDS_REMAINING -- an unlocked implementation would have computed "3 remaining" '
    . 'from before the parent\'s insert and shipped 6 of 3',
    'child said ' . json_encode($childSaid) . ' ' . substr((string) $childErrors, 0, 300));

$check($shippedUnits() === 3,
    '[10] AND THE INVARIANT HOLDS: exactly 3 units are recorded against a 3-unit order, which is '
    . 'the property the refusal exists to produce',
    'recorded ' . $shippedUnits());

// --- THE PARTIAL CASE: a child asking for the units that really ARE left is ACCEPTED, so the lock
//     serialises rather than simply refusing whatever arrives second.
$seedOrder(3);

DB::beginTransaction();
$parentTwo = $service->record($STORE, $RACE_ORDER, ['lines' => ['0' => 2], 'carrier' => 'parent-2']);

$check(($parentTwo['outcome'] ?? null) === OrderShipments::RECORDED,
    'the parent records 2 of 3 units and holds the row again',
    'parent said ' . json_encode($parentTwo['outcome'] ?? null));

[$process, $pipes] = $runChild(1);
usleep(1500000);
DB::commit();

$partial = json_decode(stream_get_contents($pipes[1]) ?: '{}', true);
$partialErrors = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($process);

$check(($partial['outcome'] ?? null) === OrderShipments::RECORDED,
    'a child asking for the 1 unit that really is left is ACCEPTED after the lock clears, so the '
    . 'bound serialises partial fulfilment instead of refusing whatever arrives second',
    'child said ' . json_encode($partial) . ' ' . substr((string) $partialErrors, 0, 300));

$check($shippedUnits() === 3,
    'and the two parcels together hold exactly the 3 units the order has',
    'recorded ' . $shippedUnits());

// --- AND THE OVER-SHIP ATTEMPT THAT ARRIVES AFTER EVERYTHING IS SHIPPED.
[$process, $pipes] = $runChild(1);
$afterwards = json_decode(stream_get_contents($pipes[1]) ?: '{}', true);
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($process);

$check(($afterwards['outcome'] ?? null) === OrderShipments::REFUSED_EXCEEDS_REMAINING,
    'a third principal arriving when nothing is left is refused with the same reason, in a separate '
    . 'process with its own connection and no lock contention at all',
    'child said ' . json_encode($afterwards));

$check($shippedUnits() === 3, 'and nothing was added', 'recorded ' . $shippedUnits());

// -------------------------------------------------------------------------------------------------
// TEARDOWN
// -------------------------------------------------------------------------------------------------

DB::connection('inv008_root')->statement("DROP DATABASE IF EXISTS `{$database}`");

echo "\n" . str_repeat('=', 92) . "\n";
echo "{$checks} checks, " . count($failures) . " failed\n";
echo "throwaway database `{$database}` dropped\n";

if ($failures !== []) {
    echo "\nFAILURES:\n";
    foreach ($failures as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}

echo "\nINV-008: both migrations install, re-run and roll back safely; the unique keys are engine\n";
echo "guarantees; `quantity` is unsigned; and the over-ship bound holds against two real processes\n";
echo "racing one order row on {$version}. NO PRODUCTION DATABASE WAS TOUCHED.\n";
exit(0);
