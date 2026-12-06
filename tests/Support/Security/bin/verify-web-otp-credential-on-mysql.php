<?php

/**
 * `P1-MIG-02` / `P01-SEC-13` — THE WEB RESET'S CREDENTIAL, AGAINST A REAL MySQL SERVER.
 * =================================================================================================
 *
 * WHAT THIS ESTABLISHES, BY EXECUTION RATHER THAN BY ARGUMENT:
 *
 *   1. THE DEFECT REPRODUCES ON THIS SERVER. The line the web flow used to run --
 *      `password_otp = <60-character bcrypt hash>` against `int(11)` -- RAISES under
 *      `STRICT_TRANS_TABLES` and SILENTLY STORES `0` without it. Both directions, same server,
 *      same column, in one run. No SQLite test can show either: type affinity stores the string
 *      as text, which is the whole reason this survived 9,000 tests.
 *   2. THE OLD VERIFY COULD NEVER MATCH. With the coerced `0` in place, `Hash::check()` against
 *      the real code is false -- so the secure web reset was broken for every customer, 100% of
 *      the time, not intermittently.
 *   3. THE FIX'S WRITES SUCCEED UNDER STRICT MODE. `password_otp = NULL` plus a stamped
 *      `password_otp_datetime` is what the send handler now writes, and both are accepted by the
 *      column as it really is -- so no migration is needed for the flow to work.
 *   4. THE CREDENTIAL ROUND-TRIPS AND THE CODE VERIFIES, through
 *      `CustomerPasswordResetService` against a customer row that lives on THIS MySQL: issue,
 *      verify, and the single-use property (a second verify of the same code fails).
 *   5. THE COLUMN IS STILL `int(11)` AFTERWARDS. The fix changes no schema, so a server that
 *      never had the parked `_sec13_pending` draft applied is now correct -- which is the whole
 *      point of the decision this script evidences.
 *
 * THE sql_mode IS SET EXPLICITLY ON THE CONNECTION AND IS NOT INHERITED FROM THE SERVER, and that
 * is not fussiness. MariaDB 10.11's default `sql_mode` is
 * `STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION` on
 * some builds and empty on others, and a harness that merely connects therefore measures
 * whichever one it happened to get -- which is how a predecessor script in this directory decayed
 * into a green no-op. Section A sets the mode for each half and ECHOES what it set, so the report
 * says which mode each measurement was taken under.
 *
 * HOW TO RUN. Point it at any throwaway MySQL you control. It creates and drops its own database
 * and touches nothing else:
 *
 *   MIG02_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   MIG02_MYSQL_DATABASE=mig02_verify \
 *   MIG02_MYSQL_USERNAME=root \
 *   php tests/Support/Security/bin/verify-web-otp-credential-on-mysql.php
 *
 * or with MIG02_MYSQL_HOST / MIG02_MYSQL_PORT instead of a socket. MariaDB's `root` normally
 * authenticates by unix socket, so PDO over 127.0.0.1 answers "Access denied for user
 * 'root'@'localhost'" even when the CLI works -- pass the socket.
 *
 * NEVER POINT IT AT THE DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and DROP
 * DATABASE, and refuses a database name containing neither 'mig02' nor 'verify'.
 *
 * Exit code 0 means every assertion held.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Customer;
use App\Services\CustomerPasswordResetService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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

// -------------------------------------------------------------------------------------------
// PRECONDITIONS
// -------------------------------------------------------------------------------------------

$database = getenv('MIG02_MYSQL_DATABASE') ?: 'mig02_verify';

if (! str_contains($database, 'mig02') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'mig02' nor 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

$socket = getenv('MIG02_MYSQL_SOCKET') ?: (getenv('MYSQL_SOCK') ?: '');
$host = getenv('MIG02_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('MIG02_MYSQL_PORT') ?: '3306';
$username = getenv('MIG02_MYSQL_USERNAME') ?: 'root';
$password = getenv('MIG02_MYSQL_PASSWORD');
$password = $password === false ? '' : $password;

$base = [
    'driver' => 'mysql',
    'url' => null,
    'host' => $host,
    'port' => $port,
    'unix_socket' => $socket,
    'username' => $username,
    'password' => $password,
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'prefix_indexes' => true,
    'engine' => null,
];

/*
 * THREE CONNECTIONS, AND THE TWO sql_modes ARE THE POINT.
 *
 * `strict => true` makes Laravel SET SESSION sql_mode itself, which is how the mode becomes a
 * property of this script rather than of whatever the server was configured with. `modes => []`
 * on the loose connection does the opposite, explicitly: an EMPTY mode, so the coercion half is
 * measured under a mode this script chose too, not under an absent one it inherited.
 */
