#!/usr/bin/env php
<?php
/**
 * GAP-154 / GAP-171 -- THE MERCHANT ANALYTICS SCREEN'S `GROUP BY` READS, ON THE PRODUCTION ENGINE.
 * =================================================================================================
 *
 * WHY THIS EXISTS. `GAP-154` asks for "a MySQL harness for the screen's GROUP BY reads" and
 * `GAP-171` lists "the analytics screen's GROUP BY breakdowns" among five items with no MySQL
 * evidence and no recorded decision that none is needed. `/analytics` has three grouped reads --
 * `orders.order_source`, and `shetabit_visits.device` / `.referer` / `.url` through
 * `groupedVisits()` -- and the Feature suite can only ever execute them on SQLite, whose collation
 * is BINARY and whose `COUNT(*)` type differs. Three of the four questions below cannot be asked
 * there at all.
 *
 * WHAT IT FOUND ON ITS FIRST RUN, and the reason this file is not a formality. MariaDB 10.11,
 * `ONLY_FULL_GROUP_BY` on, three orders whose `order_source` reads `POS`, `pos`, `pos`:
 *
 *     engine:  [{"bucket":"POS","total":3}]                       ONE case-insensitive group
 *     screen:  "POS (not a source this version knows)"  x3        every POS order relabelled
 *
 * One row carrying a spelling the writers never produce captured the whole group, and the merchant
 * was told three point-of-sale orders came from a source the product does not recognise -- with the
 * count still correct, so the breakdown summed to the order total and looked healthy. SQLite shows
 * two groups and mislabels only the odd row, so the suite could not see it. `sources()` now folds
 * the bucket key before the label lookup; `OrderSourceBreakdownFoldsSpellingsTest` pins the fix on
 * SQLite and section A below pins it here.
 *
 * WHAT IT ALSO MEASURES, so that the next reader does not have to guess:
 *
 *   B. The device breakdown's ROW COUNT is engine-dependent and its labels are not. `WebKit` and
 *      `webkit` are ONE group here and TWO on SQLite. There is no mislabel, because the label IS
 *      the value, so this is recorded rather than changed: the values come from the detector
 *      library's own rule keys, and deciding that two of its spellings are one device is adjacent
 *      to the device-CLASS question `GAP-227(b)(1)` reserves to the owner.
 *
 *   C. The referring-page breakdown agrees across engines BECAUSE of a PHP fold, not by luck.
 *      `https://Google.com/` and `https://google.com/` are one group here and two on SQLite;
 *      `channels()` reduces both to the host `google.com`, so the figure is the same either way.
 *      That is the `MoneyText::buckets()` pattern -- normalise AFTER the engine has grouped -- and
 *      this is the evidence for it.
 *
 *   D. A long URL is NOT truncated into a false group. `max_sort_length` (1024 by default) applies
 *      to sorting BLOB/TEXT values, and the campaign read groups a `mediumText` url column, so the
 *      worry was that two 1,100-byte URLs differing only at the end would collapse into one bucket
 *      here and stay two in the suite. MEASURED: they stay two. Recorded so the question is settled
 *      by a run rather than re-derived from the manual.
 *
 *   E. `COUNT(*)` comes back as an INTEGER through this driver, not a string -- the opposite of
 *      `SUM()` over `DECIMAL(15,2)`, which `verify-gap222-wallet-currency-on-mysql.php` measured as
 *      a string. So `number_format()` over `$row->total` is safe, and that is a measurement rather
 *      than an assumption.
 *
 *   F. Both grouped reads survive `ONLY_FULL_GROUP_BY`, which this script forces ON even though
 *      `config/database.php` sets `strict => false` for mysql. Testing under the stricter mode is
 *      the only direction safe to be wrong in: a query that passes here cannot be broken by a
 *      server whose mode is stricter than ours.
 *
 *   G. The store predicate holds on the real engine. `Order` and `Visit` are both absent from
 *      `config/tenancy.php`'s `scoped_models`, so nothing but the written `where('store_id', ...)`
 *      confines either read -- for any principal, operator included. A second store's orders and
 *      visits are seeded for exactly this.
 *
 * SAFETY. It creates and drops its own database and refuses a name without `verify` in it. Never
 * point it at a development or production server.
 *
 * USAGE
 *   SESSION_DRIVER=array php tests/Support/Security/bin/verify-analytics-breakdowns-on-mysql.php
 *
 * `SESSION_DRIVER=array` is needed only in an environment with no `.env`: `config/session.php`
 * defaults to the `database` driver, and a script that boots the framework with the default
 * connection still pointing at sqlite can touch the session table before this one takes over.
 * The runner passes the same.
 *
 * Exit: 0 = every check held · 1 = a check failed · 2 = a precondition was not met.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

/*
 * `cache.default` is forced to `array` for a reason that has nothing to do with what this script
 * measures. It keeps the DEFAULT connection on sqlite and does its work over a NAMED MySQL
 * connection, while the model cache flushes on any `User` write through the `database` store --
 * whose `connection` is unset, so it falls back to that default and died on the GITIGNORED
 * `database/database.sqlite`, taking the whole run with it. Same remedy and same reason as
 * `verify-report-chart-bodies-on-mysql.php`: the cache store resolves lazily, so setting it after
 * `bootstrap()` is in time, unlike `session.driver`, whose manager is already resolved. `GAP-1405`.
 */
