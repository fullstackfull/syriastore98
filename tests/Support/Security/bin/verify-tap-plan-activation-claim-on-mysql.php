#!/usr/bin/env php
<?php

/**
 * `GAP-326` — ONE CAPTURED TAP CHARGE, N SIMULTANEOUS ARRIVALS: HOW MANY PLANS?
 * =================================================================================================
 *
 * WHY THIS SCRIPT EXISTS, AND IT IS THE HALF OF `GAP-326` THAT NO TEST IN THIS REPOSITORY CAN
 * MEASURE.
 *
 * The row says *"one captured charge can activate unlimited plans"*. That is a COUNTING claim, and
 * a counting claim has two shapes: the SEQUENTIAL replay (arrive, finish, arrive again) and the
 * CONCURRENT one (arrive N times at once). The sequential half is closed and thoroughly driven on
 * SQLite — `PlanActivationReplayGuardTest`, `TapPlanChargeBindingTest`,
 * `TapPlanReturnWithNoChargeIdTest`, `PlanReturnReplayCensusTest`. **The concurrent half cannot be
 * driven there at all**: `phpunit.xml` runs SQLite `:memory:`, which is a single writer, and
 * `lockForUpdate()` compiles to nothing on it — CLAUDE.md §1 states both, and section [2] below
 * re-measures them in this process rather than quoting them.
 *
 * So the whole of this rail's concurrency behaviour is, in the suite, an untested assumption. This
 * script is the instrument that is not.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT THE RAIL ACTUALLY DOES, AND WHICH CONTROL IS LOAD-BEARING UNDER CONCURRENCY
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `TapPaymnetController::planGetTapStatus()` (route name `plan.get.tap.status`) runs, in order:
 *
 *   1. `GuardsPlanActivation::refusePlanActivationReplay('Tap', $tapChargeId, $plan, $user)` —
 *      a plain `SELECT` over `plan_orders` keyed on (`payment_type`, `txn_id`), above the outbound
 *      call;
 *   2. `TapChargeCapture::isCaptured()` over the provider's answer — not reachable here and not
 *      part of the claim (no credential, and this container must make no call to a payment host);
 *   3. `PlanPurchaseIntent::verifyAndConsume()` when Tap reported an amount, else
 *      `consumeForPlanBinding()` — ONE conditional `UPDATE … WHERE status = 'pending'`;
 *   4. `new PlanOrder` with `txn_id = $tapChargeId`, then `User::assignPlan()`.
 *
 * **Step 1 IS NOT A CONCURRENCY CONTROL AND THE HANDLER'S OWN COMMENT CALLS IT "ONE CHARGE, ONE
 * ACTIVATION".** That sentence is true of a replay and false of a race: a plain read answers
 * whatever is committed when it runs, so every racer that reads before the first writer commits
 * proceeds — measured, between 3 and all 8 plan orders of a logical 1 at 8 arrivals. Step 3 is
 * the control that actually holds, because a single conditional `UPDATE` is atomic on the row it matches and exactly
 * one of N can move the intent off `pending` — measured, 1 of 1 with no lookup in front of it. Arms
 * B and C below are that distinction, one variable apart.
 *
 * THAT IS THE REASON TO KEEP THIS ON THE ROSTER rather than run it once. A future reader meeting
 * step 1's comment, or noticing that `plan_purchase_intents` is a development-and-test-only table
 * (D-31, D-15 condition 9), could reasonably conclude the intent is removable scaffolding beside a
 * "real" replay guard. It is the opposite: the intent is the only thing standing between one charge
 * and N subscriptions when two tabs, a double-click or a retrying proxy deliver the same return at
 * once, and nothing in CI would say so.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT IT ESTABLISHES, BY EXECUTION
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   [1] THE STRUCTURAL PREMISE. `plan_orders` has NO unique index on `txn_id` (nor on
 *       (`payment_type`,`txn_id`)), so the engine refuses nothing on the reference and the whole
 *       control is application code; `plan_purchase_intents.reference` IS unique, which is what
 *       makes "one intent per charge id" structural rather than hopeful; and an `UPDATE` writing
 *       values a row already holds reports ZERO affected rows, which is an incidental second
 *       protection for the claim and must not be mistaken for the control.
 *   [2] WHY THE SUITE IS BLIND. `lockForUpdate()` compiles to `for update` on MySQL and to nothing
 *       at all on SQLite, measured off the same builder in one process.
 *   [3] THE RACE, 8 children through a filesystem barrier, seven arms:
 *         A `unguarded`        — the pre-`GAP-440` shape: no lookup, no claim. MUST over-write, or
 *                                the race is not being produced and B–G prove nothing.
 *         B `lookup_only`      — step 1 ALONE. The `plan_orders` replay lookup, raced.
 *         C `intent_only`      — step 3 ALONE. B and C differ in exactly one control, so together
 *                                they ATTRIBUTE the outcome rather than inferring it.
 *         D `read_then_lock`   — a plain read, THEN `lockForUpdate()`, then step 1's plain lookup:
 *                                the shape CLAUDE.md §1 records on the coupon rail, kept here as a
 *                                permanent control so nobody "fixes" a race by adding a lock. It
 *                                admits EVERY arrival — the same count arm A writes, so the lock
 *                                buys nothing. CLAUDE.md's coupon measurement of that shape as
 *                                *worse* than no guard (8 against 5) is **not reproduced here and
 *                                not claimed**: arm A writes unconditionally on this rail, so it
 *                                has no "lose by luck" case to be worse than.
 *         E `lock_first`       — the same with nothing read before the lock. **Reported, not
 *                                asserted**: it writes one, by an ordering accident D refutes.
 *         F `guarded_amount`   — the shipped sequence with `verifyAndConsume()` (Tap reported an
 *                                amount). Exactly one plan order, seven refusals.
 *         G `guarded_noamount` — the shipped sequence with `consumeForPlanBinding()` (Tap reported
 *                                none). The handler chooses between F and G at run time off the
 *                                provider's body, so both branches are raced.
 *   [4] THE TWO THINGS THE FIX MUST NOT COST: a legitimate FIRST activation is still admitted, and
 *       a SEQUENTIAL replay is still refused — on the engine production runs, not only on SQLite.
 *       Then INDEPENDENCE, measured in BOTH directions, because "neither control is removable"
 *       needs both: with the recorded `plan_orders` row deleted the spent intent still refuses,
 *       and with the intent deleted the recorded row still refuses.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * MUTATION EVIDENCE — IT CATCHES A REGRESSION IN THE REAL CLAIM, AND ONE ARM SURVIVED
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Measured 2026-12-14: with `->where('status', self::PENDING)` deleted from `PlanPurchaseIntent`
 * (9 occurrences, both claim sites and their siblings), this script exits 1 — **arm F wrote 2 plan
 * orders** for one charge and both of its checks went red. So the instrument is sensitive to the
 * thing it reports on, which is the question a green harness cannot answer about itself.
 *
 * **ARMS C AND G SURVIVED THE MUTATION, AND THE REASON IS A MEASUREMENT RATHER THAN LUCK** — it is
 * the `UPDATE`-affected-rows fact checked in section [1]. With the predicate gone, a second claim
 * still writes the values the row already holds, so MySQL reports zero changed rows and
 * `$claimed !== 1` refuses it anyway. That holds only while every racer writes an identical
 * `consumed_at`/`updated_at`, which is `now()` at one-second granularity: arm F's arrivals are
 * spread by the lookup in front of them, straddled a second boundary, and the mutation showed.
 *
 * Two things follow and both are the point of writing it down. The designed control is NOT
 * redundant beside that accident — the accident is what disappears first. And a reader reporting
 * "arm C passes, so the claim is fine" would be reading a second-granularity timestamp, not a
 * guard.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT IT DOES NOT CLAIM
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * It does not run the controller. The route needs a session, the Tap `Payment` object is
 * constructed with `new` inside the method, and `getCharge()` is a live cURL on `api.tap.company` —
 * CLAUDE.md §3 records a lane that really sent a fabricated bearer token to a payment host from
 * this container, so **no arm here touches the network**. It drives the rail's own classes in the
 * rail's own order: `GuardsPlanActivation::refusePlanActivationReplay()` and
 * `App\Services\PlanPurchaseIntent`, against the real migrated schema.
 *
 * It passes the buyer's ID rather than the `User` model to the replay guard, which makes
 * `$ssCanRepair` false and keeps `assignPlan()` out of the measurement. The repair arm writes no
 * `plan_orders` row and grants no second subscription, so the counts here are unchanged by its
 * absence; `PlanActivationReplayGuardTest` is what drives the repair, bound period and all.
 *
 * It makes no claim about production's `plan_orders`. That table dates from 2023, the migrations
 * are not the schema, and incident #120 forbids restoring a copy here.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * HOW TO RUN
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   apt-get update && apt-get install -y mariadb-server && service mariadb start
 *   TAPCLAIM_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   php tests/Support/Security/bin/verify-tap-plan-activation-claim-on-mysql.php
 *
 * MariaDB's `root` authenticates over the UNIX SOCKET here, so PDO over 127.0.0.1 answers
 * "Access denied for user 'root'@'localhost'" and reads like a credentials problem when it is a
 * transport one. Pass the socket.
 *
 * ONE PHP PROCESS PER WORKTREE WHILE THIS RUNS. It spawns children that boot the application out of
 * this worktree and share its `storage/framework/cache/`; `run-mysql-verifications.sh`'s header
 * records a sibling harness killed mid-race by a concurrent Feature suite flushing that directory,
 * which reported as a failed concurrency test — the worst possible disguise.
 *
 * It creates and drops its own database and refuses a name containing neither 'tapclaim' nor
 * 'verify'. NEVER POINT IT AT A DEVELOPMENT OR PRODUCTION SERVER.
 *
 * Exit code 0 means every check held.
 */

