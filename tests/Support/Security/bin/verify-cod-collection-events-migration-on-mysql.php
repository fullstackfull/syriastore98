<?php

/**
 * `P04-COD-01` / `GAP-1409` — THE COD COLLECTION-EVENT MIGRATION, AGAINST A REAL MySQL.
 *
 * The owner authorised, on 2026-12-04: *"Development and test preparation of the COD
 * collection-evidence table and surface is authorized. No production execution is authorized."*
 * This script runs the migration inside a throwaway database that it creates and drops. It touches
 * no development or production server and promotes nothing.
 *
 * WHY THIS IS A SCRIPT AND NOT A PHPUNIT TEST. The suite runs on SQLite `:memory:` and
 * `tests/Support/TestDatabaseGuard.php` aborts any PHPUnit run whose connection is not sqlite,
 * because `RefreshDatabase` would `migrate:fresh` and drop every table in the target database. A
 * test needing MySQL would have to SKIP where there is none, and `.github/known-test-outcomes.json`
 * declares the exact skip set, so a conditionally-skipped test would turn the known-outcome gate
 * red. Same convention as `verify-sec13-migration-on-mysql.php`.
 *
 * WHAT IT ESTABLISHES BY EXECUTION, each one invisible to the suite:
 *
 *   1. FRESH INSTALLATION — the migration's own `up()` builds a table whose `SHOW CREATE TABLE` is
 *      BYTE-IDENTICAL to `CodCollectionEventSchema::MEASURED`. That constant is the authority the
 *      guard compares against, so if it were a transcription of the migration rather than a
 *      measurement, every other check here would be circular.
 *   2. `collected_at` CARRIES NO `ON UPDATE`. It is the first `timestamp NOT NULL` column with no
 *      explicit default, and a server with `explicit_defaults_for_timestamp` OFF promotes exactly
 *      that column to `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP` — so any later UPDATE
 *      of the row would rewrite the time the cash changed hands, in the one field reconciliation
 *      keys on, with no error anywhere. Asserted as a column fact AND driven: a real UPDATE of an
 *      unrelated column must leave `collected_at` alone.
 *   3. THE GUARD REFUSES A MANGLED TABLE. The column is altered to acquire that very `ON UPDATE`
 *      and `CodCollectionEventSchema::assertCompatible()` must throw, naming it. Without this the
 *      guard could be vacuous and checks 1 and 2 would still pass.
 *   4. UPGRADE COMPATIBILITY — running `up()` again against the table it just built is a no-op that
 *      goes through the guard rather than returning on the name alone.
 *   5. ROLLBACK SAFETY — `down()` leaves the table and its rows intact. Dropping it would destroy
 *      cash-collection evidence AND re-close the gate, so `mechanismIsAvailable()` would answer
 *      false again and every COD merchant's wallet credit would be held once more with no
 *      in-product way to release it: `GAP-1409` reappearing from a routine `migrate:rollback`.
 *   6. THE REPLAY GUARD IS AN ENGINE GUARANTEE. A second row for the same `order_id` is refused by
 *      the unique key, on the NON-STRICT connection too — which matters because `strict => false`
 *      is what `config/database.php` ships and it coerces rather than refusing in many other
 *      places. This is the owner ruling's *"prevent replay, duplicate collection"*.
 *   7. CROSS-TENANT ATTRIBUTION IS REFUSED AT THE ENGINE AS WELL. The unique key is on `order_id`
 *      alone, not on `(store_id, order_id)`, so a second store cannot write an event against the
 *      same order under its own `store_id`. A pair would have admitted exactly that row.
 *   8. THE ATTRIBUTION COLUMNS ARE `NOT NULL`, AND THAT STOPS ONE INSERT SHAPE OF FOUR. Measured,
 *      after this section was first written expecting the opposite: a SINGLE-row insert naming
 *      NULL is refused (error 1048) even on the non-strict connection, while OMITTING the
 *      columns, a MULTI-row insert naming NULL, and `INSERT ... SELECT NULL` are all ACCEPTED and
 *      coerced to `0` and `''`. The three that get through are the BULK shapes, i.e. exactly what
 *      a future COD-statement importer would write. So `CodCollectionService::rejectionReason()`
 *      refusing an event that names no recorder is the load-bearing control, and the schema is a
 *      second line over one shape — stated this way round because a reader who believed the
 *      column closed the question would have had no reason to keep the rule.
 *   9. THE MONEY SCALE. `decimal(15,2)` round-trips 2500000.49 exactly, and a third decimal place
 *      is rounded by the engine rather than stored — which is why
 *      `PaymentVerificationService::codMayBeSettled()` compares with a 0.005 tolerance.
 *
 * HOW TO RUN. Point it at any throwaway MySQL you control:
 *
 *   CODEV_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   CODEV_MYSQL_DATABASE=codev_verify \
 *   CODEV_MYSQL_USERNAME=root CODEV_MYSQL_PASSWORD= \
 *   php tests/Support/Security/bin/verify-cod-collection-events-migration-on-mysql.php
 *
 * MariaDB's `root` often authenticates by unix socket, so the socket form is the one that works
 * where the CLI does and PDO over 127.0.0.1 answers "Access denied" — a failure that reads like a
 * permissions problem and is not.
 *
 * NEVER POINT IT AT THE DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and DROP
 * DATABASE, and refuses to run against a database whose name contains neither 'codev' nor 'verify'.
 *
 * Exit codes: 0 every assertion held · 1 an assertion failed · 2 refused on the database name ·
 * 3 no MySQL reachable (nothing was measured — this is NOT a pass).
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\CodCollectionService;
use App\Support\Database\CodCollectionEventSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$failures = [];
$checks = 0;

function ok(string $what): void
{
    global $checks;
    $checks++;
    echo "  PASS  {$what}\n";
}

function bad(string $what, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    $failures[] = $what . ($detail !== '' ? " -- {$detail}" : '');
    echo "  FAIL  {$what}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
}

function check(bool $condition, string $what, string $detail = ''): void
{
    $condition ? ok($what) : bad($what, $detail);
}

// ---------------------------------------------------------------------------------------
// PRECONDITIONS
// ---------------------------------------------------------------------------------------

$database = getenv('CODEV_MYSQL_DATABASE') ?: 'codev_verify';

if (! str_contains($database, 'codev') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'codev' nor 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

$socket = getenv('CODEV_MYSQL_SOCKET') ?: '';
$host = getenv('CODEV_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('CODEV_MYSQL_PORT') ?: '3306';
$username = getenv('CODEV_MYSQL_USERNAME') ?: 'root';
$password = getenv('CODEV_MYSQL_PASSWORD');
$password = $password === false ? '' : $password;

$base = [
    'driver' => 'mysql',
    'url' => null,
    'host' => $host,
    'port' => $port,
    'unix_socket' => $socket,
    'database' => $database,
    'username' => $username,
    'password' => $password,
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'prefix_indexes' => true,
    'engine' => null,
];

config([
    // PRODUCTION'S SETTING. config/database.php ships `'strict' => false` for mysql, and several of
    // the checks below exist precisely because that connection coerces where a strict one refuses.
    'database.connections.codev' => array_merge($base, ['strict' => false]),
    'database.connections.codev_strict' => array_merge($base, ['strict' => true]),
    'database.connections.codev_root' => array_merge($base, ['database' => null, 'strict' => false]),
]);

echo "P04-COD-01 / GAP-1409 -- THE COD COLLECTION-EVENT MIGRATION, ON A REAL MySQL\n";
echo str_repeat('=', 90) . "\n";

try {
    $version = DB::connection('codev_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nPRECONDITION NOT MET: could not reach MySQL: " . $e->getMessage() . "\n"
        . "Set CODEV_MYSQL_SOCKET (or CODEV_MYSQL_HOST/PORT) to a throwaway server.\n"
        . "NOTHING WAS MEASURED. This is not a pass.\n");
    exit(3);
}

DB::connection('codev_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('codev_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$sqlMode = DB::connection('codev')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;
$explicitDefaults = DB::connection('codev')->selectOne(
    "SHOW VARIABLES LIKE 'explicit_defaults_for_timestamp'"
);

echo "server            : {$version}\n";
echo "database          : {$database}  (created by this script, dropped at the end)\n";
echo "sql_mode          : {$sqlMode}\n";
echo "strict?           : " . (str_contains($sqlMode, 'STRICT_TRANS_TABLES') ? 'YES' : 'no -- this is the production setting') . "\n";
echo "explicit_defaults : " . ($explicitDefaults->Value ?? '?') . "\n";
echo str_repeat('-', 90) . "\n";

check(! str_contains($sqlMode, 'STRICT_TRANS_TABLES'),
    "the `codev` connection is NOT strict, which is what config/database.php ships for mysql",
    "sql_mode is {$sqlMode}");

$previousDefault = config('database.default');
config(['database.default' => 'codev']);
DB::setDefaultConnection('codev');
Schema::clearResolvedInstances();
DB::clearResolvedInstances();
app()->forgetInstance('db.schema');

check(DB::connection()->getDriverName() === 'mysql',
    'the default connection resolves to MySQL, so the migration under test runs against it',
    'driver is ' . DB::connection()->getDriverName());

$migrationPath = __DIR__ . '/../../../../database/migrations/'
    . '2026_12_04_000100_create_cod_collection_events_table.php';

check(is_file($migrationPath), 'the migration is on disk and discoverable by name', $migrationPath);

// ---------------------------------------------------------------------------------------
// [1] FRESH INSTALLATION
// ---------------------------------------------------------------------------------------

echo "\n[1] FRESH INSTALLATION -- the migration's own up() against an empty database\n";

$migration = require $migrationPath;

try {
    $migration->up();
    ok('up() completed, and its own post-create assertCompatible() raised nothing');
} catch (\Throwable $e) {
    bad('up() threw', $e->getMessage());
}

check(Schema::hasTable(CodCollectionService::TABLE),
    '`cod_collection_events` exists, built by the migration rather than by this script');

$liveDdl = trim((string) (((array) DB::selectOne('SHOW CREATE TABLE `cod_collection_events`'))['Create Table'] ?? ''));

/*
 * BYTE-IDENTICAL, NOT "COMPATIBLE". The guard's own comparison is structural and normalises away
 * server-version quirks, which is right for judging a live table -- and wrong for judging whether
 * MEASURED is a MEASUREMENT. If that constant were a hand transcription of the migration, every
 * other check in this file would be comparing the migration against itself.
 */
