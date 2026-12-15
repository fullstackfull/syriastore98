<?php

/**
 * `P04-CH-01` / `CHAN-004` — THE TWO CLAIMS SQLite CANNOT TEST, MEASURED ON A REAL MariaDB.
 * =================================================================================================
 *
 * §04-G's fourth obligation is *«استيراد الطلبات الخارجية دون تكرار»* — importing external orders
 * WITHOUT DUPLICATION. `tests/Unit/Commerce/ChannelOrderImportTest` establishes the behaviour on
 * SQLite `:memory:`, and two of its load-bearing premises are **engine claims that SQLite is
 * structurally unable to decide**:
 *
 *   **1. THE MIGRATION HEADER'S REASONING FOR `external_line_ref` BEING `NOT NULL`.** It says the
 *      column cannot be nullable because *"MySQL allows any number of NULLs in a unique index"*, so
 *      a nullable column there would let the same unmatched line be recorded again on every retry
 *      and the merchant's list would grow by one row per attempt. That is a statement about MySQL's
 *      unique-index semantics. Nothing in the suite executes it; it was prose until this script.
 *
 *   **2. THAT THE IDEMPOTENCE IS THE INDEX AND NOT A RACE.** `ExternalOrderImport::claim()` INSERTs
 *      and reads a violation as "already imported" — the insert-and-let-it-fail shape — and
 *      `ChannelOrderImporter::writeFromPayload()` re-reads the claim with `lockedLinkFor()`, i.e.
 *      `FOR UPDATE`, inside the transaction. **SQLite is a single writer and `FOR UPDATE` is a
 *      no-op there**, so on SQLite the row lock is never contended and a sequential "call it twice"
 *      test passes whether or not the lock does anything. Two concurrent importers of the same
 *      external order is the shape that matters, because the failure mode is a DUPLICATE PAID ORDER
 *      and a double stock decrement.
 *
 * WHY A SCRIPT AND NOT A TEST. `.github/known-test-outcomes.json` declares the exact skip set, so a
 * test that skipped where there is no MySQL would turn the known-outcome gate red. CLAUDE.md §3 sets
 * the convention: evidence that cannot live in the suite goes in `tests/Support/Security/bin/` as an
 * executable script stating its own preconditions.
 *
 * **IT NEVER SKIPS.** CLAUDE.md records four harnesses that sat on the roster asserting NOTHING —
 * each built a `new PDO("mysql:host=…")` or needed an account nothing creates, and printed a skip
 * or a precondition banner against a running server; one of them said *"SKIP: no MySQL reachable at
 * 127.0.0.1"* while the runner was handing it a socket all along. So this script treats an
 * unreachable server as a FAILURE and exits non-zero, and it prints a `[FAIL]` line for it, which is
 * what `run-mysql-verifications.sh` reads.
 *
 * ── `sql_mode` IS SET EXPLICITLY, NEVER INHERITED ────────────────────────────────────────────────
 *
 * This container's server defaults to
 * `STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION` —
 * **with no `ONLY_FULL_GROUP_BY`** — and another server will not. CLAUDE.md §3 records what
 * inheriting a mode costs: the settlement reconciler's third leg raises
 * `SQLSTATE 1463 Non-grouping field … used in HAVING clause` on a server that HAS
 * `ONLY_FULL_GROUP_BY`, and both instruments were blind to it because the only harness that ran it
 * shipped `'strict' => false` and SQLite has no such mode at all. So every section here SETs the
 * mode its assertion depends on and the run PRINTS both the global and the session value, and
 * section [4] deliberately runs every channel-import reader under a mode STRICTER than this
 * server's default (`ONLY_FULL_GROUP_BY,STRICT_ALL_TABLES`) so that a reader which would fail on a
 * stricter deployment says so here rather than in production.
 *
 * ── HOW TO RUN ──────────────────────────────────────────────────────────────────────────────────
 *
 *   CHAN004_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   CHAN004_MYSQL_USERNAME=root CHAN004_MYSQL_PASSWORD= \
 *   php tests/Support/Security/bin/verify-chan004-import-idempotence-on-mysql.php
 *
 * or `CHAN004_MYSQL_HOST` / `CHAN004_MYSQL_PORT` instead of a socket. Note that MariaDB's `root`
 * normally authenticates by UNIX SOCKET, so a TCP connection as root answers
 * *"Access denied for user 'root'@'localhost'"* and reads like a permissions problem when it is a
 * transport one; `config/database.php` already reads `DB_SOCKET`.
 *
 * It CREATEs and DROPs its own throwaway database and refuses a database name that does not contain
 * `verify`. **Never point it at a development or production server.** Do not start a second
 * `mariadbd` over a datadir that already has one serving it.
 *
 * Exit code 0 means every check held.
 */

require __DIR__.'/../../../../vendor/autoload.php';

$app = require_once __DIR__.'/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderTotalReconciler;
use App\Services\ProductStockService;
use App\Support\Channels\ChannelCatalogue;
use App\Support\Channels\ChannelImportExceptions;
use App\Support\Channels\ChannelOrderImporter;
use App\Support\Channels\ExternalOrderImport;
use App\Support\Channels\ExternalOrderPayload;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

config(['cache.default' => 'array']);

const CONN = 'chan004';
const SHOP = 'lane-e-verify.myshopify.test';
const STORE_A = 9301;
const STORE_B = 9302;

$socket = getenv('CHAN004_MYSQL_SOCKET') ?: (getenv('SEC13_MYSQL_SOCKET') ?: '');
$host = getenv('CHAN004_MYSQL_HOST') ?: (getenv('SEC13_MYSQL_HOST') ?: '127.0.0.1');
$port = getenv('CHAN004_MYSQL_PORT') ?: (getenv('SEC13_MYSQL_PORT') ?: '3306');
$username = getenv('CHAN004_MYSQL_USERNAME') ?: (getenv('SEC13_MYSQL_USERNAME') ?: 'root');
$password = getenv('CHAN004_MYSQL_PASSWORD');
$password = $password === false || $password === '' ? (getenv('SEC13_MYSQL_PASSWORD') ?: '') : $password;

