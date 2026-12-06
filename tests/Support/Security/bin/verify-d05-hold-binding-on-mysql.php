<?php

/**
 * `D-05` -- A BINDING RESERVATION REFUSES A SALE, AND IT HAS TO BE ONE STATEMENT. VERIFIED ON A
 * REAL ENGINE, WITH BOTH BROKEN SHAPES KEPT AS PERMANENT CONTROLS.
 * =================================================================================================
 *
 * `docs/development/AUTONOMOUS-DECISIONS-2026-12-06.md` `D-05`: reservations bind the sale gate, as
 * a per-store policy. `App\Services\ProductStockService::gate()` implements it by embedding
 * `StockHolds::bindingHeldQuery()` -- a scalar subquery over `product_stock_holds` -- in the
 * conditional UPDATE's own `WHERE`, so the decision and the write are one statement.
 *
 * WHY THIS SCRIPT HAD TO EXIST, IN ONE SENTENCE: `lockForUpdate()` compiles to NOTHING on SQLite
 * and SQLite serialises writers at the database level, so **no Feature test in this repository can
 * fail for any of the three hazards below** -- the suite reads green against the correct shape and
 * against both broken ones.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO BROKEN SHAPES ARE KEPT ON PURPOSE AND MUST NOT BE TIDIED AWAY
 * -------------------------------------------------------------------------------------------------
 *
 * `CLAUDE.md` section 1 records the measurement this is built on: under InnoDB's REPEATABLE READ a
 * plain read answers the snapshot pinned at the transaction's **first consistent read**, so a
 * decision resting on a plain COUNT or SUM over rows other writers add to is wrong even when a lock
 * is held -- `lockForUpdate()` on the parent row followed by plain counts wrote **8** redemptions of
 * a coupon capped at 1, MORE than the unguarded code wrote in the same run, because every waiter on
 * a lock wakes holding a pre-queue snapshot and the duplicate becomes deterministic.
 *
 *   * **SHAPE 1 -- READ THE HELD SUM FIRST, THEN A PLAIN GATE.** The obvious implementation: ask
 *     `StockHolds::heldFor()` for a number, compare in PHP, then issue the pre-`D-05` UPDATE. It
 *     oversells a promised unit whenever a hold lands between the read and the write.
 *   * **SHAPE 2 -- LOCK THE PRODUCT ROW FIRST, THEN SUM THE HOLDS PLAIN.** The shape a reviewer
 *     asks for, and the one that reads safest. It is the coupon-cap failure exactly: the snapshot is
 *     pinned by whatever the transaction read FIRST, so **re-ordering the lock cannot fix it.**
 *
 * Both are driven here against the same scenario as the real shape, so this file states what is
 * wrong with them rather than asserting that the right one works.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS ASSERTED
 * -------------------------------------------------------------------------------------------------
 *
 *   A. InnoDB is present and the embedded subquery runs at all on this engine.
 *   B. The embedded gate refuses the promised unit and sells the unpromised ones.
 *   C. SHAPE 1 (control) oversells.
 *   D. SHAPE 2 (control) oversells, with the lock held -- the snapshot, not the lock.
 *   E. The embedded gate survives the same interleaving that defeats both controls.
 *   F. The hold this sale consumes is excluded, so a sale is never refused by its own promise.
 *   G. Expiry-on-read: a lapsed hold binds nothing. `D-05` names this as load-bearing.
 *   H. Another store's hold cannot refuse this store's sale.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW TO RUN. Needs a throwaway MySQL or MariaDB. It creates and drops its OWN database and refuses
 * a name without 'fresh' or 'verify' in it, like its siblings.
 *
 *     apt-get update && apt-get install -y mariadb-server && service mariadb start
 *     php tests/Support/Security/bin/verify-d05-hold-binding-on-mysql.php
 *
 * `apt-get update` FIRST IS NOT OPTIONAL: "Unable to locate package" from a stale index is
 * indistinguishable in the output from a package that is genuinely absent, and four lanes plus an
 * integrator read it the second way and recorded this container as having no MySQL at all.
 *
 * MariaDB's `root` authenticates by UNIX SOCKET, so the CLI works while PDO over 127.0.0.1 answers
 * "Access denied for user 'root'@'localhost'". That reads like a permissions problem and is not:
 * pass the socket. This script discovers it, or takes `FRESH_MYSQL_SOCKET`.
 *
 * NEVER point FRESH_MYSQL_DATABASE at the development or production server.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$database = getenv('FRESH_MYSQL_DATABASE') ?: 'd05_binding_verify';

if (!preg_match('/(fresh|verify)/i', $database)) {
    fwrite(STDERR, "Refusing to run against a database whose name says nothing about being throwaway: {$database}\n");
    exit(2);
}

/*
 * AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST -- the sibling scripts' measured fix.
 * Laravel's `MySqlConnector::hasSocket()` is `isset && ! empty` and `getDsn()` then ignores `host`
 * and `port` ENTIRELY, so without this guard a named remote host connected LOCALLY and reported a
 * measurement of the wrong server.
 */
