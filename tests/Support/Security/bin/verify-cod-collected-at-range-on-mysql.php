<?php

/**
 * `J57` — THE TWO ENGINE FACTS BEHIND THE COD COLLECTION EVENT'S `collected_at` AND `evidence`
 * BOUNDS, MEASURED ON A REAL MySQL.
 *
 * WHY THIS IS A SCRIPT AND NOT A PHPUNIT TEST. The suite runs on SQLite `:memory:`, whose type
 * affinity accepts `1900-01-01 00:00:00` in a `timestamp` column and 40,000 bytes in a `text` one
 * without complaint — which is exactly why neither bound existed. A test needing MySQL would have
 * to SKIP where there is none, and `.github/known-test-outcomes.json` declares the exact skip set,
 * so a conditionally-skipped test would turn the known-outcome gate red. Same convention as
 * `verify-sec13-migration-on-mysql.php`: evidence that cannot live in the suite lives in an
 * executable script that states its own preconditions.
 *
 * WHAT IT ESTABLISHES, by execution rather than by argument:
 *
 *   1. the engine behaviour the `collected_at` finding rests on — a pre-epoch or post-2038 value
 *      is NOT refused by a `strict => false` connection (production's); it is COERCED, and what
 *      lands in the column is a zero date, i.e. "a collection that happened at no time" in the one
 *      field reconciliation keys on;
 *   2. that the same insert on a `strict => true` connection raises error 1292, so the difference
 *      is the connection setting and not the data — which is what makes production the exposed
 *      side;
 *   3. that `CodCollectionService::rejectionReason()` now refuses both ends BEFORE any insert, so
 *      the defect is closed in the layer that is engine-independent;
 *   4. that an in-range value still round-trips exactly, so the bound has not made the approved
 *      workflow inert — the closure-by-disablement `J57` refused in terms;
 *   5. the engine behaviour the `evidence` finding rests on — `max:65535` counted CHARACTERS
 *      against a 65,535-BYTE `text` column, so ~32k characters of Arabic SILENTLY TRUNCATE under
 *      `strict => false`; and that 16,000 characters of Arabic now round-trip byte-for-byte.
 *
 * THE TABLE IS BUILT BY THE MIGRATION'S OWN `up()`, not by hand-written DDL. A `Schema::create()`
 * written here would be a fabricated schema and a green run against one is worse than a red one.
 * Running the migration also proves it supports what the service writes.
 *
 * **RE-POINTED ON 2026-12-04 FROM THE GATE F DRAFT TO THE REAL MIGRATION (`P04-COD-01`).** Until
 * then `cod_collection_events` was declared by no discoverable migration and this script ran
 * `_gate_f_pending/0009_draft_create_cod_collection_events_table.php.draft` directly. The owner
 * then authorised the table -- *"Development and test preparation of the COD collection-evidence
 * table and surface is authorized. No production execution is authorized."* -- so the structure
 * under measurement is now
 * `database/migrations/2026_12_04_000100_create_cod_collection_events_table.php`, whose DDL is
 * carried by {@see \App\Support\Database\CodCollectionEventSchema}. Measuring the superseded
 * draft would have been measuring a structure nothing can produce: the real migration makes
 * `recorded_by` and `recorded_by_type` NOT NULL, and the draft's nullable `recorded_by` is what
 * let this script's own fixtures omit them.
 *
 * NOTHING IS PROMOTED AND NOTHING IS EXECUTED AGAINST ANY REAL DATABASE. This creates the table
 * inside a throwaway database that it drops again.
 *
 * HOW TO RUN. Point it at any throwaway MySQL you control:
 *
 *   CODAT_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   CODAT_MYSQL_DATABASE=codat_verify \
 *   CODAT_MYSQL_USERNAME=root \
 *   CODAT_MYSQL_PASSWORD= \
 *   php tests/Support/Security/bin/verify-cod-collected-at-range-on-mysql.php
 *
 * or with CODAT_MYSQL_HOST / CODAT_MYSQL_PORT instead of a socket. MariaDB's `root` often
 * authenticates by unix socket, so the socket form is the one that works where the CLI does and
 * PDO over 127.0.0.1 answers "Access denied" — a failure that reads like a permissions problem and
 * is not.
 *
 * NEVER POINT IT AT THE DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and DROP
 * DATABASE, and refuses to run against a database whose name contains neither 'codat' nor
 * 'verify'.
 *
 * Exit codes: 0 every assertion held · 1 an assertion failed · 2 refused on the database name ·
 * 3 no MySQL reachable (nothing was measured — this is NOT a pass).
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\CodCollectionService;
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

$database = getenv('CODAT_MYSQL_DATABASE') ?: 'codat_verify';

if (! str_contains($database, 'codat') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'codat' nor 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

$socket = getenv('CODAT_MYSQL_SOCKET') ?: '';
$host = getenv('CODAT_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('CODAT_MYSQL_PORT') ?: '3306';
$username = getenv('CODAT_MYSQL_USERNAME') ?: 'root';
$password = getenv('CODAT_MYSQL_PASSWORD');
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
    // PRODUCTION'S SETTING. config/database.php ships `'strict' => false` for mysql, and that is
    // the whole of the exposure: the same insert raises an error on the strict connection below.
    'database.connections.codat' => array_merge($base, ['strict' => false]),
    'database.connections.codat_strict' => array_merge($base, ['strict' => true]),
    'database.connections.codat_root' => array_merge($base, ['database' => null, 'strict' => false]),
]);

echo "J57 -- COD `collected_at` RANGE AND `evidence` BYTE LENGTH, AGAINST A REAL MySQL SERVER\n";
echo str_repeat('=', 90) . "\n";

try {
    $version = DB::connection('codat_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nPRECONDITION NOT MET: could not reach MySQL: " . $e->getMessage() . "\n"
        . "Set CODAT_MYSQL_SOCKET (or CODAT_MYSQL_HOST/PORT) to a throwaway server.\n"
        . "NOTHING WAS MEASURED. This is not a pass.\n");
    exit(3);
}

DB::connection('codat_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('codat_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$sqlMode = DB::connection('codat')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;

echo "server      : {$version}\n";
echo "database    : {$database}  (created by this script, dropped at the end)\n";
echo "sql_mode    : {$sqlMode}\n";
echo "strict?     : " . (str_contains($sqlMode, 'STRICT_TRANS_TABLES') ? 'YES' : 'no -- this is the production setting') . "\n";
echo str_repeat('-', 90) . "\n";

check(! str_contains($sqlMode, 'STRICT_TRANS_TABLES'),
    "the `codat` connection is NOT strict, which is what config/database.php ships for mysql",
    "sql_mode is {$sqlMode}");

// ---------------------------------------------------------------------------------------
// [1] BUILD THE TABLE FROM THE DRAFT MIGRATION ITSELF
// ---------------------------------------------------------------------------------------

echo "\n[1] Build `cod_collection_events` by running the real migration's own up()\n";

$previousDefault = config('database.default');
config(['database.default' => 'codat']);
DB::setDefaultConnection('codat');
Schema::clearResolvedInstances();
DB::clearResolvedInstances();
app()->forgetInstance('db.schema');

check(DB::connection()->getDriverName() === 'mysql',
    'the default connection resolves to MySQL, so the migration under test runs against it',
    'driver is ' . DB::connection()->getDriverName());

$migrationPath = __DIR__ . '/../../../../database/migrations/'
    . '2026_12_04_000100_create_cod_collection_events_table.php';

check(is_file($migrationPath), 'the collection-events migration is on disk', $migrationPath);

(require $migrationPath)->up();

check(Schema::connection('codat')->hasTable(CodCollectionService::TABLE),
    '`cod_collection_events` exists, built by the migration rather than by this script');

/*
 * AND THE TWO ATTRIBUTION COLUMNS ARE `NOT NULL`, which is the structural difference between this
 * migration and the superseded draft this script used to run -- and the reason it had to be
 * re-pointed rather than left alone. The draft's nullable `recorded_by` is what allowed the
 * fixtures below to omit it, and an event attributable to NOBODY is not evidence that cash was
 * collected.
 */
