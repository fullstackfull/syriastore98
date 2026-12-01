<?php

/**
 * `J17` ON A REAL SERVER — DOES "A STORED `0` MEANS NO SALE PRICE" HOLD OFF A MySQL `double`?
 * =================================================================================================
 *
 * WHY THIS EXISTS. The suite runs on SQLite `:memory:`, whose type affinity hides real MySQL
 * behaviour — that is how P01-SEC-13 survived. `J17`'s guard is a COMPARISON AGAINST ZERO on a
 * money column (`products.sale_price`, declared `$table->float()->default(0)`), and every figure it
 * decides is cash a COD driver collects. Three things could differ on the real engine and none of
 * them is settleable by reading code:
 *
 *   A. **What the column actually is.** `$table->float()` emits a MySQL `double`, not a `FLOAT` —
 *      CLAUDE.md §1 records a caveat attached and then withdrawn on exactly that point. A `double`
 *      holds `0` exactly; a `FLOAT` would too, but the guard's SECOND operand (`price`) is read
 *      off the same type and its cents must survive.
 *
 *   B. **Whether a stored `0` reads back as exactly `0`**, so `SalePriceBase::present()` is false
 *      and the row is treated as "no sale price". If it ever read back as `1.0E-17`, the guard
 *      would silently stop firing and every blank-sale-price product would go back to 0.00 — the
 *      defect, re-opened, with the tests still green on SQLite.
 *
 *   C. **Whether the resulting arithmetic lands on the cent.** 100.00 − 10.00 and
 *      100.00 − (100.00 × 10 / 100) must both be 90.00 when the operands come off the real column,
 *      and the same at a currency that runs to millions.
 *
 * It also measures the one input the host and the FINANCE reading deliberately disagree on — a
 * NEGATIVE sale price, which three MODULE writers of this column accept because they lack the
 * `min:0` the four host validators enforce. `SalePriceBase::present()` is `!empty()`-equivalent and
 * HONOURS a negative (so a negative is charged, as `Product.php`'s own guard has always done),
 * while `StoreInventoryValuation` uses `> 0` and falls through to the list price. That is
 * intentional — `J17` was asked about `0` — and it is asserted here so the divergence is a measured
 * property rather than an accident waiting to be "tidied".
 *
 * WHAT IT DOES NOT DO. It does not touch production and it reconciles nothing live: it builds the
 * two columns from the migration's own declarations in a throwaway database. CLAUDE.md's standing
 * rule is that **the migrations are not the schema**, so a `sale_price` altered by hand on a real
 * server reads however it was altered; settling that needs `SHOW CREATE TABLE products` there.
 *
 * HOW TO RUN. Needs a throwaway MySQL or MariaDB. It creates and drops its own database and refuses
 * a name that does not say it is throwaway.
 *
 *     php tests/Support/Security/bin/verify-j17-sale-price-base-on-mysql.php
 *
 * Exit 0 = every check passed. Exit 1 = a check FAILED (J17's guard does not hold on this engine).
 * Exit 2 = precondition not met (no server) — NOT a pass and NOT a failure.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Commerce\SalePriceBase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$database = getenv('FRESH_MYSQL_DATABASE') ?: 'j17_sale_price_base_verify';

if (! preg_match('/(fresh|verify)/i', $database)) {
    fwrite(STDERR, "Refusing to run against a database whose name says nothing about being throwaway: {$database}\n");
    exit(2);
}

/*
 * AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST. Laravel's `MySqlConnector::hasSocket()`
 * is `isset && ! empty`, and `getDsn()` then ignores `host` and `port` ENTIRELY -- so without this
 * guard, `FRESH_MYSQL_HOST=other-server` on a box that happens to have a local socket connected LOCALLY,
 * created and dropped its database there, and reported a measurement of the local server while the
 * operator believed they had measured the remote one. Found by an independent review on 2026-12-01
 * in two sibling scripts and swept across every script that shares the shape. The direction is safe
 * -- it cannot reach a remote production by accident, only fail to leave the box -- which is why
 * this is a correctness fix rather than an alarm. An explicit socket still wins; an explicit host
 * now suppresses the guess; with neither, the guess stands, which is what keeps these runnable with
 * no environment at all.
 */
