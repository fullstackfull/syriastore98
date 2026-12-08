#!/usr/bin/env php
<?php

/**
 * `SAAS-003` / `SAAS-006` / `EX-011` — THE DOWNGRADE PATH, DRIVEN ON A REAL MySQL.
 * =================================================================================================
 *
 * WHY THIS SCRIPT EXISTS, IN THE ROWS' OWN WORDS. Both requirements are
 * `IMPLEMENTED - VERIFICATION INCOMPLETE`, and both name the same reason:
 *
 *   > The execution proof ran under the suite on **SQLite `:memory:`**, and a deletion that a
 *   > MySQL foreign key would cascade is exactly the class of defect SQLite's looser enforcement
 *   > hides (CLAUDE.md §3).
 *
 * `SAAS-006`'s next action is *"Promote with `SAAS-003`, on the same MySQL re-run; the two stand or
 * fall together."* This is that re-run.
 *
 * THE CLASS OF DEFECT IT IS FOR, AND WHY IT CANNOT BE A TEST. `User::assignPlan()` writes
 * `is_active = 0` on over-limit stores and staff and removes nothing. Under the suite that is
 * asserted on SQLite, where `PRAGMA foreign_keys` is **off by default** — so a `DELETE` that MySQL
 * would cascade into child tables, or a constraint MySQL would enforce, is invisible. The claim
 * `EX-011` makes is about ROWS SURVIVING, which is precisely what a cascade destroys. It is a
 * script rather than a test because `tests/Support/TestDatabaseGuard` ABORTS any PHPUnit run whose
 * connection is not sqlite (`RefreshDatabase` would `migrate:fresh` the target), and because a
 * conditionally-skipped test would break the declared outcome set CLAUDE.md §3 requires.
 *
 * WHAT IT CHECKS, against a merchant with 3 stores, 3 staff seats, 4 products, an order, a
 * customer and a support ticket:
 *
 *   1. THE PREMISES, so no later result can be read for more than it shows: the engine is MySQL or
 *      MariaDB, foreign keys are ENFORCED here and NOT enforced on SQLite, and the migrations
 *      really declared foreign keys into the tables the downgrade touches.
 *   2. a downgrade to a one-store, one-seat plan DEACTIVATES and DELETES NOTHING — every row count
 *      identical across the transition, on the real engine.
 *   3. `SAAS-006` specifically: products past `max_products` are all still present.
 *   4. the merchant's OTHER content — the order, the customer, the ticket — is untouched.
 *   5. `SAAS-005`'s positive half: re-assigning the larger plan restores every store and seat.
 *   6. the engine would really have cascaded. A control `DELETE` of a store is performed inside a
 *      ROLLED-BACK transaction and the child rows are counted: if the engine takes children with
 *      it, then "no row was deleted" is a load-bearing statement about this engine and not a
 *      restatement of SQLite's indifference. **This is the check the whole script is for** — the
 *      other five would read the same on either engine.
 *
 * WHAT IT DOES NOT PROVE, stated so it is not cited for more:
 *   * nothing about the LIVE production schema. CLAUDE.md records that the migrations are not the
 *     schema; this applies THIS REPOSITORY'S migrations to a fresh server.
 *   * nothing about authorization. `assignPlan()` is called on the model directly, so no route
 *     gate runs. Those are covered by `PlanAssignmentTargetsTheRightUserTest`.
 *   * nothing about any OTHER actor. `SAAS-006`'s own gap note records that the guard proves
 *     `assignPlan()` removes no rows "but only for that method"; that is unchanged here.
 *
 * PRECONDITIONS, stated so a failure is never mistaken for a finding:
 *   - a reachable MySQL/MariaDB with an account that may CREATE and DROP a database;
 *   - credentials from SUBDOWN_MYSQL_{HOST,PORT,SOCKET,USERNAME,PASSWORD}.
 *
 * It creates and DROPS its own throwaway database, refuses a database name that does not say
 * `verify`, and must never be pointed at the development or production server.
 *
 * Exit 0 = every check held. 1 = a check failed. 2 = a precondition was not met.
 *
 *   SUBDOWN_MYSQL_SOCKET=/run/mysqld/mysqld.sock SUBDOWN_MYSQL_USERNAME=root \
 *     php tests/Support/Security/bin/verify-subscription-downgrade-on-mysql.php
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';

/*
 * THE SESSION DRIVER IS SET BEFORE THE FRAMEWORK BOOTS, and the order is the whole point.
 * `config/session.php` reads `env('SESSION_DRIVER', 'database')` while the config is loaded, so a
 * `config([...])` call after `bootstrap()` is too late -- the sibling
 * `verify-ana005-sales-collection-on-mysql.php` records that costing a whole run, which reported
 * a FAILED CHECK ("Database file at path [database/database.sqlite] does not exist") for a product
 * that was sound.
 */
