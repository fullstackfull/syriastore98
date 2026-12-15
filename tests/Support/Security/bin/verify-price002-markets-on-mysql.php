#!/usr/bin/env php
<?php

/**
 * `PRICE-002` — THE MARKET AXIS, VERIFIED ON A REAL MariaDB/MySQL.
 * =================================================================================================
 *
 * The sibling of `verify-price002-migration-on-mysql.php`, for the fourth axis of
 * «قوائم أسعار للجملة والشرائح والأسواق والقنوات». It performs NO production migration: it creates
 * its own throwaway database, uses only that, and drops it before it exits. It refuses a database
 * name that does not say it is throwaway.
 *
 * WHY A SCRIPT AND NOT A TEST — the three questions here cannot be asked on SQLite:
 *
 *   1. WHAT `SHOW CREATE TABLE` REALLY SAYS, so `StoreMarketSchema::MEASURED` and
 *      `PriceListSchema::MEASURED_WITH_MARKET` are MEASUREMENTS rather than transcriptions of the
 *      migrations. SQLite has no `SHOW CREATE TABLE` at all.
 *   2. WHETHER THE UNIQUE KEY REALLY REFUSES A DUPLICATE HANDLE per store and really PERMITS the
 *      same handle in another store. `MarketDirectory::create()` checks first in PHP, so a test
 *      against a checked path proves the check, not the index; this inserts straight past the
 *      directory to make the ENGINE answer.
 *   3. WHETHER A NULL `market_id` STILL MATCHES on a real engine. SQLite's NULL handling in an
 *      `OR` branch happens to agree, but the predicate that prices every pre-market row is worth
 *      measuring on the engine that will run it.
 *
 * `tests/Feature/Commerce/Price002MarketAxisTest` holds the halves the suite CAN assert on SQLite:
 * the resolver's identity across surfaces, the session pin, and the specificity order.
 *
 * Run (socket auto-discovered; MariaDB's root is unix-socket auth, so pass the socket):
 *   php tests/Support/Security/bin/verify-price002-markets-on-mysql.php
 */

use App\Support\Commerce\MarketDirectory;
use App\Support\Commerce\PriceListReader;
use App\Support\Database\PriceListSchema;
use App\Support\Database\StoreMarketSchema;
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