$expectedDdl = CodCollectionEventSchema::render('utf8mb4', 'utf8mb4_unicode_ci');

check($liveDdl === trim($expectedDdl),
    'the live SHOW CREATE TABLE is BYTE-IDENTICAL to CodCollectionEventSchema::MEASURED, so that '
    . 'constant is a measurement of this server and not a transcription of the migration',
    $liveDdl === trim($expectedDdl) ? '' : "live:\n{$liveDdl}\n\nexpected:\n" . trim($expectedDdl));

check(CodCollectionEventSchema::differences() === [],
    'the guard finds no disagreement between the live table and the measured structure',
    implode(' | ', CodCollectionEventSchema::differences()));

// ---------------------------------------------------------------------------------------
// [2] `collected_at` CARRIES NO `ON UPDATE`
// ---------------------------------------------------------------------------------------

echo "\n[2] `collected_at` has no implicit ON UPDATE, as a column fact and as behaviour\n";

$collectedAt = DB::selectOne(
    "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = 'collected_at'",
    [$database, CodCollectionService::TABLE]
);

check($collectedAt !== null && strtolower((string) $collectedAt->COLUMN_TYPE) === 'timestamp',
    '`collected_at` really is a MySQL `timestamp`, which is what bounds it to 1970..2038 and is '
    . 'what CodCollectionService::COLLECTED_AT_EARLIEST/LATEST encode',
    $collectedAt ? "observed: {$collectedAt->COLUMN_TYPE}" : 'column missing');

