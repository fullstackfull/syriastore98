#!/usr/bin/env php
<?php

/**
 * P05-19 -- THE STORE-ANALYTICS SCREEN'S SIX VISIT READS, DRIVEN ON A REAL MySQL.
 * =================================================================================================
 *
 * WHY THIS IS NOT A FEATURE TEST, AND IT IS NOT THE USUAL REASON. `ThemeAnalyticController::index()`
 * is unreachable by the suite, but not because of a date function: its page-URL filter ends in an
 * `orWhere` on the `regexp` OPERATOR, which SQLite does not implement (`no such function: regexp`).
 * `KnownUnrenderableRoutesTest`'s docblock already lists `/themean-alytic` as one of the two
 * "ENVIRONMENT, NOT DEFECTS" members of its set: it answers HTTP 500 under the suite and works in
 * production.
 *
 * That statement is the FIRST of the handler's six reads, so under SQLite it throws before the
 * device, browser and platform reads ever run. `ThemeAnalyticVisitPredicateTest` reaches what it
 * can -- the first read's bindings, captured with `DB::beforeExecuting()` which fires before the
 * refusal, and `getStoreOrderChart()`'s two reads driven directly -- and the three it cannot reach
 * are measured here, on the engine the product runs on, with the screen actually rendering.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE DEFECT THIS EXISTS FOR
 * -------------------------------------------------------------------------------------------------
 *
 * The four reads in `index()` took the store from the principal's own `current_store` COLUMN while
 * the permission gate and `getStoreOrderChart()` used `getCurrentStore()`. Those are different
 * values: the helper falls back to `Store::where('created_by', $user->id)->first()` when the column
 * is empty, and the column really can be empty for a merchant who owns a store and has never
 * switched to it -- `App\Support\Tenancy\OperatorStoreSelection` records that case as legitimate and
 * keeps it.
 *
 * AND AN EMPTY COLUMN IS NOT "NO ROWS". The query builder compiles a null binding to
 * `store_id IS NULL`, and `shetabit_visits.store_id` is NULLABLE (the app's own
 * `2024_01_26_112423_create_visits_table` migration). The application WRITES such rows:
 * `AppServiceProvider`'s `Visit::creating` hook fills the column from
 * `App\Services\SanitisedVisitor::attributedStoreId()`, and that hook's own comment says "a console
 * run, a queue job or an unknown slug resolves null and the row honestly names no store". So the
 * four reads served the platform's unattributed traffic -- request URLs, device, browser and
 * platform strings, and a distinct-IP count -- to a merchant.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IS CHECKED, against a seeded three-way fixture: the reader's store, a SECOND TENANT, and
 *  rows attributed to NO store.
 * -------------------------------------------------------------------------------------------------
 *
 *   1. the premise: SQLite really lacks `regexp`, so this script is not redundant -- and MySQL
 *      really has it, so the screen renders here;
 *   2. the premise: `shetabit_visits.store_id` really is nullable ON THIS ENGINE, read from
 *      `information_schema` rather than from the migration's wording (CLAUDE.md: "the migrations
 *      are not the schema");
 *   3. the premise: `where('store_id', <empty>)` really compiles to `store_id IS NULL` and really
 *      selects the unattributed rows -- so the absence checks below are refusals, not empty tables;
 *   4. the screen renders (HTTP 200) for a merchant who has never switched store;
 *   5. the POSITIVE CONTROL: that merchant's own device, browser, platform and page URL are on the
 *      page, so every absence below can see something;
 *   6. the unattributed rows' four dimensions are absent;
 *   7. the SECOND TENANT's four dimensions are absent;
 *   8. every executed statement against `shetabit_visits` binds that merchant's own store id, and
 *      none of them compiles to `store_id IS NULL` -- which covers all six reads at once, including
 *      the three the suite cannot execute;
 *   9. the merchant who HAS switched is unchanged: their own four dimensions render.
 *
 * -------------------------------------------------------------------------------------------------
 *  PRECONDITIONS, stated so a failure is not mistaken for a defect
 * -------------------------------------------------------------------------------------------------
 *
 *   - a reachable MySQL/MariaDB with an account that may CREATE and DROP a database;
 *   - credentials from FRESH_MYSQL_{HOST,PORT,SOCKET,USERNAME,PASSWORD}, defaulting to root on
 *     127.0.0.1:3306 with no password and a discovered socket;
 *   - `SESSION_DRIVER=array`, which this script sets for itself before the framework boots. The
 *     sibling ANA-005 harness records why: `config/session.php` defaults to the `database` driver
 *     and would touch a sqlite session table that does not exist, reporting a precondition as a
 *     failed check.
 *
 * WHAT THIS DOES NOT PROVE, stated so it is not cited for more than it shows:
 *   * NOTHING ABOUT THE PERMISSION GATE. The request goes through the route, so
 *     `MerchantPermissions::allowsAny()` does run -- but who may read this screen is
 *     `StoreAnalyticsPermissionTest`'s subject, not this script's.
 *   * NOTHING ABOUT THE PLATFORM OPERATOR. `index()`'s own `type != 'super admin'` branch sends
 *     them to the dashboard, so no operator principal is driven here.
 *
 * It creates and DROPS its own throwaway database, refuses any database name that does not say
 * `verify`, and must never be pointed at the development or production server.
 *
 * Exit 0 = every check held. Exit 1 = a check failed. Exit 2 = a precondition was not met.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';

/* BEFORE `bootstrap()`, because `config/session.php` reads `env()` while the config is loaded. */
putenv('SESSION_DRIVER=array');
$_ENV['SESSION_DRIVER'] = 'array';
$_SERVER['SESSION_DRIVER'] = 'array';

