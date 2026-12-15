<?php

/**
 * `INV-003` — THE WAREHOUSE TRANSFER'S CONCURRENCY CLAIMS, VERIFIED ON REAL MySQL.
 * =================================================================================================
 *
 * WHY THIS SCRIPT HAS TO EXIST. `App\Services\WarehouseInventory::transfer()` makes three claims
 * that the PHPUnit suite **cannot** evaluate, because the suite is SQLite `:memory:`:
 *
 *   - Laravel's SQLite grammar compiles `lockForUpdate()` to **nothing**, so every claim resting on
 *     a row lock is unmeasured there;
 *   - SQLite serialises writers at the database level, so no interleaving can be constructed;
 *   - `product_warehouse_stock.quantity` is `unsignedInteger`, which **SQLite does not enforce at
 *     all** (type affinity — CLAUDE.md §3 records it as how P01-SEC-13 survived).
 *
 * That blindness is not hypothetical here: the sibling `verify-warehouse-allocation-on-mysql.php`
 * §F found `updateOrInsert()` raising `SQLSTATE[23000] 1062 Duplicate entry '3-11-0'` under exactly
 * this shape, and the suite was green throughout.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR THINGS MEASURED, AND WHAT EACH ONE WOULD COST IF IT WERE FALSE
 * -------------------------------------------------------------------------------------------------
 *
 *  A. **TWO TRANSFERS OUT OF THE SAME EXPLICIT WAREHOUSE.** The source leg is a conditional
 *     `UPDATE ... SET quantity = quantity - ? WHERE ... AND quantity >= ?` whose affected-row count
 *     is read as "somebody else got there first". If the second transaction's predicate were
 *     evaluated against the PRE-commit value, both would move the same units and the source's
 *     allocation would go negative — which, with the total unchanged, makes the DERIVED DEFAULT
 *     RISE. That is the invention of units out of arithmetic, on the one column a sale debits.
 *
 *  B. **TWO TRANSFERS OUT OF THE DEFAULT.** The default's figure is derived (`total − Σ explicit`),
 *     so its constraint is a SUM and no single row's `WHERE` can express it. The implementation
 *     reads the sum under `lockForUpdate()` on the authoritative product row. If that lock did not
 *     serialise, both transactions would read the same Σ, both would pass `Σ + q ≤ total`, and the
 *     explicit side would end up ABOVE the total — the derived default going negative.
 *
 *  C. **TWO TRANSFERS ONTO THE SAME EMPTY DESTINATION.** The destination leg chooses between
 *     `upsert` and `increment` on a `value('quantity')` read, which is a read-then-write. It is
 *     safe ONLY because the same product-row lock orders the two transactions. If it did not, both
 *     would read null, both would take the `upsert` arm, and the second's
 *     `ON DUPLICATE KEY UPDATE quantity = <its own>` would DISCARD the first's units. This is the
 *     check that says why that lock may not be removed for the explicit-to-explicit case.
 *
 *  D. **THE UNSIGNED COLUMN.** Production runs `'strict' => false` (`config/database.php`), so
 *     whether a decrement below zero CLAMPS silently or ERRORS decides what a hypothetical escape
 *     from the `quantity >= ?` predicate would cost. Measured rather than assumed.
 *
 * -------------------------------------------------------------------------------------------------
 * AND ONE THING IS MEASURED AND DELIBERATELY NOT A PASS CRITERION
 * -------------------------------------------------------------------------------------------------
 *
 * §E drives a transfer against a concurrent `allocate()`-shaped read-then-write. `allocate()` takes
 * no lock and runs in no transaction, so it has nothing to conflict with: a caller that read Σ
 * before the transfer committed will write a figure computed from the stale sum. **That is
 * `allocate()`'s own pre-existing shape and `transfer()` does not make it worse** — wrapping a
 * merchant's save-a-figure path in a new transaction is a change to an existing stock write. It is
 * REPORTED here so that `transfer()`'s docblock claim ("the lock serialises TRANSFERS against each
 * other") is bounded by a measurement rather than by a hope, which is the whole reason this script
 * drives the pair at all.
 *
 * HOW TO RUN. Needs a throwaway MySQL or MariaDB. It creates and drops its OWN database and refuses
 * a name without 'fresh' or 'verify' in it, like its siblings:
 *
 *     apt-get update -qq && apt-get install -y mariadb-server   # if there is no server at all
 *     service mariadb start
 *     php tests/Support/Security/bin/verify-warehouse-transfer-on-mysql.php
 *
 * MariaDB's `root` authenticates by UNIX SOCKET, so PDO over `127.0.0.1` answers *"Access denied for
 * user 'root'@'localhost'"* while the CLI works — CLAUDE.md §3 records that as the obstacle that
 * reads like a permissions failure and is not. The socket is auto-discovered below, including at
 * `/run/mysqld/mysqld.sock`, which this box uses and the sibling scripts' list did not carry.
 *
 * NEVER point FRESH_MYSQL_DATABASE at the development or production server.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$database = getenv('FRESH_MYSQL_DATABASE') ?: 'warehouse_transfer_verify';

if (!preg_match('/(fresh|verify)/i', $database)) {
    fwrite(STDERR, "Refusing to run against a database whose name says nothing about being throwaway: {$database}\n");
    exit(2);
}

/* AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST — the measured trap the sibling scripts
   record: `MySqlConnector::hasSocket()` is `isset && ! empty`, and `getDsn()` then ignores `host`
   ENTIRELY, so a named remote host on a box with a local socket silently measured the local one. */
