<?php

/**
 * `INV-002` — THE RESERVATION LEDGER ON A REAL ENGINE: ITS STRUCTURE, ITS GUARD, AND THE RACE FOR
 * THE LAST UNIT.
 * =================================================================================================
 *
 * «مصدر موحد للكميات الفعلية والمحجوزة والمتاحة.» / *a single source for actual, reserved and
 * available quantities*, §04-B.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS CANNOT BE A PHPUNIT TEST, AND WHY A PHPUNIT TEST OF IT WOULD PASS FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * The suite runs on SQLite `:memory:` (`phpunit.xml`), where TWO measured facts make the money case
 * untestable:
 *
 *   1. `lockForUpdate()` COMPILES TO NOTHING on SQLite. `StockHolds::place()` serialises two holders
 *      racing the same line by locking the product row inside a transaction; on SQLite that clause
 *      is dropped silently, so a test there measures nothing about it and a version with the lock
 *      REMOVED passes identically.
 *   2. Each `:memory:` connection is a SEPARATE DATABASE, so a second process cannot see the first
 *      one's rows at all. A "concurrency" test in the suite is two PHP closures over one serialised
 *      writer -- the interleave is modelled in PHP rather than produced by an engine.
 *
 * `StockHoldLedgerTest` says so in its own header and defers the race here. This script is that
 * evidence: a real child process, a real row lock, and a real InnoDB wait.
 *
 * It also re-measures the DDL. `App\Support\Database\ProductStockHoldSchema::MEASURED` is a verbatim
 * `SHOW CREATE TABLE`, and CLAUDE.md's rule is that *the migrations are not the schema, and a
 * migration's WORDING is not its column*: the constant is only trustworthy while a run like this one
 * reproduces it byte for byte.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT EACH SECTION PROVES
 * -------------------------------------------------------------------------------------------------
 *
 *   A  the premise: InnoDB, the migration ran, the table is there
 *   B  the measured DDL is reproduced byte for byte by a fresh migration
 *   C  the guard is NOT VACUOUS -- break the table and it throws, naming what it found
 *   D  the column facts a money path depends on: UNSIGNED quantity, no ON UPDATE on a timestamp
 *   E  the unique key really refuses a second row for one justification and one line
 *   F  `up()` twice is a guarded no-op and `down()` destroys nothing
 *   G  **THE RACE.** Two holders, one unit. The second BLOCKS on the first's row lock and is then
 *      refused against the first's COMMITTED hold -- and the unguarded shape oversells on the same
 *      engine, which is what makes G evidence rather than a tautology.
 *
 * HOW TO RUN. Needs a throwaway server; creates and drops its own database, whose name carries
 * `verify`. NEVER point it at a development or production server.
 *
 *     apt-get update -qq && apt-get install -y mariadb-server && service mariadb start
 *     php tests/Support/Security/bin/verify-inv002-stock-holds-on-mysql.php
 *
 * MariaDB's `root` authenticates by UNIX SOCKET, so PDO over 127.0.0.1 answers *"Access denied for
 * user 'root'@'localhost'"* -- which reads like a permissions problem and is not. The socket is
 * auto-detected; `--socket=` forces TCP.
 *
 * EXIT 0 all passed | 1 a check failed | 2 could not inspect | 3 a premise did not hold
 */

$root = dirname(__DIR__, 4);

/* ============================================================================== the child process
 *
 * One racer. It boots the application against the throwaway database, signals that it is about to
 * ask for a hold, and then calls the REAL service -- not a paraphrase of its SQL, because what is
 * under test is `StockHolds::place()`'s own transaction and lock.
 */