/*
 * A THROWAWAY `APP_KEY`, GENERATED HERE AND NEVER WRITTEN DOWN -- AND THE FIRST RUN FAILED FOR WANT
 * OF IT, WHICH IS WORTH RECORDING BECAUSE OF HOW IT FAILED.
 *
 * This script drives the real route through the HTTP kernel, so the cookie and session middleware
 * run, and they need an encrypter. A container with no `.env` has no `APP_KEY`, so every request
 * answered HTTP 500 with `MissingAppKeyException` -- and the run reported `31 checks, 11 failed`
 * with EVERY ABSENCE CHECK GREEN: "the other tenant's device is absent" is trivially true of an
 * error page. It was the POSITIVE CONTROLS that failed, which is exactly what they are for; without
 * them this script would have printed a clean bill of health for a screen it never rendered.
 *
 * A RANDOM KEY PER RUN, not a literal: nothing here encrypts anything that is read back, so the
 * value is irrelevant, and a committed key -- even a throwaway one -- is a secret-shaped string in
 * the repository. The real `APP_KEY` is in git history and unrotated (CLAUDE.md), which is a reason
 * to be careful with the shape, not to reuse it.
 */
if (getenv('APP_KEY') === false || getenv('APP_KEY') === '') {
    $throwawayKey = 'base64:' . base64_encode(random_bytes(32));
    putenv('APP_KEY=' . $throwawayKey);
    $_ENV['APP_KEY'] = $throwawayKey;
    $_SERVER['APP_KEY'] = $throwawayKey;
}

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

use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$database = getenv('FRESH_MYSQL_DATABASE') ?: ('theme_analytic_visit_verify_' . getmypid());

if (! preg_match('/verify/i', $database)) {
    fwrite(STDERR, "Refusing a database whose name does not say it is throwaway: {$database}\n");
    exit(2);
}

/*
 * AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST. Laravel's `MySqlConnector::hasSocket()`
 * is `isset && ! empty`, and `getDsn()` then ignores `host` and `port` ENTIRELY -- so without this
 * guard, `FRESH_MYSQL_HOST=other-server` on a box that happens to have a local socket connected LOCALLY,
 * created and dropped its database there, and reported a measurement of the local server while the
 * operator believed they had measured the remote one. Found by an independent review on 2026-12-01
 * in two sibling scripts and swept across every script that shares the shape. The direction is safe
 * -- it cannot reach a remote production by accident, only fail to leave the box -- which is why
 * this is a correctness fix rather than an alarm. An explicit socket still wins; an explicit host
 * now suppresses the guess; with neither, the guess stands, which is what keeps these runnable with
 * no environment at all.
 */
