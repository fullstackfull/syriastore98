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
 *   G  **THE RACE FOR A HOLD.** Two holders, one unit. The second BLOCKS on the first's row lock and
 *      is then refused against the first's COMMITTED hold -- and the unguarded shape oversells on
 *      the same engine, which is what makes G evidence rather than a tautology.
 *   H  **THE BINDING RACE: A SALE AGAINST A HOLD COMMITTED WHILE THE SALE WAS IN FLIGHT.** Three
 *      arms, and two of them are CONTROLS THAT STAY. The coordinator's instruction of 2026-12-06 is
 *      the reason this section is shaped as a contrast rather than as one assertion:
 *
 *        *"A row lock with a consistent read behind it is WORSE than no lock."*
 *
 *      Measured on this project's own MariaDB 10.11.14 on a coupon cap of the same shape: the
 *      unguarded path allowed 5 redemptions of a configured 1, NO transaction at all allowed 3, and
 *      the version that took the row lock and then counted with a plain `SELECT COUNT(*)` allowed
 *      **8 of 8** -- the guard with the lock in it was the worst of the three. InnoDB's default
 *      REPEATABLE READ answers a plain read from the snapshot pinned by the transaction's FIRST
 *      consistent read, and that read belongs to the CALLER, not to the guard. So H2 drives that
 *      shape deliberately and asserts that it still sells a promised unit; it is a PERMANENT
 *      CONTROL and not a step to delete once H3 passes. H2b then shows the actual remedy -- make
 *      every read the decision rests on a LOCKING read -- and H3 drives what the product ships: the
 *      predicate inside the conditional `UPDATE`, whose reads are CURRENT reads by definition, so no
 *      caller's snapshot can stale it and no lock is taken at all.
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

/* ======================================================================== the SALE child process
 *
 * One shopper, in one of four shapes. It is a SEPARATE child from the holding racer above because
 * what is under test here is not `place()` but the SALE GATE: whether a hold committed by somebody
 * else while this shopper's transaction was already open can stop this shopper buying the unit.
 *
 * THE FIRST STATEMENT AFTER `beginTransaction()` IS THE POINT OF THE WHOLE SECTION. It is a plain
 * read of the product row, which is what pins this transaction's REPEATABLE READ snapshot -- and it
 * is a read a real caller makes: `PaymentController`'s writers load the product before they
 * decrement it, and several of them do so inside a transaction. Every arm below shares that read,
 * so the only difference between them is HOW THE DECISION IS MADE, which is what the measurement
 * must isolate.
 */
