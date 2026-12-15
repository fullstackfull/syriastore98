<?php

/**
 * `P04-P6-05` RESIDUAL (a) — IS THE REFUND REPLAY GUARD ENFORCED BY THE DATABASE? MEASURED.
 * =================================================================================================
 *
 * The seventh refund rail (iyzico) ships with a stated residual: iyzico's `CreateRefundRequest`
 * declares **no replay key**, so duplicate refund suppression rests on this platform's own unique
 * `(store_id, gateway, reference)` on `order_gateway_references` — the table
 * {@see App\Services\Payments\Refunds\GatewayRefundExecutor} records a settled refund's provider
 * reference in, under a `<gateway>-refund` label. Authorize.Net carries the same residual.
 *
 * **A CLAIM THAT A GUARANTEE IS "THE DATABASE'S JOB" IS WORTH EXACTLY WHAT THE ENGINE SAYS IT IS,
 * AND NO FEATURE TEST IN THIS REPOSITORY CAN ASK.** `GatewayReference`'s own docblock states
 * *"IDEMPOTENCY IS THE DATABASE'S JOB, NOT THIS CLASS'S"*. This script is the instrument that
 * decides whether that sentence is true, on a real MariaDB, with N concurrent connections.
 *
 * ── WHY A UNIQUE INDEX IS NOT THE SHAPE CLAUDE.md §1 WARNS ABOUT, AND WHY IT IS STILL MEASURED ──
 *
 * CLAUDE.md records a measured disaster on this exact axis: `lockForUpdate()` on a parent row
 * followed by plain `COUNT(*)`s wrote **8** redemptions of a coupon capped at 1 — worse than the
 * unguarded code (5) — because under InnoDB's REPEATABLE READ a plain read answers the snapshot
 * pinned at the transaction's FIRST consistent read, so every waiter on the lock wakes holding a
 * pre-queue snapshot and the duplicate becomes *deterministic*.
 *
 * A UNIQUE INDEX IS A DIFFERENT MECHANISM AND IS IMMUNE TO THAT: InnoDB checks uniqueness against
 * the LATEST version of the index and takes an exclusive index lock to do it, whatever read view
 * the transaction holds. So the prediction is that it holds — **and the prediction is the reason to
 * run it, not a reason to skip it.** This project's own record is that a guard was assumed sound and
 * was worse than nothing. Arm C below is what stops this script from passing for the wrong reason.
 *
 * SQLite enforces UNIQUE too, so this is NOT the `lockForUpdate()` blind spot — a sequential
 * duplicate is refused in the Feature suite. What SQLite cannot produce is **two writers at the
 * same instant**, which is the only shape that distinguishes an engine-enforced key from a
 * read-then-insert that merely looks like one. That distinction is this script's whole subject.
 *
 * ── THE FOUR ARMS ───────────────────────────────────────────────────────────────────────────────
 *
 *   A `engine_bound`   N children call the REAL `GatewayReference::recordBoundCapture()` — the
 *                      method the refund executor uses — with ONE (store_id, gateway, reference).
 *                      `insertOrIgnore()`, so the engine decides. Expect exactly ONE row.
 *   B `engine_claim`   N children call the REAL `GatewayReference::claimState()`, which INSERTs and
 *                      reads the violation as its answer. Expect exactly one `CLAIM_RECORDED` and
 *                      N-1 `CLAIM_REPLAY`, and exactly ONE row.
 *   C `naive_noindex`  THE PERMANENT POSITIVE CONTROL. The read-then-insert shape the service
 *                      deliberately refuses -- "is this reference known? no? then insert" -- run
 *                      against an UNINDEXED TWIN of the table. It MUST write more than one row. If
 *                      this arm ever stops over-writing, the race is not being produced and arms A,
 *                      B and D prove nothing. Without it a green A is serialisation by accident.
 *   D `naive_indexed`  The SAME naive shape against the INDEXED table. Expect ONE row: the engine
 *                      rescues a caller whose own logic races. C and D differ in exactly one
 *                      variable -- the index -- which is what makes the index the measured cause.
 *
 * ── WHAT THIS SCRIPT DOES NOT CLAIM ─────────────────────────────────────────────────────────────
 *
 * `order_gateway_references` is ABSENT from the measured production DDL
 * (`docs/GATE-F-VERIFIED-SCHEMA.md`, `App\Support\Database\GateFProductionSchema`) and its own
 * migration says *"No production migration has been run and none may be"*. So in production
 * `GatewayReference::available()` is FALSE, `recordBoundCapture()` returns false and records
 * nothing, and the refund rail finds no capture reference and refuses for want of evidence. That is
 * INERT, which is a different state from UNPROTECTED and must not be reported as either the other.
 * This script measures a FRESH INSTALL built from the committed migration. It makes no statement
 * about any live database and runs none of its own migrations anywhere but its throwaway schema.
 *
 * ── HOW TO RUN ──────────────────────────────────────────────────────────────────────────────────
 *
 *   OGRUNIQ_MYSQL_SOCKET=/run/mysqld/mysqld.sock OGRUNIQ_MYSQL_USERNAME=root \
 *   php tests/Support/Security/bin/verify-gateway-reference-uniqueness-on-mysql.php
 *
 * MariaDB's `root` normally authenticates by UNIX SOCKET, so a TCP connection as root answers
 * *"Access denied for user 'root'@'localhost'"* and reads like a permissions problem when it is a
 * transport one.
 *
 * **IT NEVER SKIPS.** An unreachable server is a `[FAIL]` and a non-zero exit, per CLAUDE.md §3's
 * record of four harnesses that sat on the roster asserting nothing. It CREATEs and DROPs its own
 * throwaway database, refuses a name without `verify` in it, and must never be pointed at a
 * development or production server.
 *
 * Exit code 0 means every check held.
 */