$base = [
    'driver' => 'mysql', 'host' => $host, 'port' => $port, 'unix_socket' => $socket,
    'username' => $username, 'password' => $password, 'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'prefix_indexes' => true,
    /*
     * `'strict' => false`, DELIBERATELY, AND THIS IS THE ONE PLACE THE CHOICE IS NOT LAZINESS.
     * Laravel's `strict` flag SETs a session sql_mode of its own on connect, which would overwrite
     * whatever each section below asked for -- and inheriting a mode is exactly the failure
     * CLAUDE.md records for the settlement reconciler. With it false the connection keeps the
     * SERVER's mode, which this script prints, and every section then SETs the mode it depends on.
     */
    'strict' => false,
    'engine' => null,
];

$childRole = getenv('CHAN004_CHILD') ?: '';

// =================================================================================================
// A CHILD RUN. The parent re-execs this same file with CHAN004_CHILD set, so each child boots the
// real framework, connects on its own, and calls the REAL production class. It prints one line and
// nothing else. Copied from verify-nudge-ledger-duplicate-and-race-on-mysql, including the lesson
// its first draft paid for: a FIXED deadline chosen in the parent measured a 459 ms spread between
// children, so one winner and seven losers came back from a run in which nothing had raced. The
// children announce readiness and the PARENT names the deadline only once every one of them has.
// =================================================================================================

if ($childRole !== '') {
    config(['database.connections.'.CONN => $base + ['database' => getenv('CHAN004_DB')]]);
    config(['database.default' => CONN]);
    DB::setDefaultConnection(CONN);

    $gate = (string) getenv('CHAN004_GATE');
    $externalId = (string) getenv('CHAN004_EXTERNAL_ID');
    $channelId = (int) getenv('CHAN004_CHANNEL_ID');
    $sku = (string) getenv('CHAN004_SKU');

    $connection = DB::connection(CONN);
    $ledger = new ExternalOrderImport($connection);
    $exceptions = new ChannelImportExceptions($connection);
    $importer = new ChannelOrderImporter(
        $connection,
        new ChannelCatalogue($connection),
        $ledger,
        $exceptions,
        new ProductStockService(),
        new OrderTotalReconciler()
    );

    // Warm the connection, the schema reads and the class autoloading BEFORE announcing readiness,
    // so the barrier measures contention on the write and not whoever finished booting first.
    $connection->getPdo();
    $ledger->available();
    $exceptions->available();
    class_exists(Order::class);
    class_exists(Product::class);

    $payload = ExternalOrderPayload::fromArray([
        'external_order_id' => $externalId,
        'lines' => [[
            'ref' => 'line-1', 'sku' => getenv('CHAN004_CHILD') === 'import_b'
                ? ((string) getenv('CHAN004_SKU_B') ?: $sku)
                : $sku,
            'name' => 'Raced line',
            'quantity' => 2, 'unit_price' => '125.5000',
        ]],
        'total' => '251.0000',
        'currency' => 'SYP',
        'customer' => ['first_name' => 'Lina', 'email' => 'lina@example.test', 'city' => 'Damascus'],
    ]);

    file_put_contents($gate.'/ready-'.getmypid(), '1');

    $barrier = 0.0;

    while (true) {
        $go = @file_get_contents($gate.'/go');

        if (is_string($go) && $go !== '') {
            $barrier = (float) $go;

            break;
        }

        usleep(2000);
    }

    while (microtime(true) < $barrier) {
        // Spin. A sleep HERE would stagger the children and the race would not be one.
    }

    $enteredAt = microtime(true);
    $verdict = 'unknown';

    try {
        if ($childRole === 'claim') {
            $verdict = $ledger->claim('shopify', SHOP, $externalId, STORE_A);
        } elseif ($childRole === 'nokey') {
            /*
             * THE POSITIVE CONTROL FOR THE WHOLE RACE SECTION. The same insert-and-let-it-fail
             * shape against a twin table carrying NO unique index. If this also returns one winner,
             * the section is measuring serialisation somewhere else and proves nothing about the
             * index -- which is the "a test that passes for the wrong reason" case this project
             * treats as the dangerous one.
             */
            try {
                $connection->table('chan004_nokey_twin')->insert([
                    'store_id' => STORE_A, 'channel_code' => 'shopify',
                    'channel_store_id' => SHOP, 'external_order_id' => $externalId,
                    'external_line_ref' => 'line-1',
                ]);
                $verdict = 'inserted';
            } catch (QueryException) {
                $verdict = 'duplicate';
            }
        } elseif ($childRole === 'record') {
            $verdict = $exceptions->record(STORE_A, 'shopify', SHOP, $externalId, [
                'ref' => 'line-1', 'sku' => 'NEVER-MATCHES', 'name' => 'Raced unmatched line',
                'quantity' => 1, 'unit_price' => '12345.6789',
            ], ChannelImportExceptions::UNKNOWN_SKU);
        } elseif ($childRole === 'import') {
            $answer = $importer->import(STORE_A, $channelId, SHOP, $payload);
            $verdict = $answer['outcome'].':'.($answer['order_id'] ?? 'null');
        } elseif ($childRole === 'import_b') {
            /*
             * THE SAME EXTERNAL ORDER ON THE SAME SHOP IDENTIFIER, FROM A SECOND STORE. The claim
             * namespace is keyed on the three CHANNEL strings with no tenant, so both stores race
             * for one claim row -- which is `F1`. The second store must be REFUSED, never handed
             * the first one's local order id.
             */
            $answer = $importer->import(STORE_B, (int) getenv('CHAN004_CHANNEL_ID_B'), SHOP, $payload);
            $verdict = $answer['outcome'].':'.($answer['order_id'] ?? 'null');
        }
    } catch (\Throwable $e) {
        $verdict = 'threw('.get_class($e).': '.substr($e->getMessage(), 0, 160).')';
    }

    $leftAt = microtime(true);

    echo $verdict.'|'.sprintf('%.6f', $enteredAt).'|'.sprintf('%.6f', $leftAt)."\n";
    exit(0);
}

// =================================================================================================
// THE PARENT
// =================================================================================================

$database = getenv('CHAN004_MYSQL_DATABASE') ?: ('chan004_verify_'.bin2hex(random_bytes(4)));

