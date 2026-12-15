#!/usr/bin/env php
<?php

/**
 * `P05-05` / `P05-02` / `GAP-221` — DO THE THREE CHART HANDLERS COMPUTE THE SAME FIGURES ON BOTH ENGINES?
 * =====================================================================================================
 *
 * `reports_chart`, `order_reports_chart` and `order_reports_chart_data` were the last three handlers
 * in `ReportController` that the suite could not execute: between them they carried 43 occurrences
 * of `MONTH()` and `YEAR()` inside `selectRaw`, which SQLite does not implement, so each answered
 * HTTP 500 in a Feature test. CLAUDE.md records that blindness as how *"3,660 lines with zero
 * `payment_status` predicates and an 18-site date-boundary bug survived 9,112 tests"*, and
 * `GAP-221`'s own disposition names the two ways out: a MySQL harness, or removing the dialect
 * dependency so the suite can reach them — *"the second is the larger change and the one that
 * removes the blindness permanently"*.
 *
 * THIS SCRIPT IS THE ORACLE FOR TAKING THE SECOND ROUTE. A rewrite of a live reporting surface is
 * only safe if the figures are proved unchanged on the engine merchants actually read them on, and
 * `verify-top-five-reports-on-mysql.php` set that precedent for `top_product`: *"the figures were
 * proved unchanged on the production engine before the rewrite was trusted"*.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHAT IT MEASURES, AND WHY A FIGURE AND NOT A STATUS
 * ------------------------------------------------------------------------------------------------
 *
 * All three handlers return `response()->json($return)`, so their whole output is comparable rather
 * than merely renderable. The script drives each handler through EVERY arm of its own period
 * vocabulary — the default, `this-month`, `last-month`, `seven-day`, `year` and a custom `Date`
 * range — and records the JSON for each (handler, arm) pair.
 *
 * `verify-report-chart-bodies-on-mysql.php` is the sibling that asks whether the bodies RENDER. A
 * render is not a figure: a handler whose grouping silently collapsed to one bucket renders
 * perfectly. So that script answers `P05-17`'s dependency question and this one answers the
 * correctness question, and neither replaces the other.
 *
 * ------------------------------------------------------------------------------------------------
 *  TWO MODES, AND THE SECOND IS THE PERMANENT ONE
 * ------------------------------------------------------------------------------------------------
 *
 *   --baseline FILE   drive on MySQL only and write the figures to FILE. Run this BEFORE changing
 *                     the SQL. It makes no claim about SQLite and asserts no equivalence.
 *   --compare FILE    drive on MySQL and assert every figure equals FILE's. Run this AFTER.
 *   (neither)         drive on MySQL and on SQLite `:memory:` with the same fixture and assert the
 *                     two AGREE, figure for figure.
 *
 * THE THIRD MODE IS WHY THE SCRIPT STAYS IN THE TREE. Once the dialect dependency is gone, the
 * property worth keeping is not "it ran" but "both engines answer the same number" — which is
 * strictly stronger than the negative control it replaces, and it fails if anyone reintroduces a
 * MySQL-only construct into these handlers, because SQLite would then raise instead of agreeing.
 *
 * THE COMPARISON IS NORMALISED, ON PURPOSE AND NARROWLY. PDO over MySQL returns numeric columns as
 * strings where SQLite returns integers and floats, so an untreated diff would report a difference
 * on every single figure and prove nothing. `canonicalise()` therefore folds a numeric scalar to
 * its float value and leaves everything else exactly as it is — so a label, an ordering, a key set
 * or a bucket count that differs between the engines is still a failure.
 *
 * ------------------------------------------------------------------------------------------------
 *  THE FIXTURE, AND THE ONE ROW THAT IS THE WHOLE POINT
 * ------------------------------------------------------------------------------------------------
 *
 * Six months of orders, guest and signed-in, plus customers with register and last-active dates —
 * the shape the sibling script established, because every series here groups by month and a
 * one-month fixture exercises one bucket.
 *
 * ON TOP OF THAT, one order per month carries a TIME OF DAY of `23:45:00`. `DATE(order_date)`
 * truncates it and reading `order_date` in PHP does not, so a row with a non-zero time is the only
 * fixture that can tell the two apart. Without it the equivalence would hold vacuously for exactly
 * the substitution this script exists to check.
 *
 * ------------------------------------------------------------------------------------------------
 *  PRECONDITIONS, stated so a failure is not mistaken for a defect
 * ------------------------------------------------------------------------------------------------
 *
 *   - a reachable MySQL/MariaDB with an account that may CREATE and DROP a database;
 *   - credentials from the environment: `SEC13_MYSQL_SOCKET` (or `_HOST`/`_PORT`), `_USERNAME`,
 *     `_PASSWORD`. On a stock install root uses `auth_socket`, so the UNIX socket is the working
 *     path and TCP is refused — that refusal is not a permissions problem;
 *   - `SEC13_MYSQL_DATABASE` names the throwaway database and its name MUST contain `verify`; the
 *     run aborts before connecting otherwise, because this script issues `DROP DATABASE`.
 *
 * usage:  tests/Support/Security/bin/verify-report-chart-dialect-equivalence-on-mysql.php
 *              [--baseline FILE | --compare FILE]
 *
 * exit:   0 every check held · 1 a check failed · 2 preconditions not met
 */