require __DIR__.'/../../../../vendor/autoload.php';

$app = require_once __DIR__.'/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\GatewayReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const CONN = 'ogruniq';
const STORE_ID = 90241;
const GATEWAY = 'iyzipay-refund';
const REFERENCE = 'AUTH-RACE-0001';
const ORDER_ID = 777001;
const TWIN = 'order_gateway_references_unindexed_twin';
const CHILDREN = 8;

$socket = getenv('OGRUNIQ_MYSQL_SOCKET') ?: (getenv('SEC13_MYSQL_SOCKET') ?: '');
$host = getenv('OGRUNIQ_MYSQL_HOST') ?: (getenv('SEC13_MYSQL_HOST') ?: '127.0.0.1');
$port = getenv('OGRUNIQ_MYSQL_PORT') ?: (getenv('SEC13_MYSQL_PORT') ?: '3306');
$username = getenv('OGRUNIQ_MYSQL_USERNAME') ?: (getenv('SEC13_MYSQL_USERNAME') ?: 'root');
$password = getenv('OGRUNIQ_MYSQL_PASSWORD');
$password = $password === false || $password === '' ? (getenv('SEC13_MYSQL_PASSWORD') ?: '') : $password;

$base = [
    'driver' => 'mysql', 'host' => $host, 'port' => $port, 'unix_socket' => $socket,
    'username' => $username, 'password' => $password, 'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'prefix_indexes' => true,
    // DELIBERATE: Laravel's `strict` flag SETs a session sql_mode on connect, which would overwrite
    // the server's. False keeps the SERVER's mode, which this run prints.
    'strict' => false,
    'engine' => null,
];

// =================================================================================================
// A CHILD RUN. The parent re-execs this file with OGRUNIQ_CHILD set, so each child boots the real
// framework, connects on its own, and drives the real production class. It prints ONE line.
//
// The barrier is named by the PARENT only once every child has announced readiness: a deadline
// chosen up front measured a 459 ms spread in a sibling harness, so one winner and seven losers came
// back from a run in which nothing had raced.
// =================================================================================================
$childRole = getenv('OGRUNIQ_CHILD') ?: '';

