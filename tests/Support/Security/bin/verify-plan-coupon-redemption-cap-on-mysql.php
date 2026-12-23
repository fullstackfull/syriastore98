#!/usr/bin/env php
<?php

/**
 * GAP-446 RESIDUAL — THE PLAN-COUPON CAP, RACED ON A REAL ENGINE, WITH EVERY BROKEN SHAPE KEPT.
 * =================================================================================================
 *
 * `plan_coupons.limit` is enforced by counting `plan_user_coupons` rows. Fifty-one controllers do it
 * as `if ($coupons->limit == $usedCoupun)` with a plain, unlocked count, and
 * `GuardsPlanActivation::recordPlanCouponRedemption()` decided its deactivation and its
 * over-redemption warning the same way. This script measures what each discipline actually writes
 * when eight buyers arrive at once.
 *
 * WHY A SCRIPT AND NOT A TEST, and this one is not arguable: `lockForUpdate()` compiles to
 * **nothing** on SQLite, which is single-writer, so no Feature test in this repository can tell a
 * correct guard from a broken one here. A green suite is not evidence about this question in either
 * direction.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * SEVEN SHAPES, FIVE OF THEM WRONG, AND ALL FIVE KEPT AS PERMANENT CONTROLS. The value of this
 * harness is that it tells them apart, and three of the five are shapes a careful reader arrives at
 * ON PURPOSE:
 *
 *   [B] NO GUARD AT ALL — the floor. Measured 8 of a cap of 1.
 *   [C] THE SHIPPED SHAPE — a plain count, then the decision, no transaction. Measured 8 of 1.
 *   [D] THE SHAPE `CLAUDE.md` RECORDS AS WORSE THAN NO LOCK — something read plainly, THEN
 *       `lockForUpdate()` on the parent `plan_coupons` row, then a plain count. Measured 7-8 of 1,
 *       deterministically. **AND THE MEASUREMENT SHARPENS THE RULE IT CAME FROM:** the hazard is
 *       not "lock the parent". It is **a plain count behind a PINNED SNAPSHOT** — under REPEATABLE
 *       READ the snapshot is pinned at the transaction's first CONSISTENT read, so that earlier
 *       plain read is the trigger, and [E] is the same shape without it.
 *   [E] THE SAME LOCK WITH NOTHING READ BEFORE IT — parent lock as the transaction's first
 *       statement, then a plain count. Measured exactly 1 of 1, three passes. So "put the lock
 *       first" IS a fix here, which is the opposite of what [D] alone would teach, and it is kept
 *       because it is one statement away from [D] and nothing in the code says which you have.
 *   [F] THE LOCK ON THE COUNTS, WITH THE CLAIM WRITTEN AFTER THE COMMIT — a locking count whose
 *       transaction writes nothing. Measured 8 of 1: a lock that protects no write changes nothing
 *       a concurrent reader can see.
 *   [G] THE LOCK ON THE COUNTS ALONE, CLAIM INSIDE — the right arithmetic (1 of 1) and
 *       **INTERMITTENTLY FATAL**: one pass in three lost SEVEN of eight children to
 *       `SQLSTATE[40001] 1213 Deadlock found`, because a gap-locking count and a sibling's
 *       insert-intention lock in that gap conflict. A shape that is arithmetically correct and
 *       kills three quarters of the requests is the most dangerous of the five, because its figure
 *       passes every assertion anybody thinks to write.
 *   [H] THE SHAPE THIS PRODUCT USES — parent lock FIRST, then the locking count, then the insert,
 *       in one transaction. Measured 1 of 1 with all eight children through and every one of them
 *       observing a different count (0,1,…,7), on every pass.
 *   [I] THE REAL METHOD — `GuardsPlanActivation::recordPlanCouponRedemption()`, driven in eight
 *       simultaneous processes through the application's own code.
 *
 * THE FIGURE EACH SHAPE IS JUDGED ON IS NOT THE ROW COUNT. A redemption row records a payment that
 * already happened, so [I] writes eight rows by design and should. What the cap decides is how many
 * buyers were told they were WITHIN it — `observed < limit` — which is the number who would be
 * given the discount at an initiator, and the number of over-redemptions the recorder can report.
 * For a coupon capped at 1 the correct answer is 1 grant and 7 reported over-redemptions.
 *
 * WHAT [I] ESTABLISHED, and it is the opposite of the expected defect: the rows were never lost.
 * The unlocked count lost the only STATEMENT that an over-redemption had happened — all eight
 * writers read `alreadyUsed = 0`, so `0 >= 1` was false for every one of them and the warning fired
 * ZERO times on exactly the concurrency that produces the defect. The audit line went missing in
 * precisely the case it exists for.
 *
 * A NOTE ON READING A PASS HERE. [G] is why a single figure is not evidence: it reports the correct
 * grant count while losing most of the traffic, so every shape below also asserts HOW MANY CHILDREN
 * RAN, and [H] asserts that the eight observed counts are the eight distinct integers. A shape that
 * serialises by killing requests cannot satisfy that.
 *
 * HOW TO RUN. Any throwaway MySQL/MariaDB you control; it creates and drops its own database:
 *
 *   apt-get update && apt-get install -y mariadb-server && service mariadb start
 *   FRESH_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   php tests/Support/Security/bin/verify-plan-coupon-redemption-cap-on-mysql.php
 *
 * MariaDB's root authenticates over the unix socket, so PDO over 127.0.0.1 answers "Access denied"
 * and reads like a credentials problem when it is not. NEVER POINT IT AT A DEVELOPMENT OR
 * PRODUCTION SERVER: it issues CREATE DATABASE and DROP DATABASE and refuses a database name that
 * does not say it is throwaway.
 *
 * Exit code 0 means every assertion held.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\PlanCoupon;
use App\Models\PlanUserCoupon;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** The number of simultaneous buyers, and the coupon's cap. */
const BUYERS = 8;
const CAP = 1;