check($collectedAt !== null && stripos((string) $collectedAt->EXTRA, 'on update') === false,
    '`collected_at` carries NO `on update` clause, so an unrelated UPDATE cannot rewrite the time '
    . 'the cash changed hands',
    $collectedAt ? "EXTRA is '{$collectedAt->EXTRA}' -- explicit_defaults_for_timestamp is probably "
        . 'OFF on this server; turn it ON rather than changing the column' : 'column missing');

$row = [
    'order_id' => 4001,
    'store_id' => 11,
    'collector_type' => 'merchant',
    'collector_id' => 5,
    'amount' => 250.00,
    'collected_at' => '2026-12-01 09:00:00',
    'evidence' => 'cash receipt 4471',
    'recorded_by' => 5,
    'recorded_by_type' => 'user',
    'created_at' => '2026-12-04 10:00:00',
    'updated_at' => '2026-12-04 10:00:00',
];

DB::table(CodCollectionService::TABLE)->insert($row);

DB::table(CodCollectionService::TABLE)->where('order_id', 4001)->update(['evidence' => 'cash receipt 4471 (corrected)']);

$afterUpdate = DB::table(CodCollectionService::TABLE)->where('order_id', 4001)->value('collected_at');

check((string) $afterUpdate === '2026-12-01 09:00:00',
    'updating an unrelated column left `collected_at` exactly as recorded -- driven, not inferred '
    . 'from the column definition alone',
    'collected_at is now ' . var_export($afterUpdate, true));

// ---------------------------------------------------------------------------------------
// [3] THE GUARD REFUSES A MANGLED TABLE
// ---------------------------------------------------------------------------------------

echo "\n[3] The guard is not vacuous: the ON UPDATE it exists to catch is introduced and caught\n";

DB::statement('ALTER TABLE `cod_collection_events` MODIFY `collected_at` timestamp NOT NULL '
    . 'DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');

$mangled = CodCollectionEventSchema::differences();

check($mangled !== [],
    'the guard reports the mangled `collected_at`, so the agreement measured in [1] is a real '
    . 'comparison and not a vacuous one');