$socket = getenv('FRESH_MYSQL_SOCKET');
$hostWasNamed = getenv('FRESH_MYSQL_HOST') !== false && getenv('FRESH_MYSQL_HOST') !== '';
if ($socket === false && ! $hostWasNamed) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock'] as $candidate) {
        if (file_exists($candidate)) { $socket = $candidate; break; }
    }
}

$connection = [
    'driver' => 'mysql',
    'host' => getenv('FRESH_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('FRESH_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket ?: '',
    'database' => $database,
    'username' => getenv('FRESH_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('FRESH_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => false,
];

$bootstrap = $connection;
$bootstrap['database'] = null;

config(['database.connections.tav_bootstrap' => $bootstrap]);
config(['database.connections.tav_fresh' => $connection]);

/* The product, not the debug bar: CLAUDE.md records a harness measuring `.phpdebugbar` strings. */
config(['app.debug' => false]);

$checks = 0;
$failures = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) { echo "  ok    {$what}\n"; return; }
    $failures++;
    echo "  FAIL  {$what}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
}

/**
 * Insert one visit row. RAW, so no model event and no cache can stand between this and the table.
 *
 * `store_id` is passed explicitly -- including as NULL -- which is why the `Visit::creating` hook
 * that fills it does not interfere: it only acts when the column is already null on a MODEL save,
 * and this is a builder insert that never reaches the model layer at all.
 */