$socket = getenv('FRESH_MYSQL_SOCKET');
$hostWasNamed = getenv('FRESH_MYSQL_HOST') !== false && getenv('FRESH_MYSQL_HOST') !== '';
if ($socket === false && ! $hostWasNamed) {
    foreach ([
        '/run/mysqld/mysqld.sock',
        '/var/run/mysqld/mysqld.sock',
        '/tmp/mysql.sock',
        '/var/lib/mysql/mysql.sock',
    ] as $candidate) {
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
    'strict' => false,                     // production's setting (config/database.php)
];

$bootstrap = $connection;
$bootstrap['database'] = null;
config(['database.connections.fresh_bootstrap' => $bootstrap]);
config(['database.connections.fresh_a' => $connection]);
config(['database.connections.fresh_b' => $connection]);

/* THE FIXTURE'S IDS, at file scope because PHP does not allow `const` inside a block. One store,
   one product, one default warehouse and two named ones -- the smallest set in which all three
   shapes of a transfer (explicit->explicit, default->explicit, explicit->default) exist. */
const STORE = 7;
const PRODUCT = 11;
const DEFAULT_WH = 1;
const SHOP_A = 3;
const SHOP_B = 4;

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

/** A measurement that is REPORTED and cannot fail the run. */
function note(string $what, string $answer): void
{
    echo "  note  {$what}: {$answer}\n";
}

echo "INV-003 -- the warehouse transfer's concurrency on MySQL\n";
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

    /* PORTABLE ACROSS MySQL AND MariaDB: `@@transaction_isolation` is MySQL 5.7+ and MariaDB 10.11
       does not have it; `@@tx_isolation` is MariaDB's and MySQL 8.0 removed it. REPORTED rather than
       asserted — the checks depend on InnoDB, not on the level. */
    $server = $a->select('SELECT VERSION() AS v, @@default_storage_engine AS e')[0];
    $isolation = 'unknown';
    foreach (['transaction_isolation', 'tx_isolation'] as $variable) {
        try {
            $isolation = $a->select('SELECT @@' . $variable . ' AS i')[0]->i;
            break;
        } catch (\Throwable $e) {
            // try the other spelling
        }
    }
    echo "server: {$server->v}  engine: {$server->e}  isolation: {$isolation}\n\n";

    check(
        'the default storage engine is InnoDB (row locks exist at all)',
        strtolower($server->e) === 'innodb',
        "engine is {$server->e}"
    );

    /* THE TWO TABLES AS THEIR MIGRATIONS DECLARE THEM, written out rather than migrated so this
       script states its own premise and a drift is visible in one diff. `products` carries only the
       columns `transfer()` touches: the authoritative total and the tenant. */
    $a->statement('
        CREATE TABLE product_warehouse_stock (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            store_id BIGINT UNSIGNED NOT NULL,
            warehouse_id BIGINT UNSIGNED NOT NULL,
            product_id BIGINT UNSIGNED NOT NULL,
            variant_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            quantity INT UNSIGNED NOT NULL DEFAULT 0,
            created_at TIMESTAMP NULL,
            updated_at TIMESTAMP NULL,
            UNIQUE KEY product_warehouse_stock_line_unique (warehouse_id, product_id, variant_id),
            KEY product_warehouse_stock_lookup_idx (store_id, product_id, variant_id)
        ) ENGINE=InnoDB
    ');
    $a->statement('
        CREATE TABLE products (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            store_id BIGINT UNSIGNED NOT NULL,
            product_stock INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB
    ');

    $b->statement('SET SESSION innodb_lock_wait_timeout = 2');

    /* THE WHOLE FIXTURE, rebuilt before each section. `$explicit` is a map of warehouse id to the
       units it holds; the default gets no row, by design. */
    $reset = function (int $total, array $explicit) use ($a): void {
        $a->statement('DELETE FROM product_warehouse_stock');
        $a->statement('DELETE FROM products');
        $a->table('products')->insert([
            'id' => PRODUCT, 'store_id' => STORE, 'product_stock' => $total,
        ]);

        foreach ($explicit as $warehouse => $quantity) {
            $a->table('product_warehouse_stock')->insert([
                'store_id' => STORE,
                'warehouse_id' => $warehouse,
                'product_id' => PRODUCT,
                'variant_id' => 0,
                'quantity' => $quantity,
            ]);
        }
    };

    $held = function ($conn, int $warehouse) {
        return $conn->table('product_warehouse_stock')
            ->where('warehouse_id', $warehouse)
            ->where('product_id', PRODUCT)
            ->where('variant_id', 0)
            ->value('quantity');
    };

    $sumExplicit = function ($conn) {
        return (int) $conn->table('product_warehouse_stock')
            ->where('store_id', STORE)
            ->where('product_id', PRODUCT)
            ->where('variant_id', 0)
            ->sum('quantity');
    };

    /*
     * THE THREE LEGS OF `transfer()`, AS CLOSURES, SO EVERY CHECK DRIVES THE SAME SHAPE RATHER THAN
     * A PARAPHRASE OF IT. Each is a transcription of the real method, which is the one thing this
     * script cannot assert and a reader must verify: `transfer()` cannot be CALLED here, because it
     * resolves its connection through the container's default and this script needs two named ones.
     */
    $lockTotal = function ($conn) {
        return (int) $conn->table('products')
            ->where('store_id', STORE)
            ->where('id', PRODUCT)
            ->lockForUpdate()
            ->value('product_stock');
    };

    $takeFromExplicit = function ($conn, int $warehouse, int $quantity): int {
        return $conn->table('product_warehouse_stock')
            ->where('store_id', STORE)
            ->where('warehouse_id', $warehouse)
            ->where('product_id', PRODUCT)
            ->where('variant_id', 0)
            ->where('quantity', '>=', $quantity)
            ->decrement('quantity', $quantity);
    };

    $giveToExplicit = function ($conn, int $warehouse, int $quantity) use ($held): void {
        if ($held($conn, $warehouse) === null) {
            $conn->table('product_warehouse_stock')->upsert(
                [[
                    'store_id' => STORE,
                    'warehouse_id' => $warehouse,
                    'product_id' => PRODUCT,
                    'variant_id' => 0,
                    'quantity' => $quantity,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]],
                ['warehouse_id', 'product_id', 'variant_id'],
                ['quantity', 'updated_at']
            );

            return;
        }

        $conn->table('product_warehouse_stock')
            ->where('store_id', STORE)
            ->where('warehouse_id', $warehouse)
            ->where('product_id', PRODUCT)
            ->where('variant_id', 0)
            ->increment('quantity', $quantity, ['updated_at' => now()]);
    };

    // ---------------------------------------------------------------------------------------------
    echo "\nA. TWO TRANSFERS OUT OF THE SAME EXPLICIT WAREHOUSE -- the conditional decrement decides\n";
    // ---------------------------------------------------------------------------------------------
    $reset(100, [SHOP_A => 5]);

    $a->beginTransaction();
    $lockTotal($a);
    $appliedA = $takeFromExplicit($a, SHOP_A, 5);
    check('A takes all five units inside its transaction', $appliedA === 1, "affected={$appliedA}");

    $blocked = false;
    $bError = '';
    try {
        $b->beginTransaction();
        $lockTotal($b);
        $takeFromExplicit($b, SHOP_A, 5);
        $b->rollBack();
    } catch (Throwable $e) {
        $blocked = true;
        $bError = $e->getMessage();
        try {
            $b->rollBack();
        } catch (Throwable $ignored) {
            // the transaction is already gone
        }
    }

    check(
        'B BLOCKS on the row lock rather than reading around A',
        $blocked,
        'B completed while A held the row -- the lock did not hold'
    );
    note('what B saw', $blocked ? trim(substr($bError, 0, 90)) : 'no error');

    /* NOW LET A COMMIT AND B RETRY. The predicate must be re-evaluated against A's COMMITTED value,
       so B's affected-row count is 0 and B moves NOTHING. */
    $giveToExplicit($a, SHOP_B, 5);
    $a->commit();

    $appliedB = $takeFromExplicit($b, SHOP_A, 5);
    check(
        'B\'s conditional decrement affects ZERO rows once A has committed',
        $appliedB === 0,
        "affected={$appliedB} -- the predicate was evaluated against the PRE-commit value, so both "
        . 'transfers moved the same units'
    );
    check(
        'the source holds exactly zero, never a negative',
        (int) $held($a, SHOP_A) === 0,
        'source=' . var_export($held($a, SHOP_A), true)
    );
    check(
        'the explicit side sums to the five units that moved, so the derived default is unchanged',
        $sumExplicit($a) === 5,
        'sum=' . $sumExplicit($a) . ' -- a sum above 5 means units were invented at the default'
    );

    // ---------------------------------------------------------------------------------------------
    echo "\nB. TWO TRANSFERS OUT OF THE DEFAULT -- a SUM constraint, serialised by the product lock\n";
    // ---------------------------------------------------------------------------------------------
    /* The default holds `100 - 95 = 5`. Both transactions want to move 5 out of it. Exactly one may
       succeed; if both do, Sigma explicit becomes 105 against a total of 100 and the derived default
       reads MINUS FIVE. */
    $reset(100, [SHOP_A => 95]);

    $a->beginTransaction();
    $totalA = $lockTotal($a);
    $explicitA = $sumExplicit($a);
    check(
        'A reads the sum constraint as 95 + 5 <= 100, so its move is admitted',
        $explicitA + 5 <= $totalA,
        "explicit={$explicitA} total={$totalA}"
    );
    $giveToExplicit($a, SHOP_B, 5);

    $secondBlocked = false;
    try {
        $b->beginTransaction();
        $lockTotal($b);
        $b->rollBack();
    } catch (Throwable $e) {
        $secondBlocked = true;
        try {
            $b->rollBack();
        } catch (Throwable $ignored) {
            // already gone
        }
    }

    check(
        'B BLOCKS on the AUTHORITATIVE PRODUCT ROW, which is the only thing that can serialise a sum',
        $secondBlocked,
        'B read the total while A held it -- so both transactions would evaluate `Sigma + q <= total` '
        . 'against the same stale sum and both would pass'
    );

    $a->commit();

    /* B retries after the commit and must now REFUSE, because the sum it reads includes A's move. */
    $b->beginTransaction();
    $totalB = $lockTotal($b);
    $explicitB = $sumExplicit($b);
    $b->commit();

    check(
        'B now reads 100 + 5 > 100 and refuses',
        $explicitB + 5 > $totalB,
        "explicit={$explicitB} total={$totalB}"
    );
    check(
        'the explicit side never exceeds the authoritative total',
        $sumExplicit($a) <= 100,
        'sum=' . $sumExplicit($a) . ' against a total of 100 -- the derived default would be NEGATIVE, '
        . 'which INV-009 says is not available for sale and which no sale would ever debit'
    );

    // ---------------------------------------------------------------------------------------------
    echo "\nC. TWO TRANSFERS ONTO THE SAME EMPTY DESTINATION -- why the lock may not be removed\n";
    // ---------------------------------------------------------------------------------------------
    /* THE DESTINATION LEG IS A READ-THEN-WRITE: it chooses `upsert` or `increment` on a
       `value('quantity')` read. Unordered, both transactions read null, both upsert, and the
       second's `ON DUPLICATE KEY UPDATE quantity = <its own>` DISCARDS the first's units. This is
       the same shape as the `updateOrInsert()` defect the sibling script found in `allocate()`. */
    $reset(100, [SHOP_A => 20, DEFAULT_WH + 10 => 20]);
    $otherSource = DEFAULT_WH + 10;

    $a->beginTransaction();
    $lockTotal($a);
    $takeFromExplicit($a, SHOP_A, 6);
    $giveToExplicit($a, SHOP_B, 6);

    $destinationBlocked = false;
    try {
        $b->beginTransaction();
        $lockTotal($b);
        $b->rollBack();
    } catch (Throwable $e) {
        $destinationBlocked = true;
        try {
            $b->rollBack();
        } catch (Throwable $ignored) {
            // already gone
        }
    }

    check(
        'the second mover BLOCKS before it can read the destination',
        $destinationBlocked,
        'both movers would read `null` for the empty destination and both would take the upsert arm'
    );

    $a->commit();

    /* Now B proceeds in full, and the destination must hold BOTH moves. */
    $b->beginTransaction();
    $lockTotal($b);
    $takeFromExplicit($b, $otherSource, 4);
    $giveToExplicit($b, SHOP_B, 4);
    $b->commit();

    check(
        'the destination holds BOTH moves (6 + 4), not just the last one',
        (int) $held($a, SHOP_B) === 10,
        'destination=' . var_export($held($a, SHOP_B), true) . ' -- 4 means the second upsert '
        . 'replaced the first mover\'s units, which leaks them into the derived default'
    );
    check(
        'and the invariant holds: the explicit side still sums to the total it should',
        $sumExplicit($a) === 40,
        'sum=' . $sumExplicit($a) . ', expected 14 + 16 + 10'
    );

    // ---------------------------------------------------------------------------------------------
    echo "\nD. THE UNSIGNED COLUMN under production's `strict => false`\n";
    // ---------------------------------------------------------------------------------------------
    $reset(100, [SHOP_A => 3]);

    /* WITH the predicate: the engine never attempts the write at all. */
    $guarded = $takeFromExplicit($a, SHOP_A, 10);
    check(
        'the guarded decrement refuses by affecting zero rows, so the column is never asked',
        $guarded === 0 && (int) $held($a, SHOP_A) === 3,
        "affected={$guarded} quantity=" . var_export($held($a, SHOP_A), true)
    );

    /* WITHOUT it — the shape an escape from the predicate would produce. This is a MEASUREMENT of
       the engine, not of the code: it says what a future bug would cost. */
    $unguardedOutcome = 'no error';
    try {
        $a->table('product_warehouse_stock')
            ->where('warehouse_id', SHOP_A)
            ->where('product_id', PRODUCT)
            ->where('variant_id', 0)
            ->decrement('quantity', 10);
        $unguardedOutcome = 'silently stored ' . var_export($held($a, SHOP_A), true);
    } catch (Throwable $e) {
        $unguardedOutcome = 'errored: ' . trim(substr($e->getMessage(), 0, 90));
    }
    note('an UNGUARDED decrement past zero on `quantity INT UNSIGNED`', $unguardedOutcome);
    note(
        'what that means for INV-003',
        'the `quantity >= ?` predicate is the whole control; the column is not a second one'
    );

    // ---------------------------------------------------------------------------------------------
    echo "\nE. THE BOUND ON THE CLAIM -- a transfer against a concurrent `allocate()`\n";
    // ---------------------------------------------------------------------------------------------
    /* REPORTED, NEVER ASSERTED. `allocate()` reads the total and the sum WITHOUT a lock and outside
       a transaction, so there is nothing for the transfer's lock to order it against. This section
       exists so that `transfer()`'s docblock claim is bounded by a measurement: it serialises
       TRANSFERS against each other, and says so rather than implying more. */
    $reset(100, [SHOP_A => 20]);

    $staleTotal = (int) $a->table('products')->where('id', PRODUCT)->value('product_stock');
    $staleSum = $sumExplicit($a);

    /* A transfer now moves 70 out of the default onto SHOP_B, which is admitted (20 + 70 <= 100). */
    $a->beginTransaction();
    $lockTotal($a);
    $giveToExplicit($a, SHOP_B, 70);
    $a->commit();

    /* The `allocate()`-shaped caller, holding figures read BEFORE that, computes "20 + 60 <= 100"
       and writes 60 to a third warehouse. Sigma explicit becomes 150. */
    $allocations = $staleSum;
    $wouldAdmit = $allocations + 60 <= $staleTotal;
    $giveToExplicit($a, SHOP_A + 20, 60);

    note(
        'an `allocate()` holding pre-transfer figures admits its own write',
        $wouldAdmit ? 'yes (20 + 60 <= 100 against the stale sum)' : 'no'
    );
    note(
        'the resulting explicit sum against a total of 100',
        (string) $sumExplicit($a)
    );
    note(
        'the disposition',
        '`allocate()`\'s own read-then-write, pre-existing and unchanged by INV-003. Wrapping a '
        . 'merchant save-a-figure path in a new transaction is a change to an existing stock write '
        . 'and is not this lane\'s to make. `transfer()` claims only transfer-vs-transfer.'
    );

    // ---------------------------------------------------------------------------------------------
    echo "\nF. THE UNIQUE INDEX IS WHAT MAKES THE UPSERT ONE STATEMENT\n";
    // ---------------------------------------------------------------------------------------------
    $reset(100, []);
    $giveToExplicit($a, SHOP_A, 5);
    $giveToExplicit($a, SHOP_A, 5);

    check(
        'two moves onto the same place leave ONE row, not two',
        (int) $a->table('product_warehouse_stock')->where('warehouse_id', SHOP_A)->count() === 1,
        'the unique key on (warehouse_id, product_id, variant_id) did not hold'
    );
    check(
        'and that one row holds both moves',
        (int) $held($a, SHOP_A) === 10,
        'quantity=' . var_export($held($a, SHOP_A), true)
    );
} catch (Throwable $e) {
    $failures++;
    echo "  FAIL  the script itself threw: " . $e->getMessage() . "\n";
    echo "        " . $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
    try {
        DB::connection('fresh_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    } catch (Throwable $e) {
        echo "  note  the throwaway database could not be dropped: {$e->getMessage()}\n";
    }
}

echo "\n" . str_repeat('-', 78) . "\n";
echo "{$checks} checks, {$failures} failed\n";

exit($failures === 0 ? 0 : 1);
