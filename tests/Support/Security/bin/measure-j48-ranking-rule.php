#!/usr/bin/env php
<?php

/**
 * WHAT THE OPERATOR'S TWO RANKING CARDS ANSWER UNDER THE RULE `J48` APPROVED.
 * =================================================================================================
 *
 * **OWNER DECISION, 2026-11-29 — `J48`, "Approve Mirror F257":** exclude cancelled orders while
 * retaining valid orders regardless of payment status; apply the equivalent rule to `Popular Plan`
 * without inventing subscription states; disclose excluded orphan records clearly.
 *
 * `measure-popular-coupon-ranking-rules.php` beside this one compares the four CANDIDATE rules and
 * is the evidence for the ruling. This script measures only the rule that SHIPPED, and it exists
 * because that one needs evidence of a different shape:
 *
 *   - it drives `App\Support\Operator\OperatorPlanRankings` and `App\Models\Plan::most_purchese_plan()`
 *     THEMSELVES, over the `J48` fixture, so the numbers printed are the screen's numbers;
 *   - it prints the ORPHAN COUNT the screen now discloses beside the ranking, because a ranking
 *     measured without it cannot say whether the disclosed figure is right;
 *   - and it runs the SQLite half **even when no MySQL server is reachable**, which the older script
 *     cannot: that one `fatal()`s on the precondition, so in a container without a database server
 *     it measures nothing at all. A measurement that is unavailable in the environment the work is
 *     done in is a measurement nobody takes.
 *
 * PRECONDITIONS, STATED SO A SKIP IS NEVER MISTAKEN FOR A PASS:
 *
 *   - SQLite is always measured, in `:memory:`, touching no file. **This half is mandatory**: if it
 *     cannot run, the script fails.
 *   - MySQL/MariaDB is measured only if a server answers on `127.0.0.1:3306` with an account that
 *     may CREATE and DROP a database. Credentials come from `SS_PROBE_USER` / `SS_PROBE_PASS`,
 *     defaulting to `ssprobe`/`ssprobe` — NOT root, whose MariaDB authentication is over the unix
 *     socket, which PDO over TCP cannot use. The connection is opened at `utf8mb4_unicode_ci`, the
 *     collation `config/database.php` declares for production, and that is asserted before anything
 *     is measured: a probe on a different collation says nothing about production.
 *   - **When no server answers, the MySQL half is reported as NOT MEASURED, by name, and the exit
 *     status still reflects only the checks that ran.** The output says which engines were covered,
 *     so a reader cannot take a green run as a cross-engine result when it was not one.
 *
 * Usage:  php tests/Support/Security/bin/measure-j48-ranking-rule.php
 * Exit:   0 = every check that ran passed. 1 = a check failed, or SQLite could not be measured.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Plan;
use App\Models\PlanOrder;
use App\Models\PlanUserCoupon;
use App\Support\Operator\OperatorPlanRankings;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$failures = [];
$checks = 0;
$enginesMeasured = [];

function check(string $what, bool $ok, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "  ok    {$what}\n";

        return;
    }
    echo "  FAIL  {$what}" . ($detail === '' ? '' : " -- {$detail}") . "\n";
    $failures[] = $what;
}

/*
 * THE `J48` FIXTURE, THE SAME ONE THE OWNER DECISION WAS MEASURED ON. Five coupons, 30 redemptions,
 * two plans. Spellings are the ones the application really writes, capitalisations included, so the
 * claim "payment status does not change the answer" is exercised rather than asserted.
 *
 * @var array<string, array{paid: array<string, int>, unpaid: array<string, int>, orphan: int}>
 */
$fixture = [
    'LAUNCH20' => ['paid' => ['success' => 3], 'unpaid' => ['pending' => 5, 'failed' => 4], 'orphan' => 0],
    'LOYAL10' => ['paid' => ['succeeded' => 5], 'unpaid' => [], 'orphan' => 0],
    'BANKWIRE' => ['paid' => ['Approved' => 4], 'unpaid' => [], 'orphan' => 0],
    'MIXEDCASE' => ['paid' => ['Succeeded' => 2], 'unpaid' => [], 'orphan' => 0],
    'GHOST5' => ['paid' => [], 'unpaid' => [], 'orphan' => 7],
];

/*
 * TWO PLANS, so `Popular Plan` is measurable on the same fixture: the plan that carries LAUNCH20's
 * twelve purchases against the plan that carries the eleven paid ones. Under `J48` the first wins,
 * although nine of its twelve were never paid; under the overruled rule it would have lost 3 to 11.
 */
$plans = ['UNPAID-HEAVY' => 1, 'PAID-ONLY' => 2];