$socket = getenv('FRESH_MYSQL_SOCKET');
$hostWasNamed = getenv('FRESH_MYSQL_HOST') !== false && getenv('FRESH_MYSQL_HOST') !== '';
if ($socket === false && ! $hostWasNamed) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock', '/var/lib/mysql/mysql.sock'] as $candidate) {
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
    /* PRODUCTION'S SETTING (`config/database.php`). It is also the reason a sibling harness could
       not see a real ONLY_FULL_GROUP_BY defect: a harness that ships 'strict' => true measures a
       server this product never talks to. */
    'strict' => false,
];

$bootstrap = $connection;
$bootstrap['database'] = null;
config(['database.connections.fresh_bootstrap' => $bootstrap]);
config(['database.connections.fresh_a' => $connection]);
config(['database.connections.fresh_b' => $connection]);
config(['database.connections.fresh_c' => $connection]);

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

echo "D-05 -- a binding reservation refuses a sale, verified on a real engine\n";
echo str_repeat('-', 78) . "\n";

try {
    DB::connection('fresh_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('fresh_bootstrap')->statement("CREATE DATABASE `{$database}`");
} catch (Throwable $e) {
    fwrite(STDERR, "Could not create the throwaway database: {$e->getMessage()}\n");
    exit(2);
}

try {
    $a = DB::connection('fresh_a');
    $b = DB::connection('fresh_b');
    $c = DB::connection('fresh_c');

    /* PORTABLE ACROSS MySQL AND MariaDB. `@@transaction_isolation` is MySQL 5.7+; MariaDB 10.11
       answers "Unknown system variable" (errno 1193) and wants `@@tx_isolation`, which MySQL 8.0
       REMOVED -- so the variable has to be asked for by trial. Reported for the record, never
       asserted, because the assertions below depend on InnoDB rather than on the level. */
    $server = $a->select('SELECT VERSION() AS v, @@default_storage_engine AS e')[0];
    $server->i = 'unknown';
    foreach (['transaction_isolation', 'tx_isolation'] as $isolationVariable) {
        try {
            $server->i = $a->select('SELECT @@' . $isolationVariable . ' AS i')[0]->i;
            break;
        } catch (\Throwable $e) {
            // Try the other spelling; 'unknown' stands if neither exists.
        }
    }
    echo "server: {$server->v}  engine: {$server->e}  isolation: {$server->i}\n\n";

    check('the default storage engine is InnoDB (row locks and MVCC exist at all)',
        strtolower($server->e) === 'innodb', "engine is {$server->e}");

    /* PRODUCTION'S TYPES. `products.product_stock` is INT NOT NULL; the ledger's columns are the
       measured DDL in `App\Support\Database\ProductStockHoldSchema`, including the
       (store_id, line_key) index the gate's subquery is written in the order of -- `CLAUDE.md`
       records a locking read over an UNINDEXED join locking every row it EXAMINES, i.e. every
       tenant's, so the index is part of what is under test and not a performance detail. */
    $a->statement('
        CREATE TABLE products (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            store_id BIGINT UNSIGNED NOT NULL,
            product_stock INT NOT NULL DEFAULT 0,
            stock_order_status VARCHAR(255) NULL
        ) ENGINE=InnoDB
    ');
    $a->statement('
        CREATE TABLE product_stock_holds (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            store_id BIGINT UNSIGNED NOT NULL,
            product_id BIGINT UNSIGNED NOT NULL,
            variant_id BIGINT UNSIGNED NULL,
            line_key VARCHAR(64) NOT NULL,
            quantity INT UNSIGNED NOT NULL,
            holder_type VARCHAR(32) NOT NULL,
            holder_id VARCHAR(64) NOT NULL,
            expires_at TIMESTAMP NULL,
            released_at TIMESTAMP NULL,
            KEY product_stock_holds_store_line_index (store_id, line_key)
        ) ENGINE=InnoDB
    ');

    // A short lock-wait timeout, so a blocked statement reports rather than hanging the script.
    foreach ([$b, $c] as $other) {
        $other->statement('SET SESSION innodb_lock_wait_timeout = 3');
    }

    $STORE = 7100;
    $OTHER_STORE = 7200;
    $BINDING = ['merchant_commitment', 'order_fulfilment', 'unpaid_order'];

    $reset = function (int $stock, string $status = 'not_allow') use ($a, $STORE): int {
        $a->statement('DELETE FROM product_stock_holds');
        $a->statement('DELETE FROM products');
        $a->statement(
            'INSERT INTO products (store_id, product_stock, stock_order_status) VALUES (?, ?, ?)',
            [$STORE, $stock, $status]
        );

        return (int) $a->table('products')->max('id');
    };

    $hold = function ($conn, int $storeId, int $productId, int $quantity, array $overrides = []) use (&$hold) {
        $conn->table('product_stock_holds')->insert(array_merge([
            'store_id' => $storeId,
            'product_id' => $productId,
            'variant_id' => null,
            'line_key' => $productId . ':0',
            'quantity' => $quantity,
            'holder_type' => 'merchant_commitment',
            'holder_id' => 'ref-' . $productId,
            'expires_at' => now()->addDays(5),
            'released_at' => null,
        ], $overrides));
    };

    /* THE LIVE-HOLD PREDICATE, as `StockHolds::activeFor()` writes it -- released_at IS NULL,
       expires_at IS NOT NULL and in the future. A hold with NO expiry reads as EXPIRED, which
       `D-05` names as load-bearing: once a hold can refuse a sale, a forgotten one with no expiry
       would make a product unsellable forever with nothing on any screen to explain it. */
    $bindingSubquery = function ($conn, int $storeId, string $lineKey, array $types, ?array $consuming = null) {
        $query = $conn->table('product_stock_holds')
            ->where('store_id', $storeId)
            ->whereNull('released_at')
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now())
            ->where('line_key', $lineKey)
            ->whereIn('holder_type', $types);

        if ($consuming !== null) {
            $query->whereNot(function ($own) use ($consuming): void {
                $own->where('holder_type', $consuming[0])->where('holder_id', $consuming[1]);
            });
        }

        return $query->selectRaw('COALESCE(SUM(quantity), 0)');
    };

    /* ═══ THE SHAPE UNDER TEST: ONE STATEMENT. The decision and the write are the same UPDATE, so
           there is no window between them and no snapshot to pin. */
    $embeddedGate = function ($conn, int $id, int $qty, int $storeId, string $lineKey, array $types, ?array $consuming = null)
    use ($bindingSubquery): int {
        $sub = $bindingSubquery($conn, $storeId, $lineKey, $types, $consuming);

        return $conn->table('products')
            ->where('id', $id)
            ->whereRaw(
                'product_stock - (' . $sub->toSql() . ') >= ?',
                array_merge($sub->getBindings(), [$qty])
            )
            ->decrement('product_stock', $qty);
    };

    /* ═══ CONTROL SHAPE 1: read the held sum, compare in PHP, then the pre-D-05 UPDATE. */
    $readThenGate = function ($conn, int $id, int $qty, int $storeId, string $lineKey, array $types)
    use ($bindingSubquery): int {
        $held = (int) $conn->table('product_stock_holds')
            ->where('store_id', $storeId)
            ->whereNull('released_at')
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now())
            ->where('line_key', $lineKey)
            ->whereIn('holder_type', $types)
            ->sum('quantity');

        $recorded = (int) $conn->table('products')->where('id', $id)->value('product_stock');

        if ($recorded - $held < $qty) {
            return 0;
        }

        return $conn->table('products')
            ->where('id', $id)
            ->where('product_stock', '>=', $qty)
            ->decrement('product_stock', $qty);
    };

    /* ═══ CONTROL SHAPE 2: the coupon-cap shape. A PLAIN read first (as the real order path does --
           the product is loaded before any lock), THEN the lock, THEN a plain SUM. The first plain
           read is what pins the transaction's snapshot, which is why "put the lock first" is not
           the correction. */
    $lockThenPlainSum = function ($conn, int $id, int $qty, int $storeId, string $lineKey, array $types): int {
        // 1. the plain read the caller already did -- this pins the read view
        $conn->table('products')->where('id', $id)->first();
        // 2. the lock a reviewer would ask for
        $locked = $conn->table('products')->where('id', $id)->lockForUpdate()->first();
        // 3. the plain SUM, answering the snapshot pinned at step 1
        $held = (int) $conn->table('product_stock_holds')
            ->where('store_id', $storeId)
            ->whereNull('released_at')
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now())
            ->where('line_key', $lineKey)
            ->whereIn('holder_type', $types)
            ->sum('quantity');

        if ((int) $locked->product_stock - $held < $qty) {
            return 0;
        }

        return $conn->table('products')->where('id', $id)->decrement('product_stock', $qty);
    };

    // ---------------------------------------------------------------------------------------------
    echo "\nB. THE EMBEDDED GATE: the promised units are refused and the rest are sold\n";
    // ---------------------------------------------------------------------------------------------
    $id = $reset(5);
    $hold($a, $STORE, $id, 2);
    $line = $id . ':0';

    $sold = $embeddedGate($a, $id, 3, $STORE, $line, $BINDING);
    check('the three unpromised units sell', $sold === 1, "affected={$sold}");
    check('the column holds the two promised units',
        (int) $a->table('products')->where('id', $id)->value('product_stock') === 2);

    $refused = $embeddedGate($a, $id, 1, $STORE, $line, $BINDING);
    check('one more unit is REFUSED -- it is promised', $refused === 0, "affected={$refused}");
    check('and the column did not move',
        (int) $a->table('products')->where('id', $id)->value('product_stock') === 2);

    // ---------------------------------------------------------------------------------------------
    echo "\nC. CONTROL SHAPE 1 -- read the held sum, then a plain gate: OVERSELLS\n";
    // ---------------------------------------------------------------------------------------------
    // A reads "nothing held, 1 unit free". A hold for that unit lands. A's plain UPDATE still fires.
    $id = $reset(1);
    $line = $id . ':0';

    $a->beginTransaction();
    $heldAtReadTime = (int) $a->table('product_stock_holds')->where('line_key', $line)->sum('quantity');
    check('A reads nothing held', $heldAtReadTime === 0, "held={$heldAtReadTime}");

    $hold($c, $STORE, $id, 1);   // the merchant promises the last unit, on another connection

    $applied = $a->table('products')->where('id', $id)->where('product_stock', '>=', 1)->decrement('product_stock', 1);
    $a->commit();

    check('CONTROL: the plain gate SOLD the unit that had just been promised',
        $applied === 1,
        'shape 1 refused, so this control no longer demonstrates the hazard it is kept for -- '
        . 'read the engine notes before changing it');
    check('CONTROL: and the column is now 0 against a live hold of 1 -- the shop owes a unit it '
        . 'does not have',
        (int) $a->table('products')->where('id', $id)->value('product_stock') === 0);

    // and the shape under test, same interleaving
    $id = $reset(1);
    $line = $id . ':0';
    $a->beginTransaction();
    $a->table('products')->where('id', $id)->first();          // the same plain read
    $hold($c, $STORE, $id, 1);                                  // the same hold, same moment
    $applied = $embeddedGate($a, $id, 1, $STORE, $line, $BINDING);
    $a->commit();

    check('THE EMBEDDED GATE refuses the same interleaving', $applied === 0, "affected={$applied}");
    check('and the promised unit is still on the shelf',
        (int) $a->table('products')->where('id', $id)->value('product_stock') === 1);

    // ---------------------------------------------------------------------------------------------
    echo "\nD. CONTROL SHAPE 2 -- lock the row, then sum the holds plain: OVERSELLS WITH THE LOCK HELD\n";
    // ---------------------------------------------------------------------------------------------
    // The shape a reviewer asks for. The snapshot is pinned by the plain read at step 1, so the
    // SUM at step 3 cannot see a hold committed after it -- EVEN THOUGH the row lock was taken in
    // between. This is why re-ordering the lock is not the correction.
    $id = $reset(1);
    $line = $id . ':0';

    $b->beginTransaction();
    $b->table('products')->where('id', $id)->first();           // pins the read view
    $hold($c, $STORE, $id, 1);                                  // committed by another connection
    $applied = $lockThenPlainSum($b, $id, 1, $STORE, $line, $BINDING);
    $b->commit();

    check('CONTROL: the lock-then-plain-sum shape SOLD the promised unit',
        $applied === 1,
        'shape 2 refused. Either this engine is not REPEATABLE READ (the isolation line above says '
        . 'which) or the control has been altered -- it is kept to prove the lock is not the fix');
    check('CONTROL: the column is 0 against a live hold of 1',
        (int) $b->table('products')->where('id', $id)->value('product_stock') === 0);

    // ---------------------------------------------------------------------------------------------
    echo "\nE. THE EMBEDDED GATE UNDER A REAL LOCK CONTENTION\n";
    // ---------------------------------------------------------------------------------------------
    // Two writers want the one free unit of a product with one promised. Exactly one may win, and
    // the loser must be refused by the gate rather than by luck.
    $id = $reset(2);
    $line = $id . ':0';
    $hold($a, $STORE, $id, 1);

    $a->beginTransaction();
    $first = $embeddedGate($a, $id, 1, $STORE, $line, $BINDING);
    check('the first writer takes the one free unit', $first === 1, "affected={$first}");

    $blocked = false;
    $second = null;
    try {
        $second = $embeddedGate($b, $id, 1, $STORE, $line, $BINDING);
    } catch (Throwable $e) {
        $blocked = str_contains($e->getMessage(), '1205') || stripos($e->getMessage(), 'lock wait timeout') !== false;
    }

    check('the second writer BLOCKS on the row rather than reading around it -- the half SQLite '
        . 'cannot show', $blocked || $second === 0,
        $blocked ? 'blocked' : "affected={$second}");

    $a->commit();

    $afterCommit = $embeddedGate($b, $id, 1, $STORE, $line, $BINDING);
    check('and once the first commits, the second is REFUSED against the committed value',
        $afterCommit === 0, "affected={$afterCommit}");
    check('exactly one unit left the column',
        (int) $a->table('products')->where('id', $id)->value('product_stock') === 1);

    // ---------------------------------------------------------------------------------------------
    echo "\nF. THE SALE THAT CONSUMES A HOLD IS NOT REFUSED BY ITS OWN HOLD\n";
    // ---------------------------------------------------------------------------------------------
    // The failure a reader of the gate will not predict: the merchant promises the units, the
    // fulfilment writer comes to take them, and a gate counting the sale's OWN hold refuses the
    // sale the hold exists to guarantee -- "out of stock" on a line with stock on the shelf.
    $id = $reset(2);
    $line = $id . ':0';
    $hold($a, $STORE, $id, 2);

    $without = $embeddedGate($a, $id, 2, $STORE, $line, $BINDING);
    check('PREMISE: without the consuming keys this sale IS refused', $without === 0, "affected={$without}");

    $with = $embeddedGate($a, $id, 2, $STORE, $line, $BINDING, ['merchant_commitment', 'ref-' . $id]);
    check('the sale the hold was placed FOR succeeds', $with === 1, "affected={$with}");
    check('and the units left the column',
        (int) $a->table('products')->where('id', $id)->value('product_stock') === 0);

    // ---------------------------------------------------------------------------------------------
    echo "\nG. EXPIRY ON READ -- a lapsed hold binds nothing (D-05 names this load-bearing)\n";
    // ---------------------------------------------------------------------------------------------
    $id = $reset(1);
    $line = $id . ':0';
    $hold($a, $STORE, $id, 1, ['expires_at' => now()->subDay()]);

    $lapsed = $embeddedGate($a, $id, 1, $STORE, $line, $BINDING);
    check('a LAPSED hold does not refuse the sale', $lapsed === 1, "affected={$lapsed}");

    $id = $reset(1);
    $line = $id . ':0';
    $hold($a, $STORE, $id, 1, ['expires_at' => null]);

    $noExpiry = $embeddedGate($a, $id, 1, $STORE, $line, $BINDING);
    check('a hold with NO EXPIRY reads as expired and does not refuse the sale either -- so a '
        . 'forgotten hold cannot make a product unsellable forever',
        $noExpiry === 1, "affected={$noExpiry}");

    $id = $reset(1);
    $line = $id . ':0';
    $hold($a, $STORE, $id, 1, ['released_at' => now()]);

    $released = $embeddedGate($a, $id, 1, $STORE, $line, $BINDING);
    check('a RELEASED hold does not refuse the sale', $released === 1, "affected={$released}");

    // ---------------------------------------------------------------------------------------------
    echo "\nH. ANOTHER STORE'S HOLD CANNOT REFUSE THIS STORE'S SALE\n";
    // ---------------------------------------------------------------------------------------------
    // `product_stock_holds` has no Eloquent model and no global scope, so the explicit store_id is
    // the whole of the isolation -- and this is the first slice where forgetting it REFUSES A SALE
    // rather than overstating a figure. A merchant losing orders because another tenant reserved
    // stock is a defect nobody would diagnose from their own shop.
    $id = $reset(1);
    $line = $id . ':0';
    $hold($a, $OTHER_STORE, $id, 1);

    $mine = $embeddedGate($a, $id, 1, $STORE, $line, $BINDING);
    check("another store's hold does not refuse this store's sale", $mine === 1, "affected={$mine}");
    check("and their hold was not consumed by our sale",
        (int) $a->table('product_stock_holds')->where('store_id', $OTHER_STORE)->sum('quantity') === 1);

    // and the same hold, in OUR store, does refuse -- so the predicate is doing the work
    $id = $reset(1);
    $line = $id . ':0';
    $hold($a, $STORE, $id, 1);
    check('the same hold in OUR store DOES refuse, so the store predicate is what differs',
        $embeddedGate($a, $id, 1, $STORE, $line, $BINDING) === 0);

    // ---------------------------------------------------------------------------------------------
    echo "\nI. A HOLDER TYPE THE STORE HAS TURNED OFF BINDS NOTHING\n";
    // ---------------------------------------------------------------------------------------------
    // The per-store half of D-05. An empty binding list means NO predicate at all rather than a
    // subquery that subtracts zero, which is why `bindingHeldQuery()` returns null for it and the
    // service falls back to the pre-D-05 gate; here the narrower case is driven -- a store that
    // binds commitments but not fulfilment holds.
    $id = $reset(1);
    $line = $id . ':0';
    $hold($a, $STORE, $id, 1, ['holder_type' => 'order_fulfilment']);

    check('a fulfilment hold refuses when the store binds that type',
        $embeddedGate($a, $id, 1, $STORE, $line, ['merchant_commitment', 'order_fulfilment']) === 0);
    check('and the SAME hold does not refuse when the store binds only commitments',
        $embeddedGate($a, $id, 1, $STORE, $line, ['merchant_commitment']) === 1);
} catch (Throwable $e) {
    fwrite(STDERR, "\nThe run stopped: {$e->getMessage()}\n");
    $failures++;
} finally {
    try {
        foreach (['fresh_a', 'fresh_b', 'fresh_c'] as $name) {
            try {
                DB::connection($name)->rollBack();
            } catch (Throwable $nothingOpen) {
                // no transaction was open
            }
            DB::disconnect($name);
        }
        DB::connection('fresh_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    } catch (Throwable $e) {
        fwrite(STDERR, "Could not drop the throwaway database {$database}: {$e->getMessage()}\n");
    }
}

echo "\n" . str_repeat('-', 78) . "\n";
echo "{$checks} checks, {$failures} failures\n";

exit($failures === 0 ? 0 : 1);
