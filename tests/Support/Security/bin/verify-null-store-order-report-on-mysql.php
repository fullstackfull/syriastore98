<?php

/**
 * `P1-PLT-02` — THE NULL-STORE ORDER REPORT, AGAINST A REAL MySQL SERVER, UNDER BOTH sql_modes.
 * =================================================================================================
 *
 * WHY A MySQL HARNESS FOR A COUNTING SCRIPT. The row's outstanding criterion is
 * *"Existing NULL-store rows are COUNTED and reported (not modified)"*, and the run that satisfies
 * it is an operator's, **against production, which is MySQL**. `NullStoreOrderReportScriptTest`
 * proves the script's logic and its read-only behaviour on SQLite, which is where the suite lives —
 * but SQLite accepts SQL that MySQL refuses, and this repository has a measured instance of exactly
 * that class in the same phase: `P05-GATE-01`'s settlement leg died with
 * `SQLSTATE 1463 Non-grouping field … used in HAVING clause` on MariaDB while passing on SQLite
 * every time. `report-null-store-orders.php` issues a `GROUP BY payment_type, payment_status` with
 * a `count(*)` projection and two aggregates over a nullable column, so the question "is this
 * accepted under `ONLY_FULL_GROUP_BY`?" is a real one and cannot be answered by argument.
 *
 * WHAT THIS ESTABLISHES BY EXECUTION:
 *
 *   1. Every statement the script issues is ACCEPTED by a real server under a sql_mode that
 *      INCLUDES `ONLY_FULL_GROUP_BY` — the mode a production MySQL 8 has on by default.
 *   2. The same figures come back under a DELIBERATELY EMPTY mode, so the result is a property of
 *      the data and not of the session.
 *   3. It counts `store_id IS NULL` **and** `store_id = 0`, and does not count a real store's order.
 *      On MySQL, not on type-affinity SQLite.
 *   4. IT MODIFIES NOTHING: every row of the table is hashed before and after, so a repair shows up
 *      as loudly as a deletion. Repairing these rows is the owner's decision and the script's own
 *      closing line says so.
 *   5. The exit codes an operator will act on: 0 with a figure, and 2 — naming the connection — when
 *      pointed at a database with no `orders` table, rather than a reassuring zero from the wrong
 *      place.
 *
 * AND ONE FINDING THE HARNESS EXISTS TO KEEP VISIBLE: **this application's `mysql` connection ships
 * `'strict' => false`** (`config/database.php`), and Laravel implements that by issuing
 * `set session sql_mode='NO_ENGINE_SUBSTITUTION'` — so it does not merely decline to add
 * `ONLY_FULL_GROUP_BY`, it actively REMOVES whatever the server had. An operator who runs the
 * report through `DB_CONNECTION=mysql` therefore measures under a weakened mode no matter how the
 * server is configured, while `DB_CONNECTION=mariadb` ships `'strict' => true`. That is why this
 * script sets the mode itself on its own two connections and prints what it set, instead of
 * inheriting either: a harness that merely connects measures whichever mode it happened to get,
 * which is how a predecessor in this directory decayed into a green no-op.
 *
 * WHAT IT DOES NOT ESTABLISH, STATED SO THE PASS IS NOT OVER-READ. The `orders` table here is built
 * from the REAL `2024_01_23_061635_create_orders_table` migration, so the column types are the
 * product's own — but the database holds nothing else, so this is not a rehearsal of a production
 * run and the production FIGURE remains unmeasured and the owner's. This proves the instrument, on
 * the engine the instrument will be used on.
 *
 * HOW TO RUN. Point it at any throwaway MySQL you control. It creates and drops its own database
 * and touches nothing else:
 *
 *   PLT02_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   PLT02_MYSQL_DATABASE=plt02_verify \
 *   PLT02_MYSQL_USERNAME=root \
 *   php tests/Support/Security/bin/verify-null-store-order-report-on-mysql.php
 *
 * or with PLT02_MYSQL_HOST / PLT02_MYSQL_PORT instead of a socket. MariaDB's `root` normally
 * authenticates by unix socket, so PDO over 127.0.0.1 answers "Access denied for user
 * 'root'@'localhost'" even when the CLI works — pass the socket.
 *
 * NEVER POINT IT AT THE DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and DROP
 * DATABASE, and refuses a database name containing neither 'plt02' nor 'verify'.
 *
 * Exit code 0 means every assertion held.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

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

// ---------------------------------------------------------------------------------------------
// PRECONDITIONS
// ---------------------------------------------------------------------------------------------

$database = getenv('PLT02_MYSQL_DATABASE') ?: 'plt02_verify';

if (! str_contains($database, 'plt02') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'plt02' nor 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

$socket = getenv('PLT02_MYSQL_SOCKET') ?: (getenv('MYSQL_SOCK') ?: '');
$host = getenv('PLT02_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('PLT02_MYSQL_PORT') ?: '3306';
$username = getenv('PLT02_MYSQL_USERNAME') ?: 'root';
$password = getenv('PLT02_MYSQL_PASSWORD');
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

config([
    'database.connections.plt02_root' => $base + ['database' => null, 'strict' => true],
    'database.connections.plt02_strict' => $base + ['database' => $database, 'strict' => true],
    'database.connections.plt02_loose' => $base + ['database' => $database, 'strict' => false, 'modes' => []],
]);

echo "P1-PLT-02 NULL-STORE ORDER REPORT, AGAINST A REAL MySQL SERVER\n";
echo str_repeat('=', 90) . "\n";

try {
    $version = DB::connection('plt02_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nCould not reach MySQL: " . $e->getMessage() . "\n"
        . "Set PLT02_MYSQL_SOCKET (or PLT02_MYSQL_HOST/PORT) to a throwaway server. MariaDB's root\n"
        . "usually authenticates by unix socket, so a TCP connection is refused even when the CLI works.\n");
    exit(3);
}

DB::connection('plt02_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('plt02_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$strictMode = DB::connection('plt02_strict')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;
$looseMode = DB::connection('plt02_loose')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;

echo "server       : {$version}\n";
echo "database     : {$database}  (created by this script, dropped at the end)\n";
echo "strict  conn : sql_mode = {$strictMode}\n";
echo "loose   conn : sql_mode = " . ($looseMode === '' ? '(empty)' : $looseMode) . "\n";
echo str_repeat('-', 90) . "\n";

/** Hash every row and the table's own DDL, so any write at all is visible. */
$fingerprint = function () use ($database): string {
    $rows = DB::connection('plt02_strict')->select('SELECT * FROM orders ORDER BY id');
    $ddl = DB::connection('plt02_strict')->selectOne('SHOW CREATE TABLE orders');

    return hash('sha256', serialize([$rows, (array) $ddl]));
};

