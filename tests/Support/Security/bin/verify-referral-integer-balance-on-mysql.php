#!/usr/bin/env php
<?php

/**
 * `GAP-962` / `GAP-1142` — WHAT AN `integer` BALANCE COLUMN DOES TO A FRACTIONAL REFERRAL REVERSAL.
 * =================================================================================================
 *
 * WHY THIS IS A SCRIPT AND NOT A PHPUNIT TEST, which is the whole reason it exists.
 *
 * `customers.commission_amount` is declared `$table->integer(...)` — by the vendored migration and,
 * deliberately matching it, by the host's own
 * `database/migrations/2026_12_02_000400_add_referral_columns_to_customers_table.php`. On MySQL an
 * `int` column cannot hold cents. **The suite runs on SQLite `:memory:`, whose type affinity stores
 * `12.35` in an INTEGER column unchanged** — measured 2026-12-02 — so no test in the Feature or Unit
 * suite can see this, in either direction. A conditionally-skipped test would also break
 * `.github/known-test-outcomes.json`'s declared skip set, which is why CLAUDE.md puts evidence of
 * this kind in this directory rather than in the suite.
 *
 * WHAT THE FINDING IS, and it is one step past the truncation itself.
 *
 * `ReferralRewards::credit()` issues `increment('commission_amount', 12.35)` — rounded by the
 * engine on the way in. `reverse()` then recomputes the granted amount at FULL precision from the
 * log row (`affiliate_transactions.final_price` is a real decimal column) and clamps the recovery
 * against the referrer's stored entitlement. So for any commission that is not a whole unit:
 *
 *     granted (recomputed)   12.35
 *     entitlement (stored)   12          <- the cents never arrived
 *     recovered              12
 *     shortfall               0.35       <- A SHORTFALL ROW FOR AN ORDER THAT WAS FULLY RECOVERED
 *
 * and that shortfall action is, by its own constant's docblock, **the sole evidence behind the owner
 * question `J310`**. So the integer column does not merely lose cents: it salts the one ledger an
 * owner decision is to be taken on with rows that record a policy gap that did not happen. A reader
 * totalling `referral.commission.shortfall` would over-count it by up to one currency unit per
 * reversed order.
 *
 * THE DOCBLOCK IN `ReferralRewards` ACKNOWLEDGED THE TRUNCATION AND NOT THIS CONSEQUENCE. That is
 * the finding an independent review added, and this script is its evidence.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IT ESTABLISHES BY EXECUTION RATHER THAN BY ARGUMENT
 * -------------------------------------------------------------------------------------------------
 *
 *   1. the column really is an integer type on MySQL, built by the repository's OWN migration and
 *      not by hand-written DDL;
 *   2. what the engine does with `SET commission_amount = commission_amount + 12.35` — rounded,
 *      truncated or refused — MEASURED rather than predicted, and reported with the sql_mode in
 *      force, because the answer differs between strict and non-strict and this project runs
 *      `'strict' => false` in one of its own harnesses;
 *   3. that the first-party reversal then writes a `referral.commission.shortfall` row for an order
 *      whose commission was, in substance, fully recovered;
 *   4. THE CONTROL: a WHOLE-unit commission records no shortfall on the same server, so case 3 is
 *      about the fraction and not about the reversal being broken;
 *   5. the size of the error, so `J310`'s ledger can be read with a correction rather than
 *      discarded;
 *   6. that SQLite gives a DIFFERENT answer on the same code, which is why the suite is blind.
 *
 * -------------------------------------------------------------------------------------------------
 * PRECONDITIONS, STATED BECAUSE THEY ARE NOT ALL SATISFIED EVERYWHERE
 * -------------------------------------------------------------------------------------------------
 *
 *   - A throwaway MySQL or MariaDB this script may CREATE and DROP a database on. CLAUDE.md §3
 *     records that whether one is present is a fact about the CONTAINER and has been wrong in both
 *     directions, so re-measure rather than believing either way: `command -v mysqld mariadbd`,
 *     `service mariadb start`, `ls /var/lib/mysql`.
 *     **MEASURED IN THE CONTAINER THIS SCRIPT WAS WRITTEN IN, 2026-12-02: ABSENT.** No `mysqld`,
 *     `mariadbd`, `mysql` or `mysqladmin` on `PATH` or in `/usr/sbin`; no `/var/lib/mysql`, no
 *     `/etc/mysql`; `service mariadb start` -> *"mariadb: unrecognized service"*;
 *     `service mysql start` -> *"mysql: unrecognized service"*. The only MySQL package present is
 *     `php8.3-mysql`, the client extension. **So this script is UNEXECUTED here**, and that is
 *     recorded rather than papered over with a test that cannot fail.
 *   - MariaDB's `root` normally authenticates by unix socket, so PDO over `127.0.0.1` answers
 *     *"Access denied for user 'root'@'localhost'"* even when the CLI works. Pass the socket.
 *
 * HOW TO RUN. It creates and drops its own database and touches nothing else:
 *
 *   REFERRAL_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   REFERRAL_MYSQL_DATABASE=referral_verify \
 *   REFERRAL_MYSQL_USERNAME=root \
 *   REFERRAL_MYSQL_PASSWORD= \
 *   php tests/Support/Security/bin/verify-referral-integer-balance-on-mysql.php
 *
 * or with REFERRAL_MYSQL_HOST / REFERRAL_MYSQL_PORT instead of a socket.
 *
 * NEVER POINT IT AT THE DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and
 * DROP DATABASE, and it REFUSES a database name containing neither 'referral' nor 'verify'.
 *
 * IT MEASURED THE DEFECT AND NOW MEASURES THE FIX AS WELL — the header below said the first half
 * only, and leaving it that way is the staleness §[7] exists to name. Sections [1]–[6] load just the
 * `2026_12_02_*` creation migrations and are the BEFORE; §[7] applies
 * `2026_12_04_000100_widen_referral_money_columns_to_decimal.php`, which the owner authorised on
 * 2026-12-04, and re-drives the same fractional order on the same server.
 *
 * THE OLD REASONING FOR NOT FIXING IT IS KEPT BECAUSE ITS PREMISE WAS WRONG: *"a host column wider
 * than the vendored module's gives the two code paths different ideas of the same column"*. The
 * module's OWN payout table is already `$table->decimal('req_amount', 15, 2)`, and
 * `ProductAffiliateController::requestedAmount()` subtracts the two — so the `integer` balance WAS
 * the divergence, and widening it removes one. No vendored file was changed.
 *
 * Both directions are still checked, which is the point of the control in §[5]: if a whole-unit
 * commission ever starts recording a shortfall, or a fractional one stops being fully recovered, the
 * engine, the column or the reversal has changed and somebody must read this again.
 *
 * Exit 0 = every assertion held. 2 = refused on the database name. 3 = no server reachable.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

/*
 * `cache.default` is forced to `array` for the reason recorded as `GAP-1405`: the `database` cache
 * store has no `connection` of its own, so it falls back to the DEFAULT one and reached the
 * GITIGNORED `database/database.sqlite`. This script had never been invoked by the runner at all
 * (`GAP-1410`), so the dependency had never once been exercised.
 */