/** Build the four tables and the fixture on whichever connection is named. */
$build = function (string $connection) use ($fixture, $plans): void {
    $schema = Schema::connection($connection);

    foreach (['plan_user_coupons', 'plan_orders', 'plan_coupons', 'plans'] as $table) {
        $schema->dropIfExists($table);
    }

    /*
     * THE COLUMNS ARE THE MIGRATIONS', not a convenient subset -- `plan_user_coupons`.`order` is a
     * NOT NULL STRING with no foreign key to `plan_orders`, which is the whole reason an orphan row
     * can exist, and `plan_orders.order_id` is a UNIQUE string. The `users` foreign keys the two
     * migrations declare are omitted because no `users` table is created here and nothing measured
     * involves one. `plans.is_disable` is included although nothing filters on it, so the section
     * of PHASE-05-METRIC-DEFINITIONS.md that says so is checkable here.
     */
    $schema->create('plans', function ($table) {
        $table->id();
        $table->string('name');
        $table->integer('is_disable')->default(1);
        $table->timestamps();
    });

    $schema->create('plan_coupons', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('code');
        $table->integer('is_active')->default(1);
        $table->timestamps();
    });

    $schema->create('plan_orders', function ($table) {
        $table->id();
        $table->string('order_id', 100)->unique();
        $table->string('plan_name', 100);
        $table->integer('plan_id');
        $table->float('price')->nullable();
        $table->string('price_currency', 10);
        $table->string('txn_id', 100);
        $table->string('payment_status', 100);
        $table->integer('is_refund')->default(0);
        $table->unsignedBigInteger('user_id')->default(0);
        $table->timestamps();
    });

    $schema->create('plan_user_coupons', function ($table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->unsignedBigInteger('coupon_id');
        $table->string('order');
        $table->timestamps();
    });

    $now = date('Y-m-d H:i:s');

    foreach ($plans as $planName => $planId) {
        DB::connection($connection)->table('plans')->insert([
            'id' => $planId, 'name' => $planName, 'is_disable' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    $orderSeq = 0;

    foreach ($fixture as $name => $coupon) {
        $couponId = DB::connection($connection)->table('plan_coupons')->insertGetId([
            'name' => $name, 'code' => substr($name, 0, 6), 'is_active' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        /* LAUNCH20's purchases go on the unpaid-heavy plan; everything else on the paid-only one.
           That is what makes one fixture answer both cards. */
        $planId = $name === 'LAUNCH20' ? $plans['UNPAID-HEAVY'] : $plans['PAID-ONLY'];

        $write = function (string $status, int $times) use (
            &$orderSeq, $connection, $couponId, $planId, $now
        ): void {
            for ($i = 0; $i < $times; $i++) {
                $orderId = 'PO-' . str_pad((string) ++$orderSeq, 5, '0', STR_PAD_LEFT);

                DB::connection($connection)->table('plan_orders')->insert([
                    'order_id' => $orderId, 'plan_name' => 'P' . $planId, 'plan_id' => $planId,
                    'price' => 49, 'price_currency' => 'USD', 'txn_id' => 'TX-' . $orderId,
                    'payment_status' => $status, 'is_refund' => 0, 'user_id' => 1,
                    'created_at' => $now, 'updated_at' => $now,
                ]);

                DB::connection($connection)->table('plan_user_coupons')->insert([
                    'user_id' => 1, 'coupon_id' => $couponId, 'order' => $orderId,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        };

        foreach ($coupon['paid'] as $status => $times) {
            $write($status, $times);
        }
        foreach ($coupon['unpaid'] as $status => $times) {
            $write($status, $times);
        }

        for ($i = 0; $i < $coupon['orphan']; $i++) {
            DB::connection($connection)->table('plan_user_coupons')->insert([
                'user_id' => 1, 'coupon_id' => $couponId,
                'order' => 'NO-SUCH-ORDER-' . $couponId . '-' . $i,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
};

/**
 * THE SHIPPED CODE, on whichever connection is named.
 *
 * The models resolve the DEFAULT connection, which is why it is set here rather than passed down --
 * and why the caches are flushed first: the two engines hold different rows under the same tag.
 *
 * @return array{coupons: array<string, int>, popular_coupon: string, popular_plan: string, orphans: int}
 */
$measure = function (string $connection): array {
    Config::set('database.default', $connection);

    foreach ([new PlanUserCoupon, new PlanOrder, new Plan] as $model) {
        $model->flushCache();
    }

    $names = DB::connection($connection)->table('plan_coupons')->pluck('name', 'id')->all();

    $coupons = [];
    foreach (OperatorPlanRankings::rankedCouponRedemptions() as $couponId => $redemptions) {
        $coupons[(string) ($names[$couponId] ?? '?')] = $redemptions;
    }

    return [
        'coupons' => $coupons,
        'popular_coupon' => OperatorPlanRankings::popularCoupon(),
        /* Through the model method the controller really calls, not through the support class, so a
           delegation that stopped delegating would show up here. */
        'popular_plan' => Plan::most_purchese_plan(),
        'orphans' => OperatorPlanRankings::orphanedRedemptionCount(),
    ];
};

$report = function (string $engine, array $m): void {
    echo "\n  {$engine}\n";
    echo '  ' . str_repeat('-', 76) . "\n";
    $parts = [];
    foreach ($m['coupons'] as $name => $count) {
        $parts[] = "{$name}={$count}";
    }
    printf("  %-28s %s\n", 'coupon ranking', $parts === [] ? '(nothing ranks)' : implode('  ', $parts));
    printf("  %-28s %s\n", 'Popular Coupon', $m['popular_coupon'] === '' ? '(none)' : $m['popular_coupon']);
    printf("  %-28s %s\n", 'Popular Plan', $m['popular_plan'] === '' ? '(none)' : $m['popular_plan']);
    printf("  %-28s %d\n", 'orphans, disclosed', $m['orphans']);
};

/** What `J48` requires of the answer, asserted the same way on every engine measured. */
$assertTheRule = function (string $engine, array $m) use (&$enginesMeasured): void {
    $enginesMeasured[] = $engine;

    check("[{$engine}] the fixture is the J48 one: 30 redemptions, 7 of them orphan",
        array_sum($m['coupons']) + $m['orphans'] === 30 && $m['orphans'] === 7,
        'ranked=' . array_sum($m['coupons']) . ' orphans=' . $m['orphans']);

    check("[{$engine}] PAYMENT STATUS DOES NOT NARROW THE RANKING: LAUNCH20 counts all 12",
        ($m['coupons']['LAUNCH20'] ?? null) === 12,
        'got ' . json_encode($m['coupons']['LAUNCH20'] ?? null)
        . ' -- the overruled rule gave it 3, because 9 of its 12 were never paid');

    check("[{$engine}] so the card names LAUNCH20 and not the all-paid LOYAL10",
        $m['popular_coupon'] === 'LAUNCH20', "got '{$m['popular_coupon']}'");

    check("[{$engine}] the whole ranking is the approved order, not just its head",
        $m['coupons'] === ['LAUNCH20' => 12, 'LOYAL10' => 5, 'BANKWIRE' => 4, 'MIXEDCASE' => 2],
        json_encode($m['coupons']));

    check("[{$engine}] the capitalised spellings are counted, so no collation decides anything",
        ($m['coupons']['BANKWIRE'] ?? null) === 4 && ($m['coupons']['MIXEDCASE'] ?? null) === 2,
        'Approved=' . json_encode($m['coupons']['BANKWIRE'] ?? null)
        . ' Succeeded=' . json_encode($m['coupons']['MIXEDCASE'] ?? null));

    check("[{$engine}] GHOST5's 7 orphan rows are EXCLUDED from the ranking",
        ! array_key_exists('GHOST5', $m['coupons']));

    check("[{$engine}] and DISCLOSED as a count of exactly 7, not dropped silently",
        $m['orphans'] === 7, 'got ' . $m['orphans']);

    check("[{$engine}] Popular Plan keeps the unpaid-heavy plan, 12 purchases against 11",
        $m['popular_plan'] === 'UNPAID-HEAVY',
        "got '{$m['popular_plan']}' -- the overruled rule gave this plan 3 and the other 11");
};

// ----------------------------------------------------------------------------------------------
//  SQLite :memory: -- the engine the suite runs on. MANDATORY.
// ----------------------------------------------------------------------------------------------

Config::set('cache.default', 'array');
$originalDefault = config('database.default');

Config::set('database.connections.j48_sqlite', [
    'driver' => 'sqlite',
    'database' => ':memory:',
    'prefix' => '',
    'foreign_key_constraints' => true,
]);

echo "\nSQLITE :memory: (the suite engine)\n";
$build('j48_sqlite');
$sqlite = $measure('j48_sqlite');
$report('SQLite :memory:', $sqlite);
echo "\n";
$assertTheRule('SQLite', $sqlite);

// ----------------------------------------------------------------------------------------------
//  MySQL / MariaDB -- production's engine. MEASURED ONLY IF A SERVER ANSWERS.
// ----------------------------------------------------------------------------------------------

$database = 'ss_probe_j48_' . bin2hex(random_bytes(4));
/*
 * A SOCKET IS NOW ACCEPTED, AND WITHOUT IT THIS SCRIPT COULD NOT MEASURE ANYTHING IN A CONTAINER
 * THAT HAS A PERFECTLY GOOD SERVER. The docblock above explains why these probes use a TCP
 * `ssprobe` account rather than root: MariaDB's root authenticates over the unix socket, which
 * PDO over 127.0.0.1 cannot satisfy. That reasoning is right and the conclusion was wrong -- the
 * answer is to PASS THE SOCKET, not to require a second account that nothing in this repository
 * creates. Measured 2026-12-01: with no `ssprobe` user this script printed its PRECONDITION NOT
 * MET banner on a running 10.11.14-MariaDB; with SS_PROBE_SOCKET it measures.
 *
 * `SS_PROBE_SOCKET` (or `DB_SOCKET`) switches to the socket and defaults the account to root with
 * an empty password, which is what socket authentication means. `SS_PROBE_USER`/`SS_PROBE_PASS`
 * still override, and with no socket the old TCP `ssprobe` default is untouched.
 */
$ssProbeSocket = getenv('SS_PROBE_SOCKET') ?: (getenv('DB_SOCKET') ?: '');
$user = getenv('SS_PROBE_USER') ?: ($ssProbeSocket !== '' ? 'root' : 'ssprobe');
$pass = getenv('SS_PROBE_PASS') !== false ? getenv('SS_PROBE_PASS') : ($ssProbeSocket !== '' ? '' : 'ssprobe');

Config::set('database.connections.j48_mysql', [
    'driver' => 'mysql',
    'host' => '127.0.0.1',
    'port' => 3306,
    'database' => null,
    'unix_socket' => $ssProbeSocket,
    'username' => $user,
    'password' => $pass,
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => true,
    'engine' => null,
]);

$mysqlReachable = true;
$why = '';

try {
    DB::connection('j48_mysql')->statement(
        "CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
} catch (\Throwable $e) {
    $mysqlReachable = false;
    $why = $e->getMessage();
}

if ($mysqlReachable) {
    Config::set('database.connections.j48_mysql.database', $database);
    DB::purge('j48_mysql');

    try {
        echo "\nMYSQL / MARIADB\n";

        $collation = (string) DB::connection('j48_mysql')->selectOne('SELECT @@collation_database AS c')->c;
        check('the probe database carries the collation config/database.php declares for production',
            $collation === 'utf8mb4_unicode_ci', "got {$collation}");

        $build('j48_mysql');
        $mysql = $measure('j48_mysql');
        $report('MariaDB/MySQL, utf8mb4_unicode_ci', $mysql);
        echo "\n";
        $assertTheRule('MySQL', $mysql);

        check('THE TWO ENGINES AGREE ON EVERY NUMBER, which is the point of measuring both',
            $mysql['coupons'] === $sqlite['coupons']
            && $mysql['popular_coupon'] === $sqlite['popular_coupon']
            && $mysql['popular_plan'] === $sqlite['popular_plan']
            && $mysql['orphans'] === $sqlite['orphans'],
            'mysql=' . json_encode($mysql) . ' sqlite=' . json_encode($sqlite));
    } finally {
        Config::set('database.default', $originalDefault);
        try {
            Config::set('database.connections.j48_mysql.database', null);
            DB::purge('j48_mysql');
            DB::connection('j48_mysql')->statement("DROP DATABASE IF EXISTS `{$database}`");
        } catch (\Throwable $e) {
            echo "  (could not drop {$database}: {$e->getMessage()})\n";
        }
    }
} else {
    Config::set('database.default', $originalDefault);
    echo "\nMYSQL / MARIADB -- NOT MEASURED\n";
    echo "  No MySQL-family server answered on 127.0.0.1:3306 as '{$user}'.\n";
    echo "  Reason: " . trim(explode("\n", $why)[0]) . "\n";
    echo "  THIS IS A SKIP AND NOT A PASS. Production is MySQL and SQLite's affinity and\n";
    echo "  collation have hidden real defects in this repository, so a run that covers only\n";
    echo "  SQLite is partial evidence. Re-run where a server is reachable.\n";
}

echo "\n" . str_repeat('=', 80) . "\n";
echo 'ENGINES MEASURED: ' . (($enginesMeasured === []) ? 'none' : implode(', ', $enginesMeasured)) . "\n";
printf("%d check(s), %d failed\n", $checks, count($failures));

if ($failures !== []) {
    echo "\nFAILED:\n  - " . implode("\n  - ", $failures) . "\n";
    exit(1);
}

exit(0);
