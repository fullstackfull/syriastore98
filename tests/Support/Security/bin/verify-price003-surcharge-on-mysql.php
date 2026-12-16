#!/usr/bin/env php
<?php

/**
 * `PRICE-003` / `PRD-004` — VALIDATE THE CUSTOMISATION SURCHARGE AGAINST A REAL MySQL SERVER.
 * =================================================================================================
 *
 * WHAT ONLY A REAL ENGINE CAN ANSWER, which is the whole justification for a script outside the
 * suite. Tests run on SQLite `:memory:`, whose type affinity hides exactly the two things this
 * slice rests on:
 *
 *   1. `decimal(15,2)` IS NOT `double`. SQLite stores `'5.555'` in a "decimal" column as the REAL
 *      5.555 and hands it back unrounded, so a test cannot see the engine's own rounding, its
 *      ceiling, or whether a money string survives a round trip byte-for-byte. MySQL rounds to the
 *      declared scale on write and refuses a value past the precision. `products.price` is
 *      `$table->float()` — a MySQL `double` — and these two columns deliberately are not; nothing
 *      in the suite can tell the difference.
 *   2. THE GUARD'S SECOND ACCEPTED SHAPE. `ProductCustomisationSchema` accepts the structure WITH
 *      the surcharge and the structure BEFORE it, because the create migration re-asserts above its
 *      own `hasTable()` early return. On SQLite the comparison is a name/nullability/index walk
 *      rather than `SHOW CREATE TABLE`, so a template that was wrong in its TYPES would still
 *      match. Section [B] is the only place either shape is compared against real DDL, and the
 *      pre-surcharge arm is compared against a table built and then stripped — not against a
 *      template compared with itself.
 *
 * It also pins the arithmetic's boundary on the engine that will hold it: the largest amount the
 * column accepts, the smallest, and a third decimal.
 *
 * PRECONDITIONS, stated rather than skipped: a MySQL/MariaDB server this process may create and
 * drop a database on. There is no conditional skip — a skipped test would break the declared
 * outcome set in `.github/known-test-outcomes.json`, which is why this is a script.
 *
 *   PRICE003_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   PRICE003_MYSQL_DATABASE=price003_surcharge_verify \
 *   PRICE003_MYSQL_USERNAME=root \
 *   php tests/Support/Security/bin/verify-price003-surcharge-on-mysql.php
 *
 * or with PRICE003_MYSQL_HOST / PRICE003_MYSQL_PORT instead of a socket. MariaDB's `root`
 * authenticates by unix socket, so PDO over 127.0.0.1 answers "Access denied" on a server whose
 * CLI works — pass the socket. Exit 0 only when every check passes.
 */

use App\Support\Catalogue\CustomisationSurcharge;
use App\Support\Database\ProductCustomisationSchema;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$pass = 0;
$fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : " -- {$detail}") . "\n";
    $ok ? $pass++ : $fail++;
}

$database = getenv('PRICE003_MYSQL_DATABASE') ?: 'price003_surcharge_verify';

if (! preg_match('/(fresh|verify)/i', $database)) {
    fwrite(STDERR, "Refusing a database whose name says nothing about being throwaway: {$database}\n");
    exit(2);
}