if ($childRole !== '') {
    config(['database.connections.'.CONN => $base + ['database' => getenv('OGRUNIQ_DB')]]);
    config(['database.default' => CONN]);
    DB::setDefaultConnection(CONN);

    $gate = (string) getenv('OGRUNIQ_GATE');
    $table = $childRole === 'naive_noindex' ? TWIN : GatewayReference::TABLE;

    // Warm the connection, the autoloading and the schema read BEFORE announcing readiness, so the
    // barrier measures contention on the WRITE rather than whoever finished booting first.
    DB::connection(CONN)->getPdo();
    Schema::hasTable($table);
    class_exists(GatewayReference::class);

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
        if ($childRole === 'engine_bound') {
            /* THE REFUND EXECUTOR'S OWN WRITER. `insertOrIgnore()`, engine-decided. */
            $verdict = GatewayReference::recordBoundCapture(
                STORE_ID, GATEWAY, REFERENCE, ORDER_ID, '10.00', GatewayReference::CONFIRMED
            ) ? 'wrote' : 'ignored';
        } elseif ($childRole === 'engine_claim') {
            /* THE GATEWAY RETURN'S WRITER. INSERT, and the violation IS the answer. */
            $verdict = GatewayReference::claimState(
                STORE_ID, GATEWAY, REFERENCE, '10.00', GatewayReference::CONFIRMED
            );
        } else {
            /*
             * THE SHAPE THE SERVICE REFUSES, reproduced exactly: read, then insert if absent. Run
             * against the UNINDEXED twin (arm C) and against the real table (arm D). It is written
             * inline rather than called, because no method in `GatewayReference` has this shape --
             * that is the point of the class and the reason this control has to be hand-made.
             */
            $known = DB::connection(CONN)->table($table)
                ->where('store_id', STORE_ID)
                ->where('gateway', GATEWAY)
                ->where('reference', REFERENCE)
                ->exists();

            /*
             * THE WINDOW IS WIDENED DELIBERATELY, AND THIS IS THE MOST IMPORTANT COMMENT IN THE
             * SCRIPT.
             * -----------------------------------------------------------------------------------
             * With NO gap between the read and the insert, three consecutive rounds of arm C each
             * wrote exactly ONE row on this server -- i.e. the control could not produce the race
             * at all -- while two earlier runs of the same code wrote 6 and 2. A control that only
             * sometimes produces the race is worse than none: it makes arms A, B and D look proved
             * when they are not, and it teaches a reader to re-run until green.
             *
             * A zero-gap read-then-insert also UNDERSTATES the production shape. The sequence this
             * arm reproduces (`GuardsGatewayReturn` reading every identity a return can be known
             * by, then writing) does real work between the two statements -- several queries, not
             * two adjacent ones -- so the real window is wider than back-to-back statements on a
             * warm connection. The gap models that; it does not manufacture a defect that needs it.
             *
             * It is applied to arm C AND arm D, so those two still differ in EXACTLY ONE VARIABLE
             * -- the unique index -- which is what makes the index the measured cause rather than a
             * coincidence. Removing the gap from one of them would break that comparison.
             */
            usleep((int) (getenv('OGRUNIQ_GAP_US') ?: 20000));

            if ($known) {
                $verdict = 'skipped';
            } else {
                DB::connection(CONN)->table($table)->insert([
                    'store_id' => STORE_ID, 'gateway' => GATEWAY, 'reference' => REFERENCE,
                    'order_id' => ORDER_ID, 'amount' => '10.00', 'capture_state' => 'confirmed',
                    'bound_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $verdict = 'wrote';
            }
        }
    } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
        $verdict = 'refused-unique';
    } catch (\Throwable $e) {
        $verdict = 'threw:'.substr(str_replace("\n", ' ', $e->getMessage()), 0, 160);
    }

    echo $verdict;

    exit(0);
}

// =================================================================================================
// THE PARENT.
// =================================================================================================
$checks = 0;
$failed = 0;