require __DIR__.'/../../../../vendor/autoload.php';

$app = require_once __DIR__.'/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Plan;
use App\Services\PlanPurchaseIntent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

config(['cache.default' => 'array']);

const CONN = 'tapclaim';
const USER_ID = 9601;
const PLAN_ID = 9611;
const CHILDREN = 8;
const CHARGE = 'chg_TS0_RACED_CAPTURE';
const PRICE = '499.0000';
const CURRENCY = 'USD';

/*
 * HOW MANY TIMES A NEGATIVE CONTROL MAY BE DRIVEN BEFORE ITS SILENCE IS THE VERDICT.
 *
 * The three arms below assert "MORE THAN ONE", and that claim is EXISTENTIAL: there exists an
 * interleaving in which the unguarded shape admits a duplicate. A run in which the window never
 * opens does not refute it -- it fails to put the question. CI measured exactly that on
 * `5d4cc81ae`: arm A wrote 8 of a logical 1 and arm D wrote 8, so the race WAS produced on that
 * machine, while arm B happened to serialise and wrote 1, and the job went red against correct
 * code. A single drive of an existential claim is an instrument defect, not a finding.
 *
 * So each of RACE_DEPENDENT is driven until it over-writes, up to RACE_ATTEMPTS times, and EVERY
 * attempt's count is printed. This does not weaken the assertion: one over-write is the whole
 * claim, and if no attempt over-writes the check still FAILS -- with a message saying that the
 * decision window never opened on this machine, which is a fact about scheduling and not evidence
 * that the lookup has become safe. The arms that assert "EXACTLY ONE" (C, F, G) are driven ONCE
 * and their `=== 1` stays hard: a retry there would hide a duplicate behind a luckier run, which
 * is the opposite of what these arms are for.
 */
const RACE_ATTEMPTS = 6;
const RACE_DEPENDENT = ['unguarded', 'lookup_only', 'read_then_lock'];

