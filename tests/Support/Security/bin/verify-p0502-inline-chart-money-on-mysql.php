#!/usr/bin/env php
<?php

/**
 * P05-02 (1) -- THE TWO CHART HANDLERS THAT HOLD EVERY REMAINING INLINE MONEY ACCUMULATION,
 * DRIVEN ON A REAL MySQL.
 * =================================================================================================
 *
 * WHY THIS IS NOT A FEATURE TEST, AND WHY IT IS THESE TWO HANDLERS AND NOT THE FILE.
 *
 * `P05-02`'s requirement includes "No controller computes money inline". Re-measured with PHP's own
 * tokenizer, every one of `ReportController`'s surviving `+= (float)` accumulations sits inside
 * exactly two methods -- `order_reports_chart()` and `order_reports_chart_data()` -- and both hold
 * MySQL-only date functions, so under SQLite a Feature request to either answers HTTP 500 before
 * any assertion about a figure can be made. That is how 3,400 lines of report code with no
 * `payment_status` predicate survived a suite of thousands of tests. CLAUDE.md §1 is explicit that
 * evidence for a suite-unreachable handler belongs here and never in a test; a
 * conditionally-skipped test would also break the declared outcome set.
 *
 * `order_category_reports()` and `order_brand_reports()` -- the two handlers CLAUDE.md names as
 * suite-reachable -- hold zero MySQL-only constructs AND zero accumulations, so they are not this
 * script's subject. Check 2 asserts that split from the source rather than citing it.
 *
 * WHAT IS CHECKED:
 *
 *   1. the premise: SQLite really lacks `MONTH()`, so this script is not redundant
 *   2. the census that decides the method: with comments stripped and bodies brace-matched, ALL of
 *      the controller's `+= (float)` accumulations are inside these two handlers, and both carry
 *      MySQL-only constructs
 *   3. all four `chart_data` branches of both handlers answer HTTP 200 on MySQL
 *   4. ARITHMETIC: each handler's six summary figures equal an independent recomputation over the
 *      same orders, and equal the sum of the per-day series the same response ships -- so a later
 *      re-point to the metric layer has a value-preserving baseline to be measured against
 *   5. THE MEASURED CONSEQUENCE of having no `payment_status` predicate: an unpaid order, a
 *      cancelled order and a refunded order each contribute in full to the money figures, and the
 *      ledger-sourced `Payments received` tile on the same card disagrees by an exact amount, which
 *      is printed. This is the number the owner's D1/D2 inclusion decision needs; this script
 *      decides nothing about it.
 *   6. tenant isolation: a decoy store's money appears in no figure, no series and nowhere in the
 *      rendered card.
 *
 * WHAT THIS DOES NOT PROVE, stated so it is not cited for more than it shows:
 *   * NOTHING ABOUT `ReportPermission`. It calls `(new ReportController())->{$handler}($request)`
 *     directly, so the controller's constructor middleware never runs. The gate is covered by
 *     `ReportAuthorizationTest`.
 *   * Nothing about the operator-with-no-store limb: the fixture owner is type `admin` with
 *     `current_store` set, so `OperatorStoreSelection::unchosen()` is never true here.
 *   * It does not claim the inline figures are WRONG. They are arithmetically right about what they
 *     measure; what check 5 measures is what they INCLUDE.
 *
 * PRECONDITIONS, stated so a failure is not mistaken for a defect:
 *   - a reachable MySQL/MariaDB with an account that may CREATE and DROP a database;
 *   - credentials from FRESH_MYSQL_{HOST,PORT,SOCKET,USERNAME,PASSWORD}, defaulting to root on
 *     127.0.0.1:3306 with no password and a discovered socket.
 *
 * It creates and DROPS its own throwaway database, refuses any database name that does not say
 * `verify`, and must never be pointed at the development or production server.
 *
 * Exit 0 = every check held. Exit 1 = a check failed. Exit 2 = a precondition was not met.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';

/*
 * THE SESSION DRIVER IS SET BEFORE THE FRAMEWORK BOOTS, for the reason the sibling
 * `verify-ana005-sales-collection-on-mysql.php` records at length: `config/session.php` reads
 * `env('SESSION_DRIVER', 'database')` while the config is loaded, so a `config([...])` call after
 * `bootstrap()` is too late and the default (still sqlite) connection touches the sessions table.
 * These handlers WRITE to the session (`Session::put('order_chart_report', ...)`), so this is not
 * optional here.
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

use App\Http\Controllers\ReportController;
use App\Models\Order;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$database = getenv('FRESH_MYSQL_DATABASE') ?: ('p0502_chartmoney_verify_' . getmypid());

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

config(['database.connections.p0502_bootstrap' => $bootstrap]);
config(['database.connections.p0502_fresh' => $connection]);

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

/** The bidi isolates the figure assemblers wrap amounts in, so values compare as people read them. */
function plain(string $html): string
{
    return str_replace(["\u{2066}", "\u{2069}"], '', $html);
}

