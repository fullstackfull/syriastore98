<?php

/**
 * `SUPPORT-001` — VALIDATE `support_ticket_assignments` AND THE RESPONSE SLA ON A REAL MySQL.
 *
 * WHY THIS IS A SCRIPT AND NOT A PHPUNIT TEST. The Feature suite runs on SQLite `:memory:` and
 * `tests/Support/TestDatabaseGuard.php` aborts any PHPUnit run whose connection is not sqlite. The
 * questions below are all questions about the PRODUCTION engine, and SQLite can answer none of
 * them honestly:
 *
 *   1. **DOES THE UNIQUE KEY REALLY EXIST AS A UNIQUE KEY?** `support_ticket_assignments_ticket_unique`
 *      is what makes *"this ticket's assignee"* a question with one answer. The service reads before
 *      it writes, but two requests can both read "no row" and both insert — so the KEY is the
 *      guarantee and the check only keeps the common case away from it.
 *   2. **IS `response_due_at` SAFE FROM `explicit_defaults_for_timestamp`?** A `timestamp NOT NULL`
 *      with no default is promoted to `ON UPDATE CURRENT_TIMESTAMP` on a server with that setting
 *      off, so an unrelated UPDATE would silently move an SLA deadline. The column is nullable for
 *      that reason and this asserts the result rather than the intention — on SQLite there is no
 *      such promotion to observe.
 *   3. **IS `assigned_to` REALLY UNSIGNED?** SQLite accepts a negative integer in it.
 *   4. **DOES THE MEASURED STRUCTURE IN `SupportTicketAssignmentSchema` STILL MATCH THE MIGRATION?**
 *      That constant is a verbatim `SHOW CREATE TABLE`, and only this engine prints one.
 *
 * A conditionally-skipped test would also break the declared skip set in
 * `.github/known-test-outcomes.json`, which is the convention CLAUDE.md states.
 *
 * THE INSTRUMENT IS SELF-TESTED, because a harness that cannot fail proves nothing. CLAUDE.md
 * records four roster harnesses that asserted nothing against a running server, and
 * `verify-support001-ticket-reference-index-on-mysql.php` found two faults of its own —
 * among them exiting **0** on an uncaught `QueryException`. So this script installs an exception
 * handler that exits 1, and section [6] below **breaks the table on purpose** and requires the
 * guard to refuse it, naming the unique key.
 *
 * IT EXECUTES NOTHING AGAINST PRODUCTION. It creates and drops its own throwaway database, and the
 * name is required to contain `support001` or `verify`.
 *
 * HOW TO RUN. MariaDB's `root` authenticates by unix socket, so pass the socket rather than a TCP
 * host — PDO over `127.0.0.1` answers *"Access denied for user 'root'@'localhost'"* and that is not
 * a permissions bug:
 *
 *   SEC13_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   php tests/Support/Security/bin/verify-support001-assignment-sla-on-mysql.php
 *
 * Exit code 0 means every assertion held.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\SupportTicketAssignments;
use App\Support\Database\SupportTicketAssignmentSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$failures = [];
$checks = 0;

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

$database = getenv('SUPPORT001_MYSQL_DATABASE') ?: 'support001_assign_verify';

if (! str_contains($database, 'support001') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'support001' nor 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

/*
 * `SEC13_MYSQL_*` IS READ AS A FALLBACK ON PURPOSE: `run-mysql-verifications.sh` exports that
 * prefix for the whole roster, and a harness that cannot use the server it is handed is worse than
 * no harness -- CLAUDE.md records one printing "SKIP: no MySQL reachable" while the runner was
 * giving it a socket all along.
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
    // STRICT, deliberately: CLAUDE.md records a roster harness shipping `'strict' => false` and
    // hiding a real ONLY_FULL_GROUP_BY failure for nine days.
    'strict' => true,
    'engine' => null,
];

config([
    'database.connections.support001' => $base + ['database' => $database, 'url' => null],
    'database.connections.support001_root' => $base + ['database' => null],
]);

echo "SUPPORT-001 TICKET ASSIGNMENT AND RESPONSE SLA, AGAINST A REAL MySQL SERVER\n";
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
echo str_repeat('-', 86) . "\n";

// The migrations and the service use the bare facades, which resolve the DEFAULT connection.
config(['database.default' => 'support001']);
DB::setDefaultConnection('support001');
Schema::clearResolvedInstances();
DB::clearResolvedInstances();
app()->forgetInstance('db.schema');

$root = __DIR__ . '/../../../..';
$table = SupportTicketAssignmentSchema::TABLE;
$indexName = 'support_ticket_assignments_ticket_unique';

$indexNames = static function () use ($table): array {
    return array_map(static fn ($i) => (string) ($i['name'] ?? ''), Schema::getIndexes($table));
};

$showCreate = static function () use ($table): string {
    $row = (array) DB::selectOne("SHOW CREATE TABLE `{$table}`");

    return (string) ($row['Create Table'] ?? '');
};

$loadAssignmentMigration = static function () use ($root) {
    return require $root
        . '/database/migrations/2026_12_05_000300_create_support_ticket_assignments_table.php';
};

echo "\n[0] Preconditions\n";

check(
    DB::connection()->getDriverName() === 'mysql',
    'the default connection resolves to MySQL, so the migration under test runs against it',
    'driver is ' . DB::connection()->getDriverName()
);
check(
    str_contains($sqlMode, 'STRICT_TRANS_TABLES'),
    'the session is STRICT, so a value this column cannot hold is an error and not a coercion',
    "sql_mode is {$sqlMode}"
);
check(! Schema::hasTable($table), 'the table does not exist yet, so section [1] really creates it');

// ---------------------------------------------------------------------------------------
echo "\n[1] The repository's own migrations build the desk\n";
// ---------------------------------------------------------------------------------------

/*
 * ORDER MATTERS AND THE ERROR IS OPAQUE: `support_tickets` has a foreign key to `customers`, so
 * building it first fails with errno 150 and says nothing about which table is missing. The
 * ticket-reference harness records the same ordering for the same reason.
 */
