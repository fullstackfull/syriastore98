<?php

/**
 * `SUPPORT-001` — VALIDATE THE PREPARED `support_tickets.ticket_id` UNIQUE INDEX ON A REAL MySQL.
 *
 * WHY THIS IS A SCRIPT AND NOT A PHPUNIT TEST. The Feature suite runs on SQLite, and the two
 * questions that decide whether this index is safe to put to the owner are both questions about
 * MySQL:
 *
 *   1. **DOES A UNIQUE INDEX TREAT NULLS AS DISTINCT?** The column is `nullable()` and null-store,
 *      null-reference rows demonstrably exist. If MySQL folded NULLs together, this index would
 *      refuse every ticket after the first null-referenced one — and the whole case for a GLOBAL
 *      index rather than `(store_id, ticket_id)` rests on the NULL rule.
 *   2. **DOES THE GUARD REALLY FIRE BEFORE THE ENGINE DOES?** The migration measures duplicates and
 *      throws, naming them, so that a deployment stops with a useful message rather than with
 *      `SQLSTATE 23000 Duplicate entry '…' for key …`, which names one example value. That ordering
 *      can only be observed against an engine that would really refuse.
 *
 * A conditionally-skipped test would also break the declared skip set in
 * `.github/known-test-outcomes.json`, which is the convention CLAUDE.md states: *"Evidence that
 * cannot live in the suite goes in `tests/Support/Security/bin/` as an executable script stating
 * its own preconditions."*
 *
 * WHAT IT ESTABLISHES, by execution rather than by argument:
 *   1. the real `support_tickets` table built from the repository's OWN create migration;
 *   2. that the prepared migration creates a UNIQUE index named `support_tickets_ticket_id_unique`;
 *   3. that MySQL then refuses a duplicate reference with SQLSTATE 23000;
 *   4. that two DIFFERENT references are still both accepted (the negative direction, without which
 *      an index that refused everything would pass check 3);
 *   5. that SEVERAL NULL references are accepted, which is the premise the global index rests on;
 *   6. that the composite `(store_id, ticket_id)` would NOT have constrained the null-store rows —
 *      measured, because it is the design claim the migration's docblock makes;
 *   7. that on a table already holding duplicates the migration THROWS, naming them, and leaves no
 *      index behind, so a retry after the owner's data decision is clean;
 *   8. that `down()` removes the index and changes no stored reference;
 *   9. that `up()` is idempotent and `down()` tolerates the index's absence.
 *
 * IT EXECUTES NOTHING AGAINST PRODUCTION. It creates and drops its own throwaway database, and the
 * name is required to contain `support001` or `verify` as a guard against being pointed anywhere
 * real.
 *
 * HOW TO RUN. MariaDB's `root` authenticates by unix socket, so pass the socket rather than a TCP
 * host — CLAUDE.md records PDO over `127.0.0.1` answering *"Access denied for user
 * 'root'@'localhost'"* and that reading like a permissions failure when it is not:
 *
 *   SEC13_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   php tests/Support/Security/bin/verify-support001-ticket-reference-index-on-mysql.php
 *
 * Exit code 0 means every assertion held.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$failures = [];
$checks = 0;

/*
 * AN UNCAUGHT THROWABLE MUST NOT EXIT 0, AND IT DID.
 *
 * Measured while writing this harness: a `QueryException` from the create migration was rendered
 * by Laravel's console error handler and the process still exited **0**, so the roster would have
 * recorded a crash as a pass. CLAUDE.md records four harnesses that sat on the roster asserting
 * nothing; this is the same class of fault arriving through the exception path rather than through
 * a skip. The handler below makes a crash exit 1 and say so.
 */
