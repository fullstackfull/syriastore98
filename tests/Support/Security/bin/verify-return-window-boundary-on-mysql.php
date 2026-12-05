<?php

/**
 * `P04-RET-02` — THE RETURN-WINDOW BOUNDARY, AGAINST A REAL MySQL/MariaDB SERVER.
 *
 * Owner Decision 10, 2026-12-05: a configurable return window, *"14 calendar days from confirmed
 * delivery"*.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THIS IS A SCRIPT AND NOT A PHPUNIT TEST
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `tests/Support/TestDatabaseGuard.php` aborts any PHPUnit run whose connection is not SQLite, and
 * SQLite is the engine that **cannot answer this question** — because the question is *what does
 * the other engine store?*
 *
 *     `orders.delivery_date` IS A `date` COLUMN AND ALL FOUR WRITERS ASSIGN `now()`, A CARBON.
 *
 * The query builder binds a Carbon as `'Y-m-d H:i:s'`. MySQL **truncates** that to the date;
 * SQLite **keeps the time**. So the identical production assignment is stored as two different
 * strings depending on which engine is serving, and a window boundary computed from the raw string
 * would move by a day for a late-evening delivery. That is not cosmetic: it decides whether a real
 * customer keeps a return right. `14f514dcf` corrected exactly this at the three `return_date`
 * writers and recorded it as still open on `delivery_date`.
 *
 * CLAUDE.md names the family: 37 `MONTH(` / 10 `YEAR(` constructs absent from SQLite made handlers
 * answer HTTP 500 under a Feature test, and an 18-site date-boundary bug survived 9,112 green
 * tests. A date boundary measured only on SQLite is measured on the wrong engine.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT IT ESTABLISHES, BY EXECUTION
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   1. THE PREMISE THAT MAKES THE REST WORTH MEASURING: on this server a `date` column really does
 *      truncate a `'Y-m-d H:i:s'` binding, and `orders.delivery_date` really is a `date`. With a
 *      negative control — the same value into a `datetime` column, which keeps the time — so a run
 *      where the engine stored everything identically could not pass silently.
 *   2. That `ReturnWindowPolicy::forOrder()` answers the SAME `closes_on` for the truncated
 *      spelling and for the full-timestamp spelling.
 *   3. The boundary itself, on this engine: the closing day is INSIDE the window and the next day
 *      is outside it, driven at the two instants that straddle it.
 *   4. That the terms snapshot is IMMUTABLE under a later setting change — the ruling's own clause
 *      — asked of a real MySQL row rather than of SQLite's affinity.
 *   5. That a missing delivery date is never enforceable, including MySQL's own zero date
 *      `'0000-00-00'`, which SQLite cannot produce and `strtotime()` reads as a real moment in the
 *      year −1. A window that "closed two thousand years ago" would refuse every claim.
 *   6. That the statutory carve-out is unaffected by any of it.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * EVERY DATE HERE IS AN EXPLICIT ANCHOR. NOTHING IS RELATIVE TO TODAY
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * CLAUDE.md records `verify-ana005-sales-collection-on-mysql` seeding a scenario at
 * `startOfMonth()+3` with an order "yesterday": **on the 1st of the month both anchors left the
 * window** and it reported 22 checks / 4 failed against correct behaviour — same commit, same
 * server, 22/0 the day before. So the scenario below is seeded in a fixed window of its own
 * (`2026-03-10` delivered, closing `2026-03-24`) and every "now" is set with
 * `Carbon::setTestNow()`. There is no date on which this script reads differently.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * HOW TO RUN
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   RETWIN_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   RETWIN_MYSQL_DATABASE=retwin_verify \
 *   RETWIN_MYSQL_USERNAME=root RETWIN_MYSQL_PASSWORD= \
 *   php tests/Support/Security/bin/verify-return-window-boundary-on-mysql.php
 *
 * or with RETWIN_MYSQL_HOST / RETWIN_MYSQL_PORT instead of a socket. Registered on
 * `tests/Support/Security/bin/run-mysql-verifications.sh`, which
 * `MysqlVerificationRosterIsCompleteTest` requires.
 *
 * NEVER POINT IT AT THE DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and DROP
 * DATABASE, and refuses a database name containing neither 'retwin' nor 'verify'.
 *
 * ONE PHP PROCESS PER WORKTREE while this runs — it boots the application out of this worktree and
 * shares its `storage/framework/cache/`; the runner's header records a concurrency harness being
 * killed by exactly that collision and reporting as a failed race test.
 *
 * Exit code 0 means every assertion held.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\ReturnWindowPolicy;
use Illuminate\Support\Carbon;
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

$database = getenv('RETWIN_MYSQL_DATABASE') ?: 'retwin_verify';

if (! str_contains($database, 'retwin') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'retwin' nor 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

$socket = getenv('RETWIN_MYSQL_SOCKET') ?: '';
$host = getenv('RETWIN_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('RETWIN_MYSQL_PORT') ?: '3306';
$username = getenv('RETWIN_MYSQL_USERNAME') ?: 'root';
$password = getenv('RETWIN_MYSQL_PASSWORD');
$password = $password === false ? '' : $password;

$common = [
    'driver' => 'mysql',
    'host' => $host,
    'port' => $port,
    'unix_socket' => $socket,
    'username' => $username,
    'password' => $password,
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'prefix_indexes' => true,
    /*
     * `strict => false`, WHICH IS THE PRODUCTION SETTING (`config/database.php`). The roster's own
     * header records why that matters: with strict mode ON, MySQL would RAISE on a value
     * production silently coerces, so a harness run under a stricter mode than production measures
     * a server the application never meets. P1-INV-01 is the measured case.
     */
    'strict' => false,
    'engine' => null,
];