(require $root . '/database/migrations/2023_12_15_112855_create_customers_table.php')->up();
(require $root . '/database/migrations/2024_01_25_072330_create_support_tickets_table.php')->up();
(require $root . '/database/migrations/2024_01_25_072513_create_support_conversions_table.php')->up();

check(Schema::hasTable('support_tickets'), 'support_tickets was built from its own create migration');
check(Schema::hasTable('support_conversions'), 'support_conversions was built from its own create migration');

$newTicket = static function (?int $storeId = 1): int {
    return (int) DB::table('support_tickets')->insertGetId([
        'store_id' => $storeId,
        'ticket_id' => 'T-' . bin2hex(random_bytes(4)),
        'title' => 'A ticket',
        'description' => 'A body',
        'status' => 'open',
        'created_by' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
};

$ticketA = $newTicket(1);
$ticketB = $newTicket(1);
$ticketNullStore = $newTicket(null);
$ticketNullStore2 = $newTicket(null);

// ---------------------------------------------------------------------------------------
echo "\n[2] The migration under test\n";
// ---------------------------------------------------------------------------------------

$loadAssignmentMigration()->up();

check(Schema::hasTable($table), 'the migration created support_ticket_assignments');
check(in_array($indexName, $indexNames(), true),
    "the UNIQUE key `{$indexName}` is present -- the integrity guarantee, not an optimisation",
    'indexes are: ' . implode(', ', $indexNames()));
check(in_array('support_ticket_assignments_store_assignee_index', $indexNames(), true),
    'the store+assignee index is present ("what is on this person\'s desk")');
check(in_array('support_ticket_assignments_store_due_index', $indexNames(), true),
    'the store+deadline index is present ("what is due in this store")');

$differences = SupportTicketAssignmentSchema::differences();
check($differences === [],
    'the live structure matches SupportTicketAssignmentSchema::MEASURED field for field',
    $differences === [] ? '' : implode(' | ', $differences));

check(
    SupportTicketAssignmentSchema::render('utf8mb4', 'utf8mb4_general_ci')
        !== SupportTicketAssignmentSchema::MEASURED,
    'the charset/collation substitution really changes the measured text, so the guard is not '
        . 'silently comparing a literal'
);

// ---------------------------------------------------------------------------------------
echo "\n[3] One assignee per ticket -- the engine refuses the second\n";
// ---------------------------------------------------------------------------------------

$insertRaw = static function (int $ticketId, ?int $storeId = 1, int $assignee = 7) use ($table) {
    return DB::table($table)->insert([
        'store_id' => $storeId,
        'support_ticket_id' => $ticketId,
        'assigned_to' => $assignee,
        'assigned_by' => 3,
        'response_due_at' => now()->addDay(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
};

$insertRaw($ticketA);
check(DB::table($table)->where('support_ticket_id', $ticketA)->count() === 1,
    'a first assignment is stored');

try {
    $insertRaw($ticketA, 1, 9);
    bad('MySQL refuses a SECOND assignment for the same ticket',
        'the duplicate was ACCEPTED, so one ticket can hold two owners and the desk shows '
        . 'whichever the engine returns first');
} catch (QueryException $e) {
    check(
        ($e->errorInfo[0] ?? '') === '23000',
        'MySQL refuses a SECOND assignment for the same ticket with SQLSTATE 23000',
        'SQLSTATE was ' . ($e->errorInfo[0] ?? '?') . ': ' . $e->getMessage()
    );
}

/*
 * THE CONTROL, WITHOUT WHICH THE CHECK ABOVE WOULD PASS ON AN INDEX THAT REFUSED EVERYTHING.
 */
$insertRaw($ticketB);
check(DB::table($table)->where('support_ticket_id', $ticketB)->count() === 1,
    'a DIFFERENT ticket is still assignable -- the key constrains the ticket, not the table');

// ---------------------------------------------------------------------------------------
echo "\n[4] Null-store tickets, which are the oldest rows and must stay assignable\n";
// ---------------------------------------------------------------------------------------

$insertRaw($ticketNullStore, null);
$insertRaw($ticketNullStore2, null);

check(DB::table($table)->whereNull('store_id')->count() === 2,
    'TWO assignments with a NULL store are both stored -- `support_tickets.store_id` is nullable '
    . 'and `ownedTicket()` reads `orWhereNull(store_id)`, so these rows exist in the product');

// ---------------------------------------------------------------------------------------
echo "\n[5] The SLA deadline cannot be moved by an unrelated write\n";
// ---------------------------------------------------------------------------------------

$ddl = $showCreate();
$dueLine = '';
foreach (preg_split('/\R/', $ddl) as $line) {
    if (str_contains($line, '`response_due_at`')) {
        $dueLine = trim($line);
    }
}

check($dueLine !== '', 'the `response_due_at` column is in SHOW CREATE TABLE', $ddl);
check(
    stripos($dueLine, 'on update') === false,
    'the deadline column carries NO `ON UPDATE CURRENT_TIMESTAMP`, so the '
        . '`explicit_defaults_for_timestamp` promotion did not happen',
    $dueLine
);

$before = DB::table($table)->where('support_ticket_id', $ticketB)->value('response_due_at');
DB::table($table)->where('support_ticket_id', $ticketB)->update(['assigned_to' => 11]);
$after = DB::table($table)->where('support_ticket_id', $ticketB)->value('response_due_at');

check((string) $before === (string) $after,
    'an UPDATE to another column leaves the deadline byte-identical',
    "before={$before} after={$after}");

// ---------------------------------------------------------------------------------------
echo "\n[6] `assigned_to` is UNSIGNED, which SQLite cannot show\n";
// ---------------------------------------------------------------------------------------

try {
    $insertRaw($newTicket(1), 1, -5);
    bad('a NEGATIVE assignee id is refused', 'it was accepted, so the column is not unsigned');
} catch (QueryException $e) {
    ok('a NEGATIVE assignee id is refused by the engine under STRICT mode');
}

// ---------------------------------------------------------------------------------------
echo "\n[7] THE INSTRUMENT'S OWN SELF-TEST -- break the table and require a refusal\n";
// ---------------------------------------------------------------------------------------

/*
 * A GUARD THAT CANNOT FAIL IS NOT A GUARD. The ticket-reference harness reported 26 PASS with its
 * refusal deleted, because the engine's own error happened to contain the string it was matching.
 * So the unique key is dropped here on purpose and the guard must name it.
 */
DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$indexName}`");

$broken = SupportTicketAssignmentSchema::differences();
check($broken !== [], 'with the unique key dropped, the guard reports a disagreement');
check(
    implode(' | ', $broken) !== '' && str_contains(implode(' | ', $broken), $indexName),
    'and the disagreement NAMES the missing unique key, rather than saying something is wrong',
    implode(' | ', $broken)
);

$threw = null;
try {
    SupportTicketAssignmentSchema::assertCompatible();
} catch (\Throwable $e) {
    $threw = $e;
}

check($threw instanceof \RuntimeException && ! $threw instanceof QueryException,
    'assertCompatible() THROWS a RuntimeException on the broken table',
    $threw === null ? 'it returned normally' : get_class($threw));
check($threw !== null && str_contains($threw->getMessage(), 'was NOT recorded'),
    'and the refusal says the migration was not recorded, so migrate:status keeps telling the truth',
    $threw === null ? '' : $threw->getMessage());

/*
 * AND THE MIGRATION ITSELF REFUSES RATHER THAN SILENTLY RETURNING. This is the blind-early-return
 * trap: `hasTable()` is true, so a bare guard would record the migration as Ran against a table
 * with no unique key -- one ticket, two owners, permanently and invisibly.
 */
$migrationThrew = null;
try {
    $loadAssignmentMigration()->up();
} catch (\Throwable $e) {
    $migrationThrew = $e;
}

check($migrationThrew instanceof \RuntimeException,
    'the MIGRATION refuses a table that exists but is not the one it creates',
    $migrationThrew === null ? 'up() returned normally on a broken table' : get_class($migrationThrew));

DB::statement("ALTER TABLE `{$table}` ADD UNIQUE KEY `{$indexName}` (`support_ticket_id`)");
check(SupportTicketAssignmentSchema::differences() === [],
    'with the key restored the guard is satisfied again, so section [7] proved a real difference '
    . 'and not a permanently broken comparison');

// ---------------------------------------------------------------------------------------
echo "\n[8] Idempotence, and the documented no-op rollback\n";
// ---------------------------------------------------------------------------------------

$rowsBefore = DB::table($table)->count();
$loadAssignmentMigration()->up();
check(Schema::hasTable($table) && DB::table($table)->count() === $rowsBefore,
    'a second up() on the correct table changes nothing and does not throw');

$loadAssignmentMigration()->down();
check(Schema::hasTable($table),
    'down() is a DOCUMENTED NO-OP: the table is still there, because dropping it would destroy '
    . 'every open ticket\'s owner and deadline and nothing derives them');
check(DB::table($table)->count() === $rowsBefore, 'and down() destroyed no rows');

// ---------------------------------------------------------------------------------------
echo "\n[9] The service against the real engine, end to end\n";
// ---------------------------------------------------------------------------------------

DB::table($table)->delete();
$ticketS = $newTicket(4);

Carbon::setTestNow(Carbon::parse('2026-12-05 09:00:00'));
SupportTicketAssignments::assign($ticketS, 4, 21, 3, 4);

$row = DB::table($table)->where('support_ticket_id', $ticketS)->first();
check($row !== null && (int) $row->assigned_to === 21, 'assign() wrote the row on MySQL');
check($row !== null && str_starts_with((string) $row->response_due_at, '2026-12-05 13:00:00'),
    'the four-hour window landed on the right absolute moment',
    $row === null ? '' : (string) $row->response_due_at);

$createdAt = (string) $row->created_at;

Carbon::setTestNow(Carbon::parse('2026-12-05 11:00:00'));
SupportTicketAssignments::assign($ticketS, 4, 22, 3, 8);
$row = DB::table($table)->where('support_ticket_id', $ticketS)->first();

check(DB::table($table)->where('support_ticket_id', $ticketS)->count() === 1,
    're-assignment UPDATED the one row rather than inserting a second');
check((int) $row->assigned_to === 22, 'and the new owner is stored');
check((string) $row->created_at === $createdAt,
    'and `created_at` -- when the ticket FIRST got an owner -- was not rewritten, which is the '
    . 'defect `updateOrInsert()` produced in ReturnInspection',
    "was {$createdAt}, now {$row->created_at}");

Carbon::setTestNow(Carbon::parse('2026-12-05 12:00:00'));
check(SupportTicketAssignments::slaStateFor($ticketS)['state'] === 'pending',
    'inside the window with no merchant reply, the state is `pending`',
    SupportTicketAssignments::slaStateFor($ticketS)['state']);

DB::table('support_conversions')->insert([
    'ticket_id' => $ticketS,
    'description' => 'Chasing this up.',
    'attachments' => '[]',
    // THE SHOPPER's reply: `sender` is the literal string `user`.
    'sender' => 'user',
    'store_id' => 4,
    'created_at' => '2026-12-05 12:30:00',
    'updated_at' => '2026-12-05 12:30:00',
]);

Carbon::setTestNow(Carbon::parse('2026-12-05 20:00:00'));
check(SupportTicketAssignments::slaStateFor($ticketS)['state'] === 'breached',
    'the SHOPPER\'s own reply does not satisfy the merchant\'s SLA -- past the window it is '
    . '`breached`, not `met`',
    SupportTicketAssignments::slaStateFor($ticketS)['state']);

DB::table('support_conversions')->insert([
    'ticket_id' => $ticketS,
    'description' => 'A replacement is on its way.',
    'attachments' => '[]',
    // THE MERCHANT's reply: `sender` is the replying user's id.
    'sender' => '22',
    'store_id' => 4,
    'created_at' => '2026-12-05 13:00:00',
    'updated_at' => '2026-12-05 13:00:00',
]);

Carbon::setTestNow(Carbon::parse('2026-12-09 20:00:00'));
check(SupportTicketAssignments::slaStateFor($ticketS)['state'] === 'met',
    'a merchant reply inside the window is `met`, and stays `met` four days later -- a state read '
    . 'from the clock alone would say `breached` here',
    SupportTicketAssignments::slaStateFor($ticketS)['state']);

SupportTicketAssignments::forget($ticketS);
check(DB::table($table)->where('support_ticket_id', $ticketS)->count() === 0,
    'forget() removes the assignment, which is what ticket deletion calls');
check(SupportTicketAssignments::slaStateFor($ticketS)['state'] === 'unassigned',
    'and the ticket then reads as `unassigned`');

Carbon::setTestNow();

// ---------------------------------------------------------------------------------------
echo "\n[10] Tear down\n";
// ---------------------------------------------------------------------------------------

DB::disconnect('support001');
DB::connection('support001_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
ok("dropped the throwaway database `{$database}`");

echo "\n" . str_repeat('=', 86) . "\n";
echo "checks: {$checks}   failures: " . count($failures) . "\n\n";

if ($failures !== []) {
    echo "FAILED:\n";
    foreach ($failures as $i => $failure) {
        echo '  ' . ($i + 1) . ". {$failure}\n";
    }
    exit(1);
}

echo "ALL ASSERTIONS HELD on {$version}.\n";
exit(0);
