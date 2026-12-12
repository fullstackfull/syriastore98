#!/usr/bin/env php
<?php

/**
 * `PRICE-002` / `GAP-186` — THE `price_lists` MIGRATION AND READER, VERIFIED ON A REAL MariaDB/MySQL.
 * =================================================================================================
 *
 * The owner lifted the J18/GAP-346 reservation on 2026-12-12 and authorised *"additive dev/test
 * schema + migrations; PRODUCTION migration execution is NOT authorized."* This script performs NO
 * production migration: it creates its own throwaway database, uses only that, and drops it before
 * it exits. It refuses a database name that does not say it is throwaway.
 *
 * WHY A SCRIPT AND NOT A TEST: the suite runs on SQLite `:memory:`, where type affinity makes
 * `decimal(14,4)` a suggestion — CLAUDE.md records that as how P01-SEC-13 survived — and
 * `TestDatabaseGuard` aborts any PHPUnit run pointed at MySQL. The questions here are about the
 * PRODUCTION DRIVER: what `SHOW CREATE TABLE` really says (so `PriceListSchema::MEASURED` is a
 * MEASUREMENT, not a transcription of the migration), and whether the reader resolves the store-wide
 * row, the customer-group row and the tenant predicate on a real engine with a real decimal column.
 *
 * `tests/Unit/Database` / `tests/Feature/Commerce/Price002FirstPartyPriceListTest` hold the halves
 * the suite CAN assert on SQLite.
 *
 * Run (socket auto-discovered; MariaDB's root is unix-socket auth, so pass the socket):
 *   php tests/Support/Security/bin/verify-price002-migration-on-mysql.php
 */

use App\Support\Commerce\PriceListReader;
use App\Support\Database\PriceListSchema;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$pass = 0;
$fail = 0;
function check(string $label, bool $ok): void
{
    global $pass, $fail;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . "\n";
    $ok ? $pass++ : $fail++;
}

$database = getenv('PRICE002_MYSQL_DATABASE') ?: 'price002_verify';

if (! preg_match('/(fresh|verify)/i', $database)) {
    fwrite(STDERR, "Refusing a database whose name says nothing about being throwaway: {$database}\n");
    exit(2);
}

$socket = getenv('PRICE002_MYSQL_SOCKET');
$hostWasNamed = getenv('PRICE002_MYSQL_HOST') !== false && getenv('PRICE002_MYSQL_HOST') !== '';
if ($socket === false && ! $hostWasNamed) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock', '/var/lib/mysql/mysql.sock'] as $candidate) {
        if (file_exists($candidate)) {
            $socket = $candidate;
            echo "using the unix socket at {$candidate}\n";
            break;
        }
    }
}