config(['cache.default' => 'array']);

use App\Support\Metrics\MerchantAnalyticsFigures;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$database = getenv('BREAKDOWN_MYSQL_DATABASE') ?: ('analytics_breakdowns_verify_' . getmypid());

if (! preg_match('/verify/i', $database)) {
    fwrite(STDERR, "Refusing a database whose name does not say it is throwaway: {$database}\n");
    exit(2);
}

/*
 * AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST. Laravel's `MySqlConnector::hasSocket()`
 * is `isset && ! empty`, and `getDsn()` then ignores `host` and `port` ENTIRELY -- so without this
 * guard, `BREAKDOWN_MYSQL_HOST=other-server` on a box that happens to have a local socket connected LOCALLY,
 * created and dropped its database there, and reported a measurement of the local server while the
 * operator believed they had measured the remote one. Found by an independent review on 2026-12-01
 * in two sibling scripts and swept across every script that shares the shape. The direction is safe
 * -- it cannot reach a remote production by accident, only fail to leave the box -- which is why
 * this is a correctness fix rather than an alarm. An explicit socket still wins; an explicit host
 * now suppresses the guess; with neither, the guess stands, which is what keeps these runnable with
 * no environment at all.
 */
$socket = getenv('BREAKDOWN_MYSQL_SOCKET');
$hostWasNamed = getenv('BREAKDOWN_MYSQL_HOST') !== false && getenv('BREAKDOWN_MYSQL_HOST') !== '';
if ($socket === false && ! $hostWasNamed) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock'] as $candidate) {
        if (file_exists($candidate)) {
            $socket = $candidate;
            break;
        }
    }
}

