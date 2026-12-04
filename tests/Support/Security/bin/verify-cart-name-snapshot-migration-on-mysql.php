<?php

/**
 * `J8` / `GAP-288` -- carts.product_name_snapshot's REAL-ENGINE STRUCTURE, AND ITS GATE F GUARD.
 * =================================================================================================
 *
 * WHY THIS SCRIPT HAD TO EXIST. `docs/development/phase-4/PHASE-04-J8-CART-NAME-SNAPSHOT.md` closed
 * with a readiness table whose "real-engine structure verification" row read, in full:
 *
 *     blocked: no MySQL in this container on 2026-12-02
 *
 * It is not blocked. That measurement was taken without `apt-get update` first, and "Unable to
 * locate package" from a stale index looks exactly like a package that is genuinely absent;
 * `apt-get update && apt-get install -y mariadb-server` installs here. So the row was deferring a
 * check that could be run, which is the one thing a readiness table must never do.
 *
 * WHAT IS ACTUALLY AT RISK, and why SQLite could not answer it. The column is
 * `$table->string(CartProductSnapshot::COLUMN, 191)->nullable()`. SQLite reports any string column
 * as `varchar` with no enforced length and no enforced nullability, so on the suite's engine
 * `varchar(191) NULL` and `text NOT NULL` are indistinguishable -- and the second would make
 * `CartProductSnapshot::MAX_LENGTH`'s own cut irrelevant while forcing a name onto every basket row
 * written before the column existed. §B measures what the Blueprint EMITS.
 *
 * THE HALF THAT MATTERS MOST IS §D. GATE F's rule is that a migration calls
 * `GateFSchemaGuard::assertCompatible()` rather than trusting `hasTable()`, and **throws naming
 * every disagreement**, because two earlier drafts in this repository dropped a column *because* it
 * existed and a rollback destroyed 45 `cost_price` values. This migration's `assertCompatible()`
 * has two branches -- NOT NULL, and a char length below 191 -- and neither has ever been executed
 * against an engine that can actually hold such a column. §D builds both incompatible shapes and
 * requires the migration to refuse each one by name. A guard that has never refused anything is
 * indistinguishable from a guard that cannot.
 *
 * `strict => false` MATCHES PRODUCTION (`config/database.php`), and §E depends on it: the whole
 * reason `assertCompatible()` warns about a short column is that a non-strict engine truncates
 * silently rather than erroring, so §E measures the truncation this guard exists to prevent.
 *
 * HOW TO RUN. Needs a throwaway MySQL or MariaDB. It creates and drops its OWN database and
 * refuses a name that does not say it is throwaway, like its siblings:
 *
 *     apt-get update && apt-get install -y mariadb-server && service mariadb start
 *     php tests/Support/Security/bin/verify-cart-name-snapshot-migration-on-mysql.php
 *
 * NEVER point CARTNAME_MYSQL_DATABASE at the development or production server. This script runs the
 * FULL migration set, so it must own its database outright.
 *
 * PRECONDITIONS, stated rather than assumed: a reachable server. Reported as a precondition
 * failure rather than as a measurement.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Commerce\CartProductSnapshot;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const MIGRATION = '2026_12_02_000100_add_product_name_snapshot_to_carts_table';
const EXPECTED_LENGTH = 191;

$checks = 0;
$failures = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "  ok    {$label}\n";
    } else {
        $failures++;
        echo "  FAIL  {$label}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
    }
}

$database = getenv('CARTNAME_MYSQL_DATABASE') ?: 'cart_name_snapshot_verify';

if (! preg_match('/(fresh|verify)/i', $database)) {
    fwrite(STDERR, "Refusing to run against a database whose name says nothing about being throwaway: {$database}\n");
    exit(2);
}

/* AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST -- the guard every sibling carries.
   `MySqlConnector::hasSocket()` is `isset && ! empty` and `getDsn()` then ignores `host` and
   `port` ENTIRELY, so without this a named remote host is silently replaced by a local socket and
   the operator reads a local measurement believing it was the remote one. */
$socket = getenv('CARTNAME_MYSQL_SOCKET');
$hostWasNamed = getenv('CARTNAME_MYSQL_HOST') !== false && getenv('CARTNAME_MYSQL_HOST') !== '';
if ($socket === false && ! $hostWasNamed) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock', '/var/lib/mysql/mysql.sock'] as $candidate) {
        if (file_exists($candidate)) {
            $socket = $candidate;
            echo "using the unix socket at {$candidate} (set CARTNAME_MYSQL_SOCKET='' to force TCP)\n";
            break;
        }
    }
}