/*
 * A THROW IS A `[FAIL]` AND A NON-ZERO EXIT. A sibling harness measured an uncaught QueryException
 * being rendered by the framework's handler with the process still exiting **0**, so a runner that
 * reads `[FAIL]` lines and the exit code would record a harness that died halfway as a clean run.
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

$database = getenv('OGRUNIQ_MYSQL_DATABASE') ?: ('ogruniq_verify_'.bin2hex(random_bytes(4)));

if (! str_contains($database, 'verify')) {
    fwrite(STDERR, "  [FAIL] refusing the database name '{$database}': it must contain 'verify'.\n"
        ."         This script issues DROP DATABASE.\n");
    exit(2);
}

config(['database.connections.'.CONN.'_root' => $base + ['database' => '']]);
config(['database.connections.'.CONN => $base + ['database' => $database]]);

echo "P04-P6-05 residual (a) -- is the refund replay guard enforced by the DATABASE?\n";
echo str_repeat('=', 98)."\n\n";

try {
    $version = DB::connection(CONN.'_root')->selectOne('SELECT VERSION() AS v')->v;
    $globalMode = DB::connection(CONN.'_root')->selectOne('SELECT @@GLOBAL.sql_mode AS m')->m;
    $isolation = DB::connection(CONN.'_root')->selectOne('SELECT @@GLOBAL.tx_isolation AS i')->i ?? 'unknown';
} catch (\Throwable $e) {
    check('a MySQL server is reachable with the credentials given', false, $e->getMessage());
    echo "\n  Pass OGRUNIQ_MYSQL_SOCKET (MariaDB's root authenticates by socket, so TCP answers\n"
        ."  \"Access denied for user 'root'@'localhost'\" and reads like a permissions problem).\n";
    echo "\n{$checks} checks, {$failed} failed\n";
    exit(3);
}

echo "server            : {$version}\n";
echo "global sql_mode   : ".($globalMode === '' ? '(empty)' : $globalMode)."\n";
echo "isolation level   : {$isolation}\n";
echo "children per race : ".CHILDREN."\n";
echo "throwaway schema  : {$database}\n\n";

DB::connection(CONN.'_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

register_shutdown_function(static function () use ($database) {
    try {
        DB::connection(CONN.'_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
    } catch (\Throwable $e) {
        fwrite(STDERR, "  WARNING: the throwaway database `{$database}` was not dropped: {$e->getMessage()}\n");
    }
});

config(['database.default' => CONN]);
DB::setDefaultConnection(CONN);

// -------------------------------------------------------------------------------------------
echo "§A  THE COMMITTED MIGRATION, RUN AS SHIPPED\n";
echo str_repeat('-', 98)."\n";

/*
 * THE STRUCTURE UNDER TEST IS THE COMMITTED MIGRATION'S, not a hand-written DDL. A harness that
 * re-declares the table measures its own author's idea of it, which is how a schema claim goes
 * stale without anything saying so.
 */
$migrationPath = __DIR__.'/../../../../database/migrations/2026_10_30_000100_create_order_gateway_references_table.php';
check('the committed migration file exists', is_file($migrationPath), $migrationPath);

$migration = require $migrationPath;
$migration->up();

check('the migration creates `'.GatewayReference::TABLE.'`', Schema::hasTable(GatewayReference::TABLE));
check('`GatewayReference::available()` is TRUE on a fresh install', GatewayReference::available());

$indexes = DB::connection(CONN)->select(
    'SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
    [$database, GatewayReference::TABLE]
);

$byName = [];

foreach ($indexes as $row) {
    $byName[$row->INDEX_NAME]['unique'] = ((int) $row->NON_UNIQUE) === 0;
    $byName[$row->INDEX_NAME]['cols'][] = $row->COLUMN_NAME;
}

$key = $byName['ogr_store_gateway_reference_unique'] ?? null;

check('the engine reports an index named `ogr_store_gateway_reference_unique`', $key !== null,
    $key === null ? 'indexes present: '.implode(', ', array_keys($byName)) : '');
check('it is UNIQUE (information_schema NON_UNIQUE = 0)', (bool) ($key['unique'] ?? false));
check('it covers exactly (store_id, gateway, reference), in that order',
    ($key['cols'] ?? []) === ['store_id', 'gateway', 'reference'],
    'measured: '.implode(', ', $key['cols'] ?? []));

$ddl = (array) DB::connection(CONN)->selectOne('SHOW CREATE TABLE `'.GatewayReference::TABLE.'`');
$createSql = (string) ($ddl['Create Table'] ?? '');
check('`SHOW CREATE TABLE` carries the UNIQUE KEY as well',
    str_contains($createSql, 'UNIQUE KEY `ogr_store_gateway_reference_unique`'));

/* The unindexed twin for arm C: the same DDL with the UNIQUE KEY removed and nothing else changed. */
$twinSql = preg_replace(
    '/,\s*UNIQUE KEY `ogr_store_gateway_reference_unique` \([^)]*\)/',
    '',
    str_replace('`'.GatewayReference::TABLE.'`', '`'.TWIN.'`', $createSql)
);
DB::connection(CONN)->statement($twinSql);

/*
 * THE KEY REALLY REFUSES, ASSERTED SEQUENTIALLY BECAUSE A RACE CANNOT ASSERT IT.
 * ---------------------------------------------------------------------------------------------
 * Arm D below shows the INVARIANT (one row) but cannot show WHICH mechanism refused any given
 * loser: whether a racer is turned away by its own `exists()` read or by the engine is timing, and
 * the first measured run of this script had all seven losers refused by the read with NOT ONE
 * reaching the key. Asserting the engine's refusal from a race would therefore have been a flaky
 * assertion dressed as a property -- so it is asserted here instead, where it is deterministic.
 */
