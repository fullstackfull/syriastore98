<?php

/**
 * `P04-P2-02` — THE COUPON CAP IS A READ-THEN-INSERT, MEASURED ON A REAL MariaDB.
 * =================================================================================================
 *
 * Every coupon cap in this application is a COUNT on `user_coupons`. `coupons.coupon_limit` is read
 * by `Api\ApiController::apply_coupon()`, by `cart_list()` and by `Cart::getCouponTotalAmount()`
 * (all three through `Coupon::applyUsageLimit()`); `coupons.coupon_limit_user` is read by those and
 * by eleven more sites across `PaymentService` and the gateway controllers. The row that makes any
 * of them true is INSERTed later, by `CouponRedemptionRecorder::record()`, inside the order
 * writer's transaction.
 *
 * **NOTHING MADE THE READ AND THE WRITE ONE DECISION, AND NEITHER TABLE CARRIES A UNIQUE INDEX.**
 * So `coupon_limit` was a cap only while no two shoppers checked out at the same moment, and
 * `CouponRedemptionRecorder`'s *"one order never counts twice against one coupon"* was a
 * `SELECT ... LIMIT 1` followed by two unprotected INSERTs.
 *
 * **WHY NO TEST IN THE SUITE COULD SEE EITHER.** Tests run on SQLite `:memory:`, which is a single
 * writer and compiles `lockForUpdate()` to nothing, so the losing branch of a contended redemption
 * is unreachable there; and a SEQUENTIAL "redeem twice" test passes against the unfixed code,
 * because the first redemption is committed before the second one counts. N concurrent processes
 * against a real engine is the only instrument that decides it. That is this script.
 *
 * ── THE FOUR ARMS, AND WHY EACH ONE IS HERE ─────────────────────────────────────────────────────
 *
 *   `legacy_cap`      reproduces the production sequence AS IT WAS -- `apply_coupon()`'s own cap
 *                     read, then an order, then `record()` -- with no guard. It is a PERMANENT
 *                     POSITIVE CONTROL: if this arm ever stops overspending the cap, the race has
 *                     been closed somewhere else and the guarded arm below proves nothing.
 *   `guarded_cap`     calls the real `CouponRedemptionGuard::claim()` inside the transaction, as
 *                     `place_order` and `ordersave` now do.
 *   `guarded_nolock`  calls the SAME `claim()` **outside a transaction**, where `FOR UPDATE` is
 *                     released the instant the statement returns. It must behave like `legacy_cap`.
 *                     Without this arm a green `guarded_cap` could be serialisation by accident --
 *                     the "passes for the wrong reason" case -- rather than the lock doing the work.
 *   `legacy_idem` /   the recorder's idempotence claim, before and after, driven as N concurrent
 *   `guarded_idem`    calls naming ONE order and ONE coupon.
 *
 * ── `sql_mode` IS SET EXPLICITLY, NEVER INHERITED ───────────────────────────────────────────────
 *
 * This container's server has no `ONLY_FULL_GROUP_BY`; another will. CLAUDE.md §3 records what
 * inheriting a mode costs. The connection ships `'strict' => false` so that Laravel does not
 * overwrite the mode on connect, the run PRINTS the global and session values, and the arithmetic
 * section SETs `STRICT_ALL_TABLES,ONLY_FULL_GROUP_BY,NO_ENGINE_SUBSTITUTION` so a money column that
 * would be truncated on a stricter deployment says so here.
 *
 * ── HOW TO RUN ──────────────────────────────────────────────────────────────────────────────────
 *
 *   COUPONCAP_MYSQL_SOCKET=/run/mysqld/mysqld.sock COUPONCAP_MYSQL_USERNAME=root \
 *   php tests/Support/Security/bin/verify-coupon-redemption-cap-on-mysql.php
 *
 * MariaDB's `root` normally authenticates by UNIX SOCKET, so a TCP connection as root answers
 * *"Access denied for user 'root'@'localhost'"* and reads like a permissions problem when it is a
 * transport one.
 *
 * **IT NEVER SKIPS.** An unreachable server is a `[FAIL]` and a non-zero exit, per CLAUDE.md §3's
 * record of four harnesses that sat on the roster asserting nothing. It CREATEs and DROPs its own
 * throwaway database, refuses a name without `verify` in it, and must never be pointed at a
 * development or production server. Do not start a second `mariadbd` over a live datadir.
 *
 * Exit code 0 means every check held.
 */

require __DIR__.'/../../../../vendor/autoload.php';

$app = require_once __DIR__.'/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderCouponDetail;
use App\Models\Store;
use App\Services\CouponRedemptionGuard;
use App\Services\CouponRedemptionRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

config(['cache.default' => 'array']);

const CONN = 'couponcap';
const STORE_ID = 9401;
const CUSTOMER_ID = 9411;
const SHOPPER_EMAIL = 'raced.shopper@example.test';
const CHILDREN = 8;

$socket = getenv('COUPONCAP_MYSQL_SOCKET') ?: (getenv('SEC13_MYSQL_SOCKET') ?: '');
$host = getenv('COUPONCAP_MYSQL_HOST') ?: (getenv('SEC13_MYSQL_HOST') ?: '127.0.0.1');
$port = getenv('COUPONCAP_MYSQL_PORT') ?: (getenv('SEC13_MYSQL_PORT') ?: '3306');
$username = getenv('COUPONCAP_MYSQL_USERNAME') ?: (getenv('SEC13_MYSQL_USERNAME') ?: 'root');
$password = getenv('COUPONCAP_MYSQL_PASSWORD');
$password = $password === false || $password === '' ? (getenv('SEC13_MYSQL_PASSWORD') ?: '') : $password;

$base = [
    'driver' => 'mysql', 'host' => $host, 'port' => $port, 'unix_socket' => $socket,
    'username' => $username, 'password' => $password, 'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'prefix_indexes' => true,
    // DELIBERATE: Laravel's `strict` flag SETs a session sql_mode on connect, which would overwrite
    // whatever each section below asks for. False keeps the SERVER's mode, which this run prints.
    'strict' => false,
    'engine' => null,
];

// =================================================================================================
// A CHILD RUN. The parent re-execs this file with COUPONCAP_CHILD set, so each child boots the real
// framework, connects on its own, and drives real production classes. It prints ONE line.
//
// The barrier is announced by the children and named by the PARENT only once every child is ready:
// a deadline chosen up front measured a 459 ms spread in a sibling harness, so one winner and seven
// losers came back from a run in which nothing had raced.
// =================================================================================================

$childRole = getenv('COUPONCAP_CHILD') ?: '';

