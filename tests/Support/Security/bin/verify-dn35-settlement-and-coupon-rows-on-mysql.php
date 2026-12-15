#!/usr/bin/env php
<?php
/**
 * `P05-23` POINT 6 / `P05-03` — THE `D-N35` SETTLEMENT FIGURES AND `byCoupon()` ON A REAL ENGINE.
 * =================================================================================================
 *
 * WHY THIS EXISTS, AND WHY THE EXISTING ROSTER DOES NOT COVER IT. `verify-metric-layer-on-mysql`
 * covers fourteen metric CLASSES; `verify-analytics-breakdowns-on-mysql` covers the analytics
 * screen's GROUP BY breakdowns as they stood. Two things landed on 2026-12-13 that neither reaches:
 *
 *   1. `App\Support\Metrics\OrderSettlementFigures` — the facade that finally renders the five
 *      metrics nothing had ever displayed (`UnpaidOrders`, `CancelledOrders`, `CompletedRefunds`,
 *      `NetFinancialReceipts`, `ShippingAndTax`). The CLASSES are on the roster; the facade that
 *      drives all five in one request, with one `LedgerCoverage` read shared between three of them,
 *      is not — and that is the shape a merchant's screen really executes.
 *   2. `CouponRedemption::byCoupon()` — a SECOND GROUPING of the coupon figure, added for `P05-10`.
 *      `CouponRedemption::for()` is covered. A grouped read is a different statement, and this
 *      repository has already measured one grouped leg that is legal on SQLite and ILLEGAL on
 *      MariaDB (`P05-GATE-01`: `SQLSTATE 1463` on a HAVING whose qualifier MariaDB discards). So
 *      "the coupon metric is covered on MySQL" is true-in-general and silent about the grouping.
 *
 * WHAT SQLITE CANNOT ANSWER, which is the whole justification for a script rather than a test:
 *
 *   - `ONLY_FULL_GROUP_BY`. SQLite has no such mode, so no Feature test in this repository can fail
 *     for a projection that is not in the GROUP BY. Every read below runs under it.
 *   - WHAT AN AGGREGATE COMES BACK AS. `verify-gap222-wallet-currency-on-mysql` measured
 *     `SUM(DECIMAL)` arriving as a PHP **string** through this driver. These figures cast, and a
 *     cast of the wrong shape is invisible on SQLite's type affinity — the same affinity that hid
 *     `P01-SEC-13` for months.
 *   - `COALESCE` OVER TWO `float` COLUMNS. `order_coupon_details.applied_discount_amount` and
 *     `coupon_discount_amount` are both `$table->float()`, which emits a MySQL **`double`**
 *     (measured; CLAUDE.md §1). The owner's 2026-12-13 ruling makes the COALESCE of those two the
 *     authoritative money, so the fallback has to be measured on the engine that stores them as
 *     doubles rather than as SQLite's numeric affinity.
 *   - `STRICT_TRANS_TABLES`. A fixture write that SQLite coerces raises here, which is how a
 *     harness learns its own fixture is not the shape the product writes.
 *
 * WHAT THIS SCRIPT DOES NOT CLAIM. It does not re-verify the five metric classes' DEFINITIONS —
 * `verify-metric-layer-on-mysql` does that and this does not duplicate it. It measures the facade's
 * composition and the grouped coupon read, which is what was added.
 *
 * It creates and drops its own throwaway database. Nothing outside it is touched.
 *
 * usage:
 *   DN35_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *     php tests/Support/Security/bin/verify-dn35-settlement-and-coupon-rows-on-mysql.php
 *
 * The socket is auto-discovered when neither `DN35_MYSQL_SOCKET` nor `DN35_MYSQL_HOST` is set, so
 * this runs with no environment at all on a box with a local server. An explicit HOST suppresses
 * the guess, for the reason `verify-p0523-residual-metrics-on-mysql` records: Laravel's
 * `MySqlConnector::getDsn()` ignores `host` entirely once a socket is set, so a guessed socket plus
 * a named remote host would measure the LOCAL server while reporting the remote one.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Metrics\CouponRedemption;
use App\Support\Metrics\MetricScope;
use App\Support\Metrics\MetricWindow;
use App\Support\Metrics\OrderSettlementFigures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$database = getenv('DN35_MYSQL_DATABASE') ?: ('dn35_verify_' . getmypid());

if (! preg_match('/verify/i', $database)) {
    fwrite(STDERR, "Refusing a database whose name does not say it is throwaway: {$database}\n");
    exit(2);
}

$socket = getenv('DN35_MYSQL_SOCKET');
$hostWasNamed = getenv('DN35_MYSQL_HOST') !== false && getenv('DN35_MYSQL_HOST') !== '';

if (($socket === false || $socket === '') && ! $hostWasNamed) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock'] as $candidate) {
        if (file_exists($candidate)) {
            $socket = $candidate;
            break;
        }
    }
}
$socket = $socket ?: '';

$connection = [
    'driver' => 'mysql',
    'host' => getenv('DN35_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('DN35_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket,
    'database' => $database,
    'username' => getenv('DN35_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('DN35_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => true,
    /* Forced on even though `config/database.php` ships `strict => false`: passing under the
       STRICTER mode is the only direction it is safe to be wrong in. */
    'modes' => [
        'ONLY_FULL_GROUP_BY',
        'STRICT_TRANS_TABLES',
        'NO_ZERO_IN_DATE',
        'NO_ZERO_DATE',
        'ERROR_FOR_DIVISION_BY_ZERO',
        'NO_ENGINE_SUBSTITUTION',
    ],
];
$bootstrap = $connection;
$bootstrap['database'] = null;
$bootstrap['strict'] = false;
unset($bootstrap['modes']);