/**
 * One `<x-ss.stat>` tile out of a rendered card, BY ITS LABEL and never off the whole document --
 * the sibling script records a test that passed because `1,200.00` in an adjacent tile contains
 * the string `200.00`.
 *
 * @return array{value: string, period: string, hint: string}|null
 */
function tile(string $html, string $label): ?array
{
    preg_match_all(
        '/<span class="ss-stat__label">\s*(.*?)\s*<\/span>\s*'
        . '<span class="ss-stat__value"[^>]*>\s*(.*?)\s*<\/span>\s*'
        . '<span class="ss-stat__period">\s*(.*?)\s*<\/span>'
        . '(?:\s*<p class="ss-stat__hint"[^>]*>\s*(.*?)\s*<\/p>)?/s',
        plain($html),
        $matches,
        PREG_SET_ORDER
    );

    foreach ($matches as $found) {
        $tidy = fn (?string $raw): string => trim(preg_replace('/\s+/', ' ', strip_tags((string) $raw)));

        if ($tidy($found[1]) === $label) {
            return [
                'value' => $tidy($found[2]),
                'period' => $tidy($found[3]),
                'hint' => $tidy($found[4] ?? ''),
            ];
        }
    }

    return null;
}

/** A money string off a tile, as a float: `$1,100.00` -> 1100.0. */
function amount(string $printed): float
{
    return (float) str_replace(',', '', preg_replace('/[^0-9.,\-]/', '', $printed));
}

/** `ReportController`'s source with every comment removed by PHP's own tokenizer. */
function controllerCodeOnly(): string
{
    $source = (string) file_get_contents(base_path('app/Http/Controllers/ReportController.php'));
    $out = '';

    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $out .= is_array($token) ? $token[1] : $token;
    }

    return $out;
}

/**
 * Every method body of the comment-stripped controller, brace-matched.
 *
 * @return array<string, string>
 */
function methodBodies(string $code): array
{
    preg_match_all(
        '/\n\s*(?:public|private|protected)\s+(?:static\s+)?function\s+(\w+)/',
        $code,
        $found,
        PREG_OFFSET_CAPTURE
    );

    $bodies = [];

    foreach ($found[1] as $index => [$name, $_offset]) {
        $open = strpos($code, '{', $found[0][$index][1]);

        if ($open === false) {
            continue;
        }

        $depth = 0;

        for ($position = $open, $length = strlen($code); $position < $length; $position++) {
            if ($code[$position] === '{') {
                $depth++;
            } elseif ($code[$position] === '}') {
                $depth--;

                if ($depth === 0) {
                    $bodies[$name] = substr($code, $open, $position - $open + 1);
                    break;
                }
            }
        }
    }

    return $bodies;
}