config([
    'database.connections.mig02_root' => $base + ['database' => null, 'strict' => true],
    'database.connections.mig02_strict' => $base + ['database' => $database, 'strict' => true],
    'database.connections.mig02_loose' => $base + ['database' => $database, 'strict' => false, 'modes' => []],
]);

echo "P1-MIG-02 / P01-SEC-13 WEB RESET CREDENTIAL, AGAINST A REAL MySQL SERVER\n";
echo str_repeat('=', 90) . "\n";

try {
    $version = DB::connection('mig02_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nCould not reach MySQL: " . $e->getMessage() . "\n"
        . "Set MIG02_MYSQL_SOCKET (or MIG02_MYSQL_HOST/PORT) to a throwaway server. MariaDB's root\n"
        . "usually authenticates by unix socket, so a TCP connection is refused even when the CLI works.\n");
    exit(3);
}

DB::connection('mig02_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('mig02_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$strictMode = DB::connection('mig02_strict')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;
$looseMode = DB::connection('mig02_loose')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;

echo "server       : {$version}\n";
echo "database     : {$database}  (created by this script, dropped at the end)\n";
echo "strict  conn : sql_mode = {$strictMode}\n";
echo "loose   conn : sql_mode = " . ($looseMode === '' ? '(empty)' : $looseMode) . "\n";
echo str_repeat('-', 90) . "\n";

try {
    // -----------------------------------------------------------------------------------
    // SECTION A -- THE PREMISE: THIS SERVER REALLY BEHAVES THE WAY THE FINDING SAYS
    // -----------------------------------------------------------------------------------
    echo "\n[A] THE ENGINE BEHAVIOUR THE FINDING RESTS ON\n";

    check(
        str_contains($strictMode, 'STRICT_TRANS_TABLES'),
        'the strict connection really is in STRICT_TRANS_TABLES',
        "sql_mode was: {$strictMode}"
    );

    check(
        ! str_contains($looseMode, 'STRICT_TRANS_TABLES'),
        'the loose connection really is NOT in STRICT_TRANS_TABLES',
        "sql_mode was: {$looseMode}"
    );

    DB::connection('mig02_strict')->statement(
        'CREATE TABLE `probe` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `password_otp` INT(11) NULL)'
    );

    $hash = Hash::make('123456');

    check(strlen($hash) === 60, 'the hashing driver produces a 60-character hash', 'got ' . strlen($hash));

    $raised = null;

    try {
        DB::connection('mig02_strict')->table('probe')->insert(['password_otp' => $hash]);
    } catch (\Throwable $e) {
        $raised = $e->getMessage();
    }

    check(
        $raised !== null,
        'under STRICT_TRANS_TABLES the old write RAISES rather than storing the hash',
        'the insert succeeded, so this server does not reproduce the finding'
    );

    if ($raised !== null) {
        echo "        engine said: " . trim(explode("\n", $raised)[0]) . "\n";
    }

    DB::connection('mig02_loose')->table('probe')->insert(['password_otp' => $hash]);
    $stored = DB::connection('mig02_loose')->table('probe')->orderByDesc('id')->value('password_otp');

    check(
        (string) $stored === '0',
        'without STRICT_TRANS_TABLES the hash is SILENTLY COERCED TO 0',
        'the column held: ' . var_export($stored, true)
    );

    /*
     * AND THE OLD VERIFY STEP DID NOT MERELY FAIL -- IT THREW, which is worse than the finding
     * said and is measured here rather than argued. `Hash::check('123456', '0')` raises
     * `RuntimeException: This password does not use the Bcrypt algorithm.`
     * (`BcryptHasher::check()` with `verifyAlgorithm` on), so on MySQL the old
     * `verifyPasswordOtp()` answered an unhandled 500 for every customer who entered a code,
     * rather than "the verification code is incorrect". Both outcomes are refusals, so the defect
     * was availability and never a bypass -- but a reader who believed "Hash::check returns false"
     * would have expected a clean error message in the logs and found a stack trace.
     */
    $checkOutcome = null;

    try {
        $checkOutcome = Hash::check('123456', (string) $stored) ? 'matched' : 'returned false';
    } catch (\Throwable $e) {
        $checkOutcome = 'threw ' . get_class($e) . ': ' . $e->getMessage();
    }

    check(
        $checkOutcome !== 'matched',
        'the coerced value can never match the real code, so the old web reset was broken 100% of the time',
        'Hash::check matched the coerced value, which cannot be right'
    );

    echo "        old verify step on the coerced value: {$checkOutcome}\n";

    // -----------------------------------------------------------------------------------
    // SECTION B -- THE FIX'S WRITES, ON THE COLUMN AS IT REALLY IS
    // -----------------------------------------------------------------------------------
    echo "\n[B] WHAT THE SEND HANDLER WRITES NOW, UNDER STRICT MODE\n";

    DB::purge('mig02_strict');
    config(['database.default' => 'mig02_strict']);

    // The real `customers` table, from the real migration, so the column's type is the
    // production one rather than one this script invented.
    $customersMigration = require __DIR__ . '/../../../../database/migrations/2023_12_15_112855_create_customers_table.php';
    $customersMigration->up();

    check(Schema::hasTable('customers'), 'the real customers migration ran on this server');

    $type = DB::selectOne(
        'SELECT COLUMN_TYPE AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$database, 'customers', 'password_otp']
    );

    check(
        $type !== null && str_starts_with(strtolower((string) $type->t), 'int'),
        'password_otp really is an integer column on this server',
        'information_schema said: ' . var_export($type->t ?? null, true)
    );

    // THE COLUMN NAMES ARE THE MIGRATION'S, not a guess: `customers` has `first_name`/`last_name`
    // and `status`, not `name` and `is_active` -- measured by reading the blueprint after an
    // insert built from the wrong names was refused here with "Unknown column 'name'", which is
    // itself a small reminder that this script talks to the real schema and not to SQLite's.
    $customerId = DB::table('customers')->insertGetId([
        'first_name' => 'MIG02',
        'last_name' => 'Probe',
        'email' => 'mig02-probe@example.test',
        'password' => Hash::make('OldPassw0rd!'),
        'mobile' => '0900000000',
        'store_id' => 1,
        'created_by' => 1,
        'status' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    check($customerId > 0, 'a customer row exists on this server to drive the flow against');

    // THE TWO WRITES THE SEND HANDLER NOW MAKES. Under strict mode, so a value the column
    // could not hold would raise here exactly as the old hash did in section A.
    $writeFailed = null;

    try {
        DB::table('customers')->where('id', $customerId)->update([
            'password_otp' => null,
            'password_otp_datetime' => now(),
        ]);
    } catch (\Throwable $e) {
        $writeFailed = $e->getMessage();
    }

    check($writeFailed === null, 'the fix\'s writes are accepted under STRICT_TRANS_TABLES', (string) $writeFailed);

    $row = DB::table('customers')->where('id', $customerId)->first(['password_otp', 'password_otp_datetime']);

    check($row !== null && $row->password_otp === null, 'password_otp holds NULL, not a coerced 0');
    check($row !== null && ! empty($row->password_otp_datetime), 'password_otp_datetime is stamped, which is what the verify step reads');

    // -----------------------------------------------------------------------------------
    // SECTION C -- THE CREDENTIAL ITSELF, END TO END, AGAINST THIS SERVER'S ROW
    // -----------------------------------------------------------------------------------
    echo "\n[C] THE CREDENTIAL, ISSUED AND VERIFIED AGAINST A ROW ON THIS SERVER\n";

    config(['cache.default' => 'array']);

    $customer = Customer::withoutGlobalScopes()->find($customerId);

    check($customer !== null, 'the customer row is readable through Eloquent on this server');

    $service = app(CustomerPasswordResetService::class);

    check($service->issueOtp($customer, 1, '123456'), 'the code is issued for a customer on this server');

    check(
        $service->verifyOtp($customer, 1, '654321') === null,
        'a WRONG code is refused'
    );

    check(
        is_string($service->verifyOtp($customer, 1, '123456')),
        'the RIGHT code verifies -- which is what no MySQL server could do before this change'
    );

    check(
        $service->verifyOtp($customer, 1, '123456') === null,
        'the code is SINGLE-USE: a second verification of the same code is refused'
    );

    // -----------------------------------------------------------------------------------
    // SECTION D -- AND NO SCHEMA MOVED
    // -----------------------------------------------------------------------------------
    echo "\n[D] NOTHING WAS MIGRATED TO MAKE ANY OF THAT TRUE\n";

    $after = DB::selectOne(
        'SELECT COLUMN_TYPE AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$database, 'customers', 'password_otp']
    );

    check(
        $after !== null && strtolower((string) $after->t) === strtolower((string) $type->t),
        'password_otp is the SAME type it was before -- the flow needs no migration',
        'before: ' . var_export($type->t ?? null, true) . ', after: ' . var_export($after->t ?? null, true)
    );

    check(
        $after !== null && str_starts_with(strtolower((string) $after->t), 'int'),
        'it is still an integer column, so a server that never applied the parked draft is now correct'
    );
} finally {
    config(['database.default' => 'mysql']);
    DB::connection('mig02_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
}

echo "\n" . str_repeat('=', 90) . "\n";
echo "checks: {$checks}   failures: " . count($failures) . "\n";

if ($failures !== []) {
    echo "\nFAILED:\n  - " . implode("\n  - ", $failures) . "\n";
    exit(1);
}

echo "\nEvery assertion held on {$version}.\n";
exit(0);