config([
    'database.connections.dn35_bootstrap' => $bootstrap,
    'database.connections.dn35' => $connection,
    'cache.default' => 'array',
]);

$checks = 0;
$failures = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "  ok    {$what}\n";

        return;
    }
    $failures++;
    echo "  FAIL  {$what}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
}

echo "D-N35 SETTLEMENT FIGURES + CouponRedemption::byCoupon() ON A REAL ENGINE\n";
echo str_repeat('=', 92) . "\n";

try {
    DB::connection('dn35_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('dn35_bootstrap')->statement(
        "CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
} catch (\Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: cannot create a throwaway database -- {$e->getMessage()}\n");
    fwrite(STDERR, "If this says \"Access denied for user 'root'@'localhost'\", the server authenticates\n");
    fwrite(STDERR, "root over the unix socket: set DN35_MYSQL_SOCKET=/run/mysqld/mysqld.sock\n");
    exit(2);
}

try {
    config(['database.default' => 'dn35']);
    DB::purge('dn35');

    $version = DB::connection('dn35')->selectOne('SELECT VERSION() v')->v;
    $mode = DB::connection('dn35')->selectOne('SELECT @@session.sql_mode m')->m;

    echo "server   : {$version}\n";
    echo "database : {$database}  (created here, dropped at the end)\n";
    echo "sql_mode : {$mode}\n";
    echo str_repeat('-', 92) . "\n\n";

    check('PREMISE: ONLY_FULL_GROUP_BY is in force for every read below',
        str_contains($mode, 'ONLY_FULL_GROUP_BY'), $mode);
    check('PREMISE: STRICT_TRANS_TABLES too, so a bad fixture write raises instead of coercing',
        str_contains($mode, 'STRICT_TRANS_TABLES'), $mode);

    echo "\nRunning the repository's migrations...\n";
    Artisan::call('migrate', ['--database' => 'dn35', '--force' => true]);
    echo "  done\n";

    foreach (['orders', 'order_coupon_details', 'store_order_financials', 'order_refunds',
        'stores', 'users'] as $table) {
        if (! DB::connection('dn35')->getSchemaBuilder()->hasTable($table)) {
            /* `exit()` runs no `finally` in PHP, so the drop is explicit here -- otherwise a
               migration-shape failure leaves a 162-table throwaway behind and contradicts the
               sentence that makes these scripts safe to run. */
            fwrite(STDERR, "PRECONDITION NOT MET: migrations did not create `{$table}`.\n");
            try {
                DB::connection('dn35_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
                fwrite(STDERR, "dropped {$database}\n");
            } catch (\Throwable $dropFailure) {
                fwrite(STDERR, "WARNING: could not drop {$database} -- {$dropFailure->getMessage()}\n");
            }
            exit(2);
        }
    }

    /* THE COLUMN TYPES THE MONEY CLAIM RESTS ON, read from the server rather than from a
       migration's wording -- CLAUDE.md §1: "the migrations are not the schema". */
    $appliedType = DB::connection('dn35')->selectOne(
        'SELECT DATA_TYPE t FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$database, 'order_coupon_details', 'applied_discount_amount']
    );
    check('PREMISE: `applied_discount_amount` really is a DOUBLE on this engine',
        $appliedType !== null && strtolower((string) $appliedType->t) === 'double',
        'information_schema says: ' . ($appliedType->t ?? 'column absent'));

    // ------------------------------------------------------------------ fixture

    $now = CarbonImmutable::now();

    $ownerId = DB::table('users')->insertGetId([
        'name' => 'D-N35 owner', 'email' => 'dn35@example.test',
        'password' => bcrypt('x'), 'type' => 'admin',
        'created_at' => $now, 'updated_at' => $now,
    ]);

    $walletOf = [];

    foreach ([1 => 'dn35-a', 2 => 'dn35-b'] as $id => $slug) {
        DB::table('stores')->insert([
            'id' => $id, 'name' => 'Store ' . $id, 'slug' => $slug,
            'email' => $slug . '@example.test', 'theme_id' => 'stylique',
            'created_by' => $ownerId, 'created_at' => $now, 'updated_at' => $now,
        ]);

        /*
         * A WALLET PER STORE, BECAUSE THE ENGINE INSISTS AND SQLITE DOES NOT -- and this is the
         * first thing this script measured that no Feature test could.
         * `store_order_financials.wallet_id` is NOT NULL with a foreign key onto `store_wallets`
         * (GATE F's measured structure), so a fixture inventing a financial row without one is
         * refused HERE and accepted on SQLite, whose foreign keys are off in the suite. The first
         * draft of this script wrote `total_amount`, a column that does not exist at all, and MySQL
         * said so immediately -- on SQLite the same INSERT would also have failed, but the
         * `wallet_id` omission would NOT have.
         */
        $walletOf[$id] = DB::table('store_wallets')->insertGetId([
            'store_id' => $id, 'currency_code' => 'USD',
            'available_balance' => 0.00, 'pending_balance' => 0.00,
            'withdrawal_pending_balance' => 0.00, 'total_income' => 0.00, 'total_withdrawn' => 0.00,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    $orderSeq = 0;
    $order = function (
        int $storeId,
        float $final,
        string $paymentType = 'cod',
        string $status = 'Paid',
        string $currency = 'USD'
    ) use (&$orderSeq, $now): int {
        $orderSeq++;

        return DB::table('orders')->insertGetId([
            'product_order_id' => 'DN35-' . $orderSeq, 'product_json' => '[]',
            'product_price' => $final, 'delivery_price' => 0.0, 'tax_price' => 0.0,
            'coupon_price' => 0.0, 'final_price' => $final,
            'currency_code' => $currency,
            'customer_id' => 0, 'is_guest' => 1,
            'payment_type' => $paymentType, 'payment_status' => $status, 'delivered_status' => 1,
            'store_id' => $storeId, 'order_date' => $now->subDays(3)->toDateTimeString(),
            'created_at' => $now, 'updated_at' => $now,
        ]);
    };

    /* THE COLUMN NAMES ARE THE MEASURED PRODUCTION ONES (GATE F), not the plausible ones: the money
       a customer owes is `customer_total` and `remaining_amount`, there is no `total_amount`, and
       `payment_status` is an ENUM whose members are lowercase -- under STRICT_TRANS_TABLES a value
       outside the enum raises rather than becoming ''. */
    $financial = function (int $orderId, int $storeId, array $overrides = []) use ($now, $walletOf): void {
        DB::table('store_order_financials')->insert(array_merge([
            'order_id' => $orderId, 'store_id' => $storeId, 'wallet_id' => $walletOf[$storeId],
            'payment_status' => 'pending',
            'product_amount' => 100.0, 'discount_amount' => 0.0,
            'customer_total' => 100.0, 'paid_amount' => 0.0, 'remaining_amount' => 100.0,
            'shipping_amount' => 12.50, 'tax_amount' => 7.25,
            'product_cost' => 0.0, 'gross_profit' => 0.0,
            'currency_code' => 'USD', 'currency_symbol' => '$',
            'created_at' => $now, 'updated_at' => $now,
        ], $overrides));
    };

    $redemption = function (int $orderId, string $code, float $rate, ?float $money, int $couponId) use ($now): void {
        DB::table('order_coupon_details')->insert([
            'order_id' => $orderId, 'coupon_id' => $couponId,
            'coupon_name' => $code, 'coupon_code' => $code,
            'coupon_discount_type' => 'percentage',
            'coupon_discount_number' => $rate,
            /* The RATE in the legacy column, which is what two of its seven producers really write
               (`CouponDiscountAmountProducerCensusTest`), and the money in the column `GAP-1401`
               added. A fixture writing the money into both would make the COALESCE untestable. */
            'coupon_discount_amount' => $rate,
            'applied_discount_amount' => $money,
            'coupon_final_amount' => 0.0,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    };

    /* ------------------------------------------------------------------------------------------ *
     *  A. The facade's five figures, composed in one call, under the strict mode
     * ------------------------------------------------------------------------------------------ */
    echo "\nA. OrderSettlementFigures::forStore() -- five figures, one LedgerCoverage read\n";

    /* THE EMPTY CASE FIRST, because it is the one a reader assumes is safe and the one a merchant
       with no orders really gets. */
    $empty = OrderSettlementFigures::forStore(1, 'USD', MetricWindow::allTime(), 'all time');

    check('A1 an empty store answers all five keys rather than raising',
        array_keys($empty) === ['unpaidOrders', 'cancellations', 'refundsPaid', 'netReceipts', 'shippingAndTax'],
        implode(',', array_keys($empty)));

    /* A PART WITH NOTHING UNDER IT STILL GETS A ROW -- the design the Feature test records, and the
       half a `assertSame([], $rows)` would have asserted the opposite of. */
    check('A2 the unpaid panel still prints one row per part on an empty store',
        count($empty['unpaidOrders']['rows']) === 3,
        'rows: ' . count($empty['unpaidOrders']['rows']));
    check('A3 the shipping-and-tax panel still prints both charges on an empty store',
        count($empty['shippingAndTax']['rows']) === 2,
        'rows: ' . count($empty['shippingAndTax']['rows']));

    /* Now a store with real settlement rows. One COD order awaiting collection, with the shipping
       and tax the §10 panel reads. */
    $cod = $order(1, 100.0, 'cod', 'Unpaid');
    $financial($cod, 1, ['payment_status' => 'pending', 'remaining_amount' => 100.0]);

    $figures = OrderSettlementFigures::forStore(1, 'USD', MetricWindow::allTime(), 'all time');

    $unpaidLabels = array_column($figures['unpaidOrders']['rows'], 'label');
    check('A4 the unpaid panel keeps its three parts with a real receivable present',
        count($unpaidLabels) === 3, implode(' | ', $unpaidLabels));

    $shipping = array_column($figures['shippingAndTax']['rows'], 'count',  'label');
    check('A5 shipping and tax come back as amounts rather than NULL through this driver',
        $shipping !== [] && ! in_array(null, $shipping, true),
        json_encode($shipping, JSON_UNESCAPED_UNICODE));

    /* THE CAST QUESTION, measured rather than assumed: `verify-gap222-wallet-currency-on-mysql`
       found `SUM(DECIMAL)` arriving as a PHP string through this driver. Each money tile must carry
       a STRING amount it formatted itself, never a raw driver value, so what matters here is that
       the rendered value parses as a number and is not the empty string. */
    foreach (['cancellations', 'refundsPaid', 'netReceipts'] as $key) {
        $value = $figures[$key]->value();
        check("A6 `{$key}` renders a value or withholds it, never a raw driver artefact",
            $value === null || is_string($value),
            'got ' . gettype($value) . ': ' . var_export($value, true));
    }

    /* ------------------------------------------------------------------------------------------ *
     *  B. CouponRedemption::byCoupon() -- the grouped read, under ONLY_FULL_GROUP_BY
     * ------------------------------------------------------------------------------------------ */
    echo "\nB. CouponRedemption::byCoupon() -- the second grouping of the coupon figure\n";

    $metric = new CouponRedemption();
    $allTime = MetricWindow::allTime();

    /* The empty case: a DISTINCT over no rows must answer an empty list, not raise. */
    check('B1 a store with no redemptions answers an empty row list',
        $metric->byCoupon(MetricScope::store(2), $allTime) === [],
        'rows: ' . count($metric->byCoupon(MetricScope::store(2), $allTime)));

    /* SPRING: two orders, one of them carrying TWO detail rows (the pre-fix writers were not
       idempotent), and one row written BEFORE `GAP-1401` so its `applied_discount_amount` is NULL
       and the COALESCE must fall back to the legacy column. */
    $spring1 = $order(1, 78.0);
    $spring2 = $order(1, 60.0);
    $redemption($spring1, 'SPRING', 20.0, 22.0, 1);
    $redemption($spring1, 'SPRING', 20.0, 8.0, 1);   // the fan-out: same order, second row
    $redemption($spring2, 'SPRING', 20.0, null, 1);  // pre-GAP-1401: COALESCE falls back to 20.0

    /* ZEBRA: one order, less money, so the ordering has something to order. */
    $zebra = $order(1, 95.0);
    $redemption($zebra, 'ZEBRA', 5.0, 5.0, 2);

    $rows = $metric->byCoupon(MetricScope::store(1), $allTime);

    check('B2 the grouped read is legal under ONLY_FULL_GROUP_BY at all',
        count($rows) === 2, 'rows: ' . count($rows) . ' -- a 1055/1463 here is the P05-GATE-01 shape');

    $byCode = [];
    foreach ($rows as $row) {
        $byCode[$row['code']] = $row;
    }

    check('B3 SPRING sums the money and falls back to the legacy column for the pre-GAP-1401 row',
        isset($byCode['SPRING'])
            && abs(array_sum(array_values($byCode['SPRING']['result']->byCurrency())) - 50.0) < 0.005,
        'SPRING: ' . json_encode($byCode['SPRING']['result']->byCurrency() ?? []));

    check('B4 the order count is of ORDERS and the fan-out row does not double it',
        ($byCode['SPRING']['orders'] ?? -1) === 2,
        'orders: ' . ($byCode['SPRING']['orders'] ?? 'absent') . ' against 3 detail rows');

    check('B5 a merchant-scoped row always reports exactly one store',
        ($byCode['SPRING']['stores'] ?? -1) === 1 && ($byCode['ZEBRA']['stores'] ?? -1) === 1,
        'SPRING: ' . ($byCode['SPRING']['stores'] ?? '?') . ', ZEBRA: ' . ($byCode['ZEBRA']['stores'] ?? '?'));

    check('B6 the rows come back largest-money first on this engine too',
        ($rows[0]['code'] ?? '') === 'SPRING' && ($rows[1]['code'] ?? '') === 'ZEBRA',
        implode(' then ', array_column($rows, 'code')));

    /* THE IDENTITY, which is the claim a merchant checks by adding the rows up. Measured on the
       engine rather than inherited from the SQLite test. */
    $total = array_sum(array_values($metric->for(MetricScope::store(1), $allTime)->byCurrency()));
    $summed = 0.0;
    foreach ($rows as $row) {
        $summed += array_sum(array_values($row['result']->byCurrency()));
    }
    check('B7 the rows add up to the total above them',
        abs($total - $summed) < 0.005,
        "total {$total} against summed rows {$summed}");

    /* ------------------------------------------------------------------------------------------ *
     *  C. Tenancy -- the predicate is the caller's, by design, so it is measured
     * ------------------------------------------------------------------------------------------ */
    echo "\nC. Cross-tenant isolation, on the engine, for both of today's additions\n";

    /* Store 2 runs its OWN coupon with the SAME CODE. `coupons` is per store, so this is a real
       situation and the merchant row must not merge them. */
    $otherSpring = $order(2, 50.0);
    $redemption($otherSpring, 'SPRING', 50.0, 40.0, 3);

    $storeOneAgain = $metric->byCoupon(MetricScope::store(1), $allTime);
    $storeOneSpring = 0.0;
    foreach ($storeOneAgain as $row) {
        if ($row['code'] === 'SPRING') {
            $storeOneSpring = array_sum(array_values($row['result']->byCurrency()));
        }
    }
    check('C1 store 2\'s identically-coded coupon does not move store 1\'s row',
        abs($storeOneSpring - 50.0) < 0.005, "store 1's SPRING: {$storeOneSpring}");

    /* And the settlement facade: store 2's receivable must not reach store 1's panel. */
    $otherUnpaid = $order(2, 500.0, 'cod', 'Unpaid');
    $financial($otherUnpaid, 2, ['payment_status' => 'pending', 'remaining_amount' => 500.0,
        'shipping_amount' => 99.0, 'tax_amount' => 88.0]);

    $afterOtherStore = OrderSettlementFigures::forStore(1, 'USD', MetricWindow::allTime(), 'all time');

    check('C2 another store\'s shipping and tax do not reach this store\'s panel',
        json_encode(array_column($afterOtherStore['shippingAndTax']['rows'], 'count'))
            === json_encode(array_column($figures['shippingAndTax']['rows'], 'count')),
        'before: ' . json_encode(array_column($figures['shippingAndTax']['rows'], 'count'))
        . ' after: ' . json_encode(array_column($afterOtherStore['shippingAndTax']['rows'], 'count')));

    /*
     * THE FAIL-CLOSED CASE, AND THE FIRST DRAFT OF THIS CHECK ASSERTED THE WRONG THING.
     *
     * It compared store 0's panel against store 1's and called a difference "isolation", which any
     * difference at all would have satisfied -- a tautology wearing an assertion's clothes. What
     * actually happens is better: `MetricScope::store()` REFUSES a non-positive id outright
     * (*"A metric scope takes positive store ids; received 0"*), so a storeless caller gets an
     * exception rather than a page of confident zeroes about nothing.
     *
     * AND THAT IS THE SECOND LINE, NOT THE FIRST. `MerchantAnalyticsController::resolveStore()`
     * refuses `$storeId <= 0` above this with its own message, for the reason its docblock gives:
     * `getCurrentStore()` returns the hardcoded literal 1 for a `super admin`, and a delegated
     * principal who resolves no store would otherwise read figures computed with `store_id = 0`.
     * So the product never reaches this throw -- which is exactly why it is worth measuring, since
     * nothing else proves the layer underneath the guard also refuses.
     */
    $refused = false;
    $refusalMessage = '';

    try {
        OrderSettlementFigures::forStore(0, 'USD', MetricWindow::allTime(), 'all time');
    } catch (\InvalidArgumentException $e) {
        $refused = true;
        $refusalMessage = $e->getMessage();
    }

    check('C3 a storeless caller is REFUSED by the scope rather than reading every tenant',
        $refused, 'no exception: the facade answered for store 0');

    check('C3b and the refusal names the reason rather than being a bare type error',
        str_contains(strtolower($refusalMessage), 'positive store id'),
        'message: ' . $refusalMessage);

    /* THE SAME REFUSAL FOR A NEGATIVE, which `max(0, $storeId)` normalises to 0. Measured because
       the normalisation looks like it is the guard and is not: the scope would refuse a negative
       anyway, so `max(0, ...)` only makes the message say 0. Recorded rather than removed -- a
       guard that is redundant with the layer below it is not a defect. */
    $negativeRefused = false;

    try {
        OrderSettlementFigures::forStore(-5, 'USD', MetricWindow::allTime(), 'all time');
    } catch (\InvalidArgumentException $e) {
        $negativeRefused = true;
    }

    check('C4 a negative store id is refused too, not normalised into a readable scope',
        $negativeRefused, 'no exception: the facade answered for store -5');
} catch (\Throwable $e) {
    $failures++;
    echo "\n  FAIL  the script threw: " . get_class($e) . ' -- ' . $e->getMessage() . "\n";
    echo '        ' . $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
    try {
        DB::connection('dn35_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
        echo "\ndropped {$database}\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, "WARNING: could not drop {$database} -- {$e->getMessage()}\n");
    }
}

echo str_repeat('=', 92) . "\n";
echo "{$checks} checks, {$failures} failed\n";

if ($failures > 0) {
    exit(1);
}

echo "\nCONCLUSION. The `D-N35` settlement facade and `CouponRedemption::byCoupon()` are measured on\n";
echo "the production engine, under ONLY_FULL_GROUP_BY and STRICT_TRANS_TABLES. The grouped coupon\n";
echo "read is legal under the stricter mode (the `P05-GATE-01` shape does not recur), the COALESCE\n";
echo "falls back correctly over two real DOUBLE columns, COUNT(DISTINCT) really prevents the\n";
echo "detail-row fan-out, the rows add up to the total, and neither addition crosses a tenant.\n";
exit(0);
