<?php

/**
 * `PRD-005` — VALIDATE THE COMPLEMENTARY-PRODUCTS MIGRATION AGAINST A REAL MySQL SERVER.
 * =================================================================================================
 *
 * WHY THIS IS A SCRIPT AND NOT A PHPUNIT TEST. The suite runs on SQLite `:memory:`, and three of
 * the five things below cannot be measured there at all. A test that needed MySQL would have to
 * SKIP where there is none, and `.github/known-test-outcomes.json` declares the exact skip set in
 * BOTH directions, so one conditionally-skipped test turns the known-outcome gate red. The
 * convention (CLAUDE.md §3) is that such evidence lives in an executable script under
 * `tests/Support/Security/bin/` which states its own preconditions.
 *
 * `App\Support\Database\ProductComplementSchema` names this file in its docblock as the way to
 * re-measure its heredoc, so this file existing is part of that docblock being true. It is
 * registered in `tests/Support/Security/bin/run-mysql-verifications.sh`, which
 * `MysqlVerificationRosterIsCompleteTest` asserts in both directions.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IT ESTABLISHES, BY EXECUTION RATHER THAN BY ARGUMENT
 * -------------------------------------------------------------------------------------------------
 *
 *  1. THE DDL THE GUARD CARRIES IS WHAT MySQL REALLY PRODUCES. On SQLite the comparison is reduced
 *     to column names, nullability, the primary key and the index set —
 *     `RepositoryTableSchema::compareWhatThisDriverCanAnswer()` is explicit about that — so the
 *     FULL byte comparison has never run anywhere but here. CLAUDE.md §1 records a measured
 *     instance of the general hazard: `$table->float()` emits a MySQL `double`, and a caveat was
 *     attached and withdrawn on exactly that. A predicted DDL is a guess; this is the measurement.
 *
 *  2. `assertCompatible()` REALLY THROWS, AND NAMES THE DISAGREEMENT. Two GATE F drafts dropped a
 *     column *because* it existed and a rollback destroyed 45 real `cost_price` values. The guard
 *     exists so a migration refuses rather than reconciles, and a guard that silently returns is
 *     worse than none, because it records the migration as Ran against a structure nobody checked.
 *
 *  3. THE ABSENCE OF A PRICE OR QUANTITY COLUMN IS ENFORCED RATHER THAN ASSERTED IN PROSE. The
 *     whole reason `PRD-005`'s complementary half could be built without an owner decision is that
 *     a suggestion carries no money: bundle pricing is `PRICE-003` and the owner's. A table that
 *     grew either column would make this a bundle silently. Driven here by adding one and watching
 *     the guard refuse, which is the only form of that claim that can decay loudly.
 *
 *  4. THE PAIR UNIQUE KEY REALLY REFUSES — and the DIRECTION is free. `(product_id,
 *     complement_product_id)` means a merchant cannot suggest the same product twice on one page
 *     (a double-submitted form), while A SUGGESTS B and B SUGGESTS A are two different rows that
 *     must both be storable: the relationship has a direction a merchant can feel, and the service
 *     never writes the mirror row for them. The ERROR NUMBER differs between engines, so the
 *     refusal is checked for `1062`/`Duplicate` here rather than for "something threw".
 *
 *  5. `down()` IS A NO-OP THAT LEAVES THE ROWS ALONE. These rows are a merchant's own statement
 *     about their catalogue and exist in no other table — the carousel they replace is
 *     `inRandomOrder()` and records nothing — so a `down()` that dropped the table would destroy
 *     data that cannot be reconstructed. Rows are planted, `down()` is run, and they are counted
 *     again.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW TO RUN
 * -------------------------------------------------------------------------------------------------
 *
 * Point it at any throwaway MySQL you control. It creates and drops its own database and touches
 * nothing else. In a container with no server, CLAUDE.md §3 is explicit that the FIRST thing to do
 * is `apt-get update` — "Unable to locate package" from a stale index is indistinguishable in the
 * output from a package that is genuinely absent, and four lanes plus the integrator read it the
 * second way:
 *
 *   apt-get update -qq && apt-get install -y mariadb-server && service mariadb start
 *
 *   PRD005_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   PRD005_MYSQL_DATABASE=prd005_verify \
 *   PRD005_MYSQL_USERNAME=root \
 *   php tests/Support/Security/bin/verify-prd005-complements-migration-on-mysql.php
 *
 * or with PRD005_MYSQL_HOST / PRD005_MYSQL_PORT instead of a socket. MariaDB's `root`
 * authenticates by UNIX SOCKET, so the CLI works while PDO over 127.0.0.1 answers "Access denied
 * for user 'root'@'localhost'" — that reads like a permissions problem and is not; pass the socket.
 *
 * NEVER POINT IT AT THE DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and DROP
 * DATABASE, and refuses to run against a database whose name contains neither 'prd005' nor
 * 'verify' — a guard against exactly that mistake.
 *
 * Exit code 0 means every assertion held. 2 is a refused precondition, 3 an unreachable server.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Database\ProductComplementSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$failures = [];
$checks = 0;

function ok(string $what): void
{
    global $checks;
    $checks++;
    echo "  PASS  {$what}\n";
}

function bad(string $what, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    $failures[] = $what . ($detail !== '' ? " -- {$detail}" : '');
    echo "  FAIL  {$what}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
}

function check(bool $condition, string $what, string $detail = ''): void
{
    $condition ? ok($what) : bad($what, $detail);
}

// -------------------------------------------------------------------------------------------------
// PRECONDITIONS
// -------------------------------------------------------------------------------------------------

$database = getenv('PRD005_MYSQL_DATABASE') ?: 'prd005_verify';

if (! str_contains($database, 'prd005') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'prd005' nor 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

$socket = getenv('PRD005_MYSQL_SOCKET') ?: '';
$host = getenv('PRD005_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('PRD005_MYSQL_PORT') ?: '3306';
$username = getenv('PRD005_MYSQL_USERNAME') ?: 'root';
$password = getenv('PRD005_MYSQL_PASSWORD');
$password = $password === false ? '' : $password;

$common = [
    'driver' => 'mysql',
    'url' => null,
    'host' => $host,
    'port' => $port,
    'unix_socket' => $socket,
    'username' => $username,
    'password' => $password,
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'prefix_indexes' => true,
    // `strict` TRUE deliberately. CLAUDE.md records that the only tool which ran the settlement
    // reconciler against a real server shipped `'strict' => false`, so a `HAVING` that MariaDB
    // refuses under ONLY_FULL_GROUP_BY passed there for nine days. A loose harness is a harness
    // that agrees with SQLite, which is the one engine it exists not to be.
    'strict' => true,
    'engine' => null,
];

config([
    'database.connections.prd005' => $common + ['database' => $database],
    'database.connections.prd005_root' => $common + ['database' => null],
]);

echo "PRD-005 COMPLEMENTARY-PRODUCTS MIGRATION VALIDATION, AGAINST A REAL MySQL SERVER\n";
echo str_repeat('=', 86) . "\n";

try {
    $version = DB::connection('prd005_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nCould not reach MySQL: " . $e->getMessage() . "\n"
        . "Set PRD005_MYSQL_SOCKET (or PRD005_MYSQL_HOST/PORT) to a throwaway server.\n"
        . "MariaDB's root authenticates by unix socket; PDO over 127.0.0.1 then reports\n"
        . "'Access denied', which is NOT a permissions problem. Pass the socket.\n");
    exit(3);
}

echo "Server: {$version}\n";
echo "Database: {$database} (created and dropped by this script)\n\n";

DB::connection('prd005_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('prd005_root')->statement(
    "CREATE DATABASE `{$database}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
);
DB::purge('prd005');

$migrationPath = 'database/migrations/2026_12_05_000300_create_product_complements_table.php';

try {
    $schema = Schema::connection('prd005');
    $db = DB::connection('prd005');

    // ---------------------------------------------------------------------------------------------
    // 1. The guard refuses a table that disagrees, and names the disagreement.
    // ---------------------------------------------------------------------------------------------

    echo "1. THE SCHEMA GUARD REFUSES RATHER THAN RECONCILES\n";

    $schema->create('product_complements', function ($table) {
        // Deliberately wrong: the right name, the wrong shape. This is the GATE F hazard in
        // miniature -- a `hasTable()` check would say "already there" and the migration would skip,
        // leaving the product running against a table that cannot hold what it writes.
        $table->id();
        $table->string('label', 40);
    });

    try {
        ProductComplementSchema::assertCompatible('prd005');
        bad('assertCompatible() throws on a table whose shape disagrees', 'it returned instead');
    } catch (\RuntimeException $e) {
        ok('assertCompatible() throws on a table whose shape disagrees');

        $message = $e->getMessage();

        check(
            str_contains($message, 'product_complements'),
            'the refusal names the table',
            $message
        );
        check(
            str_contains($message, 'store_id'),
            'the refusal names a missing column rather than only saying "incompatible"',
            $message
        );
        check(
            str_contains($message, 'complement_product_id'),
            'the refusal names the column the feature cannot work without',
            $message
        );
    }

    $schema->drop('product_complements');

    // ---------------------------------------------------------------------------------------------
    // 2. The migration runs, and the DDL is byte-for-byte what the guard carries.
    // ---------------------------------------------------------------------------------------------

    echo "\n2. THE MIGRATION BUILDS WHAT THE GUARD DECLARES\n";

    $migration = require base_path($migrationPath);

    // The migration's own connection is the default one, so it is pointed at the throwaway server
    // for the duration rather than being handed a connection it does not take.
    config(['database.default' => 'prd005']);
    $migration->up();
    config(['database.default' => 'mysql']);

    ok('ran ' . basename($migrationPath));

    foreach (ProductComplementSchema::tables() as $table) {
        $differences = ProductComplementSchema::differences($table, 'prd005');

        check(
            $differences === [],
            "the real DDL of `{$table}` matches the measured template",
            implode(' | ', $differences)
        );
    }

    try {
        ProductComplementSchema::assertCompatible('prd005');
        ok('ProductComplementSchema::assertCompatible() passes against the built table');
    } catch (\Throwable $e) {
        bad('ProductComplementSchema::assertCompatible() passes', $e->getMessage());
    }

    // A SECOND `up()` IS A TRUE NO-OP. `down()` is empty, so a rollback leaves the table in place
    // while un-recording the migration, and the next `migrate` runs `up()` again. That is stated
    // in the migration's own docblock, which makes it a claim this harness owes a measurement of.
    config(['database.default' => 'prd005']);

    try {
        $migration->up();
        config(['database.default' => 'mysql']);
        ok('a SECOND up() against the table it already built is a no-op rather than a throw');
    } catch (\Throwable $e) {
        config(['database.default' => 'mysql']);
        bad('a SECOND up() is a no-op', $e->getMessage());
    }

    // ---------------------------------------------------------------------------------------------
    // 3. No money column, enforced rather than promised.
    // ---------------------------------------------------------------------------------------------

    echo "\n3. A PRICE OR QUANTITY COLUMN IS REFUSED, NOT MERELY ABSENT\n";

    check(
        ! $schema->hasColumn('product_complements', 'price')
            && ! $schema->hasColumn('product_complements', 'quantity')
            && ! $schema->hasColumn('product_complements', 'discount'),
        'the built table carries no price, quantity or discount column',
        implode(', ', $schema->getColumnListing('product_complements'))
    );

    $schema->table('product_complements', function ($table) {
        // What a future change that quietly turned a suggestion into a bundle member would do.
        $table->decimal('price', 15, 2)->nullable();
    });

    try {
        ProductComplementSchema::assertCompatible('prd005');
        bad(
            'a table that has grown a `price` column is REFUSED',
            'the guard accepted it, so bundle pricing (PRICE-003, owner-reserved) could arrive here silently'
        );
    } catch (\RuntimeException $e) {
        check(
            str_contains($e->getMessage(), 'price'),
            'a table that has grown a `price` column is REFUSED, and the refusal names it',
            $e->getMessage()
        );
    }

    $schema->table('product_complements', function ($table) {
        $table->dropColumn('price');
    });

    try {
        ProductComplementSchema::assertCompatible('prd005');
        ok('and it passes again once the column is gone, so the refusal was about the column');
    } catch (\Throwable $e) {
        bad('the guard passes again once the extra column is gone', $e->getMessage());
    }

    // ---------------------------------------------------------------------------------------------
    // 4. The unique key refuses a duplicate pair, and leaves the mirror pair free.
    // ---------------------------------------------------------------------------------------------

    echo "\n4. THE PAIR UNIQUE KEY REFUSES, AND THE DIRECTION IS FREE\n";

    $db->table('product_complements')->insert([
        'store_id' => 11, 'product_id' => 501, 'complement_product_id' => 502,
        'position' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);

    try {
        $db->table('product_complements')->insert([
            'store_id' => 11, 'product_id' => 501, 'complement_product_id' => 502,
            'position' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        bad(
            'the same pair twice is refused by the engine',
            'the duplicate was accepted, so a double-submitted form puts one product in its own strip twice'
        );
    } catch (\Throwable $e) {
        check(
            str_contains($e->getMessage(), '1062') || str_contains($e->getMessage(), 'Duplicate'),
            'the same pair twice is refused by the engine',
            $e->getMessage()
        );
    }

    try {
        $db->table('product_complements')->insert([
            'store_id' => 11, 'product_id' => 502, 'complement_product_id' => 501,
            'position' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        ok('the MIRROR pair is a different row, so a merchant may state the relationship both ways');
    } catch (\Throwable $e) {
        bad(
            'the mirror pair is storable',
            'the key is behaving as unordered, which would make A-suggests-B and B-suggests-A the '
            . 'same fact: ' . $e->getMessage()
        );
    }

    // Two STORES may each suggest B for A -- the key is on the pair and a product id already
    // determines its store, so this is only reachable with ids from different catalogues. It is
    // asserted because the alternative (a global pair key read as a tenancy control) is exactly the
    // "a predicate built from the caller's own two values" mistake CLAUDE.md records four times.
    try {
        $db->table('product_complements')->insert([
            'store_id' => 12, 'product_id' => 601, 'complement_product_id' => 602,
            'position' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        ok('another store\'s own pair is unaffected by this store\'s rows');
    } catch (\Throwable $e) {
        bad('another store\'s own pair is unaffected', $e->getMessage());
    }

    // ---------------------------------------------------------------------------------------------
    // 5. `down()` is a no-op and leaves the data alone.
    // ---------------------------------------------------------------------------------------------

    echo "\n5. down() IS A DOCUMENTED NO-OP\n";

    $before = (int) $db->table('product_complements')->count();

    config(['database.default' => 'prd005']);
    $migration->down();
    config(['database.default' => 'mysql']);

    check(
        $schema->hasTable('product_complements'),
        'down() leaves `product_complements` in place',
        'the table was dropped, which is the GATE F hazard: two drafts dropped a column BECAUSE it '
        . 'existed and a rollback destroyed 45 real cost_price values'
    );

    if ($schema->hasTable('product_complements')) {
        check(
            (int) $db->table('product_complements')->count() === $before,
            "down() leaves every row in `product_complements` ({$before})",
            'count is now ' . $db->table('product_complements')->count()
        );
    }
} catch (\Throwable $e) {
    bad('the harness itself threw', $e->getMessage() . "\n" . $e->getTraceAsString());
} finally {
    config(['database.default' => 'mysql']);
    DB::purge('prd005');
    DB::connection('prd005_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
}

echo "\n" . str_repeat('=', 86) . "\n";
echo count($failures) === 0
    ? "{$checks} checks, 0 failures on {$version}\n"
    : "{$checks} checks, " . count($failures) . " FAILED on {$version}:\n  - "
        . implode("\n  - ", $failures) . "\n";

exit(count($failures) === 0 ? 0 : 1);