foreach (['recorded_by', 'recorded_by_type'] as $attribution) {
    $meta = DB::connection('codat')->selectOne(
        'SELECT IS_NULLABLE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$database, CodCollectionService::TABLE, $attribution]
    );

    check($meta !== null && strtoupper((string) $meta->IS_NULLABLE) === 'NO',
        "`{$attribution}` is NOT NULL, so the schema cannot hold a collection attributable to "
        . 'nobody',
        $meta ? "IS_NULLABLE is {$meta->IS_NULLABLE}" : 'column missing');
}

$column = DB::connection('codat')->selectOne(
    "SELECT DATA_TYPE, COLUMN_TYPE FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = 'collected_at'",
    [$database, CodCollectionService::TABLE]
);

check($column !== null && strtolower($column->DATA_TYPE) === 'timestamp',
    '`collected_at` really is a MySQL `timestamp`, which is what bounds it to 1970..2038',
    $column ? "observed: {$column->COLUMN_TYPE}" : 'column missing');

$evidenceColumn = DB::connection('codat')->selectOne(
    "SELECT DATA_TYPE, CHARACTER_OCTET_LENGTH AS bytes FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = 'evidence'",
    [$database, CodCollectionService::TABLE]
);

check($evidenceColumn !== null && (int) $evidenceColumn->bytes === 65535,
    '`evidence` holds 65,535 BYTES -- not characters, which is the whole of that finding',
    $evidenceColumn ? "observed: {$evidenceColumn->DATA_TYPE}, {$evidenceColumn->bytes} bytes" : 'column missing');