set_exception_handler(static function (\Throwable $e): void {
    fwrite(STDERR, "\nCRASHED before the assertions finished: "
        . get_class($e) . ': ' . $e->getMessage() . "\n"
        . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
});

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

$database = getenv('SUPPORT001_MYSQL_DATABASE') ?: 'support001_verify';

if (! str_contains($database, 'support001') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'support001' nor 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

/*
 * `SEC13_MYSQL_*` IS READ AS A FALLBACK ON PURPOSE. `run-mysql-verifications.sh` exports that
 * prefix for the whole roster, and CLAUDE.md records four harnesses that sat on the roster
 * asserting nothing because each insisted on its own connection details -- one of them printing
 * *"SKIP: no MySQL reachable at 127.0.0.1"* while the runner was handing it a socket all along.
 * A harness that cannot use the server it is given is worse than no harness.
 */
$socket = getenv('SUPPORT001_MYSQL_SOCKET') ?: (getenv('SEC13_MYSQL_SOCKET') ?: '');
$host = getenv('SUPPORT001_MYSQL_HOST') ?: (getenv('SEC13_MYSQL_HOST') ?: '127.0.0.1');
$port = getenv('SUPPORT001_MYSQL_PORT') ?: (getenv('SEC13_MYSQL_PORT') ?: '3306');
$username = getenv('SUPPORT001_MYSQL_USERNAME') ?: (getenv('SEC13_MYSQL_USERNAME') ?: 'root');
$password = getenv('SUPPORT001_MYSQL_PASSWORD');
$password = $password === false ? (getenv('SEC13_MYSQL_PASSWORD') ?: '') : $password;

$base = [
    'driver' => 'mysql',
    'host' => $host,
    'port' => $port,
    'unix_socket' => $socket,
    'username' => $username,
    'password' => $password,
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'prefix_indexes' => true,
    // STRICT, deliberately. CLAUDE.md records a roster harness shipping `'strict' => false` and
    // hiding a real `ONLY_FULL_GROUP_BY` failure for nine days.
    'strict' => true,
    'engine' => null,
];

config([
    'database.connections.support001' => $base + ['database' => $database, 'url' => null],
    'database.connections.support001_root' => $base + ['database' => null],
]);

echo "SUPPORT-001 TICKET-REFERENCE UNIQUE INDEX, AGAINST A REAL MySQL SERVER\n";
echo str_repeat('=', 86) . "\n";

try {
    $version = DB::connection('support001_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nCould not reach MySQL: " . $e->getMessage() . "\n"
        . "Pass SUPPORT001_MYSQL_SOCKET or SEC13_MYSQL_SOCKET (MariaDB's root authenticates by\n"
        . "unix socket, so a TCP host answers 'Access denied' and that is not a permissions bug).\n");
    exit(3);
}

DB::connection('support001_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('support001_root')->statement(
    "CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
);

$sqlMode = DB::connection('support001')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;

echo "server      : {$version}\n";
echo "database    : {$database}  (created by this script, dropped at the end)\n";
echo "sql_mode    : {$sqlMode}\n";
echo "strict?     : " . (str_contains($sqlMode, 'STRICT_TRANS_TABLES') ? 'YES' : 'no') . "\n";
echo str_repeat('-', 86) . "\n";

// The migrations under test use the bare Schema/DB facades, which resolve the DEFAULT connection.
$previousDefault = config('database.default');
config(['database.default' => 'support001']);
DB::setDefaultConnection('support001');
Schema::clearResolvedInstances();
DB::clearResolvedInstances();
app()->forgetInstance('db.schema');

check(
    DB::connection()->getDriverName() === 'mysql',
    'the default connection resolves to MySQL, so the migrations under test run against it',
    'driver is ' . DB::connection()->getDriverName()
);

$root = __DIR__ . '/../../../..';
$indexName = 'support_tickets_ticket_id_unique';

$indexNames = static function () use ($indexName): array {
    return array_map(
        static fn ($i) => (string) ($i['name'] ?? ''),
        Schema::getIndexes('support_tickets')
    );
};

$insert = static function (array $overrides = []) {
    return DB::table('support_tickets')->insert(array_merge([
        'ticket_id' => null,
        'title' => 'A ticket',
        'description' => 'Something is wrong.',
        'status' => 'open',
        // `customer_id` carries a real foreign key onto `customers`; NULL is allowed and is what
        // this harness uses, because the index under test has nothing to do with the shopper.
        'customer_id' => null,
        'store_id' => null,
        'created_by' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides));
};

// ---------------------------------------------------------------------------------------

echo "\n[1] Build `support_tickets` from the repository's own create migration\n";

/*
 * `customers` FIRST, because `support_tickets.customer_id` carries a real foreign key onto it and
 * MySQL refuses the whole CREATE with errno 150 when the referenced table is absent. SQLite builds
 * the table and only enforces the constraint on insert, which is why this ordering is a MySQL fact
 * rather than a tidiness choice -- the same affinity-and-enforcement gap CLAUDE.md records.
 */
$customers = require $root . '/database/migrations/2023_12_15_112855_create_customers_table.php';
$customers->up();

check(Schema::hasTable('customers'), '`customers` exists, so the foreign key can be formed');

$create = require $root . '/database/migrations/2024_01_25_072330_create_support_tickets_table.php';
$create->up();

check(Schema::hasTable('support_tickets'), '`support_tickets` exists, built by the create migration');
check(Schema::hasColumn('support_tickets', 'ticket_id'), '`ticket_id` exists');
check(
    ! in_array($indexName, $indexNames(), true),
    'and it carries NO unique index to begin with, which is the defect SUPPORT-001 records'
);

$ddl = (array) DB::selectOne('SHOW CREATE TABLE `support_tickets`');
$ddl = (string) (array_values($ddl)[1] ?? '');

check(
    str_contains($ddl, '`ticket_id` varchar') && str_contains($ddl, 'DEFAULT NULL'),
    '`ticket_id` is a NULLABLE varchar on MySQL, so the NULL rule below is the one that matters'
);

// ---------------------------------------------------------------------------------------

echo "\n[2] The prepared migration creates the unique index\n";

$migration = require $root
    . '/database/migrations/2026_12_04_000100_add_unique_index_to_support_tickets_ticket_id.php';

$migration->up();

check(in_array($indexName, $indexNames(), true), "a UNIQUE index named `{$indexName}` now exists");

$ddl = (array) DB::selectOne('SHOW CREATE TABLE `support_tickets`');
$ddl = (string) (array_values($ddl)[1] ?? '');

check(
    str_contains($ddl, "UNIQUE KEY `{$indexName}` (`ticket_id`)"),
    'and MySQL reports it as UNIQUE on `ticket_id` ALONE, not as a composite',
    'SHOW CREATE TABLE did not contain the expected UNIQUE KEY clause'
);

// ---------------------------------------------------------------------------------------

echo "\n[3] The engine refuses a duplicate reference\n";

$insert(['ticket_id' => '1700000000-A1B2C3']);

$state = null;

try {
    $insert(['ticket_id' => '1700000000-A1B2C3']);
} catch (QueryException $e) {
    $state = (string) ($e->errorInfo[0] ?? '');
}

check($state === '23000', 'a second row with the same reference is refused with SQLSTATE 23000',
    'got ' . var_export($state, true));
check(
    DB::table('support_tickets')->where('ticket_id', '1700000000-A1B2C3')->count() === 1,
    'and the refused row is not in the table'
);

// ---------------------------------------------------------------------------------------

echo "\n[4] The negative direction: different references are both accepted\n";

$insert(['ticket_id' => '1700000000-D4E5F6']);
$insert(['ticket_id' => '1700000001-A1B2C3']);

check(
    DB::table('support_tickets')->whereIn('ticket_id', [
        '1700000000-A1B2C3', '1700000000-D4E5F6', '1700000001-A1B2C3',
    ])->count() === 3,
    'three distinct references coexist, so the index constrains duplicates and nothing else'
);

// ---------------------------------------------------------------------------------------

echo "\n[5] NULLs are distinct, which is the premise the GLOBAL index rests on\n";

$insert(['ticket_id' => null]);
$insert(['ticket_id' => null]);
$insert(['ticket_id' => null]);

check(
    DB::table('support_tickets')->whereNull('ticket_id')->count() === 3,
    'three rows with NO reference are all admitted under a UNIQUE index on a nullable column'
);

// ---------------------------------------------------------------------------------------

echo "\n[6] The composite `(store_id, ticket_id)` would NOT have constrained the null-store rows\n";

/*
 * THE DESIGN CLAIM, MEASURED. The migration's docblock argues that `(store_id, ticket_id)` is
 * WEAKER than the global index in exactly the population that has the problem, because
 * `store_id` is nullable and MySQL permits unlimited duplicate tuples where any member is NULL.
 * That is an engine claim and it is asserted here rather than asserted in prose.
 */
DB::statement('CREATE TABLE `composite_probe` LIKE `support_tickets`');
DB::statement('ALTER TABLE `composite_probe` DROP INDEX `' . $indexName . '`');
DB::statement('ALTER TABLE `composite_probe` ADD UNIQUE KEY `probe_store_ticket` (`store_id`, `ticket_id`)');

$compositeProbe = static function (array $overrides) {
    return DB::table('composite_probe')->insert(array_merge([
        'ticket_id' => null,
        'title' => 'A ticket',
        'description' => null,
        'status' => 'open',
        'customer_id' => null,
        'store_id' => null,
        'created_by' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides));
};

$compositeAdmittedADuplicate = true;

try {
    $compositeProbe(['store_id' => null, 'ticket_id' => '1700000000-COLLIDE']);
    $compositeProbe(['store_id' => null, 'ticket_id' => '1700000000-COLLIDE']);
} catch (QueryException $e) {
    $compositeAdmittedADuplicate = false;
}

check(
    $compositeAdmittedADuplicate
        && DB::table('composite_probe')->where('ticket_id', '1700000000-COLLIDE')->count() === 2,
    'the composite index ADMITS two identical references on null-store rows, which is why the '
    . 'prepared index is global',
    'the composite refused the duplicate, so the migration docblock\'s reasoning needs revisiting'
);

// And the global index on the real table refuses the very same pair.
$globalRefusedTheSamePair = false;
$insert(['store_id' => null, 'ticket_id' => '1700000000-COLLIDE']);

try {
    $insert(['store_id' => null, 'ticket_id' => '1700000000-COLLIDE']);
} catch (QueryException $e) {
    $globalRefusedTheSamePair = true;
}

check(
    $globalRefusedTheSamePair,
    'while the global index refuses that same pair -- the two readings really do disagree'
);

DB::statement('DROP TABLE `composite_probe`');

// ---------------------------------------------------------------------------------------

echo "\n[7] On a table already holding duplicates, the migration refuses and names them\n";

$migration->down();
check(! in_array($indexName, $indexNames(), true), 'the index is off, as on a table that never had it');

$insert(['ticket_id' => '1699999999-HISTORIC']);
$insert(['ticket_id' => '1699999999-HISTORIC']);

check(
    DB::table('support_tickets')->where('ticket_id', '1699999999-HISTORIC')->count() === 2,
    'premise: the table really holds the historic duplicate the guard is about'
);

$thrown = null;

try {
    $migration->up();
} catch (\Throwable $e) {
    $thrown = $e;
}

check($thrown !== null, 'the migration THROWS rather than creating the index or skipping silently');

/*
 * THE EXCEPTION'S TYPE IS THE DISCRIMINATOR, AND A MESSAGE ASSERTION WAS NOT.
 *
 * Measured by self-test: with `refuseIfDuplicatesExist()` DELETED this harness still reported 26
 * PASS and 0 failures. `CREATE UNIQUE INDEX` on a duplicated column makes MySQL answer
 * `Duplicate entry '1699999999-HISTORIC' for key '…'` -- which CONTAINS the very value the old
 * assertion looked for, so the guard's refusal and the engine's failure were indistinguishable.
 * CLAUDE.md names exactly this: *"The test cannot tell the two readings apart … ask what input
 * would make the two behaviours disagree."* What disagrees is the TYPE and the explanation: the
 * guard throws a plain `RuntimeException` that says whose decision this is, the engine throws a
 * `QueryException` that says only that a key was duplicated. SQLite hid it from the PHPUnit test
 * for an unrelated reason -- its message is `UNIQUE constraint failed: support_tickets.ticket_id`
 * and quotes no value -- which is the affinity gap arriving in the instrument rather than the code.
 */
check(
    $thrown instanceof \RuntimeException && ! $thrown instanceof QueryException,
    'and it is the MIGRATION\'S OWN refusal, not the engine\'s -- the guard ran BEFORE the DDL',
    $thrown === null ? 'nothing was thrown' : 'got ' . get_class($thrown)
);
check(
    $thrown !== null && str_contains($thrown->getMessage(), 'DATA decision'),
    'and the message says the fate of an issued reference is the owner\'s decision, which is the '
    . 'whole reason for measuring before writing',
    $thrown === null ? 'nothing was thrown' : $thrown->getMessage()
);
check(
    $thrown !== null && str_contains($thrown->getMessage(), '1699999999-HISTORIC'),
    'and it NAMES the duplicated reference'
);
check(
    ! in_array($indexName, $indexNames(), true),
    'and it left no index behind, so a retry after the owner\'s data decision is clean'
);

// ---------------------------------------------------------------------------------------

echo "\n[8] `down()` removes the index and changes no stored reference\n";

DB::table('support_tickets')->where('ticket_id', '1699999999-HISTORIC')->limit(1)->delete();

check(
    DB::table('support_tickets')->where('ticket_id', '1699999999-HISTORIC')->count() === 1,
    'premise: the owner\'s data decision stands in as "keep one", so the table is now clean'
);

$migration->up();
check(in_array($indexName, $indexNames(), true), 'the migration now succeeds on the cleaned table');

$before = DB::table('support_tickets')->orderBy('id')->pluck('ticket_id')->all();

$migration->down();

check(! in_array($indexName, $indexNames(), true), 'down() removed the index');
check(
    DB::table('support_tickets')->orderBy('id')->pluck('ticket_id')->all() === $before,
    'and every stored reference is byte-identical afterwards -- dropping an index destroys no rows'
);

// ---------------------------------------------------------------------------------------

echo "\n[9] Idempotence in both directions\n";

$migration->down();
ok('a second down() on a table with no such index is a no-op rather than an error');

$migration->up();
$migration->up();

check(
    count(array_filter($indexNames(), static fn ($n) => $n === $indexName)) === 1,
    'a second up() neither throws nor creates the index twice'
);

// ---------------------------------------------------------------------------------------

echo "\n[10] Tear down\n";

DB::connection('support001')->disconnect();
DB::connection('support001_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
ok("dropped the throwaway database `{$database}`");

config(['database.default' => $previousDefault]);
DB::setDefaultConnection($previousDefault);

echo "\n" . str_repeat('=', 86) . "\n";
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
