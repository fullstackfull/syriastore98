<?php

/**
 * J39 / `RET-005` -- THE REFUND ENTITLEMENT CEILING, measured on real MySQL/MariaDB.
 * =================================================================================================
 *
 * WHAT THIS VERIFIES. The owner's J39 ruling of 2026-11-29, verbatim **"Goods plus shipping"**, is
 * implemented by `App\Services\RefundIntegrityService::refundEntitlementLimit()`, which computes a
 * refund's ceiling from the ORDER'S OWN COLUMNS: the per-line `refunded_value` counters inside
 * `orders.product_json`, plus `orders.delivery_price` when every line and every unit has come back.
 * The real service is called through its public API; nothing is reimplemented.
 *
 * WHY A REAL ENGINE, since the arithmetic is PHP. Because EVERY INPUT TO IT COMES OUT OF A COLUMN,
 * and three of those columns behave differently here than they do under the suite's SQLite:
 *
 *   §C `orders.delivery_price` and `orders.final_price` are `$table->float()`, which emits a MySQL
 *      **`double`**. CLAUDE.md records that `2500000.49` round-trips exactly on MariaDB 10.11 and
 *      that money off such a column is therefore NOT a float-precision caveat -- a caveat was
 *      attached and withdrawn on exactly that. This ceiling is a SUM of such a value and a
 *      JSON-decoded one, which is a new arithmetic and is measured rather than assumed.
 *
 *   §E Under `'strict' => false` -- production's setting -- this engine ACCEPTS a non-numeric
 *      string into a numeric column and silently coerces it. SQLite's type affinity stores the text
 *      instead, so what the ceiling is built from after a sloppy write differs by engine.
 *
 *   §F `orders.product_json` is `$table->text()`, i.e. MySQL **TEXT: 65,535 bytes**, and under
 *      `'strict' => false` an over-long write is silently TRUNCATED. Truncated JSON does not decode,
 *      so the ceiling falls back to the ORDER TOTAL -- the pre-J39 ceiling. SQLite has no such
 *      limit, so the suite cannot see this at all. **This is the finding of this script** and it is
 *      REPORTED, not fixed: the fallback is the deliberate null-permissive branch, and narrowing it
 *      would make legacy refunds unpayable, which is a money decision.
 *
 * NOTHING HERE CHANGES AN AMOUNT, and no transaction is opened: the method is a pure read.
 *
 * THE ORDER ROW IS PASSED AS THE ENGINE'S OWN `stdClass`, not as an Eloquent model, deliberately --
 * `Order` is `Cachable`, and a model read can serve a value from before the write under test. What
 * reaches the ceiling here is the bytes the server handed back and nothing else.
 *
 * HOW TO RUN. Needs a throwaway MySQL or MariaDB. It creates and drops its OWN database and refuses
 * a name that does not say it is throwaway:
 *
 *     php tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php
 *
 * NEVER point FRESH_MYSQL_DATABASE at the development or production server. Exits 2 -- not 0 and
 * not 1 -- when a precondition is unmet, because a verification that could not run has neither
 * passed nor failed.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\RefundIntegrityService;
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

$database = getenv('FRESH_MYSQL_DATABASE') ?: 'refund_entitlement_cap_verify';

if (! preg_match('/(fresh|verify)/i', $database)) {
    fwrite(STDERR, "Refusing to run against a database whose name says nothing about being throwaway: {$database}\n");
    exit(2);
}

$socket = getenv('FRESH_MYSQL_SOCKET');
if ($socket === false) {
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
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    /* Production's setting, and the subject of §E and §F: strict mode REFUSES both writes, so a
       harness in strict mode would be measuring a server this application never runs on. */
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
    DB::connection('fresh_bootstrap')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4");
} catch (Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: could not create a throwaway database -- {$e->getMessage()}\n");
    exit(2);
}

$server = DB::connection('fresh')->selectOne('SELECT VERSION() AS v')->v;
echo "server  : {$server}\n";
echo "database: {$database}\n\n";