check(stripos(implode(' | ', $mangled), 'collected_at') !== false,
    'the guard names `collected_at` in its disagreement, so an operator is told which column',
    implode(' | ', $mangled));

$threw = null;

try {
    CodCollectionEventSchema::assertCompatible();
} catch (\Throwable $e) {
    $threw = $e;
}

check($threw !== null, 'assertCompatible() THROWS on the mangled table rather than returning');

check($threw !== null && stripos($threw->getMessage(), 'explicit_defaults_for_timestamp') !== false,
    'the refusal names the server setting that causes it, so the remedy is in the message rather '
    . 'than in a reader\'s memory',
    $threw ? substr($threw->getMessage(), 0, 300) : 'nothing thrown');

$stillThere = DB::table(CodCollectionService::TABLE)->count();

check($stillThere === 1,
    'the guard changed nothing: the row is still there after it refused',
    "row count is {$stillThere}");

// put it back, so the checks below run against the real structure
DB::statement('ALTER TABLE `cod_collection_events` MODIFY `collected_at` timestamp NOT NULL');

check(CodCollectionEventSchema::differences() === [],
    'the structure is restored, so the remaining checks measure the real table',
    implode(' | ', CodCollectionEventSchema::differences()));

// ---------------------------------------------------------------------------------------
// [4] UPGRADE COMPATIBILITY
// ---------------------------------------------------------------------------------------

echo "\n[4] UPGRADE COMPATIBILITY -- up() again is a no-op that goes through the guard\n";

try {
    $migration->up();
    ok('up() against the existing table completed without touching it');
} catch (\Throwable $e) {
    bad('up() threw on a second run', $e->getMessage());
}

check(DB::table(CodCollectionService::TABLE)->count() === 1,
    'the second up() preserved the existing row, so the early return is a no-op and not a rebuild');

// ---------------------------------------------------------------------------------------
// [5] ROLLBACK SAFETY
// ---------------------------------------------------------------------------------------

echo "\n[5] ROLLBACK SAFETY -- down() is a documented no-op\n";

$migration->down();

check(Schema::hasTable(CodCollectionService::TABLE),
    'down() left the table in place. Dropping it would destroy cash-collection evidence AND '
    . 're-close the gate, holding every COD merchant\'s wallet credit again with no in-product way '
    . 'to release it -- GAP-1409 from a routine migrate:rollback');

check(DB::table(CodCollectionService::TABLE)->count() === 1,
    'down() left the rows in place');

// ---------------------------------------------------------------------------------------
// [6] THE REPLAY GUARD IS AN ENGINE GUARANTEE
// ---------------------------------------------------------------------------------------

echo "\n[6] Replay and duplicate collection are refused by the unique key, on the NON-STRICT connection\n";

$duplicate = array_merge($row, ['amount' => 999.00, 'evidence' => 'a second receipt 9999']);
$duplicateRefused = false;

try {
    DB::table(CodCollectionService::TABLE)->insert($duplicate);
} catch (\Throwable $e) {
    $duplicateRefused = true;
}

check($duplicateRefused,
    'a second event for the same order_id is REFUSED by the engine, not coerced -- which is what '
    . 'CodCollectionService::record() catches and reports as a refusal rather than an HTTP 500');

check(DB::table(CodCollectionService::TABLE)->where('order_id', 4001)->count() === 1,
    'exactly one event survives for that order, so no second full settlement exists');

check((float) DB::table(CodCollectionService::TABLE)->where('order_id', 4001)->value('amount') === 250.00,
    'the surviving row is the FIRST one: the refused write changed nothing',
    'amount is ' . DB::table(CodCollectionService::TABLE)->where('order_id', 4001)->value('amount'));

// ---------------------------------------------------------------------------------------
// [7] CROSS-TENANT ATTRIBUTION
// ---------------------------------------------------------------------------------------

echo "\n[7] A second store cannot write an event against the same order\n";

$otherStore = array_merge($row, ['store_id' => 99, 'collector_id' => 7, 'recorded_by' => 7]);
$crossRefused = false;

try {
    DB::table(CodCollectionService::TABLE)->insert($otherStore);
} catch (\Throwable $e) {
    $crossRefused = true;
}

check($crossRefused,
    'the unique key is on `order_id` alone, so store 99 cannot record a collection against store '
    . "11's order. A unique key on (store_id, order_id) would have ADMITTED this row, and both "
    . 'readers key on the pair, so store 11 would never have seen it');