function visit(?int $storeId, string $marker): void
{
    DB::table('shetabit_visits')->insert([
        'store_id' => $storeId,
        'method' => 'GET',
        'url' => 'http://example.test/product/' . strtolower($marker),
        'device' => 'ZZDevice' . $marker,
        'browser' => 'ZZBrowser' . $marker,
        'platform' => 'ZZPlatform' . $marker,
        'ip' => '198.51.100.' . (crc32($marker) % 200 + 1),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

try {
    DB::connection('tav_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('tav_bootstrap')->statement(
        "CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
} catch (\Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: cannot create a throwaway database -- {$e->getMessage()}\n");
    exit(2);
}

$exit = 0;

try {
    config(['database.default' => 'tav_fresh']);
    DB::purge('tav_fresh');

    echo "P05-19 -- the store-analytics screen's visit predicate\n";
    echo "=====================================================\n";
    echo 'Server:   ' . DB::connection('tav_fresh')->selectOne('SELECT VERSION() v')->v . "\n";
    echo "Database: {$database}\n\n";

    echo "Running migrations...\n";
    Artisan::call('migrate', ['--database' => 'tav_fresh', '--force' => true]);
    echo "  done\n\n";

    // ---------------------------------------------------------------- 1. why this is not a test

    echo "1. Why this cannot be a Feature test\n";

    $sqlite = new PDO('sqlite::memory:');
    $regexpMissing = false;
    try {
        $sqlite->query("SELECT 'a' REGEXP 'a'");
    } catch (\Throwable $e) {
        $regexpMissing = str_contains($e->getMessage(), 'no such function');
    }
    check('SQLite has no REGEXP, so /themean-alytic answers 500 under the suite', $regexpMissing);

    $engineHasRegexp = false;
    try {
        $engineHasRegexp = (int) DB::selectOne("SELECT ('abc' REGEXP 'b') AS m")->m === 1;
    } catch (\Throwable $e) {
        $engineHasRegexp = false;
    }
    check('this engine DOES have REGEXP, so the screen really renders here', $engineHasRegexp);

    // ---------------------------------------------------------------- 2. the schema, measured

    echo "\n2. The schema, from information_schema and not from the migration's wording\n";

    $column = DB::selectOne(
        'SELECT IS_NULLABLE n FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$database, 'shetabit_visits', 'store_id']
    );

    check('shetabit_visits.store_id exists', $column !== null);
    check(
        'shetabit_visits.store_id is NULLABLE, so `IS NULL` selects real rows rather than none',
        $column !== null && strtoupper((string) $column->n) === 'YES',
        $column === null ? 'column absent' : ('IS_NULLABLE=' . $column->n)
    );

    // ---------------------------------------------------------------- the fixture

    $owner = User::create([
        'name' => 'Never Switched',
        'email' => 'neverswitched' . getmypid() . '@example.test',
        'password' => bcrypt('secret-' . getmypid()),
        'type' => 'admin',
        'created_by' => 1,
        'is_active' => 1,
        'email_verified_at' => now(),
        'lang' => 'en',
    ]);

    $store = Store::create([
        'name' => 'Never Switched Store',
        'email' => 'nsstore' . getmypid() . '@example.test',
        'theme_id' => 'stylique',
        'slug' => 'ns-store-' . getmypid(),
        'created_by' => $owner->id,
        'is_active' => 1,
    ]);

    /* THE COLUMN IS LEFT EMPTY ON PURPOSE: that divergence from `getCurrentStore()` is the whole
       subject. Written raw so no model default can fill it behind this script's back. */
    DB::table('users')->where('id', $owner->id)->update(['current_store' => null]);

    $otherOwner = User::create([
        'name' => 'Other Tenant',
        'email' => 'othertenant' . getmypid() . '@example.test',
        'password' => bcrypt('secret-' . getmypid()),
        'type' => 'admin',
        'created_by' => 1,
        'is_active' => 1,
        'email_verified_at' => now(),
        'lang' => 'en',
    ]);

    $otherStore = Store::create([
        'name' => 'Other Tenant Store',
        'email' => 'otstore' . getmypid() . '@example.test',
        'theme_id' => 'stylique',
        'slug' => 'ot-store-' . getmypid(),
        'created_by' => $otherOwner->id,
        'is_active' => 1,
    ]);

    /*
     * THE PERMISSION IS GRANTED EXPLICITLY, AND THE SECOND RUN FAILED FOR WANT OF IT -- HTTP 302,
     * every absence check still green. `MerchantPermissions::names()` has NO tenant-owner limb: it
     * answers `[*]` for the platform operator and otherwise reads the principal's roles and direct
     * grants, so a brand-new merchant with no role holds nothing and `index()` redirects with
     * "Permission denied." before any read. Who may read this screen is
     * `StoreAnalyticsPermissionTest`'s subject, so here it is simply satisfied -- but satisfied
     * VISIBLY, because a precondition that quietly turns every absence assertion into a free pass
     * is the shape this project has paid for repeatedly.
     */
    $grant = function (User $principal) {
        $permission = \App\Models\Permission::firstOrCreate(
            ['name' => 'Manage Store Analytics'],
            ['display_name' => 'Manage Store Analytics']
        );

        $role = \App\Models\Role::forceCreate([
            'name' => 'tav-role-' . $principal->id,
            'display_name' => 'Store Analytics',
            'guard_name' => 'web',
            'created_by' => $principal->creatorId(),
            'store_id' => null,
        ]);

        $role->givePermission($permission);
        $principal->addRole($role);
        $principal->flushCache();
    };

    $grant($owner->fresh());
    $grant($otherOwner->fresh());

    visit((int) $store->id, 'Mine');
    visit((int) $otherStore->id, 'Victim');
    visit(null, 'Orphan');

    // ---------------------------------------------------------------- 3. the old predicate

    echo "\n3. The OLD predicate, run verbatim, so the absences below are refusals\n";

    Auth::login($owner->fresh());

    $resolved = (int) getCurrentStore();
    check(
        'getCurrentStore() resolves the OWNED store although current_store is empty',
        $resolved === (int) $store->id,
        "resolved {$resolved}, store {$store->id}"
    );

    $emptyColumn = $owner->fresh()->current_store;
    $old = DB::table('shetabit_visits')->where('store_id', $emptyColumn);

    check(
        'where(store_id, <empty column>) compiles to `store_id is null`',
        str_contains(strtolower($old->toSql()), 'store_id` is null'),
        $old->toSql()
    );
    check(
        'and that predicate selects the UNATTRIBUTED row -- 1, not 0',
        $old->count() === 1,
        'selected ' . $old->count()
    );

    check(
        'the repaired expression resolves the same store as the gate, so nobody legitimate is narrowed',
        \App\Support\Tenancy\OperatorStoreSelection::reportStoreId() === (int) $store->id
    );

    // ---------------------------------------------------------------- 4..8 the screen

    echo "\n4. The screen, rendered on this engine for the merchant who never switched\n";

    $statements = [];
    DB::beforeExecuting(static function ($query, $bindings) use (&$statements): void {
        if (str_contains((string) $query, 'shetabit_visits') && ! str_contains((string) $query, 'insert into')) {
            $statements[] = ['sql' => (string) $query, 'bindings' => (array) $bindings];
        }
    });

    $kernel = app(Illuminate\Contracts\Http\Kernel::class);

    $render = function (User $actor) use ($kernel): array {
        Auth::login($actor->fresh());

        $request = Illuminate\Http\Request::create('/themean-alytic', 'GET');
        $request->setUserResolver(fn () => $actor->fresh());

        $response = $kernel->handle($request);

        if ($response->getStatusCode() !== 200 && getenv('TAV_DEBUG')) {
            echo "\n---- body ----\n", substr((string) $response->getContent(), 0, 4000), "\n---- end ----\n";
        }

        return [$response->getStatusCode(), (string) $response->getContent()];
    };

    [$status, $html] = $render($owner->fresh());

    check('the screen rendered HTTP 200', $status === 200, "HTTP {$status}");

    /* POSITIVE CONTROL FIRST. Without it every absence below is satisfied by a blank page. */
    foreach (['ZZDeviceMine', 'ZZBrowserMine', 'ZZPlatformMine', 'product/mine'] as $needle) {
        check("positive control: the merchant's own `{$needle}` is on the page", str_contains($html, $needle));
    }

    echo "\n5. The unattributed rows are not served\n";

    foreach (['ZZDeviceOrphan', 'ZZBrowserOrphan', 'ZZPlatformOrphan', 'product/orphan'] as $needle) {
        check("`{$needle}` (store_id IS NULL) is absent", ! str_contains($html, $needle));
    }

    echo "\n6. The second tenant's rows are not served\n";

    foreach (['ZZDeviceVictim', 'ZZBrowserVictim', 'ZZPlatformVictim', 'product/victim'] as $needle) {
        check("`{$needle}` (another tenant) is absent", ! str_contains($html, $needle));
    }

    echo "\n7. Every executed visit read, including the three the suite cannot reach\n";

    check(
        'the screen issued at least six reads against shetabit_visits',
        count($statements) >= 6,
        'issued ' . count($statements)
    );

    $nullPredicates = 0;
    $unbound = 0;

    foreach ($statements as $statement) {
        if (str_contains(strtolower($statement['sql']), 'store_id` is null')) {
            $nullPredicates++;
        }

        $bound = array_map(static fn ($b) => is_numeric($b) ? (int) $b : $b, $statement['bindings']);

        if (! in_array((int) $store->id, $bound, true)) {
            $unbound++;
        }
    }

    check(
        'no visit read compiled to `store_id is null`',
        $nullPredicates === 0,
        "{$nullPredicates} of " . count($statements) . ' did'
    );
    check(
        "every visit read binds this merchant's own store id",
        $unbound === 0,
        "{$unbound} of " . count($statements) . ' did not'
    );

    echo "\n8. The merchant who HAS switched is unchanged\n";

    DB::table('users')->where('id', $otherOwner->id)->update(['current_store' => $otherStore->id]);
    (new User)->flushCache();

    [$otherStatus, $otherHtml] = $render($otherOwner->fresh());

    check('their screen rendered HTTP 200', $otherStatus === 200, "HTTP {$otherStatus}");

    foreach (['ZZDeviceVictim', 'ZZBrowserVictim', 'ZZPlatformVictim', 'product/victim'] as $needle) {
        check("they still read their own `{$needle}`", str_contains($otherHtml, $needle));
    }

    foreach (['ZZDeviceMine', 'ZZDeviceOrphan'] as $needle) {
        check("and not `{$needle}`", ! str_contains($otherHtml, $needle));
    }
} catch (\Throwable $e) {
    $failures++;
    echo '  FAIL  the script threw: ' . $e::class . ' -- ' . $e->getMessage() . "\n";
    echo '        ' . $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
    try {
        DB::connection('tav_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    } catch (\Throwable $e) {
        fwrite(STDERR, "WARNING: could not drop {$database} -- {$e->getMessage()}\n");
    }
}

echo "\n===========================================================\n";
echo "{$checks} checks, {$failures} failed\n";

exit($failures > 0 ? 1 : 0);