try {
    /* The production column types, from database/migrations/2024_01_23_061635_create_orders_table.php:
       the money columns are `float()->nullable()` (a nullable DOUBLE) and `product_json` is
       `text()->nullable()` (TEXT, 65,535 bytes). */
    DB::connection('fresh')->statement('
        CREATE TABLE orders (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            store_id BIGINT UNSIGNED NULL,
            payment_type VARCHAR(191) NULL,
            product_json TEXT NULL,
            product_price DOUBLE NULL DEFAULT 0,
            delivery_price DOUBLE NULL DEFAULT 0,
            tax_price DOUBLE NULL DEFAULT 0,
            coupon_price DOUBLE NULL DEFAULT 0,
            final_price DOUBLE NULL DEFAULT 0,
            created_at TIMESTAMP NULL,
            updated_at TIMESTAMP NULL
        ) ENGINE=InnoDB
    ');
    DB::connection('fresh')->statement('
        CREATE TABLE order_refunds (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            order_id BIGINT UNSIGNED NULL,
            refund_status VARCHAR(191) NULL,
            product_refund_id VARCHAR(191) NULL,
            refund_amount DOUBLE NOT NULL DEFAULT 0,
            store_id BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NULL,
            updated_at TIMESTAMP NULL
        ) ENGINE=InnoDB
    ');

    $service = new RefundIntegrityService();

    /**
     * Write one order and hand back THE ROW THE SERVER STORED, never the values written.
     *
     * @param  array<int, array<string, mixed>>|string $lines
     */
    $orderWith = function ($lines, $delivery = 20.00, $final = 540.00, $tax = 20.00) {
        DB::connection('fresh')->table('orders')->truncate();
        DB::connection('fresh')->table('orders')->insert([
            'store_id' => 1,
            'payment_type' => 'cod',
            'product_json' => is_string($lines) ? $lines : json_encode($lines),
            'product_price' => 500.00,
            'delivery_price' => $delivery,
            'tax_price' => $tax,
            'coupon_price' => 0,
            'final_price' => $final,
        ]);

        return DB::connection('fresh')->table('orders')->orderBy('id')->first();
    };

    $cent = static fn (float $a, float $b): bool => abs($a - $b) < 0.000001;

    // ─────────────────────────── [A] the premise
    echo "[A] THE PREMISE -- the columns this ceiling is built from\n";

    $cols = [];
    foreach (DB::connection('fresh')->select('SHOW COLUMNS FROM orders') as $c) {
        $cols[$c->Field] = ['type' => strtolower($c->Type), 'null' => $c->Null];
    }

    check(
        'orders.delivery_price is a double, so the shipping arm is not reading a 7-digit FLOAT',
        str_starts_with($cols['delivery_price']['type'] ?? '', 'double'),
        'type=' . ($cols['delivery_price']['type'] ?? 'absent')
    );
    check(
        'orders.product_json is TEXT and NULLABLE, which is what makes §F possible',
        ($cols['product_json']['type'] ?? '') === 'text' && $cols['product_json']['null'] === 'YES',
        'type=' . ($cols['product_json']['type'] ?? 'absent')
        . ' nullable=' . ($cols['product_json']['null'] ?? '?')
    );

    $sqlMode = DB::connection('fresh')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;
    check(
        'the session is NOT in strict mode, matching config/database.php',
        ! str_contains(strtoupper((string) $sqlMode), 'STRICT_'),
        'sql_mode=' . var_export($sqlMode, true)
    );

    // ─────────────────────────── [B] the instrument
    echo "\n[B] THE INSTRUMENT -- goods only for a partial return, goods plus shipping for a whole one\n";

    $partial = $orderWith([
        ['product_id' => 501, 'qty' => 2, 'final_price' => 200.00, 'refunded_qty' => 1, 'refunded_value' => 100.00],
        ['product_id' => 502, 'qty' => 2, 'final_price' => 200.00],
    ]);
    $partialLimit = $service->refundEntitlementLimit($partial, 'j39');

    check(
        'a one-unit return worth 100.00 on a 540.00 order has a ceiling of 100.00',
        $cent($partialLimit['limit'], 100.00) && $partialLimit['basis'] === RefundIntegrityService::BASIS_GOODS,
        'limit=' . var_export($partialLimit['limit'], true) . ' basis=' . $partialLimit['basis']
    );
    check(
        'and the shipping is withheld, because the whole order did not come back',
        $cent($partialLimit['shipping'], 0.0) && $partialLimit['whole_order_returned'] === false,
        'shipping=' . var_export($partialLimit['shipping'], true)
    );
    printf(
        "        THE PRE-J39 CEILING WAS %s: the order's own total admitted a %s refund for\n"
        . "        %s of goods, and did not report itself as capped.\n",
        number_format((float) $partial->final_price, 2),
        number_format((float) $partial->final_price, 2),
        number_format($partialLimit['goods'], 2)
    );

    $whole = $orderWith([
        ['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 3, 'refunded_value' => 300.00],
        ['product_id' => 502, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 2, 'refunded_value' => 200.00],
    ]);
    $wholeLimit = $service->refundEntitlementLimit($whole, 'j39');

    check(
        'a whole-order return adds the shipping actually charged: 500.00 + 20.00 = 520.00',
        $cent($wholeLimit['limit'], 520.00)
            && $wholeLimit['basis'] === RefundIntegrityService::BASIS_GOODS_AND_SHIPPING,
        'limit=' . var_export($wholeLimit['limit'], true) . ' basis=' . $wholeLimit['basis']
    );
    printf(
        "        AND THE TAX IS OUTSIDE IT, as the ruling's words allow: the order total is %s,\n"
        . "        of which %s is tax_price. REPORTED on J39, not added.\n",
        number_format((float) $whole->final_price, 2),
        number_format((float) $whole->tax_price, 2)
    );

    // ─────────────────────────── [C] exact cents on real doubles
    echo "\n[C] THE ARITHMETIC -- a JSON-decoded goods figure summed with a DOUBLE shipping column\n";

    $awkward = $orderWith(
        [['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 1, 'refunded_value' => 2500000.49]],
        0.07,
        2500000.56
    );

    check(
        'the engine round-trips 0.07 in the shipping column exactly',
        $cent((float) $awkward->delivery_price, 0.07),
        'stored=' . var_export($awkward->delivery_price, true)
    );

    $awkwardLimit = $service->refundEntitlementLimit($awkward, 'j39');

    check(
        'CLAUDE.md\'s 2500000.49 plus a 0.07 shipping charge gives exactly 2500000.56',
        $cent($awkwardLimit['limit'], 2500000.56),
        'limit=' . var_export($awkwardLimit['limit'], true)
        . ' -- if this ever fails, the ceiling has acquired a precision caveat it does not have today'
    );
    printf("        limit = %s (goods %s + shipping %s)\n",
        number_format($awkwardLimit['limit'], 2),
        number_format($awkwardLimit['goods'], 2),
        number_format($awkwardLimit['shipping'], 2)
    );

    /* THE THIRD-OF-A-CENT CASE, which is where a binary double is actually awkward. */
    $thirds = $orderWith(
        [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 1, 'refunded_value' => 0.10],
            ['product_id' => 502, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 1, 'refunded_value' => 0.20],
        ],
        0.03
    );
    $thirdsLimit = $service->refundEntitlementLimit($thirds, 'j39');

    check(
        '0.10 + 0.20 + 0.03 of shipping is 0.33 to the cent',
        $cent($thirdsLimit['limit'], 0.33),
        'limit=' . var_export($thirdsLimit['limit'], true)
        . ' (raw ' . var_export($thirdsLimit['limit'] - 0.33, true) . ' from 0.33)'
    );
    printf("        the residual against exact 0.33 is %s, i.e. below a millionth of a cent\n",
        var_export($thirdsLimit['limit'] - 0.33, true));

    // ─────────────────────────── [D] a NULL shipping column
    echo "\n[D] A NULL SHIPPING COLUMN on a whole-order return -- goods only, never a NULL ceiling\n";

    $nullShip = $orderWith(
        [['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 1, 'refunded_value' => 300.00]],
        null
    );

    check(
        'the engine really stored a NULL delivery_price',
        $nullShip->delivery_price === null,
        'stored=' . var_export($nullShip->delivery_price, true)
    );

    $nullShipLimit = $service->refundEntitlementLimit($nullShip, 'j39');

    check(
        'a NULL shipping charge contributes 0.00 and the goods still stand at 300.00',
        $cent($nullShipLimit['limit'], 300.00) && $cent($nullShipLimit['shipping'], 0.0),
        'limit=' . var_export($nullShipLimit['limit'], true)
        . ' -- a NULL must neither poison the sum nor be read as a charge'
    );

    // ─────────────────────────── [E] strict => false coercion
    echo "\n[E] COERCION -- what this engine accepts into the shipping column that SQLite would not\n";

    $sloppy = $orderWith(
        [['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 1, 'refunded_value' => 300.00]],
        '20.00abc'
    );

    check(
        'the engine ACCEPTED a non-numeric string into the shipping double and coerced it',
        $sloppy->delivery_price !== null && $cent((float) $sloppy->delivery_price, 20.00),
        'stored=' . var_export($sloppy->delivery_price, true)
        . " -- SQLite's affinity stores the TEXT instead, so the ceiling differs by engine"
    );

    $sloppyLimit = $service->refundEntitlementLimit($sloppy, 'j39');

    check(
        'and the ceiling built from the coerced value is 320.00, the numeric prefix and not zero',
        $cent($sloppyLimit['limit'], 320.00),
        'limit=' . var_export($sloppyLimit['limit'], true)
    );

    // ─────────────────────────── [F] THE FINDING: a TEXT column that silently truncates
    echo "\n[F] THE FINDING -- product_json is TEXT, so a long enough order loses its lines here\n";

    /* ~60 bytes a line; 2,000 lines is roughly 120KB, comfortably past TEXT's 65,535. */
    $many = [];
    for ($i = 1; $i <= 2000; $i++) {
        $many[] = ['product_id' => 500 + $i, 'qty' => 0, 'final_price' => 0.00,
                   'refunded_qty' => 1, 'refunded_value' => 0.01];
    }
    $encoded = json_encode($many);
    $long = $orderWith($many, 20.00, 540.00);

    check(
        'the json written was longer than TEXT can hold',
        strlen((string) $encoded) > 65535,
        'wrote ' . strlen((string) $encoded) . ' bytes into a 65,535-byte column'
    );
    check(
        'and the engine TRUNCATED it rather than refusing the write',
        strlen((string) $long->product_json) < strlen((string) $encoded),
        'stored ' . strlen((string) $long->product_json) . ' of ' . strlen((string) $encoded) . ' bytes'
    );
    check(
        'so the stored value no longer decodes as json',
        json_decode((string) $long->product_json, true) === null,
        'json_last_error=' . json_last_error_msg()
    );

    $longLimit = $service->refundEntitlementLimit($long, 'j39');

    check(
        'and the ceiling falls back to the ORDER TOTAL -- the pre-J39 ceiling -- rather than to zero',
        $cent($longLimit['limit'], 540.00)
            && $longLimit['basis'] === RefundIntegrityService::BASIS_ORDER_TOTAL,
        'limit=' . var_export($longLimit['limit'], true) . ' basis=' . $longLimit['basis']
    );
    printf(
        "        REPORTED, NOT FIXED. The J39 ceiling is defeated for an order whose lines exceed\n"
        . "        65,535 bytes: the fallback is the deliberate null-permissive branch, and\n"
        . "        narrowing it would make every legacy refund unpayable -- a money decision.\n"
        . "        THE SUITE CANNOT SEE THIS: SQLite has no column length limit, so the same\n"
        . "        fixture keeps its lines there and the ceiling is %s -- the 2,000 lines' own\n"
        . "        20.00 of goods plus the 20.00 of shipping, every line having come back.\n"
        . "        The order would need roughly %d lines. `order_refunds.product_refund_id` is a\n"
        . "        VARCHAR(255) and already overflows at three lines on this engine, which is\n"
        . "        recorded under P1-ORD-11, so such an order cannot reach a refund THROUGH THE\n"
        . "        STOREFRONT DOOR at all. The bound is stated; the exposure is not claimed.\n",
        number_format(2000 * 0.01 + 20.00, 2),
        (int) ceil(65535 / (strlen((string) $encoded) / 2000))
    );

    // ─────────────────────────── [G] the control
    echo "\n[G] THE CONTROL -- the capped figure survives the column it is stored in\n";

    $capped = $service->cappedRefundAmount('540', $partialLimit['limit'], 'j39');

    check(
        'the primitive caps the merchant\'s 540.00 at the 100.00 ceiling and REPORTS it',
        $cent($capped['amount'], 100.00) && $capped['capped'] === true,
        'amount=' . var_export($capped['amount'], true) . ' capped=' . var_export($capped['capped'], true)
    );

    DB::connection('fresh')->table('order_refunds')->truncate();
    DB::connection('fresh')->table('order_refunds')->insert([
        'order_id' => 1, 'refund_status' => 'Refunded',
        'product_refund_id' => '[]', 'refund_amount' => $capped['amount'], 'store_id' => 1,
    ]);
    $stored = DB::connection('fresh')->table('order_refunds')->orderByDesc('id')->first();

    check(
        'and the stored refund_amount reads back as exactly 100.00',
        $cent((float) $stored->refund_amount, 100.00),
        'stored=' . var_export($stored->refund_amount, true)
    );

    $uncapped = $service->cappedRefundAmount('100', $partialLimit['limit'], 'j39');
    check(
        'while a request inside the ceiling is NOT reported as capped, so §B is not a blanket refusal',
        $uncapped['capped'] === false && $cent($uncapped['amount'], 100.00),
        'a ceiling that always bit would make every assertion above meaningless'
    );
} finally {
    DB::connection('fresh')->disconnect();
    DB::connection('fresh_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
}

echo "\n";
echo "checks  : {$checks}\n";
echo "failures: {$failures}\n";

exit($failures === 0 ? 0 : 1);