if (! function_exists('pcntl_fork')) {
    fwrite(STDERR, "PRECONDITION NOT MET: the pcntl extension is absent, so this script cannot create\n");
    fwrite(STDERR, "genuinely simultaneous processes. That is the one thing it exists to do, and a\n");
    fwrite(STDERR, "same-process approximation would be the SQLite test again with a MySQL connection\n");
    fwrite(STDERR, "string. Install php-pcntl (CLI only) and re-run.\n");
    exit(2);
}

$database = getenv('FRESH_MYSQL_DATABASE') ?: 'plan_coupon_cap_verify';

if (! preg_match('/(fresh|verify)/i', $database)) {
    fwrite(STDERR, "Refusing to run against a database whose name says nothing about being throwaway: {$database}\n");
    exit(2);
}

/*
 * AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST. Laravel's `MySqlConnector::hasSocket()`
 * is `isset && ! empty`, and `getDsn()` then ignores `host` and `port` ENTIRELY -- so without this
 * guard a named remote host would be silently ignored on a box with a local socket and the run
 * would report a measurement of the local server.
 */
$socket = getenv('FRESH_MYSQL_SOCKET');
$hostWasNamed = getenv('FRESH_MYSQL_HOST') !== false && getenv('FRESH_MYSQL_HOST') !== '';

if ($socket === false && ! $hostWasNamed) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock', '/var/lib/mysql/mysql.sock'] as $candidate) {
        if (file_exists($candidate)) {
            $socket = $candidate;
            echo "using the unix socket at {$candidate} (set FRESH_MYSQL_SOCKET='' to force TCP)\n";
            break;
        }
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
    'strict' => true,
];

$bootstrap = $connection;
$bootstrap['database'] = null;

config(['database.connections.cap_bootstrap' => $bootstrap]);
config(['database.connections.cap_verify' => $connection]);

/* [G] drives the application's own models, which use the DEFAULT connection. */
config(['database.default' => 'cap_verify']);

/* `array`, for the reason every sibling script records: PlanCoupon is Cachable and the configured
   store is `database`, which resolves against the connection the models are now on -- so a model
   read dies on a missing `cache` table after the SQL assertions have already passed. */
config(['cache.default' => 'array']);

$logPath = sys_get_temp_dir() . '/plan-coupon-cap-' . getmypid() . '.log';
config([
    'logging.default' => 'cap_single',
    'logging.channels.cap_single' => ['driver' => 'single', 'path' => $logPath, 'level' => 'debug'],
]);