/**
 * Run the report script in a child process against this database, on the named sql_mode.
 *
 * `strict` picks the application's `mariadb` connection (`'strict' => true`) and `loose` the
 * `mysql` one (`'strict' => false`), which is how the two modes are reached WITHOUT editing the
 * committed configuration -- and is the same choice an operator makes with DB_CONNECTION.
 */
$runReport = function (string $mode, ?string $overrideDatabase = null) use ($database, $socket, $host, $port, $username, $password): array {
    $script = __DIR__ . '/report-null-store-orders.php';

    $environment = [
        'DB_CONNECTION=' . ($mode === 'strict' ? 'mariadb' : 'mysql'),
        'DB_DATABASE=' . escapeshellarg($overrideDatabase ?? $database),
        'DB_HOST=' . escapeshellarg($host),
        'DB_PORT=' . escapeshellarg($port),
        'DB_SOCKET=' . escapeshellarg($socket),
        'DB_USERNAME=' . escapeshellarg($username),
        'DB_PASSWORD=' . escapeshellarg($password),
    ];

    $errors = tempnam(sys_get_temp_dir(), 'plt02-err-');

    exec(implode(' ', $environment) . ' php ' . escapeshellarg($script) . ' 2>' . escapeshellarg($errors), $output, $status);

    $stderr = (string) file_get_contents($errors);
    @unlink($errors);

    return [implode("\n", $output), $stderr, $status];
};