// ---------------------------------------------------------------------------------------
// [8] THE ATTRIBUTION COLUMNS, AND WHY THE SERVICE RULE IS STILL THE REAL DEFENCE
//
// THIS SECTION WAS WRITTEN EXPECTING THE WRONG ANSWER AND THE MEASUREMENT CORRECTED IT, WHICH
// IS WHY IT NOW DRIVES FOUR INSERT SHAPES INSTEAD OF ONE.
//
// The first version asserted that production's `strict => false` connection COERCES a NULL into
// a NOT NULL column, by analogy with what it does to an out-of-range `collected_at`
// (`verify-cod-collected-at-range-on-mysql` measures that one). It does not. Measured on
// 10.11.14-MariaDB with `sql_mode=NO_ENGINE_SUBSTITUTION`:
//
//     [A] explicit NULL, SINGLE-row INSERT   REFUSED, error 1048 "Column cannot be null"
//     [B] the columns OMITTED entirely       ACCEPTED, coerced to 0 and ''
//     [C] explicit NULL, MULTI-row INSERT    ACCEPTED, coerced to 0 and ''
//     [D] INSERT ... SELECT NULL             ACCEPTED, coerced to 0 and ''
//
// SO THE `NOT NULL` IS A REAL CONTROL OVER EXACTLY ONE SHAPE AND NO CONTROL AT ALL OVER THE
// OTHER THREE -- and the three it misses are the bulk ones. A future COD-statement importer
// (`DECISION-ID-REGISTER.md` section 04-D bullet 8, gated under `D-15`) is the one caller that
// would naturally write a multi-row insert or an `INSERT ... SELECT`, so the gap is precisely
// where the next writer will be. `CodCollectionService::rejectionReason()` refusing an event that
// names no recorder BEFORE any insert is therefore the load-bearing control, and
// `CodSettlementRule`'s own recorder check refuses a row that arrived some other way.
//
// GETTING THIS WRONG IN THE OTHER DIRECTION WOULD HAVE BEEN WORSE THAN A FAILING CHECK: a reader
// who believed "the column is NOT NULL, so an unattributed event cannot exist" would have had no
// reason to keep the service rule, and removing it would open [B], [C] and [D] at once.
// ---------------------------------------------------------------------------------------

echo "\n[8] recorded_by / recorded_by_type are NOT NULL -- which stops ONE insert shape of four\n";

foreach (['recorded_by', 'recorded_by_type'] as $column) {
    $meta = DB::selectOne(
        'SELECT IS_NULLABLE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$database, CodCollectionService::TABLE, $column]
    );

    check($meta !== null && strtoupper((string) $meta->IS_NULLABLE) === 'NO',
        "`{$column}` is NOT NULL",
        $meta ? "IS_NULLABLE is {$meta->IS_NULLABLE}" : 'column missing');
}

$accepted = static function (callable $run): bool {
    try {
        $run();

        return true;
    } catch (\Throwable $e) {
        return false;
    }
};

/* [A] A SINGLE-ROW INSERT NAMING NULL -- what `DB::table()->insert([$oneRow])` emits. */
check($accepted(static function () use ($row) {
        DB::connection('codev')->table(CodCollectionService::TABLE)->insert(array_merge($row, [
            'order_id' => 4002,
            'recorded_by' => null,
            'recorded_by_type' => null,
        ]));
    }) === false,
    'a SINGLE-row insert naming NULL is REFUSED even on the non-strict connection (error 1048), '
    . 'so the commonest write shape in this codebase -- `DB::table()->insert([$row])` -- cannot '
    . 'store a collection attributable to nobody',
    'it was accepted, so this engine coerces where 10.11.14-MariaDB refused: the service rule is '
    . 'then the ONLY control over every shape and must not be removed');

/* [B] THE COLUMNS OMITTED -- no NULL anywhere, so there is nothing for the constraint to reject. */
$omitted = $accepted(static function () {
    DB::connection('codev')->statement(
        'INSERT INTO `cod_collection_events`
            (`order_id`, `store_id`, `collector_type`, `collector_id`, `amount`, `collected_at`, `evidence`)
         VALUES (4003, 11, ?, 5, 250.00, ?, ?)',
        ['merchant', '2026-12-01 09:00:00', 'cash receipt 4473']
    );
});

check($omitted,
    'OMITTING both columns is ACCEPTED on the non-strict connection -- this is the gap, measured '
    . 'rather than assumed');

if ($omitted) {
    $landed = DB::table(CodCollectionService::TABLE)->where('order_id', 4003)->first();

    check((int) $landed->recorded_by === 0 && (string) $landed->recorded_by_type === '',
        'what landed is `0` and the empty string: a row the SCHEMA permits and the SERVICE refuses '
        . '-- CodSettlementRule reads both as "recorder unknown" and withholds the credit, so the '
        . 'fail-closed direction survives the gap',
        'recorded_by=' . var_export($landed->recorded_by, true)
        . ' recorded_by_type=' . var_export($landed->recorded_by_type, true));

    DB::table(CodCollectionService::TABLE)->where('order_id', 4003)->delete();
}

