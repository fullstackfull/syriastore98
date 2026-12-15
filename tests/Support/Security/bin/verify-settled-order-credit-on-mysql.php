<?php

/**
 * J20 / `GAP-257` -- THE SETTLED-ORDER CREDIT RULE AND ITS FIGURE, measured on real MySQL/MariaDB.
 * =================================================================================================
 *
 * WHAT THIS VERIFIES. The owner's `J20` ruling of 2026-11-29 -- verbatim **"Terminal for credit,
 * pay what it is now worth"** -- is implemented in `App\Services\SettledOrderRule::isSettled()` and
 * `App\Services\OrderFinancialService::markFinancialAsPaid()`. The real service is driven; nothing
 * is reimplemented, and the wallet is read back out of the database.
 *
 * WHY A REAL ENGINE, AND IT IS NOT A FORMALITY HERE: **the ruling changes which COLUMN TYPE the
 * credit comes from.**
 *
 *   before   `store_order_financials.customer_total` -- `decimal(15,2)`. Two decimal places by
 *            construction, and PHP receives it as a STRING.
 *   after    `orders.final_price` -- `$table->float()`, which emits a MySQL **`double`**. Any
 *            precision, received as a float.
 *
 * So a figure that could not previously carry a sub-cent now can, and three things downstream are
 * 2-decimal `decimal(15,2)` columns -- `paid_amount`, `store_wallets.available_balance` and
 * `store_wallet_transactions.amount`. §D measures what this engine does with a sub-cent credit at
 * each of them, and whether the wallet and the financial row still agree. SQLite cannot answer any
 * of it: its affinity stores a REAL in all four places and rounds nothing.
 *
 * §C measures the claim a Feature test rests on, and which refuted that test's first premise: a
 * `store_order_financials` row CANNOT outlive its order, because `fk_order_financial_order` is
 * `cascadeOnDelete()`. SQLite enforces foreign keys only with a pragma; InnoDB is the engine the
 * claim is about.
 *
 * §E measures `'strict' => false` -- production's setting -- coercing a non-numeric string into
 * `orders.return_price`, which decides whether the widened predicate reads it as a return.
 *
 * NOTHING HERE CHANGES A FIGURE IN THE APPLICATION. Where a measurement shows one moving it is
 * reported.
 *
 * HOW TO RUN. Needs a throwaway MySQL or MariaDB. It creates and drops its OWN database and refuses
 * a name that does not say it is throwaway:
 *
 *     php tests/Support/Security/bin/verify-settled-order-credit-on-mysql.php
 *
 * NEVER point FRESH_MYSQL_DATABASE at the development or production server. Exits 2 -- not 0 and
 * not 1 -- when a precondition is unmet, because a verification that could not run has neither
 * passed nor failed.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\HomeController;
use App\Services\OrderFinancialService;
use App\Services\SettledOrderRule;
use Illuminate\Support\Facades\DB;

$checks = 0;
$failures = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "  ok    {$what}\n";
    } else {
        $failures++;
        echo "  FAIL  {$what}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
    }
}

/* ---------------------------------------------------------------- preconditions */

$database = getenv('FRESH_MYSQL_DATABASE') ?: 'settled_order_credit_verify';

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
            echo "using the unix socket at {$candidate} (set FRESH_MYSQL_SOCKET='' to force TCP)\n";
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
    'collation' => 'utf8mb4_general_ci',
    'prefix' => '',
    /* Production's setting, and the subject of §E. */
    'strict' => false,
];

$bootstrap = $connection;
$bootstrap['database'] = null;
config(['database.connections.fresh_bootstrap' => $bootstrap]);
config(['database.connections.fresh' => $connection]);
config(['database.default' => 'fresh']);
config(['cache.default' => 'array']);