$socket = getenv('PRICE003_MYSQL_SOCKET');
$hostWasNamed = getenv('PRICE003_MYSQL_HOST') !== false && getenv('PRICE003_MYSQL_HOST') !== '';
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
    'host' => getenv('PRICE003_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('PRICE003_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket ?: '',
    'database' => $database,
    'username' => getenv('PRICE003_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('PRICE003_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    /*
     * STRICT MODE ON, DELIBERATELY, AND IT IS THE POINT OF SECTION [C].
     * `verify-settlement-reconciler`'s own blindness was `'strict' => false`: a harness that
     * relaxes the engine measures a server nobody runs. A value past `decimal(15,2)` must come back
     * as an ERROR here, not as a silently clamped maximum.
     */
    'strict' => true,
];

$bootstrap = $connection;
$bootstrap['database'] = null;
config(['database.connections.price003_root' => $bootstrap]);
config(['database.connections.price003' => $connection]);
config(['database.default' => 'price003']);
config(['cache.default' => 'array']);
\Illuminate\Support\Facades\Cache::forgetDriver('database');

$root = DB::connection('price003_root');

try {
    $root->statement("DROP DATABASE IF EXISTS `{$database}`");
    $root->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: could not create a throwaway database -- {$e->getMessage()}\n");
    exit(2);
}

$conn = DB::connection('price003');
$server = (string) $conn->selectOne('SELECT VERSION() AS v')->v;
echo "server  : {$server}\n";
echo "database: {$database}\n\n";

try {
    // ───────────────────────────────────────── [A] the structure, measured from the server
    echo "[A] FRESH INSTALL -- the full migration set on a real engine\n";
    Artisan::call('migrate', ['--force' => true, '--database' => 'price003']);

    check('the migration set built product_customisations', Schema::hasTable('product_customisations'));
    check('the offer carries the surcharge column', Schema::hasColumn('product_customisations', 'surcharge'));
    check('the answer carries the surcharge column', Schema::hasColumn('product_customisation_values', 'surcharge'));

    foreach (['product_customisations', 'product_customisation_values'] as $table) {
        $ddl = $conn->selectOne("SHOW CREATE TABLE `{$table}`")->{'Create Table'};
        echo "\n--- SHOW CREATE TABLE {$table} ---\n{$ddl}\n---\n";

        check(
            "{$table}.surcharge is decimal(15,2) and nullable in the REAL ddl",
            str_contains($ddl, '`surcharge` decimal(15,2) DEFAULT NULL')
        );
    }

    echo "\n";

    $differences = [];
    foreach (ProductCustomisationSchema::tables() as $table) {
        $differences = array_merge($differences, ProductCustomisationSchema::differences($table, 'price003'));
    }

    check('the measured heredocs match the built tables exactly', $differences === [],
        implode(' | ', $differences));

    try {
        ProductCustomisationSchema::assertCompatible('price003');
        check('assertCompatible() passes against the fully migrated tables', true);
    } catch (Throwable $e) {
        check('assertCompatible() passes against the fully migrated tables', false, $e->getMessage());
    }

    // ───────────────────────────────── [B] the SECOND accepted shape, and the refusal past it
    echo "\n[B] THE GUARD ACCEPTS THE PRE-SURCHARGE SHAPE AND REFUSES A THIRD ONE\n";

    $conn->statement('ALTER TABLE `product_customisations` DROP COLUMN `surcharge`');
    $conn->statement('ALTER TABLE `product_customisation_values` DROP COLUMN `surcharge`');

    check('premise: the columns really are gone', ! Schema::hasColumn('product_customisations', 'surcharge')
        && ! Schema::hasColumn('product_customisation_values', 'surcharge'));

    $preDifferences = [];
    foreach (ProductCustomisationSchema::tables() as $table) {
        $preDifferences = array_merge($preDifferences, ProductCustomisationSchema::differences($table, 'price003'));
    }

    check(
        'the pre-surcharge structure is still accepted, so the CREATE migration does not throw '
        . 'on a database one migration behind',
        $preDifferences === [],
        implode(' | ', $preDifferences)
    );

    check(
        'and expectedDdl() still describes the CURRENT structure after that comparison, so a human '
        . 'reading a refusal is told what to repair TOWARD',
        str_contains(ProductCustomisationSchema::expectedDdl('product_customisations', 'price003'), '`surcharge`')
    );

    /* A THIRD shape must refuse. The guard's whole value is that the next price column cannot be
       added without an edit here, and an "accepts two" guard that accepts anything is no guard. */
    $conn->statement('ALTER TABLE `product_customisations` ADD COLUMN `extra_fee` decimal(15,2) DEFAULT NULL');

    $thirdShape = ProductCustomisationSchema::differences('product_customisations', 'price003');

    check('a third price column is REFUSED by the guard', $thirdShape !== []);
    check('and the refusal names the column rather than only saying "incompatible"',
        str_contains(strtolower(implode(' ', $thirdShape)), 'extra_fee'),
        implode(' | ', $thirdShape));

    $conn->statement('ALTER TABLE `product_customisations` DROP COLUMN `extra_fee`');

    // ──────────────────────────────── [C] what `decimal(15,2)` really does with money
    echo "\n[C] `decimal(15,2)` HOLDS AN AMOUNT EXACTLY, AND REFUSES ONE PAST ITS CEILING\n";

    /* Re-run the ALTER rather than hand-writing the columns back: the migration is the authority. */
    $alter = require base_path('database/migrations/2026_12_15_000300_add_surcharge_to_product_customisations.php');
    $alter->up();

    check('the ALTER put both columns back', Schema::hasColumn('product_customisations', 'surcharge')
        && Schema::hasColumn('product_customisation_values', 'surcharge'));

    $alter->up();

    check('and running it a second time changes nothing (idempotent)',
        Schema::hasColumn('product_customisations', 'surcharge'));

    $conn->table('product_customisations')->insert([
        'store_id' => 1, 'product_id' => 1, 'type' => 'text', 'label' => 'Engraving',
        'required' => 0, 'position' => 1, 'status' => 1, 'surcharge' => '5.00',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    foreach ([
        '0.01' => '0.01',
        '5.00' => '5.00',
        '1234.56' => '1234.56',
        '9999999999999.99' => '9999999999999.99',
    ] as $written => $expected) {
        $conn->table('product_customisations')->where('store_id', 1)->update(['surcharge' => $written]);
        $read = (string) $conn->table('product_customisations')->where('store_id', 1)->value('surcharge');

        check("{$written} survives the column byte-for-byte", $read === $expected, "read back {$read}");
        check("and `CustomisationSurcharge` reads it as the same amount",
            CustomisationSurcharge::cleanAmount($read) === $expected, "normalised to "
            . var_export(CustomisationSurcharge::cleanAmount($read), true));
    }

    /* THE ENGINE'S OWN ROUNDING, which SQLite does not do: a third decimal is rounded to the
       declared scale on write. `cleanAmount()` rounds to the same place BEFORE the write, so the
       two agree -- this asserts that they do rather than assuming it. */
    $conn->table('product_customisations')->where('store_id', 1)->update(['surcharge' => '5.555']);
    $rounded = (string) $conn->table('product_customisations')->where('store_id', 1)->value('surcharge');

    check('the engine rounds a third decimal to the declared scale', $rounded === '5.56', "got {$rounded}");
    check('and cleanAmount() had already rounded it the same way',
        CustomisationSurcharge::cleanAmount('5.555') === '5.56');

    /* PAST THE CEILING. In strict mode this is an ERROR, not a clamp -- which is why
       `cleanAmount()` refuses such a value instead of letting the engine decide. */
    $refused = false;
    try {
        $conn->table('product_customisations')->where('store_id', 1)->update(['surcharge' => '10000000000000.00']);
    } catch (Throwable $e) {
        $refused = true;
    }

    check('a value past decimal(15,2) is refused by the engine in strict mode', $refused);
    check('and cleanAmount() refuses the same value before it ever reaches the engine',
        CustomisationSurcharge::cleanAmount('10000000000000.00') === null);

    // ───────────────────────────────────────── [D] the recorded amount, and `down()`
    echo "\n[D] THE RECORD SURVIVES, AND `down()` IS A DOCUMENTED NO-OP\n";

    $fieldId = (int) $conn->table('product_customisations')->where('store_id', 1)->value('id');

    $conn->table('product_customisation_values')->insert([
        'store_id' => 1, 'customisation_id' => $fieldId, 'product_id' => 1, 'cart_id' => 1,
        'label_snapshot' => 'Engraving', 'type_snapshot' => 'text', 'value' => 'For Rashid',
        'surcharge' => '5.00', 'created_at' => now(), 'updated_at' => now(),
    ]);

    check('an answer row records what it was charged',
        (string) $conn->table('product_customisation_values')->where('cart_id', 1)->value('surcharge') === '5.00');

    $conn->table('product_customisation_values')->insert([
        'store_id' => 1, 'customisation_id' => $fieldId, 'product_id' => 1, 'cart_id' => 2,
        'label_snapshot' => 'Engraving', 'type_snapshot' => 'text', 'value' => 'Free one',
        'surcharge' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);

    check('a free answer records NULL rather than a zero, as every pre-migration row does',
        $conn->table('product_customisation_values')->where('cart_id', 2)->value('surcharge') === null);

    check('so "was anything charged" is one predicate across old and new rows',
        (int) $conn->table('product_customisation_values')->whereNotNull('surcharge')->count() === 1);

    $alter->down();

    check('down() leaves the offer column in place', Schema::hasColumn('product_customisations', 'surcharge'));
    check('down() leaves the recorded column in place', Schema::hasColumn('product_customisation_values', 'surcharge'));
    check('down() leaves every recorded amount intact',
        (string) $conn->table('product_customisation_values')->where('cart_id', 1)->value('surcharge') === '5.00');
} catch (Throwable $e) {
    echo "\n  FAIL  the harness itself threw: " . $e->getMessage() . "\n";
    echo '        ' . $e->getFile() . ':' . $e->getLine() . "\n";
    $fail++;
}

try {
    $root->statement("DROP DATABASE IF EXISTS `{$database}`");
} catch (Throwable $e) {
    echo "  (could not drop the throwaway database: {$e->getMessage()})\n";
}

echo "\n======================================================================================\n";
/* The version was captured at the start: the throwaway database is dropped above, so a query
   here would fail and report a harness error over a clean run. */
echo "{$pass} checks, {$fail} failures on {$server}\n";

exit($fail === 0 ? 0 : 1);
