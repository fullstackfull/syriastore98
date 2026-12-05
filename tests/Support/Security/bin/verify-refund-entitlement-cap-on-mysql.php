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
 * EXTENDED 2026-11-30 BY THE OWNER'S TAX RULING, verbatim: **"A full refund must include the
 * applicable tax actually paid by the customer, in addition to the refundable goods and shipping
 * amounts. Use the original recorded order amounts, not current tax settings. ... Never refund more
 * than the eligible amount actually paid."** Two sections are added for it and NO existing check is
 * deleted:
 *
 *   §H the tax arm itself -- `orders.tax_price` summed into the ceiling on a real `double`, with
 *      cents, with a NULL, and with the non-numeric write this engine COERCES where SQLite does
 *      not. That coercion is a finding: it makes the service's `recorded_tax_unreadable` branch
 *      UNREACHABLE on this engine, so the branch is exercised only by the suite's SQLite.
 *      **AND A SECOND, WORSE REASON WAS FOUND ON 2026-11-30 AND FIXED (`J39`-d):** that branch was
 *      also dead for every LIVE caller on any engine, because `Order::$casts` casts `tax_price` to
 *      float before `is_numeric()` ever sees it -- so the only shape reaching it was the engine's
 *      own `stdClass`, which is what this script passes and what `RefundAmonut()` never passes.
 *      The service now reads the RAW stored attribute for a persisted model. What stays true here
 *      is the ENGINE statement: on MySQL the column holds a number however it is read.
 *   §I the "never more than actually paid" bound -- inclusive-tax pricing (a GUEST order: the
 *      signed-in cart adds the tax unconditionally, so only `Cart::cart_list_cookie()` produces
 *      this shape), an un-prorated coupon, a total a prior return wrote down, and a total that is
 *      absent altogether.
 *
 * EXTENDED AGAIN 2026-12-02 BY THE REFUND REMEDIATION of the fourteen findings two independent
 * reviews raised against the merged `I6`/`J1` change. ONE new section, and NO existing check is
 * deleted -- but one piece of SETUP is, and it is the thing to read first:
 *
 *   **THE `order_refund_settings` TABLE IS NOW CREATED AND SEEDED, AND WITHOUT IT THIS SCRIPT WOULD
 *   HAVE BLAMED THE ENGINE FOR A TABLE IT NEVER MADE.** `J1`/`GAP-1100` made the shipping arm read
 *   that table through `RefundPolicy::allows()`, which catches `\Throwable` and answers FALSE on a
 *   missing table -- deliberately, so a schema problem refuses an action rather than taking a
 *   merchant's finance screen down. So every whole-order ceiling in §C, §H, §I, §J, §K and §L would
 *   have read 520.00 instead of 540.00 and reported failures against CORRECT behaviour.
 *
 *   §M the remediation itself: the disclosed deduct-shipping policy over the four values a nullable
 *      VARCHAR flag really holds (`GAP-1100`), the customer's tax surviving a withheld shipping
 *      (`GAP-1117`), the cumulative bound as a `decimal(15,2)` MINUS a sum of DOUBLE refund amounts
 *      (`GAP-1103`, a third mixing of the two types on this path), and **one premise CORRECTED**:
 *      `GAP-1105`'s non-numeric line value is NOT engine-dependent, because a line's `final_price`
 *      lives inside `orders.product_json`, which is TEXT and coerces nothing. Each with its own
 *      control.
 *
 * EXTENDED AGAIN 2026-11-30 BY THE OWNER'S FOUR RULINGS OF THAT EVENING (batch five), after an
 * independent financial review found that the tax ruling had moved the CEILING and nothing else --
 * the screen posts 520.00, the settlement stored 520.00, and the tax did not come back. TWO MORE
 * SECTIONS, and again NO existing check is deleted:
 *
 *   §J `J39`-b, the bound. It is now `store_order_financials.paid_amount` rather than
 *      `orders.final_price`, and that column is `decimal(15,2)` in the measured production DDL
 *      while the three components are `double` -- so the comparison this control makes is a
 *      DECIMAL against a sum of DOUBLEs, which is new arithmetic and is measured here rather than
 *      assumed. Five shapes: paid in full, part-paid, nothing paid, no ledger row at all, and a
 *      row that states a payment but records no amount.
 *   §L THE SECOND INDEPENDENT FINANCIAL REVIEW'S FINDINGS, 2026-11-30 -- `F1` (a coupon smaller
 *      than the recorded tax lost `tax - coupon` on every full refund: the whole measured sweep is
 *      driven here on real doubles), `F2` (the ledger row's `currency_code` left in the old
 *      denomination by `StoreCurrencyConversionService`, compared across two `varchar` columns of
 *      DIFFERENT widths), `F3` (a `paid`/`0.00` row beside a NULL, an EMPTY STRING and a zero
 *      `final_price` -- three shapes this engine's `strict => false` coercion decides differently
 *      from SQLite), `F4` (a line return followed by a COD collection the ledger never recorded)
 *      `F10` (the cap's own comparison is still raw doubles; the REACHABILITY claim is measured
 *      here off four column types in one sum, not just over SQLite) and `F11` (a `decimal(15,2)`
 *      bound against a sum of three DOUBLEs). Each carries its own
 *      CONTROL, because every one of the three blocking fixes could be satisfied by refusing more.
 *      ONE EXISTING CHECK IN §I IS INVERTED BY `F3`, with its old figures quoted in place.
 *
 *   §K `J39`-a, the figure, and `J39`-d's cents comparison. `settlementAmount()` is driven with the
 *      exact string the screen posts (`$520.00`, currency symbol and all) off real columns, and the
 *      bound is driven with a triple whose float sum exceeds its own recorded total by 1.1e-13.
 *
 * AND THE FIXTURE CHANGED WITH THEM: every order here now carries a ledger row recording it as
 * PAID IN FULL. Leaving that out would have made §B to §I print `ok` while silently exercising the
 * historical no-row fallback -- a passing harness measuring the wrong branch, which is the failure
 * this whole file exists to avoid.
 *
 * §B's whole-order figure moved from 520.00 to 540.00 with the ruling and §B's own note said the
 * tax was "outside it"; that is inverted in place rather than removed. §C, §D and §E now write a
 * ZERO tax deliberately, so that each keeps measuring the one thing it was written for (the
 * double-plus-JSON sum, a NULL shipping column, and `strict => false` coercion) instead of
 * measuring the tax arm by accident -- the tax forms of all three are in §H.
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
            /* L: the ORDER own record of payment (F4) and of denomination (F2). string(3)
               on orders against varchar(10) on the ledger is the production asymmetry, and L
               asserts it rather than assuming the two columns agree about width. */
            payment_status VARCHAR(191) NULL,
            currency_code VARCHAR(3) NULL,
            return_price DOUBLE NULL DEFAULT 0,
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

    /*
     * THE LEDGER TABLE, with the production DDL for the two columns this reads.
     *
     * `paid_amount decimal(15,2) NOT NULL DEFAULT '0.00'` and `payment_status` are quoted from
     * `App\Support\Database\GateFProductionSchema`, which carries `docs/GATE-F-VERIFIED-SCHEMA.md`
     * §2 verbatim -- i.e. this is the measured production shape, not a guess. It matters here
     * because the owner's `J39`-b bound is read off a DECIMAL while every other figure in the sum
     * is a DOUBLE, and mixing the two is new arithmetic on a money path (§J).
     */
    DB::connection('fresh')->statement('
        CREATE TABLE store_order_financials (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            store_id BIGINT UNSIGNED NULL,
            order_id BIGINT UNSIGNED NULL,
            /* L / F2: varchar(10) here, quoted from the same measured production DDL. */
            currency_code VARCHAR(10) NULL,
            customer_total DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            payment_status VARCHAR(191) NULL,
            paid_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            remaining_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            created_at TIMESTAMP NULL,
            updated_at TIMESTAMP NULL,
            KEY order_id (order_id)
        ) ENGINE=InnoDB
    ');

    /*
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * `GAP-1100` -- THE POLICY TABLE, AND WITHOUT IT EVERY SHIPPING FIGURE IN THIS SCRIPT WOULD
     * HAVE SILENTLY LOST ITS 20.00.
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * Since the owner's `J1` ruling, `refundEntitlementLimit()`'s shipping arm reads
     * `order_refund_settings.shiping_deduct` through `RefundPolicy::allows()` -- which catches
     * `\Throwable` and returns FALSE on a missing table, by design, so that a schema problem
     * refuses an action rather than taking a merchant's finance screen down. **That fail-closed
     * posture is exactly what would have made this script lie:** with no such table every
     * whole-order ceiling below would read 520.00 instead of 540.00 and §C, §H, §I, §J, §K and §L
     * would have reported failures against CORRECT behaviour -- an engine harness blaming the
     * engine for a table it never created.
     *
     * The DDL is the production shape from `database/migrations/2024_02_07_090422_*`: `is_active`
     * is a nullable string there, not a boolean, which is why `RefundPolicy::allows()` tests
     * `is_numeric($value) && (int) $value === 1` rather than truthiness -- and why this column is
     * VARCHAR here and not TINYINT. §M drives the value `'1'`, `'0'`, a NULL and the absent row.
     *
     * SEEDED ON, because every section written before `J1` assumes the owner's unnarrowed
     * *"Goods plus shipping"* ceiling. §M is where the withheld direction is measured.
     */
    DB::connection('fresh')->statement('
        CREATE TABLE order_refund_settings (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(191) NULL,
            user_id BIGINT UNSIGNED NULL,
            is_active VARCHAR(191) NULL,
            store_id BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NULL,
            updated_at TIMESTAMP NULL,
            KEY store_name (store_id, name)
        ) ENGINE=InnoDB
    ');
    DB::connection('fresh')->table('order_refund_settings')->insert([
        'name' => \App\Services\RefundPolicy::SHIPPING_DEDUCT,
        'is_active' => '1',
        'store_id' => 1,
    ]);

    /**
     * `order_coupon_details` -- ADDED 2026-12-03, AND ITS ABSENCE HAD SILENTLY BROKEN THIS
     * HARNESS SINCE 2026-12-02.
     * ============================================================================================
     *
     * `J49`(B) made `RefundIntegrityService::refundEntitlementLimit()` read
     * `Order::originalRecordedTotalFor()`, whose `returnedAmountOf()` does
     * `OrderCouponDetail::where('order_id', ...)->first()`. This script never created the table,
     * so every check that reconstructs a total past a returned line died with *"Base table or view
     * not found: 1146"* -- a REQUIRED real-database instrument failing at §L with 135 checks
     * already green, which reads as a crash rather than as a failed assertion and so was not
     * reported as either. Measured: the commits that put that read on the ceiling's path
     * (`02dbf1efd`, `5ac0a60c5`, both 2026-12-02) are ANCESTORS of the published branch head, and
     * the roster's last clean run was 2026-12-01 -- so the harness has been broken for a day by
     * published work, not by the change being verified. This is the class CLAUDE.md records as
     * *"FOUR HARNESSES WERE ON THE ROSTER AND ASSERTING NOTHING"*, arriving a fifth time.
     *
     * THE SHAPE IS THE MIGRATION'S, column for column
     * (`2024_02_07_090758_create_order_coupon_details_table.php`): `$table->float()` emits a MySQL
     * `DOUBLE`, which CLAUDE.md measured, so the three money columns are DOUBLE here rather than
     * FLOAT -- using FLOAT would make this harness disagree with production in exactly the
     * direction a money check is for.
     *
     * NO FOREIGN KEY, deliberately, and it is not an omission: the migration carries
     * `order_id -> orders.id ON DELETE CASCADE`, and the per-section fixtures here
     * `truncate()` `orders`, which MySQL refuses while a child table references it. The key is a
     * production integrity control and nothing in this script tests it; a plain index keeps the
     * read path identical.
     */
    DB::connection('fresh')->statement('
        CREATE TABLE order_coupon_details (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            order_id BIGINT UNSIGNED NULL,
            product_order_id VARCHAR(191) NULL,
            coupon_id INT NOT NULL DEFAULT 0,
            coupon_name VARCHAR(191) NULL,
            coupon_code VARCHAR(191) NULL,
            coupon_discount_type VARCHAR(191) NULL,
            coupon_discount_number DOUBLE NOT NULL DEFAULT 0,
            coupon_discount_amount DOUBLE NOT NULL DEFAULT 0,
            coupon_final_amount DOUBLE NOT NULL DEFAULT 0,
            created_at TIMESTAMP NULL,
            updated_at TIMESTAMP NULL,
            KEY order_idx (order_id)
        ) ENGINE=InnoDB
    ');

    $service = new RefundIntegrityService();

    /**
     * Write one order and hand back THE ROW THE SERVER STORED, never the values written.
     *
     * @param  array<int, array<string, mixed>>|string $lines
     */
    $orderWith = function ($lines, $delivery = 20.00, $final = 540.00, $tax = 20.00, $ledger = 'paid_in_full') {
        DB::connection('fresh')->table('orders')->truncate();
        DB::connection('fresh')->table('store_order_financials')->truncate();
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

        $order = DB::connection('fresh')->table('orders')->orderBy('id')->first();

        /*
         * THE LEDGER ROW IS PART OF THE FIXTURE SINCE `J39`-b, AND LEAVING IT OUT WOULD HAVE MADE
         * EVERY SECTION BELOW MEASURE THE WRONG THING. With no row the service takes its
         * HISTORICAL fallback -- the order's own total, which is what shipped before the ruling --
         * so §B to §I would still have printed `ok` while exercising a branch none of them is
         * about. Each order here is recorded as PAID IN FULL, which is the shape every one of
         * those sections assumes; `$ledger` is how §J drives the others.
         */
        if ($ledger !== 'absent') {
            DB::connection('fresh')->table('store_order_financials')->insert([
                'store_id' => 1,
                'order_id' => $order->id,
                'customer_total' => $final === null ? 0 : $final,
                'payment_status' => $ledger === 'nothing_paid' ? 'unpaid' : ($ledger === 'part_paid' ? 'partially_paid' : 'paid'),
                'paid_amount' => $ledger === 'nothing_paid'
                    ? 0.00
                    : ($ledger === 'part_paid' ? 300.00 : ($ledger === 'paid_no_amount' ? 0.00 : ($final === null ? 0 : $final))),
                'remaining_amount' => 0.00,
            ]);
        }

        return $order;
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
        'a whole-order return adds the shipping AND the recorded tax: 500.00 + 20.00 + 20.00 = 540.00',
        $cent($wholeLimit['limit'], 540.00)
            && $wholeLimit['basis'] === RefundIntegrityService::BASIS_GOODS_SHIPPING_AND_TAX,
        'limit=' . var_export($wholeLimit['limit'], true) . ' basis=' . $wholeLimit['basis']
    );
    printf(
        "        INVERTED ON THE OWNER'S TAX RULING OF 2026-11-30. This check asserted 520.00 and\n"
        . "        printed \"AND THE TAX IS OUTSIDE IT, as the ruling's words allow\". The order\n"
        . "        total is %s, of which %s is tax_price, and the tax is now INSIDE the ceiling.\n",
        number_format((float) $whole->final_price, 2),
        number_format((float) $whole->tax_price, 2)
    );

    // ─────────────────────────── [C] exact cents on real doubles
    echo "\n[C] THE ARITHMETIC -- a JSON-decoded goods figure summed with a DOUBLE shipping column\n";

    /* A ZERO TAX, DELIBERATELY. With this fixture's default 20.00 of tax the ceiling would be
       2500020.56 against a recorded total of 2500000.56, so §I's never-more-than-paid bound would
       clamp it back to 2500000.56 and this section would read "exact" while measuring the CLAMP
       rather than the sum. The tax form of the same arithmetic is §H. */
    $awkward = $orderWith(
        [['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 1, 'refunded_value' => 2500000.49]],
        0.07,
        2500000.56,
        0.00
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
    check(
        'and it got there by SUMMING, not by being clamped to the order total',
        $awkwardLimit['paid_ceiling_applied'] === false,
        'paid_ceiling_applied=' . var_export($awkwardLimit['paid_ceiling_applied'], true)
        . ' -- the §I bound would answer 2500000.56 too, so without this the check above could '
        . 'pass while the sum was over'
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
        0.03,
        540.00,
        /* Zero tax, as everywhere in §C: with the fixture's default 20.00 this reads 20.33 and
           stops being a measurement of the third-of-a-cent residual at all. MEASURED, which is
           how it was found: this check FAILED at 20.33 on the first run of §H. */
        0.00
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

    /* Zero tax for the reason §C gives: this section is about the SHIPPING column. §H has the
       NULL-tax form. */
    $nullShip = $orderWith(
        [['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 1, 'refunded_value' => 300.00]],
        null,
        540.00,
        0.00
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

    /* Zero tax, as in §C and §D: this section is about the SHIPPING column's coercion. The TAX
       column's coercion -- which is a finding rather than a control -- is §H. */
    $sloppy = $orderWith(
        [['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 1, 'refunded_value' => 300.00]],
        '20.00abc',
        540.00,
        0.00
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
        . "        20.00 of goods, plus the 20.00 of shipping, plus the 20.00 of recorded tax the\n"
        . "        owner's ruling of 2026-11-30 added, every line having come back.\n"
        . "        The order would need roughly %d lines. `order_refunds.product_refund_id` is a\n"
        . "        VARCHAR(255) and already overflows at three lines on this engine, which is\n"
        . "        recorded under P1-ORD-11, so such an order cannot reach a refund THROUGH THE\n"
        . "        STOREFRONT DOOR at all. The bound is stated; the exposure is not claimed.\n",
        number_format(2000 * 0.01 + 20.00 + 20.00, 2),
        (int) ceil(65535 / (strlen((string) $encoded) / 2000))
    );

    // ─────────────────────────── [H] THE TAX ARM
    echo "\n[H] THE TAX ARM -- orders.tax_price summed into the ceiling on a real double\n";

    check(
        'orders.tax_price is a double and NULLABLE, which is what §H.3 and §H.4 turn on',
        str_starts_with($cols['tax_price']['type'] ?? '', 'double')
            && ($cols['tax_price']['null'] ?? '') === 'YES',
        'type=' . ($cols['tax_price']['type'] ?? 'absent')
        . ' nullable=' . ($cols['tax_price']['null'] ?? '?')
    );

    $taxed = $orderWith([
        ['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 3, 'refunded_value' => 300.00],
        ['product_id' => 502, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 2, 'refunded_value' => 200.00],
    ], 20.00, 540.00, 20.00);
    $taxedLimit = $service->refundEntitlementLimit($taxed, 'j39tax');

    check(
        'the recorded tax is taken from orders.tax_price and named as its source',
        $cent($taxedLimit['tax'], 20.00)
            && $taxedLimit['tax_source'] === RefundIntegrityService::TAX_SOURCE_RECORDED,
        'tax=' . var_export($taxedLimit['tax'], true) . ' source=' . $taxedLimit['tax_source']
    );
    check(
        'and the ceiling is 500.00 + 20.00 + 20.00 = 540.00 exactly, on three doubles',
        $cent($taxedLimit['limit'], 540.00)
            && $taxedLimit['basis'] === RefundIntegrityService::BASIS_GOODS_SHIPPING_AND_TAX,
        'limit=' . var_export($taxedLimit['limit'], true) . ' basis=' . $taxedLimit['basis']
    );

    /* THE ROUNDING QUESTION, MEASURED RATHER THAN ASSUMED, on figures that are not round. */
    $cents = $orderWith([
        ['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 1, 'refunded_value' => 90.00],
        ['product_id' => 502, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 1, 'refunded_value' => 40.07],
    ], 7.35, 154.99, 17.57);
    $centsLimit = $service->refundEntitlementLimit($cents, 'j39tax');

    check(
        '90.00 + 40.07 + 7.35 of shipping + 17.57 of tax is 154.99 to the cent',
        $cent($centsLimit['limit'], 154.99),
        'limit=' . var_export($centsLimit['limit'], true)
        . ' (raw residual ' . var_export($centsLimit['limit'] - 154.99, true) . ')'
    );
    printf(
        "        NO ROUNDING IS APPLIED ANYWHERE IN THE CEILING, and that is the engine's own\n"
        . "        behaviour rather than a choice made here: `\$table->float()` emits a MySQL\n"
        . "        DOUBLE, the residual against exact 154.99 is %s, and rounding a money\n"
        . "        ceiling would MOVE a money figure. `orders.tax_price` is itself already\n"
        . "        rounded at the WRITE when the store's `round_tax` option is on -- but ONLY on\n"
        . "        the GUEST cart: `Cart::cart_list_cookie()` does `\$tax_price =\n"
        . "        round(\$tax_price)` BEFORE the order is written, while\n"
        . "        `Api\\ApiController::cart_list()` (the signed-in cart) has no `round_tax` arm at\n"
        . "        all. Either way the ORIGINAL RECORDED AMOUNT is whatever that writer stored and\n"
        . "        this read inherits it unrounded; nothing here rounds, because rounding a money\n"
        . "        ceiling would MOVE a money figure.\n",
        var_export($centsLimit['limit'] - 154.99, true)
    );

    $nullTax = $orderWith(
        [['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 5, 'refunded_value' => 500.00]],
        20.00,
        520.00,
        null
    );

    check(
        'the engine really stored a NULL tax_price',
        $nullTax->tax_price === null,
        'stored=' . var_export($nullTax->tax_price, true)
    );

    $nullTaxLimit = $service->refundEntitlementLimit($nullTax, 'j39tax');

    check(
        'a NULL tax contributes 0.00, does not poison the sum, and says it was not recorded',
        $cent($nullTaxLimit['limit'], 520.00)
            && $cent($nullTaxLimit['tax'], 0.0)
            && $nullTaxLimit['tax_source'] === RefundIntegrityService::TAX_WITHHELD_NOT_RECORDED
            && $nullTaxLimit['basis'] === RefundIntegrityService::BASIS_GOODS_AND_SHIPPING,
        'limit=' . var_export($nullTaxLimit['limit'], true)
        . ' tax=' . var_export($nullTaxLimit['tax'], true)
        . ' source=' . $nullTaxLimit['tax_source']
    );

    $partialTax = $orderWith([
        ['product_id' => 501, 'qty' => 2, 'final_price' => 200.00, 'refunded_qty' => 1, 'refunded_value' => 100.00],
        ['product_id' => 502, 'qty' => 2, 'final_price' => 200.00],
    ], 20.00, 540.00, 20.00);
    $partialTaxLimit = $service->refundEntitlementLimit($partialTax, 'j39tax');

    check(
        'A PARTIAL RETURN GETS NO TAX AND SAYS WHY -- partial-refund accounting preserved',
        $cent($partialTaxLimit['limit'], 100.00)
            && $cent($partialTaxLimit['tax'], 0.0)
            && $partialTaxLimit['tax_source'] === RefundIntegrityService::TAX_WITHHELD_PARTIAL_RETURN
            && $partialTaxLimit['basis'] === RefundIntegrityService::BASIS_GOODS,
        'limit=' . var_export($partialTaxLimit['limit'], true)
        . ' source=' . $partialTaxLimit['tax_source']
    );

    /* THE SECOND FINDING OF THIS SCRIPT. */
    echo "\n[H.6] A FINDING -- this engine COERCES a non-numeric tax, so one branch is unreachable here\n";

    $sloppyTax = $orderWith(
        [['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 5, 'refunded_value' => 500.00]],
        20.00,
        540.00,
        '17.50abc'
    );

    check(
        'the engine ACCEPTED a non-numeric string into the tax double and kept its numeric prefix',
        $sloppyTax->tax_price !== null && $cent((float) $sloppyTax->tax_price, 17.50),
        'stored=' . var_export($sloppyTax->tax_price, true)
    );

    $sloppyTaxLimit = $service->refundEntitlementLimit($sloppyTax, 'j39tax');

    check(
        'so the ceiling GRANTS the coerced 17.50 here, where SQLite would withhold it',
        $cent($sloppyTaxLimit['limit'], 537.50)
            && $sloppyTaxLimit['tax_source'] === RefundIntegrityService::TAX_SOURCE_RECORDED,
        'limit=' . var_export($sloppyTaxLimit['limit'], true)
        . ' source=' . $sloppyTaxLimit['tax_source']
    );

    $wordTax = $orderWith(
        [['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 5, 'refunded_value' => 500.00]],
        20.00,
        540.00,
        'twenty'
    );
    $wordTaxLimit = $service->refundEntitlementLimit($wordTax, 'j39tax');

    check(
        'and a wholly non-numeric tax reads back as 0.00 on this engine, not as text',
        $wordTax->tax_price !== null && $cent((float) $wordTax->tax_price, 0.0),
        'stored=' . var_export($wordTax->tax_price, true)
    );
    check(
        'so it is reported as NOT RECORDED here rather than as UNREADABLE',
        $wordTaxLimit['tax_source'] === RefundIntegrityService::TAX_WITHHELD_NOT_RECORDED
            && $cent($wordTaxLimit['limit'], 520.00),
        'source=' . $wordTaxLimit['tax_source'] . ' limit=' . var_export($wordTaxLimit['limit'], true)
    );
    printf(
        "        THE FINDING, REPORTED NOT FIXED: under production's `strict => false` this engine\n"
        . "        coerces at the WRITE, so `RefundIntegrityService::TAX_WITHHELD_UNREADABLE` is\n"
        . "        UNREACHABLE on MySQL/MariaDB -- an unreadable recorded tax arrives as a number\n"
        . "        (17.50 above) or as 0.00 ('twenty' above) and the service cannot know it was\n"
        . "        ever anything else. The branch is not dead code: SQLite's type affinity STORES\n"
        . "        the text, which is the shape the suite drives\n"
        . "        (RefundTaxEntitlementTest::test_an_unreadable_recorded_tax_is_withheld_rather_than_guessed).\n"
        . "        BOTH DIRECTIONS ARE THE CONSERVATIVE ONE -- 0.00 withholds and 17.50 is the\n"
        . "        figure the column actually holds -- so nothing is refunded that the order does\n"
        . "        not record. Narrowing it would need a decision about what a sloppily written\n"
        . "        tax column MEANS, which is a money decision and not engineering's.\n"
    );

    // ─────────────────────────── [I] NEVER MORE THAN ACTUALLY PAID
    echo "\n[I] THE BOUND -- \"never refund more than the eligible amount actually paid\"\n";

    /* INCLUSIVE PRICING, GUEST ORDERS: `Cart::cart_list_cookie()` records the tax and does NOT add
       it to the charge (`$final_total = ... + ($is_inclusive_tax ? 0 : $tax_price)`).
       `Api\ApiController::cart_list()`, the signed-in cart, adds it unconditionally -- both were
       read, and the disagreement is pre-existing. This fixture is the guest shape. */
    $inclusive = $orderWith(
        [['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 5, 'refunded_value' => 500.00]],
        20.00,
        520.00,
        20.00
    );
    $inclusiveLimit = $service->refundEntitlementLimit($inclusive, 'j39tax');

    check(
        'an INCLUSIVE-tax order cannot have its tax refunded twice: the ceiling is the 520.00 charged',
        $cent($inclusiveLimit['limit'], 520.00)
            && $inclusiveLimit['basis'] === RefundIntegrityService::BASIS_AMOUNT_PAID
            && $inclusiveLimit['paid_ceiling_applied'] === true,
        'limit=' . var_export($inclusiveLimit['limit'], true) . ' basis=' . $inclusiveLimit['basis']
    );
    check(
        'and the components are still reported as COMPUTED, so the clamp is visible as a clamp',
        $cent($inclusiveLimit['goods'], 500.00)
            && $cent($inclusiveLimit['shipping'], 20.00)
            && $cent($inclusiveLimit['tax'], 20.00),
        'goods=' . var_export($inclusiveLimit['goods'], true)
        . ' shipping=' . var_export($inclusiveLimit['shipping'], true)
        . ' tax=' . var_export($inclusiveLimit['tax'], true)
    );

    /* AN UN-PRORATED COUPON: the lines are stored pre-coupon, final_price is post-coupon.
       THE LEDGER ROW IS WRITTEN HERE TOO, AND THE FIRST RUN OF §J PROVED WHY. This case builds its
       order itself rather than through `$orderWith`, so it did not truncate
       `store_order_financials` -- and `truncate` RESETS AUTO_INCREMENT, so the new order took the
       previous section's id and matched the previous section's ledger row. The bound then came off
       a 520.00 that belongs to a different fixture and this check FAILED with limit=520.00 against
       an expected 490.00. A stale fixture row reading as a wrong answer is the good outcome; the
       bad one is a stale row reading as the RIGHT answer, which is why the two truncations are
       together. */
    DB::connection('fresh')->table('orders')->truncate();
    DB::connection('fresh')->table('store_order_financials')->truncate();
    DB::connection('fresh')->table('orders')->insert([
        'store_id' => 1, 'payment_type' => 'cod',
        'product_json' => json_encode([
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 5, 'refunded_value' => 500.00],
        ]),
        'product_price' => 500.00, 'delivery_price' => 20.00, 'tax_price' => 20.00,
        'coupon_price' => 50.00, 'final_price' => 490.00,
    ]);
    $couponed = DB::connection('fresh')->table('orders')->orderBy('id')->first();
    DB::connection('fresh')->table('store_order_financials')->insert([
        'store_id' => 1, 'order_id' => $couponed->id, 'customer_total' => 490.00,
        'payment_status' => 'paid', 'paid_amount' => 490.00, 'remaining_amount' => 0.00,
    ]);
    $couponedLimit = $service->refundEntitlementLimit($couponed, 'j39tax');

    check(
        'a 50.00 coupon bounds the 540.00 of components at the 490.00 actually charged',
        $cent($couponedLimit['limit'], 490.00)
            && $couponedLimit['basis'] === RefundIntegrityService::BASIS_AMOUNT_PAID,
        'limit=' . var_export($couponedLimit['limit'], true) . ' basis=' . $couponedLimit['basis']
    );

    /*
     * A TOTAL A PRIOR RETURN WROTE DOWN -- INVERTED BY `J39`-b, NOT DELETED, and the FIXTURE is
     * what changed rather than only the expectation.
     *
     * WHAT THIS PINNED: *"a final_price a prior return wrote down to 240.00 is the bound, not the
     * 540.00 of components"* -- limit 240.00, basis `amount_actually_paid`. It built the order AT
     * 240.00, which quietly measured "an order that was only ever worth 240" rather than the shape
     * the sentence described.
     *
     * THE REAL SHAPE, built here: an order the customer PAID 540.00 for, whose `final_price` a
     * later `product_return()` wrote down to 240.00 -- the ledger keeps the 540.00, because no
     * refund path writes `paid_amount` and `product_return()` cannot reach it. Under `J39`-b the
     * bound is therefore 540.00 and the write-down no longer lowers the ceiling, which is right:
     * that method credits STOCK and moves no money, so the customer is still owed what they paid.
     */
    $writtenDown = $orderWith(
        [['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 5, 'refunded_value' => 500.00]],
        20.00,
        540.00,
        20.00
    );
    DB::connection('fresh')->table('orders')
        ->where('id', $writtenDown->id)
        ->update(['final_price' => 240.00]);
    $writtenDown = DB::connection('fresh')->table('orders')->where('id', $writtenDown->id)->first();

    check(
        'the engine holds the written-down total AND the untouched 540.00 in the ledger',
        $cent((float) $writtenDown->final_price, 240.00)
            && $cent((float) DB::connection('fresh')->table('store_order_financials')
                ->where('order_id', $writtenDown->id)->value('paid_amount'), 540.00),
        'final_price=' . var_export($writtenDown->final_price, true)
    );

    $writtenDownLimit = $service->refundEntitlementLimit($writtenDown, 'j39tax');

    check(
        'and the bound is the 540.00 PAID, not the 240.00 the return wrote down (J39-b inverted this)',
        $cent($writtenDownLimit['limit'], 540.00)
            && $writtenDownLimit['basis'] === RefundIntegrityService::BASIS_GOODS_SHIPPING_AND_TAX
            && $writtenDownLimit['bound'] === RefundIntegrityService::BOUND_PAID_AMOUNT
            && $writtenDownLimit['paid_ceiling_applied'] === false,
        'limit=' . var_export($writtenDownLimit['limit'], true)
        . ' basis=' . $writtenDownLimit['basis'] . ' bound=' . $writtenDownLimit['bound']
    );

    /* NO RECORDED TOTAL -- GAP-294's shape. */
    $noTotal = $orderWith(
        [['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 5, 'refunded_value' => 500.00]],
        20.00,
        null,
        20.00
    );

    check(
        'the engine really stored a NULL final_price (GAP-294 measured that orders carry one)',
        $noTotal->final_price === null,
        'stored=' . var_export($noTotal->final_price, true)
    );

    $noTotalLimit = $service->refundEntitlementLimit($noTotal, 'j39tax');

    /*
     * INVERTED BY `F3` OF THE SECOND INDEPENDENT FINANCIAL REVIEW, 2026-11-30, NOT DELETED, AND ITS
     * OLD FIGURES ARE QUOTED HERE SO THE TWO READINGS STAY COMPARABLE.
     *
     * THIS CHECK USED TO ASSERT: `limit = 520.00`, `tax = 0.00`,
     * `tax_source = no_recorded_total_to_bound_it`, `paid_ceiling_applied = false` -- i.e. the tax
     * was withheld and the goods-and-shipping ceiling stood. Its own note gave the argument:
     * *"clamping to 0.00 here would make such a refund unpayable, which is the direction the
     * null-permissive fallback exists to avoid."*
     *
     * WHAT THE REVIEW MEASURED, AND WHY THAT ARGUMENT DOES NOT HOLD FOR THIS FIXTURE. The ledger
     * row `$orderWith` writes for a NULL total is `payment_status = 'paid'` with
     * `paid_amount = 0.00` -- GAP-294's shape, written by `createForOrder()` itself. So the platform
     * holds NO figure of any kind: not a payment amount, and not an order total. The bound had
     * nothing to be checked against and `boundedByWhatWasPaid()`'s `$bound > 0` guard applied
     * NOTHING, so the goods ceiling stood UNBOUNDED -- 520.00 here, and 9,020.00 with larger lines,
     * against a ledger recording nothing collected. "Never refund more than the eligible amount
     * actually paid" was therefore unenforced for exactly the population the bound was written for.
     *
     * AND REFUSING IS NOT THE NULL-PERMISSIVE DIRECTION BEING ABANDONED. Before `J39` existed,
     * `RefundAmonut()` passed `$order->final_price` as the ceiling, so this order was ALREADY
     * refused; `J39`'s goods-based ceiling is what made it payable. The null-permissive fallback
     * protects an order whose LINES record nothing and whose TOTAL is real -- that case still
     * answers the order total (§J, "no ledger row") -- and an order with a positive `paid_amount`
     * and a NULL total is still refundable up to what was paid. The refusal applies only where
     * there is no figure anywhere, and the merchant's remedy is to record the order's total, which
     * the door's sentence names.
     */
    check(
        'with no recorded amount ANYWHERE the ceiling is nil, and names the missing total (F3)',
        $cent($noTotalLimit['limit'], 0.00)
            && $cent($noTotalLimit['tax'], 0.0)
            && $noTotalLimit['tax_source'] === RefundIntegrityService::TAX_WITHHELD_NO_RECORDED_TOTAL
            && $noTotalLimit['basis'] === RefundIntegrityService::BASIS_NO_RECORDED_AMOUNT,
        'limit=' . var_export($noTotalLimit['limit'], true)
        . ' basis=' . $noTotalLimit['basis']
        . ' source=' . $noTotalLimit['tax_source']
        . ' -- this check asserted 520.00 until F3: the ledger records a payment and no amount, the '
        . 'order records no total, and an unbounded ceiling is not bounded'
    );
    printf(
        "        THE BOUND RECORDED RATHER THAN FIXED: `Order::product_return()` could drive\n"
        . "        orders.final_price UP by a flat coupon's amount (GAP-261 / P4-F082), and for\n"
        . "        such a row this clamp admits that inflation.\n"
        . "        NARROWED BY J39-b (owner, 2026-11-30): the bound is now paid_amount wherever\n"
        . "        a ledger row exists, and product_return() cannot reach that column, so the\n"
        . "        inflation survives only for the historical no-row population (§J).\n"
        . "        customer_total is still not read: paid_amount is the figure the ruling names,\n"
        . "        and the other query-free candidate -- product_price + delivery + tax - coupon\n"
        . "        -- would have clamped §C's legitimate 2500000.56 ceiling down to 520.07 off a\n"
        . "        stale product_price, i.e. refused a real refund.\n"
    );

    // ─────────────────────────── [J] the paid bound, on a real DECIMAL(15,2)
    echo "\n[J] J39-b -- THE BOUND IS WHAT WAS ACTUALLY PAID, read off a real DECIMAL(15,2)\n";

    $financialCols = [];
    foreach (DB::connection('fresh')->select('SHOW COLUMNS FROM store_order_financials') as $c) {
        $financialCols[$c->Field] = ['type' => strtolower($c->Type), 'null' => $c->Null];
    }

    check(
        'store_order_financials.paid_amount is decimal(15,2) NOT NULL, the measured production shape',
        ($financialCols['paid_amount']['type'] ?? '') === 'decimal(15,2)'
            && ($financialCols['paid_amount']['null'] ?? '') === 'NO',
        'type=' . ($financialCols['paid_amount']['type'] ?? 'absent')
        . ' nullable=' . ($financialCols['paid_amount']['null'] ?? '?')
        . ' -- the ceiling adds three DOUBLEs and compares the sum against this DECIMAL, which is '
        . 'the arithmetic SQLite cannot show'
    );

    $wholeLines = [
        ['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 3, 'refunded_value' => 300.00],
        ['product_id' => 502, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 2, 'refunded_value' => 200.00],
    ];

    $paidInFull = $service->refundEntitlementLimit($orderWith($wholeLines), 'j39paid');

    check(
        'paid in full: the ceiling is the three components and the bound names paid_amount',
        $cent($paidInFull['limit'], 540.00)
            && $paidInFull['bound'] === RefundIntegrityService::BOUND_PAID_AMOUNT
            && $cent($paidInFull['bound_amount'], 540.00)
            && $paidInFull['paid_ceiling_applied'] === false,
        'limit=' . var_export($paidInFull['limit'], true)
        . ' bound=' . $paidInFull['bound']
        . ' bound_amount=' . var_export($paidInFull['bound_amount'], true)
    );

    $partPaid = $service->refundEntitlementLimit($orderWith($wholeLines, 20.00, 540.00, 20.00, 'part_paid'), 'j39paid');

    check(
        'part-paid: 540.00 of entitlement is clamped to the 300.00 that actually arrived',
        $cent($partPaid['limit'], 300.00)
            && $partPaid['basis'] === RefundIntegrityService::BASIS_AMOUNT_PAID
            && $partPaid['paid_ceiling_applied'] === true,
        'limit=' . var_export($partPaid['limit'], true) . ' basis=' . $partPaid['basis']
        . ' -- "never refund more than the eligible amount actually paid"'
    );

    $nothingPaid = $service->refundEntitlementLimit($orderWith($wholeLines, 20.00, 540.00, 20.00, 'nothing_paid'), 'j39paid');

    check(
        'nothing paid: NOTHING is refundable, and the basis says why rather than blaming the goods',
        $cent($nothingPaid['limit'], 0.00)
            && $nothingPaid['basis'] === RefundIntegrityService::BASIS_NOTHING_PAID
            && $nothingPaid['bound'] === RefundIntegrityService::BOUND_NOTHING_PAID,
        'limit=' . var_export($nothingPaid['limit'], true) . ' basis=' . $nothingPaid['basis']
        . ' -- THE MEASURED GAP: a delivered, Unpaid, cod order admitted its whole 540.00 total'
    );

    $noRow = $service->refundEntitlementLimit($orderWith($wholeLines, 20.00, 540.00, 20.00, 'absent'), 'j39paid');

    check(
        'no ledger row: the HISTORICAL fallback keeps the bound that shipped before the ruling',
        $cent($noRow['limit'], 540.00)
            && $noRow['bound'] === RefundIntegrityService::BOUND_ORDER_TOTAL,
        'limit=' . var_export($noRow['limit'], true) . ' bound=' . $noRow['bound']
        . ' -- the table backfills nothing and its writer swallows its own failure, so refusing '
        . 'this would refuse a legitimate refund on an order older than the table'
    );

    $silent = $service->refundEntitlementLimit($orderWith($wholeLines, 20.00, 540.00, 20.00, 'paid_no_amount'), 'j39paid');

    check(
        'ledger states paid but records no amount: a RECORDING gap, not a nil, so the order total stands in',
        $cent($silent['limit'], 540.00)
            && $silent['bound'] === RefundIntegrityService::BOUND_ORDER_TOTAL_SILENT,
        'limit=' . var_export($silent['limit'], true) . ' bound=' . $silent['bound']
        . ' -- GAP-294: an order created Paid with no recorded total gets paid_amount 0 beside '
        . 'payment_status paid, and must not have its refund refused for its writer\'s gap'
    );

    // ─────────────────────────── [K] the figure, and the cents comparison
    echo "\n[K] J39-a and J39-d -- the FIGURE carries the tax, and the bound is compared in cents\n";

    $settle = $service->settlementAmount('$520.00', $paidInFull, 'j39a');

    check(
        'the figure the SCREEN posts -- the text of a rendered cell -- settles at 540.00',
        $cent($settle['amount'], 540.00)
            && $cent($settle['tax_added'], 20.00)
            && $settle['capped'] === false,
        'amount=' . var_export($settle['amount'], true)
        . ' tax_added=' . var_export($settle['tax_added'], true)
        . ' capped=' . var_export($settle['capped'], true)
        . ' -- the currency symbol is part of the client\'s real shape, and the tax is added '
        . 'SERVER-SIDE because no client sends it'
    );

    $alreadyWhole = $service->settlementAmount('540', $paidInFull, 'j39a');

    check(
        'a figure that already carries the tax is neither topped up past the ceiling nor called capped',
        $cent($alreadyWhole['amount'], 540.00)
            && $cent($alreadyWhole['tax_added'], 0.00)
            && $alreadyWhole['capped'] === false,
        'amount=' . var_export($alreadyWhole['amount'], true)
        . ' tax_added=' . var_export($alreadyWhole['tax_added'], true)
    );

    /*
     * AND THE COMPLETION IS WITHHELD WHEN THE CEILING WAS BOUNDED -- the inclusive-tax shape, on
     * this engine's own columns. The three components (540.00) exceed the 520.00 charged, which is
     * the signature of a tax that is already inside the line prices, so topping the merchant's
     * goods-only figure up to the charge would refund the shipping they chose to keep.
     */
    $inclusivePaid = $service->refundEntitlementLimit(
        $orderWith($wholeLines, 20.00, 520.00, 20.00),
        'j39a'
    );

    check(
        'the inclusive fixture really does clamp, which is what the completion reads',
        $inclusivePaid['paid_ceiling_applied'] === true && $cent($inclusivePaid['limit'], 520.00),
        'limit=' . var_export($inclusivePaid['limit'], true)
    );

    $inclusiveSettlement = $service->settlementAmount('500', $inclusivePaid, 'j39a');

    check(
        'so an inclusive-tax order is NOT completed: the goods already gave the tax back',
        $cent($inclusiveSettlement['amount'], 500.00) && $cent($inclusiveSettlement['tax_added'], 0.00),
        'amount=' . var_export($inclusiveSettlement['amount'], true)
        . ' tax_added=' . var_export($inclusiveSettlement['tax_added'], true)
        . ' -- 520.00 here would be the shipping refunded under the name of tax'
    );

    $signed = $service->settlementAmount('-500', $paidInFull, 'j39a');

    check(
        'and a signed request stays refused rather than becoming a tax-sized payout',
        $cent($signed['amount'], 0.00) && $cent($signed['tax_added'], 0.00),
        'amount=' . var_export($signed['amount'], true)
        . ' -- the one way completing a figure could invent money'
    );

    /*
     * THE CENTS COMPARISON, on columns the engine round-trips. 499.00 + 19.07 + 19.07 is
     * 537.1400000000001 in IEEE-754 and the order records 537.14, so the raw comparison this
     * clamp used to make fired and wrote `cap_basis = amount_actually_paid` into audit_logs.
     * Measured over 40,000 consistent synthetic orders -- ones whose recorded total IS the exact
     * decimal sum of their components, so every fire is spurious -- ROUGHLY A SEVENTH fired, and
     * **0** fire in cents. The one-decimal figure this comment used to quote (14.40%, largest
     * reduction 9.095e-13) came from an uncommitted generator and was `F9` of the second
     * independent financial review: it is a function of a distribution that was never stated. The
     * generator is now `tests/Support/Security/bin/measure-refund-bound-cents-incidence.php`,
     * which states its distribution and its seed and answers 14.68% / 0 / 1.81899e-12.
     */
    $representation = $orderWith(
        [['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 1, 'refunded_value' => 499.00]],
        19.07,
        537.14,
        19.07
    );

    check(
        'the engine round-trips all four figures exactly, so this case is about the COMPARISON',
        $cent((float) $representation->delivery_price, 19.07)
            && $cent((float) $representation->tax_price, 19.07)
            && $cent((float) $representation->final_price, 537.14),
        'delivery=' . var_export($representation->delivery_price, true)
        . ' tax=' . var_export($representation->tax_price, true)
        . ' final=' . var_export($representation->final_price, true)
    );

    check(
        'and the bound does NOT fire on a binary representation difference',
        $service->refundEntitlementLimit($representation, 'j39d')['paid_ceiling_applied'] === false
            && $service->refundEntitlementLimit($representation, 'j39d')['basis'] === RefundIntegrityService::BASIS_GOODS_SHIPPING_AND_TAX,
        'basis=' . $service->refundEntitlementLimit($representation, 'j39d')['basis']
        . ' -- in raw doubles 499.00 + 19.07 + 19.07 > 537.14 is TRUE, which is why roughly a '
        . 'seventh of consistent orders were reported as clamped'
    );

    // ─────────────────────────── [L] the second financial review's findings
    echo "\n[L] THE SECOND INDEPENDENT FINANCIAL REVIEW -- F1, F2, F3, F4 and F11 on this engine\n";

    /*
     * WHY THESE BELONG ON A REAL SERVER RATHER THAN ONLY IN THE SUITE. Three of the five turn on
     * column shapes SQLite does not have: F2 compares two `varchar` currency codes of DIFFERENT
     * widths written by two different services, F3 turns on a NULL and an EMPTY STRING reaching a
     * nullable DOUBLE under production's `strict => false` (SQLite stores the text; this engine
     * coerces), and F11 compares a `decimal(15,2)` bound against a sum of three DOUBLEs. The
     * figures are read back from the SERVER, never from what was written.
     *
     * Each case writes its own fixture rather than taking `$orderWith`'s, because every one of them
     * needs a column that closure does not set -- a coupon, a currency, an order payment status.
     */
    $reviewOrder = function (array $overrides, array $ledger) {
        DB::connection('fresh')->table('orders')->truncate();
        DB::connection('fresh')->table('store_order_financials')->truncate();

        DB::connection('fresh')->table('orders')->insert(array_merge([
            'store_id' => 1,
            'payment_type' => 'cod',
            'payment_status' => 'Unpaid',
            'currency_code' => 'USD',
            'return_price' => 0,
            'product_json' => json_encode([
                ['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 3, 'refunded_value' => 300.00],
                ['product_id' => 502, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 2, 'refunded_value' => 200.00],
            ]),
            'product_price' => 500.00,
            'delivery_price' => 20.00,
            'tax_price' => 20.00,
            'coupon_price' => 0,
            'final_price' => 540.00,
        ], $overrides));

        $order = DB::connection('fresh')->table('orders')->orderBy('id')->first();

        if ($ledger !== []) {
            DB::connection('fresh')->table('store_order_financials')->insert(array_merge([
                'store_id' => 1,
                'order_id' => $order->id,
                'currency_code' => 'USD',
                'customer_total' => 540.00,
                'payment_status' => 'paid',
                'paid_amount' => 540.00,
                'remaining_amount' => 0.00,
            ], $ledger));
        }

        return DB::connection('fresh')->table('orders')->orderBy('id')->first();
    };

    /* ---- the premise: the two currency columns really are different widths ---- */

    $orderCols = [];
    foreach (DB::connection('fresh')->select('SHOW COLUMNS FROM orders') as $c) {
        $orderCols[$c->Field] = strtolower($c->Type);
    }
    $finCols = [];
    foreach (DB::connection('fresh')->select('SHOW COLUMNS FROM store_order_financials') as $c) {
        $finCols[$c->Field] = strtolower($c->Type);
    }

    check(
        'the two currency columns are varchars of DIFFERENT widths, written by two services',
        ($orderCols['currency_code'] ?? '') === 'varchar(3)' && ($finCols['currency_code'] ?? '') === 'varchar(10)',
        'orders=' . ($orderCols['currency_code'] ?? 'absent') . ' ledger=' . ($finCols['currency_code'] ?? 'absent')
        . ' -- F2 compares them, so the comparison must be on the VALUE and not on the column'
    );
    check(
        'and paid_amount is a DECIMAL beside three DOUBLEs, which is what F11 turns on',
        ($finCols['paid_amount'] ?? '') === 'decimal(15,2)'
            && str_starts_with($orderCols['tax_price'] ?? '', 'double'),
        'paid_amount=' . ($finCols['paid_amount'] ?? 'absent') . ' tax_price=' . ($orderCols['tax_price'] ?? 'absent')
    );

    /* ---- F1: the coupon sweep, on real doubles ---- */

    $sweep = ['0.00' => 540.00, '1.00' => 539.00, '5.00' => 535.00, '15.00' => 525.00, '20.00' => 520.00, '50.00' => 490.00];
    $sweepShortfall = 0.0;
    $sweepWorst = '';

    foreach ($sweep as $coupon => $charged) {
        $row = $reviewOrder(
            ['coupon_price' => (float) $coupon, 'final_price' => $charged],
            ['customer_total' => $charged, 'paid_amount' => $charged]
        );

        $entitlement = $service->refundEntitlementLimit($row, 'f1');
        /* 520.00 is the largest figure the shipped screen can post: the rendered cell plus the
           delivered charge. Every row of the measured table used it. */
        $settled = $service->settlementAmount('520', $entitlement, 'f1');

        if (! $cent($settled['amount'], $charged)) {
            $sweepShortfall = max($sweepShortfall, $charged - $settled['amount']);
            $sweepWorst = 'coupon ' . $coupon . ' settled ' . var_export($settled['amount'], true)
                . ' against ' . $charged . ' charged and paid';
        }
    }

    check(
        'F1: a full refund returns the whole charge at every coupon from 0.00 to 50.00',
        $cent($sweepShortfall, 0.00),
        $sweepWorst . ' -- before F1 the coupons 1.00 to 15.00 each lost `tax - coupon`, '
        . 'capped = false, with no message to the merchant'
    );

    $inclusiveRow = $reviewOrder(
        ['final_price' => 520.00],
        ['customer_total' => 520.00, 'paid_amount' => 520.00]
    );
    $inclusiveEntitlement = $service->refundEntitlementLimit($inclusiveRow, 'f1');

    check(
        'F1 the other direction: an inclusive-tax order is still read as carrying the tax INSIDE its lines',
        $inclusiveEntitlement['charge_shape'] === RefundIntegrityService::CHARGE_TAX_INSIDE_THE_LINES
            && $cent($service->settlementAmount('500', $inclusiveEntitlement, 'f1')['amount'], 500.00),
        'shape=' . $inclusiveEntitlement['charge_shape']
        . ' -- 520.00 here would be the shipping the merchant kept, refunded under the name of tax'
    );

    /* ---- F2: the ledger row left in another denomination ---- */

    $converted = $reviewOrder(
        [
            'currency_code' => 'SYP',
            'product_json' => json_encode([
                ['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 3, 'refunded_value' => 3900000.00],
                ['product_id' => 502, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 2, 'refunded_value' => 2600000.00],
            ]),
            'product_price' => 6500000.00,
            'delivery_price' => 260000.00,
            'tax_price' => 260000.00,
            'final_price' => 7020000.00,
        ],
        /* The row StoreCurrencyConversionService leaves exactly as it found it. */
        ['currency_code' => 'USD', 'customer_total' => 540.00, 'paid_amount' => 540.00]
    );

    check(
        'the engine round-trips the converted figures, so F2 is about the DENOMINATION',
        $cent((float) $converted->final_price, 7020000.00) && $cent((float) $converted->tax_price, 260000.00),
        'final=' . var_export($converted->final_price, true) . ' tax=' . var_export($converted->tax_price, true)
    );

    $convertedEntitlement = $service->refundEntitlementLimit($converted, 'f2');

    check(
        'F2: a ledger figure in another currency is not treated as a bound',
        $convertedEntitlement['bound'] === RefundIntegrityService::BOUND_ORDER_TOTAL_CURRENCY_MISMATCH
            && $cent($convertedEntitlement['limit'], 7020000.00),
        'bound=' . $convertedEntitlement['bound'] . ' limit=' . var_export($convertedEntitlement['limit'], true)
        . ' -- this answered 540.00, a 7,019,460.00 shortfall on a refund that was fully owed'
    );

    $sameCurrency = $reviewOrder([], ['currency_code' => 'USD']);

    check(
        'and the control: matching codes still bound by what was paid, so F2 is not a blanket escape',
        $service->refundEntitlementLimit($sameCurrency, 'f2')['bound'] === RefundIntegrityService::BOUND_PAID_AMOUNT,
        'bound=' . $service->refundEntitlementLimit($sameCurrency, 'f2')['bound']
    );

    /* ---- F3: a ledger that states a payment and records no amount, on an order with no total ---- */

    foreach (['NULL' => null, 'empty string' => '', 'zero' => 0] as $label => $recordedTotal) {
        $noFigure = $reviewOrder(
            ['final_price' => $recordedTotal],
            ['customer_total' => 0.00, 'payment_status' => 'paid', 'paid_amount' => 0.00]
        );

        $noFigureEntitlement = $service->refundEntitlementLimit($noFigure, 'f3');
        $noFigureSettled = $service->settlementAmount('9999999', $noFigureEntitlement, 'f3');

        check(
            'F3 (' . $label . '): no recorded amount anywhere means nothing is refundable',
            $noFigureEntitlement['basis'] === RefundIntegrityService::BASIS_NO_RECORDED_AMOUNT
                && $cent($noFigureSettled['amount'], 0.00),
            'stored final_price=' . var_export($noFigure->final_price, true)
            . ' basis=' . $noFigureEntitlement['basis']
            . ' settled=' . var_export($noFigureSettled['amount'], true)
            . ' -- each of these three settled 520.00 against a ledger recording 0.00 collected'
        );
    }

    /* ---- F4: a line return, then a COD collection the ledger never recorded ---- */

    $afterLineReturn = $reviewOrder(
        [
            'payment_status' => 'Paid',
            'return_price' => 300.00,
            'final_price' => 240.00,
            'product_json' => json_encode([
                ['product_id' => 501, 'qty' => 3, 'final_price' => 300.00, 'return' => 1],
                ['product_id' => 502, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 2, 'refunded_value' => 200.00],
            ]),
        ],
        /* markFinancialAsPaid() returned before writing, because isSettled(1, 300.00) is true. */
        ['customer_total' => 540.00, 'payment_status' => 'unpaid', 'paid_amount' => 0.00]
    );

    $f4 = $service->refundEntitlementLimit($afterLineReturn, 'f4');

    $f4Settled = $service->settlementAmount('200', $f4, 'f4');

    check(
        'F4: the ORDER records the payment the ledger does not, so the remaining goods are refundable',
        $f4['bound'] === RefundIntegrityService::BOUND_ORDER_TOTAL_ORDER_RECORDS_PAYMENT
            && $cent($f4['bound_amount'], 240.00)
            /*
             * 200.00 -> 208.00 [2026-12-03]. TWO OWNER RULINGS MOVED THIS, and the detail string
             * below did not print the figure, so when it broke the check reported the two
             * conjuncts that still held and said nothing about the one that did not.
             *
             * `J49`(B) (2026-12-02) made the LINE-return door satisfy `whole_order_returned`, so
             * the tax completion began firing on this fixture at all -- it settled 220.00, not
             * 200.00, and this check has been failing since that day on any engine that reached
             * it. `J49-A` (2026-12-03) then scoped the completion to the payout's own share of
             * the tax: 200.00 of payout against a 500.00 taxable base carries 8.00, so 208.00.
             *
             * THE CHECK'S OWN POINT IS UNCHANGED and is the first two conjuncts: the remaining
             * goods are REFUNDABLE rather than permanently refused, bounded by the 240.00 the
             * driver actually collected. 208.00 is still under that bound.
             */
            && $cent($f4Settled['amount'], 208.00),
        'bound=' . $f4['bound'] . ' bound_amount=' . var_export($f4['bound_amount'], true)
        . ' settled=' . var_export($f4Settled['amount'], true)
        . ' tax_added=' . var_export($f4Settled['tax_added'], true)
        . ' tax_basis=' . var_export($f4Settled['tax_basis'] ?? null, true)
        . ' whole=' . var_export($f4['whole_order_returned'], true)
        . ' -- this refused everything, permanently, with advice the platform would refuse again'
    );

    $neitherRecord = $reviewOrder(
        ['payment_status' => 'Unpaid'],
        ['customer_total' => 540.00, 'payment_status' => 'unpaid', 'paid_amount' => 0.00]
    );

    check(
        'and the control: an order NEITHER record calls paid is still refused -- J39-b stays closed',
        $service->refundEntitlementLimit($neitherRecord, 'f4')['bound'] === RefundIntegrityService::BOUND_NOTHING_PAID,
        'bound=' . $service->refundEntitlementLimit($neitherRecord, 'f4')['bound']
    );

    /* ---- F11: the ceiling and the payout agree to the cent ---- */

    $threeDecimals = $reviewOrder(
        [
            'product_json' => json_encode([
                ['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 3, 'refunded_value' => 100.125],
            ]),
            'product_price' => 100.125,
            'delivery_price' => 5.005,
            'tax_price' => 5.005,
            'final_price' => 110.135,
        ],
        ['customer_total' => 110.14, 'payment_status' => 'paid', 'paid_amount' => 110.14]
    );

    $f11 = $service->refundEntitlementLimit($threeDecimals, 'f11');
    $f11Settled = $service->settlementAmount('105.13', $f11, 'f11');

    check(
        'F11: the payout never exceeds the ceiling its own audit row records',
        $cent($f11['limit'], 110.14) && $cent($f11Settled['amount'], 110.14),
        'limit=' . var_export($f11['limit'], true) . ' amount=' . var_export($f11Settled['amount'], true)
        . ' -- the ceiling read 110.13499999999999 while the payout stored 110.14'
    );

    check(
        'and the DECIMAL bound is still honoured exactly, mixed with three DOUBLEs',
        (int) round($f11Settled['amount'] * 100) <= (int) round(110.14 * 100),
        'amount=' . var_export($f11Settled['amount'], true)
    );

    /*
     * ---- F10: THE CAP STILL COMPARES RAW DOUBLES, AND ON THIS ENGINE IT STILL DOES NOT FIRE ----
     *
     * `cappedRefundAmount()`'s own `if ($amount > $limit)` was never moved to cents when the
     * BOUND's comparison was (`J39`-d). The review could construct no reachable client figure that
     * trips it and the disposition was to leave the live primitive alone. The suite pins the two
     * facts that makes it unreachable -- one application caller, and a ceiling that is cent-aligned
     * on every exit -- but it pins them over SQLite, and this whole file exists because the inputs
     * come out of COLUMNS. Here the ceiling is built from a `double` `delivery_price`, a `double`
     * `tax_price`, a JSON-decoded `refunded_value` and a `decimal(15,2)` `paid_amount`, which is
     * four types in one sum rather than one, and the request side is the decimal string a client
     * posts.
     *
     * THE SHAPE IS CHOSEN TO MAKE THE ALIGNMENT LOAD-BEARING, the same way the suite's case is:
     * 500.00 + 19.07 + 19.07 is **538.14000000000010** as a double while its cent-aligned value is
     * 538.13999999999999, and a `paid_amount` of 600.00 puts the bound ABOVE the ceiling so the
     * UNCLAMPED exit is the one taken. Posting exactly the ceiling must not be reported as capped:
     * if it were, the merchant would be told their own figure was reduced when nothing reduced it,
     * which is GAP-316 arriving by a femto-cent.
     *
     * NOT A FIX, AND NOTHING HERE ASKS FOR ONE. It is the reachability claim, measured on the
     * engine the claim is about.
     */
    $f10 = $reviewOrder(
        [
            'product_json' => json_encode([
                ['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 3, 'refunded_value' => 300.00],
                ['product_id' => 502, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 2, 'refunded_value' => 200.00],
            ]),
            'product_price' => 500.00,
            'delivery_price' => 19.07,
            'tax_price' => 19.07,
            'final_price' => 600.00,
        ],
        ['customer_total' => 600.00, 'payment_status' => 'paid', 'paid_amount' => 600.00]
    );

    $f10Limit = $service->refundEntitlementLimit($f10, 'f10');

    check(
        'F10 premise: the engine gives a ceiling whose own components do NOT sum to it, unclamped',
        $f10Limit['paid_ceiling_applied'] === false
            && ((float) $f10Limit['goods'] + (float) $f10Limit['shipping'] + (float) $f10Limit['tax'])
                !== (float) $f10Limit['limit'],
        'limit=' . var_export($f10Limit['limit'], true)
        . ' raw=' . var_export((float) $f10Limit['goods'] + (float) $f10Limit['shipping'] + (float) $f10Limit['tax'], true)
        . ' clamped=' . var_export($f10Limit['paid_ceiling_applied'], true)
        . ' -- without this the check below measures the clamp, not the alignment'
    );

    $f10Posted = number_format((float) $f10Limit['limit'], 2, '.', '');
    $f10Settled = $service->settlementAmount($f10Posted, $f10Limit, 'f10');

    check(
        'F10: posting EXACTLY the ceiling off real columns is not reported as capped',
        $f10Settled['capped'] === false && $cent((float) $f10Settled['amount'], (float) $f10Limit['limit']),
        'posted=' . $f10Posted . ' capped=' . var_export($f10Settled['capped'], true)
        . ' amount=' . var_export($f10Settled['amount'], true)
        . ' limit=' . var_export($f10Limit['limit'], true)
    );

    check(
        'and the control: a figure ABOVE the ceiling is still capped, so F10 is not a blanket pass',
        $service->settlementAmount('999999', $f10Limit, 'f10')['capped'] === true,
        'capped=' . var_export($service->settlementAmount('999999', $f10Limit, 'f10')['capped'], true)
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
    /* `OrderRefund` is `Cachable` and this was a RAW write, so the service's own
       `OrderRefund::withoutGlobalScopes()->sum('refund_amount')` would answer from the
       cache. See the note at the top of this section. */
    (new \App\Models\OrderRefund())->flushCache();
    DB::connection('fresh')->table('order_refunds')->insert([
        'order_id' => 1, 'refund_status' => 'Refunded',
        'product_refund_id' => '[]', 'refund_amount' => $capped['amount'], 'store_id' => 1,
    ]);
    /* `OrderRefund` is `Cachable` and this was a RAW write, so the service's own
       `OrderRefund::withoutGlobalScopes()->sum('refund_amount')` would answer from the
       cache. See the note at the top of this section. */
    (new \App\Models\OrderRefund())->flushCache();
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

    // ───────────────── [M] the 2026-12-02 refund remediation, on the real engine
    /*
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * [M] WHAT THE 2026-12-02 REFUND REMEDIATION NEEDS A REAL ENGINE FOR -- `GAP-1100`, `GAP-1103`,
     * `GAP-1105`, `GAP-1117`.
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * FOUR THINGS, each of which SQLite cannot answer and one of which CORRECTS THE PREMISE IT WAS
     * ASKED UNDER.
     *
     *   M.1  `GAP-1100` + `GAP-1117`: the disclosed deduct-shipping policy narrows the shipping
     *        COMPONENT, and `is_active` is a nullable VARCHAR in the production DDL -- so what this
     *        engine stores for `'1'`, `'0'`, a NULL and an absent row is the thing the gate reads.
     *        And the TAX must survive the shipping being withheld: `howTheTaxWasCharged()` is
     *        handed the order's RECORDED shipping, and the arithmetic is over real DOUBLEs.
     *
     *   M.2  `GAP-1103`: the bound is now `store_order_financials.paid_amount` -- a
     *        `decimal(15,2)` -- MINUS the sum of this order's settled `order_refunds.refund_amount`,
     *        which is a **DOUBLE**. That is a THIRD mixing of the two types on this money path
     *        (§J measures the decimal-against-doubles comparison; this is a decimal-minus-doubles
     *        SUBTRACTION, and the result is compared in cents). SQLite has neither type.
     *
     *   M.3  `GAP-1105`: **THE PREMISE THIS WAS ASKED UNDER IS WRONG, AND THE SCRIPT SAYS SO
     *        RATHER THAN QUIETLY CHECKING SOMETHING ELSE.** The brief for the remediation said a
     *        non-numeric line value *"may not survive a production insert at all"* because MySQL
     *        with `strict => false` coerces such a write to a number -- true of a numeric COLUMN,
     *        and `orders.tax_price` is exactly that case (§H.6 measures it). But a LINE's
     *        `final_price` lives inside `orders.product_json`, which the production migration
     *        declares `text()->nullable()` and this script creates as TEXT. **A TEXT column coerces
     *        nothing.** So `"300abc"` reaches `Order::returnedAmountOf()` byte-for-byte on MySQL
     *        exactly as it does on SQLite, and `GAP-1105` is NOT engine-dependent. Asserted here
     *        because "the engine saves us" was the reason it might have been left alone.
     *
     *   M.4  The CONTROL for all three: with the policy ON, nothing settled and numeric lines, the
     *        same order still answers the owner's unnarrowed 540.00 on this engine. Without it, a
     *        service that had simply stopped granting shipping would satisfy M.1.
     */
    echo "\n[M] THE 2026-12-02 REMEDIATION -- policy, cumulative bound, and one corrected premise\n";

    /*
     * CLEARED FIRST, AND THIS IS NOT HOUSEKEEPING -- WITHOUT IT §M FAILS AGAINST CORRECT BEHAVIOUR.
     *
     * §G, immediately above, inserts an `order_refunds` row (order_id 1, `Refunded`, 100.00) as its
     * own subject and does not clear it. `$orderWith()` TRUNCATEs `orders`, which in InnoDB RESETS
     * the auto-increment -- so every order §M creates is id 1 AGAIN and inherits that settled
     * refund. With `GAP-1103`'s cumulative bound the M.4 control would then read
     * `already_refunded` 100.00 and `limit` 440.00 instead of 540.00, and the script would be
     * blaming the engine for its own leftover fixture. The same shape as the missing policy table
     * this script's header now warns about, one section along.
     */
    DB::connection('fresh')->table('order_refunds')->truncate();
    /* `OrderRefund` is `Cachable` and this was a RAW write, so the service's own
       `OrderRefund::withoutGlobalScopes()->sum('refund_amount')` would answer from the
       cache. See the note at the top of this section. */
    (new \App\Models\OrderRefund())->flushCache();

    $wholeOrderLines = [
        ['product_id' => 501, 'qty' => 0, 'refunded_qty' => 3, 'refunded_value' => 300.00],
        ['product_id' => 502, 'qty' => 0, 'refunded_qty' => 2, 'refunded_value' => 200.00],
    ];

    $policyRow = static function (?string $isActive): void {
        DB::connection('fresh')->table('order_refund_settings')->truncate();

        if ($isActive !== null) {
            DB::connection('fresh')->table('order_refund_settings')->insert([
                'name' => \App\Services\RefundPolicy::SHIPPING_DEDUCT,
                'is_active' => $isActive,
                'store_id' => 1,
            ]);
        }
    };

    // ── M.4 first, because it is the control every other check in this section rests on
    $policyRow('1');
    $mControl = $service->refundEntitlementLimit($orderWith($wholeOrderLines), 'm');

    check(
        'M.4 CONTROL -- with the policy ON the ceiling is still the owner\'s 540.00 on this engine',
        $cent($mControl['limit'], 540.00)
            && $cent($mControl['shipping'], 20.00)
            && $mControl['shipping_source'] === RefundIntegrityService::SHIPPING_RECORDED_WHOLE_ORDER,
        'limit=' . var_export($mControl['limit'], true)
            . ' shipping=' . var_export($mControl['shipping'], true)
            . ' source=' . var_export($mControl['shipping_source'], true)
    );

    // ── M.1 the four stored values of a nullable VARCHAR flag
    foreach ([
        ['0', 'an explicit 0'],
        [null, 'an ABSENT row -- "never configured" and "configured off" are one claim to a merchant'],
        ['', 'an EMPTY STRING, which is_numeric() refuses'],
        ['not-a-number', 'a non-numeric string this VARCHAR column accepts without coercion'],
    ] as [$stored, $what]) {
        $policyRow($stored);
        $withheld = $service->refundEntitlementLimit($orderWith($wholeOrderLines), 'm');

        check(
            'M.1 ' . $what . ': the shipping is withheld and SAYS WHY',
            $cent($withheld['shipping'], 0.00)
                && $withheld['shipping_source'] === RefundIntegrityService::SHIPPING_WITHHELD_POLICY
                && $withheld['shipping_offered'] === false,
            'shipping=' . var_export($withheld['shipping'], true)
                . ' source=' . var_export($withheld['shipping_source'], true)
        );

        check(
            'M.1 ' . $what . ': and the CUSTOMER\'S TAX survives it (GAP-1117) -- 520.00, not 500.00',
            $cent($withheld['limit'], 520.00)
                && $cent($withheld['tax'], 20.00)
                && $withheld['charge_shape'] === RefundIntegrityService::CHARGE_TAX_ON_TOP,
            'limit=' . var_export($withheld['limit'], true)
                . ' tax=' . var_export($withheld['tax'], true)
                . ' shape=' . var_export($withheld['charge_shape'], true)
                . ' -- a shape of charge_does_not_decompose here means the NARROWED component was '
                . 'passed to the tax question, which withholds the completion and costs the '
                . 'customer their own tax'
        );
    }

    // ── M.2 a decimal(15,2) bound minus a sum of DOUBLE refund amounts
    $policyRow('1');
    $mOrder = $orderWith($wholeOrderLines);

    DB::connection('fresh')->table('order_refunds')->truncate();
    /* `OrderRefund` is `Cachable` and this was a RAW write, so the service's own
       `OrderRefund::withoutGlobalScopes()->sum('refund_amount')` would answer from the
       cache. See the note at the top of this section. */
    (new \App\Models\OrderRefund())->flushCache();
    DB::connection('fresh')->table('order_refunds')->insert([
        ['order_id' => $mOrder->id, 'refund_status' => 'Refunded', 'product_refund_id' => '[]',
         'refund_amount' => 200.00, 'store_id' => 1],
        ['order_id' => $mOrder->id, 'refund_status' => 'Refunded', 'product_refund_id' => '[]',
         'refund_amount' => 320.00, 'store_id' => 1],
    ]);
    /* `OrderRefund` is `Cachable` and this was a RAW write, so the service's own
       `OrderRefund::withoutGlobalScopes()->sum('refund_amount')` would answer from the
       cache. See the note at the top of this section. */
    (new \App\Models\OrderRefund())->flushCache();

    $mReduced = $service->refundEntitlementLimit($mOrder, 'm');

    check(
        'M.2 two settled DOUBLE refund amounts are subtracted from the DECIMAL bound, in cents',
        $cent($mReduced['already_refunded'], 520.00)
            && $cent($mReduced['limit'], 20.00)
            && $mReduced['bound'] === RefundIntegrityService::BOUND_LESS_PRIOR_SETTLEMENTS,
        'already_refunded=' . var_export($mReduced['already_refunded'], true)
            . ' limit=' . var_export($mReduced['limit'], true)
            . ' bound=' . var_export($mReduced['bound'], true)
            . ' -- 540.00 here is the whole-order ceiling payable a second time (GAP-1103 measured '
            . '1080.00 against 540.00 collected)'
    );

    DB::connection('fresh')->table('order_refunds')->truncate();
    /* `OrderRefund` is `Cachable` and this was a RAW write, so the service's own
       `OrderRefund::withoutGlobalScopes()->sum('refund_amount')` would answer from the
       cache. See the note at the top of this section. */
    (new \App\Models\OrderRefund())->flushCache();
    DB::connection('fresh')->table('order_refunds')->insert([
        'order_id' => $mOrder->id, 'refund_status' => 'Refunded', 'product_refund_id' => '[]',
        'refund_amount' => 540.00, 'store_id' => 1,
    ]);
    /* `OrderRefund` is `Cachable` and this was a RAW write, so the service's own
       `OrderRefund::withoutGlobalScopes()->sum('refund_amount')` would answer from the
       cache. See the note at the top of this section. */
    (new \App\Models\OrderRefund())->flushCache();

    $mExhausted = $service->refundEntitlementLimit($mOrder, 'm');

    check(
        'M.2 an order refunded in full reaches a NIL ceiling with its own named basis',
        $cent($mExhausted['limit'], 0.00)
            && $mExhausted['basis'] === RefundIntegrityService::BASIS_ALREADY_REFUNDED,
        'limit=' . var_export($mExhausted['limit'], true)
            . ' basis=' . var_export($mExhausted['basis'], true)
            . ' -- any other basis sends the merchant to record a payment or return some goods, '
            . 'neither of which is the fact (GAP-316)'
    );

    DB::connection('fresh')->table('order_refunds')->truncate();
    /* `OrderRefund` is `Cachable` and this was a RAW write, so the service's own
       `OrderRefund::withoutGlobalScopes()->sum('refund_amount')` would answer from the
       cache. See the note at the top of this section. */
    (new \App\Models\OrderRefund())->flushCache();
    DB::connection('fresh')->table('order_refunds')->insert([
        'order_id' => $mOrder->id, 'refund_status' => 'Accept', 'product_refund_id' => '[]',
        'refund_amount' => 540.00, 'store_id' => 1,
    ]);
    /* `OrderRefund` is `Cachable` and this was a RAW write, so the service's own
       `OrderRefund::withoutGlobalScopes()->sum('refund_amount')` would answer from the
       cache. See the note at the top of this section. */
    (new \App\Models\OrderRefund())->flushCache();

    $mAccepted = $service->refundEntitlementLimit($mOrder, 'm');

    check(
        'M.2 CONTROL -- an Accept row carries an amount and has paid nothing, so it is NOT subtracted',
        $cent($mAccepted['already_refunded'], 0.00) && $cent($mAccepted['limit'], 540.00),
        'already_refunded=' . var_export($mAccepted['already_refunded'], true)
            . ' limit=' . var_export($mAccepted['limit'], true)
            . ' -- subtracting an Accept row withholds a customer\'s refund on the strength of a '
            . 'row stating it has not been paid'
    );

    DB::connection('fresh')->table('order_refunds')->truncate();
    /* `OrderRefund` is `Cachable` and this was a RAW write, so the service's own
       `OrderRefund::withoutGlobalScopes()->sum('refund_amount')` would answer from the
       cache. See the note at the top of this section. */
    (new \App\Models\OrderRefund())->flushCache();

    // ── M.3 the corrected premise: product_json is TEXT, so nothing is coerced
    $mUnreadable = $orderWith([
        ['product_id' => 501, 'qty' => 3, 'final_price' => '300abc', 'return' => 1],
        ['product_id' => 502, 'qty' => 2, 'final_price' => 200, 'return' => 1],
    ], 20.00, 40.00);

    $storedLines = (array) json_decode((string) $mUnreadable->product_json, true);

    check(
        'M.3 `product_json` is TEXT, so this engine stores "300abc" VERBATIM -- it coerces nothing',
        ($storedLines[0]['final_price'] ?? null) === '300abc',
        'stored=' . var_export($storedLines[0]['final_price'] ?? null, true)
            . ' -- the premise GAP-1105 was questioned under ("MySQL coerces such a write") is true '
            . 'of a numeric COLUMN (see H.6 for orders.tax_price) and FALSE of a value inside a '
            . 'TEXT column, so GAP-1105 is not engine-dependent at all'
    );

    $mCoerced = $service->refundEntitlementLimit($mUnreadable, 'm');

    check(
        'M.3 and both readings of that line agree on this engine: goods 200.00, total 240.00',
        $cent($mCoerced['goods'], 200.00)
            && $cent(\App\Models\Order::originalRecordedTotalFor($mUnreadable), 240.00),
        'goods=' . var_export($mCoerced['goods'], true)
            . ' reconstruction=' . var_export(\App\Models\Order::originalRecordedTotalFor($mUnreadable), true)
            . ' -- a reconstruction of 540.00 is the bare cast inventing 300.00 out of "300abc", '
            . 'which disagrees with the goods arm it is compared against (GAP-1105)'
    );


    /* ------------------------------------------------------------------------------------- */
    echo "\n[N] J49-A -- A PARTIAL PAYOUT CARRIES ONLY ITS OWN SHARE OF THE TAX (owner, 2026-12-03)\n";
    /* ------------------------------------------------------------------------------------- */

    /**
     * WHY THIS SECTION EXISTS RATHER THAN RESTING ON §L's `F4`.
     *
     * `F4` does settle this ruling's arithmetic on this engine -- it posts 200.00 on a whole-order
     * return and gets 208.00 -- but `F4` is a check about a BOUND, and a figure verified
     * incidentally by a check about something else is the shape this file's own §F10 note calls
     * out: the case passes for a reason that is not its subject, and the day the subject moves it
     * keeps passing. The owner required real-database verification OF THE RULING, so the ruling
     * gets its own section with its own table.
     *
     * THE SIX ROWS ARE THE OWNER'S OWN TABLE, re-measured here on MariaDB rather than quoted from
     * the SQLite suite. Goods 500 / shipping 20 / tax 20 / `final_price` 540, paid in full, whole
     * order returned, tax charged on top: the net taxable merchandise is 500.00 and the rate 4%.
     * The last two are the only figures the shipped screen can post and BOTH are unchanged from
     * before the ruling, which is *"Preserve all valid full-refund cases"*.
     *
     * WHAT A REAL ENGINE ADDS over the suite, which is the reason a MySQL row exists at all: every
     * figure in the share is a DOUBLE here (`product_price`, `delivery_price`, `tax_price`,
     * `final_price`) while `store_order_financials.paid_amount` is a DECIMAL(15,2), so the
     * division, the rounding and the `min()` all run on the production types. SQLite's type
     * affinity would hide a disagreement between them.
     */
    $nWholeLines = [
        ['product_id' => 501, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 3, 'refunded_value' => 300.00],
        ['product_id' => 502, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 2, 'refunded_value' => 200.00],
    ];

    $nOrder = $orderWith($nWholeLines);
    $nEntitlement = $service->refundEntitlementLimit($nOrder, 'n');

    check(
        'N PREMISE: the whole order came back, the tax is charged ON TOP, and the taxable base is the 500.00 of goods',
        (bool) $nEntitlement['whole_order_returned']
            && $nEntitlement['charge_shape'] === RefundIntegrityService::CHARGE_TAX_ON_TOP
            && $cent($nEntitlement['tax'], 20.00)
            && $cent($nEntitlement['taxable_base'], 500.00)
            && $cent($nEntitlement['limit'], 540.00),
        'whole=' . var_export($nEntitlement['whole_order_returned'], true)
            . ' shape=' . $nEntitlement['charge_shape']
            . ' tax=' . var_export($nEntitlement['tax'], true)
            . ' taxable_base=' . var_export($nEntitlement['taxable_base'] ?? null, true)
            . ' limit=' . var_export($nEntitlement['limit'], true)
            . ' -- without this premise every row below measures something other than the share'
    );

    /* posted => [settled, tax_added, what it was BEFORE the ruling] */
    foreach ([
        ['0.01', 0.01, 0.00, '20.01'],
        ['1', 1.04, 0.04, '21.00'],
        ['100', 104.00, 4.00, '120.00'],
        ['250', 260.00, 10.00, '270.00'],
        ['500', 520.00, 20.00, '520.00'],
        ['520', 540.00, 20.00, '540.00'],
    ] as [$posted, $expected, $expectedTax, $before]) {
        $nSettled = $service->settlementAmount($posted, $nEntitlement, 'n');

        check(
            'N posted ' . $posted . ' settles at ' . number_format($expected, 2)
                . ' with ' . number_format($expectedTax, 2) . ' of tax (was ' . $before . ')',
            $cent($nSettled['amount'], $expected)
                && $cent($nSettled['tax_added'], $expectedTax)
                && $cent($nSettled['tax_basis'], 500.00)
                && $nSettled['amount'] <= $nEntitlement['limit'] + 0.000001,
            'settled=' . var_export($nSettled['amount'], true)
                . ' tax_added=' . var_export($nSettled['tax_added'], true)
                . ' tax_basis=' . var_export($nSettled['tax_basis'] ?? null, true)
                . ' capped=' . var_export($nSettled['capped'], true)
                . ' -- a figure of ' . $before . ' here is the pre-ruling whole-tax completion '
                . 'coming back; anything else is new arithmetic on a money path'
        );
    }

    /**
     * N.2 -- CUMULATIVE: TWO PARTIAL PAYOUTS CANNOT TAKE MORE TAX THAN THE ORDER RECORDED.
     *
     * This is the ruling's *"Prevent duplicate tax refunds"* and *"Prevent cumulative refunds
     * exceeding the legitimate entitlement"*, measured rather than argued from the algebra. The
     * first payout is settled and WRITTEN to `order_refunds`, so the second entitlement is
     * computed with `already_refunded` really taken off the bound by the service itself.
     *
     * The cache flush below is not decoration: `OrderRefund` is `Cachable`, this is a raw write,
     * and without it the service's own `sum('refund_amount')` answers 0.00 -- which is exactly
     * how §M.2's two checks read `already_refunded=0.0` for a day and reported a live cumulative
     * hole that was not there.
     */
    $nFirst = $service->settlementAmount('250', $nEntitlement, 'n');

    DB::connection('fresh')->table('order_refunds')->truncate();
    (new \App\Models\OrderRefund())->flushCache();
    DB::connection('fresh')->table('order_refunds')->insert([
        'order_id' => $nOrder->id,
        'refund_status' => RefundIntegrityService::STATUS_SETTLED,
        'product_refund_id' => '[]',
        'refund_amount' => $nFirst['amount'],
        'store_id' => 1,
    ]);
    (new \App\Models\OrderRefund())->flushCache();

    $nAfter = $service->refundEntitlementLimit($nOrder, 'n');
    $nSecond = $service->settlementAmount('250', $nAfter, 'n');

    check(
        'N.2 two 250.00 payouts take 20.00 of tax in total, not 40.00, and stay inside what was paid',
        $cent($nFirst['tax_added'], 10.00)
            && $cent($nSecond['tax_added'], 10.00)
            && $cent($nFirst['amount'] + $nSecond['amount'], 520.00)
            && $cent($nAfter['already_refunded'], 260.00),
        'first=' . var_export($nFirst['amount'], true) . '/' . var_export($nFirst['tax_added'], true)
            . ' second=' . var_export($nSecond['amount'], true) . '/' . var_export($nSecond['tax_added'], true)
            . ' already_refunded=' . var_export($nAfter['already_refunded'], true)
            . ' limit_now=' . var_export($nAfter['limit'], true)
            . ' -- 40.00 of tax across the two would be the duplicate refund the ruling forbids'
    );

    /**
     * N.3 -- THE CAP, on the one input shape that can see it.
     *
     * The share is capped at the tax the order actually recorded. On every figure the shipped
     * chain can post that cap is invisible, because the ceiling clamps the uncapped share back to
     * the same number -- the derivation is on
     * `RefundSettlementCarriesTheTaxTest::test_the_tax_share_is_capped_at_the_tax_the_order_actually_recorded`.
     * Separating them needs a payout ABOVE the taxable base with headroom under the ceiling:
     * goods 100 / shipping 100 / tax 50 / total 250, where a posted 150.00 pro-rates to 75.00
     * uncapped against 50.00 recorded and `150 + 75` is still under 250.00.
     *
     * DRIVEN THROUGH A REAL ORDER HERE, not through a synthetic entitlement array as the suite
     * does, because on this engine the 50% rate, the DOUBLE columns and the decomposition all have
     * to agree for `charge_shape` to read tax-on-top at all -- which is the premise the first
     * check below asserts.
     */
    DB::connection('fresh')->table('orders')->truncate();
    DB::connection('fresh')->table('store_order_financials')->truncate();
    DB::connection('fresh')->table('order_refunds')->truncate();
    (new \App\Models\OrderRefund())->flushCache();
    DB::connection('fresh')->table('orders')->insert([
        'store_id' => 1,
        'payment_type' => 'cod',
        'product_json' => json_encode([
            ['product_id' => 601, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 1, 'refunded_value' => 100.00],
        ]),
        'product_price' => 100.00,
        'delivery_price' => 100.00,
        'tax_price' => 50.00,
        'coupon_price' => 0,
        'final_price' => 250.00,
    ]);
    $nCapOrder = DB::connection('fresh')->table('orders')->orderBy('id')->first();
    DB::connection('fresh')->table('store_order_financials')->insert([
        'store_id' => 1,
        'order_id' => $nCapOrder->id,
        'customer_total' => 250.00,
        'payment_status' => 'paid',
        'paid_amount' => 250.00,
        'remaining_amount' => 0.00,
    ]);

    $nCap = $service->refundEntitlementLimit($nCapOrder, 'n');

    check(
        'N.3 PREMISE: generous shipping and a 50% rate still decompose as tax-on-top, base 100.00, ceiling 250.00',
        (bool) $nCap['whole_order_returned']
            && $nCap['charge_shape'] === RefundIntegrityService::CHARGE_TAX_ON_TOP
            && $cent($nCap['taxable_base'], 100.00)
            && $cent($nCap['tax'], 50.00)
            && $cent($nCap['limit'], 250.00),
        'whole=' . var_export($nCap['whole_order_returned'], true)
            . ' shape=' . $nCap['charge_shape']
            . ' taxable_base=' . var_export($nCap['taxable_base'] ?? null, true)
            . ' tax=' . var_export($nCap['tax'], true)
            . ' limit=' . var_export($nCap['limit'], true)
            . ' -- if this premise fails the check below is measuring the ceiling again'
    );

    $nCapped = $service->settlementAmount('150', $nCap, 'n');

    check(
        'N.3 a 150.00 payout on a 100.00 taxable base carries the recorded 50.00 of tax, not the uncapped 75.00',
        $cent($nCapped['amount'], 200.00)
            && $cent($nCapped['tax_added'], 50.00)
            && ! $nCapped['capped']
            && $nCapped['amount'] < $nCap['limit'],
        'settled=' . var_export($nCapped['amount'], true)
            . ' tax_added=' . var_export($nCapped['tax_added'], true)
            . ' capped=' . var_export($nCapped['capped'], true)
            . ' -- 225.00 here is 25.00 of tax the order never charged on anything, which is the '
            . 'direction the owner\'s "shipping must not become newly taxable" forbids'
    );

    /**
     * §N.4 -- `F1` OF THE THIRD INDEPENDENT FINANCIAL REVIEW: A COUPON THAT EATS THE BASIS.
     *
     * `taxable_base` is `order_total - shipping - tax`, which under the tax-on-top identity is
     * `goods - coupon`. A coupon approaching the goods value therefore drives the share's
     * DENOMINATOR toward zero while the recorded tax stays put, and the share -- a ratio --
     * explodes. Measured before the guard: goods 500.00, coupon 499.99, shipping 20.00, tax 20.00,
     * charged 40.01, basis **0.01**, a posted 1.00 settling **21.00**. That is the owner`s own
     * sentence word for word, so the guard is a correction to the ruling`s implementation rather
     * than an improvement on it.
     *
     * WHY IT BELONGS ON A REAL ENGINE AND NOT ONLY IN THE SUITE. Every figure here is a two-decimal
     * difference of DOUBLEs -- `540 - 499.99` and `500 - 499.99` -- computed in PHP from columns
     * MySQL stored, so the identity `excess === coupon` that establishes `CHARGE_TAX_ON_TOP` and
     * the 0.01 basis both have to survive the round trip for the case to mean anything. SQLite`s
     * affinity is not the same storage. The premise check below is what makes that measured.
     *
     * THE SECOND AND THIRD ROWS ARE THE CONTROLS THE OWNER`S RULING REQUIRES -- *"Preserve all
     * valid full-refund cases."* A guard that withheld the tax from every couponed order would
     * pass the first row and be a worse defect; the 100% row sits exactly ON the threshold.
     */
    foreach ([
        ['N.4 a coupon leaving a 0.01 basis withholds the tax instead of multiplying it', 499.99, 0.01, '1', 1.00, 0.00],
        ['N.4 the threshold: 20.00 of tax on a basis of exactly 20.00 is 100% and still completes', 480.00, 20.00, '1', 2.00, 1.00],
        ['N.4 CONTROL a coupon leaving a 100.00 basis shares the tax as the ruling says', 400.00, 100.00, '10', 12.00, 2.00],
    ] as [$label, $coupon, $expectedBase, $posted, $expectedAmount, $expectedTax]) {
        DB::connection('fresh')->table('orders')->truncate();
        DB::connection('fresh')->table('store_order_financials')->truncate();
        DB::connection('fresh')->table('order_refunds')->truncate();
        (new \App\Models\OrderRefund())->flushCache();

        $charged = round(540.00 - $coupon, 2);

        DB::connection('fresh')->table('orders')->insert([
            'store_id' => 1,
            'payment_type' => 'cod',
            'product_json' => json_encode([
                ['product_id' => 701, 'qty' => 0, 'final_price' => 0.00, 'refunded_qty' => 1, 'refunded_value' => 500.00],
            ]),
            'product_price' => 500.00,
            'delivery_price' => 20.00,
            'tax_price' => 20.00,
            'coupon_price' => $coupon,
            'final_price' => $charged,
        ]);
        $f1Order = DB::connection('fresh')->table('orders')->orderBy('id')->first();
        DB::connection('fresh')->table('store_order_financials')->insert([
            'store_id' => 1,
            'order_id' => $f1Order->id,
            'customer_total' => $charged,
            'payment_status' => 'paid',
            'paid_amount' => $charged,
            'remaining_amount' => 0.00,
        ]);

        $f1 = $service->refundEntitlementLimit($f1Order, 'n');

        check(
            $label . ' [PREMISE: the identity survives the DOUBLE round trip]',
            (bool) $f1['whole_order_returned']
                && $f1['charge_shape'] === RefundIntegrityService::CHARGE_TAX_ON_TOP
                && $cent((float) ($f1['taxable_base'] ?? -1), $expectedBase)
                && $cent((float) $f1['tax'], 20.00),
            'whole=' . var_export($f1['whole_order_returned'], true)
                . ' shape=' . $f1['charge_shape']
                . ' taxable_base=' . var_export($f1['taxable_base'] ?? null, true)
                . ' expected_base=' . $expectedBase
                . ' tax=' . var_export($f1['tax'], true)
                . ' charged=' . $charged
                . ' -- if the shape or the basis does not survive the engine, the check below is '
                . 'measuring something else'
        );

        $f1Settled = $service->settlementAmount($posted, $f1, 'n');

        check(
            $label,
            $cent((float) $f1Settled['amount'], $expectedAmount)
                && $cent((float) $f1Settled['tax_added'], $expectedTax),
            'settled=' . var_export($f1Settled['amount'], true)
                . ' expected=' . $expectedAmount
                . ' tax_added=' . var_export($f1Settled['tax_added'], true)
                . ' expected_tax=' . $expectedTax
                . ' tax_basis=' . var_export($f1Settled['tax_basis'] ?? null, true)
                . ' -- a posted ' . $posted . '.00 settling 21.00 is the owner\'s named regression '
                . 'arriving through the coupon arm'
        );
    }

} finally {
    DB::connection('fresh')->disconnect();
    DB::connection('fresh_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
}

echo "\n";
echo "checks  : {$checks}\n";
echo "failures: {$failures}\n";

exit($failures === 0 ? 0 : 1);
