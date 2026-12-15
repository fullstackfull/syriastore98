#!/usr/bin/env php
<?php

/**
 * `P05-23` / `P5-5` — `CouponRedemptionCoverage` ON THE PRODUCTION ENGINE, AND THE ZERO DATE.
 * =================================================================================================
 *
 * `P05-23` lists `CouponRedemptionCoverage` among the Phase 05 items with no real-MySQL evidence and
 * no recorded decision that none is needed. This is that evidence.
 *
 * WHAT THE CLASS DOES. It answers "from when is this store's coupon-redemption record complete?",
 * because `P4-F134` left every discounted order placed through `order-save` with no
 * `order_coupon_details` row and nothing is backfilled (owner decision `D1` governs financial
 * records). The start is derived -- the day AFTER the latest discounted order that has no detail row
 * -- in ONE aggregate statement over a `leftJoin`.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHAT ONLY A REAL ENGINE CAN SHOW, section by section
 * ------------------------------------------------------------------------------------------------
 *
 *   A. **The statement runs under `ONLY_FULL_GROUP_BY`.** It is four aggregates with NO `GROUP BY`
 *      over a join, which is a single-group query and legal -- but that is a claim about MySQL's
 *      mode, not about SQLite, and `verify-analytics-breakdowns-on-mysql.php` already found a real
 *      defect in this centre that only appeared with that mode on.
 *
 *   B. **`MAX(CASE WHEN ... THEN orders.order_date END)` over a real `DATETIME` column.** SQLite
 *      stores `order_date` as TEXT and compares it lexically; MariaDB compares it as a DATETIME.
 *      They agree for zero-padded `Y-m-d H:i:s` and the point of measuring is that they agree HERE,
 *      on the values this product writes, rather than assuming it.
 *
 *   C. **The fan-out.** Two detail rows on one order must count that order ONCE. The class uses
 *      `COUNT(DISTINCT ...)` for exactly this and says so; on a left join a plain `COUNT(*)` would
 *      double it. Measured on the engine, not on the comment.
 *
 *   D. **THE ZERO DATE, WHICH IS WHY THIS SCRIPT IS NOT A FORMALITY.** `config/database.php` ships
 *      the `mysql` connection with `strict => false`, so `sql_mode` is empty and MariaDB ACCEPTS
 *      `0000-00-00 00:00:00` into `orders.order_date` (a nullable `dateTime`). SQLite cannot produce
 *      such a value, so no Feature test can reach this path. `CarbonImmutable::parse()` does NOT
 *      throw on it -- measured: it yields `-0001-11-30` -- so `MAX()` returning a zero date makes
 *      `completeFrom()` answer the 1st of December in the year 2 BC, which every consumer reads as
 *      "complete since before any order existed". **An unrecorded redemption would then be reported
 *      as a sound all-time figure**, which is the precise failure `P5-5` and `ANA-007` exist to
 *      prevent: not a missing figure, a confidently wrong one.
 *
 *      This section MEASURES that rather than asserting a fix. What it asks is: can the value be
 *      stored, does the aggregate return it, and what does the class then say? The answer decides
 *      whether there is a defect, and the `mariadb` connection (`strict => true`, which that
 *      connection's own sibling script records as what production runs) is measured beside it, so
 *      the finding is stated with its blast radius rather than as a worst case.
 *
 *   E. **The tenancy claim the class makes and cannot defend with a predicate.**
 *      `order_coupon_details` HAS NO `store_id` column -- the class's docblock measures that and says
 *      the defence `LedgerCoverage` has is therefore unavailable, resting instead on the claim that
 *      "`order_coupon_details` rows are reachable only through their order, which is scoped". That
 *      claim has never been executed. Here a detail row is attached to store B's order while store A
 *      is asked for its coverage, and A's figures must not move.
 *
 * ------------------------------------------------------------------------------------------------
 *  PRECONDITIONS, stated so a failure is not mistaken for a defect
 * ------------------------------------------------------------------------------------------------
 *
 *   - a reachable MySQL/MariaDB with an account that may CREATE and DROP a database;
 *   - `SEC13_MYSQL_SOCKET` (or `_HOST`/`_PORT`), `_USERNAME`, `_PASSWORD`. Root commonly uses
 *     `auth_socket`, so the UNIX socket is the working path and TCP answers "Access denied" -- which
 *     is not a permissions problem;
 *   - `SEC13_MYSQL_DATABASE` must contain `verify`; the run aborts otherwise, because it DROPs.
 *
 * usage:  tests/Support/Security/bin/verify-coupon-redemption-coverage-on-mysql.php
 *
 * exit:   0 every check held · 1 a check failed · 2 preconditions not met
 */