$socket = getenv('FRESH_MYSQL_SOCKET');
$hostWasNamed = getenv('FRESH_MYSQL_HOST') !== false && getenv('FRESH_MYSQL_HOST') !== '';
if ($socket === false && ! $hostWasNamed) {
    foreach (['/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock', '/var/lib/mysql/mysql.sock'] as $candidate) {
        if (file_exists($candidate)) {
            $socket = $candidate;
            break;
        }
    }
}

$connection = [
    'driver' => 'mysql',
    'host' => getenv('FRESH_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('FRESH_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket ?: '',
    'database' => $database,
    'username' => getenv('FRESH_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('FRESH_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    /* Production's setting (config/database.php). A reading taken in strict mode would describe a
       server this application never runs on. */
    'strict' => false,
];

$bootstrap = $connection;
$bootstrap['database'] = null;
config(['database.connections.j17_bootstrap' => $bootstrap]);
config(['database.connections.j17' => $connection]);

try {
    DB::connection('j17_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('j17_bootstrap')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4");
} catch (Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: could not create a throwaway database -- {$e->getMessage()}\n");
    exit(2);
}

$failed = 0;
$checks = 0;

$check = function (string $label, $expected, $actual) use (&$failed, &$checks): void {
    $checks++;
    $ok = $expected === $actual;
    $failed += $ok ? 0 : 1;
    printf("  %-62s %-14s %s\n", $label, var_export($actual, true),
        $ok ? 'ok' : '*** FAILED, expected ' . var_export($expected, true) . ' ***');
};

try {
    $server = DB::connection('j17')->selectOne('SELECT VERSION() AS v')->v;
    echo "J17 -- a stored 0 in sale_price means \"no sale price\"\n";
    echo str_repeat('=', 78), "\n";
    echo "server: {$server}\n\n";

    /* The two columns, from `create_products_table.php:31-32` verbatim. Declared through Laravel's
       own builder rather than hand-written DDL, so what is measured is what the migration asks for
       and not a transcription of it. */
    Schema::connection('j17')->create('products_j17', function ($t) {
        $t->id();
        $t->float('price')->default(0);        // create_products_table.php:31
        $t->float('sale_price')->default(0);   // create_products_table.php:32
    });

    echo "[A] what the migration's declarations emit on this engine\n";
    foreach (DB::connection('j17')->select(
        'SELECT COLUMN_NAME, COLUMN_TYPE, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT
           FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME <> ?
          ORDER BY ORDINAL_POSITION',
        [$database, 'products_j17', 'id']
    ) as $c) {
        printf("  %-20s %-10s nullable=%-4s default=%s\n", $c->COLUMN_NAME, $c->COLUMN_TYPE,
            $c->IS_NULLABLE, var_export($c->COLUMN_DEFAULT, true));
        $check("{$c->COLUMN_NAME} is a double, not a FLOAT", 'double', $c->DATA_TYPE);
        $check("{$c->COLUMN_NAME} refuses NULL (so 0 is the only 'blank')", 'NO', $c->IS_NULLABLE);
    }

    /* The insert the product writer really performs for a blank field: `$request->sale_price ?? 0`.
       A NULL must be refused, which is what makes `0` the reachable spelling of "blank". */
    echo "\n[B] a NULL sale price is unreachable, so 0 is the blank state\n";
    $nullRefused = false;
    try {
        DB::connection('j17')->table('products_j17')->insert(['price' => 100.00, 'sale_price' => null]);
    } catch (Throwable $e) {
        $nullRefused = true;
    }
    $check('inserting NULL into sale_price is refused', true, $nullRefused);

    echo "\n[C] does a stored 0 read back as exactly 0, so the guard fires?\n";
    $rows = [
        'blank (the writer default)' => ['price' => 100.00, 'sale_price' => 0],
        'blank, millions currency' => ['price' => 2500000.49, 'sale_price' => 0],
        'genuine sale price' => ['price' => 100.00, 'sale_price' => 80.00],
        'sale price one cent' => ['price' => 100.00, 'sale_price' => 0.01],
        'free product (price 0 too)' => ['price' => 0, 'sale_price' => 0],
        'negative, reachable by module import' => ['price' => 100.00, 'sale_price' => -5.00],
    ];

    $ids = [];
    foreach ($rows as $label => $row) {
        $ids[$label] = DB::connection('j17')->table('products_j17')->insertGetId($row);
    }

    $expected = [
        /* label => [present, baseFor] */
        'blank (the writer default)' => [false, 100.00],
        'blank, millions currency' => [false, 2500000.49],
        'genuine sale price' => [true, 80.00],
        'sale price one cent' => [true, 0.01],
        'free product (price 0 too)' => [false, 0.00],
        'negative, reachable by module import' => [true, -5.00],
    ];

    foreach ($rows as $label => $_) {
        $row = DB::connection('j17')->table('products_j17')->find($ids[$label]);

        $check("present() -- {$label}", $expected[$label][0], SalePriceBase::present($row->sale_price));
        $check("baseFor() -- {$label}", $expected[$label][1], round(SalePriceBase::baseFor($row), 2));
    }

    echo "\n[D] the J17 arithmetic, to the cent, off the real column\n";
    $blank = DB::connection('j17')->table('products_j17')->find($ids['blank (the writer default)']);
    $base = SalePriceBase::baseFor($blank);

    $check('flat 10.00 off a blank sale price', 90.00, round(max($base - 10.00, 0), 2));
    $check('percentage 10% off a blank sale price', 90.00, round(max($base - ($base * 10 / 100), 0), 2));
    $check('and the pre-J17 arithmetic is what it replaces',
        0.00, round(max((float) $blank->sale_price - 10.00, 0), 2));

    $millions = DB::connection('j17')->table('products_j17')->find($ids['blank, millions currency']);
    $bigBase = SalePriceBase::baseFor($millions);

    $check('the cents survive at a currency that runs to millions', 2500000.49, round($bigBase, 2));
    /* 2500000.49 - 10.00 = 2499990.49. The first draft of this line expected 2500000.39, which is
       an arithmetic slip in the EXPECTATION, caught on the first run against the real server --
       recorded because an expectation nobody has executed is not evidence. */
    $check('flat 10.00 off that base', 2499990.49, round($bigBase - 10.00, 2));
    $check('a tier line of 3 at that base', 7500001.47, round($bigBase * 3, 2));

    echo "\n[E] the deliberate divergence with the FINANCE reading, on a negative\n";
    $negative = DB::connection('j17')->table('products_j17')->find($ids['negative, reachable by module import']);

    $check('J17 honours a negative sale price (!empty-equivalent)',
        true, SalePriceBase::present($negative->sale_price));
    $check('StoreInventoryValuation would not (> 0)',
        false, ((float) $negative->sale_price) > 0);

    echo "\n", str_repeat('-', 78), "\n";
    printf("%d checks, %d failed\n", $checks, $failed);
    echo $failed === 0
        ? "J17's guard holds on this engine.\n"
        : "J17's guard DOES NOT hold on this engine. A blank sale price may be charged as 0.00.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: {$e->getMessage()}\n{$e->getTraceAsString()}\n");
    $failed++;
} finally {
    try {
        DB::connection('j17_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    } catch (Throwable $e) {
        fwrite(STDERR, "WARNING: could not drop {$database} -- {$e->getMessage()}\n");
    }
}

exit($failed === 0 ? 0 : 1);