/* [C] A MULTI-ROW INSERT NAMING NULL -- what `insert([$a, $b])` emits, and what a bulk importer
       would. The same NULL the engine refused in [A] is coerced here. */
$multiRow = $accepted(static function () {
    DB::connection('codev')->statement(
        'INSERT INTO `cod_collection_events`
            (`order_id`, `store_id`, `collector_type`, `collector_id`, `amount`, `collected_at`,
             `evidence`, `recorded_by`, `recorded_by_type`)
         VALUES (4004, 11, ?, 5, 250.00, ?, ?, 5, ?), (4005, 11, ?, 5, 250.00, ?, ?, NULL, NULL)',
        ['merchant', '2026-12-01 09:00:00', 'cash receipt 4474', 'user',
         'merchant', '2026-12-01 09:00:00', 'cash receipt 4475']
    );
});

check($multiRow,
    'a MULTI-row insert naming the SAME NULL the engine refused in [A] is ACCEPTED. That is the '
    . 'finding: the constraint is not a property of the data, it is a property of the STATEMENT '
    . 'SHAPE -- and a bulk importer writes the shape that gets through');

if ($multiRow) {
    $bulk = DB::table(CodCollectionService::TABLE)->where('order_id', 4005)->first();

    check($bulk !== null && (int) $bulk->recorded_by === 0,
        'and the coerced row is there, naming nobody',
        $bulk ? 'recorded_by=' . var_export($bulk->recorded_by, true) : 'row missing');

    DB::table(CodCollectionService::TABLE)->whereIn('order_id', [4004, 4005])->delete();
}

/* [D] `INSERT ... SELECT` -- the other bulk shape, and the one a reconciliation import would use. */
$fromSelect = $accepted(static function () {
    DB::connection('codev')->statement(
        'INSERT INTO `cod_collection_events`
            (`order_id`, `store_id`, `collector_type`, `collector_id`, `amount`, `collected_at`,
             `evidence`, `recorded_by`, `recorded_by_type`)
         SELECT 4006, 11, ?, 5, 250.00, ?, ?, NULL, NULL',
        ['merchant', '2026-12-01 09:00:00', 'cash receipt 4476']
    );
});

check($fromSelect,
    'an `INSERT ... SELECT` naming NULL is ACCEPTED too, so BOTH bulk shapes get through');

if ($fromSelect) {
    DB::table(CodCollectionService::TABLE)->where('order_id', 4006)->delete();
}

/*
 * AND THE SERVICE REFUSES EVERY ONE OF THEM BEFORE ANY INSERT, which is the layer that is
 * engine-independent -- and the only layer that covers [B], [C] and [D].
 */
$service = app(CodCollectionService::class);

$completeEvent = static function (array $overrides = []): array {
    return array_merge([
        'collector_type' => 'merchant',
        'collector_id' => 5,
        'amount' => 250.00,
        'collected_at' => '2026-12-01 09:00:00',
        'evidence' => 'cash receipt 4471',
        'recorded_by' => 5,
        'recorded_by_type' => 'user',
    ], $overrides);
};

check($service->rejectionReason($completeEvent()) === null,
    'PREMISE: a complete event is accepted, so each refusal below is attributable to its own '
    . 'override rather than to a fixture the rule rejects for another reason',
    (string) $service->rejectionReason($completeEvent()));

foreach ([
    'a null recorder' => null,
    'a zero recorder' => 0,
    'the coerced empty string' => '',
    'a negative recorder' => -1,
    'a non-numeric recorder' => 'nobody',
] as $label => $recordedBy) {
    check($service->rejectionReason($completeEvent(['recorded_by' => $recordedBy])) !== null,
        "CodCollectionService::rejectionReason() refuses {$label}, so the shapes the engine lets "
        . 'through never reach an insert through the product');
}

/* THE STRICT CONNECTION, for the record: it refuses the single-row NULL as well, so the difference
   measured above is the STATEMENT SHAPE and not the connection setting -- the opposite of what
   `collected_at` showed, which is why both are measured rather than reasoned from each other. */
check($accepted(static function () use ($row) {
        DB::connection('codev_strict')->table(CodCollectionService::TABLE)->insert(array_merge($row, [
            'order_id' => 4007,
            'recorded_by' => null,
            'recorded_by_type' => null,
        ]));
    }) === false,
    'the STRICT connection refuses it too, so unlike the `collected_at` bound this gap is NOT '
    . 'attributable to production\'s `strict => false` setting and cannot be closed by changing it');

// ---------------------------------------------------------------------------------------
// [9] THE MONEY SCALE
// ---------------------------------------------------------------------------------------

echo "\n[9] amount is decimal(15,2): the scale codMayBeSettled() compares against final_price\n";

DB::table(CodCollectionService::TABLE)->insert(array_merge($row, [
    'order_id' => 4010,
    'amount' => 2500000.49,
]));