$database = getenv('PRICE002_MYSQL_DATABASE') ?: 'price002_markets_verify';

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

    check('the migration set completed and built store_markets', Schema::hasTable('store_markets'));
    check('and price_lists carries the market column', Schema::hasColumn('price_lists', 'market_id'));

    $ddl = $conn->selectOne('SHOW CREATE TABLE `store_markets`')->{'Create Table'};
    echo "\n--- SHOW CREATE TABLE store_markets ---\n{$ddl}\n---\n";

    $priceDdl = $conn->selectOne('SHOW CREATE TABLE `price_lists`')->{'Create Table'};
    echo "\n--- SHOW CREATE TABLE price_lists ---\n{$priceDdl}\n---\n\n";

    check('StoreMarketSchema::differences() is empty -- MEASURED matches the server byte-for-byte',
        StoreMarketSchema::differences('price002') === []);
    foreach (StoreMarketSchema::differences('price002') as $d) {
        echo "    - {$d}\n";
    }

    check('PriceListSchema::differences() is empty against the WITH-MARKET shape',
        PriceListSchema::differences('price002') === []);
    foreach (PriceListSchema::differences('price002') as $d) {
        echo "    - {$d}\n";
    }
    echo '  (PriceListSchema notes: ' . implode(' | ', PriceListSchema::notes()) . ")\n";

    // ───────────────────────────────── [B] the UNIQUE key, asked of the ENGINE and not the directory
    echo "\n[B] THE (store_id, code) UNIQUE KEY -- asked of the engine, past the PHP check\n";

    $storeA = 4242;
    $storeB = 7777;

    $gulfA = MarketDirectory::create($storeA, 'Gulf', 'gulf', true);
    check('store A creates "Gulf" and gets an id', $gulfA > 0);
    check('and it is the store default', MarketDirectory::defaultFor($storeA) === $gulfA);

    $gulfB = MarketDirectory::create($storeB, 'الخليج', 'gulf', true);
    check('store B creates its OWN "gulf" -- the handle is unique PER STORE, not globally', $gulfB > 0);
    check('and store B\'s default is store B\'s row, not store A\'s',
        MarketDirectory::defaultFor($storeB) === $gulfB && $gulfB !== $gulfA);

    $engineRefused = false;
    try {
        // STRAIGHT PAST MarketDirectory::create(), which checks in PHP first. The point is to make
        // the INDEX answer: a bug that removed the PHP check must still be refused by the engine.
        $conn->table('store_markets')->insert([
            'store_id' => $storeA, 'name' => 'Gulf again', 'code' => 'gulf',
            'is_default' => 0, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    } catch (Throwable $e) {
        $engineRefused = str_contains(strtolower($e->getMessage()), 'duplicate');
    }
    check('the ENGINE refuses a second `gulf` in store A (Duplicate entry on the unique key)', $engineRefused);

    // ───────────────────────────────── [C] exactly one default per store, enforced in code
    echo "\n[C] ONE DEFAULT PER STORE (code-enforced; a partial unique index is not portable)\n";

    $levantA = MarketDirectory::create($storeA, 'Levant', 'levant');
    check('store A creates a second market, NOT default', $levantA > 0
        && MarketDirectory::defaultFor($storeA) === $gulfA);

    check('making it the default succeeds', MarketDirectory::makeDefault($storeA, $levantA));
    check('and the store now has EXACTLY ONE default row',
        (int) $conn->table('store_markets')->where('store_id', $storeA)->where('is_default', 1)->count() === 1);
    check('which is the new one', MarketDirectory::defaultFor($storeA) === $levantA);
    check('and store B\'s default was not touched', MarketDirectory::defaultFor($storeB) === $gulfB);

    check('a market of ANOTHER store cannot be made this store\'s default',
        MarketDirectory::makeDefault($storeA, $gulfB) === false);
    check('and store A\'s default is still its own', MarketDirectory::defaultFor($storeA) === $levantA);

    check('knows() refuses another store\'s market', MarketDirectory::knows($storeA, $gulfB) === false);
    check('and accepts its own', MarketDirectory::knows($storeA, $gulfA));

    // ───────────────────────────────── [D] the reader: NULL still means every market
    echo "\n[D] THE READER -- a NULL market_id still matches, on the real engine\n";

    $product = 909090;
    $segment = 55;

    $conn->table('price_lists')->insert([
        // The row shape that existed BEFORE this axis: market_id NULL. It must keep pricing.
        ['store_id' => $storeA, 'product_id' => $product, 'variant_id' => 0, 'customer_group_id' => null,
         'market_id' => null, 'unit_price' => 60.0000, 'is_active' => 1, 'priority' => 0,
         'created_at' => now(), 'updated_at' => now()],
        // Gulf's own list price.
        ['store_id' => $storeA, 'product_id' => $product, 'variant_id' => 0, 'customer_group_id' => null,
         'market_id' => $gulfA, 'unit_price' => 52.0000, 'is_active' => 1, 'priority' => 0,
         'created_at' => now(), 'updated_at' => now()],
        // A wholesale contract with segment 55, in every market.
        ['store_id' => $storeA, 'product_id' => $product, 'variant_id' => 0, 'customer_group_id' => $segment,
         'market_id' => null, 'unit_price' => 49.9900, 'is_active' => 1, 'priority' => 0,
         'created_at' => now(), 'updated_at' => now()],
        // The same segment's Gulf rate -- the most specific row there is.
        ['store_id' => $storeA, 'product_id' => $product, 'variant_id' => 0, 'customer_group_id' => $segment,
         'market_id' => $gulfA, 'unit_price' => 44.5000, 'is_active' => 1, 'priority' => 0,
         'created_at' => now(), 'updated_at' => now()],
    ]);

    $nothing = PriceListReader::rateFor($storeA, $product, 0, [], null);
    check('with NO market and NO segment the every-market row prices: 60.00 (today\'s charge, unchanged)',
        $nothing !== null && abs($nothing->unitPrice() - 60.00) < 0.0001
        && $nothing->isStoreWide() && $nothing->appliesToEveryMarket());

    $inGulf = PriceListReader::rateFor($storeA, $product, 0, [], $gulfA);
    check('in Gulf with no segment: 52.00 (market 1 beats every-market 0)',
        $inGulf !== null && abs($inGulf->unitPrice() - 52.00) < 0.0001 && $inGulf->marketId() === $gulfA);

    $segmentEverywhere = PriceListReader::rateFor($storeA, $product, 0, [$segment], null);
    check('segment 55 outside Gulf: 49.99 (segment 2 beats every-market 0)',
        $segmentEverywhere !== null && abs($segmentEverywhere->unitPrice() - 49.99) < 0.0001
        && $segmentEverywhere->customerGroupId() === $segment && $segmentEverywhere->appliesToEveryMarket());

    $segmentInGulf = PriceListReader::rateFor($storeA, $product, 0, [$segment], $gulfA);
    check('segment 55 in Gulf: 44.50 (segment+market 3 beats everything)',
        $segmentInGulf !== null && abs($segmentInGulf->unitPrice() - 44.50) < 0.0001
        && $segmentInGulf->customerGroupId() === $segment && $segmentInGulf->marketId() === $gulfA);

    $inLevant = PriceListReader::rateFor($storeA, $product, 0, [], $levantA);
    check('in Levant, which has no row: 60.00 -- a market never inherits ANOTHER market\'s rate',
        $inLevant !== null && abs($inLevant->unitPrice() - 60.00) < 0.0001 && $inLevant->appliesToEveryMarket());

    check('THE COMMERCIAL RULE: segment-everywhere (49.99) beats Gulf-for-everyone (52.00), so a '
        . 'regional list price never overrides a named segment\'s contract',
        abs(PriceListReader::rateFor($storeA, $product, 0, [$segment], $gulfA)->unitPrice() - 44.50) < 0.0001
        && abs($segmentEverywhere->unitPrice() - 49.99) < 0.0001
        && $segmentEverywhere->unitPrice() < $inGulf->unitPrice());

    // THE STORE-WIDE/PUBLIC ENTRY POINT must carry no market at all.
    check('storeWideUnitPriceFor() answers 60.00 -- the public/SEO/POS price is the every-market one',
        abs((float) PriceListReader::storeWideUnitPriceFor($storeA, $product, 0) - 60.00) < 0.0001);

    // TENANCY: store B must never see store A's rows, market id or not.
    $conn->table('price_lists')->insert([
        'store_id' => $storeB, 'product_id' => $product, 'variant_id' => 0, 'customer_group_id' => null,
        'market_id' => $gulfB, 'unit_price' => 1.0000, 'is_active' => 1, 'priority' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    check('store B\'s 1.00 Gulf row does not resolve for store A',
        abs(PriceListReader::rateFor($storeA, $product, 0, [], $gulfA)->unitPrice() - 52.00) < 0.0001);
    check('and store A\'s market id does not resolve a row for store B',
        PriceListReader::rateFor($storeB, $product, 0, [], $gulfA) === null);

    // ───────────────────────────────── [E] deleting a market returns its rows to store-wide
    echo "\n[E] DELETING A MARKET -- its price rows FALL BACK, they do not vanish and do not block\n";

    $before = (int) $conn->table('price_lists')->where('store_id', $storeA)->count();
    check('MarketDirectory::delete() succeeds with no foreign-key refusal',
        MarketDirectory::delete($storeA, $gulfA));
    check('the market row is gone',
        (int) $conn->table('store_markets')->where('id', $gulfA)->count() === 0);
    check('EVERY price row survived -- a merchant\'s prices are not deleted by tidying a region list',
        (int) $conn->table('price_lists')->where('store_id', $storeA)->count() === $before);
    check('and the two Gulf rows now read market_id IS NULL, i.e. every market',
        (int) $conn->table('price_lists')->where('store_id', $storeA)->whereNull('market_id')->count() === 4);
    check('store B\'s Gulf row was NOT touched (the fallback names store_id too)',
        (int) $conn->table('price_lists')->where('store_id', $storeB)->whereNotNull('market_id')->count() === 1);

    // After the fallback the formerly-Gulf rates apply everywhere, so the cheapest segment row wins.
    $afterDelete = PriceListReader::rateFor($storeA, $product, 0, [$segment], null);
    check('after the delete the segment resolves 44.50 -- the rate survived, it just lost its region',
        $afterDelete !== null && abs($afterDelete->unitPrice() - 44.50) < 0.0001);

    // ───────────────────────────────── [F] the handle normaliser
    echo "\n[F] THE HANDLE NORMALISER\n";
    check('"  Gulf States " -> "gulf-states"', MarketDirectory::normaliseCode('  Gulf States ') === 'gulf-states');
    check('"EU/EEA" -> "eu-eea"', MarketDirectory::normaliseCode('EU/EEA') === 'eu-eea');
    check('"---" -> "" (refused as empty, not stored as hyphens)', MarketDirectory::normaliseCode('---') === '');
    check('create() refuses an empty handle', MarketDirectory::create($storeA, 'No handle', '---') === 0);
} catch (Throwable $e) {
    echo "  EXCEPTION: {$e->getMessage()}\n";
    echo "  " . $e->getFile() . ':' . $e->getLine() . "\n";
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