$firstRow = [
    'store_id' => STORE_ID, 'gateway' => GATEWAY, 'reference' => REFERENCE,
    'order_id' => ORDER_ID, 'amount' => '10.00', 'capture_state' => 'confirmed',
    'created_at' => now(), 'updated_at' => now(),
];
DB::connection(CONN)->table(GatewayReference::TABLE)->insert($firstRow);

$refusedByTheKey = false;
$refusalSqlState = '';

try {
    DB::connection(CONN)->table(GatewayReference::TABLE)->insert($firstRow);
} catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
    $refusedByTheKey = true;
    $refusalSqlState = (string) ($e->errorInfo[0] ?? '');
} catch (\Illuminate\Database\QueryException $e) {
    $refusalSqlState = (string) ($e->errorInfo[0] ?? '');
}

check('a second INSERT of the same (store_id, gateway, reference) is refused BY THE ENGINE',
    $refusedByTheKey, "SQLSTATE seen: ".($refusalSqlState === '' ? '(none -- the insert SUCCEEDED)' : $refusalSqlState));
check('the refusal carries SQLSTATE 23000, the class `claimState()` falls back on',
    $refusalSqlState === '23000', "measured: {$refusalSqlState}");

/* A DIFFERENT reference in the same store is NOT a duplicate -- the owner's sentence as a check. */
$otherOk = true;

try {
    DB::connection(CONN)->table(GatewayReference::TABLE)->insert(
        ['reference' => REFERENCE.'-OTHER'] + $firstRow
    );
} catch (\Throwable $e) {
    $otherOk = false;
}

check('a DIFFERENT reference in the same store is accepted -- the key is not (store_id, gateway)',
    $otherOk, 'the owner\'s "another order in the same store is not evidence" turned into a check');

DB::connection(CONN)->table(GatewayReference::TABLE)->delete();

$twinIndexes = DB::connection(CONN)->select(
    'SELECT INDEX_NAME FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND NON_UNIQUE = 0 AND INDEX_NAME <> ?',
    [$database, TWIN, 'PRIMARY']
);
check('the control twin exists and carries NO unique key but the primary', count($twinIndexes) === 0,
    count($twinIndexes) > 0 ? 'unexpected: '.implode(', ', array_column($twinIndexes, 'INDEX_NAME')) : '');

// -------------------------------------------------------------------------------------------
echo "\n§B  WHAT THE SUPPRESSION ACTUALLY IS, READ FROM SOURCE\n";
echo str_repeat('-', 98)."\n";

$serviceSrc = (string) file_get_contents(__DIR__.'/../../../../app/Services/GatewayReference.php');
check('`recordBoundCapture()` uses insertOrIgnore, not a read-then-insert',
    str_contains($serviceSrc, 'insertOrIgnore'));
check('`claimState()` reads a UniqueConstraintViolationException as its answer',
    str_contains($serviceSrc, 'UniqueConstraintViolationException'));
check('it also accepts SQLSTATE 23000, for drivers that do not raise the typed exception',
    str_contains($serviceSrc, "'23000'"));
check('no firstOrCreate / updateOrInsert anywhere in the service',
    ! str_contains($serviceSrc, 'firstOrCreate') && ! str_contains($serviceSrc, 'updateOrInsert'));

// -------------------------------------------------------------------------------------------
$gate = sys_get_temp_dir().'/ogruniq-'.bin2hex(random_bytes(4));
mkdir($gate, 0700, true);

$connMeta = ['socket' => $socket, 'host' => $host, 'port' => $port,
    'username' => $username, 'password' => $password];

