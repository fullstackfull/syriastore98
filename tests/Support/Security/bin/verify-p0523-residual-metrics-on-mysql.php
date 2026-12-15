#!/usr/bin/env php
<?php
/**
 * `P05-23` / `GAP-171` POINT 6 — THE THREE REMAINING REAL-MySQL MEASUREMENTS.
 * =================================================================================================
 *
 * WHY THIS EXISTS. `P05-23`'s Gap asks for *"real-MySQL evidence, or a recorded decision that it is
 * not needed, for `NudgeLedger`'s duplicate-key limb and race, `CustomerRetention`,
 * `CouponRedemptionCoverage`, the analytics screen's GROUP BY breakdowns and the loyalty redemption
 * path"*. Re-measured 2026-12-01: **two of those five were already covered and the row did not say
 * so** — the analytics breakdowns by `verify-analytics-breakdowns-on-mysql` and the loyalty path by
 * `verify-loyalty-redemption-currency-on-mysql`. This script is the other three, so point 6's
 * evidence limb closes rather than being carried for another month.
 *
 * `verify-metric-layer-on-mysql` covers fourteen metric classes and **none of these three**. It
 * does cover `CouponRedemption`, which is a DIFFERENT CLASS from `CouponRedemptionCoverage` — a
 * near-miss name is exactly how "the metric layer is covered on MySQL" became true-in-general and
 * false about the two classes a reader would most want it to mean.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FINDING THIS SCRIPT EXISTS FOR, AND IT IS SECTION C
 * -------------------------------------------------------------------------------------------------
 *
 * `NudgeLedger::isUniqueViolation()` decides whether a failed insert means *"somebody else already
 * reserved this nudge"* (harmless: return a duplicate decision) or *"the ledger is broken"*
 * (rethrow). It reads:
 *
 *     return $driverCode === '1062'                                    // MySQL / MariaDB
 *         || (string) ($e->errorInfo[0] ?? '') === '23505'             // Postgres
 *         || str_contains($e->getMessage(), 'UNIQUE constraint failed'); // SQLite
 *
 * **ONLY THE SQLITE LIMB HAS EVER EXECUTED.** The suite runs on SQLite, which takes the third
 * branch, so the `1062` that production depends on was a value read out of documentation and
 * committed. If MariaDB answered any other code for this index, `reserve()` would RETHROW on an
 * ordinary double-click — a harmless repeat turning into a 500 in production only, and in a path
 * whose whole purpose is to be the safe one. Its own docblock says so: *"swallowing it would turn
 * a broken ledger into a silent allow, which is the failure mode this class exists to prevent"* —
 * and the opposite mistake, rethrowing a duplicate, has the same root cause and no test.
 *
 * Section C drives the real `reserve()` twice against a migrated MySQL schema and asserts the
 * second comes back as a DUPLICATE rather than an exception. Section D is the negative control the
 * independent review of that method asked for and which has never run on MySQL: a genuinely broken
 * write must be **rethrown**, not reported to a merchant as "already sent". `23000` covers MySQL
 * 1048 (NOT NULL) and 1452 (foreign key) as well as 1062, which is why the guard was narrowed from
 * SQLSTATE to driver code in the first place — and narrowing it is only correct if 1062 is really
 * what this server gives.
 *
 * Section E is the RACE, which SQLite cannot show at all: `pcntl_fork()`s eight children, each
 * opening its OWN connection AFTER the fork, all blocking on a filesystem barrier until every one
 * is connected, and only then calling `reserve()` with identical arguments. Exactly one must be
 * allowed and the table must hold exactly one row. A loop in one process proves nothing here,
 * because the unique index is the lock and a single connection never contends with itself.
 *
 * Section F records a near-miss of my own as assertions: the first draft of sections C and E passed
 * a channel string `hashContact()` does not hash (`mail`, and `whatsapp` handed an address rather
 * than a phone number), both of which return `''` -- and `reserve()` short-circuits to `allow()` on
 * an empty hash. The run reported EIGHT OF EIGHT reservations allowed, zero duplicates, zero
 * crashes, which reads exactly like a unique index that is not working. The guard had never been
 * engaged. Section F pins the behaviour and censuses the four real call sites, which all pass
 * `email` or `whatsapp`, so this is a latent fragility and NOT a product defect: the channel
 * vocabulary is a marketing-product question, and widening `hashContact()` to guess at unknown
 * channels is how a phone-number hash starts matching an address.
 *
 * Sections A and B are the two metric classes under `ONLY_FULL_GROUP_BY` and
 * `STRICT_TRANS_TABLES`, with the questions SQLite cannot answer: whether each grouped read is
 * legal under the stricter mode at all (`verify-settlement-reconciliation-strict-mode-on-mysql`
 * found a leg that is NOT, with both compared columns in the `GROUP BY`, so this is not a
 * formality); what `COUNT(*)` and `COUNT(DISTINCT ...)` come back AS through this driver, because
 * `verify-gap222-wallet-currency-on-mysql` measured `SUM(DECIMAL)` arriving as a STRING and both
 * classes cast the result; and whether `COUNT(DISTINCT ...)` really prevents the fan-out its own
 * comment claims it does, which needs two coupon rows on one order.
 *
 * PRECONDITIONS, STATED SO A SKIP IS NEVER MISTAKEN FOR A PASS:
 *   1. a reachable MySQL/MariaDB. `root` authenticates over the UNIX SOCKET on MariaDB, so PDO over
 *      127.0.0.1 answers "Access denied for user 'root'@'localhost'" on a perfectly good server —
 *      pass `P0523_MYSQL_SOCKET`, or let the socket be auto-discovered below.
 *   2. `pcntl` for section E. Without it the section REFUSES rather than passing, and says so.
 *   3. the migrations must build `orders`, `order_coupon_details` and `marketing_nudge_sends`.
 *
 * HOW TO RUN. It creates and DROPS its own database and refuses a name without 'verify' in it:
 *
 *   P0523_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   php tests/Support/Security/bin/verify-p0523-residual-metrics-on-mysql.php
 *
 * NEVER POINT IT AT A DEVELOPMENT OR PRODUCTION SERVER.
 *
 * Exit 0 = every assertion held. 1 = an assertion failed. 2 = a precondition was not met.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Marketing\NudgeLedger;
use App\Support\Metrics\CouponRedemptionCoverage;
use App\Support\Metrics\CustomerRetention;
use App\Support\Metrics\MetricScope;
use App\Support\Metrics\MetricWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$database = getenv('P0523_MYSQL_DATABASE') ?: ('p0523_verify_' . getmypid());

if (! preg_match('/verify/i', $database)) {
    fwrite(STDERR, "Refusing a database whose name does not say it is throwaway: {$database}\n");
    exit(2);
}

/*
 * AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST, AND WITHOUT THAT `if` IT LIED ABOUT WHAT
 * IT MEASURED. Found by an independent review. Laravel's `MySqlConnector::hasSocket()` is
 * `isset && ! empty`, and `getDsn()` then ignores `host` and `port` ENTIRELY -- so
 * `P0523_MYSQL_HOST=other-server` on a box that happens to have a local socket connected LOCALLY,
 * created and dropped its database there, and reported a measurement of the local server while the
 * operator believed they had measured the remote one.
 *
 * The direction is safe (it cannot reach a remote production by accident; it can only fail to
 * leave the box), which is why it was worth fixing rather than alarming. An explicit socket still
 * wins, an explicit host now suppresses the guess, and with neither the guess stands -- which is
 * what makes this runnable with no environment at all.
 */