if (in_array('--child', $argv, true)) {
    require $root . '/vendor/autoload.php';

    foreach (json_decode((string) getenv('INV002_ENV'), true) ?: [] as $k => $v) {
        putenv("{$k}={$v}");
        $_ENV[$k] = $v;
        $_SERVER[$k] = $v;
    }

    $app = require $root . '/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    $sem = (string) getenv('INV002_SEM');

    /* A SHORT LOCK-WAIT TIMEOUT, so a child that blocks for ever reports instead of hanging the
       roster. 10s is well above the parent's deliberate 2s hold and well below any CI budget. */
    Illuminate\Support\Facades\DB::statement('SET SESSION innodb_lock_wait_timeout = 10');

    touch($sem . '.child-ready');

    $began = microtime(true);

    $outcome = App\Services\StockHolds::place([
        'store_id' => (int) getenv('INV002_STORE'),
        'product_id' => (int) getenv('INV002_PRODUCT'),
        'quantity' => (int) getenv('INV002_QUANTITY'),
        'holder_type' => App\Services\StockHolds::HOLDER_MERCHANT_COMMITMENT,
        'holder_id' => (string) getenv('INV002_HOLDER'),
        'expires_at' => date('Y-m-d', strtotime('+5 days')),
    ]);

    file_put_contents($sem . '.child-result', json_encode([
        'outcome' => $outcome,
        'waited' => round(microtime(true) - $began, 3),
    ]));

    exit(0);
}

/* =========================================================================== the parent process */

require $root . '/vendor/autoload.php';

$opt = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => '', 'socket' => null];

foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $arg, $m) && array_key_exists($m[1], $opt)) {
        // `--socket=` with nothing after it means TCP; the sentinel for absent is null. Four
        // sibling harnesses record what an empty string does to PDO here ([2002] no handler).
        $opt[$m[1]] = ($m[1] === 'socket' && $m[2] === '') ? null : $m[2];
        continue;
    }
    fwrite(STDERR, "usage: php " . basename(__FILE__) . " [--socket=|--host= --port=] [--user=] [--pass=]\n");
    exit(2);
}

if ($opt['socket'] === null) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock'] as $c) {
        if (file_exists($c)) {
            $opt['socket'] = $c;
            echo "  using the unix socket at {$c}\n";
            break;
        }
    }
}

$database = 'inv002_holds_verify_' . getmypid();

if (! preg_match('/verify/i', $database)) {
    fwrite(STDERR, "Refusing a database name that does not say it is throwaway: {$database}\n");
    exit(2);
}

$checks = 0;
$failures = 0;
$inconclusive = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    echo $ok ? "  ok    {$what}\n" : "  FAIL  {$what}" . ($detail !== '' ? "\n          -- {$detail}" : '') . "\n";
    if (! $ok) {
        $failures++;
    }
}

function premise(string $what, bool $ok, string $detail = ''): void
{
    global $inconclusive;
    if ($ok) {
        echo "  ok    premise: {$what}\n";

        return;
    }
    echo "  INCONCLUSIVE  premise failed: {$what}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
    $inconclusive++;
}

echo "INV-002 -- the reservation ledger on a real engine\n";
echo str_repeat('-', 78) . "\n";

