<?php

/**
 * `GAP-367` — THE SESSIONS TABLE THE SHIPPED DEFAULTS POINT AT, AGAINST A REAL MySQL.
 *
 * `.env.example` ships `SESSION_DRIVER=database` and `config/session.php` defaults `'driver'` to
 * `database` and `'table'` to `sessions`, and until `2026_12_17_000100_create_sessions_table` nothing
 * in this repository or in any of the 70 vendored modules created that table. This script runs that
 * migration inside a throwaway database it creates and drops. It touches no development or
 * production server, changes no default, and promotes nothing.
 *
 * WHY THIS IS A SCRIPT AND NOT A PHPUNIT TEST. The suite runs on SQLite `:memory:` and
 * `tests/Support/TestDatabaseGuard.php` aborts any PHPUnit run whose connection is not sqlite. A
 * test needing MySQL would have to SKIP where there is none, and `.github/known-test-outcomes.json`
 * declares the exact skip set, so a conditionally-skipped test would turn the known-outcome gate
 * red. Same convention as `verify-cod-collection-events-migration-on-mysql.php`.
 *
 * WHAT IT ESTABLISHES BY EXECUTION, and the first three are INVISIBLE to the suite because SQLite
 * has type affinity and `MeasuredTableGuard` therefore compares no types there:
 *
 *   1. FRESH INSTALLATION — `up()` builds a table whose `SHOW CREATE TABLE` is BYTE-IDENTICAL to
 *      `SessionTableSchema::MEASURED`. That constant is the authority the guard compares against, so
 *      if it were a transcription of the migration rather than a measurement every other check here
 *      would be circular.
 *   2. THE TRUNCATION IS REAL, NOT A WARNING IN A DOCBLOCK. `SessionTableSchema::RECONCILE` says a
 *      `text` `payload` truncates a session at 64 KiB and signs the person out with nothing in any
 *      log naming a column. That is DRIVEN here: the same payload is written to a `longtext` column
 *      and to a `text` one on the NON-STRICT connection -- which is what `config/database.php`
 *      ships -- and the second comes back short, with no exception raised.
 *   3. THE GUARD REFUSES BOTH LIKELY DISAGREEMENTS BY NAME: a `text` `payload`, and a missing
 *      `sessions_last_activity_index`. Both are exactly what an operator who created this table by
 *      hand before the migration existed might have. Without this the guard could be vacuous and
 *      checks 1 and 2 would still pass.
 *   4. UPGRADE COMPATIBILITY — running `up()` again against the table it just built is a no-op that
 *      goes THROUGH the guard rather than returning on the name alone.
 *   5. ROLLBACK SAFETY — `down()` leaves the table and its rows intact. Dropping it would sign out
 *      every merchant, shopper and driver at once, mid-task, with nothing to restore them.
 *   6. THE FRAMEWORK'S OWN HANDLER ROUND-TRIPS A SESSION THROUGH IT. `DatabaseSessionHandler` is
 *      the only reader and writer; this writes and reads one through it, on the real engine, which
 *      is the product-level statement that the defect is closed rather than the schema-level one.
 *
 * WHAT IT DOES NOT ESTABLISH, stated rather than implied: which driver the live deployment actually
 * runs. `GAP-367` records that this repository does not contain the `.env` that answers it, and that
 * question is the operator's. Nothing here reads or writes any configuration outside this process.
 *
 * HOW TO RUN. Point it at any throwaway MySQL you control:
 *
 *   SESSTBL_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   SESSTBL_MYSQL_DATABASE=sesstbl_verify \
 *   SESSTBL_MYSQL_USERNAME=root SESSTBL_MYSQL_PASSWORD= \
 *   php tests/Support/Security/bin/verify-gap367-sessions-table-on-mysql.php
 *
 * MariaDB's `root` often authenticates by unix socket, so the socket form is the one that works
 * where the CLI does and PDO over 127.0.0.1 answers "Access denied" -- a failure that reads like a
 * permissions problem and is not.
 *
 * NEVER POINT IT AT THE DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and DROP
 * DATABASE, and refuses to run against a database whose name contains neither 'sesstbl' nor
 * 'verify'.
 *
 * Exit codes: 0 every assertion held · 1 an assertion failed · 2 refused on the database name ·
 * 3 no MySQL reachable (nothing was measured — this is NOT a pass).
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Database\SessionTableSchema;
use Illuminate\Session\DatabaseSessionHandler;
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

$database = getenv('SESSTBL_MYSQL_DATABASE') ?: 'sesstbl_verify';

if (! str_contains($database, 'sesstbl') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'sesstbl' nor 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

$socket = getenv('SESSTBL_MYSQL_SOCKET') ?: '';
$host = getenv('SESSTBL_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('SESSTBL_MYSQL_PORT') ?: '3306';
$username = getenv('SESSTBL_MYSQL_USERNAME') ?: 'root';
$password = getenv('SESSTBL_MYSQL_PASSWORD');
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
    /* PRODUCTION'S SETTING. config/database.php ships `'strict' => false` for mysql, and check 2
       exists precisely because that connection truncates where a strict one would refuse. */
    'database.connections.sesstbl' => array_merge($base, ['strict' => false]),
    'database.connections.sesstbl_root' => array_merge($base, ['database' => null, 'strict' => false]),
]);