check((string) DB::table(CodCollectionService::TABLE)->where('order_id', 4010)->value('amount') === '2500000.49',
    '2500000.49 round-trips exactly at decimal(15,2)');

DB::table(CodCollectionService::TABLE)->insert(array_merge($row, [
    'order_id' => 4011,
    'amount' => 10.005,
]));

$subCent = (string) DB::table(CodCollectionService::TABLE)->where('order_id', 4011)->value('amount');

check(in_array($subCent, ['10.01', '10.00'], true),
    'a third decimal place is ROUNDED by the engine rather than stored, which is why '
    . 'PaymentVerificationService::codMayBeSettled() compares with a 0.005 tolerance instead of '
    . 'for equality',
    "stored: {$subCent}");

// ---------------------------------------------------------------------------------------
// [10] THE REQUIRED INDEXES, BY NAME AND BY COLUMN ORDER
// ---------------------------------------------------------------------------------------
//
// ADDED 2026-12-05 FOR THE OWNER'S SIX NAMED CHECKS (`GAP-1409`), one of which is *"required
// indexes"* -- and until now this harness established them only INDIRECTLY, through the
// byte-identical `SHOW CREATE TABLE` comparison in [1]. That comparison is strictly stronger as a
// whole-table claim and strictly weaker as an ATTRIBUTABLE one: if it fails, it fails as one
// disagreement about a 20-line string, and nothing in the output says which index is missing.
//
// COLUMN ORDER IS ASSERTED, NOT JUST MEMBERSHIP. `(store_id, collected_at)` is the reconciliation
// query the owner's 2026-10-24 decision names ("what was collected in this store, over a period"),
// and an index on `(collected_at, store_id)` has the same columns and does not serve it -- a
// per-store range scan needs the discriminator leading. The same for `(collector_type,
// collector_id)`, the collector-liability trail.
//
// AND THE ABSENCE OF A FOURTH IS ASSERTED TOO. The parked GATE F draft declared a standalone
// `index('store_id')` beside the composite; the migration dropped it deliberately (header item 3)
// because a prefix of a composite serves no query the composite does not, and a redundant index on
// a money table is write cost and space for nothing. Nothing else would notice it coming back.

echo "\n[10] the required indexes, by name and by column ORDER\n";

$indexes = [];
$uniqueness = [];

/* `$indexRow`, NOT `$row`: `$row` is this script's shared event fixture, built far above and
   inserted by every section below. A loop variable called `$row` here overwrote it with a
   `SHOW INDEX` record, and section [11]'s first insert then failed with *"Unknown column
   'Table'"* -- a fixture clobbered by a reader, three sections away from where it reads. */
foreach (DB::select('SHOW INDEX FROM ' . CodCollectionService::TABLE) as $index) {
    $indexRow = (array) $index;
    $indexes[$indexRow['Key_name']][(int) $indexRow['Seq_in_index']] = $indexRow['Column_name'];
    $uniqueness[$indexRow['Key_name']] = (int) $indexRow['Non_unique'] === 0;
}

foreach ($indexes as $name => $columns) {
    ksort($columns);
    $indexes[$name] = array_values($columns);
}

foreach ([
    'PRIMARY' => ['id'],
    'cod_collection_events_order_id_unique' => ['order_id'],
    'cod_collection_events_store_collected_index' => ['store_id', 'collected_at'],
    'cod_collection_events_collector_index' => ['collector_type', 'collector_id'],
] as $name => $columns) {
    check(isset($indexes[$name]),
        "the index `{$name}` exists, named EXPLICITLY by the migration rather than left to "
        . "Laravel's generated name -- which is what lets a later migration alter it by name",
        'present: ' . implode(', ', array_keys($indexes)));

    check(($indexes[$name] ?? null) === $columns,
        "`{$name}` covers (" . implode(', ', $columns) . ') IN THAT ORDER',
        'actual: (' . implode(', ', $indexes[$name] ?? []) . ')');
}

check(($uniqueness['cod_collection_events_order_id_unique'] ?? false) === true,
    'the `order_id` index is UNIQUE, which is the replay and duplicate-collection guard itself '
    . 'and not an optimisation -- [6] drives it, this names it');

check(($uniqueness['cod_collection_events_store_collected_index'] ?? true) === false
    && ($uniqueness['cod_collection_events_collector_index'] ?? true) === false,
    'the two reporting indexes are NOT unique, so neither of them refuses a legitimate second '
    . 'event in the same store or from the same collector');

check(count($indexes) === 4,
    'the table carries exactly four indexes, so the redundant standalone `store_id` index the '
    . 'parked GATE F draft declared has not come back -- it is a prefix of the composite above '
    . 'and serves no query the composite does not',
    'found ' . count($indexes) . ': ' . implode(', ', array_keys($indexes)));