$socket = getenv('P0523_MYSQL_SOCKET');
$hostWasNamed = getenv('P0523_MYSQL_HOST') !== false && getenv('P0523_MYSQL_HOST') !== '';

if (($socket === false || $socket === '') && ! $hostWasNamed) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock'] as $candidate) {
        if (file_exists($candidate)) {
            $socket = $candidate;
            break;
        }
    }
}
$socket = $socket ?: '';

$connection = [
    'driver' => 'mysql',
    'host' => getenv('P0523_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('P0523_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket,
    'database' => $database,
    'username' => getenv('P0523_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('P0523_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => true,
    /*
     * ONLY_FULL_GROUP_BY IS FORCED ON even though `config/database.php` ships `strict => false` for
     * mysql. Testing under the STRICTER mode is the only direction safe to be wrong in: a statement
     * that passes here cannot be broken by a server whose mode is stricter than ours.
     */
    'modes' => [
        'ONLY_FULL_GROUP_BY',
        'STRICT_TRANS_TABLES',
        'NO_ZERO_IN_DATE',
        'NO_ZERO_DATE',
        'ERROR_FOR_DIVISION_BY_ZERO',
        'NO_ENGINE_SUBSTITUTION',
    ],
];
$bootstrap = $connection;
$bootstrap['database'] = null;
$bootstrap['strict'] = false;
unset($bootstrap['modes']);

config([
    'database.connections.p0523_bootstrap' => $bootstrap,
    'database.connections.p0523' => $connection,
    'cache.default' => 'array',
]);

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

echo "P05-23 POINT 6 RESIDUALS -- CouponRedemptionCoverage, CustomerRetention, NudgeLedger\n";
echo str_repeat('=', 92) . "\n";

try {
    DB::connection('p0523_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('p0523_bootstrap')->statement(
        "CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
} catch (\Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: cannot create a throwaway database -- {$e->getMessage()}\n");
    fwrite(STDERR, "If this says \"Access denied for user 'root'@'localhost'\", the server authenticates\n");
    fwrite(STDERR, "root over the unix socket: set P0523_MYSQL_SOCKET=/run/mysqld/mysqld.sock\n");
    exit(2);
}

$exit = 0;
$barrier = sys_get_temp_dir() . '/p0523-barrier-' . getmypid();

try {
    config(['database.default' => 'p0523']);
    DB::purge('p0523');

    $version = DB::connection('p0523')->selectOne('SELECT VERSION() v')->v;
    $mode = DB::connection('p0523')->selectOne('SELECT @@session.sql_mode m')->m;

    echo "server   : {$version}\n";
    echo "database : {$database}  (created here, dropped at the end)\n";
    echo "sql_mode : {$mode}\n";
    echo str_repeat('-', 92) . "\n\n";

    check('PREMISE: ONLY_FULL_GROUP_BY is in force for every read below',
        str_contains($mode, 'ONLY_FULL_GROUP_BY'), $mode);
    check('PREMISE: STRICT_TRANS_TABLES too, so a bad write raises instead of coercing',
        str_contains($mode, 'STRICT_TRANS_TABLES'), $mode);

    echo "\nRunning the repository's migrations...\n";
    Artisan::call('migrate', ['--database' => 'p0523', '--force' => true]);
    echo "  done\n";

    foreach (['orders', 'order_coupon_details', 'marketing_nudge_sends', 'stores', 'users'] as $table) {
        if (! DB::connection('p0523')->getSchemaBuilder()->hasTable($table)) {
            /*
             * DROP BEFORE EXITING. This `exit(2)` is INSIDE the main `try`, so it skips the
             * `finally` that drops the database -- and an independent review found it leaving a
             * 162-table throwaway behind on a migration-shape failure, which contradicts the
             * "creates and drops its own database" sentence that makes these scripts safe to run
             * at all. `exit()` runs no `finally` block in PHP, so the drop has to be explicit here.
             */
            fwrite(STDERR, "PRECONDITION NOT MET: migrations did not create `{$table}`.\n");
            try {
                DB::connection('p0523_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
                fwrite(STDERR, "dropped {$database}\n");
            } catch (\Throwable $dropFailure) {
                fwrite(STDERR, "WARNING: could not drop {$database} -- {$dropFailure->getMessage()}\n");
            }
            exit(2);
        }
    }

    // ------------------------------------------------------------------ fixture

    $now = CarbonImmutable::now();

    $ownerId = DB::table('users')->insertGetId([
        'name' => 'P0523 owner', 'email' => 'p0523@example.test',
        'password' => bcrypt('x'), 'type' => 'admin',
        'created_at' => $now, 'updated_at' => $now,
    ]);

    foreach ([1 => 'p0523-a', 2 => 'p0523-b'] as $id => $slug) {
        DB::table('stores')->insert([
            'id' => $id, 'name' => 'Store ' . $id, 'slug' => $slug,
            'email' => $slug . '@example.test', 'theme_id' => 'stylique',
            'created_by' => $ownerId, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    $orderSeq = 0;
    $order = function (int $storeId, ?string $date, float $coupon, int $customerId) use (&$orderSeq, $now): int {
        $orderSeq++;
        $id = DB::table('orders')->insertGetId([
            'product_order_id' => 'P0523-' . $orderSeq, 'product_json' => '[]',
            'product_price' => 100.0, 'delivery_price' => 0.0, 'tax_price' => 0.0,
            'coupon_price' => $coupon, 'final_price' => 100.0 - $coupon,
            'customer_id' => $customerId, 'is_guest' => $customerId === 0 ? 1 : 0,
            'payment_type' => 'cod', 'payment_status' => 'Paid', 'delivered_status' => 1,
            'store_id' => $storeId, 'order_date' => $date,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return $id;
    };

    /* ------------------------------------------------------------------------------------------ *
     *  A. CouponRedemptionCoverage -- one aggregate statement, under the mode
     * ------------------------------------------------------------------------------------------ */
    echo "\nA. CouponRedemptionCoverage::forStore() on the production engine\n";

    /*
     * THE EMPTY CASE FIRST, because it is the one a reader assumes is safe. `MAX(...)` over no rows
     * is NULL and `COUNT(...)` is 0, and the class reads both out of a single row that MySQL
     * returns even for an empty aggregate -- so "no discounted orders" must come back as complete
     * rather than as a withheld figure or a raise.
     */
    $empty = CouponRedemptionCoverage::forStore(1);
    check('A1 an empty table answers COMPLETE rather than raising or withholding',
        $empty->isComplete(), 'discounted orders: ' . $empty->discountedOrders());

    // Three discounted orders: one covered, one uncovered and DATED, one uncovered and UNDATED.
    $covered = $order(1, $now->subDays(10)->toDateString(), 5.0, 11);
    $uncoveredDated = $order(1, $now->subDays(4)->toDateString(), 7.0, 12);
    $uncoveredUndated = $order(1, null, 9.0, 13);
    // A full-price order, which must not be counted at all.
    $order(1, $now->subDays(3)->toDateString(), 0.0, 14);
    // Another tenant's uncovered discounted order, which must not reach store 1's coverage.
    $order(2, $now->toDateString(), 50.0, 15);

    DB::table('order_coupon_details')->insert([
        'order_id' => $covered, 'coupon_id' => 1, 'coupon_code' => 'P0523A',
        'coupon_discount_amount' => 5.0, 'coupon_final_amount' => 95.0,
        'created_at' => $now, 'updated_at' => $now,
    ]);

    $coverage = CouponRedemptionCoverage::forStore(1);

    check('A2 the three discounted orders are counted and the full-price one is not',
        $coverage->discountedOrders() === 3, (string) $coverage->discountedOrders());
    check('A3 two of them have no detail row',
        $coverage->ordersWithoutRow() === 2, (string) $coverage->ordersWithoutRow());
    check('A4 the UNDATED uncovered order is reported separately, not folded in or ignored',
        $coverage->undatedOrdersWithoutRow() === 1, (string) $coverage->undatedOrdersWithoutRow());

    /*
     * The coverage start is the day AFTER the latest dated gap, by the class's own rule: a day
     * containing an unrecorded redemption is a day whose total cannot be given.
     */
    $expectedFrom = $now->subDays(4)->addDay()->startOfDay()->toDateString();
    $actualFrom = $coverage->completeFrom()?->toDateString();
    check('A5 the coverage start is the day AFTER the latest dated gap, computed on this engine',
        $actualFrom === $expectedFrom, "expected {$expectedFrom}, got " . ($actualFrom ?? 'null'));

    check('A6 G: the other tenant\'s uncovered discounted order is not in store 1\'s coverage',
        $coverage->discountedOrders() === 3 && $coverage->ordersWithoutRow() === 2,
        'store 2 has one uncovered discounted order; store 1 must still read 3 / 2');

    /*
     * THE FAN-OUT ITS OWN COMMENT CLAIMS TO PREVENT. "COUNT(DISTINCT ...) rather than COUNT(*)
     * because a join that ever fanned out (two coupons on one order) must not count that order
     * twice" -- never measured, and the LEFT JOIN really can fan out.
     */
    DB::table('order_coupon_details')->insert([
        'order_id' => $covered, 'coupon_id' => 2, 'coupon_code' => 'P0523B',
        'coupon_discount_amount' => 1.0, 'coupon_final_amount' => 94.0,
        'created_at' => $now, 'updated_at' => $now,
    ]);

    $fanned = CouponRedemptionCoverage::forStore(1);
    check('A7 TWO coupon rows on ONE order do not double-count it -- COUNT(DISTINCT) measured, not assumed',
        $fanned->discountedOrders() === 3, (string) $fanned->discountedOrders());

    /* ------------------------------------------------------------------------------------------ *
     *  B. CustomerRetention -- a GROUP BY read, under the mode, on both bases
     * ------------------------------------------------------------------------------------------ */
    echo "\nB. CustomerRetention on the production engine\n";

    // customer 11 bought three times, customer 12 once; customer 0 is a guest and unattributable.
    $order(1, $now->subDays(9)->toDateString(), 0.0, 11);
    $order(1, $now->subDays(8)->toDateString(), 0.0, 11);
    $order(1, $now->subDays(7)->toDateString(), 0.0, 0);

    $scope = MetricScope::store(1);
    $window = MetricWindow::between($now->subDays(30), $now->addDay());

    $raised = null;
    $retention = null;
    try {
        $retention = (new CustomerRetention(false))->for($scope, $window);
    } catch (\Throwable $e) {
        $raised = get_class($e) . ': ' . $e->getMessage();
    }

    check('B1 the grouped read is LEGAL under ONLY_FULL_GROUP_BY',
        $raised === null, (string) $raised);

    if ($retention !== null) {
        echo '   identified=' . $retention->identifiedCustomers()
            . ' repeat=' . $retention->repeatCustomers()
            . ' orders=' . $retention->ordersCounted() . "\n";

        /*
         * THREE, NOT FOUR, AND THE REASON IS THE ASSERTION. Store 1 has four identifiable
         * customers (11, 12, 13, 14) and one guest. Customer 13's only order is the UNDATED one
         * seeded for section A, and `MetricWindow::applyTo($query, 'orders.order_date')` excludes a
         * NULL date -- so a window read cannot see that customer at all, and the guest is excluded
         * by the attribution predicate. I expected four and the engine was right: an undated order
         * is invisible to every windowed figure, which is exactly what
         * `CouponRedemptionCoverage::undatedOrdersWithoutRow()` exists to disclose one layer down.
         */
        check('B2 three of the four identifiable customers are in the window, and the guest is not',
            $retention->identifiedCustomers() === 3,
            (string) $retention->identifiedCustomers()
            . ' -- customer 13 holds only an UNDATED order, which no windowed read can see');
        check('B3 exactly one customer is a repeat buyer',
            $retention->repeatCustomers() === 1, (string) $retention->repeatCustomers());

        /*
         * THE TYPE QUESTION, which is why this belongs on MySQL. `COUNT(*)` is cast with `(int)`
         * and compared `>= 2`; `verify-gap222-wallet-currency-on-mysql` measured `SUM(DECIMAL)`
         * arriving as a STRING through this driver, so "the aggregate is an int" is a measurement
         * and not a given. A string "3" would still satisfy `>= 2` after the cast, so this is
         * recorded rather than relied on -- and it is the reason the cast must stay.
         */
        $probe = DB::connection('p0523')->selectOne(
            'SELECT COUNT(*) AS c FROM orders WHERE store_id = 1 GROUP BY customer_id LIMIT 1'
        );
        check('B4 COUNT(*) arrives as an INTEGER through this driver, so the (int) cast is a no-op here',
            gettype($probe->c) === 'integer', gettype($probe->c));
    }

    $raisedSettled = null;
    try {
        (new CustomerRetention(true))->for($scope, $window);
    } catch (\Throwable $e) {
        $raisedSettled = get_class($e) . ': ' . $e->getMessage();
    }
    check('B5 the SETTLED-ONLY basis, which adds a two-column join, is legal under the mode too',
        $raisedSettled === null, (string) $raisedSettled);

    /* ------------------------------------------------------------------------------------------ *
     *  C. NudgeLedger -- the duplicate-key limb, on the engine whose code it hard-codes
     * ------------------------------------------------------------------------------------------ */
    echo "\nC. NudgeLedger::reserve() -- the duplicate-key limb\n";

    $indexes = DB::connection('p0523')->select(
        "SHOW INDEX FROM marketing_nudge_sends WHERE Key_name = 'mns_idempotency_unique'"
    );
    check('C1 PREMISE: the unique index the whole limb depends on exists on this schema',
        count($indexes) === 2 && (int) $indexes[0]->Non_unique === 0,
        count($indexes) . ' column(s) in mns_idempotency_unique');

    $ledger = new NudgeLedger();
    check('C2 PREMISE: the ledger considers itself available, so reserve() is not short-circuiting',
        $ledger->available());

    /*
     * THE CHANNEL STRING IS LOAD-BEARING AND MY FIRST DRAFT GOT IT WRONG, WHICH IS WORTH RECORDING
     * BECAUSE THE WRONG VERSION PRODUCED A FALSE RACE DEFECT. `hashContact()` takes the email
     * branch only for the exact string `email`; anything else is treated as a PHONE NUMBER and
     * stripped to its digits, so `hashContact('mail', 'shopper@example.test')` returns `''` -- and
     * `reserve()` short-circuits to `allow()` on an empty hash. Section E then reported eight of
     * eight reservations ALLOWED and no crash, which reads exactly like a broken unique index.
     * The guard had simply never been engaged. Section F below turns that near-miss into a check.
     */
    $hash = $ledger->hashContact('email', 'shopper@example.test');
    check('C2b PREMISE: the contact hash is non-empty, so reserve() is not short-circuiting',
        $hash !== '', 'an empty hash makes reserve() allow unconditionally');

    $first = $ledger->reserve(1, 'email', 'abandoned_cart', $hash, 'order', 101, $ownerId);
    check('C3 the first reservation is ALLOWED and CARRIES A CLAIM -- not the short-circuit',
        $first->allowed() && $first->reservationKey() !== null,
        $first->reason() . ' key=' . var_export($first->reservationKey(), true));

    $secondRaised = null;
    $second = null;
    try {
        $second = $ledger->reserve(1, 'email', 'abandoned_cart', $hash, 'order', 101, $ownerId);
    } catch (\Throwable $e) {
        $secondRaised = get_class($e) . ': ' . $e->getMessage();
    }

    /*
     * THE ASSERTION THIS SCRIPT WAS WRITTEN FOR. `isUniqueViolation()` matches MySQL driver code
     * `1062`, and until now only the SQLite limb had ever executed. If MariaDB answered any other
     * code for this index, the line below would have been an EXCEPTION rather than a duplicate --
     * i.e. an ordinary double-click would 500 in production and nowhere else.
     */
    check('C4 THE SECOND IS A DUPLICATE, NOT AN EXCEPTION -- so MariaDB really does answer 1062 here',
        $secondRaised === null && $second !== null && ! $second->allowed(),
        $secondRaised ?? ('allowed=' . var_export($second?->allowed(), true) . ' reason=' . ($second?->reason() ?? '-')));

    $rows = (int) DB::connection('p0523')->selectOne(
        'SELECT COUNT(*) c FROM marketing_nudge_sends WHERE store_id = 1'
    )->c;
    check('C5 and the table holds exactly ONE row for the two calls', $rows === 1, (string) $rows);

    // The same action for ANOTHER store is a different claim: the unique key is (store_id, key).
    $otherStore = $ledger->reserve(2, 'email', 'abandoned_cart', $hash, 'order', 101, $ownerId);
    check('C6 the same nudge for a DIFFERENT store is allowed -- the key is (store_id, idempotency_key)',
        $otherStore->allowed());

    /* ------------------------------------------------------------------------------------------ *
     *  D. THE NEGATIVE CONTROL -- a broken write must be RETHROWN, not called "already sent"
     * ------------------------------------------------------------------------------------------ */
    echo "\nD. The negative control the independent review asked for, on MySQL for the first time\n";

    /*
     * `isUniqueViolation()` was narrowed from SQLSTATE `23000` to driver code `1062` precisely
     * because `23000` also covers MySQL 1048 (NOT NULL) and 1452 (foreign key) -- so a genuinely
     * broken write used to be reported to a merchant as "already sent". That narrowing is only
     * CORRECT if this server distinguishes the codes the way the comment says. Measured by driving
     * a NOT NULL violation straight at the table under STRICT_TRANS_TABLES.
     */
    $notNullCode = null;
    try {
        DB::connection('p0523')->table('marketing_nudge_sends')->insert([
            'store_id' => 1, 'channel' => 'mail', 'message_class' => 'marketing',
            'template' => 'probe', 'contact_hash' => str_repeat('a', 64),
            'idempotency_key' => str_repeat('b', 64),
            // `outcome` is NOT NULL with no default -- deliberately omitted.
            'created_at' => $now, 'updated_at' => $now,
        ]);
    } catch (\Illuminate\Database\QueryException $e) {
        $notNullCode = (string) ($e->errorInfo[1] ?? '');
    }

    /*
     * MEASURED, AND IT IS NOT THE CODE THE METHOD'S COMMENT NAMES. That comment says `23000` "also
     * covers MySQL 1048 (NOT NULL) and 1452 (foreign key)", and on this server a column that is
     * NOT NULL with no default answers **1364** ("Field 'outcome' doesn't have a default value"),
     * not 1048 -- 1048 is "Column cannot be null", a different write. So the comment's list is
     * incomplete rather than wrong. The GUARD is unaffected and that is the point of asserting the
     * property instead of the number: it accepts 1062 and nothing else, so every other code --
     * 1048, 1364, 1452, whatever a later server adds -- is rethrown. A guard keyed on a list of
     * dangerous codes would have been short by exactly this one.
     */
    check('D1 a broken write answers a code that is NOT 1062, so the narrowed guard rethrows it',
        $notNullCode !== null && $notNullCode !== '1062',
        'driver code ' . var_export($notNullCode, true));
    check('D1b and on this server that code is 1364, not the 1048 the method\'s comment names',
        $notNullCode === '1364',
        'driver code ' . var_export($notNullCode, true)
        . ' -- recorded so the comment is read as an incomplete list and not as an exhaustive one');

    $reflection = new ReflectionMethod(NudgeLedger::class, 'isUniqueViolation');
    $reflection->setAccessible(true);

    $fakeNotNull = new \Illuminate\Database\QueryException('p0523', 'insert', [], new \PDOException('x'));
    // errorInfo is populated by PDO; build the two shapes directly so the predicate is tested
    // rather than re-implemented.
    $pdoNotNull = new \PDOException('Field \'outcome\' doesn\'t have a default value');
    $pdoNotNull->errorInfo = ['23000', 1048, 'Field \'outcome\' doesn\'t have a default value'];
    $notNullException = new \Illuminate\Database\QueryException('p0523', 'insert', [], $pdoNotNull);

    $pdoDuplicate = new \PDOException('Duplicate entry');
    $pdoDuplicate->errorInfo = ['23000', 1062, 'Duplicate entry'];
    $duplicateException = new \Illuminate\Database\QueryException('p0523', 'insert', [], $pdoDuplicate);

    check('D2 the shipped predicate REFUSES the 1048 shape, so a broken ledger is rethrown',
        $reflection->invoke($ledger, $notNullException) === false);
    check('D3 and ACCEPTS the 1062 shape, which is the one this server just produced',
        $reflection->invoke($ledger, $duplicateException) === true);
    check('D4 both share SQLSTATE 23000, which is why the guard had to be narrowed to the driver code',
        ($notNullException->errorInfo[0] ?? null) === ($duplicateException->errorInfo[0] ?? null),
        'a guard keyed on SQLSTATE cannot tell these two apart');
    unset($fakeNotNull);

    /* ------------------------------------------------------------------------------------------ *
     *  E. THE RACE -- genuinely concurrent, which SQLite cannot show
     * ------------------------------------------------------------------------------------------ */
    echo "\nE. Eight concurrent reservations of ONE nudge\n";

    if (! function_exists('pcntl_fork')) {
        echo "  PRECONDITION NOT MET: pcntl is absent, so no genuine concurrency is possible here.\n";
        echo "  THIS IS A REFUSAL AND NOT A PASS. A sequential loop would prove nothing: the unique\n";
        echo "  index is the lock, and one connection never contends with itself.\n";
        $failures++;
        $checks++;
    } else {
        // A PHONE NUMBER, because `whatsapp` is not `email` and the hash is built from the digits.
        $raceHash = $ledger->hashContact('whatsapp', '+963 991 234 567');
        check('E0 PREMISE: the race\'s contact hash is non-empty, so the guard is engaged at all',
            $raceHash !== '', 'an empty hash would make all eight children "allowed" and look like a race defect');
        @unlink($barrier);

        $children = 8;
        $pids = [];

        for ($i = 0; $i < $children; $i++) {
            $pid = pcntl_fork();

            if ($pid === 0) {
                /*
                 * THE CHILD BODY HAS ITS OWN try/catch, AND WITHOUT IT THIS SECTION COULD REPORT
                 * GREEN IN THE ONE DIRECTION IT EXISTS TO MEASURE. Found by an independent review.
                 *
                 * The happy path is `exit()`, which correctly runs no `finally`. But the child
                 * inherits the parent's call stack, so this body sat inside the script's single
                 * outer `try` -- and if a child's `reserve()` THREW, which is precisely the
                 * regression this section exists to detect, the child fell into the PARENT's
                 * `catch` and then its `finally`: it unlinked the barrier early and DROPPED THE
                 * SHARED THROWAWAY DATABASE while the parent was still waiting, then exited 1.
                 * The parent maps exit 1 to `$duplicates++`, so a crashed child counted as a
                 * well-behaved duplicate and `crashed=0 / allowed=1 / duplicates=7` all read GREEN
                 * in the failure mode. The run then reddened later at E4 against a database a child
                 * had deleted, with a message naming the wrong thing.
                 *
                 * Exit 3 for a throw, counted as `$crashed`, and nothing from a child reaches the
                 * parent's `finally`. (Honest mitigation: section C4 catches a plain non-1062 answer
                 * first, so the residual only this section can see is a CONTENTION-ONLY rethrow --
                 * which is exactly what it was mislabelling.)
                 */
                try {
                    // Its own connection, opened AFTER the fork -- a connection inherited across
                    // fork() is shared and would serialise the very thing this measures.
                    DB::purge('p0523');
                    $childLedger = new NudgeLedger();

                    // Announce readiness, then spin until every sibling has announced. The barrier
                    // is what makes the lock CONTENDED instead of taken and released eight times.
                    file_put_contents($barrier, 'x', FILE_APPEND | LOCK_EX);
                    $deadline = microtime(true) + 10;
                    while (microtime(true) < $deadline) {
                        if (strlen((string) @file_get_contents($barrier)) >= $children) {
                            break;
                        }
                        usleep(2000);
                    }

                    $decision = $childLedger->reserve(
                        1, 'whatsapp', 'cart_recovery', $raceHash, 'order', 999, null
                    );

                    exit($decision->allowed() ? 0 : 1);
                } catch (\Throwable $childFailure) {
                    fwrite(STDERR, '   child ' . getmypid() . ' THREW: '
                        . get_class($childFailure) . ' -- ' . $childFailure->getMessage() . "\n");
                    exit(3);
                }
            }

            $pids[] = $pid;
        }

        $allowed = 0;
        $duplicates = 0;
        $crashed = 0;

        foreach ($pids as $pid) {
            $status = 0;
            pcntl_waitpid($pid, $status);
            if (! pcntl_wifexited($status)) {
                $crashed++;

                continue;
            }
            $code = pcntl_wexitstatus($status);
            if ($code === 0) {
                $allowed++;
            } elseif ($code === 1) {
                $duplicates++;
            } else {
                $crashed++;
            }
        }

        echo "   allowed={$allowed} duplicates={$duplicates} crashed={$crashed}\n";

        /*
         * PURGE BEFORE READING. The parent's `p0523` connection was open across eight `fork()`
         * calls, so its PDO handle was duplicated into every child and each child's exit closed a
         * copy of the same socket. Reading through it now is reading through a handle other
         * processes have been closing. Named by an independent review; cheap and removes the doubt.
         */
        DB::purge('p0523');

        check('E1 NOT ONE child crashed -- a rethrown duplicate exits 3 and is counted HERE, not as a duplicate',
            $crashed === 0, "crashed={$crashed}");
        check('E2 EXACTLY ONE of eight concurrent reservations was allowed',
            $allowed === 1, "allowed={$allowed}");
        check('E3 and the other seven were told it was already reserved',
            $duplicates === $children - 1, "duplicates={$duplicates}");

        $raceRows = (int) DB::connection('p0523')->selectOne(
            'SELECT COUNT(*) c FROM marketing_nudge_sends WHERE store_id = 1 AND channel = ?',
            ['whatsapp']
        )->c;
        check('E4 the table holds exactly ONE row, so the nudge is sent once',
            $raceRows === 1, (string) $raceRows);
    }

    /* ------------------------------------------------------------------------------------------ *
     *  F. THE CHANNEL VOCABULARY -- my own false reading, turned into a check
     * ------------------------------------------------------------------------------------------ */
    echo "\nF. An empty contact hash disables the guard, and which channels produce one\n";

    /*
     * WHY THIS SECTION EXISTS. The first draft of section E passed `hashContact('whatsapp', <an
     * email address>)` and section C passed `hashContact('mail', ...)`. Both return `''`, because
     * only the exact string `email` takes the email branch and everything else is stripped to its
     * digits -- and `reserve()` short-circuits to `allow()` on an empty hash. The run then reported
     * EIGHT OF EIGHT concurrent reservations allowed, zero duplicates, zero crashes, which reads
     * precisely like a unique index that is not working. The guard had never been engaged.
     *
     * That is this project's standing failure mode (a test that cannot fail, and its twin: a test
     * that fails for a reason that has nothing to do with the subject), so the near-miss is
     * recorded as assertions rather than as a comment.
     *
     * AND IT IS NOT A PRODUCT DEFECT, measured rather than assumed: all four real call sites pass
     * `email` or `whatsapp`. A third spelling would silently disable the guard for that channel,
     * which is a latent fragility worth knowing and NOT something to "fix" here -- the channel
     * vocabulary is a marketing-product question, and widening `hashContact()` to guess at
     * unknown channels is how a phone-number hash starts matching an address.
     */
    check('F1 the exact string `email` hashes an address, which is what the product passes',
        $ledger->hashContact('email', 'someone@example.test') !== '');
    check('F2 `whatsapp` hashes a phone number, the other string the product passes',
        $ledger->hashContact('whatsapp', '+963 991 234 567') !== '');
    check('F3 but `mail` -- one letter short -- strips an ADDRESS to its digits and returns EMPTY',
        $ledger->hashContact('mail', 'someone@example.test') === '',
        'and reserve() then allows unconditionally, which is what produced the false race reading');
    check('F4 as does `whatsapp` handed an address rather than a number',
        $ledger->hashContact('whatsapp', 'someone@example.test') === '');

    /*
     * The source census, inverted the way CLAUDE.md §3 requires: enumerate the SAFE set (the
     * channel strings the product actually passes) and treat anything else as unsafe by default,
     * rather than hunting for known-bad spellings.
     */
    $callers = [
        'app/Http/Controllers/WishlistController.php',
        'app/Http/Controllers/CartController.php',
    ];
    $channels = [];
    foreach ($callers as $relative) {
        $source = (string) file_get_contents(__DIR__ . '/../../../../' . $relative);
        if (preg_match_all(
            '~NudgeGate::class\)->reserve\(\s*\(int\)\s*\$storeId,\s*\x27([a-z_]+)\x27~',
            $source,
            $m
        )) {
            foreach ($m[1] as $channel) {
                $channels[$channel] = true;
            }
        }
    }
    $found = array_keys($channels);
    sort($found);
    check('F5 every NudgeGate caller passes a channel `hashContact()` really hashes',
        $found === ['email', 'whatsapp'] && $found !== [],
        'channels found at the call sites: ' . json_encode($found)
        . ' -- a third spelling here would disable the duplicate guard for it silently');
} catch (\Throwable $e) {
    $failures++;
    echo "\n  FAIL  the script threw: " . get_class($e) . ' -- ' . $e->getMessage() . "\n";
    echo '        ' . $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
    @unlink($barrier);
    try {
        DB::connection('p0523_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
        echo "\ndropped {$database}\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, "WARNING: could not drop {$database} -- {$e->getMessage()}\n");
    }
}

echo str_repeat('=', 92) . "\n";
echo "{$checks} checks, {$failures} failed\n";

if ($failures > 0) {
    exit(1);
}

echo "\nCONCLUSION. `P05-23` point 6's three remaining real-MySQL measurements are taken.\n";
echo "`CouponRedemptionCoverage`'s single aggregate and `CustomerRetention`'s grouped read are both\n";
echo "legal under ONLY_FULL_GROUP_BY, the COUNT(DISTINCT) fan-out guard is measured rather than\n";
echo "assumed, and `NudgeLedger`'s duplicate-key limb is exercised on the engine whose driver code\n";
echo "it hard-codes -- a branch only SQLite had ever taken. Eight genuinely concurrent reservations\n";
echo "of one nudge yield exactly one send.\n";
exit(0);