$socket = getenv('TAPCLAIM_MYSQL_SOCKET') ?: (getenv('SEC13_MYSQL_SOCKET') ?: '');
$host = getenv('TAPCLAIM_MYSQL_HOST') ?: (getenv('SEC13_MYSQL_HOST') ?: '127.0.0.1');
$port = getenv('TAPCLAIM_MYSQL_PORT') ?: (getenv('SEC13_MYSQL_PORT') ?: '3306');
$username = getenv('TAPCLAIM_MYSQL_USERNAME') ?: (getenv('SEC13_MYSQL_USERNAME') ?: 'root');
$password = getenv('TAPCLAIM_MYSQL_PASSWORD');
$password = $password === false || $password === '' ? (getenv('SEC13_MYSQL_PASSWORD') ?: '') : $password;

$base = [
    'driver' => 'mysql', 'host' => $host, 'port' => $port, 'unix_socket' => $socket,
    'username' => $username, 'password' => $password, 'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'prefix_indexes' => true,
    // The production setting (config/database.php ships `strict => false` for `mysql`). Keeping it
    // means a column this rail omits is coerced here exactly as it would be on the live server,
    // which is the point of running on a real engine at all.
    'strict' => false,
    'engine' => null,
];

/**
 * THE RAIL'S OWN REPLAY GUARD, REACHED WITHOUT A CONTROLLER.
 *
 * The trait's methods are `protected`, so a controller would otherwise have to be constructed to
 * reach them — and `TapPaymnetController`'s constructor-free handler is not the subject here, the
 * guard is. This exposes the trait VERBATIM: no override, no reimplementation. A second copy of the
 * guard would make this script measure the copy.
 */
final class TapClaimGuardProbe
{
    use App\Http\Controllers\Concerns\GuardsPlanActivation;

    public function replay(string $type, $reference, $plan, $userId)
    {
        return $this->refusePlanActivationReplay($type, $reference, $plan, $userId);
    }
}

// =================================================================================================
// A CHILD RUN. The parent re-execs this file with TAPCLAIM_CHILD set; each child boots the real
// framework, connects on its own, waits on a filesystem barrier, and prints ONE line.
// =================================================================================================

$childRole = getenv('TAPCLAIM_CHILD') ?: '';

if ($childRole !== '') {
    config(['database.connections.'.CONN => $base + ['database' => getenv('TAPCLAIM_DB')]]);
    config(['database.default' => CONN]);
    DB::setDefaultConnection(CONN);

    $gate = (string) getenv('TAPCLAIM_GATE');
    $seq = (string) getenv('TAPCLAIM_SEQ');
    $connection = DB::connection(CONN);

    // Warm the connection, the autoloading and the plan read BEFORE announcing readiness, so the
    // barrier measures contention on the decision rather than whoever finished booting first.
    $connection->getPdo();
    $plan = Plan::withoutGlobalScopes()->find(PLAN_ID);
    class_exists(PlanPurchaseIntent::class);
    $probe = new TapClaimGuardProbe();

    /**
     * STEP 4, VERBATIM IN SHAPE: the row `planGetTapStatus()` writes on a verified capture.
     * `order_id` is fresh per arrival because the handler's is (`uniqid()`), which is precisely why
     * `plan_orders`' unique key on that column refuses nothing here — section [1] measures it.
     */
    $writePlanOrder = function () use ($connection, $seq): void {
        $now = date('Y-m-d H:i:s');
        $connection->table('plan_orders')->insert([
            'order_id' => strtoupper('TAPRACE'.$seq.getmypid().bin2hex(random_bytes(4))),
            'name' => 'Raced merchant',
            'card_number' => '', 'card_exp_month' => '', 'card_exp_year' => '',
            'plan_name' => 'Raced plan', 'plan_id' => PLAN_ID,
            'price' => PRICE, 'price_currency' => CURRENCY,
            'payment_type' => 'Tap', 'payment_status' => 'success',
            'txn_id' => CHARGE, 'receipt' => '', 'user_id' => USER_ID,
            'created_at' => $now, 'updated_at' => $now,
        ]);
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
        if ($childRole === 'unguarded') {
            /* THE PRE-`GAP-440` SHAPE. Nothing is consulted; the row is written. */
            $writePlanOrder();
            $verdict = 'activated';
        } elseif ($childRole === 'lookup_only') {
            /* STEP 1 ALONE — the sequential replay guard, with no intent claim behind it. */
            $refusal = $probe->replay('Tap', CHARGE, $plan, USER_ID);

            if ($refusal !== null) {
                $verdict = 'refused-by-lookup';
            } else {
                $writePlanOrder();
                $verdict = 'activated';
            }
        } elseif ($childRole === 'intent_only') {
            /*
             * THE INTENT CLAIM ALONE, with no `plan_orders` lookup in front of it. This is the
             * one-variable complement to `lookup_only`: the two arms differ in exactly which of the
             * rail's two controls is present, so the comparison ATTRIBUTES the race's outcome
             * instead of inferring it from the shipped sequence, where whichever control happens to
             * answer first varies with timing.
             */
            [$state] = PlanPurchaseIntent::verifyAndConsume(
                'Tap', CHARGE, USER_ID, PRICE, CURRENCY, CHARGE
            );

            if ($state !== PlanPurchaseIntent::VERIFIED) {
                $verdict = 'refused-by-intent('.$state.')';
            } else {
                $writePlanOrder();
                $verdict = 'activated';
            }
        } elseif ($childRole === 'read_then_lock') {
            /*
             * THE SHAPE CLAUDE.md §1 NAMES, AND THE FIRST DRAFT OF THIS ARM GOT IT WRONG IN A WAY
             * WORTH KEEPING. It locked the parent row as the transaction's FIRST statement and then
             * read plainly, and that wrote exactly ONE -- see `lock_first` below. The broken shape
             * is not "lock, then count": it is **read, then lock, then count**.
             *
             * Under InnoDB's REPEATABLE READ the transaction's read view is created by its first
             * CONSISTENT (non-locking) read; a locking read creates none. So a plain read taken
             * BEFORE the lock pins the snapshot, every waiter then wakes holding a pre-queue view,
             * and the plain lookup answers "no prior row" however long it waited. That is exactly
             * the ordering CLAUDE.md records for the coupon rail -- *"the snapshot is pinned by
             * whatever the caller read FIRST (`Coupon::findByExactCode()` there), so re-ordering the
             * lock cannot fix it"* -- and this arm reproduces it: read the plan plainly, lock it,
             * then consult `plan_orders`.
             */
            $connection->transaction(function () use ($connection, $probe, $plan, $writePlanOrder, &$verdict) {
                $connection->table('plans')->where('id', PLAN_ID)->get();          // pins the read view
                $connection->table('plans')->where('id', PLAN_ID)->lockForUpdate()->get();

                $refusal = $probe->replay('Tap', CHARGE, $plan, USER_ID);

                if ($refusal !== null) {
                    $verdict = 'refused-by-lookup';
                } else {
                    $writePlanOrder();
                    $verdict = 'activated';
                }
            });
        } elseif ($childRole === 'lock_first') {
            /*
             * THE SAME SHAPE WITH NOTHING READ BEFORE THE LOCK. Measured, reported, and explicitly
             * NOT ENDORSED: it writes one, and it does so by accident. One unrelated plain read
             * anywhere earlier in the transaction re-breaks it, which is what `read_then_lock`
             * measures, and no reviewer reading a handler can see which of the two a call site is.
             * It is here so the pair is visible together; the control a money path should rest on
             * is the conditional UPDATE, not an ordering nobody can audit.
             */
            $connection->transaction(function () use ($connection, $probe, $plan, $writePlanOrder, &$verdict) {
                $connection->table('plans')->where('id', PLAN_ID)->lockForUpdate()->get();

                $refusal = $probe->replay('Tap', CHARGE, $plan, USER_ID);

                if ($refusal !== null) {
                    $verdict = 'refused-by-lookup';
                } else {
                    $writePlanOrder();
                    $verdict = 'activated';
                }
            });
        } elseif ($childRole === 'guarded_amount' || $childRole === 'guarded_noamount') {
            /* THE SHIPPED SEQUENCE. Step 1, then step 3's conditional UPDATE, then step 4. */
            $refusal = $probe->replay('Tap', CHARGE, $plan, USER_ID);

            if ($refusal !== null) {
                $verdict = 'refused-by-lookup';
            } else {
                if ($childRole === 'guarded_amount') {
                    [$state, , $reason] = PlanPurchaseIntent::verifyAndConsume(
                        'Tap', CHARGE, USER_ID, PRICE, CURRENCY, CHARGE
                    );
                } else {
                    [$state, , $reason] = PlanPurchaseIntent::consumeForPlanBinding(
                        'Tap', CHARGE, USER_ID, CHARGE
                    );
                }

                if ($state !== PlanPurchaseIntent::VERIFIED) {
                    $verdict = 'refused-by-intent('.$state.')';
                } else {
                    $writePlanOrder();
                    $verdict = 'activated';
                }
            }
        } else {
            $verdict = 'unknown-role('.$childRole.')';
        }
    } catch (\Throwable $theChildFailed) {
        $verdict = 'threw('.substr(str_replace("\n", ' ', $theChildFailed->getMessage()), 0, 160).')';
    }

    echo $verdict."\n";

    exit(0);
}