// ---------------------------------------------------------------------------------------
// [11] THE EVIDENCE FIELD: PRESENT, NOT NULL, AND BIG ENOUGH FOR THE DOOR'S OWN LIMIT
// ---------------------------------------------------------------------------------------
//
// ADDED 2026-12-05, the owner's *"evidence fields"* check, and like [10] it was only implied by the
// DDL comparison. The claim worth measuring on a real engine is the BYTE one, because it is the
// claim SQLite cannot make at all: `text` holds 65,535 **bytes**, Laravel's `max` rule counts
// **characters**, and `GAP-1260` finding (7) is that `max:65535` therefore truncated Arabic
// evidence silently at about 32,000 characters. The door now says `max:16000`, and 16,000 x 4 (the
// utf8mb4 worst case) is 64,000 < 65,535 -- so the arithmetic holds, and here it is driven rather
// than recomputed: a 16,000-character Arabic string is written and read back whole.

echo "\n[11] evidence is NOT NULL and holds the door's 16,000-character limit in Arabic\n";

/* `SHOW COLUMNS ... LIKE ?` TAKES NO BINDING -- MariaDB answers 1064 on the `?` itself. The
   literal is this script's own constant and carries nothing from any caller. */
$evidenceColumn = (array) DB::selectOne(
    'SHOW COLUMNS FROM ' . CodCollectionService::TABLE . " LIKE 'evidence'"
);

check(strtolower((string) ($evidenceColumn['Type'] ?? '')) === 'text',
    '`evidence` is a `text`, which is 65,535 BYTES',
    (string) ($evidenceColumn['Type'] ?? 'missing'));

check(strtoupper((string) ($evidenceColumn['Null'] ?? '')) === 'NO',
    '`evidence` is NOT NULL: an event with no supporting evidence is not a verified collection, '
    . 'which is the 2026-10-24 decision\'s fourth named field');

check(($evidenceColumn['Default'] ?? null) === null,
    '`evidence` carries NO DEFAULT, so an insert that omits it cannot land an empty string that '
    . 'reads as "evidence was provided"');

/* THE DOOR'S LIMIT, IN THE WORST CASE THE COLUMN HAS TO HOLD. Arabic is this product's primary
   language; `ا` is 2 bytes in utf8mb4 and an emoji is 4. 16,000 of the 4-byte kind is 64,000. */
$worstCase = str_repeat("\u{1F4C4}", 16000);

DB::table(CodCollectionService::TABLE)->insert(array_merge($row, [
    'order_id' => 4020,
    'evidence' => $worstCase . ' 4471',
]));

$storedEvidence = (string) DB::table(CodCollectionService::TABLE)->where('order_id', 4020)->value('evidence');

check(mb_strlen($storedEvidence) === 16005,
    'a 16,000-character evidence string at utf8mb4\'s WORST case (4 bytes each) round-trips '
    . 'whole, so the door\'s `max:16000` cannot silently truncate on this column -- the shape of '
    . 'GAP-1260 finding (7), which `max:65535` really did produce',
    'stored ' . mb_strlen($storedEvidence) . ' characters, ' . strlen($storedEvidence) . ' bytes');

check(strlen($storedEvidence) <= 65535,
    'and it fits inside the 65,535-byte column with room to spare',
    strlen($storedEvidence) . ' bytes');

/* AND AN ARABIC VALUE IS NOT MANGLED, which is the collation half of the same question. */
DB::table(CodCollectionService::TABLE)->insert(array_merge($row, [
    'order_id' => 4021,
    'evidence' => 'إيصال نقدي رقم 4471',
]));

check((string) DB::table(CodCollectionService::TABLE)->where('order_id', 4021)->value('evidence')
    === 'إيصال نقدي رقم 4471',
    'an Arabic evidence reference round-trips byte for byte, so the traceable-digit rule and any '
    . 'configured evidence kind are matched against what the merchant really typed');

// ---------------------------------------------------------------------------------------
// TEARDOWN
// ---------------------------------------------------------------------------------------

config(['database.default' => $previousDefault]);
DB::setDefaultConnection($previousDefault);
DB::connection('codev_root')->statement("DROP DATABASE IF EXISTS `{$database}`");

echo "\n" . str_repeat('=', 90) . "\n";
echo "{$checks} checks, " . count($failures) . " failed\n";
echo "throwaway database `{$database}` dropped\n";

if ($failures !== []) {
    echo "\nFAILURES:\n";
    foreach ($failures as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}

echo "\nP04-COD-01: the migration installs, re-runs, rolls back safely and keeps every guarantee\n";
echo "the settlement rules depend on, on {$version}. NO PRODUCTION DATABASE WAS TOUCHED.\n";
exit(0);
