#!/usr/bin/env php
<?php
/**
 * `J74` / `INV-004` -- RUN the prepared legacy-backorder backfill in DEV/TEST, on a real engine,
 * and measure whether its central claim survives contact with one.
 *
 * ================================================================================================
 * WHY THIS EXISTS, AND WHY IT IS A SCRIPT RATHER THAN A TEST
 * ================================================================================================
 *
 * `database/migrations/_j74_pending/0001_draft_make_legacy_backorder_choice_explicit.php.draft`
 * has been PREPARED and never executed -- "not applied anywhere, including development", in its
 * own README's words. CLAUDE.md's standing rule is that *a prepared migration is not an executed
 * migration*, so the preparation on its own establishes nothing about what the statement does.
 *
 * It cannot be executed by the test suite. The suite runs on SQLite `:memory:` and
 * `tests/Support/TestDatabaseGuard.php` aborts any PHPUnit run whose connection is not sqlite --
 * and SQLite is precisely the engine that cannot answer the question below, because string
 * comparison there is byte-exact and MySQL's is not.
 *
 * ================================================================================================
 * THE CLAIM UNDER TEST, QUOTED FROM THE DRAFT
 * ================================================================================================
 *
 *     "The shipped reader already refuses an oversell on every row this migration would rewrite.
 *      So the migration changes NO BEHAVIOUR AT ALL on the day it runs; what it changes is the
 *      stored record."
 *
 * That is the whole basis on which the backfill is safe to run, and it is a claim about the
 * agreement between two predicates that are written in different languages:
 *
 *   the reader      `BackorderPolicy::recognised()`  --  trim(), then in_array(..., strict):
 *                                                        byte-exact and case-SENSITIVE, and it
 *                                                        ignores leading AND trailing whitespace.
 *   the migration   `... orWhereNotIn('stock_order_status', [...])`  --  resolved by the SERVER,
 *                                                        under the column's collation: case-
 *                                                        INSENSITIVE on a `_ci` column, and under
 *                                                        a PAD SPACE collation it ignores TRAILING
 *                                                        whitespace while never ignoring LEADING
 *                                                        whitespace.
 *
 * Two predicates that disagree about whitespace and case cannot both be "the set of rows nobody
 * chose". Where they disagree, the migration rewrites a row whose oversell verdict then CHANGES --
 * which is the one thing the draft says cannot happen. This script drives every stored shape
 * through both predicates, before and after a real `up()`, and reports each disagreement.
 *
 * ================================================================================================
 * WHAT IT DOES NOT DO
 * ================================================================================================
 *
 * It does not touch production, and it does not move the draft into `database/migrations/`. The
 * draft stays a `*.php.draft` in a subdirectory that Laravel's non-recursive
 * `glob($path . '/*_*.php')` discovery cannot reach; this script requires it BY PATH, which is the
 * only way it ever runs. Its last section re-asserts that undiscoverability afterwards, so a run
 * of this script cannot leave the file one `php artisan migrate` away from a live database.
 *
 * Authorisation: the owner's residual item 9 authorises the `J331`/`J74` backfill in DEV/TEST. The
 * draft's own precondition 1 -- an explicit owner decision to rewrite stored merchant choices on a
 * live database -- is NOT satisfied by that and is not claimed here.
 *
 * Usage:
 *   J74_MYSQL_SOCKET=/run/mysqld/mysqld.sock tests/Support/Security/bin/verify-j74-...php
 *   J74_MYSQL_HOST=127.0.0.1 J74_MYSQL_PORT=3306 J74_MYSQL_USERNAME=... J74_MYSQL_PASSWORD=... ...
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Commerce\BackorderPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$failures = [];
$checks = 0;

function ok(string $what, string $detail = ''): void
{
    global $checks;
    $checks++;
    echo "  PASS  {$what}" . ($detail !== '' ? "  --  {$detail}" : '') . "\n";
}

function bad(string $what, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    $failures[] = $what . ($detail !== '' ? " -- {$detail}" : '');
    echo "  FAIL  {$what}" . ($detail !== '' ? "  --  {$detail}" : '') . "\n";
}

function check(bool $condition, string $what, string $detail = ''): void
{
    $condition ? ok($what, $detail) : bad($what, $detail);
}

// -----------------------------------------------------------------------------------------------
// PRECONDITIONS
// -----------------------------------------------------------------------------------------------

$database = getenv('J74_MYSQL_DATABASE') ?: 'j74_verify';

if (! str_contains($database, 'j74') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'j74' nor 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

/* An EXPLICITLY EMPTY socket must select TCP, so the default belongs on the unset case only. An
   empty value here already means "use the host/port branch", so `?: ''` is the correct spelling --
   the hazard CLAUDE.md records is a default that is a PATH. */