$connection = [
    'driver' => 'mysql',
    'host' => getenv('CARTNAME_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('CARTNAME_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket ?: '',
    'database' => $database,
    'username' => getenv('CARTNAME_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('CARTNAME_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => false,
];

$bootstrap = $connection;
$bootstrap['database'] = null;
config(['database.connections.cartname_root' => $bootstrap]);
config(['database.connections.cartname' => $connection]);
config(['database.default' => 'cartname']);

/* The migration and the guard both use the `Schema` FACADE, i.e. the DEFAULT connection, so
   pointing the default at the throwaway server is what makes this script measure the real thing
   rather than a connection handed in. The cache store is forgotten for the reason the oversell
   harness records at length: boot memoises a `database` store pinned to `.env`'s sqlite, and a
   `Cachable` read would then leave this database entirely. */
config(['cache.default' => 'array']);
\Illuminate\Support\Facades\Cache::forgetDriver('database');

$root = DB::connection('cartname_root');

try {
    $root->statement("DROP DATABASE IF EXISTS `{$database}`");
    $root->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: could not create a throwaway database -- {$e->getMessage()}\n");
    exit(2);
}

$conn = DB::connection('cartname');

echo "server  : " . $conn->selectOne('SELECT VERSION() AS v')->v . "\n";
echo "database: {$database}\n";
echo "column  : carts." . CartProductSnapshot::COLUMN . "\n\n";

/** The emitted structure of the column, read from the server rather than from the Blueprint. */
$describe = function () use ($conn, $database): ?object {
    return $conn->selectOne(
        'SELECT COLUMN_TYPE AS type, IS_NULLABLE AS nullable, CHARACTER_MAXIMUM_LENGTH AS len,
                ORDINAL_POSITION AS pos
           FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$database, 'carts', CartProductSnapshot::COLUMN]
    );
};

try {
    // ──────────────────────────────────────────── [A] a fresh environment
    echo "[A] A FRESH ENVIRONMENT -- the full migration set on a real engine\n";

    Artisan::call('migrate', ['--force' => true, '--database' => 'cartname']);

    check('the migration set completed and built carts', Schema::hasTable('carts'));
    check('the migration ran and added the column',
        Schema::hasColumn('carts', CartProductSnapshot::COLUMN));
    check('and it is recorded as run, so a re-run takes the already-migrated path',
        $conn->table('migrations')->where('migration', MIGRATION)->exists());

    // ───────────────────────────────── [B] the structure SQLite could not report
    echo "\n[B] THE EMITTED STRUCTURE -- what `\$table->string(..., 191)->nullable()` really becomes\n";

    $col = $describe();

    check('the column exists in information_schema', $col !== null);
    check("it is varchar(" . EXPECTED_LENGTH . "), so CartProductSnapshot::MAX_LENGTH's cut is the "
        . "only thing that shortens a name",
        $col !== null && strtolower((string) $col->type) === 'varchar(' . EXPECTED_LENGTH . ')',
        'COLUMN_TYPE=' . ($col->type ?? 'MISSING'));
    check('it is NULLABLE, so every basket row written before it existed is valid as it stands',
        $col !== null && strtoupper((string) $col->nullable) === 'YES',
        'IS_NULLABLE=' . ($col->nullable ?? 'MISSING'));
    check('its character length is exactly ' . EXPECTED_LENGTH,
        $col !== null && (int) $col->len === EXPECTED_LENGTH,
        'CHARACTER_MAXIMUM_LENGTH=' . ($col->len ?? 'MISSING'));
    echo "        measured: {$col->type} " . (strtoupper((string) $col->nullable) === 'YES' ? 'NULL' : 'NOT NULL')
        . ", length {$col->len}, ordinal position {$col->pos}\n";

    // ────────────────────────────────────── [C] the idempotent re-run
    echo "\n[C] THE RE-RUN -- the column is present, so `up()` must issue no ALTER and not throw\n";

    $beforeType = (string) $describe()->type;
    /* The real `carts` columns, from 2024_01_18_103138_create_carts_table: customer_id,
       product_id, variant_id, qty, price, store_id. Written out rather than guessed -- the first
       draft of this line invented a `quantity` column and the script died in §C with the column
       structure of §B already measured and the guard of §D never reached, which is the silent
       partial run the roster used to credit as PASS. */
    $conn->table('carts')->insert(['id' => 1, 'store_id' => 1, 'customer_id' => 1, 'product_id' => 1,
        'variant_id' => 0, 'qty' => 1, 'price' => 1,
        CartProductSnapshot::COLUMN => 'A name a shopper saw']);

    $threw = '';
    try {
        /* The PRODUCTION-SHAPED no-op: column present, migration row absent. This is the shape a
           branch reaching a server that already has the column produces, and it is the one an
           earlier draft of a sibling migration got wrong. */
        $conn->table('migrations')->where('migration', MIGRATION)->delete();
        Artisan::call('migrate', ['--force' => true, '--database' => 'cartname']);
    } catch (Throwable $e) {
        $threw = $e->getMessage();
    }

    check('the production-shaped re-run does not throw', $threw === '', substr($threw, 0, 140));
    check('and the column is byte-for-byte what it was', (string) $describe()->type === $beforeType,
        "before={$beforeType} after=" . $describe()->type);
    check('AND THE BASKET NAME SURVIVED -- a migration must never touch recorded data',
        $conn->table('carts')->where('id', 1)->value(CartProductSnapshot::COLUMN) === 'A name a shopper saw');

    // ───────────────── [D] the GATE F guard, executed -- both refusal branches
    echo "\n[D] THE GATE F GUARD, EXECUTED -- it must REFUSE an incompatible column BY NAME\n";

    $runAgainst = function (callable $shape) use ($conn, $database): string {
        /* Rebuild `carts` with a DIFFERENT shape of the column, clear the migration row, and run.
           The guard's contract is that it throws and changes nothing. */
        Schema::dropIfExists('carts_guard_probe');
        Schema::create('carts_guard_probe', function (Blueprint $table) use ($shape) {
            $table->bigIncrements('id');
            $table->integer('customer_id')->default(0)->nullable();
            $table->integer('product_id')->default(0);
            $table->integer('variant_id')->default(0);
            $table->integer('qty')->default(0);
            $table->integer('price')->default(0);
            $table->unsignedBigInteger('store_id')->nullable();
            $shape($table);
        });

        /* The migration reads `carts`, so the probe table has to BE `carts` for the guard to see
           it. Swapped by rename rather than by editing the migration, which would be measuring a
           different file than production runs. */
        $conn->statement('DROP TABLE IF EXISTS carts_real_backup');
        $conn->statement('RENAME TABLE carts TO carts_real_backup, carts_guard_probe TO carts');
        $conn->table('migrations')->where('migration', MIGRATION)->delete();

        $message = '';
        try {
            Artisan::call('migrate', ['--force' => true, '--database' => 'cartname']);
        } catch (Throwable $e) {
            $message = $e->getMessage();
        }

        $conn->statement('DROP TABLE carts');
        $conn->statement('RENAME TABLE carts_real_backup TO carts');

        return $message;
    };

    $notNull = $runAgainst(function (Blueprint $table) {
        $table->string(CartProductSnapshot::COLUMN, EXPECTED_LENGTH)->nullable(false);
    });

    check('a NOT NULL column of the right width is REFUSED', $notNull !== '',
        'the migration accepted it silently, which is the shape GATE F exists to refuse');
    check('and the refusal NAMES the disagreement rather than failing vaguely',
        str_contains($notNull, 'NOT NULL'),
        'message: ' . substr($notNull, 0, 160));
    check('and it says nothing was changed, which is the promise a schema guard makes',
        str_contains(strtolower($notNull), 'nothing was changed'),
        'message: ' . substr($notNull, 0, 160));

    $tooShort = $runAgainst(function (Blueprint $table) {
        $table->string(CartProductSnapshot::COLUMN, 40)->nullable();
    });

    check('a column SHORTER than ' . EXPECTED_LENGTH . ' is REFUSED', $tooShort !== '');
    check('and the refusal names the width and what would be truncated',
        str_contains($tooShort, '40') && str_contains(strtolower($tooShort), 'truncat'),
        'message: ' . substr($tooShort, 0, 180));

    // ─────────────── [E] why the short-column branch is not theoretical
    echo "\n[E] WHY §D's SECOND BRANCH MATTERS -- production is non-strict, so a short column is SILENT\n";

    Schema::dropIfExists('cartname_truncation_probe');
    Schema::create('cartname_truncation_probe', function (Blueprint $table) {
        $table->bigIncrements('id');
        $table->string('short_name', 40)->nullable();
    });

    $long = str_repeat('ا', 60);   // Arabic, because a product name here routinely is
    $conn->table('cartname_truncation_probe')->insert(['short_name' => $long]);
    $stored = (string) $conn->table('cartname_truncation_probe')->value('short_name');

    check('on production\'s non-strict engine an over-long name is SILENTLY cut, with no error',
        mb_strlen($stored) === 40 && mb_strlen($long) === 60,
        'wrote ' . mb_strlen($long) . ' characters, read back ' . mb_strlen($stored));
    echo "        measured: wrote " . mb_strlen($long) . " characters, stored " . mb_strlen($stored) . ".\n";
    echo "        So a short column does not announce itself. The guard is the only thing that would.\n";

    // ──────────────────────────────────────── [F] down() destroys nothing
    echo "\n[F] ROLLBACK -- `down()` is a documented no-op, and a basket name cannot be reconstructed\n";

    Artisan::call('migrate:rollback', ['--force' => true, '--database' => 'cartname', '--step' => 1]);

    check('the column still exists after a rollback',
        Schema::hasColumn('carts', CartProductSnapshot::COLUMN));
    check('AND THE RECORDED NAME SURVIVED THE ROLLBACK',
        $conn->table('carts')->where('id', 1)->value(CartProductSnapshot::COLUMN) === 'A name a shopper saw',
        'an earlier draft of a sibling migration dropped a money column on rollback and destroyed 45 values');

    echo "\nNOTHING IN PRODUCTION WAS TOUCHED. This script owns its database and drops it. Executing\n";
    echo "the migration against production remains unauthorised and is the owner's decision.\n";
} finally {
    try {
        $root->statement("DROP DATABASE IF EXISTS `{$database}`");
        echo "\n(dropped throwaway database {$database})\n";
    } catch (Throwable $e) {
        fwrite(STDERR, "\ncould not drop {$database}: {$e->getMessage()}\n");
    }
}

echo "\n------------------------------------------------------------------------------\n";
echo "{$checks} checks, {$failures} failures\n";

exit($failures === 0 ? 0 : 1);