$connection = [
    'driver' => 'mysql',
    'host' => getenv('PRICE002_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('PRICE002_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket ?: '',
    'database' => $database,
    'username' => getenv('PRICE002_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('PRICE002_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => false,
];

$bootstrap = $connection;
$bootstrap['database'] = null;
config(['database.connections.price002_root' => $bootstrap]);
config(['database.connections.price002' => $connection]);
config(['database.default' => 'price002']);
config(['cache.default' => 'array']);
\Illuminate\Support\Facades\Cache::forgetDriver('database');

$root = DB::connection('price002_root');

try {
    $root->statement("DROP DATABASE IF EXISTS `{$database}`");
    $root->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: could not create a throwaway database -- {$e->getMessage()}\n");
    exit(2);
}

$conn = DB::connection('price002');
echo "server  : " . $conn->selectOne('SELECT VERSION() AS v')->v . "\n";
echo "database: {$database}\n\n";

try {
    // ───────────────────────────────── [A] fresh install, structure MEASURED from the server
    echo "[A] FRESH INSTALL -- the full migration set on a real engine\n";
    Artisan::call('migrate', ['--force' => true, '--database' => 'price002']);

    check('the migration set completed and built price_lists', Schema::hasTable('price_lists'));
    check('and customer_segment_members (the reader resolves segments from it)',
        Schema::hasTable('customer_segment_members'));

    $ddl = $conn->selectOne('SHOW CREATE TABLE `price_lists`')->{'Create Table'};
    echo "\n--- SHOW CREATE TABLE price_lists ---\n{$ddl}\n---\n\n";

    check('PriceListSchema::differences() is empty -- MEASURED matches the server byte-for-byte',
        PriceListSchema::differences('price002') === []);
    if (PriceListSchema::differences('price002') !== []) {
        echo "  DIFFERENCES:\n";
        foreach (PriceListSchema::differences('price002') as $d) {
            echo "    - {$d}\n";
        }
        echo "  (update PriceListSchema::MEASURED to the SHOW CREATE TABLE above, re-measured.)\n";
    }

    // ───────────────────────────────── [B] the reader on a real decimal column
    echo "\n[B] THE READER ON A REAL ENGINE\n";

    $storeA = 4242;
    $storeB = 7777;
    $product = 909090;
    $segment = 55;

    $conn->table('price_lists')->insert([
        ['store_id' => $storeA, 'product_id' => $product, 'variant_id' => 0, 'customer_group_id' => null,
         'unit_price' => 60.0000, 'is_active' => 1, 'priority' => 0, 'created_at' => now(), 'updated_at' => now()],
        ['store_id' => $storeA, 'product_id' => $product, 'variant_id' => 0, 'customer_group_id' => $segment,
         'unit_price' => 49.9900, 'is_active' => 1, 'priority' => 0, 'created_at' => now(), 'updated_at' => now()],
        ['store_id' => $storeB, 'product_id' => $product, 'variant_id' => 0, 'customer_group_id' => null,
         'unit_price' => 1.0000, 'is_active' => 1, 'priority' => 0, 'created_at' => now(), 'updated_at' => now()],
    ]);

    $storeWide = PriceListReader::rateFor($storeA, $product, 0, []);
    check('store A resolves the store-wide 60.00 with no groups',
        $storeWide !== null && abs($storeWide->unitPrice() - 60.00) < 0.0001 && $storeWide->isStoreWide());

    $inGroup = PriceListReader::rateFor($storeA, $product, 0, [$segment]);
    check('a member of segment 55 resolves 49.99 (most specific wins, real decimal round-trip)',
        $inGroup !== null && abs($inGroup->unitPrice() - 49.99) < 0.0001 && $inGroup->customerGroupId() === $segment);

    $otherGroup = PriceListReader::rateFor($storeA, $product, 0, [999]);
    check('a non-member falls back to the store-wide 60.00',
        $otherGroup !== null && abs($otherGroup->unitPrice() - 60.00) < 0.0001 && $otherGroup->isStoreWide());

    // TENANCY: store B's 1.00 row must never resolve for store A.
    check('store B\'s row does not resolve for store A (the store_id predicate isolates tenants)',
        abs(PriceListReader::rateFor($storeA, $product, 0, [])->unitPrice() - 60.00) < 0.0001);
    check('and a store with no rows resolves nothing',
        PriceListReader::rateFor(5151, $product, 0, []) === null);

    // J17 discipline: a stored 0 is not a configured price, even on a real NOT NULL DEFAULT column.
    $conn->table('price_lists')->insert([
        'store_id' => 6060, 'product_id' => $product, 'variant_id' => 0, 'customer_group_id' => null,
        'unit_price' => 0.0000, 'is_active' => 1, 'priority' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    check('a stored 0 unit_price is "not configured" (J17), so the reader answers null',
        PriceListReader::rateFor(6060, $product, 0, []) === null);
} catch (Throwable $e) {
    echo "  EXCEPTION: {$e->getMessage()}\n";
    $fail++;
} finally {
    try {
        $root->statement("DROP DATABASE IF EXISTS `{$database}`");
        echo "\ndropped throwaway database {$database}\n";
    } catch (Throwable $e) {
        fwrite(STDERR, "WARNING: could not drop {$database} -- {$e->getMessage()}\n");
    }
}

echo "\n{$pass} checks passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