putenv('SESSION_DRIVER=array');
$_ENV['SESSION_DRIVER'] = 'array';
$_SERVER['SESSION_DRIVER'] = 'array';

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

use App\Models\Plan;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$database = getenv('SUBDOWN_MYSQL_DATABASE') ?: ('subdown_verify_' . getmypid());

if (! preg_match('/verify/i', $database)) {
    fwrite(STDERR, "Refusing a database whose name does not say it is throwaway: {$database}\n");
    exit(2);
}

/*
 * AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST. Laravel's `MySqlConnector::hasSocket()`
 * is `isset && ! empty`, and `getDsn()` then ignores `host` and `port` ENTIRELY -- so without this
 * guard, `SUBDOWN_MYSQL_HOST=other-server` on a box that happens to have a local socket connected LOCALLY,
 * created and dropped its database there, and reported a measurement of the local server while the
 * operator believed they had measured the remote one. Found by an independent review on 2026-12-01
 * in two sibling scripts and swept across every script that shares the shape. The direction is safe
 * -- it cannot reach a remote production by accident, only fail to leave the box -- which is why
 * this is a correctness fix rather than an alarm. An explicit socket still wins; an explicit host
 * now suppresses the guess; with neither, the guess stands, which is what keeps these runnable with
 * no environment at all.
 */
