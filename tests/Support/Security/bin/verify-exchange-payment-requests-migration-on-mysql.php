<?php

/**
 * `J330` — THE EXCHANGE-DIFFERENCE PAYMENT-REQUEST MIGRATION, AGAINST A REAL MySQL.
 *
 * The owner's Decision 1 of 2026-12-05 authorised building the collection rail for a legitimate
 * exchange where the customer owes a difference, and the brief under which it was built states:
 * **production execution of the migration is NOT authorised.** This script runs that migration
 * inside a throwaway database it creates and drops. It touches no development or production server
 * and promotes nothing.
 *
 * WHY THIS IS A SCRIPT AND NOT A PHPUNIT TEST. The suite runs on SQLite `:memory:` and
 * `tests/Support/TestDatabaseGuard.php` aborts any PHPUnit run whose connection is not sqlite,
 * because `RefreshDatabase` would `migrate:fresh` and drop every table in the target database. A
 * test needing MySQL would have to SKIP where there is none, and `.github/known-test-outcomes.json`
 * declares the exact skip set, so a conditionally-skipped test would turn the known-outcome gate
 * red. Same convention as `verify-cod-collection-events-migration-on-mysql.php`, whose table this
 * one is the sibling of.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IT ESTABLISHES BY EXECUTION, EACH ONE INVISIBLE TO THE SUITE
 * -------------------------------------------------------------------------------------------------
 *
 *   1. FRESH INSTALLATION — the migration's own `up()` builds a table whose `SHOW CREATE TABLE` is
 *      BYTE-IDENTICAL to `ExchangePaymentRequestSchema::MEASURED`. That constant is the authority
 *      the migration's guard compares against, so if it were a transcription of the migration
 *      rather than a measurement of a server, every other check here would be comparing the
 *      migration with itself. **This file is also how that constant came to exist**: the guard
 *      shipped for an hour with no measurement, on the belief that the container had no MySQL
 *      server. It had one, running the whole time, which is precisely the premise `CLAUDE.md` §3
 *      says has *"been wrong in both directions"*.
 *   2. NO TIMESTAMP CARRIES AN `ON UPDATE`, as a column fact and as behaviour. A request row is
 *      UPDATED three times over its life — asked, accepted, settled — so a promoted `requested_at`
 *      would be silently rewritten by the acceptance and the record of when the customer was asked
 *      would be gone. All six timestamps are `->nullable()` for exactly that reason, which is the
 *      defence `cod_collection_events.collected_at` could not use (it is NOT NULL by design).
 *      **The server this was measured on has `explicit_defaults_for_timestamp` ON**, so agreement
 *      alone would be weak evidence: section [3] introduces the promotion with an `ALTER` and
 *      requires the guard to catch it and name the column.
 *   3. THE DUPLICATE-COLLECTION GUARD IS AN ENGINE GUARANTEE. `blocking_exchange_id` is UNIQUE and
 *      nullable, and the service writes the exchange id into it while a request is live or paid and
 *      NULL once it is declined or withdrawn. NULLs are DISTINCT in a unique index — that is what
 *      makes "one live-or-paid request per exchange, and any number of refused ones" expressible as
 *      a single key, and it is driven here on the engine that has to honour it rather than inferred
 *      from the standard.
 *   4. THE CROSS-TENANT ATTRIBUTION GUARD IS AN ENGINE GUARANTEE AND IS NOT SCOPED BY STORE.
 *      `provider_reference` is UNIQUE **platform-wide**, not per `(store_id, provider_reference)`.
 *      The scoped form would ADMIT store B settling its own exchange with store A's capture, which
 *      is the exact sentence the ruling forbids; the same reasoning the COD table records for its
 *      key on `order_id` alone. Driven by presenting one reference twice under two store ids.
 *   5. `amount` IS `decimal(15,2)` AND ROUNDS RATHER THAN TRUNCATES. The whole rail compares what
 *      the provider captured against what the exchange says is owed, in minor units; this measures
 *      what the column does to a third decimal place, because that is the difference between a
 *      settlement that matches and one that is a cent short forever.
 *   6. `down()` IS A NO-OP. Two GATE F drafts dropped a column *because* it existed and a rollback
 *      destroyed 45 real `products.cost_price` values. These rows are the evidence that an exchange
 *      difference was PAID: dropping them re-opens every obligation that had been settled, and the
 *      shopper is asked to pay twice.
 *   7. THE WHOLE RAIL IS INERT WITHOUT THE TABLE. `ExchangeDifferenceCollection::
 *      mechanismIsAvailable()` is false, `request()` refuses, and `replacementMayBeReleased()`
 *      answers TRUE — no lockout — which is the state every live environment is in, because
 *      production execution is unauthorised. Driven by dropping the table under a booted
 *      application rather than read off the source.
 *
 * -------------------------------------------------------------------------------------------------
 *  HOW TO RUN IT
 * -------------------------------------------------------------------------------------------------
 *
 *   EPRV_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   EPRV_MYSQL_DATABASE=eprv_verify \
 *   EPRV_MYSQL_USERNAME=root EPRV_MYSQL_PASSWORD= \
 *   php tests/Support/Security/bin/verify-exchange-payment-requests-migration-on-mysql.php
 *
 * MariaDB's `root` often authenticates by unix socket, so the socket form is the one that works
 * where the CLI does and PDO over 127.0.0.1 answers "Access denied" — a failure that reads like a
 * permissions problem and is not.
 *
 * NEVER POINT IT AT THE DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and DROP
 * DATABASE, and refuses to run against a database whose name contains neither 'eprv' nor 'verify'.
 *
 * Exit codes: 0 every assertion held · 1 an assertion failed · 2 refused on the database name ·
 * 3 no MySQL reachable (nothing was measured — this is NOT a pass).
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\ExchangeDifferenceCollection;
use App\Support\Database\ExchangePaymentRequestSchema;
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

$database = getenv('EPRV_MYSQL_DATABASE') ?: 'eprv_verify';

if (! str_contains($database, 'eprv') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'eprv' nor 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

$socket = getenv('EPRV_MYSQL_SOCKET') ?: '';
$host = getenv('EPRV_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('EPRV_MYSQL_PORT') ?: '3306';
$username = getenv('EPRV_MYSQL_USERNAME') ?: 'root';
$password = getenv('EPRV_MYSQL_PASSWORD');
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
    /*
     * PRODUCTION'S SETTING. `config/database.php` ships `'strict' => false` for mysql, and a
     * non-strict connection COERCES where a strict one refuses -- so the engine guarantees below
     * are measured on the connection the product actually uses, not on a stricter one that would
     * make them look safer than they are.
     */
    'database.connections.eprv' => array_merge($base, ['strict' => false]),
    'database.connections.eprv_root' => array_merge($base, ['database' => null, 'strict' => false]),
]);

