#!/usr/bin/env php
<?php

/**
 * `P05-17` — CAN THE REPORT CHART BODIES RENDER AT ALL? THE MySQL DEPENDENCY, SETTLED BY EXECUTION.
 * =================================================================================================
 *
 * `P05-17`'s row records three Phase 2.5 surfaces as **BLOCKED**, not merely unverified:
 * `reports-chart`, `order-reports-chart` and `order-reports-chart-data` each answered **HTTP 500 in
 * all four combinations**, because `ReportController` builds raw SQL with `MONTH()`/`YEAR()`, which
 * SQLite does not implement. The stated remediation is a MySQL dev fixture, and the row's own
 * classification is that this is a **dependency, not an owner decision**: no amount of reading
 * moves it, because the chart bodies cannot render without the fixture.
 *
 * This script is that fixture and that measurement, on a **throwaway** MySQL database it creates
 * and drops itself.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHY THIS IS A SCRIPT AND NOT A TEST, AND WHY THAT IS NOT A DODGE
 * ------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md §3: the suite runs on SQLite `:memory:`, and *"evidence that cannot live in the suite
 * goes in `tests/Support/Security/bin/` as an executable script stating its own preconditions — a
 * conditionally-skipped test would break the declared outcome set."* These three handlers are the
 * canonical example: the same section records that **most of `ReportController` cannot run under
 * the suite** for exactly this reason.
 *
 * MEASURED PER HANDLER RATHER THAN TAKEN FROM THAT SENTENCE, because CLAUDE.md also records that
 * *"AT ALL was too strong and cost a real disposition"* — two report handlers hold zero MySQL-only
 * constructs and ARE suite-reachable. Counted in the three this row names, comment included:
 *
 *     reports_chart              21 occurrences of MONTH( / YEAR( / DATE_FORMAT( / DATEDIFF(
 *     order_reports_chart         6
 *     order_reports_chart_data   16
 *
 * **THOSE THREE FIGURES WERE TRUE UNTIL 2026-12-01 AND ARE NOW ALL ZERO.** The `selectRaw`
 * projections are gone: the month is read in PHP by `ReportController::monthOf()`, the `DATE()`
 * aliases by reading the source column, and the `YEAR()` alias was dead — nothing ever read it.
 * The figures were proved unchanged on MariaDB before the rewrite was trusted, by
 * `verify-report-chart-dialect-equivalence-on-mysql.php`. So the dependency this script was written
 * to establish NO LONGER EXISTS, and the script is kept, with its control inverted, as the thing
 * that says so and that fails if a dialect-only construct is put back. The paragraph is quoted
 * rather than deleted because it is what the inversion is an inversion OF.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHY IT SEEDS ITS OWN FIXTURE INSTEAD OF REUSING THE DEV ONE
 * ------------------------------------------------------------------------------------------------
 *
 * `database/seed-p2dev.php` is the project's merchant fixture seeder, and it **refuses MySQL by
 * design**. `Tests\Support\DevFixtureDatabaseGuard` rule 2 requires the target to be *"sqlite AND
 * its filename must be one of the known dev fixtures"*, and that guard exists because the
 * development fixture was once emptied through a gap in its read-side counterpart. Pointing it at
 * MySQL would mean widening a control written after real data loss, so it is not done here, and
 * this script seeds the **minimum** the three handlers read instead:
 *
 *     users      one type-`admin` merchant with `current_store` set — `reports_chart` resolves its
 *                store through `OperatorStoreSelection::reportStoreId()` -> `getCurrentStore()`,
 *                which reads the DEFAULT (`web`) guard, so the store comes from the principal and
 *                not from request input
 *     stores     that merchant's one store
 *     customers  with `regiester_date` and `last_active` spread across months, because the
 *                customer series group on those columns and a single date would exercise one bucket
 *     orders     guest and signed-in, spread across months, because `is_guest` splits two series
 *
 * ------------------------------------------------------------------------------------------------
 *  THE NEGATIVE CONTROL IS THE POINT OF THE WHOLE RUN
 * ------------------------------------------------------------------------------------------------
 *
 * A green MySQL run alone would prove only that these handlers work somewhere. It would not prove
 * that **the dialect is what blocked them**, which is the row's claim and the justification for the
 * fixture. So each handler is driven twice: once on this MySQL database and once on SQLite
 * `:memory:` with the same schema. The expected shape is **MySQL succeeds, SQLite raises**, and the
 * SQLite exception message is printed so a reader can see it names a missing function rather than
 * something incidental.
 *
 * **IF SQLITE DOES NOT RAISE, THIS SCRIPT SAYS SO AND FAILS.** That outcome would mean the row's
 * premise has changed — somebody rewrote the SQL — and reporting a MySQL pass beside a SQLite pass
 * as though the fixture were still required would be stating a dependency that no longer exists.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHAT THIS DOES NOT DO
 * ------------------------------------------------------------------------------------------------
 *
 * **It is not the four-combination browser capture.** `P05-17` wants the chart bodies *captured* in
 * AR/EN × light/dark, and a picture needs a server, a browser and a seeded database alive at the
 * same time. This settles the half that blocks that one: whether the bodies can render at all, and
 * on what. The capture is a separate run against a database this script can leave standing
 * (`--keep`), and the evidence README for that run records which stores and combinations it covers.
 *
 * **It does not touch `uploads/`.** Nothing here writes a file: owner Decision 11 protects 443
 * tracked files under `uploads/`, and the report fixtures are rows, not images.
 *
 * ------------------------------------------------------------------------------------------------
 *  PRECONDITIONS, stated so a failure is not mistaken for a defect
 * ------------------------------------------------------------------------------------------------
 *
 *   - a reachable MySQL/MariaDB with an account that may CREATE and DROP a database;
 *   - credentials from the environment: `P0517_MYSQL_SOCKET`, `P0517_MYSQL_HOST`,
 *     `P0517_MYSQL_PORT`, `P0517_MYSQL_USERNAME`, `P0517_MYSQL_PASSWORD`. On a stock install the
 *     root account uses `auth_socket`, so the UNIX socket is the working path and TCP is refused;
 *   - `P0517_MYSQL_DATABASE` names the throwaway database. **Its name must contain `verify`**, and
 *     the run aborts before connecting otherwise, because this script issues `DROP DATABASE`.
 *
 * usage:  tests/Support/Security/bin/verify-report-chart-bodies-on-mysql.php [--keep]
 *
 *         --keep   do not drop the database at the end, so a browser capture run can be pointed
 *                  at it. The run prints the connection line to use.
 *
 * exit:   0 every check held · 1 a check failed · 2 preconditions not met
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$keep = in_array('--keep', $argv, true);

/*
 * THE PRINCIPAL IS SET WITH `setUser()`, NOT `login()`, AND THAT IS NOT A STYLE CHOICE.
 * `Auth::login()` writes the session, the configured driver is `database`, and it points at the
 * DEFAULT connection -- so two drafts died on `Database file at path [database/database.sqlite]
 * does not exist` while deleting a session row, which has nothing to do with the question being
 * asked. Setting `session.driver` after `->bootstrap()` does not help: the manager is already
 * resolved. `setUser()` puts the user on the guard and touches no session at all, which is what a
 * script that only needs `getCurrentStore()` to resolve actually wants.
 */
