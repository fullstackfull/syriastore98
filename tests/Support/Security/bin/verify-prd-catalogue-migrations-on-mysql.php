<?php

/**
 * `PRD-003` / `PRD-006` — VALIDATE THE PREPARED CATALOGUE MIGRATIONS AGAINST A REAL MySQL SERVER.
 * =================================================================================================
 *
 * WHY THIS IS A SCRIPT AND NOT A PHPUNIT TEST. The suite runs on SQLite `:memory:`, and four of the
 * six things below CANNOT be measured there at all. A test that needs MySQL would have to SKIP
 * where there is none, and `.github/known-test-outcomes.json` declares the exact skip set in both
 * directions, so one conditionally-skipped test turns the known-outcome gate red. The convention
 * (CLAUDE.md §3) is that such evidence lives in an executable script under
 * `tests/Support/Security/bin/` which states its own preconditions.
 *
 * `App\Support\Database\ProductCollectionSchema` and `ProductCustomisationSchema` both name this
 * file in their docblocks, so this file existing is part of those docblocks being true.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IT ESTABLISHES, BY EXECUTION RATHER THAN BY ARGUMENT
 * -------------------------------------------------------------------------------------------------
 *
 *  1. THE DDL THE TWO SCHEMA GUARDS CARRY IS WHAT MySQL REALLY PRODUCES. Both classes hold a
 *     `SHOW CREATE TABLE` measured on a real server, with charset and collation tokenised; this
 *     re-measures it and compares. On SQLite the comparison is reduced to column names,
 *     nullability, the primary key and the index set — `RepositoryTableSchema::
 *     compareWhatThisDriverCanAnswer()` is explicit about that — so the FULL comparison has never
 *     run anywhere but here.
 *
 *  2. `assertCompatible()` REALLY THROWS, AND NAMES THE DISAGREEMENT. CLAUDE.md records that two
 *     GATE F drafts dropped a column *because* it existed and a rollback destroyed 45 real
 *     `cost_price` values. The guard exists so a migration refuses rather than reconciles, and a
 *     guard that silently returns is worse than none. Driven here against a deliberately wrong
 *     table.
 *
 *  3. EVERY `down()` IS A NO-OP THAT LEAVES THE DATA ALONE. Rows are planted, `down()` is run, and
 *     the rows are counted again. This is the one that mattered in GATE F.
 *
 *  4. THE `LIKE ... ESCAPE '!'` CLAUSE BEHAVES THE SAME ON MySQL AS ON SQLite. The escape
 *     character is `!` and not `\` for a measured reason: `ESCAPE '\'` is an unterminated string
 *     literal on MySQL, and `ESCAPE '\\'` is refused by SQLite as "must be a single character".
 *     `ProductCollectionResolver::whereLike()` therefore emits ONE clause for all four engines,
 *     and that claim is only half-tested by a SQLite suite. A merchant's rule for "50% off" must
 *     not match the whole catalogue.
 *
 *  5. THE UNIQUE KEYS REALLY REFUSE. `(store_id, slug)` on `product_collections`,
 *     `(collection_id, product_id)` on the membership pivot, `(store_id, theme_id, slot,
 *     collection_id)` on placements and `(cart_id, customisation_id)` on answers. SQLite enforces
 *     these too, but the ERROR NUMBER and the NULL semantics differ, and the answer pivot's key
 *     deliberately includes a NULLABLE column: in both engines a NULL `cart_id` is NOT equal to
 *     another NULL, so an ORDER-stage answer is exempt from the key while a CART-stage one is not.
 *     That is the behaviour the design depends on and it is asserted here rather than assumed.
 *
 *  6. `rules` AND `options` SURVIVE A ROUND TRIP AS JSON, Arabic included. `$table->json()` is
 *     `longtext` on MariaDB and a real `json` type on MySQL 8, and the model casts to `array`.
 *     A mangled cast would be invisible on SQLite, where everything is text anyway.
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
 *   PRDCAT_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   PRDCAT_MYSQL_DATABASE=prdcat_verify \
 *   PRDCAT_MYSQL_USERNAME=root \
 *   php tests/Support/Security/bin/verify-prd-catalogue-migrations-on-mysql.php
 *
 * or with PRDCAT_MYSQL_HOST / PRDCAT_MYSQL_PORT instead of a socket. MariaDB's `root`
 * authenticates by UNIX SOCKET, so the CLI works while PDO over 127.0.0.1 answers "Access denied
 * for user 'root'@'localhost'" — that reads like a permissions problem and is not; pass the socket.
 *
 * NEVER POINT IT AT THE DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and DROP
 * DATABASE, and refuses to run against a database whose name contains neither 'prdcat' nor
 * 'verify' — a guard against exactly that mistake.
 *
 * Exit code 0 means every assertion held. 2 is a refused precondition, 3 an unreachable server.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Database\ProductCollectionSchema;
use App\Support\Database\ProductCustomisationSchema;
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

$database = getenv('PRDCAT_MYSQL_DATABASE') ?: 'prdcat_verify';

if (! str_contains($database, 'prdcat') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'prdcat' nor 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

$socket = getenv('PRDCAT_MYSQL_SOCKET') ?: '';
$host = getenv('PRDCAT_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('PRDCAT_MYSQL_PORT') ?: '3306';
$username = getenv('PRDCAT_MYSQL_USERNAME') ?: 'root';
$password = getenv('PRDCAT_MYSQL_PASSWORD');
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
    'database.connections.prdcat' => $common + ['database' => $database],
    'database.connections.prdcat_root' => $common + ['database' => null],
]);

echo "PRD-003 / PRD-006 CATALOGUE MIGRATION VALIDATION, AGAINST A REAL MySQL SERVER\n";
echo str_repeat('=', 86) . "\n";

try {
    $version = DB::connection('prdcat_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nCould not reach MySQL: " . $e->getMessage() . "\n"
        . "Set PRDCAT_MYSQL_SOCKET (or PRDCAT_MYSQL_HOST/PORT) to a throwaway server.\n"
        . "MariaDB's root authenticates by unix socket; PDO over 127.0.0.1 then reports\n"
        . "'Access denied', which is NOT a permissions problem. Pass the socket.\n");
    exit(3);
}

echo "Server: {$version}\n";
echo "Database: {$database} (created and dropped by this script)\n\n";

DB::connection('prdcat_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('prdcat_root')->statement(
    "CREATE DATABASE `{$database}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
);
DB::purge('prdcat');

$exitCode = 0;

try {
    $schema = Schema::connection('prdcat');
    $db = DB::connection('prdcat');

    // ---------------------------------------------------------------------------------------------
    // 1. The guards refuse a table that disagrees, and name the disagreement.
    // ---------------------------------------------------------------------------------------------

    echo "1. THE SCHEMA GUARD REFUSES RATHER THAN RECONCILES\n";

    $schema->create('product_collections', function ($table) {
        // Deliberately wrong: the right name, the wrong shape. This is the GATE F hazard in
        // miniature -- a `hasTable()` check would say "already there" and the migration would skip,
        // leaving the product running against a table that cannot hold what it writes.
        $table->id();
        $table->string('name', 50);
    });

    try {
        ProductCollectionSchema::assertCompatible('prdcat');
        bad('assertCompatible() throws on a table whose shape disagrees', 'it returned instead');
    } catch (\RuntimeException $e) {
        ok('assertCompatible() throws on a table whose shape disagrees');

        $message = $e->getMessage();

        check(
            str_contains($message, 'product_collections'),
            'the refusal names the table',
            $message
        );
        check(
            str_contains($message, 'store_id'),
            'the refusal names a missing column rather than only saying "incompatible"',
            $message
        );
    }

    $schema->drop('product_collections');

    // ---------------------------------------------------------------------------------------------
    // 2. The migrations run, and the DDL is byte-for-byte what the guards carry.
    // ---------------------------------------------------------------------------------------------

    echo "\n2. THE MIGRATIONS BUILD WHAT THE GUARDS DECLARE\n";

    foreach ([
        'database/migrations/2026_12_05_000100_create_product_collection_tables.php',
        'database/migrations/2026_12_05_000200_create_product_customisation_tables.php',
        // `PRICE-003`. LISTED HERE RATHER THAN LEFT OUT, because the DDL comparison below is
        // against `ProductCustomisationSchema`'s CURRENT template, which carries the surcharge
        // columns this ALTER adds. Without it the harness would build the pre-surcharge tables
        // and report a two-column difference against a correct migration -- and the guard's
        // second accepted shape, which exists for exactly that state, would make the create
        // migration pass while the comparison failed, i.e. a red run with nothing wrong.
        'database/migrations/2026_12_15_000300_add_surcharge_to_product_customisations.php',
    ] as $relative) {
        $migration = require base_path($relative);

        // The migration's own connection is the default one, so it is pointed at the throwaway
        // server for the duration rather than being handed a connection it does not take.
        config(['database.default' => 'prdcat']);
        $migration->up();
        config(['database.default' => 'mysql']);

        ok('ran ' . basename($relative));
    }

    foreach ([
        ProductCollectionSchema::class,
        ProductCustomisationSchema::class,
    ] as $guard) {
        foreach ($guard::tables() as $table) {
            $differences = $guard::differences($table, 'prdcat');

            check(
                $differences === [],
                "the real DDL of `{$table}` matches the measured template",
                implode(' | ', $differences)
            );
        }

        try {
            $guard::assertCompatible('prdcat');
            ok(class_basename($guard) . '::assertCompatible() passes against the built tables');
        } catch (\Throwable $e) {
            bad(class_basename($guard) . '::assertCompatible() passes', $e->getMessage());
        }
    }

    // ---------------------------------------------------------------------------------------------
    // 3. The unique keys refuse, including the one with a nullable member.
    // ---------------------------------------------------------------------------------------------

    echo "\n3. THE UNIQUE KEYS REFUSE\n";

    $collectionId = $db->table('product_collections')->insertGetId([
        'store_id' => 11, 'name' => 'Summer', 'slug' => 'summer', 'kind' => 'manual',
        'status' => 1, 'rule_match' => 'all', 'product_sort' => 'manual',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    // The SAME slug in a DIFFERENT store must be allowed -- the key is (store_id, slug), and a
    // global unique slug would let one merchant's naming block another's.
    try {
        $db->table('product_collections')->insert([
            'store_id' => 12, 'name' => 'Summer', 'slug' => 'summer', 'kind' => 'manual',
            'status' => 1, 'rule_match' => 'all', 'product_sort' => 'manual',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        ok('two stores may each have a collection called `summer`');
    } catch (\Throwable $e) {
        bad('two stores may each have a collection called `summer`', $e->getMessage());
    }

    try {
        $db->table('product_collections')->insert([
            'store_id' => 11, 'name' => 'Summer again', 'slug' => 'summer', 'kind' => 'manual',
            'status' => 1, 'rule_match' => 'all', 'product_sort' => 'manual',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        bad('the same slug twice in ONE store is refused', 'the duplicate was accepted');
    } catch (\Throwable $e) {
        check(
            str_contains($e->getMessage(), '1062') || str_contains($e->getMessage(), 'Duplicate'),
            'the same slug twice in ONE store is refused by the engine',
            $e->getMessage()
        );
    }

    $db->table('product_collection_products')->insert([
        'store_id' => 11, 'collection_id' => $collectionId, 'product_id' => 501, 'position' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    try {
        $db->table('product_collection_products')->insert([
            'store_id' => 11, 'collection_id' => $collectionId, 'product_id' => 501, 'position' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        bad('one product cannot be in one collection twice', 'the duplicate was accepted');
    } catch (\Throwable $e) {
        ok('one product cannot be in one collection twice');
    }

    $fieldId = $db->table('product_customisations')->insertGetId([
        'store_id' => 11, 'product_id' => 501, 'type' => 'colour', 'label' => 'لون الشريط',
        'required' => 1, 'position' => 1, 'status' => 1,
        'options' => json_encode([['value' => '#c0c0c0', 'label' => 'فضي']], JSON_UNESCAPED_UNICODE),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $answer = [
        'store_id' => 11, 'customisation_id' => $fieldId, 'product_id' => 501,
        'order_id' => null, 'cart_id' => 77, 'label_snapshot' => 'لون الشريط',
        'type_snapshot' => 'colour', 'value' => '#c0c0c0',
        'created_at' => now(), 'updated_at' => now(),
    ];

    $db->table('product_customisation_values')->insert($answer);

    try {
        $db->table('product_customisation_values')->insert($answer);
        bad('one cart line cannot answer one field twice', 'the duplicate was accepted');
    } catch (\Throwable $e) {
        ok('one cart line cannot answer one field twice');
    }

    /*
     * THE NULL SEMANTICS THE DESIGN DEPENDS ON. `(cart_id, customisation_id)` is unique, and
     * `cart_id` is NULLABLE. In both MySQL and SQLite a NULL is not equal to another NULL, so the
     * key does not constrain rows whose `cart_id` is null -- which is every ORDER-stage answer,
     * once `attachCartToOrder()` has nulled it. Two orders of the same product with the same field
     * must therefore both be storable. If this ever failed, moving a second basket to an order
     * would collide with the first and a shopper's engraving would be lost at checkout.
     */
    $order = $answer;
    $order['cart_id'] = null;
    $order['order_id'] = 9001;
    $db->table('product_customisation_values')->insert($order);

    $order['order_id'] = 9002;

    try {
        $db->table('product_customisation_values')->insert($order);
        ok('two ORDER-stage answers to one field coexist, because NULL != NULL in a unique key');
    } catch (\Throwable $e) {
        bad(
            'two ORDER-stage answers to one field coexist',
            'the nullable member of the unique key is behaving as a value: ' . $e->getMessage()
        );
    }

    // ---------------------------------------------------------------------------------------------
    // 4. JSON round trip, Arabic included.
    // ---------------------------------------------------------------------------------------------

    echo "\n4. JSON SURVIVES A ROUND TRIP\n";

    $db->table('product_collections')->where('id', $collectionId)->update([
        'kind' => 'smart',
        'rules' => json_encode(
            [['field' => 'name', 'operator' => 'contains', 'value' => 'مصباح']],
            JSON_UNESCAPED_UNICODE
        ),
    ]);

    $rules = json_decode(
        (string) $db->table('product_collections')->where('id', $collectionId)->value('rules'),
        true
    );

    check(
        ($rules[0]['value'] ?? null) === 'مصباح',
        'an Arabic rule value survives the JSON column unchanged',
        var_export($rules, true)
    );

    $options = json_decode(
        (string) $db->table('product_customisations')->where('id', $fieldId)->value('options'),
        true
    );

    check(
        ($options[0]['label'] ?? null) === 'فضي',
        'an Arabic option label survives the JSON column unchanged',
        var_export($options, true)
    );

    // ---------------------------------------------------------------------------------------------
    // 5. `LIKE ... ESCAPE '!'` behaves as the resolver assumes.
    // ---------------------------------------------------------------------------------------------

    echo "\n5. THE `LIKE ... ESCAPE '!'` CLAUSE BEHAVES THE SAME AS ON SQLITE\n";

    $schema->create('prdcat_like_probe', function ($table) {
        $table->id();
        $table->string('name', 191);
    });

    foreach (['50% off', '50 off', 'anything at all', 'a!b'] as $name) {
        $db->table('prdcat_like_probe')->insert(['name' => $name]);
    }

    // The pattern `CollectionRule::likePattern('contains', '50% off')` produces, with `%` escaped.
    $pattern = '%50!% off%';

    $matched = $db->select(
        "SELECT name FROM prdcat_like_probe WHERE name LIKE ? ESCAPE '!' ORDER BY name",
        [$pattern]
    );

    check(
        array_map(static fn ($r): string => $r->name, $matched) === ['50% off'],
        'an escaped `%` is a LITERAL per cent, so a rule for "50% off" matches only that row',
        json_encode(array_map(static fn ($r): string => $r->name, $matched))
    );

    // And the escape character escapes itself: `!!` is a literal `!`.
    $selfEscaped = $db->select(
        "SELECT name FROM prdcat_like_probe WHERE name LIKE ? ESCAPE '!' ORDER BY name",
        ['%a!!b%']
    );

    check(
        array_map(static fn ($r): string => $r->name, $selfEscaped) === ['a!b'],
        'the escape character escapes itself, so a merchant may search for `!`',
        json_encode(array_map(static fn ($r): string => $r->name, $selfEscaped))
    );

    // THE CONTROL: without the escape, `%` is a wildcard and the whole table matches. This is the
    // defect the clause exists to prevent, and it is shown rather than asserted.
    $unescaped = $db->select('SELECT COUNT(*) AS n FROM prdcat_like_probe WHERE name LIKE ?', ['%50% off%']);

    check(
        (int) $unescaped[0]->n > 1,
        'CONTROL: without escaping, the same rule over-matches (which is why the clause is raw)',
        'matched ' . $unescaped[0]->n . ' rows'
    );

    $schema->drop('prdcat_like_probe');

    // ---------------------------------------------------------------------------------------------
    // 6. Every `down()` is a no-op and leaves the data alone.
    // ---------------------------------------------------------------------------------------------

    echo "\n6. EVERY `down()` IS A DOCUMENTED NO-OP\n";

    $before = [];

    foreach (array_merge(ProductCollectionSchema::tables(), ProductCustomisationSchema::tables()) as $table) {
        $before[$table] = (int) $db->table($table)->count();
    }

    foreach ([
        'database/migrations/2026_12_05_000100_create_product_collection_tables.php',
        'database/migrations/2026_12_05_000200_create_product_customisation_tables.php',
        // `PRICE-003`. LISTED HERE RATHER THAN LEFT OUT, because the DDL comparison below is
        // against `ProductCustomisationSchema`'s CURRENT template, which carries the surcharge
        // columns this ALTER adds. Without it the harness would build the pre-surcharge tables
        // and report a two-column difference against a correct migration -- and the guard's
        // second accepted shape, which exists for exactly that state, would make the create
        // migration pass while the comparison failed, i.e. a red run with nothing wrong.
        'database/migrations/2026_12_15_000300_add_surcharge_to_product_customisations.php',
    ] as $relative) {
        $migration = require base_path($relative);

        config(['database.default' => 'prdcat']);
        $migration->down();
        config(['database.default' => 'mysql']);
    }

    foreach ($before as $table => $count) {
        check(
            $schema->hasTable($table),
            "down() leaves `{$table}` in place",
            'the table was dropped, which is the GATE F hazard: two drafts dropped a column '
            . 'BECAUSE it existed and a rollback destroyed 45 real cost_price values'
        );

        if ($schema->hasTable($table)) {
            check(
                (int) $db->table($table)->count() === $count,
                "down() leaves every row in `{$table}` (" . $count . ')',
                'count is now ' . $db->table($table)->count()
            );
        }
    }
} catch (\Throwable $e) {
    bad('the harness itself threw', $e->getMessage() . "\n" . $e->getTraceAsString());
} finally {
    DB::purge('prdcat');
    DB::connection('prdcat_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
}

echo "\n" . str_repeat('=', 86) . "\n";
echo count($failures) === 0
    ? "{$checks} checks, 0 failures on {$version}\n"
    : "{$checks} checks, " . count($failures) . " FAILED on {$version}:\n  - "
        . implode("\n  - ", $failures) . "\n";

exit(count($failures) === 0 ? 0 : 1);