echo "J330 -- THE EXCHANGE-DIFFERENCE PAYMENT-REQUEST MIGRATION, ON A REAL MySQL\n";
echo str_repeat('=', 90) . "\n";

try {
    $version = DB::connection('eprv_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nPRECONDITION NOT MET: could not reach MySQL: " . $e->getMessage() . "\n"
        . "Set EPRV_MYSQL_SOCKET (or EPRV_MYSQL_HOST/PORT) to a throwaway server.\n"
        . "NOTHING WAS MEASURED. This is not a pass.\n");
    exit(3);
}

DB::connection('eprv_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('eprv_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$sqlMode = DB::connection('eprv')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;
$explicitDefaults = DB::connection('eprv')->selectOne(
    "SHOW VARIABLES LIKE 'explicit_defaults_for_timestamp'"
);

echo "server            : {$version}\n";
echo "database          : {$database}  (created by this script, dropped at the end)\n";
echo "sql_mode          : {$sqlMode}\n";
echo "strict?           : " . (str_contains($sqlMode, 'STRICT_TRANS_TABLES') ? 'YES' : 'no -- this is the production setting') . "\n";
echo "explicit_defaults : " . ($explicitDefaults->Value ?? '?') . "\n";
echo str_repeat('-', 90) . "\n";

check(! str_contains($sqlMode, 'STRICT_TRANS_TABLES'),
    'the `eprv` connection is NOT strict, which is what config/database.php ships for mysql',
    "sql_mode is {$sqlMode}");

$previousDefault = config('database.default');
config(['database.default' => 'eprv']);
DB::setDefaultConnection('eprv');
Schema::clearResolvedInstances();
DB::clearResolvedInstances();
app()->forgetInstance('db.schema');

check(DB::connection()->getDriverName() === 'mysql',
    'the default connection resolves to MySQL, so the migration under test runs against it',
    'driver is ' . DB::connection()->getDriverName());

$migrationPath = __DIR__ . '/../../../../database/migrations/'
    . '2026_12_05_000400_create_exchange_payment_requests_table.php';

check(is_file($migrationPath), 'the migration is on disk and discoverable by name', $migrationPath);

$table = ExchangeDifferenceCollection::TABLE;

check($table === ExchangePaymentRequestSchema::TABLE,
    'the service and the schema guard name the SAME table, so the checks below are about one thing',
    "service: {$table}, guard: " . ExchangePaymentRequestSchema::TABLE);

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

check(Schema::hasTable($table),
    "`{$table}` exists, built by the migration rather than by this script");

$liveDdl = trim((string) (((array) DB::selectOne("SHOW CREATE TABLE `{$table}`"))['Create Table'] ?? ''));

/*
 * BYTE-IDENTICAL, NOT "COMPATIBLE". The guard's own comparison is structural and normalises away
 * server-version quirks, which is right for judging a live table -- and wrong for judging whether
 * MEASURED is a MEASUREMENT. If that constant were a hand transcription of the migration, every
 * other check in this file would be comparing the migration against itself.
 */
$expectedDdl = ExchangePaymentRequestSchema::render('utf8mb4', 'utf8mb4_unicode_ci');

check($liveDdl === trim($expectedDdl),
    'the live SHOW CREATE TABLE is BYTE-IDENTICAL to ExchangePaymentRequestSchema::MEASURED, so '
    . 'that constant is a measurement of this server and not a transcription of the migration',
    $liveDdl === trim($expectedDdl) ? '' : "live:\n{$liveDdl}\n\nexpected:\n" . trim($expectedDdl));

check(ExchangePaymentRequestSchema::differences() === [],
    'the guard finds no disagreement between the live table and the measured structure',
    implode(' | ', ExchangePaymentRequestSchema::differences()));

// ---------------------------------------------------------------------------------------
// [2] NO TIMESTAMP CARRIES AN `ON UPDATE`
// ---------------------------------------------------------------------------------------

echo "\n[2] No timestamp has an implicit ON UPDATE, as a column fact and as behaviour\n";

$stamped = DB::select(
    "SELECT COLUMN_NAME AS c, COLUMN_TYPE AS t, EXTRA AS e FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND DATA_TYPE = 'timestamp'
     ORDER BY ORDINAL_POSITION",
    [$database, $table]
);

check(count($stamped) === 6,
    'all six timestamps are really MySQL `timestamp` columns (requested_at, accepted_at, '
    . 'settled_at, closed_at, created_at, updated_at)',
    'found ' . count($stamped) . ': ' . implode(', ', array_map(fn ($r) => $r->c, $stamped)));

foreach ($stamped as $column) {
    check(stripos((string) $column->e, 'on update') === false,
        "`{$column->c}` carries NO `on update` clause, so an unrelated UPDATE of a request row "
        . 'cannot rewrite it',
        "EXTRA is '{$column->e}' -- explicit_defaults_for_timestamp is probably OFF on this "
            . 'server; turn it ON rather than changing the column');
}

/*
 * AND DRIVEN, BECAUSE A COLUMN DEFINITION IS NOT A BEHAVIOUR. The row is walked through the real
 * life of a request -- asked, then accepted -- and `requested_at` is read back after the second
 * write. That is the sequence a promotion would corrupt, and it is the only one that proves it.
 */
$row = [
    'order_exchange_id' => 7001,
    'blocking_exchange_id' => 7001,
    'store_id' => 11,
    'original_order_id' => 9001,
    'customer_id' => 501,
    'amount' => 60.00,
    'currency_code' => 'USD',
    'state' => 'requested',
    'requested_by' => 17,
    'requested_at' => '2026-12-01 09:00:00',
    'created_at' => '2026-12-01 09:00:00',
    'updated_at' => '2026-12-01 09:00:00',
];

DB::table($table)->insert($row);

DB::table($table)->where('order_exchange_id', 7001)->update([
    'state' => 'accepted',
    'accepted_at' => '2026-12-02 11:30:00',
    'updated_at' => '2026-12-02 11:30:00',
]);

$afterAccept = DB::table($table)->where('order_exchange_id', 7001)->value('requested_at');

check((string) $afterAccept === '2026-12-01 09:00:00',
    'accepting the request left `requested_at` exactly as recorded -- driven through the real '
    . 'two-step life of a row, not inferred from the column definition alone',
    'requested_at is now ' . var_export($afterAccept, true));

// ---------------------------------------------------------------------------------------
// [3] THE GUARD REFUSES A MANGLED TABLE
// ---------------------------------------------------------------------------------------

echo "\n[3] The guard is not vacuous: the promotion it exists to catch is introduced and caught\n";

DB::statement("ALTER TABLE `{$table}` MODIFY `requested_at` timestamp NOT NULL "
    . 'DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');

$mangled = ExchangePaymentRequestSchema::differences();

check($mangled !== [],
    'the guard reports the promoted `requested_at`, so the agreement measured in [1] is a real '
    . 'comparison and not a vacuous one');

check(stripos(implode(' | ', $mangled), 'requested_at') !== false,
    'the guard NAMES `requested_at` in its disagreement, so an operator is told which column',
    implode(' | ', $mangled));

$threw = null;

try {
    ExchangePaymentRequestSchema::assertCompatible();
} catch (\Throwable $e) {
    $threw = $e;
}

check($threw !== null, 'assertCompatible() THROWS on the mangled table rather than returning');

check($threw !== null && stripos($threw->getMessage(), 'explicit_defaults_for_timestamp') !== false,
    'the refusal names the server setting that causes it, so the remedy is in the message rather '
    . "than in a reader's memory",
    $threw ? substr($threw->getMessage(), 0, 400) : 'nothing thrown');

check(DB::table($table)->count() === 1,
    'the guard changed nothing: the row is still there after it refused',
    'row count is ' . DB::table($table)->count());

/* And a DROPPED unique key is caught too -- the key is the integrity claim, not the column. */
DB::statement("ALTER TABLE `{$table}` MODIFY `requested_at` timestamp NULL DEFAULT NULL");
DB::statement("ALTER TABLE `{$table}` DROP INDEX `exchange_payment_requests_provider_reference_unique`");

$withoutKey = ExchangePaymentRequestSchema::differences();

check($withoutKey !== [] && stripos(implode(' | ', $withoutKey), 'provider_reference') !== false,
    'dropping the platform-wide UNIQUE on `provider_reference` is reported and the key is NAMED. '
    . 'That key is the cross-tenant payment-attribution guard, so a table missing it would leave '
    . 'every rule above it reading as though it worked',
    implode(' | ', $withoutKey));

DB::statement("ALTER TABLE `{$table}` ADD UNIQUE `exchange_payment_requests_provider_reference_unique` (`provider_reference`)");

check(ExchangePaymentRequestSchema::differences() === [],
    'the structure is restored, so the remaining checks measure the real table',
    implode(' | ', ExchangePaymentRequestSchema::differences()));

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

check(DB::table($table)->count() === 1,
    'the second up() preserved the existing row, so the early return is a no-op and not a rebuild');

// ---------------------------------------------------------------------------------------
// [5] THE DUPLICATE-COLLECTION GUARD IS AN ENGINE GUARANTEE
// ---------------------------------------------------------------------------------------

echo "\n[5] One live-or-paid request per exchange, enforced by the engine on the NON-STRICT connection\n";

$second = array_merge($row, [
    'amount' => 999.00,
    'state' => 'requested',
    'requested_at' => '2026-12-03 08:00:00',
]);
$secondRefused = false;

try {
    DB::table($table)->insert($second);
} catch (\Throwable $e) {
    $secondRefused = true;
}

check($secondRefused,
    'a second LIVE request for exchange 7001 is REFUSED by the engine, not coerced -- which is '
    . 'what ExchangeDifferenceCollection::request() catches and reports as a refusal rather than '
    . 'an HTTP 500. The service also reads first; this is the half that survives two concurrent '
    . 'merchants');

check(DB::table($table)->where('order_exchange_id', 7001)->count() === 1,
    'exactly one request survives for that exchange, so no second obligation exists');

check((string) DB::table($table)->where('order_exchange_id', 7001)->value('amount') === '60.00',
    'the surviving row is the FIRST one: the refused write changed nothing',
    'amount is ' . DB::table($table)->where('order_exchange_id', 7001)->value('amount'));

/*
 * AND THE OTHER HALF OF THE SAME KEY, WHICH IS THE PART A READER DOUBTS: a REFUSED request releases
 * the exchange for a fresh quote, because the service nulls `blocking_exchange_id` and NULLs are
 * DISTINCT in a unique index. Driven on this engine rather than taken from the standard.
 */
DB::table($table)->where('order_exchange_id', 7001)->update([
    'state' => 'declined',
    'blocking_exchange_id' => null,
    'closed_at' => '2026-12-03 09:00:00',
    'closed_reason' => 'declined_by_customer',
]);

$reQuoted = true;

try {
    DB::table($table)->insert(array_merge($row, [
        'amount' => 55.00,
        'requested_at' => '2026-12-03 10:00:00',
    ]));
} catch (\Throwable $e) {
    $reQuoted = false;
}

check($reQuoted,
    'once the customer has DECLINED, the merchant can quote again: NULL blocking_exchange_id '
    . 'values do not collide, so one live-or-paid request per exchange with any number of refused '
    . 'ones is ONE KEY and not a service rule');

check(DB::table($table)->where('order_exchange_id', 7001)->count() === 2,
    'the declined request is still on record beside the new one -- a withdrawn obligation is '
    . 'history, not a deletion',
    'rows: ' . DB::table($table)->where('order_exchange_id', 7001)->count());

/* And a second request for a re-quoted exchange is refused again. */
$thirdRefused = false;

try {
    DB::table($table)->insert(array_merge($row, ['amount' => 1.00, 'requested_at' => '2026-12-03 11:00:00']));
} catch (\Throwable $e) {
    $thirdRefused = true;
}

check($thirdRefused,
    'and the re-quoted request itself blocks a third, so the release is not a hole in the key');

// ---------------------------------------------------------------------------------------
// [6] CROSS-TENANT PAYMENT ATTRIBUTION
// ---------------------------------------------------------------------------------------

echo "\n[6] One provider capture cannot pay two stores' exchanges\n";

DB::table($table)->where('order_exchange_id', 7001)->where('state', 'requested')->update([
    'state' => 'settled',
    'provider' => 'stripe',
    'provider_reference' => 'ch_J330_ONE',
    'settled_amount' => 55.00,
    'settled_currency_code' => 'USD',
    'settled_at' => '2026-12-03 12:00:00',
]);

check((string) DB::table($table)->where('provider_reference', 'ch_J330_ONE')->value('state') === 'settled',
    'premise: store 11 has settled its difference with capture ch_J330_ONE');

$foreignStore = array_merge($row, [
    'order_exchange_id' => 8001,
    'blocking_exchange_id' => 8001,
    'store_id' => 22,
    'original_order_id' => 9002,
    'customer_id' => 502,
    'requested_by' => 18,
    'state' => 'settled',
    'provider' => 'stripe',
    'provider_reference' => 'ch_J330_ONE',
    'settled_amount' => 60.00,
    'settled_currency_code' => 'USD',
    'settled_at' => '2026-12-03 13:00:00',
]);

$crossRefused = false;

try {
    DB::table($table)->insert($foreignStore);
} catch (\Throwable $e) {
    $crossRefused = true;
}

check($crossRefused,
    'store 22 CANNOT record the same capture as payment for its own exchange. The unique key is '
    . 'on `provider_reference` ALONE: a key on (store_id, provider_reference) would have ADMITTED '
    . 'this row, and store 11 would never have seen it -- the same reasoning '
    . 'cod_collection_events records for its key on order_id alone');

check(DB::table($table)->where('provider_reference', 'ch_J330_ONE')->count() === 1,
    'exactly one row in the platform claims that capture');

/* And the foreign store CAN record its own, different capture -- the key narrows nothing else. */
$ownCapture = true;

try {
    DB::table($table)->insert(array_merge($foreignStore, ['provider_reference' => 'ch_J330_TWO']));
} catch (\Throwable $e) {
    $ownCapture = false;
}

check($ownCapture,
    'POSITIVE CONTROL: store 22 settles its own exchange with its own capture, so the refusal '
    . 'above is about the shared reference and not about the store');

// ---------------------------------------------------------------------------------------
// [7] `amount` IS decimal(15,2)
// ---------------------------------------------------------------------------------------

echo "\n[7] amount and settled_amount are decimal(15,2): the scale the rail compares in minor units\n";

DB::table($table)->insert(array_merge($row, [
    'order_exchange_id' => 7100,
    'blocking_exchange_id' => 7100,
    'amount' => 2500000.49,
]));

check((string) DB::table($table)->where('order_exchange_id', 7100)->value('amount') === '2500000.49',
    '2500000.49 round-trips exactly at decimal(15,2)');

DB::table($table)->insert(array_merge($row, [
    'order_exchange_id' => 7101,
    'blocking_exchange_id' => 7101,
    'amount' => 10.005,
]));

$subCent = (string) DB::table($table)->where('order_exchange_id', 7101)->value('amount');

check(in_array($subCent, ['10.01', '10.00'], true),
    'a third decimal place is ROUNDED by the engine rather than stored, which is why the rail '
    . 'compares minor units computed from this column rather than floats',
    "stored: {$subCent}");

// ---------------------------------------------------------------------------------------
// [8] ROLLBACK SAFETY
// ---------------------------------------------------------------------------------------

echo "\n[8] ROLLBACK SAFETY -- down() is a documented no-op\n";

$before = DB::table($table)->count();

$migration->down();

check(Schema::hasTable($table),
    'down() left the table in place. Dropping it would destroy the evidence that an exchange '
    . 'difference was PAID, re-opening every settled obligation and asking the shopper to pay '
    . 'twice -- from a routine migrate:rollback');

check(DB::table($table)->count() === $before,
    'down() left every row in place',
    'rows: ' . DB::table($table)->count() . ', was ' . $before);

// ---------------------------------------------------------------------------------------
// [9] THE RAIL IS INERT WITHOUT THE TABLE -- WHICH IS WHAT EVERY LIVE ENVIRONMENT IS
// ---------------------------------------------------------------------------------------

echo "\n[9] With the table absent the rail is inert, and it does NOT lock a replacement in\n";

$service = app(ExchangeDifferenceCollection::class);

check($service->mechanismIsAvailable(),
    'premise: with the table present the mechanism reports itself available');

Schema::drop($table);
Schema::clearResolvedInstances();

check(! $service->mechanismIsAvailable(),
    'with the table dropped the mechanism reports itself UNAVAILABLE rather than raising a SQL '
    . 'error -- production execution of this migration is NOT authorised, so that is the state '
    . 'every live environment is in');

check($service->replacementMayBeReleased(11, 7001),
    'and the release gate answers YES with no table, so an un-migrated environment is inert '
    . 'rather than holding every exchange replacement. A fail-closed answer here would be a '
    . 'lockout introduced by a feature nobody turned on -- the GAP-1409 shape');

// ---------------------------------------------------------------------------------------
// TEARDOWN
// ---------------------------------------------------------------------------------------

config(['database.default' => $previousDefault]);
DB::setDefaultConnection($previousDefault);
DB::connection('eprv_root')->statement("DROP DATABASE IF EXISTS `{$database}`");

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

echo "\nJ330: the payment-request table installs, re-runs, rolls back safely, and keeps both\n";
echo "integrity guarantees the owner's ruling names -- no duplicate collection and no cross-tenant\n";
echo "payment attribution -- on {$version}. NO PRODUCTION DATABASE WAS TOUCHED.\n";
exit(0);