// ---------------------------------------------------------------------------------------
// [2] THE DEFECT: AN OUT-OF-RANGE `collected_at` COERCES RATHER THAN FAILING
// ---------------------------------------------------------------------------------------

echo "\n[2] The defect: what a non-strict connection does with a time the column cannot hold\n";

$insert = function (string $connection, int $orderId, string $collectedAt, string $evidence = 'probe') use ($database) {
    DB::connection($connection)->table(CodCollectionService::TABLE)->insert([
        'order_id' => $orderId,
        'store_id' => 9,
        'collector_type' => 'courier',
        'collector_id' => 7,
        'amount' => 250.00,
        'collected_at' => $collectedAt,
        'evidence' => $evidence,
        /*
         * A REAL RECORDER, AND IT WAS `null` UNTIL 2026-12-04. The GATE F draft's `recorded_by` was
         * nullable; `P04-COD-01`'s migration makes it NOT NULL, so a null here is coerced to 0 on
         * this non-strict connection and refused outright on the strict one -- which would have
         * made section [2]'s date measurements fail for a reason that has nothing to do with dates.
         */
        'recorded_by' => 7,
        'recorded_by_type' => 'user',
        'created_at' => '2026-12-02 10:00:00',
        'updated_at' => '2026-12-02 10:00:00',
    ]);
};

$stored = function (int $orderId) {
    // Read the raw bytes, so a zero date is visible rather than being normalised by a cast.
    return DB::connection('codat')->selectOne(
        'SELECT CAST(collected_at AS CHAR) AS t FROM ' . CodCollectionService::TABLE . ' WHERE order_id = ?',
        [$orderId]
    );
};

foreach ([
    ['label' => 'pre-epoch', 'orderId' => 101, 'value' => '1900-01-01 00:00:00'],
    ['label' => 'post-2038', 'orderId' => 102, 'value' => '2039-06-01 12:00:00'],
] as $case) {
    $threw = null;

    try {
        $insert('codat', $case['orderId'], $case['value']);
    } catch (\Throwable $e) {
        $threw = $e->getMessage();
    }

    check($threw === null,
        "a {$case['label']} `collected_at` is ACCEPTED by the non-strict connection -- it is not "
        . 'refused, which is the premise of the finding',
        $threw === null ? '' : "it threw instead: {$threw}");

    if ($threw === null) {
        $row = $stored($case['orderId']);
        $landed = $row === null ? '(no row)' : (string) $row->t;

        echo "        {$case['label']}: wrote '{$case['value']}', the column now holds '{$landed}'\n";

        check($landed !== $case['value'],
            "the {$case['label']} value did NOT round-trip: the engine silently replaced it, so "
            . 'the stored collection time is a fiction',
            "stored: {$landed}");

        check(str_starts_with($landed, '0000-00-00') || $landed === '' || $landed === '(no row)',
            "the {$case['label']} value landed as a ZERO DATE -- 'a collection that happened at no "
            . "time', in the one field reconciliation keys on",
            "stored: {$landed}");
    }
}

echo "\n[2b] The same inserts on a STRICT connection, so the difference is the setting and not the data\n";

