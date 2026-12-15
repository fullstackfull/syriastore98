<?php

/**
 * GAP-192 / SAAS-007 — THE SUBSCRIPTION CLASSIFIER, AGAINST A REAL MySQL SERVER.
 * =================================================================================================
 *
 * WHY THIS EXISTS, AND WHY IT IS NOT A TEST. `SaasRevenueFigures::subscriptions()` is the half of
 * the platform-revenue producer that decides WHICH subscriptions are MRR. It runs one grouped query
 * over `users` left-joined to `plans`, and three of the things it depends on cannot be measured by
 * the suite, which runs on SQLite:
 *
 *   1. IT GROUPS BY SELECT ALIASES (`plan_missing`, `expiry`, `trialling`). The class docblock
 *      claims "MySQL, MariaDB and SQLite all accept that; the standard does not" — and
 *      `verify-saas-revenue-on-mysql.php` [3] verifies the aliased GROUP BY of the OTHER query,
 *      `planOrderGroups()`. Nothing verified THIS one, which is the one whose aliases are
 *      `case` expressions, and the grace limb added for `J27` made it a FOUR-limb `case`.
 *   2. THE EXPIRY COMPARISONS ARE STRING COMPARISONS ON A VARCHAR COLUMN
 *      (`$table->string('plan_expire_date')`), so they are subject to MySQL's collation and its
 *      PAD SPACE semantics, neither of which SQLite shares. The grace boundary is one of those
 *      comparisons, and a boundary is where these figures have actually been wrong.
 *   3. `users.plan_id` IS NOT THE TYPE IT LOOKS LIKE. `create_users_table` declares it
 *      `unsignedBigInteger` with a foreign key ONLY `if (Schema::hasTable('plans'))`, and on a
 *      fresh run `plans` is created nine years of timestamps LATER — so the `else` branch takes it
 *      and the column is a VARCHAR. The producer then left-joins a VARCHAR to a BIGINT, and whether
 *      that join matches at all is what separates a counted subscription from the
 *      `plan_missing` bucket. This script records what the migrations really build rather than
 *      repeating what they look like. (The normalisation is known GATE F work — SCHEMA-08 — and is
 *      not this script's to fix. It is measured so a figure is not read off an assumption.)
 *
 * WHAT IT DOES NOT ESTABLISH. The migrations are not the schema (CLAUDE.md §1): this builds a FRESH
 * schema from the shipped migration files and measures that. Production's own `users` table can only
 * be settled by `SHOW CREATE TABLE users` there, which nothing in this container may reach.
 *
 * HOW TO RUN. Point it at any throwaway MySQL or MariaDB you control. It creates and drops its own
 * database and touches nothing else:
 *
 *   SAASREV_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   SAASREV_MYSQL_DATABASE=saasbuckets_verify \
 *   SAASREV_MYSQL_USERNAME=root \
 *   SAASREV_MYSQL_PASSWORD= \
 *   php tests/Support/Security/bin/verify-saas-subscription-buckets-on-mysql.php
 *
 * or with SAASREV_MYSQL_HOST / SAASREV_MYSQL_PORT instead of a socket.
 *
 * NEVER POINT IT AT THE DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and DROP
 * DATABASE, and refuses a database name containing neither 'saas' nor 'verify'.
 *
 * Exit code 0 means every assertion held.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use App\Services\SaasRevenueFigures;
use App\Support\Saas\SubscriptionLifecycle;
use Carbon\CarbonImmutable;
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

/** Call a private static on the shipped class, so this script measures the real code path. */
function shipped(string $method, array $args = []): mixed
{
    $m = new ReflectionMethod(SaasRevenueFigures::class, $method);
    $m->setAccessible(true);

    return $m->invokeArgs(null, $args);
}

// -------------------------------------------------------------------------------------------------
// PRECONDITIONS
// -------------------------------------------------------------------------------------------------

$database = getenv('SAASREV_MYSQL_DATABASE') ?: 'saasbuckets_verify';