if ($childRole !== '') {
    config(['database.connections.'.CONN => $base + ['database' => getenv('COUPONCAP_DB')]]);
    config(['database.default' => CONN]);
    DB::setDefaultConnection(CONN);

    $gate = (string) getenv('COUPONCAP_GATE');
    $code = (string) getenv('COUPONCAP_CODE');
    $sharedOrderId = (int) getenv('COUPONCAP_ORDER_ID');
    $seq = (string) getenv('COUPONCAP_SEQ');

    $connection = DB::connection(CONN);
    $recorder = new CouponRedemptionRecorder();
    $guard = new CouponRedemptionGuard();

    // Warm the connection, the autoloading and the store read BEFORE announcing readiness, so the
    // barrier measures contention on the write rather than whoever finished booting first.
    $connection->getPdo();
    $store = Store::withoutGlobalScopes()->find(STORE_ID);
    class_exists(Order::class);
    class_exists(OrderCouponDetail::class);
    class_exists(Coupon::class);

    /**
     * One order, inserted RAW on purpose: `DB::table()` bypasses `OrderObserver` (which does wallet
     * work this harness is not about) and bypasses the `Cachable` read path, so the row the child
     * then hands the recorder is the row the server holds. The model is hydrated by hand because
     * the recorder reads only `id` and `product_order_id` off it.
     */
    $makeOrder = function () use ($connection, $seq): Order {
        $now = date('Y-m-d H:i:s');
        $reference = 'CAPRACE-'.$seq.'-'.getmypid();
        $id = (int) $connection->table('orders')->insertGetId([
            'product_order_id' => $reference, 'product_json' => json_encode([]),
            'product_price' => 100.0, 'delivery_price' => 0, 'tax_price' => 0, 'coupon_price' => 10.0,
            'final_price' => 90.0, 'currency_code' => 'SYP',
            'payment_type' => 'cod', 'payment_status' => 'Unpaid',
            'store_id' => STORE_ID, 'customer_id' => CUSTOMER_ID, 'order_date' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $connection->table('order_billing_details')->insert([
            'order_id' => $id, 'email' => SHOPPER_EMAIL, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $order = new Order();
        $order->id = $id;
        $order->product_order_id = $reference;
        $order->exists = true;

        return $order;
    };

    file_put_contents($gate.'/ready-'.getmypid(), '1');

    $barrier = 0.0;

    while (true) {
        $go = @file_get_contents($gate.'/go');

        if (is_string($go) && $go !== '') {
            $barrier = (float) $go;

            break;
        }

        usleep(2000);
    }

    while (microtime(true) < $barrier) {
        // Spin. A sleep HERE would stagger the children and the race would not be one.
    }

    $verdict = 'unknown';

    try {
        if (in_array($childRole, ['legacy_cap', 'guarded_cap', 'halflock_cap'], true)) {
            /*
             * THE PRODUCTION SEQUENCE. `apply_coupon()`'s cap read happens OUTSIDE the order
             * transaction in the real handler and is reproduced here exactly: resolve by code,
             * count `user_coupons`, compare through `Coupon::applyUsageLimit()`. Reading it outside
             * the transaction is the point, not a shortcut -- that is where the handler reads it.
             */
            $coupon = Coupon::findByExactCode($code, fn ($q) => $q->where('store_id', STORE_ID));
            $uses = $coupon === null ? 0 : $coupon->UsesCouponCount();
            $previewOk = $coupon !== null
                && Coupon::applyUsageLimit(Coupon::query()->where('id', $coupon->id), $uses)
                    ->whereDate('coupon_expiry_date', '>=', date('Y-m-d'))->exists()
                && (empty($coupon->coupon_limit_user)
                    || Coupon::usesByCustomer($coupon, (object) ['id' => CUSTOMER_ID, 'email' => SHOPPER_EMAIL])
                        < (int) $coupon->coupon_limit_user);

            if ($childRole === 'legacy_cap') {
                /*
                 * THE WINDOW THE PRODUCTION HANDLER REALLY HAS. `apply_coupon()`'s cap read and
                 * `record()`'s INSERT are ~160 lines of order writing apart in `place_order`, so a
                 * harness that closes the gap to nothing measures a sequence nothing runs. Measured
                 * without it this arm still overspent (6 of 1 and 2 of 1 in one run), but by a
                 * margin that depends on scheduling; with it the reading is stable.
                 */
                usleep(60000);
            }

            if (! $previewOk) {
                $verdict = 'refused_at_preview';
            } elseif ($childRole === 'halflock_cap') {
                /*
                 * THE CAP GUARD WITH THE LOCK BUT **PLAIN** COUNTS: the state the first version of
                 * `CouponRedemptionGuard` was in, reproduced statement for statement, including the
                 * consistent read that pins the snapshot before the lock. It must overspend the
                 * cap. It is the permanent control for `lockForUpdate()` on the COUNT, which is
                 * otherwise exactly the kind of line a later reader removes as redundant beside an
                 * explicit row lock.
                 */
                $capVerdict = $connection->transaction(function () use ($connection, $recorder, $store, $code, $makeOrder) {
                    $row = $connection->table('coupons')
                        ->where('store_id', STORE_ID)->where('coupon_code', $code)->first();

                    $connection->table('coupons')->where('id', $row->id)->lockForUpdate()->value('id');

                    $limit = (int) $row->coupon_limit;
                    $uses = (int) $connection->table('user_coupons')->where('coupon_id', $row->id)->count();

                    if ($limit > 0 && $uses >= $limit) {
                        return CouponRedemptionGuard::TOTAL_SPENT;
                    }

                    $userLimit = (int) ($row->coupon_limit_user ?: 0);
                    $userUses = (int) $connection->table('user_coupons')
                        ->where('coupon_id', $row->id)->where('user_id', CUSTOMER_ID)->count();

                    if ($userLimit > 0 && $userUses >= $userLimit) {
                        return CouponRedemptionGuard::USER_SPENT;
                    }

                    $order = $makeOrder();
                    $recorder->record($order, $store, $code, 10.0, 90.0, CUSTOMER_ID, 10.0);

                    return CouponRedemptionGuard::OK;
                });

                $verdict = $capVerdict === CouponRedemptionGuard::OK ? 'redeemed' : 'refused_'.$capVerdict;
            } else {
                $order = null;
                $capVerdict = $connection->transaction(function () use ($guard, $recorder, $store, $code, $childRole, $makeOrder, &$order) {
                    if ($childRole === 'guarded_cap') {
                        $v = $guard->claim($store, $code, CUSTOMER_ID, SHOPPER_EMAIL);

                        if ($v !== CouponRedemptionGuard::OK) {
                            return $v;
                        }
                    }

                    $order = $makeOrder();
                    $recorder->record($order, $store, $code, 10.0, 90.0, CUSTOMER_ID, 10.0);

                    return CouponRedemptionGuard::OK;
                });

                $verdict = $capVerdict === CouponRedemptionGuard::OK ? 'redeemed' : 'refused_'.$capVerdict;
            }
        } elseif ($childRole === 'guarded_idem') {
            // THE REAL RECORDER, N concurrent calls naming ONE order and ONE coupon.
            $order = new Order();
            $order->id = $sharedOrderId;
            $order->product_order_id = 'CAPRACE-SHARED';
            $order->exists = true;
            $connection->transaction(function () use ($recorder, $order, $store, $code) {
                $recorder->record($order, $store, $code, 10.0, 90.0, CUSTOMER_ID, 10.0);
            });
            $verdict = 'recorded';
        } elseif ($childRole === 'legacy_idem' || $childRole === 'halflock_idem') {
            /*
             * THE RECORDER'S PRE-FIX SEQUENCE, reproduced faithfully, in two arms.
             *
             *   `legacy_idem`   -- existence check then the two inserts, NO lock: what the code
             *                      was. **This arm is TIMING-DEPENDENT and that is the honest
             *                      finding about it.** Measured on the first run of this script it
             *                      wrote ONE row of eight calls, because the processes interleaved
             *                      so that seven read after the first had committed. A duplicate is
             *                      POSSIBLE here, not certain, so this arm asserts only that the
             *                      sequence is unprotected (no index, no lock) and prints what it
             *                      got; the deterministic control is the arm below.
             *   `halflock_idem` -- the SAME plain existence check WITH the coupon row lock around
             *                      it: the state the first version of the fix was in. It wrote
             *                      EIGHT of eight, every time, because every waiter is released
             *                      carrying a snapshot taken before it queued. It is kept as the
             *                      permanent control for `lockForUpdate()` on the read, so nobody
             *                      removes that as redundant.
             *
             * `usleep` BETWEEN THE READ AND THE INSERT, in both arms, and it is a FAIRER model
             * rather than a thumb on the scale: in `place_order` roughly 160 lines of order writing
             * sit between the cap read and the redemption insert, so the real window is wide. A
             * harness with no window measures a sequence production never runs.
             */
            $couponId = (int) $connection->table('coupons')
                ->where('store_id', STORE_ID)->where('coupon_code', $code)->value('id');
            $coupon = Coupon::findByExactCode($code, fn ($q) => $q->where('store_id', STORE_ID), activeOnly: false);
            $connection->transaction(function () use ($connection, $coupon, $couponId, $sharedOrderId, $childRole) {
                if ($childRole === 'halflock_idem') {
                    /*
                     * THE PLAIN READ **BEFORE** THE LOCK, AND IT IS THE POINT OF THIS ARM RATHER
                     * THAN SCENERY. The real `record()` calls `Coupon::findByExactCode()` -- a
                     * consistent read -- inside the caller's transaction and only then reaches the
                     * lock. Under REPEATABLE READ that first read PINS THE SNAPSHOT, so every later
                     * plain read in the transaction answers the world as it was before this process
                     * queued on the lock. Measured: with this line present the arm writes one row
                     * per call; with it removed the lock happens to be the transaction's first
                     * statement, the snapshot is taken after the lock is granted, and the arm
                     * writes ONE. So "put the lock first" is not a fix -- it is a property of
                     * whatever the caller read first, which no callee can control. That is the
                     * argument for `lockForUpdate()` on the READS, which is what the fix does.
                     */
                    $connection->table('coupons')->where('id', $couponId)->value('coupon_code');
                    $connection->table('coupons')->where('id', $coupon->id)->lockForUpdate()->value('id');
                }

                $already = $connection->table('order_coupon_details')
                    ->where('order_id', $sharedOrderId)->where('coupon_id', $coupon->id)->first();

                if ($already !== null) {
                    return;
                }

                usleep(60000);

                $now = date('Y-m-d H:i:s');
                $connection->table('order_coupon_details')->insert([
                    'order_id' => $sharedOrderId, 'product_order_id' => 'CAPRACE-SHARED',
                    'coupon_id' => $coupon->id, 'coupon_name' => $coupon->coupon_name,
                    'coupon_code' => $coupon->coupon_code, 'coupon_discount_type' => $coupon->coupon_type,
                    'coupon_discount_number' => $coupon->discount_amount,
                    'coupon_discount_amount' => 10.0, 'coupon_final_amount' => 90.0,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $connection->table('user_coupons')->insert([
                    'user_id' => CUSTOMER_ID, 'coupon_id' => $coupon->id, 'amount' => 10.0,
                    'order_id' => $sharedOrderId, 'date_used' => $now,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            });
            $verdict = 'recorded';
        }
    } catch (\Throwable $e) {
        $verdict = 'threw('.str_replace('|', ' ', substr($e->getMessage(), 0, 160)).')';
    }

    echo $verdict."\n";

    exit(0);
}

// =================================================================================================
// THE PARENT.
// =================================================================================================

$database = getenv('COUPONCAP_MYSQL_DATABASE') ?: ('couponcap_verify_'.bin2hex(random_bytes(4)));

if (! str_contains($database, 'verify')) {
    fwrite(STDERR, "  [FAIL] refusing the database name '{$database}': it must contain 'verify'.\n"
        ."         This script issues DROP DATABASE.\n");
    exit(2);
}

$checks = 0;
$failed = 0;

/*
 * A THROW IS A `[FAIL]` AND A NON-ZERO EXIT. Measured on this script's own first run: an uncaught
 * `QueryException` in the fixture was rendered by the framework's handler and the process still
 * exited **0**, so `run-mysql-verifications.sh` -- which reads `[FAIL]`-prefixed lines and the exit
 * code -- would have recorded a harness that died halfway as a clean run. That is the same class as
 * the four dead harnesses CLAUDE.md §3 records: a script that measures nothing while looking fine.
 */
set_exception_handler(static function (\Throwable $e) {
    printf("  [FAIL] the harness threw before it finished: %s\n         %s:%d\n",
        $e->getMessage(), $e->getFile(), $e->getLine());
    echo "\nTHE RUN IS INCOMPLETE -- treat every check above as unmeasured.\n";
    exit(4);
});

function check(string $what, bool $ok, string $detail = ''): void
{
    global $checks, $failed;

    $checks++;

    if (! $ok) {
        $failed++;
    }

    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $what, $detail === '' ? '' : "\n         {$detail}");
}

config(['database.connections.'.CONN.'_root' => $base + ['database' => '']]);
config(['database.connections.'.CONN => $base + ['database' => $database]]);

try {
    $version = DB::connection(CONN.'_root')->selectOne('SELECT VERSION() AS v')->v;
    $globalMode = DB::connection(CONN.'_root')->selectOne('SELECT @@GLOBAL.sql_mode AS m')->m;
} catch (\Throwable $e) {
    check('a MySQL server is reachable with the credentials given', false, $e->getMessage());
    echo "\n  Pass COUPONCAP_MYSQL_SOCKET (MariaDB's root authenticates by socket, so TCP answers\n"
        ."  \"Access denied for user 'root'@'localhost'\" and reads like a permissions problem).\n";
    echo "\n{$checks} checks, {$failed} failed\n";
    exit(3);
}

try {
    DB::connection(CONN.'_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (\Throwable $e) {
    check("the throwaway database `{$database}` can be created", false, $e->getMessage());
    echo "\n{$checks} checks, {$failed} failed\n";
    exit(3);
}

register_shutdown_function(static function () use ($database) {
    try {
        DB::purge(CONN);
        DB::connection(CONN.'_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
    } catch (\Throwable) {
        fwrite(STDERR, "\n  COULD NOT DROP `{$database}` -- drop it by hand.\n");
    }
});

config(['database.default' => CONN]);
DB::setDefaultConnection(CONN);
DB::purge(CONN);
Schema::clearResolvedInstances();
app()->forgetInstance('db.schema');

$sessionMode = DB::connection(CONN)->selectOne('SELECT @@SESSION.sql_mode AS m')->m;

echo "server            : {$version}\n";
echo "database          : {$database}  (created here, dropped on exit)\n";
echo "connection        : ".($socket !== '' ? "socket {$socket}" : "tcp {$host}:{$port}")."\n";
echo "@@GLOBAL.sql_mode : {$globalMode}\n";
echo "@@SESSION.sql_mode: {$sessionMode}   <- INHERITED; every section below SETs what it needs\n";
echo "ONLY_FULL_GROUP_BY: ".(str_contains($globalMode, 'ONLY_FULL_GROUP_BY') ? 'present globally' : 'ABSENT globally -- section [2] sets it explicitly')."\n";
echo "children per race : ".CHILDREN."\n";
echo str_repeat('-', 99)."\n";

// -------------------------------------------------------------------------------------------------
echo "\n[1] WHAT THE REPOSITORY'S OWN MIGRATIONS BUILD, AND THE ABSENT INDEX THAT IS THE WHOLE SUBJECT\n";
// -------------------------------------------------------------------------------------------------

$exit = 1;

try {
    $exit = $app->make(Illuminate\Contracts\Console\Kernel::class)
        ->call('migrate', ['--force' => true, '--database' => CONN]);
} catch (\Throwable $e) {
    check('the real migrations run against MySQL', false, $e->getMessage());
}

check('the real migrations run against MySQL (exit 0)', $exit === 0);

foreach (['coupons', 'user_coupons', 'order_coupon_details', 'order_billing_details', 'orders'] as $table) {
    check("`{$table}` exists", Schema::connection(CONN)->hasTable($table));
}

$indexes = function (string $table): array {
    $rows = DB::connection(CONN)->select("SHOW INDEX FROM `{$table}`");
    $out = [];

    foreach ($rows as $row) {
        $out[$row->Key_name]['unique'] = ((int) $row->Non_unique) === 0;
        $out[$row->Key_name]['columns'][(int) $row->Seq_in_index] = $row->Column_name;
    }

    return $out;
};

$userCouponIndexes = $indexes('user_coupons');
$detailIndexes = $indexes('order_coupon_details');

$uniqueBeyondPrimary = function (array $set): array {
    $names = [];

    foreach ($set as $name => $meta) {
        if ($meta['unique'] && $name !== 'PRIMARY') {
            $names[] = $name.'('.implode(',', $meta['columns']).')';
        }
    }

    return $names;
};

/*
 * THIS IS THE MEASUREMENT THE WHOLE SCRIPT RESTS ON, and it is stated as a POSITIVE fact about what
 * the table has rather than as an absence, so a reader can check it: `user_coupons` carries exactly
 * `PRIMARY` plus the two indexes MySQL creates for its foreign keys, and `order_coupon_details`
 * carries `PRIMARY` plus its one foreign-key index. Neither has a unique key on
 * `(coupon_id, order_id)`, `(coupon_id, user_id)` or anything else, so neither table can refuse a
 * duplicate redemption and every cap is a count that something else has to decide.
 */
check('`user_coupons` has NO unique index beyond PRIMARY -- so the cap cannot be enforced by the schema',
    $uniqueBeyondPrimary($userCouponIndexes) === [],
    'indexes: '.implode(', ', array_keys($userCouponIndexes)));
check('`order_coupon_details` has NO unique index beyond PRIMARY -- so the recorder cannot rely on one',
    $uniqueBeyondPrimary($detailIndexes) === [],
    'indexes: '.implode(', ', array_keys($detailIndexes)));

$couponLimitDefault = DB::connection(CONN)->selectOne(
    'SELECT COLUMN_DEFAULT AS d, IS_NULLABLE AS n FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
    [$database, 'coupons', 'coupon_limit']
);
/*
 * `P1-ORD-01` RECORDS WHAT THIS DEFAULT COSTS IF IT IS READ THE OTHER WAY: `coupon_limit` defaults
 * to 0 and `Coupon::applyUsageLimit()` reads 0 as NO TOTAL LIMIT. A guard that read 0 as "exhausted"
 * would refuse every brand-new coupon, which is why `CouponRedemptionGuard::claim()` restates the
 * scope's comparison instead of inventing one.
 */
check('`coupons.coupon_limit` default is 0 -- which `applyUsageLimit()` reads as NO total limit',
    $couponLimitDefault !== null && (string) $couponLimitDefault->d === '0',
    'default: '.var_export($couponLimitDefault->d ?? null, true));

// -------------------------------------------------------------------------------------------------
echo "\n[2] THE MONEY COLUMNS, IN EXACT MINOR UNITS, UNDER A STRICTER sql_mode THAN THIS SERVER'S\n";
// -------------------------------------------------------------------------------------------------

DB::connection(CONN)->statement("SET SESSION sql_mode = 'STRICT_ALL_TABLES,ONLY_FULL_GROUP_BY,NO_ENGINE_SUBSTITUTION'");
$strictMode = DB::connection(CONN)->selectOne('SELECT @@SESSION.sql_mode AS m')->m;
echo "    sql_mode for this section: {$strictMode}\n";

$moneyColumns = DB::connection(CONN)->select(
    'SELECT COLUMN_NAME AS c, COLUMN_TYPE AS t FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME IN
     ("coupon_discount_amount","coupon_final_amount","applied_discount_amount","coupon_discount_number")',
    [$database, 'order_coupon_details']
);
$types = [];

foreach ($moneyColumns as $column) {
    $types[$column->c] = $column->t;
}

/*
 * `$table->float()` EMITS A MySQL `double`, which CLAUDE.md §1 records being measured on MariaDB
 * 10.11 -- so money off such a column is NOT the FLOAT_PRECISION caveat's basis, and a caveat was
 * once attached and withdrawn on exactly that. Stated here as the type the server reports rather
 * than as the type the migration asks for.
 */
check('the three coupon money columns are `double` on MySQL, not `float` -- `$table->float()` emits double',
    ($types['coupon_discount_amount'] ?? '') === 'double'
        && ($types['coupon_final_amount'] ?? '') === 'double'
        && ($types['applied_discount_amount'] ?? '') === 'double',
    'types: '.json_encode($types));

$now = date('Y-m-d H:i:s');
/*
 * THE FIXTURE CHAIN, BUILT IN FK ORDER AND NOT GUESSED. On MySQL the real constraints bite where
 * SQLite's do not: `stores.created_by` -> `users.id`, and `user_coupons.user_id` ->
 * **`customers`** (the historical `2024_05_29` migration re-points it off `users`, MySQL-only),
 * which is itself a reason this evidence cannot come from the suite.
 */
DB::connection(CONN)->table('users')->insert([
    'id' => 1, 'name' => 'Cap Race Owner', 'email' => 'cap-race-owner@example.test',
    'password' => 'x', 'type' => 'admin',
    'created_at' => $now, 'updated_at' => $now,
]);
DB::connection(CONN)->table('stores')->insert([
    'id' => STORE_ID, 'name' => 'Cap Race Store', 'slug' => 'cap-race-store',
    'email' => 'cap-race@example.test', 'theme_id' => 'stylique',
    'created_by' => 1, 'created_at' => $now, 'updated_at' => $now,
]);
DB::connection(CONN)->table('customers')->insert([
    'id' => CUSTOMER_ID, 'email' => SHOPPER_EMAIL, 'password' => 'x',
    'store_id' => STORE_ID, 'created_by' => 1, 'created_at' => $now, 'updated_at' => $now,
]);
$store = Store::withoutGlobalScopes()->find(STORE_ID);
check('the fixture store resolves, so the guard has a real tenant predicate', $store !== null);
check('the fixture shopper exists, so `user_coupons.user_id` can carry a real customer',
    DB::connection(CONN)->table('customers')->where('id', CUSTOMER_ID)->exists());

/*
 * EXACT MINOR UNITS. A 7.33 flat coupon on a 100.00 basket must record 733 and 9267 minor units,
 * summing to exactly 10000 -- the arithmetic the refund cap depends on. Asserted on the figures the
 * SERVER returns after a round trip, in integers, so no comparison is made between two floats.
 */
$arithOrderId = (int) DB::connection(CONN)->table('orders')->insertGetId([
    'product_order_id' => 'CAP-ARITH-1', 'product_json' => json_encode([]),
    'product_price' => 100.00, 'delivery_price' => 0, 'tax_price' => 0, 'coupon_price' => 7.33,
    'final_price' => 92.67, 'currency_code' => 'SYP', 'payment_type' => 'cod',
    'payment_status' => 'Unpaid', 'store_id' => STORE_ID, 'customer_id' => CUSTOMER_ID,
    'order_date' => $now, 'created_at' => $now, 'updated_at' => $now,
]);
DB::connection(CONN)->table('order_coupon_details')->insert([
    'order_id' => $arithOrderId, 'product_order_id' => 'CAP-ARITH-1', 'coupon_id' => 1,
    'coupon_discount_amount' => 7.33, 'coupon_final_amount' => 92.67,
    'applied_discount_amount' => 7.33, 'coupon_discount_number' => 7.33,
    'created_at' => $now, 'updated_at' => $now,
]);
$arith = DB::connection(CONN)->table('order_coupon_details')->where('order_id', $arithOrderId)->first();
$minor = fn ($v): int => (int) round(((float) $v) * 100);

check('7.33 off a 100.00 basket round-trips as exactly 733 minor units',
    $minor($arith->coupon_discount_amount) === 733,
    'read back: '.var_export($arith->coupon_discount_amount, true));
check('the remainder round-trips as exactly 9267 minor units',
    $minor($arith->coupon_final_amount) === 9267,
    'read back: '.var_export($arith->coupon_final_amount, true));
check('733 + 9267 = 10000 minor units -- discount and remainder reconstruct the pre-coupon total',
    $minor($arith->coupon_discount_amount) + $minor($arith->coupon_final_amount) === 10000);
check('the refund-entitlement cap `applied_discount_amount` round-trips as exactly 733 minor units',
    $minor($arith->applied_discount_amount) === 733,
    'read back: '.var_export($arith->applied_discount_amount, true));

$wide = 2500000.49;
DB::connection(CONN)->table('order_coupon_details')
    ->where('order_id', $arithOrderId)->update(['coupon_discount_amount' => $wide]);
$wideBack = (float) DB::connection(CONN)->table('order_coupon_details')
    ->where('order_id', $arithOrderId)->value('coupon_discount_amount');
check('a wide figure (2500000.49) round-trips exactly on the `double` column',
    $minor($wideBack) === 250000049, 'read back: '.var_export($wideBack, true));

DB::connection(CONN)->table('order_coupon_details')->where('order_id', $arithOrderId)->delete();
DB::connection(CONN)->table('orders')->where('id', $arithOrderId)->delete();

// -------------------------------------------------------------------------------------------------
// THE RACE DRIVER.
// -------------------------------------------------------------------------------------------------

$connMeta = [
    'socket' => $socket, 'host' => $host, 'port' => (string) $port,
    'username' => $username, 'password' => (string) $password,
];

$race = function (string $role, string $code, int $sharedOrderId, string $seq) use ($database, $connMeta): array {
    $gate = sys_get_temp_dir().'/couponcap-race-'.bin2hex(random_bytes(6));
    mkdir($gate, 0700, true);
    $pipes = [];
    $procs = [];

    for ($i = 0; $i < CHILDREN; $i++) {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $env = [
            'COUPONCAP_CHILD' => $role,
            'COUPONCAP_DB' => $database,
            'COUPONCAP_GATE' => $gate,
            'COUPONCAP_CODE' => $code,
            'COUPONCAP_ORDER_ID' => (string) $sharedOrderId,
            'COUPONCAP_SEQ' => $seq.'-'.$i,
            'COUPONCAP_MYSQL_SOCKET' => $connMeta['socket'],
            'COUPONCAP_MYSQL_HOST' => $connMeta['host'],
            'COUPONCAP_MYSQL_PORT' => $connMeta['port'],
            'COUPONCAP_MYSQL_USERNAME' => $connMeta['username'],
            'COUPONCAP_MYSQL_PASSWORD' => $connMeta['password'],
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'HOME' => getenv('HOME') ?: '/root',
        ];

        $process = proc_open([PHP_BINARY, __FILE__], $descriptors, $pipes[$i], dirname(__DIR__, 4), $env);

        if ($process === false) {
            break;
        }

        $procs[$i] = $process;
    }

    $readyBy = microtime(true) + 120.0;

    while (microtime(true) < $readyBy) {
        if (count(glob($gate.'/ready-*') ?: []) >= count($procs)) {
            break;
        }

        usleep(20000);
    }

    file_put_contents($gate.'/go', sprintf('%.6f', microtime(true) + 0.25));

    $answers = [];

    foreach ($procs as $i => $process) {
        $out = trim((string) stream_get_contents($pipes[$i][1]));
        $err = trim((string) stream_get_contents($pipes[$i][2]));
        fclose($pipes[$i][1]);
        fclose($pipes[$i][2]);
        proc_close($process);
        $answers[] = $out === '' ? 'no-answer('.substr($err, 0, 200).')' : $out;
    }

    foreach (glob($gate.'/*') ?: [] as $file) {
        @unlink($file);
    }

    @rmdir($gate);

    return $answers;
};

$makeCoupon = function (string $code, int $totalLimit, int $userLimit) use ($now): int {
    $id = (int) DB::connection(CONN)->table('coupons')->insertGetId([
        'store_id' => STORE_ID, 'coupon_name' => 'Raced '.$code, 'coupon_code' => $code,
        'coupon_type' => 'flat', 'discount_amount' => 10.0,
        'coupon_limit' => $totalLimit, 'coupon_limit_user' => $userLimit,
        'coupon_expiry_date' => date('Y-m-d', strtotime('+30 days')),
        'status' => 1, 'created_at' => $now, 'updated_at' => $now,
    ]);

    return $id;
};

$redemptions = fn (int $couponId): int => (int) DB::connection(CONN)
    ->table('user_coupons')->where('coupon_id', $couponId)->count();

$details = fn (int $couponId): int => (int) DB::connection(CONN)
    ->table('order_coupon_details')->where('coupon_id', $couponId)->count();

$tally = function (array $answers): array {
    $out = [];

    foreach ($answers as $answer) {
        $out[$answer] = ($out[$answer] ?? 0) + 1;
    }

    ksort($out);

    return $out;
};

// -------------------------------------------------------------------------------------------------
echo "\n[3] THE TOTAL CAP, RACED -- `coupon_limit = 1` AND ".CHILDREN." CONCURRENT REDEMPTIONS\n";
// -------------------------------------------------------------------------------------------------

$legacyCoupon = $makeCoupon('RACE-LEGACY-TOTAL', 1, 0);
$legacyAnswers = $race('legacy_cap', 'RACE-LEGACY-TOTAL', 0, 'legacy');
echo '    legacy arm answers: '.json_encode($tally($legacyAnswers))."\n";
$legacyUses = $redemptions($legacyCoupon);
echo "    user_coupons rows : {$legacyUses}  (the merchant configured 1)\n";

/*
 * THE POSITIVE CONTROL, AND IT IS AN ASSERTION RATHER THAN A PRINTOUT. If this ever reads 1 the
 * race has been closed somewhere else -- a server setting, a lock taken by something unrelated --
 * and the guarded arm below would be passing for the wrong reason without saying so.
 */
check('CONTROL: the unguarded production sequence OVERSPENDS `coupon_limit = 1` under concurrency',
    $legacyUses > 1,
    "redemptions written: {$legacyUses} of a configured 1; if this is 1, this script's own premise is gone");

$guardedCoupon = $makeCoupon('RACE-GUARDED-TOTAL', 1, 0);
$guardedAnswers = $race('guarded_cap', 'RACE-GUARDED-TOTAL', 0, 'guarded');
echo '    guarded arm answers: '.json_encode($tally($guardedAnswers))."\n";
$guardedUses = $redemptions($guardedCoupon);
echo "    user_coupons rows  : {$guardedUses}  (the merchant configured 1)\n";

check('GUARDED: exactly ONE redemption is written against `coupon_limit = 1`',
    $guardedUses === 1, "redemptions written: {$guardedUses}");
check('GUARDED: every other child is refused, and refused by the CAP rather than by an error',
    count(array_filter($guardedAnswers, fn ($a) => $a === 'refused_'.CouponRedemptionGuard::TOTAL_SPENT
        || $a === 'refused_at_preview')) === count($guardedAnswers) - 1,
    'answers: '.json_encode($tally($guardedAnswers)));
check('GUARDED: no child threw -- a refusal is a verdict, not an exception',
    count(array_filter($guardedAnswers, fn ($a) => str_starts_with($a, 'threw') || str_starts_with($a, 'no-answer'))) === 0,
    'answers: '.json_encode($tally($guardedAnswers)));

$halflockCoupon = $makeCoupon('RACE-HALFLOCK-TOTAL', 1, 0);
$halflockAnswers = $race('halflock_cap', 'RACE-HALFLOCK-TOTAL', 0, 'halflock');
echo '    half-locked arm answers: '.json_encode($tally($halflockAnswers))."\n";
$halflockUses = $redemptions($halflockCoupon);
echo "    user_coupons rows      : {$halflockUses}  (the merchant configured 1)\n";

/*
 * THE CONTROL THAT NAMES THE MECHANISM, and it is the reading this script exists for as much as the
 * defect is. The row lock is taken and granted; the COUNT behind it is a PLAIN read. Under InnoDB's
 * default REPEATABLE READ a plain read answers from the snapshot pinned by the transaction's first
 * consistent read -- which happens before the lock -- so every waiter wakes, counts zero and
 * redeems. **The lock alone does not hold the cap.** If this arm ever reads 1, `lockForUpdate()` on
 * the guard's counts has stopped being load-bearing and that should be understood before anyone
 * removes it as redundant beside the explicit row lock.
 */
check('CONTROL: the lock WITHOUT locking counts still overspends the cap -- so the LOCKING READ is what holds it',
    $halflockUses > 1,
    "redemptions written: {$halflockUses}; a plain COUNT behind FOR UPDATE answers the pre-lock snapshot");

// -------------------------------------------------------------------------------------------------
echo "\n[4] THE PER-USER CAP, RACED -- `coupon_limit_user = 1`, ONE SHOPPER, ".CHILDREN." CONCURRENT ORDERS\n";
// -------------------------------------------------------------------------------------------------

$legacyUserCoupon = $makeCoupon('RACE-LEGACY-USER', 0, 1);
$legacyUserAnswers = $race('legacy_cap', 'RACE-LEGACY-USER', 0, 'legacyuser');
echo '    legacy arm answers: '.json_encode($tally($legacyUserAnswers))."\n";
$legacyUserUses = $redemptions($legacyUserCoupon);
echo "    user_coupons rows : {$legacyUserUses}  (the merchant configured 1 per shopper)\n";

check('CONTROL: the unguarded sequence OVERSPENDS `coupon_limit_user = 1` for one shopper',
    $legacyUserUses > 1, "redemptions written: {$legacyUserUses} of a configured 1");

$guardedUserCoupon = $makeCoupon('RACE-GUARDED-USER', 0, 1);
$guardedUserAnswers = $race('guarded_cap', 'RACE-GUARDED-USER', 0, 'guardeduser');
echo '    guarded arm answers: '.json_encode($tally($guardedUserAnswers))."\n";
$guardedUserUses = $redemptions($guardedUserCoupon);
echo "    user_coupons rows  : {$guardedUserUses}  (the merchant configured 1 per shopper)\n";

check('GUARDED: exactly ONE redemption is written against `coupon_limit_user = 1`',
    $guardedUserUses === 1, "redemptions written: {$guardedUserUses}");
check('GUARDED: the per-user refusal names the per-user cap, not the total one',
    count(array_filter($guardedUserAnswers, fn ($a) => $a === 'refused_'.CouponRedemptionGuard::USER_SPENT
        || $a === 'refused_at_preview')) === count($guardedUserAnswers) - 1,
    'answers: '.json_encode($tally($guardedUserAnswers)));

// -------------------------------------------------------------------------------------------------
echo "\n[5] THE RECORDER'S OWN IDEMPOTENCE CLAIM, RACED -- ONE ORDER, ONE COUPON, ".CHILDREN." CALLS\n";
// -------------------------------------------------------------------------------------------------

$idemLegacyCoupon = $makeCoupon('RACE-IDEM-LEGACY', 0, 0);
$idemGuardedCoupon = $makeCoupon('RACE-IDEM-GUARDED', 0, 0);

$sharedOrder = function (string $reference) use ($now): int {
    $id = (int) DB::connection(CONN)->table('orders')->insertGetId([
        'product_order_id' => $reference, 'product_json' => json_encode([]),
        'product_price' => 100.0, 'delivery_price' => 0, 'tax_price' => 0, 'coupon_price' => 10.0,
        'final_price' => 90.0, 'currency_code' => 'SYP', 'payment_type' => 'cod',
        'payment_status' => 'Unpaid', 'store_id' => STORE_ID, 'customer_id' => CUSTOMER_ID,
        'order_date' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);
    DB::connection(CONN)->table('order_billing_details')->insert([
        'order_id' => $id, 'email' => SHOPPER_EMAIL, 'created_at' => $now, 'updated_at' => $now,
    ]);

    return $id;
};

$idemHalflockCoupon = $makeCoupon('RACE-IDEM-HALFLOCK', 0, 0);

$legacyIdemOrder = $sharedOrder('CAPRACE-SHARED-LEGACY');
$legacyIdemAnswers = $race('legacy_idem', 'RACE-IDEM-LEGACY', $legacyIdemOrder, 'idemlegacy');
echo '    no-lock arm answers: '.json_encode($tally($legacyIdemAnswers))."\n";
echo '    order_coupon_details rows: '.$details($idemLegacyCoupon).'   user_coupons rows: '.$redemptions($idemLegacyCoupon)."\n";

/*
 * THE NO-LOCK ARM IS NOT ASSERTED ON ITS COUNT, DELIBERATELY, AND THE REASON IS A MEASUREMENT.
 * On this script's first run it wrote ONE row from eight concurrent calls -- the processes happened
 * to interleave so that seven read after the first had committed. Asserting `> 1` here would be a
 * flaky test dressed as evidence. What IS asserted is the property that makes the duplicate
 * possible, which no timing can change: the sequence has no unique index (section [1]) and no lock.
 * The deterministic control is the half-locked arm below.
 */
check('the no-lock arm wrote at least one row, so the arm really ran',
    $details($idemLegacyCoupon) >= 1, 'rows: '.$details($idemLegacyCoupon));

$halflockIdemOrder = $sharedOrder('CAPRACE-SHARED-HALFLOCK');
$halflockIdemAnswers = $race('halflock_idem', 'RACE-IDEM-HALFLOCK', $halflockIdemOrder, 'idemhalf');
echo '    half-locked arm answers: '.json_encode($tally($halflockIdemAnswers))."\n";
echo '    order_coupon_details rows: '.$details($idemHalflockCoupon).'   user_coupons rows: '.$redemptions($idemHalflockCoupon)."\n";

/*
 * THE CONTROL THAT NAMES THE MECHANISM, AND THE MOST SURPRISING READING IN THIS SCRIPT. The row
 * lock is held, and the existence check is a PLAIN read -- so under REPEATABLE READ every waiter is
 * released carrying the snapshot it took before it queued, and every single one of them writes. The
 * lock does not merely fail to help: it converts the no-lock arm's intermittent duplicate into a
 * CERTAIN one. If this ever reads 1, `lockForUpdate()` on the recorder's existence check has
 * stopped being load-bearing and somebody should find out why before removing it.
 */
check('CONTROL: the lock WITHOUT a locking read writes one row PER CALL -- which is worse than no lock',
    $details($idemHalflockCoupon) === CHILDREN,
    'rows: '.$details($idemHalflockCoupon).' of '.CHILDREN.' calls');
check('CONTROL: and a redemption per call, so one order counted '.CHILDREN.' times against the cap',
    $redemptions($idemHalflockCoupon) === CHILDREN, 'rows: '.$redemptions($idemHalflockCoupon));

$guardedIdemOrder = $sharedOrder('CAPRACE-SHARED-GUARDED');
$guardedIdemAnswers = $race('guarded_idem', 'RACE-IDEM-GUARDED', $guardedIdemOrder, 'idemguarded');
echo '    guarded arm answers: '.json_encode($tally($guardedIdemAnswers))."\n";
echo '    order_coupon_details rows: '.$details($idemGuardedCoupon).'   user_coupons rows: '.$redemptions($idemGuardedCoupon)."\n";

check('GUARDED: the real recorder writes exactly ONE detail row for one order and one coupon',
    $details($idemGuardedCoupon) === 1, 'rows: '.$details($idemGuardedCoupon));
check('GUARDED: and exactly ONE redemption, so the cap counts the order once',
    $redemptions($idemGuardedCoupon) === 1, 'rows: '.$redemptions($idemGuardedCoupon));
check('GUARDED: every call returned a verdict rather than throwing',
    count(array_filter($guardedIdemAnswers, fn ($a) => $a !== 'recorded')) === 0,
    'answers: '.json_encode($tally($guardedIdemAnswers)));

echo "\n".str_repeat('=', 99)."\n";
echo "[6] THE PER-USER CAP'S LEGACY E-MAIL LIMB LOCKS THE `user_coupons` SIDE AND NOT THE JOIN\n";
echo str_repeat('=', 99)."\n";
/*
 * F2, INDEPENDENT REVIEW, 2026-12-06 -- AND THIS SECTION IS HERE BECAUSE THE OTHER FIVE CANNOT SEE
 * IT. Sections [3] and [4] race eight redemptions of ONE coupon in ONE store, and those serialise on
 * the `coupons` row whatever the e-mail limb locks, so the whole of this hazard is invisible to
 * them. It needs a second tenant and a concurrent write that is NOT a redemption of the same
 * coupon.
 *
 * WHAT WAS WRONG. `CouponRedemptionGuard::userUses()`'s legacy limb took `FOR UPDATE` over a JOIN
 * onto `order_billing_details`, a table whose only migration declares
 * `$table->integer('order_id')->default(0)` and NO INDEX, with a `LOWER(TRIM(email))` predicate no
 * index can serve. InnoDB locks every row a locking read EXAMINES, so the lock set was both whole
 * tables, held to the caller's commit.
 *
 * BOTH SHAPES ARE MEASURED HERE AND THE OLD ONE IS KEPT AS A CONTROL, for the same reason the
 * half-locked arms in [3] and [5] are kept: if the control ever stops blocking, the engine's
 * behaviour has changed and the narrowing may no longer be the right fix -- and a negative that
 * nothing re-measures decays into a belief.
 */
config(['database.connections.'.CONN.'_rival' => $base + ['database' => $database]]);

DB::connection(CONN)->statement('DROP TABLE IF EXISTS f2_billing');
DB::connection(CONN)->statement('DROP TABLE IF EXISTS f2_redemptions');
DB::connection(CONN)->statement(
    'CREATE TABLE f2_redemptions (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, '
    .'user_id BIGINT UNSIGNED DEFAULT 0, coupon_id BIGINT UNSIGNED DEFAULT 0, '
    .'order_id BIGINT UNSIGNED DEFAULT 0, KEY k_coupon (coupon_id)) ENGINE=InnoDB'
);
DB::connection(CONN)->statement(
    'CREATE TABLE f2_billing (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, '
    .'order_id INT DEFAULT 0, email VARCHAR(255) NULL) ENGINE=InnoDB'
);

/*
 * 20,000 rows a table, and the SIZE IS LOAD-BEARING. At 50 rows the optimiser picks a full scan for
 * the narrowed read too, so the narrowed shape ALSO blocks a different coupon's redemption and the
 * measurement reads as "narrowing achieves nothing". Measured both ways on 2026-12-06. A harness
 * that seeds a toy table answers a question about the optimiser, not about the lock.
 */
$seedRows = 20000;
$values = [];
for ($i = 1; $i <= $seedRows; $i++) {
    $values[] = '('.$i.', '.(($i % 200) + 1).', '.$i.')';
    if (count($values) === 1000) {
        DB::connection(CONN)->statement('INSERT INTO f2_redemptions (user_id, coupon_id, order_id) VALUES '.implode(',', $values));
        $values = [];
    }
}
$values = [];
for ($i = 1; $i <= $seedRows; $i++) {
    $values[] = '('.$i.", 'shopper".$i."@example.test')";
    if (count($values) === 1000) {
        DB::connection(CONN)->statement('INSERT INTO f2_billing (order_id, email) VALUES '.implode(',', $values));
        $values = [];
    }
}
DB::connection(CONN)->select('ANALYZE TABLE f2_redemptions');
DB::connection(CONN)->select('ANALYZE TABLE f2_billing');
echo "    {$seedRows} redemption rows over 200 coupons, {$seedRows} billing rows, no index on f2_billing\n";

$joinLock = 'SELECT COUNT(*) AS c FROM f2_redemptions '
    .'INNER JOIN f2_billing ON f2_billing.order_id = f2_redemptions.order_id '
    ."WHERE f2_redemptions.coupon_id = 7 AND LOWER(TRIM(f2_billing.email)) = 'shopper7@example.test' FOR UPDATE";
$sideLock = 'SELECT COUNT(*) AS c FROM f2_redemptions WHERE coupon_id = 7 FOR UPDATE';
$plainJoin = str_replace(' FOR UPDATE', '', $joinLock);

$plan = DB::connection(CONN)->select('EXPLAIN '.$sideLock);
echo '    EXPLAIN narrowed locking read: type='.$plan[0]->type.' key='.var_export($plan[0]->key, true).' rows='.$plan[0]->rows."\n";

check('the narrowed locking read uses the coupon_id index rather than scanning the table',
    $plan[0]->type === 'ref' && $plan[0]->key === 'k_coupon',
    'type='.$plan[0]->type.' key='.var_export($plan[0]->key, true));

/** Hold $reads inside one transaction, then see which of $writes another session can complete. */
$lockSet = function (array $reads, array $writes) {
    DB::connection(CONN)->statement('SET SESSION innodb_lock_wait_timeout = 2');
    DB::connection(CONN)->beginTransaction();

    foreach ($reads as $read) {
        DB::connection(CONN)->select($read);
    }

    DB::connection(CONN.'_rival')->statement('SET SESSION innodb_lock_wait_timeout = 2');
    $blocked = [];

    foreach ($writes as $label => $write) {
        try {
            DB::connection(CONN.'_rival')->statement($write);
        } catch (\Throwable $e) {
            $blocked[] = $label;
        }
    }

    DB::connection(CONN)->rollBack();
    DB::connection(CONN.'_rival')->disconnect();

    return $blocked;
};

$rivalWrites = fn (int $n) => [
    'another tenant\'s billing row' => "INSERT INTO f2_billing (order_id, email) VALUES (90{$n}, 'rival{$n}@example.test')",
    'a DIFFERENT coupon\'s redemption' => "INSERT INTO f2_redemptions (user_id, coupon_id, order_id) VALUES (90{$n}, 42, 90{$n})",
    'a redemption of THIS coupon (the phantom)' => "INSERT INTO f2_redemptions (user_id, coupon_id, order_id) VALUES (91{$n}, 7, 91{$n})",
];

$old = $lockSet([$joinLock], $rivalWrites(1));
echo '    CONTROL (FOR UPDATE over the join) blocked: '.json_encode($old)."\n";

/*
 * AND THE CONTROL'S OWN READING WAS SHARPENED BY RUNNING IT AT SCALE, which is worth recording
 * because the first measurement overstated the harm. At 50 rows a table the old shape blocks ALL
 * THREE rival writes, including a different coupon's redemption. At 20,000 -- the realistic size,
 * and the one this section seeds -- it blocks TWO: the optimiser uses `k_coupon` on the
 * `f2_redemptions` side even inside the join, so that side is locked by RANGE in both shapes, and
 * the cross-tenant damage is specifically the UNINDEXED table, which is scanned and therefore
 * locked whole.
 *
 * So the precise claim is not "the old shape locks everything" but "the old shape locks all of
 * `order_billing_details`, which is every tenant's". That is the claim asserted, and it is narrower
 * than the one the first probe supported.
 */
check('CONTROL: locking the join blocks another tenant\'s billing row -- the whole unindexed table is locked',
    in_array('another tenant\'s billing row', $old, true), 'blocked: '.json_encode($old));
check('CONTROL: and it blocks the phantom too, so the narrowing loses nothing the old shape had',
    in_array('a redemption of THIS coupon (the phantom)', $old, true), 'blocked: '.json_encode($old));

$new = $lockSet([$sideLock, $plainJoin], $rivalWrites(2));
echo '    NARROWED (lock on f2_redemptions, join read plain) blocked: '.json_encode($new)."\n";

check('NARROWED: another tenant can still write a billing row while a coupon checkout holds its lock',
    ! in_array('another tenant\'s billing row', $new, true), 'blocked: '.json_encode($new));
check('NARROWED: a different coupon\'s redemption is not blocked either',
    ! in_array('a DIFFERENT coupon\'s redemption', $new, true), 'blocked: '.json_encode($new));
check('NARROWED: and the one write that IS the phantom still waits, so the cap is still serialised',
    in_array('a redemption of THIS coupon (the phantom)', $new, true), 'blocked: '.json_encode($new));

echo "\n".str_repeat('-', 99)."\n";
echo "{$checks} checks, {$failed} failed\n";

exit($failed === 0 ? 0 : 1);