echo "GAP-367 -- THE SESSIONS TABLE THE SHIPPED DEFAULTS POINT AT, ON A REAL MySQL\n";
echo str_repeat('=', 90) . "\n";

try {
    $version = DB::connection('sesstbl_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nPRECONDITION NOT MET: could not reach MySQL: " . $e->getMessage() . "\n"
        . "Set SESSTBL_MYSQL_SOCKET (or SESSTBL_MYSQL_HOST/PORT) to a throwaway server.\n"
        . "NOTHING WAS MEASURED. This is not a pass.\n");
    exit(3);
}

DB::connection('sesstbl_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('sesstbl_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$sqlMode = DB::connection('sesstbl')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;

echo "server            : {$version}\n";
echo "database          : {$database}  (created by this script, dropped at the end)\n";
echo "sql_mode          : {$sqlMode}\n";
echo "strict?           : " . (str_contains($sqlMode, 'STRICT_TRANS_TABLES') ? 'YES' : 'no -- this is the production setting') . "\n";
echo str_repeat('-', 90) . "\n";

check(! str_contains($sqlMode, 'STRICT_TRANS_TABLES'),
    'the `sesstbl` connection is NOT strict, which is what config/database.php ships for mysql',
    "sql_mode is {$sqlMode}");

config(['database.default' => 'sesstbl']);
DB::setDefaultConnection('sesstbl');
Schema::clearResolvedInstances();
DB::clearResolvedInstances();
app()->forgetInstance('db.schema');

check(DB::connection()->getDriverName() === 'mysql',
    'the default connection resolves to MySQL, so the migration under test runs against it',
    'driver is ' . DB::connection()->getDriverName());

$migrationPath = __DIR__ . '/../../../../database/migrations/'
    . '2026_12_17_000100_create_sessions_table.php';

check(is_file($migrationPath), 'the migration is on disk and discoverable by name', $migrationPath);

$migration = require $migrationPath;

$ddl = static function (): string {
    $row = (array) DB::connection('sesstbl')->selectOne('SHOW CREATE TABLE `sessions`');

    return (string) ($row['Create Table'] ?? '');
};

// ---------------------------------------------------------------------------------------
// 1. FRESH INSTALLATION
// ---------------------------------------------------------------------------------------

echo "\n1. FRESH INSTALLATION\n";

$migration->up();

check(Schema::hasTable('sessions'), 'up() created the sessions table on a database that had none');

$built = $ddl();

check($built === SessionTableSchema::MEASURED,
    'the built table is BYTE-IDENTICAL to SessionTableSchema::MEASURED, so that constant is a '
    . 'measurement and not a transcription of the migration',
    "built:\n{$built}\n\nrecorded:\n" . SessionTableSchema::MEASURED);

check(str_contains($built, '`payload` longtext NOT NULL'),
    'payload is longtext NOT NULL on the real engine');

check(str_contains($built, 'KEY `sessions_last_activity_index` (`last_activity`)'),
    'the garbage collector has its index');

check(! str_contains($built, 'FOREIGN KEY'),
    'there is NO foreign key on user_id -- a live FK would change what a DELETE on `users` does for '
    . 'all 70 vendored modules');

check(SessionTableSchema::differences() === [],
    'the guard finds no disagreement with the table the migration just built',
    implode(' | ', SessionTableSchema::differences()));

// ---------------------------------------------------------------------------------------
// 2. THE TRUNCATION IS REAL
// ---------------------------------------------------------------------------------------

echo "\n2. THE TRUNCATION `RECONCILE` WARNS ABOUT, DRIVEN RATHER THAN ASSERTED\n";

$big = str_repeat('a', 70000);   /* > 65,535, the `text` ceiling */

DB::connection('sesstbl')->table('sessions')->insert([
    'id' => 'long-payload', 'user_id' => null, 'ip_address' => null,
    'user_agent' => null, 'payload' => $big, 'last_activity' => 1766000000,
]);

$readBack = (string) DB::connection('sesstbl')->table('sessions')->where('id', 'long-payload')->value('payload');

check(strlen($readBack) === strlen($big),
    'longtext keeps a 70,000-byte payload whole (' . strlen($readBack) . ' bytes back)',
    'got ' . strlen($readBack) . ' of ' . strlen($big));

DB::connection('sesstbl')->statement('CREATE TABLE `sessions_text_probe` LIKE `sessions`');
DB::connection('sesstbl')->statement('ALTER TABLE `sessions_text_probe` MODIFY `payload` text NOT NULL');

$threw = null;
try {
    DB::connection('sesstbl')->table('sessions_text_probe')->insert([
        'id' => 'long-payload', 'user_id' => null, 'ip_address' => null,
        'user_agent' => null, 'payload' => $big, 'last_activity' => 1766000000,
    ]);
} catch (\Throwable $e) {
    $threw = $e->getMessage();
}

$truncated = (string) DB::connection('sesstbl')->table('sessions_text_probe')->where('id', 'long-payload')->value('payload');

check($threw === null,
    'the non-strict connection raised NO exception writing 70,000 bytes into a `text` payload -- '
    . 'which is why this fault is reported as "the application behaves oddly"',
    (string) $threw);

check($threw === null && strlen($truncated) < strlen($big),
    'and the row came back SHORT: ' . strlen($truncated) . ' of ' . strlen($big) . ' bytes. A '
    . 'session stored that way is unreadable, so the person is signed out with nothing in any log '
    . 'naming a column',
    'got ' . strlen($truncated) . ' bytes');

DB::connection('sesstbl')->statement('DROP TABLE `sessions_text_probe`');
DB::connection('sesstbl')->table('sessions')->where('id', 'long-payload')->delete();

// ---------------------------------------------------------------------------------------
// 3. THE GUARD REFUSES BOTH LIKELY DISAGREEMENTS
// ---------------------------------------------------------------------------------------

echo "\n3. THE GUARD REFUSES A HAND-MADE TABLE, BY NAME\n";

DB::connection('sesstbl')->statement('ALTER TABLE `sessions` MODIFY `payload` text NOT NULL');

$message = null;
try {
    $migration->up();
} catch (\RuntimeException $refused) {
    $message = $refused->getMessage();
}

check($message !== null, 'up() REFUSED a table whose payload is `text` rather than accepting it');
check($message !== null && str_contains($message, 'payload'),
    'the refusal names the payload column', (string) $message);
check($message !== null && str_contains($message, 'GAP-367'),
    'the refusal names the requirement so a reader can find the row', (string) $message);
check(str_contains((string) $ddl(), '`payload` text NOT NULL'),
    'and NOTHING was changed -- the guard throws instead of repairing');

DB::connection('sesstbl')->statement('ALTER TABLE `sessions` MODIFY `payload` longtext NOT NULL');
DB::connection('sesstbl')->statement('ALTER TABLE `sessions` DROP INDEX `sessions_last_activity_index`');

$message = null;
try {
    $migration->up();
} catch (\RuntimeException $refused) {
    $message = $refused->getMessage();
}

check($message !== null, 'up() REFUSED a table with no `last_activity` index');
check($message !== null && str_contains($message, 'sessions_last_activity_index'),
    'the refusal names the missing index', (string) $message);

DB::connection('sesstbl')->statement('ALTER TABLE `sessions` ADD INDEX `sessions_last_activity_index` (`last_activity`)');

check($ddl() === SessionTableSchema::MEASURED,
    'the table is back to the measured structure after the two probes',
    $ddl());

// ---------------------------------------------------------------------------------------
// 4. UPGRADE COMPATIBILITY
// ---------------------------------------------------------------------------------------

echo "\n4. UPGRADE COMPATIBILITY\n";

$before = $ddl();
$migration->up();

check($ddl() === $before, 'a second up() against its own table is a true no-op', $ddl());

// ---------------------------------------------------------------------------------------
// 5. ROLLBACK SAFETY
// ---------------------------------------------------------------------------------------

echo "\n5. ROLLBACK SAFETY\n";

DB::connection('sesstbl')->table('sessions')->insert([
    'id' => 'rollback-probe', 'user_id' => null, 'ip_address' => '127.0.0.1',
    'user_agent' => 'probe', 'payload' => 'x', 'last_activity' => 1766000001,
]);

$migration->down();

check(Schema::hasTable('sessions'),
    'down() left the table in place: a rollback must not sign out everyone currently signed in');
check(DB::connection('sesstbl')->table('sessions')->where('id', 'rollback-probe')->exists(),
    'down() left the rows in place');

DB::connection('sesstbl')->table('sessions')->where('id', 'rollback-probe')->delete();

// ---------------------------------------------------------------------------------------
// 6. THE FRAMEWORK'S OWN HANDLER ROUND-TRIPS A SESSION
// ---------------------------------------------------------------------------------------

echo "\n6. THE FRAMEWORK'S OWN HANDLER, ON THIS TABLE\n";

$handler = new DatabaseSessionHandler(
    DB::connection('sesstbl'),
    'sessions',
    (int) config('session.lifetime', 120),
    $app
);

$payload = serialize(['_token' => 'probe-token', 'locale' => 'ar']);

check($handler->write('handler-probe-id', $payload) === true,
    'DatabaseSessionHandler::write() reported success against this table');

check($handler->read('handler-probe-id') === $payload,
    'DatabaseSessionHandler::read() returned the same payload -- the session store the shipped '
    . 'defaults ask for now actually works',
    'got ' . var_export($handler->read('handler-probe-id'), true));

check($handler->destroy('handler-probe-id') === true,
    'DatabaseSessionHandler::destroy() removed it');

check(! DB::connection('sesstbl')->table('sessions')->where('id', 'handler-probe-id')->exists(),
    'and the row is gone');

// ---------------------------------------------------------------------------------------

DB::connection('sesstbl_root')->statement("DROP DATABASE `{$database}`");

echo "\n" . str_repeat('=', 90) . "\n";
echo 'checks: ' . $checks . '   failures: ' . count($failures) . "\n";
echo "throwaway database dropped: {$database}\n";

if ($failures !== []) {
    echo "\nFAILURES:\n";
    foreach ($failures as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}

echo "\nEvery assertion held.\n";
exit(0);