$checks = 0;
$failures = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "  ok    {$what}\n";
    } else {
        $failures++;
        echo "  FAIL  {$what}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
    }
}

echo "GAP-446 residual -- the plan-coupon cap under " . BUYERS . " simultaneous buyers, cap of " . CAP . "\n";
echo str_repeat('-', 94) . "\n";

try {
    DB::connection('cap_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('cap_bootstrap')->statement("CREATE DATABASE `{$database}`");
} catch (Throwable $theServerIsUnreachable) {
    fwrite(STDERR, "Could not create the throwaway database: {$theServerIsUnreachable->getMessage()}\n");
    fwrite(STDERR, "If this says \"Access denied for user 'root'\", pass FRESH_MYSQL_SOCKET -- see the header.\n");
    exit(2);
}

try {
    $db = DB::connection('cap_verify');

    echo "server: " . $db->selectOne('select version() as v')->v . "\n\n";

    /* The two tables, shaped after the real migrations. The INDEX on `coupon_id` is what the real
       schema gets from its FOREIGN KEY, and it is load-bearing here: a locking read over an
       unindexed column locks every row it EXAMINES, which `CLAUDE.md` records measured as the whole
       of a sibling table. */
    $db->statement('CREATE TABLE plan_coupons (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(255) NULL,
        code VARCHAR(255) NOT NULL,
        discount DOUBLE NOT NULL DEFAULT 0,
        `limit` VARCHAR(255) NOT NULL DEFAULT "0",
        is_active TINYINT NOT NULL DEFAULT 1,
        created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $db->statement('CREATE TABLE plan_user_coupons (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        coupon_id BIGINT UNSIGNED NOT NULL,
        `order` VARCHAR(255) NOT NULL,
        created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL,
        INDEX plan_user_coupons_coupon_id_index (coupon_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    // ───────────────────────────────────────────────────────────────────────── [A] the premises
    echo "[A] THE PREMISES -- without these, every figure below is about something else\n";

    foreach (['plan_coupons', 'plan_user_coupons'] as $table) {
        check(
            "{$table} is InnoDB, so it has row locks and MVCC at all",
            strtolower($db->selectOne(
                'SELECT ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [$database, $table]
            )->e) === 'innodb'
        );
    }

    $isolation = $db->selectOne('select @@tx_isolation as i')->i;
    check(
        'the isolation level is REPEATABLE READ, which is the whole reason [D] is worse than [B]',
        str_replace('-', ' ', strtoupper((string) $isolation)) === 'REPEATABLE READ',
        'read ' . var_export($isolation, true) . ' -- on READ COMMITTED the [D] measurement below '
        . 'does not apply and this harness is measuring a different engine'
    );

    check(
        'the redemption table has an index on coupon_id, so a locking read there is bounded to one '
        . "coupon's rows",
        $db->selectOne(
            'SELECT COUNT(*) AS c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? '
            . 'AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$database, 'plan_user_coupons', 'coupon_id']
        )->c > 0
    );

    $resetCoupon = function () use ($db): int {
        $db->table('plan_user_coupons')->delete();
        $db->table('plan_coupons')->delete();
        $db->table('plan_coupons')->insert([
            'name' => 'cap verification', 'code' => 'CAPRACE', 'discount' => 100,
            'limit' => (string) CAP, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return (int) $db->table('plan_coupons')->where('code', 'CAPRACE')->value('id');
    };

    $barrierDir = sys_get_temp_dir() . '/plan-coupon-cap-' . getmypid();

    /**
     * Fork BUYERS children. Each connects AFTER the fork, parks on a file barrier, and is released
     * together with its siblings. A file barrier rather than a database one: queueing the children
     * on the engine they are about to race would make the barrier contend for the thing being
     * measured.
     *
     * @return string[] each child's reported outcome
     */
    $race = function (callable $work) use ($barrierDir): array {
        @mkdir($barrierDir, 0700, true);
        array_map('unlink', glob($barrierDir . '/*') ?: []);

        $pids = [];

        for ($i = 0; $i < BUYERS; $i++) {
            $pid = pcntl_fork();

            if ($pid === -1) {
                fwrite(STDERR, "pcntl_fork() failed on child {$i}\n");
                exit(2);
            }

            if ($pid === 0) {
                /* CHILD. The parent's PDO handle came across the fork and MUST NOT be used: two
                   processes on one MySQL socket desynchronise the wire protocol and produce
                   "packets out of order" instead of a measurement. Purging forces a new connection,
                   which is also what makes each child a real session. */
                DB::purge('cap_verify');
                Cache::forgetDriver('array');

                $outcome = 'child-raised';

                try {
                    DB::connection('cap_verify')->getPdo();
                    file_put_contents($barrierDir . '/ready-' . $i, '1');

                    $waited = 0;
                    while (! file_exists($barrierDir . '/GO')) {
                        usleep(200);
                        if (++$waited > 150000) {
                            break;
                        }
                    }

                    $outcome = (string) $work($i);
                } catch (Throwable $e) {
                    $outcome = 'child-raised: ' . substr($e->getMessage(), 0, 160);
                }

                file_put_contents($barrierDir . '/out-' . $i, $outcome);
                exit(0);
            }

            $pids[] = $pid;
        }

        $spins = 0;
        while (count(glob($barrierDir . '/ready-*') ?: []) < BUYERS && $spins++ < 150000) {
            usleep(200);
        }
        file_put_contents($barrierDir . '/GO', '1');

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $outcomes = [];
        for ($i = 0; $i < BUYERS; $i++) {
            $outcomes[] = (string) @file_get_contents($barrierDir . '/out-' . $i);
        }

        return $outcomes;
    };

    /** How many children were told they were WITHIN the cap -- the figure the cap decides. */
    $granted = static function (array $outcomes): int {
        return count(array_filter($outcomes, static fn (string $o): bool => str_starts_with($o, 'granted')));
    };

    $ran = static function (array $outcomes): int {
        return count(array_filter($outcomes, static fn (string $o): bool => ! str_starts_with($o, 'child-raised')));
    };

    $report = function (string $label, array $outcomes) use ($granted, $ran, $db): int {
        $g = $granted($outcomes);
        echo "        {$label}: {$g} of " . BUYERS . " buyers were told they were within a cap of "
            . CAP . "; rows written: " . $db->table('plan_user_coupons')->count()
            . "; children that ran: " . $ran($outcomes) . "\n";

        return $g;
    };

    // ───────────────────────────────────────────────────── [B] no guard at all, the floor
    echo "\n[B] NO GUARD AT ALL -- the floor, so a pass below cannot be luck\n";

    $couponId = $resetCoupon();
    $outcomes = $race(function (int $i) use ($couponId): string {
        $connection = DB::connection('cap_verify');
        $connection->table('plan_user_coupons')->insert([
            'user_id' => $i + 1, 'coupon_id' => $couponId, 'order' => 'B-' . $i,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return 'granted:no-check';
    });

    check('all ' . BUYERS . ' children ran', $ran($outcomes) === BUYERS, implode(' | ', array_slice($outcomes, 0, 3)));
    $floor = $report('[B] unguarded', $outcomes);
    check(
        'the unguarded shape grants every buyer, which is what makes this harness able to SEE an '
        . 'over-redemption',
        $floor === BUYERS,
        'granted=' . $floor
    );

    // ─────────────────────────────────────── [C] the shipped shape: a plain count, no transaction
    echo "\n[C] THE SHIPPED SHAPE -- a plain count, then the decision, no transaction\n";

    $couponId = $resetCoupon();
    $outcomes = $race(function (int $i) use ($couponId): string {
        $connection = DB::connection('cap_verify');
        $used = (int) $connection->table('plan_user_coupons')->where('coupon_id', $couponId)->count();
        usleep(20000);   // the gap between the read and the write, which is the defect
        $connection->table('plan_user_coupons')->insert([
            'user_id' => $i + 1, 'coupon_id' => $couponId, 'order' => 'C-' . $i,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ($used < CAP ? 'granted' : 'refused') . ':observed=' . $used;
    });

    $shipped = $report('[C] plain count', $outcomes);
    check(
        'the shipped shape grants more than the cap, so the defect is real on this engine and not '
        . 'a reading of the code',
        $shipped > CAP,
        'granted=' . $shipped . ' -- if this is ' . CAP . ' the children did not overlap and every '
        . 'figure below is meaningless; re-check the barrier before believing any pass'
    );

    // ───────────────── [D] the shape CLAUDE.md records: a plain read pins the snapshot
    echo "\n[D] A PLAIN READ FIRST, THEN the coupon-row lock, then plain counts\n";

    $couponId = $resetCoupon();
    $outcomes = $race(function (int $i) use ($couponId): string {
        $connection = DB::connection('cap_verify');

        return $connection->transaction(function () use ($connection, $couponId, $i): string {
            /* THE TRIGGER. This consistent read pins the transaction's snapshot; everything plain
               after it answers from that snapshot however long the transaction then waits on a
               lock. In the product the equivalent read is the coupon lookup. */
            $connection->table('plan_coupons')->where('id', $couponId)->first();
            usleep(20000);

            $connection->table('plan_coupons')->where('id', $couponId)->lockForUpdate()->first();

            $used = (int) $connection->table('plan_user_coupons')->where('coupon_id', $couponId)->count();
            $connection->table('plan_user_coupons')->insert([
                'user_id' => $i + 1, 'coupon_id' => $couponId, 'order' => 'D-' . $i,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return ($used < CAP ? 'granted' : 'refused') . ':observed=' . $used;
        });
    });

    $pinnedSnapshot = $report('[D] pinned snapshot + parent lock + plain count', $outcomes);
    check(
        'A PLAIN COUNT BEHIND A PINNED SNAPSHOT IS NOT FIXED BY THE LOCK: it grants at least as '
        . 'many as the unguarded shape, because every waiter wakes holding the snapshot it pinned '
        . 'BEFORE it queued -- which makes the duplicate deterministic rather than lucky',
        $pinnedSnapshot >= $shipped - 1 && $pinnedSnapshot > CAP,
        'granted=' . $pinnedSnapshot . ' against unguarded=' . $floor . ' and plain-count='
        . $shipped . ' -- if this has dropped to ' . CAP . ', read the isolation level in [A] '
        . 'before concluding a lock fixes a plain count'
    );
    check(
        'all ' . BUYERS . ' children ran, so the figure above is about the decision and not about '
        . 'lost requests',
        $ran($outcomes) === BUYERS,
        implode(' | ', array_slice($outcomes, 0, 3))
    );

    // ──────────── [E] the SAME lock with nothing read before it, which is a fix
    echo "\n[E] THE SAME PARENT LOCK AS THE TRANSACTION'S FIRST STATEMENT, then plain counts\n";

    $couponId = $resetCoupon();
    $outcomes = $race(function (int $i) use ($couponId): string {
        $connection = DB::connection('cap_verify');

        return $connection->transaction(function () use ($connection, $couponId, $i): string {
            $connection->table('plan_coupons')->where('id', $couponId)->lockForUpdate()->first();

            $used = (int) $connection->table('plan_user_coupons')->where('coupon_id', $couponId)->count();
            $connection->table('plan_user_coupons')->insert([
                'user_id' => $i + 1, 'coupon_id' => $couponId, 'order' => 'E-' . $i,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return ($used < CAP ? 'granted' : 'refused') . ':observed=' . $used;
        });
    });

    $lockFirst = $report('[E] parent lock FIRST + plain count', $outcomes);
    check(
        'ONE STATEMENT SEPARATES THIS FROM [D] AND IT IS CORRECT: exactly ' . CAP . ' grant, all '
        . BUYERS . ' children through. So the rule is not "never lock the parent" -- it is "never '
        . 'count plainly behind a pinned snapshot", and nothing in the code tells you which of the '
        . 'two you have',
        $lockFirst === CAP && $ran($outcomes) === BUYERS,
        'granted=' . $lockFirst . ' ran=' . $ran($outcomes)
    );

    // ─────────────────── [F] the lock on the counts, with nothing written under it
    echo "\n[F] THE LOCK ON THE COUNTS, BUT THE CLAIM WRITTEN AFTER THE COMMIT\n";

    $couponId = $resetCoupon();
    $outcomes = $race(function (int $i) use ($couponId): string {
        $connection = DB::connection('cap_verify');

        $used = $connection->transaction(function () use ($connection, $couponId): int {
            return (int) $connection->table('plan_user_coupons')
                ->where('coupon_id', $couponId)
                ->lockForUpdate()
                ->count();
        });

        /* Outside the transaction, so the lock protected nothing a sibling could see. */
        usleep(20000);   // the same gap as in [C]: on a busy machine the children otherwise miss each other
        $connection->table('plan_user_coupons')->insert([
            'user_id' => $i + 1, 'coupon_id' => $couponId, 'order' => 'F-' . $i,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ($used < CAP ? 'granted' : 'refused') . ':observed=' . $used;
    });

    $lockOnly = $report('[F] locking count, claim outside', $outcomes);
    check(
        '"PUT THE LOCK ON THE COUNTS" IS NOT SUFFICIENT EITHER: with nothing written inside the '
        . 'transaction the lock releases having changed nothing a concurrent reader can see, and '
        . 'this overshoots like the unguarded shape',
        $lockOnly > CAP,
        'granted=' . $lockOnly . ' -- if this ever reads ' . CAP . ', the engine has started '
        . 'serialising something it did not, and [H] needs re-deriving rather than trusting'
    );

    // ──────── [G] the lock on the counts alone: right figure, intermittently fatal
    echo "\n[G] THE LOCKING COUNT ALONE, CLAIM INSIDE -- correct arithmetic, deadlock-prone\n";

    $couponId = $resetCoupon();
    $outcomes = $race(function (int $i) use ($couponId): string {
        $connection = DB::connection('cap_verify');

        return $connection->transaction(function () use ($connection, $couponId, $i): string {
            $used = (int) $connection->table('plan_user_coupons')
                ->where('coupon_id', $couponId)
                ->lockForUpdate()
                ->count();

            $connection->table('plan_user_coupons')->insert([
                'user_id' => $i + 1, 'coupon_id' => $couponId, 'order' => 'G-' . $i,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return ($used < CAP ? 'granted' : 'refused') . ':observed=' . $used;
        });
    });

    $gapLockOnly = $report('[G] locking count alone', $outcomes);
    $deadlocked = count(array_filter(
        $outcomes,
        static fn (string $o): bool => str_contains($o, '1213') || str_contains($o, 'Deadlock')
    ));

    check(
        'the grant count is CORRECT here, which is exactly why this shape is the dangerous one',
        $gapLockOnly <= CAP,
        'granted=' . $gapLockOnly
    );
    echo "        [G] children lost to a deadlock on THIS pass: {$deadlocked} of " . BUYERS
        . " (measured 7 of 8 on one pass in three, 0 on the others -- it is intermittent, so a "
        . "zero here refutes nothing)\n";
    check(
        'and it is the one shape whose correctness cannot be read off its figure: a gap-locking '
        . 'count conflicts with a sibling insert-intention in the same gap, so requests die with '
        . 'SQLSTATE[40001] while the arithmetic stays right. Either some children were lost, or '
        . 'this pass was a lucky one -- both are consistent with the recorded measurement',
        $deadlocked > 0 || $ran($outcomes) === BUYERS,
        'ran=' . $ran($outcomes) . ' deadlocked=' . $deadlocked
    );

    // ───────────────────────────── [H] the shape this product uses
    echo "\n[H] THE SHIPPED FIX -- parent lock FIRST, then the LOCKING count, then the claim\n";

    $couponId = $resetCoupon();
    $outcomes = $race(function (int $i) use ($couponId): string {
        $connection = DB::connection('cap_verify');

        return $connection->transaction(function () use ($connection, $couponId, $i): string {
            $connection->table('plan_coupons')->where('id', $couponId)->lockForUpdate()->first();

            $used = (int) $connection->table('plan_user_coupons')
                ->where('coupon_id', $couponId)
                ->lockForUpdate()
                ->count();

            $connection->table('plan_user_coupons')->insert([
                'user_id' => $i + 1, 'coupon_id' => $couponId, 'order' => 'H-' . $i,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return ($used < CAP ? 'granted' : 'refused') . ':observed=' . $used;
        });
    });

    $correct = $report('[H] parent lock + locking count + claim inside', $outcomes);
    check(
        'EXACTLY ' . CAP . ' buyer is told they are within the cap, from ' . BUYERS
        . ' simultaneous processes',
        $correct === CAP,
        'granted=' . $correct . ' | ' . implode(' ', $outcomes)
    );
    check(
        'and NO child was lost, which is what separates this from [G]',
        $ran($outcomes) === BUYERS,
        'ran=' . $ran($outcomes) . ' | ' . implode(' ', $outcomes)
    );

    $observed = [];
    foreach ($outcomes as $outcome) {
        if (preg_match('/observed=(\d+)/', $outcome, $m) === 1) {
            $observed[] = (int) $m[1];
        }
    }
    sort($observed);
    check(
        'and every buyer saw a DIFFERENT count -- 0,1,2,... -- which is what serialisation means, '
        . 'and is the assertion [G] cannot satisfy however right its grant count looks',
        $observed === range(0, BUYERS - 1),
        'observed counts: ' . implode(',', $observed)
    );

    // ──────────────────────────────── [I] the application's own method, in eight processes
    echo "\n[I] THE REAL METHOD -- GuardsPlanActivation::recordPlanCouponRedemption(), raced\n";

    $couponId = $resetCoupon();
    @unlink($logPath);

    $outcomes = $race(function (int $i) use ($couponId): string {
        $probe = new class {
            use \App\Http\Controllers\Concerns\GuardsPlanActivation;

            public function record($coupon, $user, string $reference): bool
            {
                return $this->recordPlanCouponRedemption($coupon, $user, $reference);
            }
        };

        $coupon = PlanCoupon::query()->whereKey($couponId)->first();

        /* `User` is only read for its id by the recorder, so no users table is needed -- stated
           rather than hidden, because a harness that invents a schema is measuring its own. */
        $user = new User();
        $user->id = $i + 1;

        return $probe->record($coupon, $user, 'G-' . $i) ? 'granted:recorded' : 'refused:not-recorded';
    });

    check('all ' . BUYERS . ' children ran the real method', $ran($outcomes) === BUYERS,
        implode(' | ', array_slice($outcomes, 0, 3)));

    $rows = (int) $db->table('plan_user_coupons')->count();
    check(
        'EVERY redemption is recorded -- ' . BUYERS . ' rows for ' . BUYERS . ' captured payments. '
        . 'This is the design and not the defect: the money moved before this method ran, so '
        . 'refusing a row would hide it',
        $rows === BUYERS,
        'rows=' . $rows
    );

    $log = file_exists($logPath) ? (string) file_get_contents($logPath) : '';
    $warnings = substr_count($log, 'A plan coupon was redeemed beyond its limit');

    check(
        'and ' . (BUYERS - CAP) . ' of them are REPORTED as beyond the limit -- which is the '
        . 'defect this fix actually closes: with the unlocked count every writer read 0, so '
        . '`0 >= 1` was false for all of them and the audit line fired ZERO times on exactly the '
        . 'concurrency that produces an over-redemption',
        $warnings === BUYERS - CAP,
        'warnings=' . $warnings . ' in ' . $logPath . ' (expected ' . (BUYERS - CAP) . ')'
    );

    check(
        'no redemption was recorded without its serialising lock, so the fail-open arm did not fire '
        . 'and the figure above is the locked path',
        ! str_contains($log, 'recorded without its serialising lock'),
        'the fail-open arm fired; the warning count above is then not evidence about the lock'
    );

    check(
        'the coupon is left INACTIVE, so the next buyer is refused at the initiator',
        (int) $db->table('plan_coupons')->where('id', $couponId)->value('is_active') === 0
    );

    echo "        measured: " . $rows . " rows, " . $warnings . " reported over-redemptions, "
        . "coupon closed.\n";
} finally {
    @unlink($logPath);
    array_map('unlink', glob(sys_get_temp_dir() . '/plan-coupon-cap-' . getmypid() . '/*') ?: []);
    @rmdir(sys_get_temp_dir() . '/plan-coupon-cap-' . getmypid());

    try {
        DB::connection('cap_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
        echo "\ndropped the throwaway database `{$database}`\n";
    } catch (Throwable $e) {
        fwrite(STDERR, "could not drop `{$database}`: {$e->getMessage()}\n");
    }
}

echo str_repeat('-', 94) . "\n";
echo "{$checks} checks, {$failures} failed\n";

exit($failures === 0 ? 0 : 1);