config([
    'database.connections.retwin' => $common + ['database' => $database],
    'database.connections.retwin_root' => $common + ['database' => null],
]);

echo "P04-RET-02 RETURN-WINDOW BOUNDARY, AGAINST A REAL MySQL/MariaDB SERVER\n";
echo str_repeat('=', 86) . "\n";

try {
    $version = DB::connection('retwin_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nCould not reach MySQL: " . $e->getMessage() . "\n"
        . "Set RETWIN_MYSQL_SOCKET (or RETWIN_MYSQL_HOST/PORT) to a throwaway server.\n"
        . "NOTE: MariaDB's root often authenticates by UNIX SOCKET, so a TCP connection as root\n"
        . "answers \"Access denied for user 'root'@'localhost'\" -- an auth-method failure that\n"
        . "reads like a permissions one. Pass the socket.\n");
    exit(3);
}

DB::connection('retwin_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('retwin_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$sqlMode = DB::connection('retwin')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;

echo "server      : {$version}\n";
echo "database    : {$database}  (created by this script, dropped at the end)\n";
echo "sql_mode    : {$sqlMode}\n";
echo str_repeat('-', 86) . "\n";

$previousDefault = config('database.default');
config(['database.default' => 'retwin']);
DB::setDefaultConnection('retwin');
Schema::clearResolvedInstances();

$exit = 0;

try {
    // -----------------------------------------------------------------------------------
    // [1] THE TABLES, BUILT BY THE REPOSITORY'S OWN MIGRATIONS
    // -----------------------------------------------------------------------------------
    echo "\n[1] Build `orders`, `settings` and `order_return_policies` from the real migrations\n";

    $migrations = [
        'database/migrations/2024_01_23_061635_create_orders_table.php',
        'database/migrations/2026_12_05_000100_create_order_return_policies_table.php',
    ];

    foreach ($migrations as $relative) {
        $path = __DIR__ . '/../../../../' . $relative;

        if (! is_file($path)) {
            bad("migration {$relative} exists", 'not found at ' . $path);
            continue;
        }

        (require $path)->up();
        ok("ran {$relative}");
    }

    /*
     * `settings` BY HAND, and the reason is worth stating: its create migration is one of many that
     * the host app's full migration set interleaves, and this script needs three columns of it.
     * Built to the shape `Setting` reads (`pluck('value', 'name')` within a `store_id`), which is
     * the only property under test here.
     */
    Schema::create('settings', function ($table) {
        $table->bigIncrements('id');
        $table->string('name');
        $table->longText('value')->nullable();
        $table->unsignedBigInteger('created_by')->nullable();
        $table->unsignedBigInteger('store_id')->nullable();
        $table->timestamps();
    });
    ok('built `settings`');

    check(Schema::hasTable('orders'), '`orders` exists');
    check(Schema::hasTable(ReturnWindowPolicy::TABLE), '`' . ReturnWindowPolicy::TABLE . '` exists');
    check(ReturnWindowPolicy::available(), 'ReturnWindowPolicy::available() is true on this server');

    // -----------------------------------------------------------------------------------
    // [2] THE PREMISE: THIS ENGINE TRUNCATES A TIMESTAMP BOUND INTO A `date` COLUMN
    // -----------------------------------------------------------------------------------
    echo "\n[2] The premise -- what this engine stores for the `now()` all four writers assign\n";

    $type = DB::selectOne(
        'SELECT DATA_TYPE AS t FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$database, 'orders', 'delivery_date']
    );

    check(($type->t ?? '') === 'date', '`orders.delivery_date` is a `date` column on this server',
        'information_schema says ' . var_export($type->t ?? null, true));

    /*
     * THE NEGATIVE CONTROL. If this server kept the time in BOTH columns, or truncated in both,
     * the divergence this whole script is about would not exist here and the comparison in [3]
     * would be vacuous. So the same value goes into a `date` and into a `datetime` and the two
     * answers must DIFFER.
     */
    Schema::create('retwin_probe', function ($table) {
        $table->bigIncrements('id');
        $table->date('as_date')->nullable();
        $table->dateTime('as_datetime')->nullable();
    });

    $stamp = '2026-03-10 23:45:12';
    DB::table('retwin_probe')->insert(['as_date' => $stamp, 'as_datetime' => $stamp]);
    $probe = DB::table('retwin_probe')->first();

    check((string) $probe->as_date === '2026-03-10',
        'a `Y-m-d H:i:s` binding into a `date` column is TRUNCATED by this engine',
        'the column holds ' . var_export($probe->as_date, true));
    check(str_contains((string) $probe->as_datetime, '23:45:12'),
        'NEGATIVE CONTROL: the same value into a `datetime` column KEEPS the time, so this script '
        . 'can see the difference it is measuring',
        'the column holds ' . var_export($probe->as_datetime, true));

    // -----------------------------------------------------------------------------------
    // [3] THE SAME BOUNDARY FOR BOTH STORED SPELLINGS
    // -----------------------------------------------------------------------------------
    echo "\n[3] The boundary is the same for the truncated and the full spelling\n";

    $storeId = 4242;

    DB::table('settings')->insert([
        'name' => ReturnWindowPolicy::SETTING_NAME, 'value' => '14',
        'store_id' => $storeId, 'created_by' => 1,
        'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
    ]);

    check(ReturnWindowPolicy::configuredDaysFor($storeId) === 14,
        'the store\'s configured window reads 14 from a real `settings` row',
        'read ' . ReturnWindowPolicy::configuredDaysFor($storeId));

    /*
     * The orders are inserted with the QUERY BUILDER and the policy snapshot by hand, because
     * `OrderObserver` is an Eloquent hook and this script is deliberately measuring the ENGINE's
     * stored bytes rather than the observer (which `ReturnWindowPolicyTest` covers on SQLite).
     * `forOrder()` takes a raw row, which is the shape its `column()` helper exists for.
     */
    $insertOrder = function (int $id, $deliveryDate, int $deliveredStatus = 1) use ($storeId) {
        DB::table('orders')->insert([
            'id' => $id,
            'product_order_id' => 'RETWIN-' . $id,
            'order_date' => '2026-01-01 09:00:00',
            'customer_id' => 0,
            'is_guest' => 1,
            'product_json' => '[]',
            'final_price' => 100,
            'payment_type' => 'cod',
            'payment_status' => 'Unpaid',
            'delivered_status' => $deliveredStatus,
            'delivery_date' => $deliveryDate,
            'store_id' => $storeId,
        ]);

        DB::table(ReturnWindowPolicy::TABLE)->insert([
            'store_id' => $storeId, 'order_id' => $id, 'window_days' => 14,
            'basis' => ReturnWindowPolicy::BASIS_CONFIRMED_DELIVERY,
            'terms' => json_encode(['version' => 1, 'window_days' => 14,
                'basis' => ReturnWindowPolicy::BASIS_CONFIRMED_DELIVERY,
                'source' => 'store_setting',
                'protected_reasons' => ReturnWindowPolicy::PROTECTED_REASONS]),
            'captured_at' => '2026-01-01 09:00:00',
            'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00',
        ]);

        return DB::table('orders')->where('id', $id)->first();
    };

    $plain = $insertOrder(1001, '2026-03-10');
    $withTime = $insertOrder(1002, '2026-03-10 23:45:12');

    Carbon::setTestNow('2026-03-20 12:00:00');

    $a = ReturnWindowPolicy::forOrder($plain);
    $b = ReturnWindowPolicy::forOrder($withTime);

    check($a['closes_on'] === '2026-03-24',
        '14 days from a 2026-03-10 delivery closes on 2026-03-24',
        'answered ' . var_export($a['closes_on'], true));
    check($a['closes_on'] === $b['closes_on'],
        'the truncated and the full-timestamp spellings answer the SAME closing date',
        var_export($a['closes_on'], true) . ' vs ' . var_export($b['closes_on'], true));
    check($a['delivered_on'] === '2026-03-10' && $b['delivered_on'] === '2026-03-10',
        'both spellings report the same delivery DAY');
    check($a['state'] === ReturnWindowPolicy::STATE_OPEN,
        'ten days after delivery the window is open');
    check($a['days_left'] === 4, 'four days remain on 2026-03-20',
        'answered ' . var_export($a['days_left'], true));

    // -----------------------------------------------------------------------------------
    // [4] THE EDGE: THE CLOSING DAY IS INSIDE THE WINDOW
    // -----------------------------------------------------------------------------------
    echo "\n[4] The closing day is inside the window; the next day is outside it\n";

    Carbon::setTestNow('2026-03-24 23:59:59');
    $onTheDay = ReturnWindowPolicy::forOrder($plain);
    check($onTheDay['state'] === ReturnWindowPolicy::STATE_OPEN,
        'the closing day itself is INSIDE the window ("14 days" that expires on day 14 gives 13)',
        'answered ' . $onTheDay['state']);
    check($onTheDay['days_left'] === 0, 'zero days left on the closing day',
        'answered ' . var_export($onTheDay['days_left'], true));
    check(ReturnWindowPolicy::refusalFor($plain, 'Other') === null,
        'a discretionary return on the closing day is permitted');

    Carbon::setTestNow('2026-03-25 00:00:01');
    $dayAfter = ReturnWindowPolicy::forOrder($plain);
    check($dayAfter['state'] === ReturnWindowPolicy::STATE_CLOSED,
        'the day after the closing date is OUTSIDE the window',
        'answered ' . $dayAfter['state']);
    check(ReturnWindowPolicy::refusalFor($plain, 'Other') !== null,
        'a discretionary return the day after is refused');

    /* And the same edge for the full-timestamp spelling, which is the whole point of the file. */
    Carbon::setTestNow('2026-03-24 23:59:59');
    check(ReturnWindowPolicy::forOrder($withTime)['state'] === ReturnWindowPolicy::STATE_OPEN,
        'the full-timestamp spelling is open on the closing day too (a late-evening delivery does '
        . 'not lose a day)');

    // -----------------------------------------------------------------------------------
    // [5] THE STATUTORY CARVE-OUT
    // -----------------------------------------------------------------------------------
    echo "\n[5] Mandatory rights survive a closed window on this engine too\n";

    Carbon::setTestNow('2026-06-01 12:00:00');
    check(ReturnWindowPolicy::forOrder($plain)['state'] === ReturnWindowPolicy::STATE_CLOSED,
        'premise: the window is long closed');

    foreach (ReturnWindowPolicy::PROTECTED_REASONS as $reason) {
        check(ReturnWindowPolicy::refusalFor($plain, $reason) === null,
            'a protected reason is permitted after the window closed: ' . $reason);
    }
    check(ReturnWindowPolicy::refusalFor($plain, 'The Product is No Longer Needed.') !== null,
        'CONTROL: a discretionary reason IS refused, so the four checks above are not vacuous');

    // -----------------------------------------------------------------------------------
    // [6] A LATER SETTING CHANGE DOES NOT MOVE A STORED ENTITLEMENT
    // -----------------------------------------------------------------------------------
    echo "\n[6] The stored terms are immutable under a setting change\n";

    DB::table('settings')
        ->where('name', ReturnWindowPolicy::SETTING_NAME)->where('store_id', $storeId)
        ->update(['value' => '1']);
    (new \App\Models\Setting)->flushCache();

    check(ReturnWindowPolicy::configuredDaysFor($storeId) === 1,
        'premise: the store\'s setting really changed to 1 day',
        'read ' . ReturnWindowPolicy::configuredDaysFor($storeId));

    Carbon::setTestNow('2026-03-20 12:00:00');
    $after = ReturnWindowPolicy::forOrder($plain);

    check($after['window_days'] === 14,
        'the existing order still carries its 14-day window after the setting dropped to 1',
        'answered ' . var_export($after['window_days'], true));
    check($after['closes_on'] === '2026-03-24',
        'and the same closing date');
    check($after['state'] === ReturnWindowPolicy::STATE_OPEN,
        'and it is still OPEN -- a merchant shortening the window cannot close an order that was '
        . 'already open, which is Decision 10\'s own clause');

    // -----------------------------------------------------------------------------------
    // [7] NO DELIVERY DATE IS NEVER ENFORCEABLE, INCLUDING MySQL's ZERO DATE
    // -----------------------------------------------------------------------------------
    echo "\n[7] A missing delivery date is never enforceable (and the zero date is missing)\n";

    $noDate = $insertOrder(1003, null);
    $policy = ReturnWindowPolicy::forOrder($noDate);

    check($policy['state'] === ReturnWindowPolicy::STATE_DELIVERY_DATE_NOT_RECORDED,
        'a delivered order with a NULL stamp reports `delivery_date_not_recorded`',
        'answered ' . $policy['state']);
    check($policy['enforceable'] === false, 'and it is not enforceable');
    check($policy['closes_on'] === null, 'and publishes no closing date');
    check(ReturnWindowPolicy::refusalFor($noDate, 'Other') === null,
        'and a return on it is permitted');

    /*
     * MySQL's ZERO DATE. `'0000-00-00'` is a value a legacy row can hold and that SQLite cannot
     * produce, and `strtotime()` reads it as a real moment in the year -1 -- so a reader that
     * parsed it would compute a window that "closed two thousand years ago" and refuse every
     * claim. With `strict => false` and no NO_ZERO_DATE this server accepts it, which is exactly
     * the production configuration.
     */
    try {
        DB::statement("INSERT INTO orders (id, product_order_id, order_date, customer_id, is_guest,
            product_json, final_price, payment_type, payment_status, delivered_status,
            delivery_date, store_id) VALUES
            (1004, 'RETWIN-1004', '2026-01-01 09:00:00', 0, 1, '[]', 100, 'cod', 'Unpaid', 1,
             '0000-00-00', ?)", [$storeId]);

        DB::table(ReturnWindowPolicy::TABLE)->insert([
            'store_id' => $storeId, 'order_id' => 1004, 'window_days' => 14,
            'basis' => ReturnWindowPolicy::BASIS_CONFIRMED_DELIVERY,
            'terms' => '{}', 'captured_at' => '2026-01-01 09:00:00',
            'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00',
        ]);

        $zero = DB::table('orders')->where('id', 1004)->first();

        echo "      the server stored the zero date as " . var_export($zero->delivery_date, true) . "\n";

        $zeroPolicy = ReturnWindowPolicy::forOrder($zero);

        check($zeroPolicy['enforceable'] === false,
            'MySQL\'s zero date is read as NO DATE and is not enforceable',
            'state ' . $zeroPolicy['state'] . ', closes_on ' . var_export($zeroPolicy['closes_on'], true));
        check(ReturnWindowPolicy::refusalFor($zero, 'Other') === null,
            'and a return on a zero-dated order is permitted rather than refused for ever');
    } catch (\Throwable $e) {
        /*
         * NOT A PASS AND NOT A FAILURE OF THE POLICY. This server refuses the zero date (a
         * NO_ZERO_DATE / NO_ZERO_IN_DATE sql_mode), so the hazard cannot exist on it. Reported
         * rather than skipped silently, because "the check did not run" and "the check passed" are
         * the two readings this project has been bitten by most.
         */
        echo "      NOT MEASURED: this server refused the zero date (sql_mode). " . $e->getMessage() . "\n";
        echo "      The policy's own guard (`str_starts_with('0000-00-00')`) is still asserted by\n";
        echo "      ReturnWindowPolicyTest on SQLite. On a server that ACCEPTS the zero date this\n";
        echo "      section is the only instrument for it.\n";
    }

    // -----------------------------------------------------------------------------------
    // [8] AN UNDELIVERED ORDER HAS NOT STARTED
    // -----------------------------------------------------------------------------------
    echo "\n[8] An undelivered order has not started its window\n";

    $pending = $insertOrder(1005, null, 0);
    $pendingPolicy = ReturnWindowPolicy::forOrder($pending);

    check($pendingPolicy['state'] === ReturnWindowPolicy::STATE_NOT_DELIVERED,
        'a pending order reports `not_delivered`', 'answered ' . $pendingPolicy['state']);
    check($pendingPolicy['open'] === false, 'and is not open');

    // -----------------------------------------------------------------------------------
    // [9] AN ORDER WITH NO SNAPSHOT IS NEVER REFUSED
    // -----------------------------------------------------------------------------------
    echo "\n[9] An order with no recorded policy is never refused (no retrospective denial)\n";

    DB::table(ReturnWindowPolicy::TABLE)->where('order_id', 1001)->delete();
    Carbon::setTestNow('2026-06-01 12:00:00');

    $unrecorded = ReturnWindowPolicy::forOrder(DB::table('orders')->where('id', 1001)->first());

    check($unrecorded['state'] === ReturnWindowPolicy::STATE_NOT_RECORDED,
        'an order whose snapshot is absent reports `policy_not_recorded`',
        'answered ' . $unrecorded['state']);
    check($unrecorded['enforceable'] === false, 'and is not enforceable');
    check(ReturnWindowPolicy::refusalFor(DB::table('orders')->where('id', 1001)->first(), 'Other') === null,
        'and a return on it is permitted three months past its would-be window');
} catch (\Throwable $e) {
    bad('the script ran to completion', get_class($e) . ': ' . $e->getMessage()
        . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Carbon::setTestNow();

    config(['database.default' => $previousDefault]);
    DB::setDefaultConnection($previousDefault);
    Schema::clearResolvedInstances();

    try {
        DB::connection('retwin_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
        echo "\ndropped `{$database}`\n";
    } catch (\Throwable $e) {
        echo "\nWARNING: could not drop `{$database}`: " . $e->getMessage() . "\n";
    }
}

echo str_repeat('=', 86) . "\n";
echo "checks: {$checks}   failed: " . count($failures) . "\n";

if ($failures !== []) {
    echo "\nFAILED:\n";
    foreach ($failures as $f) {
        echo "  - {$f}\n";
    }
    $exit = 1;
}

exit($exit);