try {
    DB::connection('p0502_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('p0502_bootstrap')->statement(
        "CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
} catch (\Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: cannot create a throwaway database -- {$e->getMessage()}\n");
    exit(2);
}

try {
    config(['database.default' => 'p0502_fresh']);
    DB::purge('p0502_fresh');

    echo "P05-02 -- the two chart handlers' inline money, on a real server\n";
    echo "================================================================\n";
    echo 'Server:   ' . DB::connection('p0502_fresh')->selectOne('SELECT VERSION() v')->v . "\n";
    echo "Database: {$database}\n\n";

    echo "Running migrations...\n";
    Artisan::call('migrate', ['--database' => 'p0502_fresh', '--force' => true]);
    echo "  done\n\n";

    // ------------------------------------------------------------------ 1. the premise

    echo "1. Why a real engine still earns this script\n";

    $sqlite = new PDO('sqlite::memory:');
    $monthMissing = false;

    try {
        $sqlite->query("SELECT MONTH('2026-11-30')");
    } catch (\Throwable $e) {
        $monthMissing = str_contains($e->getMessage(), 'no such function');
    }

    /*
     * RESTATED 2026-12-16. This check read *"SQLite has no MONTH(), so both handlers answer 500
     * under the suite"*, and the clause after the comma had been false since the 2026-12-01 dialect
     * rewrite -- which is worse than a stale comment, because the check PASSED the whole time: the
     * fact it measures (SQLite really has no `MONTH()`) is true and independent of the conclusion
     * it drew. The sibling check below was inverted on 2026-12-04 for exactly this and this one was
     * missed, so a reader of a green run was told the suite cannot reach these handlers while
     * `ChartReportsSuiteReachabilityTest` and `OrderChartMoneyCharacterisationTest` were driving
     * them on SQLite.
     *
     * WHAT THE FACT IS STILL EVIDENCE FOR: the dialect difference these handlers were rewritten to
     * escape is real, so an engine-level recomputation of their arithmetic is a DIFFERENT
     * instrument from the Feature pins rather than a duplicate of them. That is this script's
     * standing value, and it does not rest on the handlers being unreachable.
     */
    check('SQLite has no MONTH(), so a real engine measures what the suite cannot', $monthMissing);

    // ------------------------------------------------------------------ 2. the census

    echo "\n2. Whether ReportController accumulates money inline at all\n";

    $code = controllerCodeOnly();
    $bodies = methodBodies($code);

    check(
        'the comment stripper did not empty the file (' . count($bodies) . ' method bodies read)',
        count($bodies) > 20
    );

    $subjects = ['order_reports_chart', 'order_reports_chart_data'];
    $elsewhere = [];
    $inside = 0;

    foreach ($bodies as $name => $body) {
        $accumulations = preg_match_all('/\+=\s*\(float\)/', $body);

        if ($accumulations === 0) {
            continue;
        }

        if (in_array($name, $subjects, true)) {
            $inside += $accumulations;
            continue;
        }

        $elsewhere[$name] = $accumulations;
    }

    /*
     * INVERTED 2026-12-16, on the same ground and with the same precedent as the construct check
     * below. This read *"all N `+= (float)` accumulations in ReportController are inside the two
     * handlers this script drives"* and required `$inside > 0`. `P05-02`(1) closed: the thirty
     * accumulations moved onto `App\Support\Reports\OrderChartMoneySeries`, so zero is now the
     * expected reading and a non-zero one means the clause reopened.
     *
     * THE SCRIPT'S VALUE IS UNCHANGED AND NEVER RESTED ON THIS PREMISE EITHER. What it measures is
     * the ARITHMETIC of six summary figures against an independent recomputation on the real
     * engine, through the same HTTP doors, whatever file the additions live in -- which is exactly
     * why it is the value-preserving baseline the relocation was measured against.
     *
     * MEASURED, AND THE ORDER OF THE TWO RUNS IS THE EVIDENCE. Run on the relocated code with this
     * check STILL POINTING THE OLD WAY, MariaDB 10.11.14 answered **111 checks, 1 failed** -- and
     * the one failure was this premise, every one of the other 110 passing. So the money was
     * re-measured against the real engine by an instrument that had not yet been told the
     * arithmetic had moved, which is a stronger reading than a run of the amended script. The
     * `P05-02` row records the same 111 / 0 at the pre-move head on 2026-12-14.
     */
    check(
        "ReportController holds {$inside} `+= (float)` accumulations -- zero since P05-02(1) moved them to OrderChartMoneySeries",
        $elsewhere === [] && $inside === 0,
        $elsewhere === [] ? '' : 'also in: ' . json_encode($elsewhere)
    );

    foreach ($subjects as $name) {
        $mysqlOnly = 0;

        foreach (['MONTH(', 'YEAR(', 'DATE_FORMAT(', 'DAYNAME(', 'SUBSTRING_INDEX('] as $construct) {
            $mysqlOnly += substr_count($bodies[$name] ?? '', $construct);
        }

        /*
         * INVERTED 2026-12-04 (`GAP-1412`), for the reason recorded against the sibling harnesses:
         * the authorised 2026-12-01 rewrite removed `ReportController`'s MySQL-only constructs, so
         * "carries >0, therefore the suite cannot reach it" became false and this check failed
         * against CORRECT code. Kept and pointed the other way rather than deleted: zero is now
         * expected, and a non-zero reading means an engine-specific construct was reintroduced.
         * THE SCRIPT'S VALUE IS UNCHANGED and never rested on this premise -- what it measures is
         * the ARITHMETIC of six summary figures against an independent recomputation on the real
         * engine, which SQLite cannot answer whatever the handler is written in.
         */
        check(
            "{$name} carries {$mysqlOnly} MySQL-only construct(s) -- zero since the 2026-12-01 rewrite",
            $mysqlOnly === 0
        );
    }

    foreach (['order_category_reports', 'order_brand_reports'] as $reachable) {
        $mysqlOnly = 0;

        foreach (['MONTH(', 'YEAR(', 'DATE_FORMAT(', 'DAYNAME(', 'SUBSTRING_INDEX('] as $construct) {
            $mysqlOnly += substr_count($bodies[$reachable] ?? '', $construct);
        }

        check(
            "{$reachable} carries none, which is why it is NOT this script's subject",
            isset($bodies[$reachable]) && $mysqlOnly === 0,
            isset($bodies[$reachable]) ? "found {$mysqlOnly}" : 'method not found'
        );
    }

    // ------------------------------------------------------------------ fixture

    echo "\n3. Fixture: one tenant under test, one decoy, four payment states\n";

    $owner = new User();
    $owner->name = 'P05-02 owner';
    $owner->email = 'p0502-owner@example.test';
    $owner->password = bcrypt('x');
    $owner->type = 'admin';
    $owner->save();

    foreach ([
        [1, 'Decoy store', 'p0502-decoy', 'p0502-decoy@example.test'],
        [2, 'Store under test', 'p0502-under-test', 'p0502-under-test@example.test'],
    ] as [$id, $name, $slug, $email]) {
        DB::table('stores')->insert([
            'id' => $id, 'name' => $name, 'slug' => $slug, 'email' => $email,
            'theme_id' => 'stylique', 'created_by' => $owner->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('settings')->insert([
            'store_id' => $id, 'name' => 'defult_currancy', 'value' => 'USD',
            'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /* STORE 2 IS THE TENANT UNDER TEST. Store 1 is the id `getCurrentStore()` falls back to and the
       one a careless `forStore(1, ...)` would hard-code, so its figures must never appear. */
    $owner->current_store = 2;
    $owner->save();

    $sequence = 0;

    /**
     * One order, placed on a date, with a ledger row in the state the caller names.
     *
     * `Order::create()` is used so `OrderObserver` writes the `store_order_financials` row this
     * fixture then sets -- the ledger row is not hand-inserted, so the shape it has is the shape the
     * application really writes.
     */
    $order = function (
        int $storeId,
        Carbon $placed,
        float $final,
        float $delivery,
        float $tax,
        float $coupon,
        float $appliedDiscount,
        string $ledgerState,
        float $paidAmount,
        int $units
    ) use (&$sequence): void {
        $sequence++;

        $items = [];

        for ($i = 0; $i < 1; $i++) {
            $items[] = ['qty' => $units, 'name' => 'Item ' . $sequence];
        }

        $created = Order::create([
            'product_order_id' => 'P0502-' . $sequence,
            'product_json' => json_encode($items),
            'product_price' => $final,
            'delivery_price' => $delivery,
            'tax_price' => $tax,
            'coupon_price' => $coupon,
            'final_price' => $final,
            'customer_id' => 0,
            'is_guest' => 1,
            'payment_type' => 'cod',
            'payment_status' => $ledgerState === 'paid' ? 'Paid' : 'Unpaid',
            'delivered_status' => 0,
            'store_id' => $storeId,
            'order_date' => $placed->format('Y-m-d H:i:s'),
        ]);

        $updated = DB::table('store_order_financials')
            ->where('order_id', $created->id)
            ->where('store_id', $storeId)
            ->update([
                'payment_status' => $ledgerState,
                'paid_amount' => $paidAmount,
                'paid_at' => $paidAmount > 0 ? $placed->format('Y-m-d H:i:s') : null,
                'currency_code' => 'USD',
                'product_cost' => 0.0,
                'gross_profit' => $paidAmount,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            throw new RuntimeException(
                "OrderObserver wrote no ledger row for order {$created->id}; the fixture measures nothing"
            );
        }

        /*
         * THE REDEMPTION RECORD, WHICH IS WHERE THE COUPON MONEY COMES FROM AS OF `P04-P2-03`.
         *
         * OWNER RULING: *"Actual server-calculated monetary discounts are authoritative across
         * orders, reports and customer-facing surfaces."* So the `Coupon value applied` tile and the
         * `CouponTotal` series are read through `App\Support\Reports\AppliedCouponDiscountPerOrder`
         * -- `COALESCE(order_coupon_details.applied_discount_amount, coupon_discount_amount)` per
         * order -- instead of summing `orders.coupon_price`, which `P4-F120` measured to be a
         * LINE-LEVEL COMPONENT.
         *
         * WITHOUT THIS ROW THE HARNESS WOULD STILL PASS AND MEASURE NOTHING. An order with no
         * redemption contributes 0.00 to the new basis, so the coupon check would read
         * `0.00 === 0.00` on every branch: green, and blind to a re-point in either direction. Same
         * hazard, and the same remedy, as `OrderReportChartsCurrencyTest::orderOn()`.
         *
         * THE THREE AMOUNTS ARE DELIBERATELY ALL DIFFERENT, so no surface can produce the expected
         * figure off the wrong column by accident: `orders.coupon_price` holds `$coupon`, the legacy
         * `coupon_discount_amount` holds a third value, and only `applied_discount_amount` holds
         * `$appliedDiscount`, the figure the checks below expect.
         */
        if ($appliedDiscount > 0) {
            DB::table('order_coupon_details')->insert([
                'order_id' => $created->id,
                'product_order_id' => $created->product_order_id,
                'coupon_id' => 1,
                'coupon_name' => 'P0502',
                'coupon_code' => 'P0502-' . $sequence,
                'coupon_discount_type' => 'percentage',
                'coupon_discount_number' => 20.0,
                /* The legacy column: a THIRD value, never the expected figure. */
                'coupon_discount_amount' => 7.00,
                'applied_discount_amount' => $appliedDiscount,
                'coupon_final_amount' => 0.0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    };

    /*
     * EVERY ORDER IS PLACED TODAY, so one fixture serves all four `chart_data` branches: today is
     * inside this month, inside the last seven days and inside this year. `last-month` is the one
     * branch that must see NONE of it, which check 4 uses as its own control.
     */
    /*
     * ALWAYS IN THE PAST, AND ALWAYS TODAY.
     *
     * This read `startOfDay()->addHours(9)` -- a FIXED WALL CLOCK -- and `orders.order_date` is a
     * `dateTime`, so every run before 09:00 stamped all five orders in the FUTURE. A handler that
     * clamped its window at `now()` then excluded them, and this script reported a money
     * regression against correct code: 103 checks / 0 failed on 2026-12-04, 103 / 1 on 2026-12-05
     * with `ReportController.php` byte-identical between the two runs. Same hazard class as
     * `verify-ana005-sales-collection-on-mysql`, which CLAUDE.md records for the same reason.
     *
     * One second ago, floored at the start of today: inside every window the four branches use,
     * never ahead of `now()`, and not midnight except in the first second of a day -- so a window
     * whose upper bound is wrongly pinned at midnight is still caught rather than masked.
     */
    $today = Carbon::now()->subSecond();

    if ($today->lt(Carbon::now()->startOfDay())) {
        $today = Carbon::now()->startOfDay();
    }

    /* paid:      500.00, of which 50 delivery and 25 tax, 2 units; coupon_price 10.00 against an
       APPLIED discount of 22.00 -- `P4-F120`'s split, the pair `P04-P2-03` re-pointed the tile on */
    $order(2, $today, 500.00, 50.00, 25.00, 10.00, 22.00, 'paid', 500.00, 2);
    /* unpaid:    200.00 -- money that never arrived */
    $order(2, $today, 200.00, 0.0, 0.0, 0.0, 0.0, 'unpaid', 0.0, 1);
    /* cancelled: 300.00 -- never captured, reversed before any payment */
    $order(2, $today, 300.00, 0.0, 0.0, 0.0, 0.0, 'cancelled', 0.0, 1);
    /* refunded:  100.00 captured and then given back; `paid_amount` is preserved by P4-F124 */
    $order(2, $today, 100.00, 0.0, 0.0, 0.0, 0.0, 'refunded', 100.00, 1);

    /*
     * THE DECOY, in the same window, with amounts no other figure can produce -- and as of
     * `P04-P2-03` it carries a COUPON too, which is the half that is new and load-bearing.
     * `order_coupon_details` has NO `store_id` column (the table is reached through the order it
     * belongs to), so the new basis is tenant-safe only while the ORDER-ID SET it is primed with is
     * narrowed. 4,242.42 can reach a figure by exactly one route: that narrowing failing.
     */
    $order(1, $today, 31337.31, 0.0, 0.0, 100.00, 4242.42, 'paid', 31337.31, 7);

    $expected = [
        'gross' => 1100.00,                      // SUM(final_price)
        'net' => 1100.00 - 50.00 - 25.00,        // SUM(final_price - delivery_price - tax_price)
        'shipping' => 50.00,
        // P04-P2-03: the APPLIED discount, not SUM(coupon_price), which is 10.00 on this fixture
        'coupon' => 22.00,
        'orders' => 4,
        'units' => 5,
        'collected' => 600.00,                   // §2: paid 500 + refunded-but-captured 100
    ];

    echo "   store 2 order value (all four states) : " . number_format($expected['gross'], 2) . "\n";
    echo "   store 2 collected per the ledger      : " . number_format($expected['collected'], 2) . "\n";
    echo "   store 1 (decoy)                       : 31,337.31\n";

    // ------------------------------------------------------------------ 4. the handlers

    $render = function (string $handler, array $query) use ($owner): array {
        Auth::login($owner);

        $request = Request::create('/order-reports-chart', 'GET', $query);
        app()->instance('request', $request);

        $response = (new ReportController())->{$handler}($request);
        $payload = json_decode($response->getContent(), true);

        return [
            'status' => $response->getStatusCode(),
            'payload' => is_array($payload) ? $payload : [],
            'html' => is_array($payload) ? (string) ($payload['html'] ?? '') : '',
        ];
    };

    $branches = ['this-month', 'seven-day', 'year', 'last-month'];

    foreach (['order_reports_chart', 'order_reports_chart_data'] as $handler) {
        echo "\n4. {$handler}\n";

        foreach ($branches as $branch) {
            $answer = $render($handler, ['chart_data' => $branch]);

            check(
                "{$handler} answered HTTP 200 for chart_data={$branch}",
                $answer['status'] === 200,
                "status {$answer['status']}"
            );

            if ($answer['status'] !== 200) {
                continue;
            }

            $series = fn (string $key): array => array_map(
                'floatval',
                array_values((array) ($answer['payload'][$key] ?? []))
            );

            $grossSeries = array_sum($series('GrossSaleTotal'));
            $netSeries = array_sum($series('NetSaleTotal'));
            $shippingSeries = array_sum($series('ShippingTotal'));
            $couponSeries = array_sum($series('CouponTotal'));
            $orderSeries = array_sum($series('TotalOrderCount'));
            $unitSeries = array_sum($series('PurchasedItemTotal'));

            /*
             * `last-month` IS THE CONTROL. Every fixture order is dated today, so the one branch
             * that reads a window containing none of them must report zero on every series -- which
             * is what tells an assertion that found the right numbers apart from one that would find
             * them whatever window it read.
             */
            if ($branch === 'last-month') {
                check(
                    "chart_data=last-month reads a window with none of the fixture in it (control)",
                    $grossSeries === 0.0 && $orderSeries === 0.0,
                    "gross {$grossSeries}, orders {$orderSeries}"
                );

                check(
                    'the decoy tenant is absent from last month too',
                    ! str_contains(plain($answer['html']), '31,337.31')
                        && ! str_contains(plain($answer['html']), '4,242.42')
                );

                check(
                    'chart_data=last-month reports no coupon money either (control)',
                    $couponSeries === 0.0,
                    "coupon series {$couponSeries}"
                );

                continue;
            }

            // ---- the series against an independent recomputation

            check(
                "{$branch}: the per-day gross series sums to SUM(final_price) over the same orders",
                abs($grossSeries - $expected['gross']) < 0.005,
                "series {$grossSeries} vs expected {$expected['gross']}"
            );
            check(
                "{$branch}: the per-day net series sums to SUM(final_price - delivery - tax)",
                abs($netSeries - $expected['net']) < 0.005,
                "series {$netSeries} vs expected {$expected['net']}"
            );
            check(
                "{$branch}: the shipping series sums to SUM(delivery_price)",
                abs($shippingSeries - $expected['shipping']) < 0.005,
                "series {$shippingSeries} vs expected {$expected['shipping']}"
            );
            /*
             * `P04-P2-03`. THE BASIS THIS NAMES IS THE POINT OF THE CHECK. It read
             * "sums to SUM(coupon_price)" until the owner ruled that the server-calculated monetary
             * discount is authoritative; the series now sums
             * `COALESCE(applied_discount_amount, coupon_discount_amount)` per order, which is
             * 22.00 here against 10.00 for the old basis and 7.00 for the legacy column -- so this
             * single assertion separates all three.
             */
            check(
                "{$branch}: the coupon series sums to the APPLIED discount per order_coupon_details"
                . ' (not SUM(coupon_price), which is 10.00 on this fixture)',
                abs($couponSeries - $expected['coupon']) < 0.005,
                "series {$couponSeries} vs expected {$expected['coupon']}"
            );
            check(
                "{$branch}: the order-count series sums to the order count",
                (int) $orderSeries === $expected['orders'],
                "series {$orderSeries} vs expected {$expected['orders']}"
            );
            check(
                "{$branch}: the purchased-item series sums to the units in product_json",
                (int) $unitSeries === $expected['units'],
                "series {$unitSeries} vs expected {$expected['units']}"
            );

            // ---- the screen against the series it was handed

            $grossTile = tile($answer['html'], 'Order value, including shipping and tax');
            $netTile = tile($answer['html'], 'Order value');

            if ($grossTile === null || $netTile === null) {
                check("{$branch}: the card rendered both order-value tiles", false, 'a tile is missing');
            } else {
                check("{$branch}: the card rendered both order-value tiles", true);
                check(
                    "{$branch}: the gross TILE agrees with the gross SERIES in the same response",
                    abs(amount($grossTile['value']) - $grossSeries) < 0.005,
                    "tile '{$grossTile['value']}' vs series {$grossSeries}"
                );
                check(
                    "{$branch}: the net TILE agrees with the net SERIES in the same response",
                    abs(amount($netTile['value']) - $netSeries) < 0.005,
                    "tile '{$netTile['value']}' vs series {$netSeries}"
                );
            }

            // ---- what the figure INCLUDES, measured rather than inferred

            $payments = tile($answer['html'], 'Payments received');

            if ($payments === null) {
                check("{$branch}: the card rendered the ledger's Payments received tile", false, 'no tile');
            } else {
                check("{$branch}: the card rendered the ledger's Payments received tile", true);
                check(
                    "{$branch}: the ledger tile is the COLLECTED amount (" . number_format($expected['collected'], 2) . ')',
                    abs(amount($payments['value']) - $expected['collected']) < 0.005,
                    "got '{$payments['value']}'"
                );

                $overstatement = $grossSeries - amount($payments['value']);

                check(
                    "{$branch}: the money figures exceed collected payments by exactly "
                    . number_format($overstatement, 2)
                    . ' -- the unpaid and cancelled orders, which no predicate in these handlers excludes',
                    abs($overstatement - 500.00) < 0.005,
                    "difference {$overstatement}"
                );
            }

            // ---- tenancy

            check(
                "{$branch}: the decoy tenant's 31,337.31 is in no figure, no series and nowhere on the card",
                ! str_contains(plain($answer['html']), '31,337.31')
                    && abs($grossSeries - $expected['gross']) < 0.005,
                "gross {$grossSeries}"
            );
            check(
                "{$branch}: the decoy tenant's 7 units are not in the purchased-item series",
                (int) $unitSeries === $expected['units'],
                "series {$unitSeries}"
            );
            /*
             * `P04-P2-03`. THE NEW BASIS READS A TABLE WITH NO `store_id`, so this is the check that
             * the order-id narrowing holds. The decoy's applied discount is 4,242.42 and its
             * `coupon_price` is 100.00: a leak through the new basis moves the series to 4,264.42,
             * a leak through the old one to 122.00, and neither is 22.00.
             */
            check(
                "{$branch}: the decoy tenant's coupon money is in no coupon figure and nowhere on the card",
                abs($couponSeries - $expected['coupon']) < 0.005
                    && ! str_contains(plain($answer['html']), '4,242.42'),
                "coupon series {$couponSeries} vs expected {$expected['coupon']}"
            );
        }
    }

    echo "\nWHAT THIS MEASURED, FOR THE RECORD AND NOT AS A DECISION:\n";
    echo "  the two handlers' money figures are arithmetically consistent with their own series and\n";
    echo "  with the orders table, and they include every order whatever its payment state. On this\n";
    echo "  fixture they exceed the ledger's collected figure by 500.00 of 1,100.00. Which of those\n";
    echo "  two a report SHOULD show is owner decision D1/D2; this script states the gap, in units.\n";
} catch (\Throwable $e) {
    $failures++;
    echo "\n  FAIL  the script threw: " . get_class($e) . ' -- ' . $e->getMessage() . "\n";
    echo '        ' . $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
    try {
        DB::connection('p0502_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
        echo "\nthrowaway database dropped\n";
    } catch (\Throwable $e) {
        echo "\nWARNING: could not drop {$database} -- {$e->getMessage()}\n";
    }
}

echo "\n{$checks} checks, {$failures} failed\n";

exit($failures > 0 ? 1 : 0);