config(['cache.default' => 'array']);

$socket = getenv('P0517_MYSQL_SOCKET') ?: '';
$host = getenv('P0517_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('P0517_MYSQL_PORT') ?: '3306';
$username = getenv('P0517_MYSQL_USERNAME') ?: 'root';
$password = getenv('P0517_MYSQL_PASSWORD') ?: '';
$database = getenv('P0517_MYSQL_DATABASE') ?: ('report_charts_verify_' . bin2hex(random_bytes(4)));

echo "P05-17 — CAN THE REPORT CHART BODIES RENDER? MySQL vs SQLite, by execution\n";
echo str_repeat('=', 97) . "\n\n";

if (! str_contains($database, 'verify')) {
    fwrite(STDERR, "PRECONDITION NOT MET: refusing the database name '{$database}'.\n"
        . "  Its name must contain 'verify'. This script issues DROP DATABASE, and the sibling\n"
        . "  scripts' convention is what stops it being pointed at a real one.\n");
    exit(2);
}

if ($socket === '') {
    foreach (['/var/run/mysqld/mysqld.sock', '/run/mysqld/mysqld.sock', '/tmp/mysql.sock'] as $candidate) {
        if (file_exists($candidate)) {
            $socket = $candidate;
            break;
        }
    }
}

$common = [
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
    'strict' => true,
    'engine' => null,
];

config([
    'database.connections.p0517' => $common + ['database' => $database],
    'database.connections.p0517_root' => $common + ['database' => null],
]);

try {
    $version = DB::connection('p0517_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nPRECONDITION NOT MET: could not reach MySQL: " . $e->getMessage() . "\n"
        . "  Set P0517_MYSQL_SOCKET (or HOST/PORT) to a throwaway server. `service mariadb start`.\n");
    exit(2);
}

echo "server    : {$version}\n";
echo "socket    : " . ($socket !== '' ? $socket : "(tcp {$host}:{$port})") . "\n";
echo "database  : {$database}  (created by this script" . ($keep ? ', KEPT for a capture run' : ', dropped at the end') . ")\n\n";

DB::connection('p0517_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('p0517_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

/*
 * TEARDOWN ON ANY EXIT, AND THIS WAS A MEASURED LEAK RATHER THAN A PRECAUTION. The first drafts of
 * this script died partway through -- a missing autoloader, then `orders.price` which is not a
 * column, then `Auth::login()` reaching for a session table -- and each death happened AFTER
 * `CREATE DATABASE` and BEFORE the drop at the end. Four `report_charts_verify_*` databases were
 * left standing on a container whose disk had just been reclaimed. A script that only tidies up on
 * the happy path leaks precisely when it is being debugged, which is when it runs most often.
 */
register_shutdown_function(static function () use ($database, &$keep) {
    if ($keep) {
        return;
    }

    try {
        DB::purge('p0517');
        DB::connection('p0517_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
    } catch (\Throwable) {
        fwrite(STDERR, "\nCOULD NOT DROP `{$database}` -- drop it by hand.\n");
    }
});

$checks = 0;
$failed = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $checks, $failed;

    $checks++;

    if (! $ok) {
        $failed++;
    }

    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $what, $detail === '' ? '' : "\n        {$detail}");
}

// =================================================================================================
// 1. the schema, from the real migrations
// =================================================================================================

echo "SCHEMA\n";

config(['database.default' => 'p0517']);
DB::setDefaultConnection('p0517');
DB::purge('p0517');

$exit = 0;

try {
    $exit = $app->make(Illuminate\Contracts\Console\Kernel::class)
        ->call('migrate', ['--force' => true, '--database' => 'p0517']);
} catch (\Throwable $e) {
    fwrite(STDERR, 'migrate failed: ' . $e->getMessage() . "\n");
    $exit = 1;
}

check('the real migrations run against MySQL', $exit === 0);
check('`orders` exists with the column the chart groups on',
    Schema::connection('p0517')->hasColumn('orders', 'order_date'));
check('`customers` exists with both columns the customer series group on',
    Schema::connection('p0517')->hasColumn('customers', 'regiester_date')
    && Schema::connection('p0517')->hasColumn('customers', 'last_active'));

// =================================================================================================
// 2. the minimum fixture the three handlers read
// =================================================================================================

echo "\nFIXTURE — seeded here rather than by `seed-p2dev.php`, which refuses MySQL by design\n";

$now = \Carbon\Carbon::now();

$merchantId = DB::connection('p0517')->table('users')->insertGetId([
    'name' => 'P05-17 Report Merchant',
    'email' => 'p0517-merchant@example.test',
    'password' => bcrypt('x'),
    'type' => 'admin',
    'created_by' => 1,
    'is_active' => 1,
    'email_verified_at' => $now,
    'created_at' => $now,
    'updated_at' => $now,
]);

$storeId = DB::connection('p0517')->table('stores')->insertGetId([
    'name' => 'P05-17 Reports Store',
    'email' => 'p0517-store@example.test',
    'slug' => 'p0517-reports',
    'theme_id' => 'stylique',
    'created_by' => $merchantId,
    'is_active' => 1,
    'default_language' => 'en',
    'created_at' => $now,
    'updated_at' => $now,
]);

DB::connection('p0517')->table('users')->where('id', $merchantId)->update(['current_store' => $storeId]);

/*
 * ACROSS MONTHS ON PURPOSE. Every series in these handlers groups by MONTH(), so a fixture whose
 * rows all share one month exercises exactly one bucket and a broken GROUP BY would still look
 * right. Six months, and both `is_guest` values, because that flag splits two of the series.
 */
$orders = 0;
$customers = 0;

for ($back = 0; $back < 6; $back++) {
    /*
     * `subMonthsNoOverflow` FROM TODAY, NOT `startOfMonth()->addDays(3)`. The first draft used the
     * latter and produced a date in the FUTURE for the current month (2026-12-04 while today was
     * 2026-12-01) -- which renders, but would quietly put a row outside every "to date" window a
     * reader of these charts assumes. `subMonthsNoOverflow` is also the overflow-safe form:
     * CLAUDE.md records `subMonth()` turning 31 March into 3 March and mislabelling three counts.
     */
    $when = $now->copy()->subMonthsNoOverflow($back);

    foreach ([0, 1] as $isGuest) {
        DB::connection('p0517')->table('orders')->insert([
            'store_id' => $storeId,
            'is_guest' => $isGuest,
            'order_date' => $when->toDateTimeString(),
            'product_order_id' => '0' . $when->format('YmdHis') . $isGuest,
            'product_price' => 100 + $back,
            'final_price' => 100 + $back,
            'payment_status' => 'Paid',
            'created_by' => $merchantId,
            'created_at' => $when,
            'updated_at' => $when,
        ]);
        $orders++;
    }

    /* `customers` has no `name`: first/last are separate columns, and the register date is the
       column the customer series groups on. Read off `show columns`, not assumed. */
    DB::connection('p0517')->table('customers')->insert([
        'first_name' => 'P05-17',
        'last_name' => "Customer {$back}",
        'email' => "p0517-customer-{$back}@example.test",
        'password' => bcrypt('x'),
        'store_id' => $storeId,
        'created_by' => $merchantId,
        'regiester_date' => $when->toDateString(),
        'last_active' => $when->toDateTimeString(),
        'created_at' => $when,
        'updated_at' => $when,
    ]);
    $customers++;
}

check("{$orders} orders across 6 months, guest and signed-in", $orders === 12);
check("{$customers} customers with register and last-active dates across 6 months", $customers === 6);

$merchant = \App\Models\User::on('p0517')->find($merchantId);
check('the merchant resolves and carries a current_store',
    $merchant !== null && (int) $merchant->current_store === $storeId);

// =================================================================================================
// 3. the three handlers, on MySQL and then on SQLite — the comparison is the result
// =================================================================================================

/** Call a handler and report either its outcome or the exception class and message. */
function drive(string $method): array
{
    try {
        $controller = app(\App\Http\Controllers\ReportController::class);
        $request = \Illuminate\Http\Request::create('/' . $method, 'GET');
        $response = $controller->{$method}($request);

        $body = $response instanceof \Illuminate\Http\JsonResponse
            ? json_encode($response->getData())
            : (method_exists($response, 'render') ? 'view: ' . $response->name() : (string) $response);

        return ['ok' => true, 'detail' => substr((string) $body, 0, 160)];
    } catch (\Throwable $e) {
        return ['ok' => false, 'detail' => get_class($e) . ': ' . substr($e->getMessage(), 0, 190)];
    }
}

$handlers = ['reports_chart', 'order_reports_chart', 'order_reports_chart_data'];

echo "\nON MySQL — signed in as the merchant, so the store comes from the principal\n";

Auth::guard('web')->setUser($merchant);

$mysql = [];

foreach ($handlers as $method) {
    $mysql[$method] = drive($method);
    check("{$method}() returns without raising on MySQL", $mysql[$method]['ok'], $mysql[$method]['detail']);
}

Auth::forgetGuards();

/*
 * THIS WAS THE NEGATIVE CONTROL, AND IT INVERTED ON 2026-12-01 EXACTLY AS THE DOCBLOCK SAID IT WOULD.
 *
 * It used to assert that these three handlers RAISE on SQLite, and that assertion was the
 * justification for the whole MySQL fixture. The docblock above warned that *"if SQLite does not
 * raise, this script says so and fails … that outcome would mean the row's premise has changed —
 * somebody rewrote the SQL"*. Somebody did: the 43 `MONTH()`/`YEAR()` occurrences these handlers
 * projected in `selectRaw` are gone, the month is read in PHP by `ReportController::monthOf()`, and
 * the figures were proved unchanged on MariaDB before the rewrite was trusted
 * (`verify-report-chart-dialect-equivalence-on-mysql.php`, 42 checks, 0 failed, in both its
 * `--compare` and its engine-equivalence modes).
 *
 * SO THE CHECK IS INVERTED RATHER THAN DELETED. A deleted check would leave nothing saying which
 * way round the world is; an inverted one states the new fact and fails if a MySQL-only construct
 * is reintroduced into any of the three, because SQLite would raise again. The run that fired this
 * guard is what made the inversion evidence instead of an edit.
 */
echo "\nON SQLITE `:memory:` — the DIALECT DEPENDENCY IS GONE, and this is what says so\n";

config(['database.connections.p0517_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
config(['database.default' => 'p0517_sqlite']);
DB::setDefaultConnection('p0517_sqlite');
DB::purge('p0517_sqlite');

$sqliteReady = true;

try {
    $app->make(Illuminate\Contracts\Console\Kernel::class)
        ->call('migrate', ['--force' => true, '--database' => 'p0517_sqlite']);

    DB::connection('p0517_sqlite')->table('users')->insert([
        'id' => $merchantId, 'name' => 'x', 'email' => 'p0517-merchant@example.test',
        'password' => bcrypt('x'), 'type' => 'admin', 'created_by' => 1, 'is_active' => 1,
        'current_store' => $storeId, 'created_at' => $now, 'updated_at' => $now,
    ]);
    DB::connection('p0517_sqlite')->table('stores')->insert([
        'id' => $storeId, 'name' => 'x', 'email' => 'p0517-store@example.test',
        'slug' => 'p0517-reports', 'theme_id' => 'stylique', 'created_by' => $merchantId,
        'is_active' => 1, 'default_language' => 'en', 'created_at' => $now, 'updated_at' => $now,
    ]);
    DB::connection('p0517_sqlite')->table('orders')->insert([
        'store_id' => $storeId, 'is_guest' => 0, 'order_date' => $now->toDateTimeString(),
        'product_order_id' => '0' . $now->format('YmdHis'), 'product_price' => 100,
        'final_price' => 100, 'payment_status' => 'Paid', 'created_by' => $merchantId,
        'created_at' => $now, 'updated_at' => $now,
    ]);
} catch (\Throwable $e) {
    $sqliteReady = false;
    echo "  (could not build the SQLite control: " . substr($e->getMessage(), 0, 150) . ")\n";
}

check('the SQLite control database was built, so its results mean something', $sqliteReady);

if ($sqliteReady) {
    Auth::guard('web')->setUser(\App\Models\User::on('p0517_sqlite')->find($merchantId));

    foreach ($handlers as $method) {
        $result = drive($method);

        check("{$method}() ALSO returns without raising on SQLite, so the suite can now reach it",
            $result['ok'], $result['detail']);

        if ($result['ok'] === false) {
            $names = (bool) preg_match('/no such function|MONTH|YEAR|DATE_FORMAT|SUBSTRING_INDEX/i', $result['detail']);
            check("  …and if it raised, whether a MySQL-only construct came back",
                ! $names, $names ? 'a dialect-only function is back in this handler: ' . $result['detail'] : '');
        }
    }

    Auth::forgetGuards();
}

// =================================================================================================
// 4. teardown
// =================================================================================================

config(['database.default' => 'p0517']);
DB::setDefaultConnection('p0517');

echo "\n";

if ($keep) {
    echo "DATABASE KEPT, so a browser capture run can be pointed at it:\n";
    echo "  DB_CONNECTION=mysql DB_SOCKET={$socket} DB_DATABASE={$database} \\\n";
    echo "    DB_USERNAME={$username} php artisan serve --host=127.0.0.1 --port=<yours>\n";
    echo "  Drop it afterwards:  mysql -u {$username} -e 'drop database `{$database}`'\n";
} else {
    /* The shutdown handler also drops it; this is the happy-path message, and `IF EXISTS` makes
       the second attempt a no-op rather than an error. */
    DB::purge('p0517');
    DB::connection('p0517_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
    echo "throwaway database dropped: {$database}\n";
}

echo "\n{$checks} checks, {$failed} failed\n";

if ($failed === 0) {
    echo "\nWHAT THIS ESTABLISHES, AS OF 2026-12-01. The three chart bodies `P05-17` recorded as\n";
    echo "BLOCKED render on MySQL AND on SQLite: the dialect dependency that blocked them is gone,\n";
    echo "so the suite reaches them and a Feature test is now the cheaper instrument than this\n";
    echo "script. What this run still guards is the direction of travel — a MySQL-only construct\n";
    echo "put back into any of the three makes SQLite raise and this script name it. WHAT IT DOES NOT\n";
    echo "ESTABLISH: that the charts look right. No picture was taken here; the four-combination\n";
    echo "capture is a separate run, and `--keep` leaves this database standing for it.\n";
}

exit($failed === 0 ? 0 : 1);