foreach ([
    ['label' => 'pre-epoch', 'orderId' => 111, 'value' => '1900-01-01 00:00:00'],
    ['label' => 'post-2038', 'orderId' => 112, 'value' => '2039-06-01 12:00:00'],
] as $case) {
    $threw = null;

    try {
        $insert('codat_strict', $case['orderId'], $case['value']);
    } catch (\Throwable $e) {
        $threw = $e->getMessage();
    }

    check($threw !== null && str_contains($threw, '1292'),
        "a {$case['label']} `collected_at` raises error 1292 on a STRICT connection, so production's "
        . '`strict => false` is what turns a refusal into a coercion',
        $threw === null ? 'it was accepted' : $threw);
}

// ---------------------------------------------------------------------------------------
// [3] THE FIX: THE RULE REFUSES BOTH ENDS BEFORE ANY INSERT
// ---------------------------------------------------------------------------------------

echo "\n[3] The fix: CodCollectionService::rejectionReason() refuses it in a layer no engine sees\n";

$service = new CodCollectionService();

$event = static function (array $overrides = []): array {
    return array_merge([
        'collector_type' => 'courier',
        'collector_id' => 7,
        'amount' => 250.00,
        'collected_at' => '2026-12-01 09:00:00',
        'evidence' => 'signed delivery note 4471',
        /*
         * `recorded_by_type` is REQUIRED by `CodCollectionService::rejectionReason()` since the
         * `J270`/`J410` collector-authority work, and this fixture predated it. Leaving it out did
         * not merely fail the premise: it made every check in this section unattributable, because
         * the five "refuses an out-of-range value" assertions BELOW were passing on the missing
         * field rather than on the date bound they name -- a whole section asserting nothing while
         * reading mostly green. That is why the premise check exists, and `GAP-1406` records it.
         *
         * **AND IT HAPPENED AGAIN, ON THE OTHER HALF OF THE SAME PAIR.** `recorded_by` was added
         * on 2026-12-04 for exactly the same reason: `P04-COD-01` made `rejectionReason()` refuse
         * an event that names no recorder -- *"a collection attributable to nobody is not evidence
         * that cash was collected"* -- and this fixture carried the KIND without the ID. The
         * premise check below caught it, which is the second time that one assertion has paid for
         * itself in this file.
         */
        'recorded_by_type' => 'user',
        'recorded_by' => 7,
    ], $overrides);
};

check($service->rejectionReason($event()) === null,
    'PREMISE: a complete, in-range event is accepted, so the refusals below are attributable to '
    . 'their own override');

/*
 * THE BOUNDARY STRINGS ARE RENDERED FROM THE CONSTANTS, NOT TYPED.
 *
 * `rejectionReason()` compares `strtotime($collected_at)` with the two constants, and `strtotime()`
 * parses a bare wall-clock string in the APPLICATION's timezone -- `config('app.timezone')` is
 * `env('APP_TIMEZONE', 'UTC')`, a setting whose default is UTC rather than a fact about the
 * deployment. A typed `'1970-01-01 00:00:01'` is the first representable second only while that
 * setting is UTC; east of it the first-second check fails and west of it the last-second check
 * does, against CORRECT behaviour. Measured on this tree, same commit: UTC clean,
 * `APP_TIMEZONE=Asia/Damascus` and `APP_TIMEZONE=America/New_York` each red. `date()` reads the
 * same timezone `strtotime()` does, so the pair round-trips to the constant whatever it is set to,
 * and the round-trip itself is checked first so a pathological zone reports its own cause.
 *
 * 1900, 2039 and 9999 keep their literals: they are outside the range by years and no offset moves
 * them across it.
 */
foreach ([
    'COLLECTED_AT_EARLIEST' => CodCollectionService::COLLECTED_AT_EARLIEST,
    'COLLECTED_AT_LATEST' => CodCollectionService::COLLECTED_AT_LATEST,
] as $name => $timestamp) {
    $rendered = date('Y-m-d H:i:s', $timestamp);

    check(strtotime($rendered) === $timestamp,
        "PREMISE: date()/strtotime() round-trip {$name} under timezone " . date_default_timezone_get(),
        "rendered '{$rendered}' reads back as " . var_export(strtotime($rendered), true));
}

foreach ([
    '1900-01-01 00:00:00',
    date('Y-m-d H:i:s', CodCollectionService::COLLECTED_AT_EARLIEST - 1),
    date('Y-m-d H:i:s', CodCollectionService::COLLECTED_AT_LATEST + 1),
    '2039-06-01 12:00:00',
    '9999-01-01 00:00:00',
] as $value) {
    $reason = $service->rejectionReason($event(['collected_at' => $value]));

    check($reason !== null && str_contains($reason, 'collected_at'),
        "rejectionReason() refuses '{$value}' and names the field",
        $reason === null ? 'it was accepted' : $reason);
}