$race = static function (string $role) use ($database, $gate, $connMeta): array {
    $pipes = [];
    $procs = [];

    for ($i = 0; $i < CHILDREN; $i++) {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $env = [
            'OGRUNIQ_CHILD' => $role,
            'OGRUNIQ_DB' => $database,
            'OGRUNIQ_GATE' => $gate,
            'OGRUNIQ_MYSQL_SOCKET' => $connMeta['socket'],
            'OGRUNIQ_MYSQL_HOST' => $connMeta['host'],
            'OGRUNIQ_MYSQL_PORT' => $connMeta['port'],
            'OGRUNIQ_MYSQL_USERNAME' => $connMeta['username'],
            'OGRUNIQ_MYSQL_PASSWORD' => $connMeta['password'],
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

    return $answers;
};

$rowsIn = static fn (string $table): int => (int) DB::connection(CONN)->table($table)
    ->where('store_id', STORE_ID)->where('gateway', GATEWAY)->where('reference', REFERENCE)->count();

$threw = static fn (array $a): array => array_values(array_filter($a,
    static fn ($v) => str_starts_with($v, 'threw:') || str_starts_with($v, 'no-answer')));

// -------------------------------------------------------------------------------------------
echo "\n§C  ARM C -- THE PERMANENT POSITIVE CONTROL: read-then-insert, NO unique index\n";
echo str_repeat('-', 98)."\n";
echo "    If this arm stops over-writing, the race is not being produced and every arm below it\n";
echo "    proves nothing. It is here so a green result cannot be serialisation by accident.\n\n";

/*
 * THE CONTROL IS EXISTENTIAL OVER ROUNDS, NOT PER ROUND, AND THAT IS A CORRECTION TO THIS SCRIPT'S
 * OWN FIRST DESIGN. "A read-then-insert over-writes" is an EXISTENTIAL claim -- the shape is unsafe
 * because it CAN double-write -- and a single round can miss it by luck: measured here at 6 rows on
 * one run and 2 on the next with everything else identical. A per-round assertion would therefore
 * have been a flaky control, which is worse than no control, because a control that fails at random
 * teaches a reader to re-run until it is green. Up to ROUNDS rounds; the first over-write settles
 * it; all rounds writing exactly one row is a genuine `[FAIL]` meaning the race is not being
 * produced and every arm below proves nothing.
 */
$rounds = [];
$roundAnswers = [];

for ($r = 0; $r < 3; $r++) {
    DB::connection(CONN)->table(TWIN)->delete();
    $answersC = $race('naive_noindex');
    $rowsC = $rowsIn(TWIN);
    $rounds[] = $rowsC;
    $roundAnswers[] = $answersC;
    echo '    round '.($r + 1).': '.implode(' | ', $answersC)."  ->  rows {$rowsC}\n";

    if ($rowsC > 1) {
        break;
    }
}

echo "\n";

$everOverwrote = count(array_filter($rounds, static fn ($n) => $n > 1)) > 0;
$allThrew = array_merge(...array_map($threw, $roundAnswers));

check('CONTROL: the read-then-insert shape over-writes without an index (more than 1 row)',
    $everOverwrote, 'rows per round: '.implode(', ', $rounds)
        .' -- of a logical 1. '.($everOverwrote ? 'The race IS being produced.'
            : 'THE RACE WAS NOT PRODUCED: every arm below this one proves nothing.'));
check('CONTROL: no child threw -- the over-write is the shape, not an error', $allThrew === [],
    implode(' | ', $allThrew));

// -------------------------------------------------------------------------------------------
echo "§D  ARM D -- THE SAME NAIVE SHAPE, WITH the unique index. One variable differs.\n";
echo str_repeat('-', 98)."\n";

$answersD = $race('naive_indexed');
$rowsD = $rowsIn(GatewayReference::TABLE);
echo '    answers: '.implode(' | ', $answersD)."\n";
echo "    rows   : {$rowsD}\n\n";

check('the index rescues a caller whose own logic races: exactly ONE row',
    $rowsD === 1, "rows written: {$rowsD}");
check('exactly ONE child wrote; every other is a refusal and not a second row',
    count(array_filter($answersD, static fn ($v) => $v === 'wrote')) === 1, implode(' | ', $answersD));
/*
 * THE VOCABULARY IS ASSERTED, THE DISTRIBUTION IS NOT, and that distinction is the point. A loser
 * may be turned away by its own `exists()` read (`skipped`) or by the engine (`refused-unique`);
 * which one it is depends on whether the winner's commit landed before that child's read, i.e. on
 * timing. The first measured run of this script came back `skipped` seven times out of seven while
 * arm C -- the same shape with no index -- wrote SIX rows in the same conditions. So the read is
 * not the guard; it merely wins the race often enough to look like one, which is exactly why a
 * sequential test passes against unguarded code. The engine's refusal is asserted in §A, where it
 * is deterministic.
 */
check('no child reports anything outside {wrote, skipped, refused-unique}',
    array_values(array_filter($answersD,
        static fn ($v) => ! in_array($v, ['wrote', 'skipped', 'refused-unique'], true))) === [],
    implode(' | ', $answersD));

DB::connection(CONN)->table(GatewayReference::TABLE)->delete();

// -------------------------------------------------------------------------------------------
echo "§E  ARM A -- THE REFUND EXECUTOR'S OWN WRITER: recordBoundCapture(), insertOrIgnore\n";
echo str_repeat('-', 98)."\n";

$answersA = $race('engine_bound');
$rowsA = $rowsIn(GatewayReference::TABLE);
echo '    answers: '.implode(' | ', $answersA)."\n";
echo "    rows   : {$rowsA}\n\n";

check('exactly ONE row for N concurrent refund records of one reference', $rowsA === 1, "rows: {$rowsA}");
check('exactly ONE child reports it wrote',
    count(array_filter($answersA, static fn ($v) => $v === 'wrote')) === 1, implode(' | ', $answersA));
check('every other child reports `ignored` -- a duplicate is an ANSWER, not an exception',
    count(array_filter($answersA, static fn ($v) => $v === 'ignored')) === count($answersA) - 1,
    implode(' | ', $answersA));
check('no child threw', $threw($answersA) === [], implode(' | ', $threw($answersA)));

DB::connection(CONN)->table(GatewayReference::TABLE)->delete();

// -------------------------------------------------------------------------------------------
echo "§F  ARM B -- THE GATEWAY RETURN'S WRITER: claimState(), INSERT and read the violation\n";
echo str_repeat('-', 98)."\n";

$answersB = $race('engine_claim');
$rowsB = $rowsIn(GatewayReference::TABLE);
echo '    answers: '.implode(' | ', $answersB)."\n";
echo "    rows   : {$rowsB}\n\n";

check('exactly ONE row for N concurrent claims of one reference', $rowsB === 1, "rows: {$rowsB}");
check('exactly ONE child is told CLAIM_RECORDED',
    count(array_filter($answersB, static fn ($v) => $v === GatewayReference::CLAIM_RECORDED)) === 1,
    implode(' | ', $answersB));
check('every other child is told CLAIM_REPLAY -- and NOT an UNPROTECTED_* outcome',
    count(array_filter($answersB, static fn ($v) => $v === GatewayReference::CLAIM_REPLAY)) === count($answersB) - 1,
    implode(' | ', $answersB));
check('no child is told CLAIM_UNPROTECTED_STORE_FAULT, which is how a duplicate would be misread',
    count(array_filter($answersB, static fn ($v) => $v === GatewayReference::CLAIM_UNPROTECTED_STORE_FAULT)) === 0,
    implode(' | ', $answersB));
check('no child threw', $threw($answersB) === [], implode(' | ', $threw($answersB)));

// -------------------------------------------------------------------------------------------
echo "§G  THE PRODUCTION STATEMENT -- INERT IS NOT UNPROTECTED\n";
echo str_repeat('-', 98)."\n";

$root = dirname(__DIR__, 4);
$inVerified = str_contains((string) @file_get_contents($root.'/docs/GATE-F-VERIFIED-SCHEMA.md'),
    'order_gateway_references');
$inGateF = str_contains((string) @file_get_contents($root.'/app/Support/Database/GateFProductionSchema.php'),
    'order_gateway_references');

check('the table is ABSENT from the measured production DDL (docs/GATE-F-VERIFIED-SCHEMA.md)', ! $inVerified);
check('the table is ABSENT from GateFProductionSchema', ! $inGateF);
/*
 * THE NEEDLE IS SHORT ON PURPOSE. The migration's sentence is WRAPPED across two docblock lines
 * ("**No production migration has\n * been run and none may be**"), so the whole sentence matches
 * nothing in the raw file -- which is how this check FAILED on its first run against a migration
 * that says exactly what it is asserted to say. A citation that spans a line break is the same
 * class of defect as a line-number citation: it rots on reflow and accuses correct source.
 */
check('the migration itself forbids a production run',
    str_contains((string) @file_get_contents($migrationPath), 'No production migration has'));

echo "\n    So in production `available()` is FALSE, `recordBoundCapture()` records nothing, and the\n";
echo "    refund rail finds no capture reference and REFUSES for want of evidence. The rail is\n";
echo "    INERT there, not unprotected. Every measurement above is of a FRESH INSTALL built from\n";
echo "    the committed migration.\n";

echo "\n".str_repeat('=', 98)."\n";
echo "{$checks} checks, {$failed} failed\n";

exit($failed === 0 ? 0 : 1);
