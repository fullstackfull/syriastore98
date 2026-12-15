<?php

/**
 * `GAP-440` — THE HALF OF THE TAP FREE ACTIVATION THAT SQLITE HIDES, ON THE ENGINE THAT RUNS IT.
 * =================================================================================================
 *
 * WHY THIS SCRIPT EXISTS, AND IT IS THE ONE CASE WHERE SQLITE MADE A DEFECT LOOK SMALLER.
 *
 * `TapPaymnetController::planGetTapStatus()` used to skip its whole verification when the return
 * carried no `tap_id` (`Request::__isset()` plus `&&` short-circuit), falling through to
 * `new PlanOrder` with `payment_status = 'success'` and then to `User::assignPlan()`.
 * `tests/Feature/Security/TapPlanReturnWithNoChargeIdTest` drives that over the real route and
 * proves the **row** — and it deliberately does NOT assert the entitlement, because on SQLite the
 * entitlement is never granted and asserting its absence would read as the handler being half-safe.
 *
 * MEASURED on the pre-fix handler under `phpunit.xml`'s SQLite: the `plan_orders` row is written,
 * and then this statement throws —
 *
 *     PlanCoupon::whereRaw('BINARY `code` = ?', [$coupanCode])->where('is_active', '1')->first()
 *
 * — with `near "`code`": syntax error`, because `BINARY` is MySQL syntax. The throw lands in the
 * method's own `catch`, so `assignPlan()` is never reached and `users.plan_id` is unchanged. **On
 * MySQL that predicate is valid**, so nothing interrupts the handler and the entitlement IS granted.
 *
 * So the suite understates this defect, and the thing that decides it is one SQL dialect fact. That
 * is what this script settles, by execution, on the engine production runs.
 *
 * AND THE PREDICATE IS NOT A ONE-OFF, WHICH IS THE WIDER POINT. `BINARY \`code\`` appears **61
 * times** across `app/` — in roughly twenty plan-purchase controllers and in
 * `GuardsPlanActivation` itself. On the Tap plan path it is NOT behind an `if ($coupon)` guard, so
 * it executes on every arrival; several siblings do guard it. Any plan-purchase Feature test that
 * reaches an unguarded one on SQLite is truncated there, in the `catch`, with whatever was already
 * written left behind. This script does not survey that; it measures the dialect fact the Tap
 * finding turns on and names the population so the next reader does not assume one site.
 *
 * WHAT IT ESTABLISHES, by execution:
 *   1. the predicate the pre-fix handler died on EXECUTES on MySQL and returns a row set, so
 *      nothing interrupts the handler there;
 *   2. it is genuinely case-SENSITIVE on MySQL, i.e. `BINARY` is doing work rather than being
 *      decorative — otherwise "it executes" would be a weaker statement than it looks;
 *   3. the SAME statement FAILS on SQLite in the same process, which is the comparison that makes
 *      (1) mean something about the suite rather than about MySQL;
 *   4. `plan_orders` accepts the row the pre-fix handler wrote — `payment_status = 'success'` at
 *      the plan's full price with an empty `txn_id` — so the written artefact of a free activation
 *      is a settled-looking payment record, on the engine that keeps it.
 *
 * WHAT IT DOES NOT CLAIM. It does not run the controller: the route needs a session, the Tap
 * `Payment` object is constructed inside the method, and bootstrapping the HTTP kernel against a
 * throwaway database to re-prove a dialect fact would be a worse instrument than this one. The
 * handler's control flow is established by reading plus the SQLite measurement above; what was
 * engine-dependent, and therefore unsafe to infer, is settled here.
 *
 * HOW TO RUN. It creates and drops its own database and touches nothing else. On this container
 * MariaDB's `root` authenticates by UNIX SOCKET, so PDO over 127.0.0.1 answers "Access denied"
 * even though the CLI works — that is the transport, not permissions:
 *
 *   service mariadb start
 *   TAPFREE_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   php tests/Support/Security/bin/verify-tap-plan-free-activation-on-mysql.php
 *
 * NEVER POINT IT AT A DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and DROP
 * DATABASE, and refuses a database name containing neither 'tapfree' nor 'verify'.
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

$database = getenv('TAPFREE_MYSQL_DATABASE') ?: 'tapfree_verify';

if (! str_contains($database, 'tapfree') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'tapfree' nor "
        . "'verify'.\nThis script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

$socket = getenv('TAPFREE_MYSQL_SOCKET') ?: '';
$host = getenv('TAPFREE_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('TAPFREE_MYSQL_PORT') ?: '3306';
$username = getenv('TAPFREE_MYSQL_USERNAME') ?: 'root';
$password = getenv('TAPFREE_MYSQL_PASSWORD');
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
    'strict' => true,
];

config([
    'database.connections.tapfree' => $base,
    'database.connections.tapfree_root' => ['database' => null] + $base,
    // The suite's engine, in the SAME process, so section 3 is a comparison and not a memory.
    'database.connections.tapfree_sqlite' => [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => false,
    ],
]);

echo "GAP-440 — THE TAP FREE ACTIVATION'S ENGINE-DEPENDENT HALF, AGAINST A REAL MySQL SERVER\n";
echo str_repeat('=', 92) . "\n";

try {
    $version = DB::connection('tapfree_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nCould not reach MySQL: " . $e->getMessage() . "\n"
        . "MariaDB's root authenticates by UNIX SOCKET here, so a TCP connection answers\n"
        . "'Access denied' even though the CLI works. Start the server and pass the socket:\n\n"
        . "  service mariadb start\n"
        . "  TAPFREE_MYSQL_SOCKET=/run/mysqld/mysqld.sock php " . basename(__FILE__) . "\n");
    exit(3);
}

DB::connection('tapfree_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('tapfree_root')->statement(
    "CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
);

echo "server      : {$version}\n";
echo "database    : {$database}  (created by this script, dropped at the end)\n";
echo str_repeat('-', 92) . "\n";

$exitCode = 0;

try {
    config(['database.default' => 'tapfree']);

    foreach ([
        '2014_10_12_000000_create_users_table.php',
        '2023_12_11_100854_create_plan_coupons_table.php',
        '2023_12_11_102124_create_plan_orders_table.php',
    ] as $name) {
        $path = __DIR__ . '/../../../../database/migrations/' . $name;

        if (! is_file($path)) {
            fwrite(STDERR, "Migration not at the expected path:\n{$path}\n"
                . "If it was renamed, update this script -- do not hand-write the DDL.\n");
            exit(4);
        }

        (require $path)->up();
    }

    echo "\n1. THE PREDICATE THE PRE-FIX HANDLER DIED ON EXECUTES ON MySQL\n";

    DB::connection('tapfree')->table('plan_coupons')->insert([
        'name' => 'Verification coupon', 'code' => 'SAVE10', 'discount' => 10, 'limit' => 5,
        'is_active' => 1,
    ]);

    $executed = true;
    $rows = null;

    try {
        $rows = DB::connection('tapfree')
            ->table('plan_coupons')
            ->whereRaw('BINARY `code` = ?', ['SAVE10'])
            ->where('is_active', '1')
            ->get();
    } catch (\Throwable $e) {
        $executed = false;
        echo "    threw: " . $e->getMessage() . "\n";
    }

    check(
        $executed,
        'the `BINARY `code`` predicate executes on MySQL',
        'if it throws here too, the SQLite truncation is NOT engine-dependent and the Tap finding '
        . 'understates nothing -- re-read the handler'
    );

    check(
        $executed && $rows !== null && count($rows) === 1,
        'and it matches the coupon, so the handler continues past it to assignPlan()',
        'matched ' . ($rows === null ? 'nothing (threw)' : count($rows)) . ' rows'
    );

    echo "\n2. AND `BINARY` IS DOING WORK, so \"it executes\" is not a weaker statement than it looks\n";

    $wrongCase = DB::connection('tapfree')
        ->table('plan_coupons')
        ->whereRaw('BINARY `code` = ?', ['save10'])
        ->get();

    check(
        count($wrongCase) === 0,
        'a case-variant does NOT match, so the predicate is genuinely case-sensitive',
        'matched ' . count($wrongCase) . ' rows, so BINARY is decorative here and the comparison in '
        . 'section 1 is about a no-op'
    );

    echo "\n3. THE SAME STATEMENT FAILS ON SQLITE, IN THIS PROCESS — the comparison that matters\n";

    Schema::connection('tapfree_sqlite')->create('plan_coupons', function ($table) {
        $table->id();
        $table->string('code')->nullable();
        $table->string('is_active')->default('1');
    });

    DB::connection('tapfree_sqlite')->table('plan_coupons')->insert([
        'code' => 'SAVE10', 'is_active' => '1',
    ]);

    $sqliteThrew = false;
    $sqliteMessage = '';

    try {
        DB::connection('tapfree_sqlite')
            ->table('plan_coupons')
            ->whereRaw('BINARY `code` = ?', ['SAVE10'])
            ->where('is_active', '1')
            ->get();
    } catch (\Throwable $e) {
        $sqliteThrew = true;
        $sqliteMessage = $e->getMessage();
    }

    echo "    sqlite says: " . ($sqliteThrew ? $sqliteMessage : '(it executed)') . "\n";

    check(
        $sqliteThrew,
        'SQLite REFUSES the predicate, so the suite cannot reach what follows it',
        'SQLite now accepts `BINARY`, which would mean the suite is NOT truncated and the '
        . 'entitlement half could be asserted in a Feature test after all -- a better world, and '
        . 'TapPlanReturnWithNoChargeIdTest\'s note about this must then be corrected'
    );

    echo "\n4. THE ARTEFACT A FREE ACTIVATION LEAVES IS A SETTLED-LOOKING PAYMENT RECORD\n";

    DB::connection('tapfree')->table('users')->insert([
        'id' => 1, 'name' => 'Verification merchant',
        'email' => 'tapfree-merchant@example.test', 'password' => 'not-a-real-hash',
        'type' => 'admin',
    ]);

    $wrote = true;

    try {
        DB::connection('tapfree')->table('plan_orders')->insert([
            'order_id' => 'TAPFREE-ORDER-1', 'name' => 'Verification merchant',
            'card_number' => '', 'card_exp_month' => '', 'card_exp_year' => '',
            'plan_name' => 'Paid Plan', 'plan_id' => 1, 'price' => '499',
            'price_currency' => 'USD', 'txn_id' => '', 'payment_type' => 'Tap',
            'payment_status' => 'success', 'receipt' => '', 'user_id' => 1,
        ]);
    } catch (\Throwable $e) {
        $wrote = false;
        echo "    threw: " . $e->getMessage() . "\n";
    }

    check(
        $wrote,
        'the pre-fix row shape is accepted by MySQL (success, full price, empty txn_id)',
        'if MySQL refuses it, the pre-fix handler wrote nothing there and the finding is smaller'
    );

    $stored = DB::connection('tapfree')->table('plan_orders')->first();

    check(
        $wrote && (string) $stored->payment_status === 'success' && (string) $stored->txn_id === '',
        'and it records `success` with NO provider reference, so nothing in the table marks it unpaid',
        'payment_status=' . ($stored->payment_status ?? '(none)')
        . ' txn_id=' . var_export($stored->txn_id ?? null, true)
    );
} catch (\Throwable $e) {
    bad('the script threw', $e->getMessage());
    $exitCode = 1;
} finally {
    DB::connection('tapfree_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
    echo "\ndatabase    : {$database} dropped\n";
}

echo str_repeat('=', 92) . "\n";
echo "checks: {$checks}   failures: " . count($failures) . "\n";

foreach ($failures as $failure) {
    echo "  FAIL  {$failure}\n";
}

exit(count($failures) > 0 ? 1 : $exitCode);