try {
    $dsn = $opt['socket'] !== null
        ? "mysql:unix_socket={$opt['socket']}"
        : "mysql:host={$opt['host']};port={$opt['port']}";
    $server = new PDO($dsn, $opt['user'], $opt['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Throwable $e) {
    fwrite(STDERR, "No MySQL/MariaDB server reachable: {$e->getMessage()}\n");
    exit(2);
}

$server->exec("DROP DATABASE IF EXISTS `{$database}`");
$server->exec("CREATE DATABASE `{$database}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$env = [
    'DB_CONNECTION' => 'mysql',
    'DB_HOST' => $opt['host'],
    'DB_PORT' => $opt['port'],
    'DB_SOCKET' => $opt['socket'] ?: '',
    'DB_DATABASE' => $database,
    'DB_USERNAME' => $opt['user'],
    'DB_PASSWORD' => $opt['pass'],
    'CACHE_STORE' => 'database',
    'DB_CACHE_TABLE' => 'cache',
    'APP_ENV' => 'testing',
];

$sem = sys_get_temp_dir() . '/inv002-holds-' . getmypid();

$pairs = [];
foreach ($env as $k => $v) {
    $pairs[] = escapeshellarg("{$k}={$v}");
}

echo "  migrating {$database}\n";

/* `env` is required: a shell treats a QUOTED `VAR=value` as a command name. Four sibling harnesses
   record the same trap. */
exec('cd ' . escapeshellarg($root) . ' && env ' . implode(' ', $pairs)
    . ' php artisan migrate --force --no-interaction 2>&1', $out, $code);

if ($code !== 0) {
    fwrite(STDERR, implode("\n", array_slice($out, -14)) . "\n");
    fwrite(STDERR, "migrate failed\n");
    $server->exec("DROP DATABASE IF EXISTS `{$database}`");
    exit(2);
}

foreach ($env as $k => $v) {
    putenv("{$k}={$v}");
    $_ENV[$k] = $v;
    $_SERVER[$k] = $v;
}

$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\StockHolds;
use App\Support\Database\MeasuredTableGuard;
use App\Support\Database\ProductStockHoldSchema;
use Illuminate\Support\Facades\DB;

$table = ProductStockHoldSchema::TABLE;

try {
    // ─────────────────────────────────────────────────────────────────────────── A. THE PREMISE
    echo "\nA. THE PREMISE\n";

    $engine = $server->query('SELECT @@default_storage_engine AS e')->fetch(PDO::FETCH_OBJ)->e;
    premise('the default storage engine is InnoDB (row locks and transactions exist at all)',
        strtolower((string) $engine) === 'innodb', "engine is {$engine}");

    $version = $server->query('SELECT VERSION() AS v')->fetch(PDO::FETCH_OBJ)->v;
    echo "  server: {$version}\n";

    premise("the migration created `{$table}`", DB::getSchemaBuilder()->hasTable($table));
    premise('the ledger reports itself available on this connection', StockHolds::available());

    // ─────────────────────────────────────────────────────────── B. THE MEASURED DDL, BYTE FOR BYTE
    echo "\nB. THE MEASURED DDL IS REPRODUCED BYTE FOR BYTE\n";

    $live = (array) DB::select("SHOW CREATE TABLE `{$table}`")[0];
    $liveDdl = trim((string) array_values($live)[1]);
    /*
     * FOUR CHECKS IN THIS FILE WERE VACUOUS UNTIL 2026-12-06, AND THE SHAPE IS WORTH READING
     * BEFORE THE FIX IS COPIED.
     *
     * `MeasuredTableGuard::differences()` takes `($table, $measured, $connection)`. This file
     * called it `(ProductStockHoldSchema::MEASURED, $liveDdl)`, i.e. it passed the whole
     * `CREATE TABLE` text where the TABLE NAME goes. `Schema::hasTable('CREATE TABLE
     * `product_stock_holds` (...)')` is false, so the guard returned `[]` with the note *"the
     * table does not exist, so there was nothing to compare"* -- and `[] === []` PASSED. Two
     * checks here and two in section C reported a verified structure while comparing nothing.
     * `expectedDdl($measured, $connection)` had the live DDL in the CONNECTION slot, which made
     * `config('database.connections.CREATE TABLE ...')` empty and fell back to the hardcoded
     * `utf8mb4`/`utf8mb4_unicode_ci` defaults: RIGHT FOR THE WRONG REASON on this container and
     * wrong on any deployer that sets `DB_CHARSET` -- the exact thing that method exists to avoid.
     *
     * The calls now go through the schema class, which supplies the table name itself and cannot
     * be passed in the wrong order. **AND THE NON-VACUITY IS NOW ASSERTED RATHER THAN ARGUED:**
     * every call below is followed by a check that the guard's own note does NOT say the table was
     * absent, which is the one reading that makes `[]` meaningless. Found while writing the
     * sibling `INV-003` harness, by reading this file rather than by a failure -- a check that
     * cannot fail reports success for ever.
     */
    $expected = trim(ProductStockHoldSchema::expectedDdl());

    check('SHOW CREATE TABLE matches ProductStockHoldSchema::MEASURED exactly',
        $liveDdl === $expected,
        $liveDdl === $expected ? '' : "live:\n{$liveDdl}\n\nexpected:\n{$expected}");

    $differences = ProductStockHoldSchema::differences();

    check('the guard agrees, and names no difference',
        $differences === [], implode(' | ', $differences));

    check('and it COMPARED something -- the note does not say the table was absent',
        ! in_array('the table does not exist, so there was nothing to compare: the caller '
            . 'is about to create it', MeasuredTableGuard::notes(), true),
        implode(' | ', MeasuredTableGuard::notes()));

    // ──────────────────────────────────────────────────────────── C. THE GUARD IS NOT VACUOUS
    echo "\nC. THE GUARD IS NOT VACUOUS -- a broken table makes it throw, naming what it found\n";

    $server->exec("USE `{$database}`");
    $server->exec("ALTER TABLE `{$table}` DROP INDEX `product_stock_holds_holder_line_unique`");

    $threw = '';
    try {
        ProductStockHoldSchema::assertCompatible();
    } catch (Throwable $e) {
        $threw = $e->getMessage();
    }

    check('dropping the unique key makes assertCompatible() THROW rather than pass',
        $threw !== '', 'the guard accepted a table with no unique key at all');
    check('and the refusal names the key by name',
        str_contains($threw, 'product_stock_holds_holder_line_unique'),
        substr($threw, 0, 300));
    check('and it names what a human must reconcile',
        str_contains($threw, 'held quantity') || str_contains($threw, 'MISSING UNIQUE KEY'),
        substr($threw, 0, 300));

    $server->exec("ALTER TABLE `{$table}` ADD UNIQUE KEY `product_stock_holds_holder_line_unique` "
        . '(`store_id`,`holder_type`,`holder_id`,`line_key`)');

    $repairedDifferences = ProductStockHoldSchema::differences();

    check('the table is restored, so the sections below measure the real structure',
        $repairedDifferences === [], implode(' | ', $repairedDifferences));

    check('and that reading compared something too -- see the note in section B for why this '
        . 'second check exists at all',
        ! in_array('the table does not exist, so there was nothing to compare: the caller '
            . 'is about to create it', MeasuredTableGuard::notes(), true),
        implode(' | ', MeasuredTableGuard::notes()));

    // ─────────────────────────────────────────────── D. THE COLUMN FACTS A MONEY PATH DEPENDS ON
    echo "\nD. THE COLUMN FACTS A MONEY PATH DEPENDS ON\n";

    $columns = [];
    foreach ($server->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_OBJ) as $c) {
        $columns[$c->Field] = $c;
    }

    check('`quantity` is UNSIGNED, so no row can carry a negative held figure',
        str_contains(strtolower((string) ($columns['quantity']->Type ?? '')), 'unsigned'),
        'type is ' . ($columns['quantity']->Type ?? 'MISSING'));

    /*
     * AN `ON UPDATE CURRENT_TIMESTAMP` ON `expires_at` WOULD SILENTLY EXTEND EVERY HOLD that any
     * write touched -- a merchant editing a note would push the expiry forward, and expiry-on-read
     * is the ONLY thing that collects a hold whose justification has vanished. MySQL adds that
     * attribute by itself to the FIRST timestamp column of a table under some configurations, which
     * is exactly why it is measured rather than assumed.
     */
    foreach (['expires_at', 'released_at', 'created_at', 'updated_at'] as $stamp) {
        check("`{$stamp}` carries no ON UPDATE attribute",
            stripos((string) ($columns[$stamp]->Extra ?? ''), 'on update') === false,
            'Extra is ' . ($columns[$stamp]->Extra ?? 'MISSING'));
    }

    // ───────────────────────────────────────────────────────────────────── E. THE UNIQUE KEY BITES
    echo "\nE. ONE JUSTIFICATION HOLDS ONE LINE ONCE\n";

    $storeId = 7701;
    $productId = (int) DB::table('products')->insertGetId([
        'name' => 'INV-002 race product',
        'slug' => 'inv-002-race-product',
        'price' => 10,
        'track_stock' => 1,
        'product_stock' => 1,
        'stock_order_status' => 'not_allow',
        'store_id' => $storeId,
        'created_by' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $rawHold = function (string $holder, int $quantity) use ($table, $storeId, $productId) {
        DB::table($table)->insert([
            'store_id' => $storeId,
            'product_id' => $productId,
            'variant_id' => null,
            'line_key' => StockHolds::lineKey($productId),
            'quantity' => $quantity,
            'holder_type' => StockHolds::HOLDER_MERCHANT_COMMITMENT,
            'holder_id' => $holder,
            'expires_at' => now()->addDays(5),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    };

    $rawHold('duplicate-probe', 1);

    $duplicate = '';
    try {
        $rawHold('duplicate-probe', 1);
    } catch (Throwable $e) {
        $duplicate = $e->getMessage();
    }

    check('a second row for the same store, holder and line is REFUSED by the engine (1062)',
        str_contains($duplicate, '1062') || stripos($duplicate, 'duplicate') !== false,
        $duplicate === '' ? 'the insert was accepted, so one justification can double its own hold'
            : substr($duplicate, 0, 160));

    DB::table($table)->delete();

    // ──────────────────────────────────────────────────── F. THE MIGRATION IS IDEMPOTENT AND SAFE
    echo "\nF. up() TWICE IS A GUARDED NO-OP, AND down() DESTROYS NOTHING\n";

    $rawHold('idempotence-probe', 1);

    $migration = require $root . '/database/migrations/2026_12_06_000100_create_product_stock_holds_table.php';

    $reran = '';
    try {
        $migration->up();
    } catch (Throwable $e) {
        $reran = $e->getMessage();
    }

    check('running up() against the existing table throws nothing', $reran === '', substr($reran, 0, 200));
    check('and changes no row', (int) DB::table($table)->count() === 1,
        'rows: ' . DB::table($table)->count());

    $migration->down();

    check('down() is a documented NO-OP: the table and its row survive',
        DB::getSchemaBuilder()->hasTable($table) && (int) DB::table($table)->count() === 1,
        'a rollback destroyed merchant commitments nothing can reconstruct');

    DB::table($table)->delete();

    // ────────────────────────────────────────────────────────────────────────────── G. THE RACE
    echo "\nG. THE RACE -- two holders, one unit\n";

    /*
     * G1: THE UNGUARDED SHAPE OVERSELLS ON THIS ENGINE. Two readers compute the headroom before
     * either writes, and both write. This is the defect `place()`'s transaction and row lock exist
     * to close, driven here so that G2 is a contrast rather than an assertion.
     */
    $headroomA = (int) DB::table($table)->where('store_id', $storeId)->sum('quantity');
    $headroomB = (int) DB::table($table)->where('store_id', $storeId)->sum('quantity');
    $rawHold('unguarded-a', 1);
    $rawHold('unguarded-b', 1);
    $oversold = (int) DB::table($table)->where('store_id', $storeId)->sum('quantity');

    check('the unguarded read-then-write holds 2 units of a 1-unit product',
        $headroomA === 0 && $headroomB === 0 && $oversold === 2,
        "readA={$headroomA} readB={$headroomB} total={$oversold}");

    DB::table($table)->delete();

    /*
     * G2: THE SERVICE. The parent holds the product row inside a transaction -- exactly what
     * `StockHolds::place()` does via `lockedTarget()` -- and inserts its own hold. The child then
     * calls the REAL service for the same line. It must BLOCK, and once the parent commits it must
     * be refused against the parent's committed hold.
     */
    @array_map('unlink', glob($sem . '.*') ?: []);

    $childEnv = $env;
    $cmd = 'cd ' . escapeshellarg($root) . ' && env '
        . escapeshellarg('INV002_ENV=' . json_encode($childEnv)) . ' '
        . escapeshellarg('INV002_SEM=' . $sem) . ' '
        . escapeshellarg('INV002_STORE=' . $storeId) . ' '
        . escapeshellarg('INV002_PRODUCT=' . $productId) . ' '
        . escapeshellarg('INV002_QUANTITY=1') . ' '
        . escapeshellarg('INV002_HOLDER=racer-child') . ' '
        . 'php ' . escapeshellarg(__FILE__) . ' --child > ' . escapeshellarg($sem . '.child-log') . ' 2>&1 &';

    DB::beginTransaction();

    // The same lock the service takes, on the same row, in the same transaction shape.
    DB::table('products')->where('id', $productId)->lockForUpdate()->first();
    $rawHold('racer-parent', 1);

    proc_close(proc_open($cmd, [], $pipes));

    // Wait for the child to have BOOTED and signalled, so the hold below is a real wait on the lock
    // rather than an artefact of the parent committing before the child ever started. A sleep in
    // place of this handshake is what made a sibling harness flaky (GAP-295).
    $waited = 0;
    while (! file_exists($sem . '.child-ready') && $waited < 60_000_000) {
        usleep(20000);
        clearstatcache(true, $sem . '.child-ready');
        $waited += 20000;
    }

    premise('the child booted and signalled before the parent committed',
        file_exists($sem . '.child-ready'), 'the child never signalled within 60s');

    // The child is now inside place(); hold the row for two seconds so a non-blocking
    // implementation would have time to finish and be visible as such.
    $heldFor = 2.0;
    usleep((int) ($heldFor * 1_000_000));

    $resultBeforeCommit = file_exists($sem . '.child-result');
    check('the child has NOT answered while the parent holds the row lock',
        ! $resultBeforeCommit,
        'it answered without waiting, so the row lock is not serialising two holders');

    DB::commit();

    $waited = 0;
    while (! file_exists($sem . '.child-result') && $waited < 60_000_000) {
        usleep(20000);
        clearstatcache(true, $sem . '.child-result');
        $waited += 20000;
    }

    $childResult = file_exists($sem . '.child-result')
        ? json_decode((string) file_get_contents($sem . '.child-result'), true)
        : null;

    premise('the child answered after the commit', is_array($childResult),
        'child log: ' . substr((string) @file_get_contents($sem . '.child-log'), -400));

    if (is_array($childResult)) {
        check('the child was REFUSED with NOT_ENOUGH_AVAILABLE, not given the same unit',
            $childResult['outcome'] === StockHolds::NOT_ENOUGH_AVAILABLE,
            'outcome was ' . var_export($childResult['outcome'], true));

        check('and it got there by WAITING on the lock rather than reading around it',
            (float) $childResult['waited'] >= $heldFor * 0.75,
            'it waited ' . $childResult['waited'] . 's while the parent held the row for ' . $heldFor . 's');
    }

    $total = (int) DB::table($table)->where('store_id', $storeId)->sum('quantity');
    check('exactly ONE unit of the one-unit product is held',
        $total === 1, "total held = {$total}");

    check('and the stock column itself never moved -- a hold is not a stock movement',
        (int) DB::table('products')->where('id', $productId)->value('product_stock') === 1,
        'product_stock = ' . DB::table('products')->where('id', $productId)->value('product_stock'));

    /*
     * G3: THE POSITIVE CONTROL. With two units, both racers must succeed -- otherwise a
     * too-tight implementation that refused every second holder would pass G2 and quietly make the
     * feature useless.
     */
    DB::table($table)->delete();
    DB::table('products')->where('id', $productId)->update(['product_stock' => 2]);

    @array_map('unlink', glob($sem . '.*') ?: []);

    $first = StockHolds::place([
        'store_id' => $storeId,
        'product_id' => $productId,
        'quantity' => 1,
        'holder_type' => StockHolds::HOLDER_MERCHANT_COMMITMENT,
        'holder_id' => 'control-parent',
        'expires_at' => date('Y-m-d', strtotime('+5 days')),
    ]);

    proc_close(proc_open(str_replace('INV002_HOLDER=racer-child', 'INV002_HOLDER=control-child', $cmd), [], $pipes));

    $waited = 0;
    while (! file_exists($sem . '.child-result') && $waited < 60_000_000) {
        usleep(20000);
        clearstatcache(true, $sem . '.child-result');
        $waited += 20000;
    }

    $control = file_exists($sem . '.child-result')
        ? json_decode((string) file_get_contents($sem . '.child-result'), true)
        : null;

    check('with two units, BOTH holders succeed',
        $first === '' && is_array($control) && $control['outcome'] === '',
        'parent=' . var_export($first, true) . ' child=' . var_export($control['outcome'] ?? null, true));

    check('and the two units are held once each',
        (int) DB::table($table)->where('store_id', $storeId)->sum('quantity') === 2,
        'total held = ' . DB::table($table)->where('store_id', $storeId)->sum('quantity'));

} catch (Throwable $e) {
    $failures++;
    fwrite(STDERR, "\nUNEXPECTED: {$e->getMessage()}\n" . $e->getTraceAsString() . "\n");
} finally {
    try {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    } catch (Throwable $x) {
        // the database is dropped next
    }

    @array_map('unlink', glob($sem . '.*') ?: []);

    try {
        $server->exec("DROP DATABASE IF EXISTS `{$database}`");
        echo "\n  dropped the throwaway database `{$database}`\n";
    } catch (Throwable $x) {
        fwrite(STDERR, "could not drop `{$database}`: {$x->getMessage()}\n");
    }
}

echo str_repeat('-', 78) . "\n";
echo "{$checks} checks, {$failures} failure(s)"
    . ($inconclusive > 0 ? ", {$inconclusive} premise(s) did not hold" : '') . "\n";

exit($failures > 0 ? 1 : ($inconclusive > 0 ? 3 : 0));