if (in_array('--sale-child', $argv, true)) {
    require $root . '/vendor/autoload.php';

    foreach (json_decode((string) getenv('INV002_ENV'), true) ?: [] as $k => $v) {
        putenv("{$k}={$v}");
        $_ENV[$k] = $v;
        $_SERVER[$k] = $v;
    }

    $app = require $root . '/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    $sem = (string) getenv('INV002_SEM');
    $arm = (string) getenv('INV002_ARM');
    $tag = (string) getenv('INV002_TAG');
    $store = (int) getenv('INV002_STORE');
    $product = (int) getenv('INV002_PRODUCT');
    $table = 'product_stock_holds';

    Illuminate\Support\Facades\DB::statement('SET SESSION innodb_lock_wait_timeout = 10');

    $sold = false;
    $reason = '';
    $sawHeld = null;

    Illuminate\Support\Facades\DB::beginTransaction();

    /* THE CALLER'S OWN READ, AND THE SNAPSHOT IT PINS. Named here because the hazard is invisible
       otherwise: nothing in the guard below can undo the isolation level this statement fixed. */
    $pinnedStock = (int) Illuminate\Support\Facades\DB::table('products')
        ->where('id', $product)->value('product_stock');

    touch($sem . '.sale-ready-' . $tag);

    /* The hold is committed by the PARENT while we sit here, which is the interleave the whole
       section exists to produce: a promise that did not exist when this transaction began. */
    $waited = 0;
    while (! file_exists($sem . '.hold-committed') && $waited < 60_000_000) {
        usleep(20000);
        clearstatcache(true, $sem . '.hold-committed');
        $waited += 20000;
    }

    $lineKey = App\Services\StockHolds::lineKey($product, App\Services\StockHolds::NO_VARIANT);

    if ($arm === 'plain') {
        /* THE GATE AS IT SHIPPED BEFORE 2026-12-06: stock only, no notion of a promise. The
           control that says what the ledger did NOT prevent. */
        $sold = Illuminate\Support\Facades\DB::table('products')
            ->where('id', $product)
            ->where('product_stock', '>=', 1)
            ->update(['product_stock' => Illuminate\Support\Facades\DB::raw('product_stock - 1')]) === 1;
    } elseif ($arm === 'half-locked' || $arm === 'hold-locked') {
        /* THE READ-THEN-COMPARE GUARD. The row lock is taken on `products` -- the row everybody
           agrees on, which is exactly the reasoning that makes this shape look safe -- and then the
           figure the decision rests on is counted from ANOTHER table. In `half-locked` that count is
           a PLAIN read, so it is answered from the snapshot pinned above and cannot see the hold the
           parent has already committed. In `hold-locked` the same count is a LOCKING read, which is
           a CURRENT read and therefore sees it. One word apart; opposite outcomes. */
        Illuminate\Support\Facades\DB::table('products')->where('id', $product)->lockForUpdate()->first();

        $heldQuery = Illuminate\Support\Facades\DB::table($table)
            ->where('store_id', $store)
            ->where('line_key', $lineKey)
            ->whereNull('released_at')
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now()->toDateTimeString());

        if ($arm === 'hold-locked') {
            $heldQuery->lockForUpdate();
        }

        $sawHeld = (int) $heldQuery->sum('quantity');

        if ($pinnedStock - $sawHeld >= 1) {
            $sold = Illuminate\Support\Facades\DB::table('products')
                ->where('id', $product)
                ->where('product_stock', '>=', 1)
                ->update(['product_stock' => Illuminate\Support\Facades\DB::raw('product_stock - 1')]) === 1;
        } else {
            $reason = 'guard_refused';
        }
    } else {
        /* WHAT THE PRODUCT SHIPS. One statement, the predicate inside it, no lock and no second
           read -- inside the caller's stale-snapshot transaction, which is the whole point. */
        $result = app(App\Services\ProductStockService::class)->decrementProductStock(
            App\Models\Product::withoutGlobalScopes()->find($product),
            1,
            false,
            false,
            ['store_id' => $store, 'reason' => App\Services\StockMovement::REASON_ORDER_PLACE]
        );

        $sold = (bool) $result['applied'];
        $reason = (string) $result['reason'];
    }

    Illuminate\Support\Facades\DB::commit();

    file_put_contents($sem . '.sale-result-' . $tag, json_encode([
        'arm' => $arm,
        'sold' => $sold,
        'reason' => $reason,
        'saw_held' => $sawHeld,
        'pinned_stock' => $pinnedStock,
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

use App\Services\ProductStockService;
use App\Services\StockHolds;
use App\Services\StockMovement;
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

    // ───────────────────────────────── H. THE BINDING RACE -- a sale against a hold it did not see
    echo "\nH. THE BINDING RACE -- a sale, and a promise committed while it was in flight\n";

    /*
     * ONE INTERLEAVE, FOUR GUARDS, AND THE TWO BROKEN ONES STAY.
     *
     * The shopper's transaction opens and reads the product -- which PINS its REPEATABLE READ
     * snapshot -- and only THEN does a merchant promise every unit. So at the moment of the
     * decision the promise is COMMITTED in the engine and ABSENT from the shopper's snapshot. That
     * is not a contrived ordering: it is the ordering of every checkout that loads a basket before
     * it decrements it, which is all of them.
     *
     * `$runSale` starts one shopper in that shape and returns what it decided.
     */
    $runSale = function (string $arm, string $tag, int $stock) use ($root, $env, $sem, $storeId, $productId, $table) {
        @array_map('unlink', glob($sem . '.sale-*') ?: []);
        @unlink($sem . '.hold-committed');

        DB::table($table)->delete();
        DB::table('products')->where('id', $productId)->update(['product_stock' => $stock]);

        $cmd = 'cd ' . escapeshellarg($root) . ' && env '
            . escapeshellarg('INV002_ENV=' . json_encode($env)) . ' '
            . escapeshellarg('INV002_SEM=' . $sem) . ' '
            . escapeshellarg('INV002_STORE=' . $storeId) . ' '
            . escapeshellarg('INV002_PRODUCT=' . $productId) . ' '
            . escapeshellarg('INV002_ARM=' . $arm) . ' '
            . escapeshellarg('INV002_TAG=' . $tag) . ' '
            . 'php ' . escapeshellarg(__FILE__) . ' --sale-child > '
            . escapeshellarg($sem . '.sale-log-' . $tag) . ' 2>&1 &';

        proc_close(proc_open($cmd, [], $pipes));

        /* WAIT FOR THE SHOPPER'S SNAPSHOT TO BE PINNED. A sleep here instead of the handshake is
           what made a sibling harness flaky (GAP-295), and it would also destroy the measurement:
           a hold committed BEFORE the shopper's first read is visible to the shopper, so every arm
           would refuse and the section would read as four passes proving nothing. */
        $waited = 0;
        while (! file_exists($sem . '.sale-ready-' . $tag) && $waited < 60_000_000) {
            usleep(20000);
            clearstatcache(true, $sem . '.sale-ready-' . $tag);
            $waited += 20000;
        }

        premise('the shopper pinned its snapshot before the promise was made [' . $arm . ']',
            file_exists($sem . '.sale-ready-' . $tag),
            'the sale child never signalled within 60s; log: '
            . substr((string) @file_get_contents($sem . '.sale-log-' . $tag), -400));

        /* THE PROMISE, COMMITTED NOW -- through the real service, so this is a hold the product
           would really have placed and not a row shaped like one. */
        $placed = StockHolds::place([
            'store_id' => $storeId,
            'product_id' => $productId,
            'quantity' => $stock,
            'holder_type' => StockHolds::HOLDER_ORDER_FULFILMENT,
            'holder_id' => 'promise-' . $tag,
            'expires_at' => date('Y-m-d', strtotime('+5 days')),
        ]);

        premise('the promise was placed for every unit [' . $arm . ']', $placed === '',
            'place() answered ' . var_export($placed, true));

        touch($sem . '.hold-committed');

        $waited = 0;
        while (! file_exists($sem . '.sale-result-' . $tag) && $waited < 60_000_000) {
            usleep(20000);
            clearstatcache(true, $sem . '.sale-result-' . $tag);
            $waited += 20000;
        }

        $out = file_exists($sem . '.sale-result-' . $tag)
            ? json_decode((string) file_get_contents($sem . '.sale-result-' . $tag), true)
            : null;

        premise('the shopper answered [' . $arm . ']', is_array($out),
            'log: ' . substr((string) @file_get_contents($sem . '.sale-log-' . $tag), -600));

        $out['stock_after'] = (int) DB::table('products')->where('id', $productId)->value('product_stock');

        return $out;
    };

    /*
     * H1: THE CONTROL -- THE GATE AS IT SHIPPED. Stock only, no notion of a promise. It sells the
     * promised unit, which is the defect the ruling of 2026-12-06 ordered closed and the reason the
     * ledger alone was *"a reporting feature wearing a reservation's name"*.
     */
    $h1 = $runSale('plain', 'plain', 2);

    check('H1 CONTROL: the pre-ledger gate sells a unit that is promised to somebody else',
        ($h1['sold'] ?? null) === true && ($h1['stock_after'] ?? null) === 1,
        'sold=' . var_export($h1['sold'] ?? null, true) . ' stock_after=' . var_export($h1['stock_after'] ?? null, true)
        . ' -- if this ever refuses, the gate has acquired a hold predicate somewhere else and H3 is '
        . 'no longer measuring what it claims');

    /*
     * H2: THE PERMANENT CONTROL, AND THE REASON THE PREDICATE IS NOT WRITTEN THIS WAY.
     *
     * The guard takes a row lock on `products` and then counts the holds with a PLAIN read. It looks
     * stronger than H1 -- it locks, and it subtracts -- and it is NOT: the count is answered from
     * the snapshot the shopper's own first read pinned, so the committed promise is invisible and
     * the unit is sold anyway. The lock serialises the wrong rows.
     *
     * **THIS CHECK ASSERTS THE BROKEN OUTCOME ON PURPOSE AND MUST NOT BE DELETED WHEN H3 PASSES.**
     * It is the evidence for a design decision -- *why no lock and why the predicate is inside the
     * write* -- and a design decision whose counter-example is not executed decays into a belief.
     * If this arm ever REFUSES, the engine's isolation default or Laravel's locking read has
     * changed, and the comparison H3 rests on needs re-reading rather than this line adjusting.
     */
    $h2 = $runSale('half-locked', 'halflocked', 2);

    check('H2 PERMANENT CONTROL: lock the product row, then count the holds with a PLAIN read -- '
        . 'and the promised unit is STILL sold',
        ($h2['sold'] ?? null) === true && ($h2['saw_held'] ?? null) === 0,
        'sold=' . var_export($h2['sold'] ?? null, true)
        . ' the guard counted ' . var_export($h2['saw_held'] ?? null, true) . ' held units while the '
        . 'engine held 2 -- a figure read from the caller\'s pinned snapshot. A FAILURE here means '
        . 'the premise of the design decision changed; re-read it, do not re-point this check');

    /*
     * H2b: THE REMEDY THAT IS NOT REORDERING. One word -- `lockForUpdate()` on the HOLD rows, the
     * rows the decision is actually counting -- and the same guard refuses correctly. This is the
     * coordinator's own test applied to our code: *if any count your binding compares against is a
     * plain read inside that transaction, it is the bad shape; if they are all locking reads, you
     * are safe regardless of what the caller read first.*
     */
    $h2b = $runSale('hold-locked', 'holdlocked', 2);

    check('H2b: the same guard with a LOCKING read on the rows it counts refuses the sale',
        ($h2b['sold'] ?? null) === false && ($h2b['saw_held'] ?? null) === 2,
        'sold=' . var_export($h2b['sold'] ?? null, true)
        . ' saw_held=' . var_export($h2b['saw_held'] ?? null, true));

    check('H2b: and the stock column is untouched by the refused sale',
        ($h2b['stock_after'] ?? null) === 2,
        'stock_after=' . var_export($h2b['stock_after'] ?? null, true));

    /*
     * H3: WHAT THE PRODUCT SHIPS. `ProductStockService`'s conditional `UPDATE` with
     * `StockHolds::applyBindingTo()`'s correlated subquery inside it. A DML statement's reads are
     * CURRENT reads in InnoDB whatever the transaction's isolation level, so the committed promise
     * is seen -- from inside the very transaction whose snapshot predates it. No lock is taken, no
     * second read is made, and there is nothing for a caller's earlier read to stale.
     */
    $h3 = $runSale('service', 'service', 2);

    check('H3 SHIPPED: the sale gate refuses the promised unit from inside a stale-snapshot '
        . 'transaction, with no lock taken',
        ($h3['sold'] ?? null) === false,
        'sold=' . var_export($h3['sold'] ?? null, true) . ' reason=' . var_export($h3['reason'] ?? null, true));

    check('H3: and it says WHICH refusal it is, so the shopper is not told the shelf is empty',
        ($h3['reason'] ?? null) === ProductStockService::HELD_FOR_OTHERS,
        'reason=' . var_export($h3['reason'] ?? null, true));

    check('H3: and not one unit moved',
        ($h3['stock_after'] ?? null) === 2,
        'stock_after=' . var_export($h3['stock_after'] ?? null, true));

    /*
     * H4: THE POSITIVE CONTROL, which is the half that stops H3 passing by refusing everything. The
     * promise covers ONE of two units, so the free unit must still sell -- a binding that refused
     * here would freeze a shelf the merchant has only partly committed, which is the merchant-facing
     * failure the per-store policy exists to let a shop avoid.
     */
    @array_map('unlink', glob($sem . '.sale-*') ?: []);
    @unlink($sem . '.hold-committed');
    DB::table($table)->delete();
    DB::table('products')->where('id', $productId)->update(['product_stock' => 2]);

    premise('the partial promise was placed', StockHolds::place([
        'store_id' => $storeId,
        'product_id' => $productId,
        'quantity' => 1,
        'holder_type' => StockHolds::HOLDER_ORDER_FULFILMENT,
        'holder_id' => 'promise-partial',
        'expires_at' => date('Y-m-d', strtotime('+5 days')),
    ]) === '');

    $free = app(ProductStockService::class)->decrementProductStock(
        App\Models\Product::withoutGlobalScopes()->find($productId),
        1,
        false,
        false,
        ['store_id' => $storeId, 'reason' => StockMovement::REASON_ORDER_PLACE]
    );

    check('H4 POSITIVE CONTROL: the unit that is NOT promised still sells',
        $free['applied'] === true,
        'reason=' . var_export($free['reason'], true)
        . ' -- a binding that refuses a partly promised product freezes stock the merchant never '
        . 'committed');

    check('H4: and the next unit, which IS promised, is then refused',
        ProductStockService::HELD_FOR_OTHERS === app(ProductStockService::class)->decrementProductStock(
            App\Models\Product::withoutGlobalScopes()->find($productId),
            1,
            false,
            false,
            ['store_id' => $storeId, 'reason' => StockMovement::REASON_ORDER_PLACE]
        )['reason'],
        'the last unit was sold over a live promise');

    /*
     * H5: THE EXPIRY IS STILL THE ESCAPE, ON A REAL ENGINE. The coordinator's condition for the
     * binding ruling is that expiry stays evaluated ON READ with no sweep, so *"a stuck or orphaned
     * hold cannot permanently block a sale"*. That property is now load-bearing for a GATE and not
     * only for a figure, so it is measured here against MariaDB's own clock rather than PHP's.
     */
    DB::table($table)->delete();
    DB::table('products')->where('id', $productId)->update(['product_stock' => 1]);

    DB::table($table)->insert([
        'store_id' => $storeId,
        'product_id' => $productId,
        'variant_id' => null,
        'line_key' => StockHolds::lineKey($productId),
        'quantity' => 1,
        'holder_type' => StockHolds::HOLDER_ORDER_FULFILMENT,
        'holder_id' => 'orphan-nobody-will-ever-release',
        'expires_at' => now()->subMinute(),
        'created_at' => now()->subDay(),
        'updated_at' => now()->subDay(),
    ]);

    $afterLapse = app(ProductStockService::class)->decrementProductStock(
        App\Models\Product::withoutGlobalScopes()->find($productId),
        1,
        false,
        false,
        ['store_id' => $storeId, 'reason' => StockMovement::REASON_ORDER_PLACE]
    );

    check('H5: a lapsed hold nobody released does NOT block the sale -- expiry is evaluated on read',
        $afterLapse['applied'] === true,
        'reason=' . var_export($afterLapse['reason'], true)
        . ' -- an orphaned promise now freezes a shelf for ever, and no sweep exists to clear it');

    check('H5: and the orphan row is still there, so the merchant can still see what happened',
        (int) DB::table($table)->count() === 1,
        'the gate deleted a hold, which a read must never do');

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