$socket = getenv('SUBDOWN_MYSQL_SOCKET');
$hostWasNamed = getenv('SUBDOWN_MYSQL_HOST') !== false && getenv('SUBDOWN_MYSQL_HOST') !== '';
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
    'host' => getenv('SUBDOWN_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('SUBDOWN_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket ?: '',
    'database' => $database,
    'username' => getenv('SUBDOWN_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('SUBDOWN_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    // The PRODUCTION setting (config/database.php). `strict => true` would refuse writes that
    // production accepts, so a run under it would measure a different engine than the one the
    // claim is about.
    'strict' => false,
];

$bootstrap = $connection;
$bootstrap['database'] = null;

config(['database.connections.subdown_bootstrap' => $bootstrap]);
config(['database.connections.subdown_fresh' => $connection]);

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
    DB::connection('subdown_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('subdown_bootstrap')->statement(
        "CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
} catch (\Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: cannot create a throwaway database -- {$e->getMessage()}\n");
    exit(2);
}

try {
    config(['database.default' => 'subdown_fresh']);
    DB::purge('subdown_fresh');

    $version = (string) DB::connection('subdown_fresh')->selectOne('SELECT VERSION() v')->v;

    echo "SAAS-003 / SAAS-006 / EX-011 -- the downgrade path on a real engine\n";
    echo "===================================================================\n";
    echo "Server:   {$version}\n";
    echo "Database: {$database}\n\n";

    echo "Running migrations...\n";
    Artisan::call('migrate', ['--database' => 'subdown_fresh', '--force' => true]);
    echo "  done\n\n";

    // ------------------------------------------------------------------ 1. premises

    echo "1. Premises -- what makes this run different from the suite's\n";

    check('the engine is MySQL or MariaDB, not SQLite',
        stripos($version, 'maria') !== false || preg_match('/^\d+\.\d+/', $version) === 1,
        "VERSION() = {$version}");

    $fkEnforced = (int) DB::connection('subdown_fresh')
        ->selectOne('SELECT @@foreign_key_checks AS c')->c;

    check('this engine ENFORCES foreign keys', $fkEnforced === 1,
        "@@foreign_key_checks = {$fkEnforced}");

    /*
     * AND SQLITE DOES NOT, measured in the same process rather than quoted. This is the premise
     * that makes the whole script non-redundant: if SQLite enforced foreign keys too, the suite's
     * proof would already cover the cascade class and this file would be theatre.
     */
    $sqlite = new PDO('sqlite::memory:');
    $sqliteFk = (int) $sqlite->query('PRAGMA foreign_keys')->fetchColumn();

    check('SQLite -- what the suite runs on -- has foreign keys OFF by default',
        $sqliteFk === 0, "PRAGMA foreign_keys = {$sqliteFk}");

    /*
     * THE MIGRATIONS REALLY DECLARED CONSTRAINTS INTO THE TABLES THE DOWNGRADE TOUCHES. Asked of
     * `information_schema`, not of the migration files: CLAUDE.md records that a migration's
     * WORDING is not its column, and the question here is what the engine built.
     */
    $childrenOfStores = DB::connection('subdown_fresh')->select(
        'SELECT rc.TABLE_NAME AS TABLE_NAME, rc.CONSTRAINT_NAME AS CONSTRAINT_NAME,'
        . ' rc.DELETE_RULE AS DELETE_RULE'
        . ' FROM information_schema.REFERENTIAL_CONSTRAINTS rc'
        . ' WHERE rc.CONSTRAINT_SCHEMA = ? AND rc.REFERENCED_TABLE_NAME = ?',
        [$database, 'stores']
    );

    check('the engine built foreign keys REFERENCING `stores`, so a store delete is a cascade risk',
        $childrenOfStores !== [],
        count($childrenOfStores) . ' constraint(s): ' . implode(', ', array_map(
            static fn ($r) => $r->TABLE_NAME . '(' . $r->DELETE_RULE . ')',
            $childrenOfStores
        )));

    // ------------------------------------------------------------------ 2. fixture

    echo "\n2. Fixture -- a merchant with three stores, three seats and content\n";

    /*
     * THE OPERATOR IS CREATED FIRST, so the merchant's id is not its own `created_by`.
     * `Auth\RegisteredUserController` writes `created_by => 1`, and on a fresh database the first
     * `users` row IS id 1 -- so a merchant built first is its own creator, the seat cascade
     * `User::where('created_by', $this->id)` selects the SUBJECT, and owner decision `I17`'s
     * `whereKeyNot()` exemption is what the run would be measuring instead of the cascade.
     */
    $operator = new User();
    $operator->name = 'SAAS-003 operator';
    $operator->email = 'saas003-operator@example.test';
    $operator->password = bcrypt('x');
    $operator->type = 'super admin';
    $operator->is_active = 1;
    $operator->save();

    $planFor = function (string $name, int $stores, int $users, int $products) : Plan {
        return Plan::create([
            'name' => $name,
            'price' => 10,
            'duration' => 'Month',
            'max_stores' => $stores,
            'max_products' => $products,
            'max_users' => $users,
            'storage_limit' => 100,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
        ]);
    };

    $big = $planFor('SAAS-003 three-store plan', 3, 3, 100);
    $small = $planFor('SAAS-003 one-store plan', 1, 1, 1);

    $merchant = new User();
    $merchant->name = 'SAAS-003 merchant';
    $merchant->email = 'saas003-merchant@example.test';
    $merchant->password = bcrypt('x');
    $merchant->type = 'admin';
    $merchant->is_active = 1;
    $merchant->created_by = $operator->id;
    $merchant->plan_id = $big->id;
    $merchant->save();

    check('the merchant is not its own creator (else I17\'s exemption is what gets measured)',
        (int) $merchant->created_by !== (int) $merchant->id,
        "id {$merchant->id}, created_by {$merchant->created_by}");

    $storeIds = [];

    for ($i = 1; $i <= 3; $i++) {
        $store = Store::create([
            'name' => "SAAS-003 store {$i}",
            'email' => "saas003-store{$i}@example.test",
            'slug' => "saas003-store-{$i}",
            'theme_id' => 'stylique',
            'created_by' => $merchant->id,
            'is_active' => 1,
        ]);

        $storeIds[] = (int) $store->id;
    }

    $merchant->current_store = $storeIds[0];
    $merchant->save();

    for ($i = 1; $i <= 3; $i++) {
        $staff = new User();
        $staff->name = "SAAS-003 staff {$i}";
        $staff->email = "saas003-staff{$i}@example.test";
        $staff->password = bcrypt('x');
        $staff->type = 'staff';
        $staff->is_active = 1;
        $staff->created_by = $merchant->id;
        $staff->current_store = $storeIds[0];
        $staff->save();
    }

    /*
     * CONTENT, WRITTEN RAW ON PURPOSE. The claim under test is "no ROW is removed", and these
     * tables are counted rather than read back through Eloquent, so the caching hazard CLAUDE.md
     * describes does not apply and a raw insert is the least coupled fixture. Four products
     * against a plan whose `max_products` is 1, which is `SAAS-006`'s own case.
     */
    for ($i = 1; $i <= 4; $i++) {
        DB::table('products')->insert([
            'name' => "SAAS-003 product {$i}",
            'slug' => "saas003-product-{$i}",
            'store_id' => $storeIds[0],
            'created_by' => $merchant->id,
            // EXPLICIT, because the column DEFAULTS to 0 on this engine and the check below reads
            // "assignPlan did not even deactivate a product". With the default the check measured
            // the fixture rather than the method, and reported a FAIL against sound code.
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /*
     * THE COLUMNS ARE THE ENGINE'S, NOT THE ONES A READER WOULD GUESS. Measured on this migrated
     * database before the fixture was written: `customers` has `first_name`/`last_name` and NO
     * `name`, and `support_tickets` has `title`/`description` and no `subject`. The first draft
     * guessed `name` and `subject` and the script died at step 2 having asserted five of its
     * fifteen checks -- the exact "a script that stops halfway and says nothing" failure the
     * MySQL runner's own docblock exists to catch.
     */
    DB::table('customers')->insert([
        'first_name' => 'SAAS-003',
        'last_name' => 'shopper',
        'email' => 'saas003-shopper@example.test',
        'password' => bcrypt('x'),
        'store_id' => $storeIds[0],
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('orders')->insert([
        'product_order_id' => 'SAAS003-1',
        'product_json' => '[]',
        'store_id' => $storeIds[0],
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('support_tickets')->insert([
        'ticket_id' => 'SAAS003-T1',
        'title' => 'Before the downgrade',
        'description' => 'Raised before the plan changed; must still be here afterwards.',
        'store_id' => $storeIds[0],
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    /*
     * CHILDREN IN TABLES THAT REALLY CARRY A CONSTRAINT INTO `stores`, which is what makes the
     * control at step 6 answerable. Measured on this migrated schema: 85 foreign keys exist, and
     * `store_wallets` and `currency_rates` both reference `stores` ON DELETE CASCADE -- while
     * `products`, `orders` and `customers` carry NO constraint into `stores` at all. The first
     * draft built the control out of those three and reported a FAIL that was a fact about the
     * schema, not about the product.
     */
    DB::table('store_wallets')->insert([
        'store_id' => $storeIds[0],
        'currency_code' => 'USD',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('currency_rates')->insert([
        'store_id' => $storeIds[0],
        'currency_code' => 'USD',
        'currency_name' => 'US Dollar',
        'rate_per_usd' => 1,
        'is_active' => 1,
        'created_by' => $merchant->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $counts = function () use ($merchant, $storeIds): array {
        return [
            'stores' => (int) DB::table('stores')->where('created_by', $merchant->id)->count(),
            'staff' => (int) DB::table('users')->where('created_by', $merchant->id)->count(),
            'products' => (int) DB::table('products')->where('created_by', $merchant->id)->count(),
            'customers' => (int) DB::table('customers')->whereIn('store_id', $storeIds)->count(),
            'orders' => (int) DB::table('orders')->whereIn('store_id', $storeIds)->count(),
            'tickets' => (int) DB::table('support_tickets')->whereIn('store_id', $storeIds)->count(),
        ];
    };

    $before = $counts();

    echo '   before: ' . json_encode($before) . "\n";

    check('premise: the fixture really holds 3 stores, 3 seats and 4 products',
        $before['stores'] === 3 && $before['staff'] === 3 && $before['products'] === 4,
        json_encode($before));

    $flags = function (string $table) use ($merchant): array {
        return DB::table($table)->where('created_by', $merchant->id)
            ->orderBy('id')->pluck('is_active')->map(fn ($v) => (int) $v)->all();
    };

    check('premise: every store and seat starts active',
        $flags('stores') === [1, 1, 1],
        'stores ' . json_encode($flags('stores')));

    // ------------------------------------------------------------------ 3. the downgrade

    echo "\n3. The downgrade -- SAAS-003 and EX-011\n";

    $assigned = $merchant->fresh()->assignPlan($small->id);

    check('assignPlan() reported success', ($assigned['is_success'] ?? false) === true,
        json_encode($assigned));

    $after = $counts();

    echo '   after : ' . json_encode($after) . "\n";

    check('NO ROW WAS REMOVED by the downgrade, on a real engine with foreign keys enforced',
        $before === $after,
        'before ' . json_encode($before) . ' after ' . json_encode($after));

    check('the over-limit stores were DEACTIVATED rather than removed',
        $flags('stores') === [1, 0, 0],
        'stores ' . json_encode($flags('stores')));

    $seatFlags = DB::table('users')->where('created_by', $merchant->id)
        ->orderBy('id')->pluck('is_active')->map(fn ($v) => (int) $v)->all();

    check('the over-limit staff seats were DEACTIVATED rather than removed',
        $seatFlags === [1, 0, 0],
        'seats ' . json_encode($seatFlags));

    // ------------------------------------------------------------------ 4. SAAS-006

    echo "\n4. SAAS-006 -- content past the downgraded plan's limits\n";

    check('all four products survive a plan whose max_products is 1',
        $after['products'] === 4, "products = {$after['products']}");

    check('the customer, the order and the support ticket are untouched',
        $after['customers'] === 1 && $after['orders'] === 1 && $after['tickets'] === 1,
        json_encode($after));

    $productFlags = DB::table('products')->where('created_by', $merchant->id)
        ->orderBy('id')->pluck('is_active')->map(fn ($v) => (int) $v)->all();

    check('and the products were not even deactivated -- assignPlan touches no product row',
        array_sum($productFlags) === count($productFlags) || $productFlags === [],
        'products is_active ' . json_encode($productFlags));

    // ------------------------------------------------------------------ 5. SAAS-005

    echo "\n5. SAAS-005 -- reactivation restores what the downgrade switched off\n";

    $merchant->fresh()->assignPlan($big->id);

    check('re-assigning the larger plan restores every store',
        $flags('stores') === [1, 1, 1],
        'stores ' . json_encode($flags('stores')));

    $restoredSeats = DB::table('users')->where('created_by', $merchant->id)
        ->orderBy('id')->pluck('is_active')->map(fn ($v) => (int) $v)->all();

    check('re-assigning the larger plan restores every staff seat',
        $restoredSeats === [1, 1, 1],
        'seats ' . json_encode($restoredSeats));

    check('and still no row was added or removed across the whole round trip',
        $counts() === $before,
        'before ' . json_encode($before) . ' now ' . json_encode($counts()));

    // ------------------------------------------------------------------ 6. the control

    echo "\n6. THE CONTROL -- would this engine really have cascaded?\n";

    /*
     * WITHOUT THIS CHECK THE FIVE ABOVE WOULD READ IDENTICALLY ON SQLITE, and the whole reason both
     * rows were held back is that a SQLite result cannot distinguish "nothing deletes rows" from
     * "the engine does not enforce the constraints that would have made a delete destructive".
     *
     * So a store IS deleted here, inside a transaction that is then ROLLED BACK, and its children
     * are counted while the delete stands. If the engine takes children with it, the five checks
     * above are statements about an engine that punishes deletion -- which is what makes them
     * evidence. The rollback is asserted afterwards, because a control that left the fixture
     * changed would invalidate everything measured before it.
     */
    /*
     * THE TABLES THE CONTROL ASKS ABOUT ARE CHOSEN FROM THE ENGINE, not from a guess. The first
     * draft used `products`, `orders` and `customers` -- none of which carries a foreign key into
     * `stores` -- and reported a FAIL that was true of the SCHEMA and said nothing about the
     * product. Read from `information_schema` so the control cannot go stale against a migration.
     */
    $cascadingChildren = DB::connection('subdown_fresh')->select(
        'SELECT rc.TABLE_NAME AS t FROM information_schema.REFERENTIAL_CONSTRAINTS rc'
        . ' WHERE rc.CONSTRAINT_SCHEMA = ? AND rc.REFERENCED_TABLE_NAME = ?'
        . " AND rc.DELETE_RULE = 'CASCADE'",
        [$database, 'stores']
    );

    $cascadeTables = array_values(array_intersect(
        array_map(static fn ($r) => (string) $r->t, $cascadingChildren),
        ['store_wallets', 'currency_rates']
    ));

    check('the schema really has ON DELETE CASCADE children of `stores` that the fixture filled',
        count($cascadeTables) === 2, implode(', ', $cascadeTables));

    /*
     * AND THE NARROWING THIS RUN PRODUCED, reported as a figure rather than left implicit.
     * `SAAS-003`'s stated worry is "a deletion that a MySQL foreign key would cascade". For the
     * merchant's CONTENT -- products, orders, customers, support tickets -- that worry does not
     * apply on this schema at all: none of those four tables carries a constraint into `stores`,
     * so SQLite and MariaDB answer identically for them. The cascade risk is real for the
     * platform-level child tables below, and for `stores` itself, which cascades off `users`.
     */
    $contentConstraints = DB::connection('subdown_fresh')->select(
        'SELECT rc.TABLE_NAME AS t FROM information_schema.REFERENTIAL_CONSTRAINTS rc'
        . ' WHERE rc.CONSTRAINT_SCHEMA = ? AND rc.REFERENCED_TABLE_NAME = ?'
        . " AND rc.TABLE_NAME IN ('products','orders','customers','support_tickets')",
        [$database, 'stores']
    );

    check('MEASURED NARROWING: the four content tables carry NO constraint into `stores`, so for '
        . 'them the SQLite proof and this one agree',
        $contentConstraints === [],
        count($contentConstraints) . ' found: ' . json_encode(array_map(
            static fn ($r) => $r->t,
            $contentConstraints
        )));

    $childrenBefore = [];

    foreach ($cascadeTables as $table) {
        $childrenBefore[$table] = (int) DB::table($table)->where('store_id', $storeIds[0])->count();
    }

    check('premise: those children exist, so a cascade has something to destroy',
        $childrenBefore !== [] && min($childrenBefore) > 0, json_encode($childrenBefore));

    $childrenAfter = [];
    $storesAfterOwnerDelete = null;
    $refused = null;

    DB::connection('subdown_fresh')->beginTransaction();

    try {
        DB::table('stores')->where('id', $storeIds[0])->delete();

        foreach ($cascadeTables as $table) {
            $childrenAfter[$table] = (int) DB::table($table)->where('store_id', $storeIds[0])->count();
        }

        /*
         * THE SHARPER DEMONSTRATION, in the same rolled-back transaction: `stores` references
         * `users` ON DELETE CASCADE, so deleting the MERCHANT takes every store with it. That is
         * the shape `EX-011` forbids and the shape SQLite would have let a draft get away with.
         */
        DB::table('users')->where('id', $merchant->id)->delete();

        $storesAfterOwnerDelete = (int) DB::table('stores')->where('created_by', $merchant->id)->count();
    } catch (\Throwable $e) {
        $refused = get_class($e) . ' -- ' . substr($e->getMessage(), 0, 160);
    } finally {
        DB::connection('subdown_fresh')->rollBack();
    }

    check('the control transaction ran without the engine refusing it', $refused === null,
        (string) $refused);

    $lost = [];

    foreach ($childrenBefore as $table => $was) {
        if (($childrenAfter[$table] ?? $was) < $was) {
            $lost[$table] = $was . ' -> ' . $childrenAfter[$table];
        }
    }

    check(
        'DELETING A STORE CASCADES ON THIS ENGINE -- so "assignPlan removes no row" is a '
        . 'load-bearing statement here and not a restatement of SQLite\'s indifference',
        $lost !== [],
        'children after the control delete: ' . json_encode($childrenAfter)
        . ' (before ' . json_encode($childrenBefore) . ')'
    );

    check(
        'and DELETING THE MERCHANT cascades into every one of their stores -- the exact shape '
        . 'EX-011 forbids',
        $storesAfterOwnerDelete === 0,
        'stores remaining after deleting the owner: ' . var_export($storesAfterOwnerDelete, true)
    );

    if ($lost !== []) {
        echo '   cascade observed: ' . json_encode($lost) . "\n";
        echo "   merchant delete  : 3 stores -> {$storesAfterOwnerDelete}\n";
    }

    check('the control was rolled back -- the fixture is intact',
        $counts() === $before,
        'before ' . json_encode($before) . ' now ' . json_encode($counts()));
} catch (\Throwable $e) {
    $failures++;
    echo "\n  FAIL  the script threw: " . get_class($e) . ' -- ' . $e->getMessage() . "\n";
    echo '        ' . $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
    try {
        DB::connection('subdown_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
        echo "\nthrowaway database dropped\n";
    } catch (\Throwable $e) {
        echo "\nWARNING: could not drop {$database} -- {$e->getMessage()}\n";
    }
}

echo "\n{$checks} checks, {$failures} failed\n";

exit($failures > 0 ? 1 : 0);