// =================================================================================================
// THE PARENT.
// =================================================================================================

$database = getenv('TAPCLAIM_MYSQL_DATABASE') ?: ('tapclaim_verify_'.bin2hex(random_bytes(4)));

if (! str_contains($database, 'verify') && ! str_contains($database, 'tapclaim')) {
    fwrite(STDERR, "  [FAIL] refusing the database name '{$database}': it must contain 'verify' or 'tapclaim'.\n"
        ."         This script issues DROP DATABASE.\n");
    exit(2);
}

$checks = 0;
$failed = 0;

/*
 * A THROW IS A `[FAIL]` AND A NON-ZERO EXIT. `verify-coupon-redemption-cap-on-mysql` measured the
 * alternative on its own first run: an uncaught `QueryException` in the fixture was rendered by the
 * framework's handler and the process still exited 0, so the roster -- which reads `[FAIL]` lines
 * and the exit code -- would have recorded a harness that died halfway as a clean run.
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

echo "GAP-326 -- ONE CAPTURED TAP CHARGE, ".CHILDREN." SIMULTANEOUS ARRIVALS, AGAINST A REAL MySQL\n";
echo str_repeat('=', 99)."\n";

try {
    $version = DB::connection(CONN.'_root')->selectOne('SELECT VERSION() AS v')->v;
    $globalMode = DB::connection(CONN.'_root')->selectOne('SELECT @@GLOBAL.sql_mode AS m')->m;
    $isolation = DB::connection(CONN.'_root')->selectOne('SELECT @@GLOBAL.tx_isolation AS i')->i ?? 'unknown';
} catch (\Throwable $e) {
    check('a MySQL server is reachable with the credentials given', false, $e->getMessage());
    echo "\n  Pass TAPCLAIM_MYSQL_SOCKET (MariaDB's root authenticates by socket, so TCP answers\n"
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
echo "@@SESSION.sql_mode: {$sessionMode}   <- `strict => false`, the production setting\n";
echo "isolation (global): {$isolation}\n";
echo "children per race : ".CHILDREN."\n";
echo "negative controls : ".implode(', ', RACE_DEPENDENT)."  (driven until one over-writes, "
    .RACE_ATTEMPTS." attempts max)\n";
echo str_repeat('-', 99)."\n";

$migrateExit = 1;

try {
    $migrateExit = $app->make(Illuminate\Contracts\Console\Kernel::class)
        ->call('migrate', ['--force' => true, '--database' => CONN]);
} catch (\Throwable $e) {
    check('the real migrations run against MySQL', false, $e->getMessage());
}

check('the real migrations run against MySQL (exit 0)', $migrateExit === 0);

foreach (['plans', 'users', 'plan_orders', 'plan_purchase_intents'] as $table) {
    check("`{$table}` exists after migrate", Schema::connection(CONN)->hasTable($table));
}

// -------------------------------------------------------------------------------------------------
echo "\n[1] THE STRUCTURAL PREMISE -- WHAT THE ENGINE REFUSES AND WHAT IT DOES NOT\n";
// -------------------------------------------------------------------------------------------------

$indexesOf = function (string $table) use ($database): array {
    $rows = DB::connection(CONN)->select('SHOW INDEX FROM `'.$table.'`');
    $byName = [];

    foreach ($rows as $row) {
        $byName[$row->Key_name]['unique'] = ((int) $row->Non_unique) === 0;
        $byName[$row->Key_name]['columns'][(int) $row->Seq_in_index] = $row->Column_name;
    }

    foreach ($byName as $name => $spec) {
        ksort($byName[$name]['columns']);
    }

    return $byName;
};

$planOrderIndexes = $indexesOf('plan_orders');
$uniqueOnTxn = false;

foreach ($planOrderIndexes as $spec) {
    if ($spec['unique'] && in_array('txn_id', $spec['columns'], true)) {
        $uniqueOnTxn = true;
    }
}

check('`plan_orders` carries NO unique index on `txn_id` -- so the engine refuses nothing on the '
    .'provider reference and the entire control is application code',
    $uniqueOnTxn === false,
    'indexes: '.implode(', ', array_map(
        static fn ($n, $s) => $n.'('.implode('+', $s['columns']).')'.($s['unique'] ? ' UNIQUE' : ''),
        array_keys($planOrderIndexes), $planOrderIndexes
    )));

$uniqueOnOrderId = false;

foreach ($planOrderIndexes as $spec) {
    if ($spec['unique'] && $spec['columns'] === [1 => 'order_id']) {
        $uniqueOnOrderId = true;
    }
}

check('`plan_orders.order_id` IS unique -- the key that refuses a replay on the rails writing a '
    .'CONSTANT order id, and which cannot help Tap because `planGetTapStatus()` mints a fresh '
    .'`uniqid()` per arrival',
    $uniqueOnOrderId);

$intentIndexes = $indexesOf('plan_purchase_intents');
$uniqueOnReference = false;

foreach ($intentIndexes as $spec) {
    if ($spec['unique'] && $spec['columns'] === [1 => 'reference']) {
        $uniqueOnReference = true;
    }
}

check('`plan_purchase_intents.reference` IS unique -- which is what makes "one intent per charge id" '
    .'structural rather than hopeful',
    $uniqueOnReference);

/*
 * AND A SECOND, ACCIDENTAL PROTECTION THAT A READER MUST NOT MISTAKE FOR THE CONTROL. Measured
 * because the mutation run (see this file's header) needed explaining rather than assuming: MySQL
 * reports CHANGED rows from an `UPDATE`, not matched ones, so a second claim that writes the SAME
 * values the row already holds affects ZERO rows and `$claimed !== 1` refuses it even with the
 * `status = 'pending'` predicate removed. It holds only while every racer writes identical values
 * -- `consumed_at`/`updated_at` are `now()` at one-second granularity, so it evaporates the moment
 * two arrivals straddle a second boundary, which is exactly what arm F showed under mutation. It is
 * recorded so nobody reads the designed control as redundant, and so nobody "improves" those
 * timestamps without knowing what they are incidentally doing.
 */