require __DIR__.'/../../../../vendor/autoload.php';

$app = require_once __DIR__.'/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

config(['cache.default' => 'array']);

$baselineFile = null;
$compareFile = null;

for ($i = 1; $i < $argc; $i++) {
    if ($argv[$i] === '--baseline' && isset($argv[$i + 1])) {
        $baselineFile = $argv[++$i];
    } elseif ($argv[$i] === '--compare' && isset($argv[$i + 1])) {
        $compareFile = $argv[++$i];
    }
}

$socket = getenv('SEC13_MYSQL_SOCKET') ?: '';
$host = getenv('SEC13_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('SEC13_MYSQL_PORT') ?: '3306';
$username = getenv('SEC13_MYSQL_USERNAME') ?: 'root';
$password = getenv('SEC13_MYSQL_PASSWORD') ?: '';
$database = getenv('SEC13_MYSQL_DATABASE') ?: ('report_dialect_verify_'.bin2hex(random_bytes(4)));

echo "REPORT CHART HANDLERS — DO MySQL AND SQLite COMPUTE THE SAME FIGURES?\n";
echo str_repeat('=', 97)."\n\n";

if (! str_contains($database, 'verify')) {
    fwrite(STDERR, "PRECONDITION NOT MET: refusing the database name '{$database}'.\n"
        ."  Its name must contain 'verify'. This script issues DROP DATABASE.\n");
    exit(2);
}

$base = ['driver' => 'mysql', 'host' => $host, 'port' => $port, 'unix_socket' => $socket,
    'username' => $username, 'password' => $password, 'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => false, 'engine' => null];

config(['database.connections.rde_root' => $base + ['database' => '']]);
config(['database.connections.rde' => $base + ['database' => $database]]);

try {
    DB::connection('rde_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (\Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: could not create `{$database}`: ".$e->getMessage()."\n");
    exit(2);
}

register_shutdown_function(static function () use ($database) {
    try {
        DB::purge('rde');
        DB::connection('rde_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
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

/**
 * Fold a numeric scalar to its float value, renumber the per-render DOM ids, and leave everything
 * else untouched.
 *
 * NARROW BY DESIGN, IN BOTH DIRECTIONS, because a normalisation is also a blind spot.
 *
 *   * PDO over MySQL hands back `"100"` where SQLite hands back `100`, so an untreated numeric diff
 *     would report a difference on every figure and prove nothing.
 *   * `<x-ss.stat>` builds its hint id from `uniqid()` (`stat.blade.php`), so two renders of the
 *     SAME figures differ in every `aria-describedby` and `id` pair. The FIRST run of this script
 *     reported 12 of 18 figures as changed on exactly that, which is the oracle being honest about
 *     its own noise rather than a defect in the handlers.
 *
 * The ids are RENUMBERED, not erased: each distinct id becomes `#1`, `#2`, ... in order of first
 * appearance, so `aria-describedby="X"` and `id="X"` still have to point at each other and a change
 * that broke the pairing -- or that added, dropped or reordered a hint -- still fails. Erasing them
 * would have hidden all four.
 *
 * Nothing else is normalised: a label, a key set, an ordering or a bucket count that differs
 * between the engines, or from the baseline, is still a failure.
 */
function canonicalise(mixed $value): mixed
{
    if (is_array($value)) {
        return array_map('canonicalise', $value);
    }

    if (is_object($value)) {
        return canonicalise(json_decode((string) json_encode($value), true));
    }

    if (is_bool($value) || $value === null) {
        return $value;
    }

    if (is_string($value)) {
        return stabiliseGeneratedIds($value);
    }

    return is_numeric($value) ? (float) $value : $value;
}

/** Renumber `ss-stat-hint-<uniqid>` to `ss-stat-hint-#n` by order of first appearance. */
function stabiliseGeneratedIds(string $html): string
{
    if (! str_contains($html, 'ss-stat-hint-')) {
        return $html;
    }

    $seen = [];

    return (string) preg_replace_callback('/ss-stat-hint-[0-9a-f]+/', static function (array $m) use (&$seen): string {
        $seen[$m[0]] ??= 'ss-stat-hint-#'.(count($seen) + 1);

        return $seen[$m[0]];
    }, $html);
}

// =================================================================================================
// 1. schema and fixture
// =================================================================================================

echo "SCHEMA AND FIXTURE ON MySQL\n";

config(['database.default' => 'rde']);
DB::setDefaultConnection('rde');
DB::purge('rde');

$exit = 1;

try {
    $exit = $app->make(Illuminate\Contracts\Console\Kernel::class)
        ->call('migrate', ['--force' => true, '--database' => 'rde']);
} catch (\Throwable $e) {
    fwrite(STDERR, 'migrate failed: '.$e->getMessage()."\n");
}

check('the real migrations run against MySQL', $exit === 0);
check('`orders.order_date` exists, which every series here groups on',
    Schema::connection('rde')->hasColumn('orders', 'order_date'));

$now = \Carbon\Carbon::now();
$merchantId = 0;
$storeId = 0;

/** Seed the fixture onto one connection. Identical rows on both engines, so the figures are comparable. */
function seed(string $connection, \Carbon\Carbon $now): array
{
    $merchantId = DB::connection($connection)->table('users')->insertGetId([
        'name' => 'Report Dialect Merchant',
        'email' => 'rde-merchant@example.test',
        'password' => bcrypt('x'),
        'type' => 'admin',
        'created_by' => 1,
        'is_active' => 1,
        'email_verified_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $storeId = DB::connection($connection)->table('stores')->insertGetId([
        'name' => 'Report Dialect Store',
        'email' => 'rde-store@example.test',
        'slug' => 'rde-reports',
        'theme_id' => 'stylique',
        'created_by' => $merchantId,
        'is_active' => 1,
        'default_language' => 'en',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    DB::connection($connection)->table('users')->where('id', $merchantId)->update(['current_store' => $storeId]);

    for ($back = 0; $back < 6; $back++) {
        /* `subMonthsNoOverflow` from today: CLAUDE.md records `subMonth()` turning 31 March into
           3 March and mislabelling three counts. */
        $when = $now->copy()->subMonthsNoOverflow($back);

        foreach ([0, 1] as $isGuest) {
            /*
             * THE TIME OF DAY IS THE POINT FOR THE GUEST ROW. `DATE(order_date)` truncates it and
             * reading `order_date` in PHP does not, so a row with a non-zero time is the only
             * fixture that can tell the two apart. `23:45` also sits near the day boundary, where a
             * timezone slip would move the row into another bucket.
             */
            $stamp = $isGuest === 1
                ? $when->copy()->setTime(23, 45, 0)
                : $when->copy()->setTime(9, 15, 0);

            DB::connection($connection)->table('orders')->insert([
                'store_id' => $storeId,
                'is_guest' => $isGuest,
                'order_date' => $stamp->toDateTimeString(),
                'product_order_id' => '0'.$stamp->format('YmdHis').$isGuest,
                'product_price' => 100 + $back,
                'final_price' => 140 + $back,
                'delivery_price' => 10,
                'tax_price' => 5,
                'coupon_price' => 2,
                'payment_status' => $back % 2 === 0 ? 'Paid' : 'Unpaid',
                'product_json' => json_encode([['id' => 1, 'qty' => 2 + $back, 'price' => 100 + $back]]),
                'created_by' => $merchantId,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ]);
        }

        /* A second order inside the SAME month but a different day, so a collapsed day grouping is
           visible rather than hidden behind one row per month. */
        $second = $when->copy()->subDays(2)->setTime(1, 5, 0);

        DB::connection($connection)->table('orders')->insert([
            'store_id' => $storeId,
            'is_guest' => 0,
            'order_date' => $second->toDateTimeString(),
            'product_order_id' => '0'.$second->format('YmdHis').'9',
            'product_price' => 55,
            'final_price' => 77,
            'delivery_price' => 7,
            'tax_price' => 3,
            'coupon_price' => 1,
            'payment_status' => 'Paid',
            'product_json' => json_encode([['id' => 2, 'qty' => 1, 'price' => 55]]),
            'created_by' => $merchantId,
            'created_at' => $second,
            'updated_at' => $second,
        ]);

        DB::connection($connection)->table('customers')->insert([
            'first_name' => 'Dialect',
            'last_name' => "Customer {$back}",
            'email' => "rde-customer-{$back}@example.test",
            'password' => bcrypt('x'),
            'store_id' => $storeId,
            'created_by' => $merchantId,
            'regiester_date' => $when->copy()->setTime(21, 30, 0)->toDateTimeString(),
            'last_active' => $when->copy()->setTime(22, 50, 0)->toDateTimeString(),
            'created_at' => $when,
            'updated_at' => $when,
        ]);

        /* A guest customer: `regiester_date` NULL is what splits the `new_guest` series. */
        DB::connection($connection)->table('customers')->insert([
            'first_name' => 'Dialect',
            'last_name' => "Guest {$back}",
            'email' => "rde-guest-{$back}@example.test",
            'password' => bcrypt('x'),
            'store_id' => $storeId,
            'created_by' => $merchantId,
            'regiester_date' => null,
            'last_active' => $when->copy()->setTime(23, 55, 0)->toDateTimeString(),
            'created_at' => $when,
            'updated_at' => $when,
        ]);
    }

    return [$merchantId, $storeId];
}

try {
    [$merchantId, $storeId] = seed('rde', $now);
} catch (\Throwable $e) {
    fwrite(STDERR, 'seeding failed: '.$e->getMessage()."\n");
    exit(2);
}

check('the fixture holds 18 orders across 6 months, guest and signed-in',
    (int) DB::connection('rde')->table('orders')->count() === 18);
check('one order a month carries a time of day, which is what tells DATE() from a PHP read apart',
    (int) DB::connection('rde')->table('orders')->where('order_date', 'like', '%23:45:00')->count() === 6);
check('the fixture holds 12 customers, half with no register date',
    (int) DB::connection('rde')->table('customers')->count() === 12
    && (int) DB::connection('rde')->table('customers')->whereNull('regiester_date')->count() === 6);

// =================================================================================================
// 2. drive every handler through every arm of its own period vocabulary
// =================================================================================================

$handlers = ['reports_chart', 'order_reports_chart', 'order_reports_chart_data'];

$range = $now->copy()->subMonthsNoOverflow(3)->toDateString().' to '.$now->copy()->toDateString();

$arms = [
    'default' => [],
    'this-month' => ['chart_data' => 'this-month'],
    'last-month' => ['chart_data' => 'last-month'],
    'seven-day' => ['chart_data' => 'seven-day'],
    'year' => ['chart_data' => 'year'],
    'range' => ['Date' => $range],
];

/** @return array<string, mixed> (handler|arm) => the canonicalised JSON, or the exception that replaced it */
function figures(array $handlers, array $arms, \App\Models\User $merchant): array
{
    $out = [];

    Auth::guard('web')->setUser($merchant);

    foreach ($handlers as $method) {
        foreach ($arms as $arm => $query) {
            $key = $method.'|'.$arm;

            try {
                $controller = app(\App\Http\Controllers\ReportController::class);
                $request = \Illuminate\Http\Request::create('/'.$method, 'GET', $query);
                $response = $controller->{$method}($request);

                $out[$key] = $response instanceof \Illuminate\Http\JsonResponse
                    ? canonicalise($response->getData(true))
                    : ['__not_json' => get_class($response)];
            } catch (\Throwable $e) {
                $out[$key] = ['__raised' => get_class($e).': '.substr($e->getMessage(), 0, 160)];
            }
        }
    }

    Auth::forgetGuards();

    return $out;
}

echo "\nON MySQL — ".count($handlers).' handlers × '.count($arms)." arms\n";

$mysqlFigures = figures($handlers, $arms, \App\Models\User::on('rde')->find($merchantId));

foreach ($mysqlFigures as $key => $value) {
    $raised = isset($value['__raised']);
    check("{$key} answers a figure on MySQL", ! $raised, $raised ? $value['__raised'] : '');
}

// =================================================================================================
// 3a. --baseline: write and stop. 3b. --compare: assert equality. 3c. default: compare the engines.
// =================================================================================================

if ($baselineFile !== null) {
    file_put_contents($baselineFile, json_encode($mysqlFigures, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    echo "\nBASELINE WRITTEN to {$baselineFile} — ".count($mysqlFigures)." (handler, arm) figures.\n";
    echo "This mode asserts NO equivalence. Change the SQL, then re-run with --compare.\n";
    echo "\n{$checks} checks, {$failed} failed\n";
    exit($failed === 0 ? 0 : 1);
}

if ($compareFile !== null) {
    echo "\nAGAINST THE BASELINE in {$compareFile}\n";

    $baseline = json_decode((string) file_get_contents($compareFile), true);

    check('the baseline file parses and holds the same (handler, arm) keys',
        is_array($baseline) && array_keys($baseline) === array_keys($mysqlFigures));

    if (is_array($baseline)) {
        foreach ($mysqlFigures as $key => $value) {
            $expected = $baseline[$key] ?? null;
            $same = json_encode(canonicalise($expected)) === json_encode($value);

            check("{$key} computes the figures it computed before the rewrite", $same,
                $same ? '' : 'before: '.substr((string) json_encode(canonicalise($expected)), 0, 220)
                    ."\n        after:  ".substr((string) json_encode($value), 0, 220));
        }
    }

    echo "\n{$checks} checks, {$failed} failed\n";
    exit($failed === 0 ? 0 : 1);
}

echo "\nON SQLite `:memory:` — the same fixture, the same arms\n";

config(['database.connections.rde_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
config(['database.default' => 'rde_sqlite']);
DB::setDefaultConnection('rde_sqlite');
DB::purge('rde_sqlite');

$sqliteReady = true;

try {
    $app->make(Illuminate\Contracts\Console\Kernel::class)
        ->call('migrate', ['--force' => true, '--database' => 'rde_sqlite']);
    seed('rde_sqlite', $now);
} catch (\Throwable $e) {
    $sqliteReady = false;
    echo '  (could not build the SQLite side: '.substr($e->getMessage(), 0, 160).")\n";
}

check('the SQLite side was built, so its results mean something', $sqliteReady);

if ($sqliteReady) {
    $sqliteFigures = figures($handlers, $arms, \App\Models\User::on('rde_sqlite')->find($merchantId));

    foreach ($mysqlFigures as $key => $value) {
        $other = $sqliteFigures[$key] ?? null;
        $same = json_encode($other) === json_encode($value);

        check("{$key} agrees between MySQL and SQLite", $same,
            $same ? '' : 'mysql:  '.substr((string) json_encode($value), 0, 220)
                ."\n        sqlite: ".substr((string) json_encode($other), 0, 220));
    }
}

config(['database.default' => 'rde']);
DB::setDefaultConnection('rde');

echo "\n{$checks} checks, {$failed} failed\n";

if ($failed === 0) {
    echo "\nWHAT THIS ESTABLISHES. The three chart handlers compute the SAME figures on MariaDB and on\n";
    echo "SQLite, arm for arm, over a fixture whose rows carry a time of day — so the suite now\n";
    echo "reaches them and reaches the same numbers a merchant reads in production. A MySQL-only\n";
    echo "construct reintroduced into any of them makes SQLite raise, and this run says so.\n";
    echo "WHAT IT DOES NOT ESTABLISH: that any figure is the RIGHT one. The payment-status question\n";
    echo "(D1/D2) and the charts' appearance are separate and remain open.\n";
}

exit($failed === 0 ? 0 : 1);