try {
    // -----------------------------------------------------------------------------------------
    echo "\n[1] THE REAL `orders` TABLE EXISTS ON THIS SERVER\n";
    // -----------------------------------------------------------------------------------------

    /*
     * Built from the product's own migration rather than by hand, so the column types under test
     * are the ones production has. The migration is instantiated directly because `artisan
     * migrate` would build all 162 tables for a script that reads one.
     */
    $migration = require __DIR__ . '/../../../../database/migrations/2024_01_23_061635_create_orders_table.php';

    Illuminate\Support\Facades\Schema::connection('plt02_strict')->getConnection();
    DB::setDefaultConnection('plt02_strict');
    $migration->up();

    check(Schema::connection('plt02_strict')->hasTable('orders'), 'the real create_orders_table migration ran on this server');

    $storeColumn = DB::connection('plt02_strict')->selectOne("SHOW COLUMNS FROM orders LIKE 'store_id'");
    check($storeColumn !== null && str_contains(strtolower((string) $storeColumn->Null), 'yes'),
        'orders.store_id is NULLABLE on this server, which is why the orphans are possible at all',
        'Null=' . ($storeColumn->Null ?? 'missing'));

    // -----------------------------------------------------------------------------------------
    echo "\n[2] THE THREE ROW SHAPES, WRITTEN DIRECTLY SO NO MODEL HOOK CAN SUPPLY A TENANT\n";
    // -----------------------------------------------------------------------------------------

    $insert = function (array $row): void {
        DB::connection('plt02_strict')->table('orders')->insert($row + [
            'product_order_id' => (string) random_int(100000, 999999),
            'order_date' => '2026-01-01 00:00:00',
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
    };

    // A real storefront order of a real store: must NOT be counted.
    $insert(['store_id' => 7, 'customer_id' => 3, 'payment_type' => 'cod', 'payment_status' => 'pending',
        'product_json' => '[{"id":1}]', 'created_at' => '2026-01-01 00:00:00']);
    // The blank plan purchase the five handlers used to write.
    $insert(['store_id' => null, 'customer_id' => 0, 'payment_type' => 'Mercado', 'payment_status' => 'succeeded',
        'product_json' => null, 'created_at' => '2026-02-02 00:00:00']);
    // The same defect spelled with a zero, which `getCurrentStore()` also fails to resolve.
    $insert(['store_id' => 0, 'customer_id' => 0, 'payment_type' => 'Skrill', 'payment_status' => 'succeeded',
        'product_json' => '[]', 'created_at' => '2026-03-03 00:00:00']);

    check(DB::connection('plt02_strict')->table('orders')->count() === 3, 'three orders are on the server');

    $before = $fingerprint();

    // -----------------------------------------------------------------------------------------
    echo "\n[3] THE SCRIPT RUNS UNDER A sql_mode THAT INCLUDES ONLY_FULL_GROUP_BY\n";
    // -----------------------------------------------------------------------------------------

    [$strictOut, $strictErr, $strictStatus] = $runReport('strict');

    check($strictStatus === 0, 'the report exits 0 under the strict connection', "status={$strictStatus} stderr={$strictErr}");
    check(str_contains($strictOut, 'ONLY_FULL_GROUP_BY') === false, 'no SQL error mentioning ONLY_FULL_GROUP_BY was printed');
    check(str_contains($strictErr, '1055') === false && str_contains($strictErr, '1463') === false,
        'neither 1055 nor 1463 was raised -- the GROUP BY projection is accepted as written', $strictErr);
    check(str_contains($strictOut, 'orders with no store (store_id NULL or 0): 2 of 3'),
        'the strict run counts the NULL-store and the zero-store rows and leaves the real order out', $strictOut);
    check(str_contains($strictOut, 'of which no customer and no lines (the blank-plan-purchase shape): 2'),
        'the strict run reports the blank-plan-purchase fingerprint', $strictOut);
    check(str_contains($strictOut, 'Mercado') && str_contains($strictOut, 'Skrill'),
        'the per-gateway breakdown came back from the GROUP BY', $strictOut);
    check(! str_contains($strictOut, 'cod'), "the real store's order is absent from the breakdown", $strictOut);
    check(str_contains($strictOut, '2026-02-02 00:00:00 .. 2026-03-03 00:00:00'),
        'MIN/MAX over the nullable created_at came back correct', $strictOut);

    $strictSession = DB::connection('plt02_strict')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;
    check(str_contains($strictSession, 'ONLY_FULL_GROUP_BY'),
        'PREMISE: the strict connection really carries ONLY_FULL_GROUP_BY, so section [3] measured something',
        $strictSession);

    // -----------------------------------------------------------------------------------------
    echo "\n[4] AND THE SAME FIGURES UNDER A MODE WITHOUT IT\n";
    // -----------------------------------------------------------------------------------------

    [$looseOut, $looseErr, $looseStatus] = $runReport('loose');

    check($looseStatus === 0, 'the report exits 0 under the loose connection', "status={$looseStatus} stderr={$looseErr}");
    check(str_contains($looseOut, 'orders with no store (store_id NULL or 0): 2 of 3'),
        'the loose run returns the same count, so the figure is a property of the data and not of the session', $looseOut);

    // -----------------------------------------------------------------------------------------
    echo "\n[5] NOTHING WAS MODIFIED BY EITHER RUN\n";
    // -----------------------------------------------------------------------------------------

    check($before === $fingerprint(),
        'every row and the table DDL are byte-identical after two runs of the report',
        'THE CRITERION is "COUNTED and reported (not modified)". A repair fails this as loudly as a deletion.');
    check(DB::connection('plt02_strict')->table('orders')->whereNull('store_id')->count() === 1,
        'the NULL-store row is still NULL -- the script did not quietly adopt it into a store');
    check(str_contains($strictOut, 'Nothing was modified'),
        'the operator is told in the output itself that nothing changed');

    // -----------------------------------------------------------------------------------------
    echo "\n[6] POINTED AT A DATABASE WITH NO `orders`, IT REFUSES INSTEAD OF REPORTING ZERO\n";
    // -----------------------------------------------------------------------------------------

    $empty = $database . '_empty';
    DB::connection('plt02_root')->statement("DROP DATABASE IF EXISTS `{$empty}`");
    DB::connection('plt02_root')->statement("CREATE DATABASE `{$empty}`");

    [$wrongOut, $wrongErr, $wrongStatus] = $runReport('strict', $empty);

    check($wrongStatus === 2, 'exit code 2 on a database with no orders table', "status={$wrongStatus}");
    check(str_contains($wrongErr, 'orders table does not exist'), 'the refusal names the problem', $wrongErr);
    check(! str_contains($wrongOut, 'orders with no store'),
        'no count was printed for the wrong database -- a confident zero from the wrong place is the dangerous outcome',
        $wrongOut);

    DB::connection('plt02_root')->statement("DROP DATABASE IF EXISTS `{$empty}`");
} finally {
    DB::setDefaultConnection(config('database.default'));
    DB::connection('plt02_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('plt02_root')->statement("DROP DATABASE IF EXISTS `{$database}_empty`");
}

echo "\n" . str_repeat('=', 90) . "\n";
echo ($failures === [] ? "ALL CHECKS PASSED" : (count($failures) . ' CHECK(S) FAILED')) . ": {$checks} checks, " . count($failures) . " failures\n";
echo "server: {$version}  |  strict sql_mode: {$strictMode}  |  loose sql_mode: " . ($looseMode === '' ? '(empty)' : $looseMode) . "\n";

foreach ($failures as $failure) {
    echo "  - {$failure}\n";
}

exit($failures === [] ? 0 : 1);