try {
    DB::connection('fresh_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('fresh_bootstrap')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
} catch (Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: could not create a throwaway database -- {$e->getMessage()}\n");
    exit(2);
}

$server = DB::connection('fresh')->selectOne('SELECT VERSION() AS v')->v;
echo "server  : {$server}\n";
echo "database: {$database}\n\n";

try {
    /* The production shapes, from their own migrations. `orders` money columns are
       `float()->nullable()` (a nullable DOUBLE) and `delivered_status` is `integer()->default(0)`;
       every `store_*` money column is `decimal(15,2)`. */
    DB::connection('fresh')->statement('
        CREATE TABLE orders (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            store_id BIGINT UNSIGNED NULL,
            payment_type VARCHAR(191) NULL,
            payment_status VARCHAR(191) NULL,
            delivered_status INT NOT NULL DEFAULT 0,
            -- INT NULL, matching add_deliveryboy_id_to_orders_table (integer, nullable)
            -- rather than a guessed width. This table is HAND-BUILT here instead of migrated,
            -- so it never learns that a column has become necessary: markFinancialAsPaid
            -- began selecting deliveryboy_id with the J270 COD rule and the whole harness
            -- died on Unknown column deliveryboy_id. A hand-built schema is a second source
            -- of truth that cannot drift quietly -- it drifts by throwing. GAP-1408.
            deliveryboy_id INT NULL,
            return_price DOUBLE NULL DEFAULT 0,
            final_price DOUBLE NULL DEFAULT 0,
            created_at TIMESTAMP NULL,
            updated_at TIMESTAMP NULL
        ) ENGINE=InnoDB
    ');
    DB::connection('fresh')->statement('
        CREATE TABLE store_wallets (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            store_id BIGINT UNSIGNED NOT NULL,
            currency_code VARCHAR(10) NULL,
            available_balance DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            pending_balance DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            withdrawal_pending_balance DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            total_income DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            total_withdrawn DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            created_at TIMESTAMP NULL,
            updated_at TIMESTAMP NULL
        ) ENGINE=InnoDB
    ');
    DB::connection('fresh')->statement('
        CREATE TABLE store_order_financials (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            store_id BIGINT UNSIGNED NOT NULL,
            wallet_id BIGINT UNSIGNED NOT NULL,
            order_id BIGINT UNSIGNED NOT NULL,
            currency_code VARCHAR(10) NULL,
            currency_symbol VARCHAR(20) NULL,
            customer_total DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            payment_status ENUM("unpaid","pending","paid","partially_paid","refunded","cancelled") NOT NULL DEFAULT "unpaid",
            paid_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            remaining_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            paid_at TIMESTAMP NULL,
            created_at TIMESTAMP NULL,
            updated_at TIMESTAMP NULL,
            UNIQUE KEY uq_store_order_financial_order (order_id),
            CONSTRAINT fk_order_financial_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE
        ) ENGINE=InnoDB
    ');
    DB::connection('fresh')->statement('
        CREATE TABLE store_wallet_transactions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            store_id BIGINT UNSIGNED NOT NULL,
            wallet_id BIGINT UNSIGNED NOT NULL,
            currency_code VARCHAR(10) NULL,
            type VARCHAR(191) NULL,
            direction VARCHAR(191) NULL,
            amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            balance_before DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            balance_after DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            reference_type VARCHAR(191) NULL,
            reference_id BIGINT UNSIGNED NULL,
            description TEXT NULL,
            status VARCHAR(191) NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NULL,
            updated_at TIMESTAMP NULL
        ) ENGINE=InnoDB
    ');

    $service = app(OrderFinancialService::class);
    $cent = static fn ($a, $b): bool => abs((float) $a - (float) $b) < 0.000001;

    /**
     * One store wallet, one order, one financial row -- and the figures the SERVER stored.
     *
     * The wallet is recreated per case so every credit below is attributable to its own case.
     *
     * @return array{0: int, 1: int, 2: object}  wallet id, financial id, the stored order row
     */
    $fixture = function (array $order, float $customerTotal = 100.00, int $storeId = 7): array {
        DB::connection('fresh')->table('store_wallet_transactions')->truncate();
        DB::connection('fresh')->table('store_order_financials')->delete();
        DB::connection('fresh')->table('orders')->delete();
        DB::connection('fresh')->table('store_wallets')->truncate();

        $walletId = DB::connection('fresh')->table('store_wallets')->insertGetId([
            'store_id' => $storeId, 'currency_code' => 'USD',
            'available_balance' => 0.00, 'total_income' => 0.00,
        ]);

        /*
         * `payment_type` WAS `cod` AND THAT IS NO LONGER A NEUTRAL CHOICE. `J20`'s credit rule and
         * everything this script measures about it -- the column type the figure comes from, and
         * what each `decimal(15,2)` downstream does with a sub-cent -- are payment-type
         * independent. COD is not: since the owner's `J270` ruling,
         * `CodSettlementRule::refusalForCredit()` refuses a COD credit with no verified collection
         * event, so this fixture stopped crediting at all and §D asserted against a wallet row that
         * was never written. Measured: `refusalForCredit()` answers *"no verified cash collection
         * event is recorded for this order"* for COD and `null` for a gateway order. A gateway type
         * keeps §D attributable to the rounding question it names; the COD refusal is `J270`'s own
         * claim and is asserted by the COD harnesses, not here. `GAP-1409`.
         */
        $orderId = DB::connection('fresh')->table('orders')->insertGetId(array_merge([
            'store_id' => $storeId, 'payment_type' => 'stripe', 'payment_status' => 'Unpaid',
            'delivered_status' => HomeController::ORDER_STATUS_PENDING,
            'return_price' => 0, 'final_price' => 100.00,
        ], $order));

        $financialId = DB::connection('fresh')->table('store_order_financials')->insertGetId([
            'store_id' => $storeId, 'wallet_id' => $walletId, 'order_id' => $orderId,
            'currency_code' => 'USD', 'customer_total' => $customerTotal,
            'payment_status' => 'unpaid', 'remaining_amount' => $customerTotal,
        ]);

        return [
            (int) $walletId,
            (int) $financialId,
            DB::connection('fresh')->table('orders')->where('id', $orderId)->first(),
        ];
    };

    $walletBalance = fn (int $storeId = 7) => DB::connection('fresh')->table('store_wallets')
        ->where('store_id', $storeId)->value('available_balance');

    // ─────────────────────────── [A] the premise
    echo "[A] THE PREMISE -- the ruling moves the credit from a DECIMAL column to a DOUBLE one\n";

    $orderCols = [];
    foreach (DB::connection('fresh')->select('SHOW COLUMNS FROM orders') as $c) {
        $orderCols[$c->Field] = strtolower($c->Type);
    }
    $finCols = [];
    foreach (DB::connection('fresh')->select('SHOW COLUMNS FROM store_order_financials') as $c) {
        $finCols[$c->Field] = strtolower($c->Type);
    }

    check(
        'orders.final_price -- the NEW source of the credit -- is a double, so it can carry a sub-cent',
        str_starts_with($orderCols['final_price'] ?? '', 'double'),
        'type=' . ($orderCols['final_price'] ?? 'absent')
    );
    check(
        'store_order_financials.customer_total -- the OLD source -- is decimal(15,2) and cannot',
        ($finCols['customer_total'] ?? '') === 'decimal(15,2)',
        'type=' . ($finCols['customer_total'] ?? 'absent')
    );
    check(
        'and paid_amount, the column that records what was credited, is decimal(15,2) too',
        ($finCols['paid_amount'] ?? '') === 'decimal(15,2)',
        'type=' . ($finCols['paid_amount'] ?? 'absent')
    );
    check(
        'orders.delivered_status is an INT, so the predicate is never handed a word',
        str_starts_with($orderCols['delivered_status'] ?? '', 'int'),
        'type=' . ($orderCols['delivered_status'] ?? 'absent')
    );
    check(
        'and orders.return_price is a NULLABLE double, which is why the predicate must read a NULL',
        str_starts_with($orderCols['return_price'] ?? '', 'double'),
        'type=' . ($orderCols['return_price'] ?? 'absent')
    );

    // ─────────────────────────── [B] the instrument, then the two missed cases
    echo "\n[B] THE INSTRUMENT -- a live order still credits, and the two settled cases no longer do\n";

    [, $financialId] = $fixture(['delivered_status' => HomeController::ORDER_STATUS_PENDING]);
    $service->markFinancialAsPaid($financialId);

    check(
        'THE CONTROL: a PENDING order credits the merchant 100.00',
        $cent($walletBalance(), 100.00),
        'wallet=' . var_export($walletBalance(), true)
        . ' -- without this every "nothing moved" result below would also hold for a broken method'
    );

    [, $financialId] = $fixture(['delivered_status' => HomeController::ORDER_STATUS_RETURN]);
    $service->markFinancialAsPaid($financialId);

    check(
        'CASE C: a RETURNED order (delivered_status 3) credits 0.00',
        $cent($walletBalance(), 0.00),
        'wallet=' . var_export($walletBalance(), true) . ' -- measured at 100.00 before J20'
    );

    [, $financialId] = $fixture(['delivered_status' => HomeController::ORDER_STATUS_CANCEL]);
    $service->markFinancialAsPaid($financialId);

    check(
        'CASE D: a CANCELLED order whose financial row is NON-terminal credits 0.00',
        $cent($walletBalance(), 0.00),
        'wallet=' . var_export($walletBalance(), true)
    );
    check(
        'and the financial row is left `unpaid` rather than written `paid` for a credit never made',
        (string) DB::connection('fresh')->table('store_order_financials')
            ->where('id', $financialId)->value('payment_status') === 'unpaid',
        'a row reading paid with no money in the wallet would make the later unpaid path DEBIT it'
    );

    [, $financialId] = $fixture([
        'delivered_status' => HomeController::ORDER_STATUS_DELIVERED,
        'return_price' => 90.00, 'final_price' => 10.00,
    ]);
    $service->markFinancialAsPaid($financialId);

    check(
        'THE WIDENING: a LINE-level return -- delivered_status still 1, return_price 90.00 -- credits 0.00',
        $cent($walletBalance(), 0.00),
        'wallet=' . var_export($walletBalance(), true)
        . ' -- this is the shape `[2, 3]` missed, and the one that credited the wrong figure'
    );

    // ─────────────────────────── [C] the cascade the Feature test's claim rests on
    echo "\n[C] THE CASCADE -- a financial row cannot outlive its order on InnoDB\n";

    [, $financialId, $orderRow] = $fixture([]);

    DB::connection('fresh')->table('orders')->where('id', $orderRow->id)->delete();

    check(
        'deleting the order removed its store_order_financials row',
        (int) DB::connection('fresh')->table('store_order_financials')->where('id', $financialId)->count() === 0,
        'fk_order_financial_order is cascadeOnDelete(); a Feature test claimed the opposite and '
        . 'was corrected by this measurement'
    );

    // ─────────────────────────── [D] THE FIGURE, and the sub-cent the new source can carry
    echo "\n[D] THE FIGURE -- \"pay what it is now worth\", and what a sub-cent does to it\n";

    [, $financialId] = $fixture(['final_price' => 60.00], 100.00);
    $service->markFinancialAsPaid($financialId);

    $row = DB::connection('fresh')->table('store_order_financials')->where('id', $financialId)->first();

    check(
        'a 100.00 order marked down to 60.00 credits 60.00, not the 100.00 snapshot',
        $cent($walletBalance(), 60.00),
        'wallet=' . var_export($walletBalance(), true)
    );
    check(
        'customer_total is STILL the original 100.00 -- the historical record is not rewritten',
        $cent($row->customer_total, 100.00),
        'customer_total=' . var_export($row->customer_total, true)
    );
    check(
        'and paid_amount records the 60.00 that actually entered the wallet',
        $cent($row->paid_amount, 60.00),
        'paid_amount=' . var_export($row->paid_amount, true)
        . ' -- both markFinancialAsUnpaid() and OrderEntitlementReversal::amountToReverse() fall '
        . 'back to this column, so a reversal can never take back more than was credited'
    );

    /* THE SUB-CENT. Only possible since the source became a DOUBLE: `customer_total` is
       decimal(15,2) and could never have held 60.005. */
    [, $financialId] = $fixture(['final_price' => 60.005], 100.00);
    $stored = DB::connection('fresh')->table('orders')->orderByDesc('id')->value('final_price');

    check(
        'the engine really stored a sub-cent final_price in the double column',
        $cent($stored, 60.005),
        'stored=' . var_export($stored, true)
    );

    $service->markFinancialAsPaid($financialId);
    $row = DB::connection('fresh')->table('store_order_financials')->where('id', $financialId)->first();
    $txn = DB::connection('fresh')->table('store_wallet_transactions')->orderByDesc('id')->first();

    check(
        'the WALLET is credited 60.01: StoreCurrencyConversionService rounds to 2 decimals before it moves',
        $cent($walletBalance(), 60.01),
        'wallet=' . var_export($walletBalance(), true)
    );
    check(
        'the ledger entry agrees at 60.01',
        $cent($txn->amount, 60.01),
        'amount=' . var_export($txn->amount, true)
    );
    check(
        'AND paid_amount AGREES AT 60.01 TOO, because this engine rounds a sub-cent into decimal(15,2)',
        $cent($row->paid_amount, 60.01),
        'paid_amount=' . var_export($row->paid_amount, true)
        . ' -- IF THIS EVER FAILS, the financial row and the wallet would disagree by a sub-cent '
        . 'on every such credit and the figure would need rounding at the source. SQLite stores '
        . '60.005 verbatim in all three places, so the suite cannot ask this question.'
    );
    printf(
        "        final_price %s  ->  wallet %s, ledger %s, paid_amount %s. All three agree.\n",
        var_export($stored, true), (string) $walletBalance(),
        (string) $txn->amount, (string) $row->paid_amount
    );

    /* THE DECIMAL(15,2) CEILING, since the source no longer shares the destination's range. */
    [, $financialId] = $fixture(['final_price' => 2500000.49], 100.00);
    $service->markFinancialAsPaid($financialId);

    check(
        "CLAUDE.md's 2500000.49 survives the double, the round and the decimal(15,2) column",
        $cent($walletBalance(), 2500000.49),
        'wallet=' . var_export($walletBalance(), true)
    );

    // ─────────────────────────── [E] strict => false, and what it does to the predicate
    echo "\n[E] COERCION -- what this engine accepts into return_price, and how the predicate reads it\n";

    [, $financialId, $orderRow] = $fixture([
        'delivered_status' => HomeController::ORDER_STATUS_DELIVERED,
        'return_price' => '90abc', 'final_price' => 10.00,
    ]);

    check(
        'the engine ACCEPTED a non-numeric string into the return_price double and coerced it to 90',
        $cent($orderRow->return_price, 90.00),
        'stored=' . var_export($orderRow->return_price, true)
        . " -- SQLite's affinity stores the TEXT instead, where is_numeric() is false and the "
        . 'predicate would answer NOT settled'
    );
    check(
        'so the predicate reads the coerced value as a return on this engine',
        SettledOrderRule::isSettled($orderRow->delivered_status, $orderRow->return_price),
        'delivered_status=' . var_export($orderRow->delivered_status, true)
        . ' return_price=' . var_export($orderRow->return_price, true)
    );

    $service->markFinancialAsPaid($financialId);
    check(
        'and the credit is refused',
        $cent($walletBalance(), 0.00),
        'wallet=' . var_export($walletBalance(), true)
    );

    // ─────────────────────────── [F] the predicate against the engine's own values
    echo "\n[F] THE PREDICATE -- fed the values this engine really hands back\n";

    [, , $orderRow] = $fixture(['delivered_status' => HomeController::ORDER_STATUS_DELIVERED, 'return_price' => 0]);

    check(
        'a DELIVERED order with return_price 0 is NOT settled',
        SettledOrderRule::isSettled($orderRow->delivered_status, $orderRow->return_price) === false,
        'delivered_status=' . var_export($orderRow->delivered_status, true)
        . ' (' . gettype($orderRow->delivered_status) . ')'
        . ' return_price=' . var_export($orderRow->return_price, true)
        . ' (' . gettype($orderRow->return_price) . ')'
    );

    [, , $orderRow] = $fixture(['delivered_status' => HomeController::ORDER_STATUS_DELIVERED, 'return_price' => null]);

    check(
        'and a NULL return_price is not a return either',
        SettledOrderRule::isSettled($orderRow->delivered_status, $orderRow->return_price) === false,
        'return_price=' . var_export($orderRow->return_price, true)
    );
    printf(
        "        this engine hands back delivered_status as %s and return_price as %s\n",
        gettype($orderRow->delivered_status), gettype($orderRow->return_price)
    );
} finally {
    DB::connection('fresh')->disconnect();
    DB::connection('fresh_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
}

echo "\n";
echo "checks  : {$checks}\n";
echo "failures: {$failures}\n";

exit($failures === 0 ? 0 : 1);