foreach ([
    date('Y-m-d H:i:s', CodCollectionService::COLLECTED_AT_EARLIEST),
    '2019-03-04 17:45:00',
    date('Y-m-d H:i:s', CodCollectionService::COLLECTED_AT_LATEST),
] as $value) {
    check($service->rejectionReason($event(['collected_at' => $value])) === null,
        "rejectionReason() still ACCEPTS the representable value '{$value}' -- the bound must "
        . 'refuse what the column cannot hold and nothing else');
}

echo "\n[4] And an in-range value round-trips exactly through the real column\n";

$insert('codat', 201, '2026-12-01 09:00:00');
$row = $stored(201);

check($row !== null && (string) $row->t === '2026-12-01 09:00:00',
    'an in-range `collected_at` is stored exactly as written',
    $row === null ? 'no row' : "stored: {$row->t}");

// ---------------------------------------------------------------------------------------
// [5] THE `evidence` BYTE LENGTH
// ---------------------------------------------------------------------------------------

echo "\n[5] `evidence`: Laravel's `max` counts characters, the column counts bytes\n";

$arabic = 'ب';
check(strlen($arabic) === 2, 'the probe character is 2 bytes in UTF-8', 'got ' . strlen($arabic));

$overLong = str_repeat($arabic, 40_000);           // 80,000 bytes -- admitted by the old max:65535
check(mb_strlen($overLong) === 40_000 && strlen($overLong) === 80_000,
    'the over-long probe is 40,000 characters and 80,000 bytes, i.e. inside the OLD `max:65535` '
    . 'character limit and well outside the column',
    mb_strlen($overLong) . ' chars / ' . strlen($overLong) . ' bytes');

$threw = null;

try {
    $insert('codat', 301, '2026-12-01 09:00:00', $overLong);
} catch (\Throwable $e) {
    $threw = $e->getMessage();
}

check($threw === null,
    'the non-strict connection ACCEPTS 80,000 bytes into a 65,535-byte column rather than refusing '
    . 'it, which is the premise of the finding',
    $threw === null ? '' : "it threw instead: {$threw}");

if ($threw === null) {
    $landedBytes = (int) DB::connection('codat')->selectOne(
        'SELECT LENGTH(evidence) AS b FROM ' . CodCollectionService::TABLE . ' WHERE order_id = ?',
        [301]
    )->b;

    echo "        wrote 80,000 bytes of Arabic, the column now holds {$landedBytes}\n";

    check($landedBytes < 80_000,
        'the evidence was SILENTLY TRUNCATED -- the stored record is a prefix of what the merchant '
        . 'typed, with nothing saying so',
        "stored {$landedBytes} bytes");
}

$atTheLimit = str_repeat($arabic, 16_000);          // 32,000 bytes -- the new max:16000
$insert('codat', 302, '2026-12-01 09:00:00', $atTheLimit);

$limitRow = DB::connection('codat')->selectOne(
    'SELECT LENGTH(evidence) AS b, evidence FROM ' . CodCollectionService::TABLE . ' WHERE order_id = ?',
    [302]
);

check($limitRow !== null && (int) $limitRow->b === 32_000 && $limitRow->evidence === $atTheLimit,
    '16,000 characters of Arabic -- the recording door\'s new limit -- round-trip byte for byte, '
    . 'so the new bound is inside the column with room to spare',
    $limitRow === null ? 'no row' : "stored {$limitRow->b} bytes");

check(16_000 * 4 < 65_535,
    'the new limit cannot exceed the column even at utf8mb4\'s worst case of 4 bytes per character');

// ---------------------------------------------------------------------------------------

echo "\n[6] Tear down\n";
DB::connection('codat')->disconnect();
DB::connection('codat_strict')->disconnect();
DB::connection('codat_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
ok("dropped the throwaway database `{$database}`");

config(['database.default' => $previousDefault]);
DB::setDefaultConnection($previousDefault);

echo "\n" . str_repeat('=', 90) . "\n";
echo "checks: {$checks}   failures: " . count($failures) . "\n";

if ($failures !== []) {
    echo "\nFAILED:\n";
    foreach ($failures as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}

echo "\nALL ASSERTIONS HELD on {$version}.\n";
exit(0);