echo "CHAN-004 — THE NOT-NULL UNIQUE-INDEX REASONING AND THE IMPORT RACE, ON A REAL MySQL\n";
echo str_repeat('=', 99)."\n\n";

if (! str_contains($database, 'verify')) {
    fwrite(STDERR, "  [FAIL] refusing the database name '{$database}': it must contain 'verify'.\n"
        ."         This script issues DROP DATABASE.\n");
    exit(2);
}

$checks = 0;
$failed = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $checks, $failed;

    $checks++;

    if (! $ok) {
        $failed++;
    }

    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $what, $detail === '' ? '' : "\n         {$detail}");
}

config(['database.connections.'.CONN.'_root' => $base + ['database' => '']]);
config(['database.connections.'.CONN => $base + ['database' => $database]]);

/*
 * AN UNREACHABLE SERVER IS A FAILURE HERE, NOT A SKIP. See the header: the four dead harnesses on
 * the roster each printed a banner and exited 0 against a server they simply could not use, and a
 * reader concluded the container had no MySQL.
 */
try {
    $version = DB::connection(CONN.'_root')->selectOne('SELECT VERSION() AS v')->v;
    $globalMode = DB::connection(CONN.'_root')->selectOne('SELECT @@GLOBAL.sql_mode AS m')->m;
} catch (\Throwable $e) {
    check('a MySQL server is reachable with the credentials given', false, $e->getMessage());
    echo "\n  Pass CHAN004_MYSQL_SOCKET (MariaDB's root authenticates by socket, so TCP answers\n"
        ."  \"Access denied for user 'root'@'localhost'\" and reads like a permissions problem).\n";
    echo "\n{$checks} checks, {$failed} failed\n";
    exit(3);
}