config(['cache.default' => 'array']);

use App\Support\Referrals\ReferralRewards;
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

// ---------------------------------------------------------------------------------------
// PRECONDITIONS
// ---------------------------------------------------------------------------------------

$database = getenv('REFERRAL_MYSQL_DATABASE') ?: 'referral_verify';

if (! str_contains($database, 'referral') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'referral' nor 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

$socket = getenv('REFERRAL_MYSQL_SOCKET') ?: '';
$host = getenv('REFERRAL_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('REFERRAL_MYSQL_PORT') ?: '3306';
$username = getenv('REFERRAL_MYSQL_USERNAME') ?: 'root';
$password = getenv('REFERRAL_MYSQL_PASSWORD');
$password = $password === false ? '' : $password;

$connection = [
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
    /*
     * STRICT, DELIBERATELY. CLAUDE.md §3 records a harness that shipped `'strict' => false` and was
     * therefore the only tool that could not see a real `ONLY_FULL_GROUP_BY` failure. If the engine
     * REFUSES the fractional increment under strict mode rather than rounding it, that is a
     * different and more interesting answer than truncation, and this script must be able to see it.
     */
    'strict' => true,
    'engine' => null,
];

config([
    'database.connections.referral' => $connection,
    'database.connections.referral_root' => ['database' => null] + $connection,
]);

echo "GAP-962 / GAP-1142: AN `integer` REFERRAL BALANCE, AGAINST A REAL MySQL SERVER\n";
echo str_repeat('=', 92) . "\n";

try {
    $version = DB::connection('referral_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nCould not reach MySQL: " . $e->getMessage() . "\n\n"
        . "This script's preconditions are stated in its own docblock and one of them is a server.\n"
        . "MariaDB's root usually authenticates by unix SOCKET, so PDO over 127.0.0.1 answers\n"
        . "'Access denied' even where the CLI works -- pass REFERRAL_MYSQL_SOCKET.\n"
        . "If there is no server at all, say so when reporting rather than substituting a SQLite\n"
        . "test: SQLite's type affinity gives the opposite answer and cannot fail here.\n");
    exit(3);
}

DB::connection('referral_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('referral_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$sqlMode = DB::connection('referral')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;

echo "server      : {$version}\n";
echo "database    : {$database}  (created by this script, dropped at the end)\n";
echo "sql_mode    : {$sqlMode}\n";
echo "strict?     : " . (str_contains($sqlMode, 'STRICT_TRANS_TABLES') ? 'YES' : 'no') . "\n";
echo str_repeat('-', 92) . "\n";

// ---------------------------------------------------------------------------------------
// [1] BUILD THE SCHEMA FROM THE REPOSITORY'S OWN MIGRATIONS
// ---------------------------------------------------------------------------------------

echo "\n[1] Build the referral substrate from the repository's own migrations\n";

$previousDefault = config('database.default');
config(['database.default' => 'referral']);
DB::setDefaultConnection('referral');
Schema::clearResolvedInstances();
DB::clearResolvedInstances();
app()->forgetInstance('db.schema');

check(DB::connection()->getDriverName() === 'mysql',
    'the default connection resolves to MySQL, so the migrations and the service under test use it',
    'driver is ' . DB::connection()->getDriverName());

$migrations = __DIR__ . '/../../../../database/migrations/';

foreach ([
    '2023_12_15_112855_create_customers_table.php',
    '2024_01_23_061635_create_orders_table.php',
    '2026_12_02_000100_create_affiliate_settings_table.php',
    '2026_12_02_000200_create_affiliate_transactions_table.php',
    '2026_12_02_000300_create_transaction_orders_table.php',
    '2026_12_02_000400_add_referral_columns_to_customers_table.php',
] as $file) {
    (require $migrations . $file)->up();
}

/*
 * `GAP-1413`. SOFT DELETES ON `customers` ARE PART OF THE SUBSTRATE, and leaving them out is what
 * made every grant in sections [4] and [5] read 0.00. `Customer` boots a `SoftDeletingScope`, so
 * every Eloquent read of it appends `customers.deleted_at is null`; the create migration above does
 * not declare the column -- a later dated migration does -- so the service threw
 * `SQLSTATE[42S22] Unknown column 'customers.deleted_at'`. **`ReferralRewards::grantFor()` catches
 * every `Throwable`, calls `report()` and returns `0.0`**, so the harness saw a refusal with no
 * reason and its own premise check could only say "the service refused for some other reason". The
 * exception was in `storage/logs/laravel.log` the whole time. Resolved by glob, for the same
 * stale-citation reason the `audit_logs` note below gives.
 */
foreach (glob($migrations . '*_add_soft_deletes_to_customers_table.php') ?: [] as $file) {
    (require $file)->up();
}

check(Schema::hasColumn('customers', 'deleted_at'),
    '`customers.deleted_at` exists, so the SoftDeletingScope every Customer read appends can resolve');

/*
 * `audit_logs` IS WHERE THE REVERSAL WRITES ITS TRAIL AND THEREFORE THE SHORTFALL, so the whole
 * point of the script needs it. Resolved by glob rather than by name: the file is dated and a
 * hard-coded name is the stale-citation hazard CLAUDE.md records, one directory along.
 */
foreach (glob($migrations . '*_create_audit_logs_table.php') ?: [] as $file) {
    (require $file)->up();
}

foreach (['customers', 'orders', 'affiliate_settings', 'affiliate_transactions', 'transaction_orders', 'audit_logs'] as $table) {
    check(Schema::hasTable($table), "`{$table}` exists");
}

check(ReferralRewards::available(),
    'ReferralRewards::available() answers true, so the service will not refuse for a missing substrate');

// ---------------------------------------------------------------------------------------
// [2] THE COLUMN'S DECLARED TYPE, FROM information_schema AND NOT FROM THE MIGRATION'S WORDING
// ---------------------------------------------------------------------------------------

echo "\n[2] What type the column really is\n";

$column = DB::selectOne(
    "SELECT DATA_TYPE, COLUMN_TYPE FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'commission_amount'",
    [$database]
);

echo "    commission_amount : " . ($column->COLUMN_TYPE ?? '(absent)') . "\n";

/*
 * CLAUDE.md: *"the migrations are not the schema, and a migration's WORDING is not its column"* --
 * and `$table->float()` emits a MySQL `double`, which round-trips money exactly. So the type is
 * read from the server rather than inferred from the Blueprint call.
 */
check(in_array(strtolower((string) ($column->DATA_TYPE ?? '')), ['int', 'integer'], true),
    'the balance column is an integer type on this engine, so it cannot hold cents',
    'DATA_TYPE is ' . ($column->DATA_TYPE ?? 'null') . ' -- if this is now decimal, GAP-962 has been '
    . 'closed and this whole script needs re-reading');

// ---------------------------------------------------------------------------------------
// [3] WHAT THE ENGINE DOES WITH A FRACTIONAL INCREMENT -- MEASURED
// ---------------------------------------------------------------------------------------

echo "\n[3] What `SET commission_amount = commission_amount + 12.35` actually stores\n";

$storeId = 991;
$referrerId = (int) DB::table('customers')->insertGetId([
    'email' => 'referrer@referral-verify.test', 'password' => 'x', 'store_id' => $storeId,
    'created_by' => 1, 'affiliate_code' => 111111, 'used_affiliate_code' => 0,
    'commission_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
]);

$increment = null;
$incrementError = null;

try {
    DB::table('customers')->where('id', $referrerId)->increment('commission_amount', 12.35);
    $increment = DB::table('customers')->where('id', $referrerId)->value('commission_amount');
} catch (\Throwable $e) {
    $incrementError = $e->getMessage();
}

if ($incrementError !== null) {
    echo "    the engine REFUSED the fractional increment: {$incrementError}\n";
    ok('a fractional increment is refused outright under this sql_mode, which is a LOUDER failure '
        . 'than truncation and means the commission is simply lost rather than rounded');
} else {
    echo "    12.35 incremented onto 0 reads back as: " . var_export($increment, true) . "\n";
    check((float) $increment !== 12.35,
        'the cents did NOT survive the integer column, which is the premise of GAP-962',
        'the column round-tripped 12.35 exactly, so either the type changed or this engine is not '
        . 'behaving as an integer column -- re-read the finding');
}

DB::table('customers')->where('id', $referrerId)->update(['commission_amount' => 0]);

// ---------------------------------------------------------------------------------------
// [4] THE CONSEQUENCE: A FALSE SHORTFALL ROW ON A FULLY RECOVERED ORDER
// ---------------------------------------------------------------------------------------

echo "\n[4] A fractional commission, granted and then reversed\n";

DB::table('affiliate_settings')->insert([
    'percentage' => 10, 'minimum_threshold_amount' => 0, 'is_enable' => 1,
    'store_id' => $storeId, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
]);

/**
 * Grant and reverse one order, and report what the ledger says afterwards.
 *
 * @return array{granted: float, recovered: float, balance: mixed, shortfalls: int, shortfall: float}
 */
$driveOneOrder = function (float $basket, int $code) use ($storeId): array {
    $referrer = (int) DB::table('customers')->insertGetId([
        'email' => 'r' . $code . '@referral-verify.test', 'password' => 'x', 'store_id' => $storeId,
        'created_by' => 1, 'affiliate_code' => $code, 'used_affiliate_code' => 0,
        'commission_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $buyerId = (int) DB::table('customers')->insertGetId([
        'email' => 'b' . $code . '@referral-verify.test', 'password' => 'x', 'store_id' => $storeId,
        'created_by' => 1, 'affiliate_code' => $code + 1, 'used_affiliate_code' => $code,
        'commission_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $orderId = (int) DB::table('orders')->insertGetId([
        'store_id' => $storeId, 'customer_id' => $buyerId, 'product_order_id' => $code,
        'final_price' => $basket, 'payment_status' => 'Paid',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $order = DB::table('orders')->where('id', $orderId)->first();
    $buyer = \App\Models\Customer::withoutGlobalScopes()->whereKey($buyerId)->first();

    $granted = ReferralRewards::grantFor($order, $buyer);
    $recovered = ReferralRewards::reverseFor($order, 'refunded');

    $rows = DB::table('audit_logs')
        ->where('action', ReferralRewards::SHORTFALL)
        ->where('subject_id', $orderId)
        ->get();

    $shortfall = 0.0;

    foreach ($rows as $row) {
        $values = json_decode((string) $row->new_values, true);
        $shortfall += (float) ($values['shortfall'] ?? 0);
    }

    return [
        'granted' => $granted,
        'recovered' => $recovered,
        'balance' => DB::table('customers')->where('id', $referrer)->value('commission_amount'),
        'shortfalls' => $rows->count(),
        'shortfall' => $shortfall,
    ];
};

// 123.50 at 10% = 12.35, which an integer column cannot hold.
$fractional = $driveOneOrder(123.50, 222200);

echo '    fractional: granted ' . $fractional['granted']
    . ', recovered ' . $fractional['recovered']
    . ', balance ' . var_export($fractional['balance'], true)
    . ', shortfall rows ' . $fractional['shortfalls']
    . ', shortfall total ' . $fractional['shortfall'] . "\n";

check($fractional['granted'] > 0.0,
    'PREMISE: the fractional commission was granted at all, so the reversal measured something',
    'granted 0.00 -- the service refused for some other reason and nothing below is about cents');

check($fractional['shortfalls'] > 0,
    'A SHORTFALL ROW WAS WRITTEN FOR AN ORDER WHOSE COMMISSION WAS, IN SUBSTANCE, FULLY RECOVERED '
    . '-- the `J310` ledger is salted by the column type',
    'no shortfall row: the engine, the column or the reversal has changed and the finding needs '
    . 're-reading');

check($fractional['shortfall'] > 0.0 && $fractional['shortfall'] < 1.0,
    'and the false shortfall is under one currency unit, so `J310` can be read with a correction '
    . 'of at most 1.00 per reversed order rather than discarded',
    'the error is ' . $fractional['shortfall'] . ', which is larger than a rounding of the cents '
    . 'and therefore a different defect');

// ---------------------------------------------------------------------------------------
// [5] THE CONTROL: A WHOLE-UNIT COMMISSION RECORDS NOTHING
// ---------------------------------------------------------------------------------------

echo "\n[5] THE CONTROL -- a whole-unit commission on the same server\n";

// 250.00 at 10% = 25.00, which an integer column holds exactly.
$whole = $driveOneOrder(250.00, 333300);

echo '    whole: granted ' . $whole['granted']
    . ', recovered ' . $whole['recovered']
    . ', balance ' . var_export($whole['balance'], true)
    . ', shortfall rows ' . $whole['shortfalls'] . "\n";

check($whole['granted'] > 0.0, 'PREMISE: the whole-unit commission was granted');

check($whole['shortfalls'] === 0,
    'a WHOLE-unit commission records NO shortfall, so section [4] is about the fraction and not '
    . 'about the reversal being broken for everything',
    'a whole-unit reversal also records a shortfall, which would be a different and larger defect');

// ---------------------------------------------------------------------------------------
// [6] WHY THE SUITE IS BLIND -- THE SAME CODE ON SQLITE
// ---------------------------------------------------------------------------------------

echo "\n[6] The same column on SQLite, which is what the suite runs on\n";

config(['database.default' => $previousDefault]);
DB::setDefaultConnection($previousDefault);
Schema::clearResolvedInstances();
DB::clearResolvedInstances();
app()->forgetInstance('db.schema');

config(['database.connections.referral_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);

$sqlite = DB::connection('referral_sqlite');
$sqlite->statement('CREATE TABLE affinity (commission_amount INTEGER)');
$sqlite->table('affinity')->insert(['commission_amount' => 0]);
$sqlite->table('affinity')->increment('commission_amount', 12.35);
$affinity = $sqlite->table('affinity')->value('commission_amount');

echo "    SQLite INTEGER column, 12.35 incremented onto 0: " . var_export($affinity, true) . "\n";

check((float) $affinity === 12.35,
    "SQLite's type affinity keeps the cents, so NO test in this suite can see the defect above -- "
    . 'which is why this evidence is a script and not a test',
    'SQLite now truncates too, which would mean a suite test IS possible and this script could be '
    . 'replaced by one');

// ---------------------------------------------------------------------------------------
// [7] AND NOW THE REMEDIATION, ON THE SAME SERVER AND THE SAME ROWS
// ---------------------------------------------------------------------------------------

/*
 * WHY THIS SECTION HAD TO BE ADDED, AND IT IS THE MORE IMPORTANT HALF OF WHAT THIS FILE RECORDS.
 *
 * Sections [1]-[6] load only the `2026_12_02_*` creation migrations, which is what the substrate
 * looked like when `GAP-962` was recorded. The owner authorised the remediation on 2026-12-04 and
 * `2026_12_04_000100_widen_referral_money_columns_to_decimal.php` now exists -- so WITHOUT this
 * section the script went on passing while measuring a state `php artisan migrate` no longer
 * produces, and its own closing disposition told a reader the defect was open. **A roster script
 * whose verdict contradicts the repository is worse than no script**, and it is a staleness no
 * registration census can see, because the script runs and exits 0.
 *
 * SO EVERYTHING ABOVE IS NOW EXPLICITLY THE *BEFORE*, and this is the *after*: the same engine, the
 * same service, the same fractional commission. The historical measurement is kept rather than
 * deleted because it is why `J310`'s ledger has to be read with a correction for every reversal that
 * predates the change -- and the owner's authorisation forbids inventing a compensation amount, so
 * the figure above is the only honest basis anybody has for that reading.
 */

echo "\n[7] THE REMEDIATION -- apply the prepared migration and re-drive the same order\n";

config(['database.default' => 'referral']);
DB::setDefaultConnection('referral');
Schema::clearResolvedInstances();
DB::clearResolvedInstances();
app()->forgetInstance('db.schema');

(require $migrations . '2026_12_04_000100_widen_referral_money_columns_to_decimal.php')->up();

$columnAfter = DB::selectOne(
    "SELECT COLUMN_TYPE AS t FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'commission_amount'",
    [$database]
);

echo '    commission_amount is now: ' . ($columnAfter->t ?? '(absent)') . "\n";

check(strtolower((string) ($columnAfter->t ?? '')) === 'decimal(15,2)',
    'the prepared migration gives the balance column `decimal(15,2)` -- the same type the VENDORED '
    . 'module already uses for `transaction_orders.req_amount`, which is the money this balance is '
    . 'drawn against',
    'COLUMN_TYPE is ' . ($columnAfter->t ?? 'null'));

// The SAME basket and rate as section [4]: 123.50 at 10% = 12.35, the amount that recovered as 12.
$remediated = $driveOneOrder(123.50, 444400);

echo '    the same order, after: granted ' . $remediated['granted']
    . ', recovered ' . $remediated['recovered']
    . ', balance ' . var_export($remediated['balance'], true)
    . ', shortfall rows ' . $remediated['shortfalls'] . "\n";

check($remediated['granted'] === 12.35 && $remediated['recovered'] === 12.35,
    'THE FULL 12.35 IS NOW RECOVERED where section [4] measured 12.00 -- the fractional recovery '
    . 'the owner\'s authorisation names',
    'granted ' . $remediated['granted'] . ', recovered ' . $remediated['recovered']);

check((float) $remediated['balance'] === 0.0,
    'and the referrer keeps nothing from a reversed order, where the 0.35 used to stay behind',
    'balance ' . var_export($remediated['balance'], true));

check($remediated['shortfalls'] === 0,
    'AND THE FALSE SHORTFALL ROW IS GONE. `GAP-1142` is closed: the `J310` ledger is no longer '
    . 'salted with rows recording a policy gap that did not happen, so a reader totalling '
    . '`referral.commission.shortfall` from here on gets the real figure',
    $remediated['shortfalls'] . ' shortfall row(s) totalling ' . $remediated['shortfall']);

// ---------------------------------------------------------------------------------------
// TEARDOWN
// ---------------------------------------------------------------------------------------

DB::connection('referral_root')->statement("DROP DATABASE IF EXISTS `{$database}`");

echo "\n" . str_repeat('=', 92) . "\n";
echo "{$checks} checks, " . count($failures) . " failed\n";

foreach ($failures as $failure) {
    echo "  - {$failure}\n";
}

echo "\nDISPOSITION, REWRITTEN 2026-12-04 WHEN THE OWNER AUTHORISED THE REMEDIATION.\n";
echo "\nThis file used to end: \"the defect is RECORDED, not fixed: widening commission_amount would\n";
echo "give the host and the vendored module different ideas of the same column, which is an owner\n";
echo "decision\". The owner settled it -- and the premise was wrong anyway, which is worth keeping:\n";
echo "the VENDORED module's own payout table is already decimal(15,2), so the integer balance was\n";
echo "the divergence and section [7] REMOVES one rather than creating one. No vendored file changed.\n";
echo "\nSections [1]-[6] are now the BEFORE and are kept deliberately: every reversal that predates\n";
echo "the change recovered whole units only, so `J310`'s shortfall ledger must be read with a\n";
echo "correction of up to 1.00 per reversed order for that period. That figure is the only honest\n";
echo "basis for such a reading, and the authorisation forbids inventing a compensation amount.\n";
echo "\nTHE MIGRATION IS PREPARED AND VERIFIED HERE ON A THROWAWAY DATABASE. It has not been run\n";
echo "against production, no historical balance has been recomputed, and independent financial\n";
echo "review is required before any production change -- which the owner reserves.\n";

exit($failures === [] ? 0 : 1);