require __DIR__.'/../../../../vendor/autoload.php';

$app = require_once __DIR__.'/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Metrics\CouponRedemptionCoverage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

config(['cache.default' => 'array']);

$socket = getenv('SEC13_MYSQL_SOCKET') ?: '';
$host = getenv('SEC13_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('SEC13_MYSQL_PORT') ?: '3306';
$username = getenv('SEC13_MYSQL_USERNAME') ?: 'root';
$password = getenv('SEC13_MYSQL_PASSWORD') ?: '';
$database = getenv('SEC13_MYSQL_DATABASE') ?: ('coupon_coverage_verify_'.bin2hex(random_bytes(4)));

echo "COUPON REDEMPTION COVERAGE ON MariaDB — AND WHAT A ZERO DATE DOES TO IT\n";
echo str_repeat('=', 97)."\n\n";

if (! str_contains($database, 'verify')) {
    fwrite(STDERR, "PRECONDITION NOT MET: refusing the database name '{$database}'.\n"
        ."  Its name must contain 'verify'. This script issues DROP DATABASE.\n");
    exit(2);
}

/*
 * TWO CONNECTIONS ONTO THE SAME DATABASE, and that is the whole instrument for section D.
 * `crc_loose` mirrors the shipped `mysql` connection (`strict => false`, so `sql_mode` is empty and
 * a zero date is accepted); `crc_strict` mirrors `mariadb` (`strict => true`), which is what that
 * connection's sibling scripts record as production. Measuring both states the finding with its
 * blast radius instead of as a worst case.
 */
$common = ['driver' => 'mysql', 'host' => $host, 'port' => $port, 'unix_socket' => $socket,
    'username' => $username, 'password' => $password, 'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'engine' => null];

config(['database.connections.crc_root' => $common + ['database' => '', 'strict' => false]]);
config(['database.connections.crc_loose' => $common + ['database' => $database, 'strict' => false]]);
config(['database.connections.crc_strict' => $common + ['database' => $database, 'strict' => true]]);

try {
    DB::connection('crc_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (\Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: could not create `{$database}`: ".$e->getMessage()."\n");
    exit(2);
}

register_shutdown_function(static function () use ($database) {
    try {
        DB::purge('crc_loose');
        DB::purge('crc_strict');
        DB::connection('crc_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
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

config(['database.default' => 'crc_loose']);
DB::setDefaultConnection('crc_loose');
DB::purge('crc_loose');

echo "SCHEMA\n";

$exit = 1;

try {
    $exit = $app->make(Illuminate\Contracts\Console\Kernel::class)
        ->call('migrate', ['--force' => true, '--database' => 'crc_loose']);
} catch (\Throwable $e) {
    fwrite(STDERR, 'migrate failed: '.$e->getMessage()."\n");
}

check('the real migrations run against MySQL', $exit === 0);
check('`orders.order_date` exists and `order_coupon_details` has NO store_id, as the class states',
    Schema::connection('crc_loose')->hasColumn('orders', 'order_date')
    && ! Schema::connection('crc_loose')->hasColumn('order_coupon_details', 'store_id'));

$orderDateType = DB::connection('crc_loose')->selectOne(
    'SELECT DATA_TYPE AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
    [$database, 'orders', 'order_date']
);

check('`orders.order_date` really is a DATETIME here, which is what SQLite cannot be',
    strtolower((string) ($orderDateType->t ?? '')) === 'datetime',
    'DATA_TYPE = '.var_export($orderDateType->t ?? null, true));

$nextOrder = 1;

/** One discounted order of a store, optionally with a detail row. Returns its id. */
function discountedOrder(string $connection, int $storeId, ?string $orderDate, bool $withDetail, int $details = 1): int
{
    global $nextOrder;

    $ref = 'CRC-'.$storeId.'-'.($nextOrder++);

    $id = DB::connection($connection)->table('orders')->insertGetId([
        'store_id' => $storeId,
        'product_order_id' => $ref,
        'order_date' => $orderDate,
        'is_guest' => 1,
        'product_price' => 100,
        'coupon_price' => 10,
        'final_price' => 90,
        'payment_status' => 'Paid',
        'created_by' => 1,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ]);

    for ($i = 0; $withDetail && $i < $details; $i++) {
        DB::connection($connection)->table('order_coupon_details')->insert([
            'order_id' => $id,
            'product_order_id' => $ref,
            'coupon_id' => 1,
            'coupon_name' => 'Ten off',
            'coupon_code' => 'TEN'.$i,
            'coupon_discount_type' => 'flat',
            'coupon_discount_number' => 10,
            'coupon_discount_amount' => 10,
            'coupon_final_amount' => 90,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
    }

    return $id;
}

// =================================================================================================
// A + B. the aggregate runs, and the derived start is the day after the latest unrowed order
// =================================================================================================

echo "\nA+B. THE AGGREGATE UNDER MySQL, AND THE DERIVED START\n";

$storeA = 301;

discountedOrder('crc_loose', $storeA, '2026-03-04 09:00:00', withDetail: true);
discountedOrder('crc_loose', $storeA, '2026-03-05 23:45:00', withDetail: false);
discountedOrder('crc_loose', $storeA, '2026-03-02 10:00:00', withDetail: false);

/*
 * WHAT `strict => false` ACTUALLY SETS, measured rather than assumed -- the first version of this
 * check asserted an EMPTY sql_mode and failed: Laravel sets `NO_ENGINE_SUBSTITUTION`, not nothing.
 * The property that matters is not emptiness but the ABSENCE of the flags that would refuse a zero
 * date, so that is what is asserted; the acceptance itself is measured in section D.
 */
$mode = DB::connection('crc_loose')->selectOne('SELECT @@SESSION.sql_mode AS m');
$loose = strtoupper((string) ($mode->m ?? ''));

check('the shipped `mysql` connection carries none of the flags that would refuse a zero date',
    ! str_contains($loose, 'STRICT_') && ! str_contains($loose, 'NO_ZERO_DATE') && ! str_contains($loose, 'NO_ZERO_IN_DATE'),
    'sql_mode = '.var_export($mode->m ?? null, true));

$coverage = null;
$threw = null;

try {
    $coverage = CouponRedemptionCoverage::forStore($storeA);
} catch (\Throwable $e) {
    $threw = get_class($e).': '.substr($e->getMessage(), 0, 140);
}

check('the four-aggregate statement runs on MariaDB at all', $threw === null, (string) $threw);

if ($coverage !== null) {
    check('it counts 3 discounted orders', $coverage->discountedOrders() === 3,
        'discountedOrders = '.$coverage->discountedOrders());
    check('it counts 2 without a detail row', $coverage->ordersWithoutRow() === 2,
        'ordersWithoutRow = '.$coverage->ordersWithoutRow());
    check('the record is NOT complete', ! $coverage->isComplete());
    check('the start is the day AFTER the latest unrowed order, from MAX() over a real DATETIME',
        $coverage->completeFrom()?->toDateTimeString() === '2026-03-06 00:00:00',
        'completeFrom = '.var_export($coverage->completeFrom()?->toDateTimeString(), true)
        .' (the latest unrowed order is 2026-03-05 23:45:00, so the 23:45 time must not leak into the start)');
}

// =================================================================================================
// C. the fan-out
// =================================================================================================

echo "\nC. TWO DETAIL ROWS ON ONE ORDER COUNT THAT ORDER ONCE\n";

$storeB = 302;
discountedOrder('crc_loose', $storeB, '2026-04-01 08:00:00', withDetail: true, details: 2);

$fan = CouponRedemptionCoverage::forStore($storeB);

check('one order with TWO detail rows is counted once, not twice', $fan->discountedOrders() === 1,
    'discountedOrders = '.$fan->discountedOrders().' — a plain COUNT(*) over this left join would read 2');
check('and it is complete, because that order has its row', $fan->isComplete());

// =================================================================================================
// D. the zero date
// =================================================================================================

echo "\nD. THE ZERO DATE — accepted by the shipped `mysql` connection, impossible on SQLite\n";

$storeC = 303;
$zeroStored = true;
$zeroError = '';

try {
    discountedOrder('crc_loose', $storeC, '0000-00-00 00:00:00', withDetail: false);
} catch (\Throwable $e) {
    $zeroStored = false;
    $zeroError = get_class($e).': '.substr($e->getMessage(), 0, 140);
}

check('a zero `order_date` is ACCEPTED through the shipped `mysql` connection (strict => false)',
    $zeroStored, $zeroStored ? '' : 'refused: '.$zeroError);

if ($zeroStored) {
    $stored = DB::connection('crc_loose')->table('orders')->where('store_id', $storeC)->value('order_date');
    check('and it is stored as a zero date rather than silently nulled',
        str_starts_with((string) $stored, '0000-00-00'), 'order_date = '.var_export($stored, true));

    $zeroCoverage = null;
    $zeroThrew = null;

    try {
        $zeroCoverage = CouponRedemptionCoverage::forStore($storeC);
    } catch (\Throwable $e) {
        $zeroThrew = get_class($e).': '.substr($e->getMessage(), 0, 140);
    }

    check('`forStore()` does not raise on it', $zeroThrew === null, (string) $zeroThrew);

    if ($zeroCoverage !== null) {
        $from = $zeroCoverage->completeFrom()?->toDateTimeString();
        $year = (int) ($zeroCoverage->completeFrom()?->format('Y') ?? 2026);

        echo "        MEASURED: completeFrom = ".var_export($from, true)
            .", isComplete = ".var_export($zeroCoverage->isComplete(), true)
            .", hasNothingComplete = ".var_export($zeroCoverage->hasNothingComplete(), true)."\n";

        /*
         * THE ASSERTION IS THE HONEST ONE: a store with an unrecorded redemption must not be told
         * its record is complete from a date in antiquity. `CarbonImmutable::parse()` does not throw
         * on `0000-00-00 00:00:00` -- it yields `-0001-11-30` -- so without a guard the figure reads
         * "sound since before any order existed", which is a confidently wrong answer rather than a
         * missing one. Either the class refuses the value (completeFrom null, hasNothingComplete
         * true) or it returns a sane date; a year below 1970 is neither.
         */
        check('the coverage start is not a nonsense date — an unrecorded redemption must not read as sound all-time',
            $zeroCoverage->completeFrom() === null || $year >= 1970,
            'completeFrom = '.var_export($from, true).', year = '.$year
            .'. A consumer reads this as "complete from then", so an unrecorded redemption is '
            .'reported as a sound all-time figure.');
    }
}

echo "\n   …and the same value through a `strict => true` connection, which is what production runs\n";

$storeD = 304;
$strictRefused = false;
$strictError = '';

try {
    discountedOrder('crc_strict', $storeD, '0000-00-00 00:00:00', withDetail: false);
} catch (\Throwable $e) {
    $strictRefused = true;
    $strictError = substr($e->getMessage(), 0, 120);
}

check('a `strict => true` connection REFUSES the zero date, which bounds the finding to the `mysql` connection',
    $strictRefused, $strictRefused ? 'refused with: '.$strictError : 'it was accepted here too, so the finding is not bounded');

// =================================================================================================
// E. the tenancy claim, executed
// =================================================================================================

echo "\nE. A DETAIL ROW ON ANOTHER STORE'S ORDER CHANGES NOTHING HERE\n";

$storeE = 305;
$storeF = 306;

discountedOrder('crc_loose', $storeE, '2026-05-01 10:00:00', withDetail: false);
$before = CouponRedemptionCoverage::forStore($storeE);

/* Store F's order, WITH a detail row. `order_coupon_details` has no `store_id`, so the only thing
   keeping this out of E's figures is the join through `orders`, which carries the predicate. */
discountedOrder('crc_loose', $storeF, '2026-05-02 10:00:00', withDetail: true);

$after = CouponRedemptionCoverage::forStore($storeE);

check('store E\'s discounted-order count is unmoved by store F\'s order',
    $after->discountedOrders() === $before->discountedOrders(),
    'before = '.$before->discountedOrders().', after = '.$after->discountedOrders());
check('store E\'s uncovered count is unmoved, so F\'s detail row did not count as E\'s cover',
    $after->ordersWithoutRow() === $before->ordersWithoutRow(),
    'before = '.$before->ordersWithoutRow().', after = '.$after->ordersWithoutRow());
check('and store E\'s start is unmoved',
    $after->completeFrom()?->toDateTimeString() === $before->completeFrom()?->toDateTimeString(),
    'before = '.var_export($before->completeFrom()?->toDateTimeString(), true)
    .', after = '.var_export($after->completeFrom()?->toDateTimeString(), true));

echo "\n{$checks} checks, {$failed} failed\n";

exit($failed === 0 ? 0 : 1);