try {
    DB::connection(CONN.'_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (\Throwable $e) {
    check("the throwaway database `{$database}` can be created", false, $e->getMessage());
    echo "\n{$checks} checks, {$failed} failed\n";
    exit(3);
}

register_shutdown_function(static function () use ($database) {
    try {
        DB::purge(CONN);
        DB::connection(CONN.'_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
    } catch (\Throwable) {
        fwrite(STDERR, "\n  COULD NOT DROP `{$database}` -- drop it by hand.\n");
    }
});

config(['database.default' => CONN]);
DB::setDefaultConnection(CONN);
DB::purge(CONN);
Schema::clearResolvedInstances();
app()->forgetInstance('db.schema');

$sessionMode = DB::connection(CONN)->selectOne('SELECT @@SESSION.sql_mode AS m')->m;

echo "server            : {$version}\n";
echo "database          : {$database}  (created here, dropped on exit)\n";
echo "connection        : ".($socket !== '' ? "socket {$socket}" : "tcp {$host}:{$port}")."\n";
echo "@@GLOBAL.sql_mode : {$globalMode}\n";
echo "@@SESSION.sql_mode: {$sessionMode}   <- INHERITED; every section below SETs what it needs\n";
echo "ONLY_FULL_GROUP_BY: ".(str_contains($globalMode, 'ONLY_FULL_GROUP_BY') ? 'present globally' : 'ABSENT globally -- section [4] sets it explicitly')."\n";
echo str_repeat('-', 99)."\n";

// -------------------------------------------------------------------------------------------------
echo "\n[1] THE SCHEMA THE REPOSITORY'S OWN MIGRATIONS BUILD ON MySQL\n";
// -------------------------------------------------------------------------------------------------

$exit = 1;

try {
    $exit = $app->make(Illuminate\Contracts\Console\Kernel::class)
        ->call('migrate', ['--force' => true, '--database' => CONN]);
} catch (\Throwable $e) {
    check('the real migrations run against MySQL', false, $e->getMessage());
}

check('the real migrations run against MySQL (exit 0)', $exit === 0);
check('`channel_import_line_exceptions` exists, so ChannelImportExceptions does not fail open',
    Schema::connection(CONN)->hasTable(ChannelImportExceptions::TABLE));
check('`channel_order_imports` exists, so the claim ledger does not fail open',
    Schema::connection(CONN)->hasTable(ExternalOrderImport::TABLE));

$columns = [];

foreach (DB::connection(CONN)->select(
    'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
    [$database, ChannelImportExceptions::TABLE]
) as $column) {
    $columns[$column->COLUMN_NAME] = $column;
}

check('`store_id` is declared NOT NULL -- a NULL tenant row would be shown to nobody or to everybody',
    isset($columns['store_id']) && $columns['store_id']->IS_NULLABLE === 'NO',
    isset($columns['store_id']) ? 'IS_NULLABLE='.$columns['store_id']->IS_NULLABLE : 'column missing');

check('`external_line_ref` is declared NOT NULL -- the migration header\'s reasoning, section [2] proves why',
    isset($columns['external_line_ref']) && $columns['external_line_ref']->IS_NULLABLE === 'NO',
    isset($columns['external_line_ref']) ? 'IS_NULLABLE='.$columns['external_line_ref']->IS_NULLABLE : 'column missing');

check('`unit_price` is decimal(14,4) and NOT a float, so the charged figure is exact',
    isset($columns['unit_price']) && str_contains(strtolower($columns['unit_price']->COLUMN_TYPE), 'decimal(14,4)'),
    isset($columns['unit_price']) ? 'COLUMN_TYPE='.$columns['unit_price']->COLUMN_TYPE : 'column missing');

/*
 * THE INDEX IS READ OFF `SHOW INDEX`, NOT OFF THE MIGRATION. The migration is the intent; this is
 * what the engine actually built, and the two have disagreed before in this repository (CLAUDE.md
 * §1: "the migrations are not the schema").
 */
$uniques = [];

foreach (DB::connection(CONN)->select('SHOW INDEX FROM '.ChannelImportExceptions::TABLE) as $index) {
    if ((int) $index->Non_unique === 0) {
        $uniques[$index->Key_name][(int) $index->Seq_in_index] = $index->Column_name;
    }
}

$expectedKey = ['store_id', 'channel_code', 'channel_store_id', 'external_order_id', 'external_line_ref'];
$lineUnique = null;

foreach ($uniques as $name => $cols) {
    ksort($cols);

    if (array_values($cols) === $expectedKey) {
        $lineUnique = $name;
    }
}

check('the unique index IS the five-column key, in the declared ORDER, read off SHOW INDEX',
    $lineUnique !== null,
    $lineUnique !== null ? "named `{$lineUnique}`" : 'unique indexes found: '.json_encode($uniques));

check('it carries the name the migration declares, so a later migration can find it',
    $lineUnique === 'channel_import_line_exceptions_line_unique',
    'observed: '.var_export($lineUnique, true));

// -------------------------------------------------------------------------------------------------
echo "\n[2] THE MIGRATION HEADER'S CLAIM ABOUT MySQL: MANY NULLs ARE ALLOWED IN A UNIQUE INDEX\n";
echo "    (set explicitly: sql_mode = STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION)\n";
// -------------------------------------------------------------------------------------------------

DB::connection(CONN)->statement("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");

/*
 * A TWIN OF THE REAL TABLE WITH THE ONE COLUMN MADE NULLABLE, and nothing else changed. This is the
 * counterfactual the migration header asserts and the suite cannot run: it is the table the project
 * would have had if `external_line_ref` had been left nullable.
 */
DB::connection(CONN)->statement(
    'CREATE TABLE chan004_nullable_twin (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        store_id BIGINT UNSIGNED NOT NULL,
        channel_code VARCHAR(64) NOT NULL,
        channel_store_id VARCHAR(191) NOT NULL,
        external_order_id VARCHAR(191) NOT NULL,
        external_line_ref VARCHAR(191) NULL,
        UNIQUE KEY twin_line_unique (store_id, channel_code, channel_store_id, external_order_id, external_line_ref)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);

$nullRetries = 5;
$nullAccepted = 0;
$nullError = null;

for ($i = 0; $i < $nullRetries; $i++) {
    try {
        DB::connection(CONN)->table('chan004_nullable_twin')->insert([
            'store_id' => STORE_A, 'channel_code' => 'shopify',
            'channel_store_id' => SHOP, 'external_order_id' => 'NULLPROBE-1',
            'external_line_ref' => null,
        ]);
        $nullAccepted++;
    } catch (QueryException $e) {
        $nullError = $e->getMessage();
    }
}

check("MySQL accepts the SAME key {$nullRetries} times when the fifth column is NULL -- the header's claim, measured",
    $nullAccepted === $nullRetries,
    "accepted {$nullAccepted} of {$nullRetries}".($nullError ? '; first error: '.substr($nullError, 0, 120) : ''));

check('so a nullable `external_line_ref` would grow the merchant\'s unresolved list by one row per retry',
    (int) DB::connection(CONN)->table('chan004_nullable_twin')->count() === $nullRetries,
    'rows: '.DB::connection(CONN)->table('chan004_nullable_twin')->count());

// And the REAL table, same five-column key, same number of attempts.
$realAccepted = 0;
$duplicateCode = null;

for ($i = 0; $i < $nullRetries; $i++) {
    try {
        DB::connection(CONN)->table(ChannelImportExceptions::TABLE)->insert([
            'store_id' => STORE_A, 'channel_code' => 'shopify',
            'channel_store_id' => SHOP, 'external_order_id' => 'NULLPROBE-1',
            'external_line_ref' => 'line-1', 'reason' => ChannelImportExceptions::UNKNOWN_SKU,
            'quantity' => 1, 'unit_price' => 0,
        ]);
        $realAccepted++;
    } catch (QueryException $e) {
        $duplicateCode ??= (string) ($e->errorInfo[1] ?? '');
    }
}

check('the REAL table accepts that key exactly ONCE out of '.$nullRetries.' attempts',
    $realAccepted === 1, "accepted {$realAccepted}");

check('and the refusal is MySQL error 1062 (duplicate entry), which is what `record()` reads as "already recorded"',
    $duplicateCode === '1062', 'driver code: '.var_export($duplicateCode, true));

/*
 * THE NULL TENANT, WHICH IS THE OTHER HALF OF THE HEADER. `channel_order_imports.store_id` is
 * NULLABLE on purpose (J294: a Zid delivery arrives with no column tying the channel store to a
 * tenant) and this table's is NOT, because it is merchant-facing. Both halves asserted, so a later
 * change that "tidied" them into agreement would have to argue with a measurement.
 */
$nullTenantError = null;

try {
    DB::connection(CONN)->table(ChannelImportExceptions::TABLE)->insert([
        'store_id' => null, 'channel_code' => 'shopify',
        'channel_store_id' => SHOP, 'external_order_id' => 'NULLTENANT-1',
        'external_line_ref' => 'line-1', 'reason' => ChannelImportExceptions::UNKNOWN_SKU,
        'quantity' => 1, 'unit_price' => 0,
    ]);
} catch (QueryException $e) {
    $nullTenantError = (string) ($e->errorInfo[1] ?? '');
}

check('a NULL tenant is REFUSED by the engine (error 1048), not coerced to 0 as SQLite affinity would allow',
    $nullTenantError === '1048', 'driver code: '.var_export($nullTenantError, true));

$importsTenant = DB::connection(CONN)->selectOne(
    'SELECT IS_NULLABLE FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
    [$database, ExternalOrderImport::TABLE, 'store_id']
);

check('and `channel_order_imports.store_id` IS nullable, the J294 asymmetry, so the two are deliberately different',
    $importsTenant !== null && $importsTenant->IS_NULLABLE === 'YES',
    'observed: '.($importsTenant->IS_NULLABLE ?? 'column missing'));

// -------------------------------------------------------------------------------------------------
echo "\n[3] THE MONEY COLUMN ROUND-TRIPS EXACTLY, which a float column would not\n";
echo "    (set explicitly: sql_mode = STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION)\n";
// -------------------------------------------------------------------------------------------------

foreach (['12345.6789', '2500000.4900', '0.0001'] as $n => $amount) {
    DB::connection(CONN)->table(ChannelImportExceptions::TABLE)->insert([
        'store_id' => STORE_A, 'channel_code' => 'shopify',
        'channel_store_id' => SHOP, 'external_order_id' => 'MONEY-'.$n,
        'external_line_ref' => 'line-1', 'reason' => ChannelImportExceptions::UNKNOWN_SKU,
        'quantity' => 1, 'unit_price' => $amount,
    ]);

    $stored = (string) DB::connection(CONN)->table(ChannelImportExceptions::TABLE)
        ->where('external_order_id', 'MONEY-'.$n)->value('unit_price');

    check("`unit_price` stores {$amount} and returns it exactly", $stored === $amount, "returned: {$stored}");
}

// -------------------------------------------------------------------------------------------------
echo "\n[4] EVERY CHANNEL-IMPORT READER UNDER A MODE STRICTER THAN THIS SERVER'S DEFAULT\n";
echo "    (set explicitly: sql_mode = ONLY_FULL_GROUP_BY,STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION)\n";
// -------------------------------------------------------------------------------------------------

DB::connection(CONN)->statement("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");

$strictNow = DB::connection(CONN)->selectOne('SELECT @@SESSION.sql_mode AS m')->m;
check('the session really is running with ONLY_FULL_GROUP_BY, so this section can decide anything',
    str_contains($strictNow, 'ONLY_FULL_GROUP_BY'), "session mode: {$strictNow}");

$exceptions = new ChannelImportExceptions(DB::connection(CONN));
$ledger = new ExternalOrderImport(DB::connection(CONN));

$readers = [
    'ChannelImportExceptions::available()' => fn () => $exceptions->available(),
    'ChannelImportExceptions::unresolvedFor()' => fn () => $exceptions->unresolvedFor(STORE_A, 'shopify'),
    'ChannelImportExceptions::hasUnresolved()' => fn () => $exceptions->hasUnresolved(STORE_A, 'shopify', SHOP, 'MONEY-0'),
    'ChannelImportExceptions::resolvedSkuMap()' => fn () => $exceptions->resolvedSkuMap(STORE_A, 'shopify'),
    'ChannelImportExceptions::resolutionsForOrder()' => fn () => $exceptions->resolutionsForOrder(STORE_A, 'shopify', SHOP, 'MONEY-0'),
    'ExternalOrderImport::available()' => fn () => $ledger->available(),
    'ExternalOrderImport::isImported()' => fn () => $ledger->isImported('shopify', SHOP, 'MONEY-0'),
    'ExternalOrderImport::linkFor()' => fn () => $ledger->linkFor('shopify', SHOP, 'MONEY-0'),
    'ExternalOrderImport::importsForStore()' => fn () => $ledger->importsForStore(STORE_A),
];

foreach ($readers as $name => $reader) {
    $error = null;

    try {
        $reader();
    } catch (\Throwable $e) {
        $error = get_class($e).': '.substr($e->getMessage(), 0, 160);
    }

    check("{$name} runs under ONLY_FULL_GROUP_BY -- no 1463 the way the settlement reconciler had",
        $error === null, (string) $error);
}

DB::connection(CONN)->statement("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");

// -------------------------------------------------------------------------------------------------
echo "\n[5] FIXTURES FOR THE RACE: a real store, a real product, a real channel\n";
// -------------------------------------------------------------------------------------------------

DB::connection(CONN)->table(ChannelImportExceptions::TABLE)->delete();
DB::connection(CONN)->table(ExternalOrderImport::TABLE)->delete();

$ownerId = (int) DB::connection(CONN)->table('users')->insertGetId([
    'name' => 'Lane E verify merchant', 'email' => 'lane-e-verify@example.test',
    'type' => 'admin', 'password' => bcrypt('not-a-real-password'),
    'created_at' => now(), 'updated_at' => now(),
]);

DB::connection(CONN)->table('stores')->insert([
    'id' => STORE_A, 'name' => 'Lane E verify store', 'email' => 'store@example.test',
    'theme_id' => '1', 'slug' => 'lane-e-verify', 'created_by' => $ownerId,
    'created_at' => now(), 'updated_at' => now(),
]);

check('the store row exists, so ChannelOrderImporter::ownerOf() resolves a creator',
    (int) DB::connection(CONN)->table('stores')->where('id', STORE_A)->count() === 1);

$productId = (int) DB::connection(CONN)->table('products')->insertGetId([
    'name' => 'Raced olive soap', 'slug' => 'raced-olive-soap',
    'price' => 125.5, 'sale_price' => 0, 'status' => 1,
    'product_stock' => 10, 'track_stock' => 1, 'variant_product' => 0,
    'store_id' => STORE_A, 'created_by' => $ownerId,
    'created_at' => now(), 'updated_at' => now(),
]);

DB::connection(CONN)->table('product_variants')->insert([
    'product_id' => $productId, 'store_id' => STORE_A, 'variant' => 'default',
    'sku' => 'RACE-SKU-1', 'price' => 125.5, 'stock' => 10,
    'created_at' => now(), 'updated_at' => now(),
]);

$channelId = (int) (new ChannelCatalogue(DB::connection(CONN)))->registerChannel(STORE_A, [
    'code' => 'shopify', 'name' => 'Shopify', 'is_ready' => true,
]);

check('the channel row exists and is ready, so the inbound door does not refuse on obligation 5',
    $channelId > 0, "channel id: {$channelId}");

DB::connection(CONN)->statement(
    'CREATE TABLE chan004_nokey_twin (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        store_id BIGINT UNSIGNED NOT NULL,
        channel_code VARCHAR(64) NOT NULL,
        channel_store_id VARCHAR(191) NOT NULL,
        external_order_id VARCHAR(191) NOT NULL,
        external_line_ref VARCHAR(191) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);

check('the no-index twin exists, so section [7] has a positive control',
    Schema::connection(CONN)->hasTable('chan004_nokey_twin'));

/*
 * A SECOND STORE WITH ITS OWN CHANNEL ON THE SAME SHOP IDENTIFIER -- the `F1` fixture. This is the
 * misconfiguration the independent review named: two Store Syria stores whose
 * `settings.shopify_store_url` holds one value, which is what makes the platform-global claim
 * namespace a loss of a paid order rather than a theoretical shape.
 */
DB::connection(CONN)->table('stores')->insert([
    'id' => STORE_B, 'name' => 'Lane E verify store B', 'email' => 'store-b@example.test',
    'theme_id' => '1', 'slug' => 'lane-e-verify-b', 'created_by' => $ownerId,
    'created_at' => now(), 'updated_at' => now(),
]);

$productB = (int) DB::connection(CONN)->table('products')->insertGetId([
    'name' => 'Store B soap', 'slug' => 'store-b-soap',
    'price' => 125.5, 'sale_price' => 0, 'status' => 1,
    'product_stock' => 10, 'track_stock' => 1, 'variant_product' => 0,
    'store_id' => STORE_B, 'created_by' => $ownerId,
    'created_at' => now(), 'updated_at' => now(),
]);

DB::connection(CONN)->table('product_variants')->insert([
    'product_id' => $productB, 'store_id' => STORE_B, 'variant' => 'default',
    'sku' => 'RACE-SKU-B', 'price' => 125.5, 'stock' => 10,
    'created_at' => now(), 'updated_at' => now(),
]);

$channelB = (int) (new ChannelCatalogue(DB::connection(CONN)))->registerChannel(STORE_B, [
    'code' => 'shopify', 'name' => 'Shopify', 'is_ready' => true,
]);

check('store B has its own ready channel on the SAME shop identifier, which is the F1 fixture',
    $channelB > 0 && $channelB !== $channelId, "A: {$channelId}, B: {$channelB}");

// -------------------------------------------------------------------------------------------------
echo "\n[6] SEQUENTIALLY, FIRST: the shape the SQLite suite already covers\n";
// -------------------------------------------------------------------------------------------------

$first = $ledger->claim('shopify', SHOP, 'SEQ-1', STORE_A);
$second = $ledger->claim('shopify', SHOP, 'SEQ-1', STORE_A);

check('the first claim is `claimed`', $first === ExternalOrderImport::CLAIMED, "got: {$first}");
check('the second is `already_imported`, read off the index rather than a prior SELECT',
    ExternalOrderImport::isDuplicate($second), "got: {$second}");
check('and exactly one ledger row exists for that external id',
    (int) DB::connection(CONN)->table(ExternalOrderImport::TABLE)->where('external_order_id', 'SEQ-1')->count() === 1);

// -------------------------------------------------------------------------------------------------
/**
 * Spawn `$children` copies of this file in `$role` and collect one line from each.
 *
 * @return array{answers: list<string>, overlap: int, spread: float}
 */
function race(string $role, int $children, string $externalId, int $channelId, string $database, array $conn): array
{
    $gate = sys_get_temp_dir().'/chan004-race-'.bin2hex(random_bytes(6));
    mkdir($gate, 0700, true);
    $pipes = [];
    $procs = [];

    for ($i = 0; $i < $children; $i++) {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $env = [
            'CHAN004_CHILD' => $role,
            'CHAN004_DB' => $database,
            'CHAN004_GATE' => $gate,
            'CHAN004_EXTERNAL_ID' => $externalId,
            'CHAN004_CHANNEL_ID' => (string) $channelId,
            'CHAN004_SKU' => 'RACE-SKU-1',
            'CHAN004_SKU_B' => 'RACE-SKU-B',
            'CHAN004_CHANNEL_ID_B' => (string) ($conn['channel_b'] ?? 0),
            'CHAN004_MYSQL_SOCKET' => $conn['socket'],
            'CHAN004_MYSQL_HOST' => $conn['host'],
            'CHAN004_MYSQL_PORT' => $conn['port'],
            'CHAN004_MYSQL_USERNAME' => $conn['username'],
            'CHAN004_MYSQL_PASSWORD' => $conn['password'],
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'HOME' => getenv('HOME') ?: '/root',
        ];

        $process = proc_open([PHP_BINARY, __FILE__], $descriptors, $pipes[$i], dirname(__DIR__, 4), $env);

        if ($process === false) {
            break;
        }

        $procs[$i] = $process;
    }

    $readyBy = microtime(true) + 90.0;

    while (microtime(true) < $readyBy) {
        if (count(glob($gate.'/ready-*') ?: []) >= count($procs)) {
            break;
        }

        usleep(20000);
    }

    file_put_contents($gate.'/go', sprintf('%.6f', microtime(true) + 0.25));

    $answers = [];
    $spans = [];

    foreach ($procs as $i => $process) {
        $out = trim((string) stream_get_contents($pipes[$i][1]));
        $err = trim((string) stream_get_contents($pipes[$i][2]));
        fclose($pipes[$i][1]);
        fclose($pipes[$i][2]);
        proc_close($process);

        if ($out === '') {
            $answers[] = 'no-answer('.substr($err, 0, 200).')';

            continue;
        }

        [$verdict, $at, $left] = array_pad(explode('|', $out, 3), 3, '0');
        $answers[] = $verdict;
        $spans[] = [(float) $at, (float) $left];
    }

    foreach (glob($gate.'/*') ?: [] as $file) {
        @unlink($file);
    }

    @rmdir($gate);

    /*
     * HOW MANY CHILDREN WERE INSIDE THE CALL AT THE SAME INSTANT. Without this the sections below
     * pass on a perfectly STAGGERED run, which is the nudge harness's measured false reading
     * reproduced: one winner and N-1 losers is also what no race at all produces.
     */
    $overlap = 0;
    $spread = 0.0;

    if ($spans !== []) {
        $entries = array_column($spans, 0);
        $spread = max($entries) - min($entries);

        foreach ($spans as $span) {
            $concurrent = 0;

            foreach ($spans as $other) {
                if ($other[0] < $span[1] && $other[1] > $span[0]) {
                    $concurrent++;
                }
            }

            $overlap = max($overlap, $concurrent);
        }
    }

    return ['answers' => $answers, 'overlap' => $overlap, 'spread' => $spread];
}

$conn = compact('socket', 'host', 'port', 'username', 'password');
$conn['channel_b'] = $channelB;
$children = 8;

echo "\n[7] THE RACE ON THE CLAIM, {$children} real processes through ExternalOrderImport::claim()\n";

$raced = race('claim', $children, 'RACE-CLAIM-1', $channelId, $database, $conn);
$claimed = count(array_filter($raced['answers'], static fn ($a) => $a === ExternalOrderImport::CLAIMED));
$dupes = count(array_filter($raced['answers'], static fn ($a) => $a === ExternalOrderImport::ALREADY_IMPORTED));

printf("    answers: %s\n    max concurrent inside the call: %d   entry spread: %.1f ms\n",
    implode(' ', $raced['answers']), $raced['overlap'], $raced['spread'] * 1000);

check('every child answered -- a silent child would make the counts below meaningless',
    count($raced['answers']) === $children && $claimed + $dupes === $children,
    'answers: '.implode(' ', $raced['answers']));
check('at least two children were inside claim() AT THE SAME INSTANT, so this is a race',
    $raced['overlap'] >= 2, 'max concurrent: '.$raced['overlap']);
check('EXACTLY ONE child claimed the external order', $claimed === 1, "claimed: {$claimed}");
check('every other child was told `already_imported`', $dupes === $children - 1, "duplicates: {$dupes}");
check('and the table holds exactly ONE row for that external id',
    (int) DB::connection(CONN)->table(ExternalOrderImport::TABLE)->where('external_order_id', 'RACE-CLAIM-1')->count() === 1,
    'rows: '.DB::connection(CONN)->table(ExternalOrderImport::TABLE)->where('external_order_id', 'RACE-CLAIM-1')->count());

echo "\n[7b] THE POSITIVE CONTROL: the same race against a twin with NO unique index\n";

$control = race('nokey', $children, 'RACE-NOKEY-1', $channelId, $database, $conn);
$inserted = count(array_filter($control['answers'], static fn ($a) => $a === 'inserted'));

printf("    answers: %s\n", implode(' ', $control['answers']));

check('WITHOUT the index the same race produces MANY winners -- so section [7] measured the INDEX',
    $inserted > 1, "inserted: {$inserted} (if this is 1, section [7] proves nothing)");
check('and the twin holds one row per child, which is the duplicate the obligation forbids',
    (int) DB::connection(CONN)->table('chan004_nokey_twin')->count() === $inserted,
    'rows: '.DB::connection(CONN)->table('chan004_nokey_twin')->count());

echo "\n[8] THE RACE ON ChannelImportExceptions::record(), the merchant's unresolved list\n";

$recorded = race('record', $children, 'RACE-RECORD-1', $channelId, $database, $conn);
$recordedOk = count(array_filter($recorded['answers'], static fn ($a) => $a === ChannelImportExceptions::RECORDED));

printf("    answers: %s\n    max concurrent: %d\n", implode(' ', $recorded['answers']), $recorded['overlap']);

check('every concurrent record() answers `recorded` -- a repeat is not an error to the caller',
    $recordedOk === $children, "recorded: {$recordedOk} of {$children}");
check('and the merchant sees ONE row for that line, not one per attempt',
    (int) DB::connection(CONN)->table(ChannelImportExceptions::TABLE)->where('external_order_id', 'RACE-RECORD-1')->count() === 1,
    'rows: '.DB::connection(CONN)->table(ChannelImportExceptions::TABLE)->where('external_order_id', 'RACE-RECORD-1')->count());

echo "\n[9] THE MONEY CLAIM: {$children} concurrent ChannelOrderImporter::import() of ONE external order\n";
echo "    The lock this exercises -- lockedLinkFor()'s FOR UPDATE -- is a NO-OP on SQLite, so this\n";
echo "    is the only instrument that can decide it.\n";

$stockBefore = (int) DB::connection(CONN)->table('products')->where('id', $productId)->value('product_stock');

$imported = race('import', $children, 'RACE-IMPORT-1', $channelId, $database, $conn);

printf("    answers: %s\n    max concurrent inside import(): %d   entry spread: %.1f ms\n",
    implode(' ', $imported['answers']), $imported['overlap'], $imported['spread'] * 1000);

$wrote = count(array_filter($imported['answers'], static fn ($a) => str_starts_with($a, ChannelOrderImporter::IMPORTED.':')));
$saw = count(array_filter($imported['answers'], static fn ($a) => str_starts_with($a, ChannelOrderImporter::ALREADY_IMPORTED.':')));
$threw = count(array_filter($imported['answers'], static fn ($a) => str_starts_with($a, 'threw') || str_starts_with($a, 'no-answer')));

$orderRows = DB::connection(CONN)->table('orders')
    ->where('order_source', Order::SOURCE_CHANNEL)->where('store_id', STORE_A)->get();

$stockAfter = (int) DB::connection(CONN)->table('products')->where('id', $productId)->value('product_stock');

check('at least two children were inside import() AT THE SAME INSTANT, so this is a race',
    $imported['overlap'] >= 2, 'max concurrent: '.$imported['overlap']);
check('no child threw and no child went silent', $threw === 0, 'answers: '.implode(' ', $imported['answers']));
check('EXACTLY ONE child wrote the order', $wrote === 1, "imported: {$wrote}");
check('every other child answered `already_imported` rather than writing a second one',
    $saw === $children - 1, "already_imported: {$saw}");

/*
 * THE CLAIM THAT MATTERS. A second order here is a duplicate commitment to a customer; a second
 * decrement is stock drained twice for one sale.
 */
check('the `orders` table holds EXACTLY ONE channel order -- no duplicate paid order',
    $orderRows->count() === 1, 'orders written: '.$orderRows->count());
check('stock moved EXACTLY ONCE: 10 - 2 = 8, not 10 - 16',
    $stockAfter === $stockBefore - 2, "before {$stockBefore}, after {$stockAfter}");

$ids = array_unique(array_map(
    static fn ($a) => explode(':', $a)[1] ?? '',
    array_filter($imported['answers'], static fn ($a) => str_contains($a, ':'))
));

check('every child reported the SAME order id, so a loser is told which order its order became',
    count($ids) === 1 && $orderRows->count() === 1 && (string) $orderRows->first()->id === (string) reset($ids),
    'ids reported: '.implode(',', $ids));

$link = $ledger->linkFor('shopify', SHOP, 'RACE-IMPORT-1');

check('the ledger row is LINKED to that order, so a later retry short-circuits on the link',
    $link !== null && (int) $link['local_id'] === (int) $orderRows->first()->id,
    'link: '.json_encode($link));
check('and the ledger row carries the resolved tenant, never an external identifier as a tenant key',
    $link !== null && (int) $link['store_id'] === STORE_A, 'store_id: '.($link['store_id'] ?? 'null'));

$order = $orderRows->first();

check('the one order records the channel as its source',
    (string) $order->order_source === Order::SOURCE_CHANNEL, 'order_source: '.$order->order_source);
check('its total is the figure derived from the lines (2 x 125.5000 = 251), exact off a decimal column',
    (float) $order->final_price === 251.0, 'final_price: '.$order->final_price);

echo "\n[10] `F1`: TWO STORES, ONE SHOP IDENTIFIER, ONE EXTERNAL ORDER\n";
echo "    The claim namespace is keyed on three CHANNEL-supplied strings with NO store_id, so this\n";
echo "    is the shape no single-store test can produce. Sequentially first, then raced.\n";

$importerA = new ChannelOrderImporter(
    DB::connection(CONN),
    new ChannelCatalogue(DB::connection(CONN)),
    new ExternalOrderImport(DB::connection(CONN)),
    new ChannelImportExceptions(DB::connection(CONN)),
    new ProductStockService(),
    new OrderTotalReconciler()
);

$payloadFor = static function (string $externalId, string $sku): ?ExternalOrderPayload {
    return ExternalOrderPayload::fromArray([
        'external_order_id' => $externalId,
        'lines' => [[
            'ref' => 'line-1', 'sku' => $sku, 'name' => 'Shared-namespace line',
            'quantity' => 2, 'unit_price' => '125.5000',
        ]],
        'total' => '251.0000', 'currency' => 'SYP',
        'customer' => ['first_name' => 'Lina', 'email' => 'lina@example.test', 'city' => 'Damascus'],
    ]);
};

$bFirst = $importerA->import(STORE_B, $channelB, SHOP, $payloadFor('F1-SEQ', 'RACE-SKU-B'));
$aSecond = $importerA->import(STORE_A, $channelId, SHOP, $payloadFor('F1-SEQ', 'RACE-SKU-1'));

check('store B imports the external order', $bFirst['outcome'] === ChannelOrderImporter::IMPORTED,
    'outcome: '.$bFirst['outcome']);
check('store A is REFUSED as claimed by another store, not answered `already_imported`',
    $aSecond['outcome'] === ChannelOrderImporter::REFUSED_CLAIMED_BY_ANOTHER_STORE,
    'outcome: '.$aSecond['outcome']);
check('and store A is NOT handed store B\'s local order id -- that is the leak, not just the loss',
    $aSecond['order_id'] === null, 'order_id: '.var_export($aSecond['order_id'], true));
check('store B\'s claim row still points at store B\'s own order',
    (int) DB::connection(CONN)->table(ExternalOrderImport::TABLE)->where('external_order_id', 'F1-SEQ')->value('local_id')
        === (int) $bFirst['order_id']);
check('and still records store B as its tenant, so linkTo() did not stamp a foreign row',
    (int) DB::connection(CONN)->table(ExternalOrderImport::TABLE)->where('external_order_id', 'F1-SEQ')->value('store_id')
        === STORE_B);
check('store A wrote no order', (int) DB::connection(CONN)->table('orders')->where('store_id', STORE_A)
    ->where('order_source', Order::SOURCE_CHANNEL)->where('id', '>', (int) $orderRows->first()->id)->count() === 0);

echo "\n[10b] THE SAME COLLISION RACED: {$children} store-B processes against one claim\n";

$stockBBefore = (int) DB::connection(CONN)->table('products')->where('id', $productB)->value('product_stock');
$racedB = race('import_b', $children, 'F1-RACE', $channelB, $database, $conn);

printf("    answers: %s\n    max concurrent: %d   entry spread: %.1f ms\n",
    implode(' ', $racedB['answers']), $racedB['overlap'], $racedB['spread'] * 1000);

$wroteB = count(array_filter($racedB['answers'], static fn ($a) => str_starts_with($a, ChannelOrderImporter::IMPORTED.':')));
$stockBAfter = (int) DB::connection(CONN)->table('products')->where('id', $productB)->value('product_stock');

check('at least two store-B children were inside import() at the same instant',
    $racedB['overlap'] >= 2, 'max concurrent: '.$racedB['overlap']);
check('exactly ONE store-B child wrote the order', $wroteB === 1, "imported: {$wroteB}");
check('store B\'s stock moved exactly once under the race', $stockBAfter === $stockBBefore - 2,
    "before {$stockBBefore}, after {$stockBAfter}");
check('no child reported a foreign order id',
    ! in_array(ChannelOrderImporter::ALREADY_IMPORTED.':null', $racedB['answers'], true),
    'answers: '.implode(' ', $racedB['answers']));

/*
 * AND THE LAST WORD ON THE INDEX QUESTION, measured rather than argued: `channel_order_imports`'
 * unique key really does omit the tenant, which is why the fix had to be the predicate and not the
 * index. Asserted so that widening the index later fails HERE, where the Zid consequence is
 * recorded, rather than silently.
 */
$claimUniques = [];

foreach (DB::connection(CONN)->select('SHOW INDEX FROM '.ExternalOrderImport::TABLE) as $index) {
    if ((int) $index->Non_unique === 0 && $index->Key_name !== 'PRIMARY') {
        $claimUniques[$index->Key_name][(int) $index->Seq_in_index] = $index->Column_name;
    }
}

$claimKey = [];

foreach ($claimUniques as $cols) {
    ksort($cols);
    $claimKey = array_values($cols);
}

check('the claim key is the three CHANNEL columns and omits `store_id` -- the premise of section [10]',
    $claimKey === ['channel_code', 'channel_store_id', 'external_order_id'],
    'observed: '.json_encode($claimKey)
    . ' -- if store_id has been added here, re-read ExternalOrderImport\'s header: Zid claims carry'
    . ' NULL there and section [2] shows MySQL accepts many NULLs in a unique index, so Zid would'
    . ' stop deduplicating');

// -------------------------------------------------------------------------------------------------
echo "\n".str_repeat('=', 99)."\n";
printf("%d checks, %d failed\n", $checks, $failed);

if ($failed > 0) {
    echo "\nSOMETHING THE SUITE CANNOT SEE IS WRONG. Re-read the failing section before changing code:\n"
        ."a failure in [2] means the migration header's reasoning is wrong; a failure in [7]-[9] means\n"
        ."the deduplication is not the index and a concurrent import can duplicate a paid order.\n";
}

exit($failed > 0 ? 1 : 0);