$connection = [
    'driver' => 'mysql',
    'host' => getenv('BREAKDOWN_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('BREAKDOWN_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket ?: '',
    'database' => $database,
    'username' => getenv('BREAKDOWN_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('BREAKDOWN_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => false,
];

$bootstrapConnection = $connection;
$bootstrapConnection['database'] = null;

config(['database.connections.bd_bootstrap' => $bootstrapConnection]);
config(['database.connections.bd' => $connection]);

$checks = 0;
$failures = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;

    if ($ok) {
        echo "  ok    {$what}\n";

        return;
    }

    $failures++;
    echo "  FAIL  {$what}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
}

try {
    DB::connection('bd_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('bd_bootstrap')->statement(
        "CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
} catch (\Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: cannot create a throwaway database -- {$e->getMessage()}\n");
    exit(2);
}

$exit = 0;

try {
    config(['database.default' => 'bd']);
    DB::purge('bd');

    echo 'Server: ' . DB::connection('bd')->selectOne('SELECT VERSION() v')->v . "\n";
    echo "Database: {$database}\n";

    /* F. The stricter mode, forced. See the docblock: safe to be wrong in only one direction. */
    DB::connection('bd')->statement("SET SESSION sql_mode = CONCAT(@@sql_mode, ',ONLY_FULL_GROUP_BY')");
    $mode = DB::connection('bd')->selectOne('SELECT @@sql_mode m')->m;
    echo "sql_mode: {$mode}\n\n";

    echo "Running migrations...\n";
    Artisan::call('migrate', ['--database' => 'bd', '--force' => true]);
    echo "  done\n\n";

    $ownerId = DB::table('users')->insertGetId([
        'name' => 'Breakdown owner', 'email' => 'breakdowns@example.test',
        'password' => bcrypt('x'), 'type' => 'admin',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    foreach ([1, 2] as $id) {
        DB::table('stores')->insert([
            'id' => $id, 'name' => 'Breakdown store ' . $id, 'slug' => 'breakdown-store-' . $id,
            'email' => 'bd' . $id . '@example.test', 'theme_id' => 'stylique',
            'created_by' => $ownerId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $orderSeq = 0;
    $order = function (int $storeId, $source) use (&$orderSeq): void {
        $orderSeq++;
        DB::table('orders')->insert([
            'product_order_id' => 'BD-' . $orderSeq, 'product_json' => '[]',
            'product_price' => 0.0, 'delivery_price' => 0.0, 'tax_price' => 0.0, 'coupon_price' => 0.0,
            'final_price' => 10.0, 'currency_code' => 'USD',
            'payment_type' => 'cod', 'payment_status' => 'Paid', 'delivered_status' => 1,
            'order_source' => $source,
            'store_id' => $storeId, 'order_date' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    };

    $visit = function (int $storeId, string $referer, string $device, ?string $url = null): void {
        DB::table(config('visitor.table_name'))->insert([
            'store_id' => $storeId, 'method' => 'GET',
            'url' => $url ?? 'https://shop.test/', 'referer' => $referer,
            'device' => $device, 'platform' => 'Linux', 'browser' => 'Chrome',
            'ip' => '127.0.0.1', 'created_at' => now(), 'updated_at' => now(),
        ]);
    };

    /*
     * THE UPPER-CASE ROW IS INSERTED FIRST, DELIBERATELY. The engine represents a group by the row
     * it reached first, so inserting `POS` first is what makes the defect this script found
     * reproducible -- with `pos` first the group is represented by a spelling the label map knows
     * and the mislabel hides.
     */
    foreach (['POS', 'pos', 'pos'] as $spelling) {
        $order(1, $spelling);
    }

    $order(1, null);          // the absence
    $order(1, '');            // the other absence: two SQL groups, one real meaning
    $order(1, 'storefront');  // a recognised value, untouched
    $order(2, 'pos');         // G: another tenant

    foreach (['https://Google.com/', 'https://google.com/', 'https://google.com/ '] as $referer) {
        $visit(1, $referer, 'WebKit');
    }

    $visit(1, 'https://bing.com/', 'webkit');   // B: the second spelling of one device
    $visit(2, 'https://Google.com/', 'WebKit'); // G: another tenant

    /* D. Two URLs identical for their first 1,100 bytes. */
    $longUrl = 'https://shop.test/?utm_source=' . str_repeat('a', 1100);
    $visit(1, '', 'WebKit', $longUrl . 'ONE');
    $visit(1, '', 'WebKit', $longUrl . 'TWO');

    foreach ([\App\Models\Order::class] as $model) {
        if (method_exists($model, 'flushCache')) {
            (new $model())->flushCache();
        }
    }

    $visitsTable = config('visitor.table_name');

    $grouped = function (string $sql) {
        return DB::connection('bd')->select($sql);
    };

    // ------------------------------------------------------------------ A. order_source

    echo "A. orders.order_source -- 'POS', 'pos', 'pos' plus two absences and one storefront\n";

    $engineSources = $grouped(
        'SELECT order_source AS bucket, COUNT(*) AS total FROM orders WHERE store_id = 1 GROUP BY order_source'
    );

    echo '   engine: ' . json_encode(array_map(fn ($r) => [$r->bucket, $r->total], $engineSources)) . "\n";

    $posGroups = array_values(array_filter(
        $engineSources,
        fn ($r) => is_string($r->bucket) && strtolower(trim($r->bucket)) === 'pos'
    ));

    check('PREMISE: the three spellings of pos are ONE group on this engine (SQLite says two)',
        count($posGroups) === 1 && (int) $posGroups[0]->total === 3,
        json_encode(array_map(fn ($r) => [$r->bucket, $r->total], $posGroups)));

    check('E: COUNT(*) comes back as an integer through this driver, not a string',
        gettype($engineSources[0]->total) === 'integer',
        gettype($engineSources[0]->total));

    $figures = MerchantAnalyticsFigures::forStore(1, 'USD');

    $digits = static fn (string $value): string => (string) preg_replace('/[^0-9]/u', '', $value);

    $sourceRows = [];
    foreach ($figures['sources']['rows'] as $row) {
        $sourceRows[$row['label']] = $digits($row['count']);
    }

    echo '   screen: ' . json_encode($sourceRows, JSON_UNESCAPED_UNICODE) . "\n";

    check('the three point-of-sale orders are ONE row named "Point of sale", with 3',
        ($sourceRows[__('Point of sale')] ?? null) === '3',
        json_encode($sourceRows, JSON_UNESCAPED_UNICODE)
        . ' -- before the fold this read "POS (not a source this version knows)": one hand-written '
        . 'row relabelled every point-of-sale order, and the count stayed right');

    check('no row claims the source is unrecognised',
        ! array_key_exists(__(':value (not a source this version knows)', ['value' => 'POS']), $sourceRows)
        && ! array_key_exists(__(':value (not a source this version knows)', ['value' => 'pos']), $sourceRows),
        implode(' | ', array_keys($sourceRows)));

    check('NULL and the empty string fold into ONE absence row, with 2',
        ($sourceRows[__('Source not recorded (placed before this was tracked)')] ?? null) === '2',
        json_encode($sourceRows, JSON_UNESCAPED_UNICODE));

    check('G: the other tenant\'s order is not in this store\'s channel breakdown',
        ($sourceRows[__('Storefront')] ?? null) === '1' && array_sum(array_map('intval', $sourceRows)) === 6,
        'rows sum to ' . array_sum(array_map('intval', $sourceRows)) . ', store 1 placed 6 orders');

    // ------------------------------------------------------------------ B. device

    echo "\nB. shetabit_visits.device -- 'WebKit' and 'webkit'\n";

    $engineDevices = $grouped(
        'SELECT device AS bucket, COUNT(*) AS total FROM ' . $visitsTable . ' WHERE store_id = 1 GROUP BY device'
    );

    echo '   engine: ' . json_encode(array_map(fn ($r) => [$r->bucket, $r->total], $engineDevices)) . "\n";

    check('the two spellings are ONE group here, where SQLite gives two -- recorded, not changed',
        count($engineDevices) === 1 && (int) $engineDevices[0]->total === 6,
        json_encode(array_map(fn ($r) => [$r->bucket, $r->total], $engineDevices)));

    $deviceRows = [];
    foreach ($figures['devices']['rows'] as $row) {
        $deviceRows[$row['label']] = $digits($row['count']);
    }

    echo '   screen: ' . json_encode($deviceRows, JSON_UNESCAPED_UNICODE) . "\n";

    check('the breakdown names the device by its own value and loses no visit',
        array_sum(array_map('intval', $deviceRows)) === 6,
        json_encode($deviceRows, JSON_UNESCAPED_UNICODE) . ' -- store 1 logged 6 visits');

    // ------------------------------------------------------------------ C. referer

    echo "\nC. shetabit_visits.referer -- three spellings of one host\n";

    $engineReferers = $grouped(
        'SELECT referer AS bucket, COUNT(*) AS total FROM ' . $visitsTable . ' WHERE store_id = 1 GROUP BY referer'
    );

    echo '   engine: ' . json_encode(array_map(fn ($r) => [$r->bucket, $r->total], $engineReferers)) . "\n";

    $googleGroups = array_values(array_filter(
        $engineReferers,
        fn ($r) => is_string($r->bucket) && stripos($r->bucket, 'google') !== false
    ));

    check('PREMISE: the three spellings of one referring host are ONE group here',
        count($googleGroups) === 1 && (int) $googleGroups[0]->total === 3,
        json_encode(array_map(fn ($r) => [$r->bucket, $r->total], $googleGroups)));

    $channelRows = [];
    foreach ($figures['channels']['rows'] as $row) {
        $channelRows[$digits($row['label']) === '' ? $row['label'] : $row['label']] = $digits($row['count']);
    }

    echo '   screen: ' . json_encode($channelRows, JSON_UNESCAPED_UNICODE) . "\n";

    $googleLabel = null;
    foreach (array_keys($channelRows) as $label) {
        if (stripos($label, 'google') !== false) {
            $googleLabel = $label;
        }
    }

    check('the screen reduces them to ONE host row with 3, which is what makes the two engines agree',
        $googleLabel !== null && $channelRows[$googleLabel] === '3',
        json_encode($channelRows, JSON_UNESCAPED_UNICODE));

    check('G: the other tenant\'s visit is not in this store\'s referring-page breakdown',
        array_sum(array_map('intval', $channelRows)) === 6,
        'rows sum to ' . array_sum(array_map('intval', $channelRows)) . ', store 1 logged 6 visits');

    // ------------------------------------------------------------------ D. long urls

    echo "\nD. shetabit_visits.url -- two 1,100-byte URLs differing only at the end\n";

    $engineUrls = $grouped(
        'SELECT url AS bucket, COUNT(*) AS total FROM ' . $visitsTable . ' WHERE store_id = 1 GROUP BY url'
    );

    $longGroups = array_values(array_filter(
        $engineUrls,
        fn ($r) => is_string($r->bucket) && strlen($r->bucket) > 1000
    ));

    echo '   engine: ' . count($longGroups) . " long group(s), lengths "
        . json_encode(array_map(fn ($r) => [strlen($r->bucket), $r->total], $longGroups)) . "\n";

    check('GROUP BY does NOT truncate a long TEXT value into a false group (max_sort_length)',
        count($longGroups) === 2,
        'the two 1,100-byte URLs collapsed into ' . count($longGroups) . ' group(s), so the '
        . 'campaign breakdown would merge distinct landing pages on this engine and not in the suite');

    // ------------------------------------------------------------------ E. the LIKE read

    /*
     * E. `P05-06`'s Gap asks for "a MySQL harness for the screen's own GROUP BY **and LIKE** reads,
     * which have run on SQLite only", and `GAP-154` repeats the GROUP BY half. Sections A to D
     * answered the GROUP BY half; this one answers the LIKE half, which nothing covered until
     * 2026-12-01 -- the word `LIKE` did not appear in this file.
     *
     * THE ONLY `LIKE` ON THIS SCREEN is `campaigns()`'s coarse pre-filter: `groupedVisits(...,
     * 'url', MAX+1, '%utm%')`, which becomes `where('url','like','%utm%')`. Its own docblock calls
     * it "A SUPERSET, DELIBERATELY ... it narrows the READ and decides nothing: the caller parses
     * what comes back". Three things about that are engine-dependent and none was measured:
     *
     *   E1/E2. `LIKE` under this collation is case-INSENSITIVE, so a link written `?UTM_SOURCE=`
     *          passes the pre-filter -- and `campaignTags()` reads `$parameters['utm_source']`,
     *          a case-SENSITIVE PHP array key, so it is then dropped. The superset really is
     *          wider than the parse, and it spends a ROW-CAP slot on a row that cannot survive.
     *          Measured rather than assumed, in both halves.
     *   E3/E4. THE FINDING. `GROUP BY url` folds case under a `_ci` collation, so
     *          `?utm_source=newsletter&utm_campaign=Spring` and the same link with `spring` are
     *          ONE group HERE and TWO on SQLite -- and `campaigns()` keys its PHP buckets on the
     *          value the engine handed back, which is whichever spelling the engine reached
     *          first. So the campaign breakdown's ROW COUNT and its LABELS are engine-dependent:
     *          one row reading 2 here, two rows reading 1 each in the suite.
     *
     *          This is the `GAP-227` shape -- a case-insensitive group represented by the first
     *          row's spelling -- in a second breakdown. It is RECORDED rather than changed, for
     *          the reason section B gives for the device breakdown: the label IS the value, a
     *          visitor wrote it, and deciding that two spellings are one campaign is a judgement
     *          about the merchant's data and not a dialect fact. What matters for the project is
     *          that `sources()` folds its bucket key and `channels()` reduces to a host -- both
     *          agree across engines by construction -- while `campaigns()` does NEITHER, and
     *          nothing said so. A suite test asserting two campaign rows is therefore green and
     *          wrong about production.
     *   E5.    The docblock's own example, measured: `/products/autumn-outmoded-hat` carries
     *          "utm" inside a word, passes the pre-filter and is dropped by the parse.
     *   E6.    The store predicate holds on the real engine for this read too -- and this ASSERTS AN
     *          EXISTING CONTROL rather than introducing one, which is how it should be described.
     *          `groupedVisits()` already carries the explicit `where('store_id', ...)`, and it must:
     *          `shetabit_visits` is not in `config/tenancy.php`'s `scoped_models`, so no global
     *          scope adds one for anybody, operator included. What was unmeasured is whether it
     *          still confines the read under a `_ci` collation that folds the grouped values. It is
     *          non-vacuous because E3/E4 are its positive control -- they prove this store's own
     *          tagged rows DO reach the breakdown, so E6 cannot pass by the panel being empty.
     */
    echo "\nE. The screen's only LIKE read -- campaigns()'s `%utm%` pre-filter\n";

    $visit(1, '', 'WebKit', 'https://shop.test/?utm_source=newsletter&utm_campaign=Spring');
    $visit(1, '', 'WebKit', 'https://shop.test/?utm_source=newsletter&utm_campaign=spring');
    $visit(1, '', 'WebKit', 'https://shop.test/?UTM_SOURCE=newsletter&UTM_CAMPAIGN=winter');
    $visit(1, '', 'WebKit', 'https://shop.test/products/autumn-outmoded-hat');
    $visit(2, '', 'WebKit', 'https://shop.test/?utm_source=othertenant&utm_campaign=leak');

    $preFiltered = $grouped(
        'SELECT url AS bucket, COUNT(*) AS total FROM ' . $visitsTable
        . " WHERE store_id = 1 AND url LIKE '%utm%' GROUP BY url"
    );
    $preFilteredUrls = array_map(fn ($r) => (string) $r->bucket, $preFiltered);
    $shortPreFiltered = array_values(array_filter($preFilteredUrls, fn ($u) => strlen($u) < 200));

    echo '   pre-filter matched ' . count($preFiltered) . " group(s); the short ones:\n";
    foreach ($shortPreFiltered as $u) {
        echo '     ' . $u . "\n";
    }

    check('E1 PREMISE: LIKE \'%utm%\' is case-INSENSITIVE here -- the ?UTM_SOURCE= link IS matched',
        count(array_filter($shortPreFiltered, fn ($u) => str_contains($u, 'UTM_SOURCE'))) === 1,
        json_encode($shortPreFiltered));

    check('E5 and a URL carrying "utm" inside a word (autumn) is matched too -- the superset the docblock claims',
        count(array_filter($shortPreFiltered, fn ($u) => str_contains($u, 'autumn'))) === 1,
        json_encode($shortPreFiltered));

    $springGroups = array_values(array_filter(
        $preFilteredUrls,
        fn ($u) => stripos($u, 'utm_campaign=spring') !== false
    ));

    check('E3 THE FINDING: the two case spellings of one campaign are ONE group on this engine',
        count($springGroups) === 1,
        json_encode($springGroups) . ' -- SQLite\'s BINARY grouping gives TWO, so the row count differs by engine');

    foreach ([\App\Models\Order::class, \Shetabit\Visitor\Models\Visit::class] as $model) {
        if (class_exists($model) && method_exists($model, 'flushCache')) {
            (new $model())->flushCache();
        }
    }

    $figuresE = MerchantAnalyticsFigures::forStore(1, 'USD');

    $campaignRows = [];
    foreach ($figuresE['campaigns']['rows'] as $row) {
        $campaignRows[preg_replace('/[\x{2066}-\x{2069}]/u', '', $row['label'])] = $digits($row['count']);
    }

    echo '   screen: ' . json_encode($campaignRows, JSON_UNESCAPED_UNICODE) . "\n";

    $springLabels = array_values(array_filter(array_keys($campaignRows), fn ($l) => stripos($l, 'spring') !== false));

    check('E4 so the screen shows ONE campaign row for the two spellings, carrying the engine\'s count of 2',
        count($springLabels) === 1 && $campaignRows[$springLabels[0]] === '2',
        json_encode($campaignRows, JSON_UNESCAPED_UNICODE)
        . ' -- campaigns() keys its PHP buckets on the value the engine returned, and does NOT fold '
        . 'like sources() or reduce like channels(), so this row is engine-dependent');

    check('E2 the ?UTM_SOURCE= link passed the LIKE and is DROPPED by the case-sensitive parse',
        count(array_filter(array_keys($campaignRows), fn ($l) => stripos($l, 'winter') !== false)) === 0,
        json_encode($campaignRows, JSON_UNESCAPED_UNICODE)
        . ' -- campaignTags() reads $parameters[\'utm_source\'], so the uppercase spelling spends a '
        . 'row-cap slot and yields nothing');

    check('E5b and the autumn URL yields no campaign row either',
        count(array_filter(array_keys($campaignRows), fn ($l) => stripos($l, 'autumn') !== false)) === 0,
        json_encode($campaignRows, JSON_UNESCAPED_UNICODE));

    check('E6 G: the other tenant\'s tagged landing is not in this store\'s campaign breakdown',
        count(array_filter(array_keys($campaignRows), fn ($l) => stripos($l, 'othertenant') !== false)) === 0
        && count(array_filter(array_keys($campaignRows), fn ($l) => stripos($l, 'leak') !== false)) === 0,
        json_encode($campaignRows, JSON_UNESCAPED_UNICODE));

    echo "\n{$checks} checks, {$failures} failed\n";
    $exit = $failures > 0 ? 1 : 0;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nUNEXPECTED: " . get_class($e) . ': ' . $e->getMessage() . "\n");
    fwrite(STDERR, substr($e->getTraceAsString(), 0, 1800) . "\n");
    $exit = 1;
} finally {
    try {
        DB::purge('bd');
        DB::connection('bd_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
        echo "Dropped {$database}\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, "WARNING: could not drop {$database} -- {$e->getMessage()}\n");
    }
}

exit($exit);