DB::connection(CONN)->table('plan_purchase_intents')->insert([
    'reference' => 'chg_CHANGED_ROWS_PROBE', 'provider' => 'Tap',
    'user_id' => USER_ID, 'plan_id' => PLAN_ID,
    'expected_amount' => PRICE, 'currency' => CURRENCY, 'status' => 'consumed',
    'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
]);

$identicalWrite = DB::connection(CONN)->table('plan_purchase_intents')
    ->where('reference', 'chg_CHANGED_ROWS_PROBE')->update(['status' => 'consumed']);
$differingWrite = DB::connection(CONN)->table('plan_purchase_intents')
    ->where('reference', 'chg_CHANGED_ROWS_PROBE')->update(['status' => 'refused']);

DB::connection(CONN)->table('plan_purchase_intents')->where('reference', 'chg_CHANGED_ROWS_PROBE')->delete();

check('an `UPDATE` writing the values a row already holds reports ZERO affected rows on this engine '
    .'-- an incidental second protection for the claim, NOT the control, and one that evaporates '
    .'as soon as two racers write a different `updated_at`',
    $identicalWrite === 0 && $differingWrite === 1,
    'identical write: '.$identicalWrite.', differing write: '.$differingWrite);

// -------------------------------------------------------------------------------------------------
echo "\n[2] WHY THE FEATURE SUITE IS BLIND TO EVERY ARM BELOW\n";
// -------------------------------------------------------------------------------------------------