if (! str_contains($database, 'saas') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'saas' nor 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

$socket = getenv('SAASREV_MYSQL_SOCKET') ?: '';
$host = getenv('SAASREV_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('SAASREV_MYSQL_PORT') ?: '3306';
$username = getenv('SAASREV_MYSQL_USERNAME') ?: 'root';
$password = getenv('SAASREV_MYSQL_PASSWORD');
$password = $password === false ? '' : $password;

$mysql = [
    'driver' => 'mysql',
    'url' => null,
    'host' => $host,
    'port' => $port,
    'unix_socket' => $socket,
    'database' => $database,
    'username' => $username,
    'password' => $password,
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'prefix_indexes' => true,
    // `strict => false` IS THE PRODUCTION SETTING (config/database.php).
    'strict' => false,
    'engine' => null,
];

config([
    'database.connections.saasrev' => $mysql,
    'database.connections.saasrev_root' => array_merge($mysql, ['database' => null]),
    'database.connections.saasrev_sqlite' => [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => false,
    ],
    // `User` is `Cachable`. An array store keeps this script off any real cache.
    'cache.default' => 'array',
]);

/* A FIXED GRACE PERIOD, SET EXPLICITLY. The shipped default is the owner's 14 days, but an
   environment may override `SAAS_GRACE_PERIOD_DAYS`, and a boundary measurement whose boundary
   moved with the machine would be measuring the machine. The shipped value is asserted by
   `SubscriptionLifecycleTest::test_the_shipped_configuration_names_the_owner_decided_grace_period`;
   this script's subject is the SQL, so it pins its own. */
const GRACE = 14;

config(['saas.grace_period_days' => GRACE]);

echo "GAP-192 / SAAS-007 SUBSCRIPTION BUCKETS, AGAINST A REAL MySQL SERVER\n";
echo str_repeat('=', 86) . "\n";

try {
    $version = DB::connection('saasrev_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nCould not reach MySQL: " . $e->getMessage() . "\n"
        . "Set SAASREV_MYSQL_SOCKET (or SAASREV_MYSQL_HOST/PORT) to a throwaway server.\n");
    exit(3);
}

echo "server: {$version}\n";
echo "grace period under test: " . GRACE . " days\n";

$previousDefault = config('database.default');

DB::connection('saasrev_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('saasrev_root')->statement("CREATE DATABASE `{$database}` DEFAULT CHARACTER SET utf8mb4");
DB::connection('saasrev')->reconnect();

$root = __DIR__ . '/../../../../database/migrations/';
$now = CarbonImmutable::parse('2026-11-30 12:00:00');

/*
 * THE SHIPPED FILES, IN THE SHIPPED ORDER — which is `users` BEFORE `plans`, by nine years of
 * timestamps. That order is the whole of why `users.plan_id` is a VARCHAR, so running them in a
 * tidier order would measure a schema this product does not have.
 */
$migrations = [
    $root . '2014_10_12_000000_create_users_table.php',
    $root . '2023_12_08_123752_create_plans_table.php',
    $root . '2024_03_13_065856_add_trial_plan_to_users_table.php',
];

// -------------------------------------------------------------------------------------------------
// [1] BUILD THE REAL SCHEMA, FROM THE REAL MIGRATIONS, ON BOTH ENGINES
// -------------------------------------------------------------------------------------------------

echo "\n[1] Build `users` and `plans` from the shipped migrations on both engines\n";

foreach (['saasrev', 'saasrev_sqlite'] as $connection) {
    config(['database.default' => $connection]);
    DB::setDefaultConnection($connection);

    foreach ($migrations as $file) {
        (require $file)->up();
    }
}

config(['database.default' => 'saasrev']);
DB::setDefaultConnection('saasrev');

check(Schema::connection('saasrev')->hasTable('users') && Schema::connection('saasrev')->hasTable('plans'),
    'the shipped migrations created `users` and `plans` on MySQL');
check(Schema::connection('saasrev_sqlite')->hasTable('users'),
    'and the same files created them on SQLite');
check(Schema::connection('saasrev')->hasColumn('users', 'trial_expire_date'),
    'the trial-plan migration added `users.trial_expire_date`, which the classifier reads');

// -------------------------------------------------------------------------------------------------
// [2] WHAT THE MIGRATIONS ACTUALLY BUILT for the four columns the classifier reads
// -------------------------------------------------------------------------------------------------

echo "\n[2] The column types the classifier's comparisons run against\n";

$types = [];

foreach (DB::connection('saasrev')->select(
    'SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, COLLATION_NAME AS collation'
    . ' FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
    [$database, 'users']
) as $column) {
    $types[$column->name] = $column;
}

foreach (['plan_id', 'plan_expire_date', 'trial_expire_date', 'is_active', 'type'] as $name) {
    echo sprintf("        users.%-18s %-16s %s\n", $name,
        $types[$name]->type ?? '(absent)', $types[$name]->collation ?? '');
}

check(($types['plan_expire_date']->type ?? '') === 'varchar(255)',
    '`plan_expire_date` is a VARCHAR, so both expiry comparisons are STRING comparisons',
    $types['plan_expire_date']->type ?? '(absent)');

check(str_starts_with($types['trial_expire_date']->type ?? '', 'date'),
    '`trial_expire_date` is a DATE, so the trial comparison is NOT the same kind of comparison',
    $types['trial_expire_date']->type ?? '(absent)');

/*
 * RECORDED AS A MEASUREMENT AND NOT AS A REQUIREMENT. `create_users_table` takes its `else` branch
 * because `plans` does not exist yet, so a fresh schema gets `varchar(255)` and the producer's
 * left join compares it to `plans.id`. This check states which branch ran rather than asserting
 * one of them, because SCHEMA-08 may normalise it and that is GATE F's work, not this figure's.
 */
echo sprintf("        -> users.plan_id came out as %s, so `leftJoin(plans.id = users.plan_id)` is a %s comparison\n",
    $types['plan_id']->type ?? '(absent)',
    str_contains($types['plan_id']->type ?? '', 'char') ? 'VARCHAR-to-BIGINT' : 'BIGINT-to-BIGINT');

// -------------------------------------------------------------------------------------------------
// [3] THE SAME ROWS, THE SHIPPED METHOD, BOTH ENGINES
// -------------------------------------------------------------------------------------------------

echo "\n[3] The shipped classifier over rows straddling both boundaries\n";

/** @return array{0: array<string,int>, 1: float} the bucket counts and the MRR */
function classifyOn(string $connection, CarbonImmutable $now): array
{
    config(['database.default' => $connection]);
    DB::setDefaultConnection($connection);
    (new User)->flushCache();

    try {
        $answer = shipped('subscriptions', [$now]);

        return [$answer['counts'], (float) $answer['mrr']];
    } finally {
        config(['database.default' => 'saasrev']);
        DB::setDefaultConnection('saasrev');
    }
}

/*
 * ONE ROW PER CLASSIFICATION LIMB, plus both sides of the grace boundary. Written through the
 * query builder rather than the model so nothing is normalised on the way in: the point is what
 * the ENGINE does with the stored text.
 */
$plans = [
    1 => ['duration' => 'Month', 'price' => 100],
    2 => ['duration' => 'Year', 'price' => 1200],
    3 => ['duration' => 'Unlimited', 'price' => 999],
    4 => ['duration' => 'Yearly', 'price' => 1200],      // not one of the three — unreadable
    5 => ['duration' => 'Month', 'price' => 0],          // free
];

$people = [
    //  plan  expiry                                            trial  active  expected bucket
    [1, $now->addMonth()->format('Y-m-d'), null, '1', 'monthly'],
    [1, $now->format('Y-m-d'), null, '1', 'monthly'],                       // expiry day is live
    [2, $now->addYear()->format('Y-m-d'), null, '1', 'yearly'],
    [3, null, null, '1', 'non_recurring'],
    [4, $now->addMonth()->format('Y-m-d'), null, '1', 'duration_unreadable'],
    [5, $now->addMonth()->format('Y-m-d'), null, '1', 'free'],
    [1, $now->addMonth()->format('Y-m-d'), $now->addDays(3)->format('Y-m-d'), '1', 'in_trial'],
    [1, '', null, '1', 'no_expiry_recorded'],
    [99, $now->addMonth()->format('Y-m-d'), null, '1', 'plan_missing'],     // dangling plan_id
    [1, $now->subDays(GRACE)->format('Y-m-d'), null, '1', 'in_grace'],      // LAST day of grace
    [1, $now->subDays(GRACE + 1)->format('Y-m-d'), null, '1', 'lapsed'],    // FIRST day past it
];

/* The expectation is built ONCE, from the table above, and not inside the per-engine loop --
   a first draft counted it per connection and every bucket read double. */
$expected = [];

foreach ($people as [, , , , $bucket]) {
    $expected[$bucket] = ($expected[$bucket] ?? 0) + 1;
}

foreach (['saasrev', 'saasrev_sqlite'] as $connection) {
    foreach ($plans as $planId => $plan) {
        DB::connection($connection)->table('plans')->insert([
            'id' => $planId,
            'name' => 'Plan ' . $planId,
            'price' => $plan['price'],
            'duration' => $plan['duration'],
            'max_stores' => 1,
            'max_products' => 10,
            'max_users' => 2,
            'storage_limit' => 100,
            // `themes` is `text` NOT NULL in the shipped migration, and SQLite enforces that
            // where MySQL under `strict => false` would not -- so it is written explicitly.
            'themes' => '',
        ]);
    }

    $row = 0;

    foreach ($people as [$planId, $expiry, $trial, $active]) {
        $row++;
        DB::connection($connection)->table('users')->insert([
            'id' => $row,
            'name' => 'Merchant ' . $row,
            'email' => 'merchant' . $row . '@example.test',
            'password' => 'x',
            'type' => 'admin',
            'plan_id' => $planId,
            'plan_expire_date' => $expiry,
            'trial_expire_date' => $trial,
            'is_active' => $active,
        ]);
    }
}

/* A NON-MERCHANT AND A STAFF ROW, so "every row is counted" cannot pass this section. */
foreach (['saasrev', 'saasrev_sqlite'] as $connection) {
    DB::connection($connection)->table('users')->insert([
        'id' => 90, 'name' => 'Operator', 'email' => 'operator@example.test',
        'password' => 'x', 'type' => 'super admin', 'plan_id' => 1,
        'plan_expire_date' => $now->addMonth()->format('Y-m-d'), 'is_active' => '1',
    ]);
}

[$mysqlCounts, $mysqlMrr] = classifyOn('saasrev', $now);
[$sqliteCounts, $sqliteMrr] = classifyOn('saasrev_sqlite', $now);

foreach ($expected as $bucket => $count) {
    echo sprintf("        %-20s expected %d   MySQL %d   SQLite %d\n",
        $bucket, $count, $mysqlCounts[$bucket] ?? -1, $sqliteCounts[$bucket] ?? -1);
}

$wrongOnMysql = [];

foreach ($expected as $bucket => $count) {
    if (($mysqlCounts[$bucket] ?? -1) !== $count) {
        $wrongOnMysql[] = $bucket;
    }
}

check($wrongOnMysql === [],
    'every classification limb puts its row in the right bucket on MySQL',
    $wrongOnMysql === [] ? '' : 'wrong: ' . implode(', ', $wrongOnMysql));

check($mysqlCounts === $sqliteCounts,
    'and MySQL and SQLite classify the SAME rows identically, so the suite is not measuring a '
    . 'different product',
    json_encode(['mysql' => $mysqlCounts, 'sqlite' => $sqliteCounts]));

check(abs($mysqlMrr - 300.0) < 0.005 && abs($sqliteMrr - 300.0) < 0.005,
    'the MRR is 100 + 100 + 1200/12 = 300 on both engines, and neither lapsed row reaches it',
    'mysql ' . $mysqlMrr . ', sqlite ' . $sqliteMrr);

check(($mysqlCounts['monthly'] ?? 0) === 2,
    'the operator row is not a subscription, so `where users.type = admin` is still doing its job',
    (string) ($mysqlCounts['monthly'] ?? -1));

// -------------------------------------------------------------------------------------------------
// [4] THE GRACE BOUNDARY, AGAINST THE PREDICATE THE SELLING DOOR USES
// -------------------------------------------------------------------------------------------------

echo "\n[4] The grace boundary agrees with SubscriptionLifecycle on MySQL\n";

/*
 * THE SAME TWO ROWS, ASKED OF THE OTHER IMPLEMENTATION. `SubscriptionLifecycle` answers in PHP by
 * parsing and counting days; the figure answers in SQL by comparing strings. The two must place
 * the same row on the same side, which is what `LapsedSubscriptionSellingGuard` makes consequential:
 * one of these merchants may open a new order and the other may not.
 */
config(['database.default' => 'saasrev']);
DB::setDefaultConnection('saasrev');
(new User)->flushCache();

$lastDayOfGrace = User::withoutGlobalScopes()
    ->where('plan_expire_date', $now->subDays(GRACE)->format('Y-m-d'))->first();
$firstDayPast = User::withoutGlobalScopes()
    ->where('plan_expire_date', $now->subDays(GRACE + 1)->format('Y-m-d'))->first();

check($lastDayOfGrace !== null && $firstDayPast !== null,
    'premise: both boundary rows were read back from MySQL');

$plan = \App\Models\Plan::withoutGlobalScopes()->find(1);

check(SubscriptionLifecycle::stateFor($lastDayOfGrace, $plan, $now) === SubscriptionLifecycle::IN_GRACE,
    'the PHP predicate reads the last day of grace as IN_GRACE, as the SQL did',
    SubscriptionLifecycle::stateFor($lastDayOfGrace, $plan, $now));

check(SubscriptionLifecycle::stateFor($firstDayPast, $plan, $now) === SubscriptionLifecycle::PAST_GRACE,
    'and the first day past it as PAST_GRACE, as the SQL did',
    SubscriptionLifecycle::stateFor($firstDayPast, $plan, $now));

check(SubscriptionLifecycle::restrictsNewSelling($lastDayOfGrace, $plan, $now) === false
    && SubscriptionLifecycle::restrictsNewSelling($firstDayPast, $plan, $now) === true,
    'and the selling door agrees: the in-grace merchant sells, the one past grace does not — '
    . 'which is what makes the bucket split consequential rather than cosmetic');

// -------------------------------------------------------------------------------------------------
// [5] THE ALIASED FOUR-LIMB GROUP BY UNDER ONLY_FULL_GROUP_BY
// -------------------------------------------------------------------------------------------------

echo "\n[5] The aliased GROUP BY under ONLY_FULL_GROUP_BY\n";

DB::connection('saasrev')->statement("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES'");

try {
    [$strictCounts] = classifyOn('saasrev', $now);
    check($strictCounts === $mysqlCounts,
        'grouping by the `expiry`, `plan_missing` and `trialling` SELECT ALIASES is accepted under '
        . 'ONLY_FULL_GROUP_BY, and answers identically — the class docblock\'s claim, measured',
        json_encode($strictCounts));
} catch (\Throwable $e) {
    bad('the aliased GROUP BY is accepted under ONLY_FULL_GROUP_BY', $e->getMessage());
}

// BACK TO THE SERVER'S OWN MODE, not to a strict one: `config/database.php` ships `strict => false`.
DB::connection('saasrev')->statement('SET SESSION sql_mode = DEFAULT');

// -------------------------------------------------------------------------------------------------
// [6] PAD SPACE AT THE BOUNDARY
// -------------------------------------------------------------------------------------------------

echo "\n[6] A trailing space on the boundary date, which only MySQL pads\n";

/*
 * WHY THIS IS A CASE. `plan_expire_date` is free text and the comparison is `>=` on a VARCHAR, so
 * MySQL's PAD SPACE collation ignores a trailing space while SQLite compares it bytewise. On the
 * boundary day the two readings DIFFER in principle — `'<date> ' >= '<date>'` is true under PAD
 * SPACE and also true bytewise (the longer string sorts later), so they agree here; the case that
 * could diverge is the equality-like edge, and it is measured rather than argued.
 */
foreach (['saasrev', 'saasrev_sqlite'] as $connection) {
    DB::connection($connection)->table('users')->insert([
        'id' => 91, 'name' => 'Padded', 'email' => 'padded@example.test', 'password' => 'x',
        'type' => 'admin', 'plan_id' => 1,
        'plan_expire_date' => $now->subDays(GRACE)->format('Y-m-d') . ' ',
        'is_active' => '1',
    ]);
}

[$paddedMysql] = classifyOn('saasrev', $now);
[$paddedSqlite] = classifyOn('saasrev_sqlite', $now);

echo sprintf("        in_grace with the padded row:  MySQL %d   SQLite %d\n",
    $paddedMysql['in_grace'] ?? -1, $paddedSqlite['in_grace'] ?? -1);

check($paddedMysql === $paddedSqlite,
    'a trailing space on the boundary date classifies identically on both engines, so the suite '
    . 'can be trusted about this column\'s whitespace',
    json_encode(['mysql' => $paddedMysql, 'sqlite' => $paddedSqlite]));

check(($paddedMysql['in_grace'] ?? -1) === ($mysqlCounts['in_grace'] ?? -1) + 1,
    'and it is counted as inside grace rather than dropped, which is what the `>=` says');

// -------------------------------------------------------------------------------------------------
// [7] TEAR DOWN
// -------------------------------------------------------------------------------------------------

echo "\n[7] Tear down\n";

config(['database.default' => $previousDefault]);
DB::setDefaultConnection($previousDefault);
DB::connection('saasrev')->disconnect();
DB::connection('saasrev_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
ok("dropped the throwaway database `{$database}`");

echo "\n" . str_repeat('=', 86) . "\n";
echo sprintf("checks: %d   failures: %d\n", $checks, count($failures));

if ($failures !== []) {
    echo "\nFAILED:\n";
    foreach ($failures as $failure) {
        echo "  - {$failure}\n";
    }
    exit(1);
}

echo "\nALL ASSERTIONS HELD on {$version}.\n";
exit(0);