$socket = getenv('J74_MYSQL_SOCKET') ?: '';
$host = getenv('J74_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('J74_MYSQL_PORT') ?: '3306';
$username = getenv('J74_MYSQL_USERNAME') ?: 'root';
$password = getenv('J74_MYSQL_PASSWORD');
$password = $password === false ? '' : $password;

$target = $socket !== '' ? 'socket ' . $socket : $host . ':' . $port;

$draft = __DIR__ . '/../../../../database/migrations/_j74_pending/'
    . '0001_draft_make_legacy_backorder_choice_explicit.php.draft';

if (! is_file($draft)) {
    fwrite(STDERR, "REFUSING: the prepared draft is not at {$draft}\n");
    exit(2);
}

echo "\n";
echo "J74 / INV-004 -- the prepared legacy backorder backfill, EXECUTED in dev/test\n";
echo "================================================================================\n\n";

$dsn = $socket !== '' ? 'mysql:unix_socket=' . $socket : 'mysql:host=' . $host . ';port=' . $port;

try {
    $root = new PDO($dsn, $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Throwable $e) {
    fwrite(STDERR, "no server on {$target}: " . $e->getMessage() . "\n");
    exit(1);
}

$version = (string) $root->query('SELECT VERSION()')->fetchColumn();
echo "Server:   {$version}\n";
echo "Database: {$database} (throwaway)\n\n";

$root->exec('DROP DATABASE IF EXISTS `' . $database . '`');
/* utf8mb4_general_ci is MariaDB 10.11's own default for utf8mb4 and is a PAD SPACE collation.
   That is deliberately NOT changed here: the question is what the statement does on the collation
   a real database actually has, not on one chosen to make the answer come out tidy. */
$root->exec('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');

config([
    'database.connections.j74' => [
        'driver' => 'mysql',
        'url' => null,
        'host' => $host,
        'port' => $port,
        'unix_socket' => $socket,
        'database' => $database,
        'username' => $username,
        'password' => $password,
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_general_ci',
        'prefix' => '',
        'prefix_indexes' => true,
        'strict' => true,
        'engine' => null,
    ],
]);
config(['database.default' => 'j74']);
DB::purge('j74');

echo "1. PREMISE -- the two columns are declared the way this script recreates them\n";
echo "-------------------------------------------------------------------------------\n";

$productsMigration = file_get_contents(
    __DIR__ . '/../../../../database/migrations/2023_12_26_092822_create_products_table.php'
);
$variantsMigration = file_get_contents(
    __DIR__ . '/../../../../database/migrations/2024_01_01_104858_create_product_variants_table.php'
);

check(
    str_contains($productsMigration, "integer('track_stock')"),
    'products.track_stock is an integer in the real migration, so an unexpected value such as 2 is storable'
);
check(
    str_contains($productsMigration, "string('stock_order_status')->nullable()"),
    'products.stock_order_status is a nullable string in the real migration'
);
check(
    str_contains($variantsMigration, "string('stock_order_status')->nullable()"),
    'product_variants.stock_order_status is a nullable string in the real migration'
);
check(
    ! str_contains($variantsMigration, 'track_stock'),
    'product_variants has NO track_stock column, so the draft\'s exclusion 1 has no analogue there'
);

Schema::create('products', function ($t) {
    $t->increments('id');
    $t->integer('track_stock')->default(1);
    $t->string('stock_order_status')->nullable();
});
Schema::create('product_variants', function ($t) {
    $t->increments('id');
    $t->string('stock_order_status')->nullable();
});

echo "\n2. THE STORED SHAPES, and the reader's verdict on each BEFORE the backfill\n";
echo "-------------------------------------------------------------------------------\n";

/* label => [track_stock, stored value]. Every shape a real column can hold, not only the tidy
   ones: the whitespace and case rows are the ones the two predicates can disagree about. */
$shapes = [
    'NULL, tracked'                 => [1, null],
    'empty string, tracked'         => [1, ''],
    'empty string, UNTRACKED'       => [0, ''],
    'NULL, UNTRACKED'               => [0, null],
    'not_allow'                     => [1, 'not_allow'],
    'notify_customer'               => [1, 'notify_customer'],
    'allow'                         => [1, 'allow'],
    'allow, UNTRACKED'              => [0, 'allow'],
    'LEADING space + allow'         => [1, ' allow'],
    'allow + TRAILING space'        => [1, 'allow '],
    'LEADING space + notify'        => [1, ' notify_customer'],
    'uppercase ALLOW'               => [1, 'ALLOW'],
    'mixed case Allow'              => [1, 'Allow'],
    'unrecognised word'             => [1, 'bogus'],
    'track_stock = 2, NULL'         => [2, null],
];

$before = [];
foreach ($shapes as $label => [$track, $value]) {
    $id = DB::table('products')->insertGetId(['track_stock' => $track, 'stock_order_status' => $value]);
    $row = (array) DB::table('products')->where('id', $id)->first();
    $before[$label] = [
        'id' => $id,
        'stored' => $row['stock_order_status'],
        'permits' => BackorderPolicy::permitsOversell($row),
    ];
}

/* The variants table carries the same value shapes with no track_stock at all. */
$variantShapes = ['NULL', '', 'not_allow', 'allow', ' allow', 'allow ', 'ALLOW', 'bogus'];
$variantBefore = [];
foreach ($variantShapes as $value) {
    $stored = $value === 'NULL' ? null : $value;
    $id = DB::table('product_variants')->insertGetId(['stock_order_status' => $stored]);
    $row = (array) DB::table('product_variants')->where('id', $id)->first();
    $variantBefore[$value] = [
        'id' => $id,
        'stored' => $row['stock_order_status'],
        'permits' => BackorderPolicy::permitsOversell($row),
    ];
}

printf("  %-28s  %-18s  %s\n", 'shape', 'stored', 'reader permits oversell');
foreach ($before as $label => $r) {
    printf("  %-28s  %-18s  %s\n", $label, var_export($r['stored'], true), $r['permits'] ? 'YES' : 'no');
}

check(count($before) === count($shapes), 'every products shape was stored', count($before) . ' rows');
check(count($variantBefore) === count($variantShapes), 'every variant shape was stored', count($variantBefore) . ' rows');

echo "\n3. RUN THE PREPARED DRAFT'S up() -- this is the execution the owner authorised in dev/test\n";
echo "-------------------------------------------------------------------------------\n";

$migration = require $draft;

check(
    $migration instanceof Illuminate\Database\Migrations\Migration,
    'the draft really is a Migration, so what ran here is the prepared artefact and not a transcription of it'
);

/* NOT ob_start(): the draft writes with fwrite(STDOUT, ...), which goes to the stream and not
   through PHP's output buffer, so a capture check reads empty while the lines appear on screen.
   That cost a false FAIL on the first run of this script. The effect is measured instead, which
   is the better check anyway -- it asks what the statement DID, not what it announced. */
$migration->up();

$productsMoved = count(array_filter(
    $before,
    fn ($r) => DB::table('products')->where('id', $r['id'])->value('stock_order_status') !== $r['stored']
));
$variantsMoved = count(array_filter(
    $variantBefore,
    fn ($r) => DB::table('product_variants')->where('id', $r['id'])->value('stock_order_status') !== $r['stored']
));

echo "  the draft rewrote {$productsMoved} products row(s) and {$variantsMoved} product_variants row(s)\n";

check(
    $productsMoved > 0 && $variantsMoved > 0,
    'the draft really wrote to both tables, so a later all-clear is not an all-clear from a no-op',
    "products {$productsMoved}, variants {$variantsMoved}"
);

echo "\n4. THE CENTRAL CLAIM -- does any row's OVERSELL VERDICT change?\n";
echo "-------------------------------------------------------------------------------\n";
echo "  The draft says it 'changes no behaviour at all on the day it runs'.\n\n";

printf("  %-28s  %-18s  %-18s  %s\n", 'shape', 'stored before', 'stored after', 'verdict');
$verdictChanges = [];
foreach ($before as $label => $r) {
    $row = (array) DB::table('products')->where('id', $r['id'])->first();
    $after = BackorderPolicy::permitsOversell($row);
    $moved = $after !== $r['permits'];
    if ($moved) {
        $verdictChanges[$label] = [$r['permits'], $after, $r['stored'], $row['stock_order_status']];
    }
    printf(
        "  %-28s  %-18s  %-18s  %s\n",
        $label,
        var_export($r['stored'], true),
        var_export($row['stock_order_status'], true),
        $moved
            ? strtoupper(($r['permits'] ? 'permit' : 'refuse') . ' -> ' . ($after ? 'permit' : 'refuse')) . '  <-- CHANGED'
            : ($after ? 'permit' : 'refuse')
    );
}

foreach ($variantBefore as $value => $r) {
    $row = (array) DB::table('product_variants')->where('id', $r['id'])->first();
    $after = BackorderPolicy::permitsOversell($row);
    if ($after !== $r['permits']) {
        $verdictChanges['variant ' . var_export($value, true)]
            = [$r['permits'], $after, $r['stored'], $row['stock_order_status']];
    }
}

echo "\n";
check(
    $verdictChanges === [],
    'NO stored shape changes its oversell verdict -- the draft\'s central claim holds on this engine',
    $verdictChanges === []
        ? ''
        : count($verdictChanges) . ' shape(s) changed: ' . implode('; ', array_map(
            fn ($k, $v) => $k . ' (' . ($v[0] ? 'permit' : 'refuse') . ' -> ' . ($v[1] ? 'permit' : 'refuse')
                . ', ' . var_export($v[2], true) . ' -> ' . var_export($v[3], true) . ')',
            array_keys($verdictChanges),
            $verdictChanges
        ))
);

echo "\n5. THE TWO EXCLUSIONS THE DRAFT DECLARES\n";
echo "-------------------------------------------------------------------------------\n";

$untrackedEmpty = DB::table('products')->where('id', $before['empty string, UNTRACKED']['id'])->first();
check(
    $untrackedEmpty->stock_order_status === '',
    'exclusion 1: a track_stock = 0 product keeps BackorderPolicy::UNTRACKED and is not rewritten',
    var_export($untrackedEmpty->stock_order_status, true)
);

$untrackedNull = DB::table('products')->where('id', $before['NULL, UNTRACKED']['id'])->first();
check(
    $untrackedNull->stock_order_status === null,
    'exclusion 1: a track_stock = 0 product holding NULL is not rewritten either',
    var_export($untrackedNull->stock_order_status, true)
);

foreach (['not_allow', 'notify_customer', 'allow'] as $word) {
    $row = DB::table('products')->where('id', $before[$word]['id'])->first();
    check(
        $row->stock_order_status === $word,
        "exclusion 2: a row already carrying '{$word}' is untouched in either direction",
        var_export($row->stock_order_status, true)
    );
}

$trackTwo = DB::table('products')->where('id', $before['track_stock = 2, NULL']['id'])->first();
check(
    $trackTwo->stock_order_status === 'not_allow',
    'an unexpected track_stock (2) is treated as TRACKED and backfilled, which is the side the reader refuses',
    var_export($trackTwo->stock_order_status, true)
);

echo "\n6. down() IS A NO-OP, AND THAT IS THE DOCUMENTED INTENT\n";
echo "-------------------------------------------------------------------------------\n";

$snapshot = DB::table('products')->orderBy('id')->pluck('stock_order_status', 'id')->all();
$migration->down();
$afterDown = DB::table('products')->orderBy('id')->pluck('stock_order_status', 'id')->all();

check(
    $snapshot === $afterDown,
    'down() changes nothing, so a rollback cannot destroy the column the way two GATE F drafts once did'
);

echo "\n7. THE DRAFT IS STILL UNREACHABLE BY `php artisan migrate`\n";
echo "-------------------------------------------------------------------------------\n";

$pending = glob(__DIR__ . '/../../../../database/migrations/*_*.php');
$pendingNames = array_map('basename', $pending ?: []);
check(
    ! in_array('0001_draft_make_legacy_backorder_choice_explicit.php', $pendingNames, true),
    'the draft is not in the live migration path after this run'
);
check(
    glob(__DIR__ . '/../../../../database/migrations/_j74_pending/*_*.php') === [],
    'and even if that subdirectory were registered, the *.php.draft name matches no discovery glob'
);

echo "\n8. TEAR DOWN\n";
echo "-------------------------------------------------------------------------------\n";

DB::purge('j74');
$root->exec('DROP DATABASE `' . $database . '`');
ok('dropped the throwaway database `' . $database . '`');

echo "\n================================================================================\n";
echo "checks  : {$checks}\n";
echo 'failures: ' . count($failures) . "\n\n";

if ($failures !== []) {
    foreach ($failures as $f) {
        echo "  - {$f}\n";
    }
    echo "\n";
    exit(1);
}

echo "ALL ASSERTIONS HELD on {$version}.\n\n";
exit(0);