config(['database.connections.tapclaim_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);

$mysqlLockSql = DB::connection(CONN)->table('plans')->where('id', PLAN_ID)->lockForUpdate()->toSql();
$sqliteLockSql = DB::connection('tapclaim_sqlite')->table('plans')->where('id', PLAN_ID)->lockForUpdate()->toSql();

check('`lockForUpdate()` compiles to `for update` on MySQL',
    str_contains(strtolower($mysqlLockSql), 'for update'), $mysqlLockSql);
check('`lockForUpdate()` compiles to NOTHING on SQLite -- the suite\'s engine, so no Feature test in '
    .'this repository can fail for any concurrency defect on this rail',
    ! str_contains(strtolower($sqliteLockSql), 'for update'), $sqliteLockSql);

// -------------------------------------------------------------------------------------------------
echo "\n[3] THE RACE\n";
// -------------------------------------------------------------------------------------------------

$now = date('Y-m-d H:i:s');

DB::connection(CONN)->table('users')->insert([
    'id' => USER_ID,
    'name' => 'Raced merchant',
    'email' => 'raced.merchant@example.test',
    'password' => 'not-a-real-hash',
    'type' => 'admin',
    'created_at' => $now, 'updated_at' => $now,
]);

DB::connection(CONN)->table('plans')->insert([
    'id' => PLAN_ID,
    'name' => 'Raced plan',
    'price' => '499',
    'duration' => 'Month',
    'themes' => '[]',
    'storage_limit' => '100',
    'max_stores' => '1', 'max_products' => '10', 'max_users' => '1',
    'created_at' => $now, 'updated_at' => $now,
]);

check('the fixture plan and merchant exist',
    DB::connection(CONN)->table('plans')->where('id', PLAN_ID)->exists()
    && DB::connection(CONN)->table('users')->where('id', USER_ID)->exists());

/** Put the world back to "one captured charge, nothing settled yet" before each arm. */
$reset = function () use ($now): void {
    DB::connection(CONN)->table('plan_orders')->where('txn_id', CHARGE)->delete();
    DB::connection(CONN)->table('plan_purchase_intents')->where('reference', CHARGE)->delete();
    DB::connection(CONN)->table('plan_purchase_intents')->insert([
        'reference' => CHARGE,
        'provider' => 'Tap',
        'user_id' => USER_ID,
        'plan_id' => PLAN_ID,
        'expected_amount' => PRICE,
        'currency' => CURRENCY,
        'status' => 'pending',
        'created_at' => $now, 'updated_at' => $now,
    ]);
};

$connMeta = [
    'socket' => $socket, 'host' => $host, 'port' => (string) $port,
    'username' => $username, 'password' => (string) $password,
];

$race = function (string $role, string $seq) use ($database, $connMeta): array {
    $gate = sys_get_temp_dir().'/tapclaim-race-'.bin2hex(random_bytes(6));
    mkdir($gate, 0700, true);
    $pipes = [];
    $procs = [];

    for ($i = 0; $i < CHILDREN; $i++) {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $env = [
            'TAPCLAIM_CHILD' => $role,
            'TAPCLAIM_DB' => $database,
            'TAPCLAIM_GATE' => $gate,
            'TAPCLAIM_SEQ' => $seq.'-'.$i,
            'TAPCLAIM_MYSQL_SOCKET' => $connMeta['socket'],
            'TAPCLAIM_MYSQL_HOST' => $connMeta['host'],
            'TAPCLAIM_MYSQL_PORT' => $connMeta['port'],
            'TAPCLAIM_MYSQL_USERNAME' => $connMeta['username'],
            'TAPCLAIM_MYSQL_PASSWORD' => $connMeta['password'],
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'HOME' => getenv('HOME') ?: '/root',
        ];

        $process = proc_open([PHP_BINARY, __FILE__], $descriptors, $pipes[$i], dirname(__DIR__, 4), $env);

        if ($process === false) {
            break;
        }

        $procs[$i] = $process;
    }

    $readyBy = microtime(true) + 180.0;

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

$arms = [];

foreach ([
    'unguarded' => 'A  no lookup, no claim -- the pre-GAP-440 shape',
    'lookup_only' => 'B  the plan_orders replay lookup ALONE',
    'intent_only' => 'C  the intent\'s conditional UPDATE ALONE',
    'read_then_lock' => 'D  read the plan, THEN lock it, then the plain lookup',
    'lock_first' => 'E  lock the plan first, then the plain lookup (measured, not endorsed)',
    'guarded_amount' => 'F  the shipped sequence, verifyAndConsume()',
    'guarded_noamount' => 'G  the shipped sequence, consumeForPlanBinding()',
] as $role => $label) {
    $raceDependent = in_array($role, RACE_DEPENDENT, true);
    $attempts = [];

    for ($attempt = 1; $attempt <= ($raceDependent ? RACE_ATTEMPTS : 1); $attempt++) {
        $reset();
        $answers = $race($role, substr($role, 0, 6));
        $rows = (int) DB::connection(CONN)->table('plan_orders')->where('txn_id', CHARGE)->count();
        $intentStatus = (string) DB::connection(CONN)->table('plan_purchase_intents')
            ->where('reference', CHARGE)->value('status');
        $activated = count(array_filter($answers, static fn ($a) => $a === 'activated'));
        $attempts[] = $rows;

        // The LAST attempt is the one every assertion below reads, so a retried arm is judged on
        // the drive that answered -- and `attempts` keeps the ones that did not, for the reader.
        $arms[$role] = [
            'rows' => $rows, 'activated' => $activated, 'intent' => $intentStatus,
            'answers' => $answers, 'attempts' => $attempts,
        ];

        if (! $raceDependent || $rows > 1) {
            break;
        }
    }

    printf("  %s\n      answers        : %s\n      plan_orders    : %d\n      intent status  : %s\n",
        $label, implode(' ', $arms[$role]['answers']), $arms[$role]['rows'], $arms[$role]['intent']);

    if (count($attempts) > 1) {
        printf("      attempts       : %s   <- the window stayed shut on %d drive(s); the count that\n"
            ."                       answered is the last\n",
            implode(', ', $attempts), count($attempts) - 1);
    }
}

echo "\n";

/*
 * EVERY "MORE THAN ONE" ASSERTION GOES THROUGH THIS ONE CLOSURE, so the set that is RETRIED and the
 * set that is ASSERTED THAT WAY cannot drift apart. An arm asserted here but absent from
 * RACE_DEPENDENT is driven once, and would come back months later as an intermittent red in a
 * required CI job -- exactly how this harness failed on `5d4cc81ae`. So that mismatch fails the
 * check ITSELF, naming the omission, rather than waiting for a scheduler to expose it.
 */
$overWrites = function (string $role, string $what) use (&$arms): void {
    if (! in_array($role, RACE_DEPENDENT, true)) {
        check($what, false, 'arm `'.$role.'` asserts that it OVER-WRITES but is not in RACE_DEPENDENT, '
            .'so it was driven once. Add it to that list; a single drive of an existential claim is '
            .'an instrument defect.');

        return;
    }

    $arm = $arms[$role];
    $overWrote = $arm['rows'] > 1;

    /*
     * THE DIAGNOSIS IS PRINTED ONLY WHEN THE CHECK FAILS, and the first draft of this closure got
     * that wrong in the direction that teaches a falsehood: `check()` prints its detail on PASS
     * too, so a arm that over-wrote 8 of a logical 1 announced "THE DECISION WINDOW NEVER OPENED".
     * A passing control states the measurement and nothing else.
     */
    $detail = 'plan_orders rows: '.$arm['rows'].' of a logical 1, over '.count($arm['attempts'])
        .' attempt(s): '.implode(', ', $arm['attempts']);

    if (! $overWrote) {
        $detail .= '. NOT ONE OF THEM OVER-WROTE, so THE DECISION WINDOW NEVER OPENED ON THIS '
            .'MACHINE -- that is a fact about this run\'s scheduling, NOT evidence that the shape '
            .'is safe. Re-run it; and do not read a green arm C, F or G from THIS run as proof of '
            .'anything, because they were raced through the same shut window.';
    }

    check($what, $overWrote, $detail);
};

/*
 * THE NEGATIVE CONTROL FIRST. If arm A does not over-write, no race was produced and every other
 * arm's "exactly one" is a statement about an empty experiment -- the dead-harness class CLAUDE.md
 * §3 records, where a script prints a clean run while measuring nothing.
 */
$overWrites('unguarded',
    'A: the unguarded shape writes MORE THAN ONE plan order for one charge -- so the race IS being '
    .'produced and every arm below means something');

check('A: the unguarded shape writes one plan order PER ARRIVAL',
    $arms['unguarded']['rows'] === CHILDREN,
    'plan_orders rows: '.$arms['unguarded']['rows'].', children: '.CHILDREN);

/*
 * B IS ALSO THIS SCRIPT'S SECOND NEGATIVE CONTROL, and a failure here must not be read as good
 * news. Arm A proves the children RAN; only B proves the DECISION WINDOW was open, i.e. that the
 * racers reached their lookup before the winner's INSERT committed. Measured between 3 and all 8 of
 * a logical 1 across runs of one commit -- the figure varies with scheduling, which is why the
 * assertion is an inequality and no count is quoted as the expected one.
 *
 * AND B IS THE NARROWEST WINDOW OF THE THREE, WHICH COST A REQUIRED CI JOB A RED RUN AGAINST
 * CORRECT CODE. Its window shuts the moment the first writer commits, where A writes
 * unconditionally and D's waiters each wake holding a stale snapshot -- so A and D over-wrote 8 of
 * a logical 1 on the very CI run where B serialised to 1. The drift was DOCUMENTED here and the arm
 * was still driven once; the gap was in the instrument, not in the engine. B is now driven until it
 * over-writes (see RACE_ATTEMPTS) and still fails if no attempt does.
 */
$overWrites('lookup_only',
    'B: THE `plan_orders` REPLAY LOOKUP ALONE DOES NOT SURVIVE A RACE -- a plain read answers what '
    .'is committed when it runs, so racers that read before the first writer commits all proceed');

check('C: THE INTENT\'S CONDITIONAL UPDATE ALONE DOES -- exactly one plan order with no lookup in '
    .'front of it. With B this ATTRIBUTES the race\'s outcome to the claim rather than inferring it',
    $arms['intent_only']['rows'] === 1,
    'plan_orders rows: '.$arms['intent_only']['rows']);

check('C: and every loser is refused by the intent',
    $arms['intent_only']['activated'] === 1
    && count(array_filter($arms['intent_only']['answers'],
        static fn ($a) => str_starts_with($a, 'refused-by-intent'))) === CHILDREN - 1,
    'answers: '.implode(' ', $arms['intent_only']['answers']));

$overWrites('read_then_lock',
    'D: READ-THEN-LOCK-THEN-PLAIN-COUNT IS NOT THE CORRECTION -- the plain read pins the '
    .'transaction\'s REPEATABLE READ view, every waiter wakes holding a pre-queue snapshot, and the '
    .'lookup answers "no prior row" however long it waited');

/*
 * E IS REPORTED, NOT ASSERTED EITHER WAY, AND THE REASON IS THE FINDING. Locking FIRST happens to
 * write one on this engine, because a locking read creates no read view and the plain lookup that
 * follows it creates one AFTER the lock is granted. That is an ordering accident, not a control: D
 * is the same code with one earlier plain read. Asserting "1" here would teach the next reader that
 * a lock fixes a race, which is the belief this arm exists to refute.
 */
printf("  [INFO] E: lock-first wrote %d plan order(s). NOT a control: D is the same code with one\n"
    ."         plain read before the lock, and it over-writes. The difference is invisible in a\n"
    ."         handler, so a money path must not rest on it.\n", $arms['lock_first']['rows']);

check('F: THE SHIPPED SEQUENCE WRITES EXACTLY ONE PLAN ORDER for one captured charge, '
    .CHILDREN.' simultaneous arrivals',
    $arms['guarded_amount']['rows'] === 1,
    'plan_orders rows: '.$arms['guarded_amount']['rows']);

/*
 * THE SPLIT BETWEEN THE TWO REFUSALS IS TIMING AND IS NOT ASSERTED -- the first draft asserted that
 * all seven losers were refused BY THE INTENT and it failed, correctly: once the winner has
 * committed its row, a slower racer's lookup legitimately sees it and refuses there instead. The
 * contract is "exactly one activation, every other arrival refused", and WHICH control answered is
 * reported for the reader. Arms B and C are what attribute the outcome.
 */
check('F: exactly one arrival activates and every other arrival is refused by one of the two controls',
    $arms['guarded_amount']['activated'] === 1
    && count(array_filter($arms['guarded_amount']['answers'],
        static fn ($a) => str_starts_with($a, 'refused-by-'))) === CHILDREN - 1,
    'answers: '.implode(' ', $arms['guarded_amount']['answers']));

check('F: the intent is left `consumed`', $arms['guarded_amount']['intent'] === 'consumed',
    'status: '.$arms['guarded_amount']['intent']);

check('G: the no-amount branch writes EXACTLY ONE PLAN ORDER too -- the handler chooses between F '
    .'and G at run time off the provider\'s body, so both branches are raced',
    $arms['guarded_noamount']['rows'] === 1,
    'plan_orders rows: '.$arms['guarded_noamount']['rows']);

check('G: exactly one arrival activates and every other arrival is refused',
    $arms['guarded_noamount']['activated'] === 1
    && count(array_filter($arms['guarded_noamount']['answers'],
        static fn ($a) => str_starts_with($a, 'refused-by-'))) === CHILDREN - 1,
    'answers: '.implode(' ', $arms['guarded_noamount']['answers']));

check('no child threw or died silently in any arm',
    count(array_filter(
        array_merge(...array_values(array_map(static fn ($a) => $a['answers'], $arms))),
        static fn ($a) => str_starts_with($a, 'threw') || str_starts_with($a, 'no-answer')
            || str_starts_with($a, 'unknown')
    )) === 0);

// -------------------------------------------------------------------------------------------------
echo "\n[4] WHAT THE CLAIM MUST NOT COST -- the two preservation cases, on the real engine\n";
// -------------------------------------------------------------------------------------------------

$probe = new TapClaimGuardProbe();
$plan = Plan::withoutGlobalScopes()->find(PLAN_ID);

/** One arrival, run sequentially through the shipped sequence. Returns what the rail decided. */
$arrive = function () use ($probe, $plan): string {
    $refusal = $probe->replay('Tap', CHARGE, $plan, USER_ID);

    if ($refusal !== null) {
        return 'refused-by-lookup';
    }

    [$state] = PlanPurchaseIntent::verifyAndConsume('Tap', CHARGE, USER_ID, PRICE, CURRENCY, CHARGE);

    if ($state !== PlanPurchaseIntent::VERIFIED) {
        return 'refused-by-intent('.$state.')';
    }

    $now = date('Y-m-d H:i:s');
    DB::connection(CONN)->table('plan_orders')->insert([
        'order_id' => strtoupper('TAPSEQ'.bin2hex(random_bytes(6))),
        'name' => 'Raced merchant',
        'card_number' => '', 'card_exp_month' => '', 'card_exp_year' => '',
        'plan_name' => 'Raced plan', 'plan_id' => PLAN_ID,
        'price' => PRICE, 'price_currency' => CURRENCY,
        'payment_type' => 'Tap', 'payment_status' => 'success',
        'txn_id' => CHARGE, 'receipt' => '', 'user_id' => USER_ID,
        'created_at' => $now, 'updated_at' => $now,
    ]);

    return 'activated';
};

$reset();

$first = $arrive();
check('a LEGITIMATE FIRST ACTIVATION is still admitted', $first === 'activated', 'answer: '.$first);
check('it wrote exactly one plan order',
    (int) DB::connection(CONN)->table('plan_orders')->where('txn_id', CHARGE)->count() === 1);

$second = $arrive();
check('the SEQUENTIAL REPLAY of that same charge is refused BY THE LOOKUP -- the control the suite '
    .'already drives, re-measured here on the engine production runs',
    $second === 'refused-by-lookup', 'answer: '.$second);
check('it wrote no second plan order',
    (int) DB::connection(CONN)->table('plan_orders')->where('txn_id', CHARGE)->count() === 1,
    'plan_orders rows: '.DB::connection(CONN)->table('plan_orders')->where('txn_id', CHARGE)->count());

/*
 * AND THE INTENT HOLDS EVEN IF THE LOOKUP IS DEFEATED, which is the belt-and-braces statement the
 * row's "unlimited plans" claim really needs: delete the recorded plan order -- an operator tidying
 * up, a failed activation rolled back -- and the reference is still spent.
 */
DB::connection(CONN)->table('plan_orders')->where('txn_id', CHARGE)->delete();
$third = $arrive();
check('with the recorded plan order GONE, the spent intent still refuses the same reference',
    str_starts_with($third, 'refused-by-intent'), 'answer: '.$third);

/*
 * AND THE OTHER DIRECTION, WHICH IS THE HALF A ONE-SIDED CHECK WOULD LEAVE AS PROSE. The sentence
 * "the two controls are independent" needs BOTH: delete the intent instead and the `plan_orders`
 * lookup must still refuse. Without this, the handler's claim that neither control is removable
 * rests on one measurement and one assertion.
 */
$reset();
$fourth = $arrive();
check('premise: after a reset the rail admits again, so the two deletions below are what the next '
    .'two checks measure',
    $fourth === 'activated', 'answer: '.$fourth);

DB::connection(CONN)->table('plan_purchase_intents')->where('reference', CHARGE)->delete();
$fifth = $arrive();
check('with the INTENT GONE, the recorded plan order still refuses the same reference BY THE LOOKUP '
    .'-- so neither control is removable and they are not one control written twice',
    $fifth === 'refused-by-lookup', 'answer: '.$fifth);

echo "\n".str_repeat('=', 99)."\n";
echo "checks  : {$checks}\nfailures: {$failed}\n";

if ($failed === 0) {
    echo "\nOne captured Tap charge activates exactly one plan under ".CHILDREN." simultaneous arrivals.\n"
        ."The control that holds the race is PlanPurchaseIntent's conditional UPDATE, NOT the\n"
        ."plan_orders lookup and NOT a row lock -- arms B and C over-write by design and are kept\n"
        ."as permanent controls.\n";
}

exit($failed === 0 ? 0 : 1);
