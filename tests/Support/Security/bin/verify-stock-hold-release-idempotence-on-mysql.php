#!/usr/bin/env php
<?php

/**
 * `INV-002` — IS ENDING A HOLD IDEMPOTENT AND RACE-SAFE ON A REAL ENGINE?
 * =================================================================================================
 *
 * WHY THIS CANNOT BE A TEST. Every Feature test in this repository runs on SQLite `:memory:`, which
 * is SINGLE-WRITER and on which `lockForUpdate()` compiles to NOTHING. So no case in
 * `Inv002StockHoldReleaseDoorTest` can fail for a concurrency defect, and a green suite says
 * nothing at all about the question below. This script is the instrument for that half.
 *
 * THE QUESTION. `POST api/admin/stock-holds/{hold}/release` must end a hold exactly once however
 * many requests race — a double-tap on a phone is the ordinary case, and the merchant must be told
 * once that stock was released and thereafter that the reservation had already ended. The shipped
 * implementation takes NO lock and opens NO transaction: the decision is carried by the WHERE of a
 * single conditional statement,
 *
 *     UPDATE product_stock_holds SET released_at = ?
 *      WHERE store_id = ? AND holder_type = ? AND holder_id = ? AND line_key = ?
 *        AND released_at IS NULL
 *
 * so `affected rows > 0` is the answer to *"did THIS request end it"*, read FROM the write.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO BROKEN SHAPES ARE PERMANENT CONTROLS, NOT HISTORY
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md records, measured on this same engine by the coupon-cap harness, that a row lock taken
 * before a plain read is WORSE than no lock: under InnoDB's REPEATABLE READ a plain read answers the
 * snapshot pinned at the transaction's FIRST consistent read, so every waiter on a lock wakes
 * holding a pre-queue view and the duplicate becomes DETERMINISTIC rather than lucky. A reader who
 * meets the shipped code's lack of a lock will want to add one. These controls are what says why
 * that would be a regression, and they stay green-as-broken on purpose:
 *
 *   B  `read_then_write`  a plain read decides, an unconditional UPDATE writes. The classic.
 *   C  `read_lock_read`   a plain read, THEN `FOR UPDATE`, then plain reads and an unconditional
 *                         write — the coupon shape, where the lock is useless because the snapshot
 *                         was already pinned by the read above it. **MEASURED HERE AS NO BETTER
 *                         THAN B, BUT NOT RELIABLY WORSE** — see the note beside that check: the
 *                         coupon cap's decision rested on a COUNT over a growing set, which makes
 *                         the duplicate deterministic, and this one rests on a single row's NULL,
 *                         which every stale reader sees alike.
 *
 * And one shape measured rather than assumed, because this harness should not repeat a claim it can
 * test:
 *
 *   D  `lock_first`       `FOR UPDATE` before ANY plain read. CLAUDE.md says re-ordering the lock
 *                         is not the correction; the reason it says so is that the real caller had
 *                         already read first. With nothing read before it the ordering may well be
 *                         sound, and this script prints what it actually observes rather than
 *                         asserting either way.
 *
 * -------------------------------------------------------------------------------------------------
 * PRECONDITIONS, STATED BECAUSE A CONDITIONALLY-SKIPPED TEST WOULD BREAK THE DECLARED OUTCOME SET
 * -------------------------------------------------------------------------------------------------
 *
 *   * A reachable MySQL or MariaDB. If `mysqld` is absent, run `apt-get update` FIRST and then
 *     `apt-get install -y mariadb-server`: *"Unable to locate package"* from a stale index is
 *     indistinguishable in the output from a package that is genuinely absent, and four lanes plus
 *     the integrator once read it the second way. Then `service mariadb start`.
 *   * MariaDB's `root` authenticates by UNIX SOCKET, so PDO over `127.0.0.1` answers *"Access denied
 *     for user 'root'@'localhost'"* — which is NOT a permissions problem. Pass `--socket=`; the
 *     default probes `/run/mysqld/mysqld.sock` and two siblings.
 *   * It creates and DROPS its own throwaway database, whose name must contain `verify`. It touches
 *     no application table and needs no migration run.
 *
 * USAGE
 *     php tests/Support/Security/bin/verify-stock-hold-release-idempotence-on-mysql.php
 *     php tests/Support/Security/bin/verify-stock-hold-release-idempotence-on-mysql.php --socket=/run/mysqld/mysqld.sock
 *
 * EXIT: 0 all checks passed · 1 a check failed · 2 no server, or a bad argument.
 *
 * @see \App\Http\Controllers\Api\StockHoldApiController::release()
 * @see \App\Services\StockHolds::release()
 * @see \Tests\Feature\Commerce\Inv002StockHoldReleaseDoorTest
 */

const RACERS = 8;

/**
 * HOW MANY TIMES EACH SHAPE IS RACED, AND WHY IT IS NOT ONE.
 *
 * **A BROKEN SHAPE IS ONLY *SOMETIMES* WRONG, SO ONE PASS CANNOT PROVE IT BROKEN -- MEASURED, AFTER
 * THIS SCRIPT ASSERTED IT ON ONE PASS AND WENT RED AGAINST ITSELF.** Five consecutive runs of the
 * unlocked control gave 2, 4, 5, 2 and then **1** duplicate claim: on that fifth run the racers
 * happened not to interleave and a shape that is unambiguously unsafe answered correctly. A check
 * reading `claims > 1` from a single race therefore fails roughly one run in five against code that
 * has not changed -- which is the same lucky-number mistake as asserting WHICH control is worse.
 *
 * So the two kinds of claim are measured differently, and that asymmetry is the instrument:
 *
 *   * CORRECTNESS IS UNIVERSAL -- the shipped shape must answer 1 on EVERY attempt.
 *   * BROKENNESS IS EXISTENTIAL -- a control need only duplicate ONCE across the attempts to be
 *     shown unsafe, because one duplicate release is one merchant told twice.
 */
const ATTEMPTS = 5;

/* ============================================================================ the child process */

if (in_array('--child', $argv, true)) {
    $shape = (string) getenv('REL_SHAPE');
    $holdId = (int) getenv('REL_HOLD');
    $dsn = (string) getenv('REL_DSN');
    $out = (string) getenv('REL_OUT');
    $sem = (string) getenv('REL_SEM');
    $store = (int) getenv('REL_STORE');
    $holder = (string) getenv('REL_HOLDER');
    $line = (string) getenv('REL_LINE');

    $pdo = new PDO($dsn, (string) getenv('REL_USER'), (string) getenv('REL_PASS'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    /* THE BARRIER. Without it the children start as fast as PHP can boot them, which is far enough
       apart that each one simply sees the previous one's committed write and no shape races at all
       -- a harness that would report every shape as correct. */
    $deadline = microtime(true) + 20;
    while (! file_exists($sem) && microtime(true) < $deadline) {
        usleep(2000);
    }

    $claimed = 0;
    $error = '';

    try {
        if ($shape === 'shipped') {
            /* WHAT THE CODE ACTUALLY DOES: one conditional statement, no transaction, no lock. */
            $st = $pdo->prepare('UPDATE product_stock_holds SET released_at = ?, updated_at = ?'
                . ' WHERE store_id = ? AND holder_type = ? AND holder_id = ? AND line_key = ?'
                . ' AND released_at IS NULL');
            $now = date('Y-m-d H:i:s');
            $st->execute([$now, $now, $store, 'merchant_commitment', $holder, $line]);
            $claimed = $st->rowCount() > 0 ? 1 : 0;
        } elseif ($shape === 'read_then_write') {
            /* CONTROL B. */
            $seen = $pdo->query('SELECT released_at FROM product_stock_holds WHERE id = ' . $holdId)
                ->fetchColumn();
            if ($seen === null || $seen === false) {
                $pdo->exec("UPDATE product_stock_holds SET released_at = '" . date('Y-m-d H:i:s')
                    . "' WHERE id = " . $holdId);
                $claimed = 1;
            }
        } elseif ($shape === 'read_lock_read') {
            /* CONTROL C -- the coupon shape. The plain read above the lock is what pins the
               snapshot, so the lock buys nothing and every waiter decides on a stale view. */
            $pdo->exec('START TRANSACTION');
            $pdo->query('SELECT released_at FROM product_stock_holds WHERE id = ' . $holdId)->fetchColumn();
            $pdo->query('SELECT id FROM release_parent WHERE id = ' . $store . ' FOR UPDATE')->fetchColumn();
            $seen = $pdo->query('SELECT released_at FROM product_stock_holds WHERE id = ' . $holdId)
                ->fetchColumn();
            if ($seen === null || $seen === false) {
                $pdo->exec("UPDATE product_stock_holds SET released_at = '" . date('Y-m-d H:i:s')
                    . "' WHERE id = " . $holdId);
                $claimed = 1;
            }
            $pdo->exec('COMMIT');
        } elseif ($shape === 'lock_first') {
            /* SHAPE D -- measured, not asserted. */
            $pdo->exec('START TRANSACTION');
            $pdo->query('SELECT id FROM release_parent WHERE id = ' . $store . ' FOR UPDATE')->fetchColumn();
            $seen = $pdo->query('SELECT released_at FROM product_stock_holds WHERE id = ' . $holdId)
                ->fetchColumn();
            if ($seen === null || $seen === false) {
                $pdo->exec("UPDATE product_stock_holds SET released_at = '" . date('Y-m-d H:i:s')
                    . "' WHERE id = " . $holdId);
                $claimed = 1;
            }
            $pdo->exec('COMMIT');
        } else {
            $error = 'unknown shape ' . $shape;
        }
    } catch (Throwable $e) {
        $error = get_class($e) . ': ' . $e->getMessage();
    }

    file_put_contents($out, $claimed . ' ' . $error . "\n", FILE_APPEND | LOCK_EX);
    exit(0);
}

/* =========================================================================== the parent process */

$opt = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => '', 'socket' => null];

foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $arg, $m) && array_key_exists($m[1], $opt)) {
        $opt[$m[1]] = ($m[1] === 'socket' && $m[2] === '') ? null : $m[2];
        continue;
    }
    fwrite(STDERR, 'usage: php ' . basename(__FILE__)
        . " [--socket=|--host= --port=] [--user=] [--pass=]\n");
    exit(2);
}

if ($opt['socket'] === null) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock'] as $c) {
        if (file_exists($c)) {
            $opt['socket'] = $c;
            echo "  using the unix socket at {$c}\n";
            break;
        }
    }
}

$database = 'inv002_release_verify_' . getmypid();

if (! preg_match('/verify/i', $database)) {
    fwrite(STDERR, "Refusing a database name that does not say it is throwaway: {$database}\n");
    exit(2);
}

$checks = 0;
$failures = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    echo $ok ? "  ok    {$what}\n"
        : "  FAIL  {$what}" . ($detail !== '' ? "\n          -- {$detail}" : '') . "\n";
    if (! $ok) {
        $failures++;
    }
}

echo "INV-002 -- ending a hold, under concurrency, on a real engine\n";
echo str_repeat('-', 78) . "\n";

$dsnServer = $opt['socket'] !== null
    ? "mysql:unix_socket={$opt['socket']}"
    : "mysql:host={$opt['host']};port={$opt['port']}";

try {
    $server = new PDO($dsnServer, $opt['user'], $opt['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, "No MySQL/MariaDB server reachable: {$e->getMessage()}\n");
    fwrite(STDERR, "If mysqld is absent: apt-get update FIRST, then apt-get install -y mariadb-server,\n");
    fwrite(STDERR, "then service mariadb start. See this file's preconditions.\n");
    exit(2);
}

echo '  server: ' . $server->query('SELECT VERSION()')->fetchColumn() . "\n";

$server->exec("DROP DATABASE IF EXISTS `{$database}`");
$server->exec("CREATE DATABASE `{$database}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$dsn = $dsnServer . ';dbname=' . $database;
$db = new PDO($dsn, $opt['user'], $opt['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

/*
 * THE LEDGER, WITH THE REAL MIGRATION'S UNIQUE KEY.
 *
 * `UNIQUE (store_id, holder_type, holder_id, line_key)` is what makes the ROW's own identity a
 * sufficient idempotence key: at most one row can exist per justification per line per store, so a
 * conditional update keyed on that tuple names at most one row. Reproduced here rather than assumed
 * because without the key the whole argument changes.
 */
$db->exec('CREATE TABLE product_stock_holds (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    store_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    variant_id BIGINT UNSIGNED NULL,
    line_key VARCHAR(64) NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    holder_type VARCHAR(32) NOT NULL,
    holder_id VARCHAR(64) NOT NULL,
    held_by BIGINT UNSIGNED NULL,
    note VARCHAR(191) NULL,
    expires_at TIMESTAMP NULL,
    released_at TIMESTAMP NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    UNIQUE KEY product_stock_holds_holder_line_unique (store_id, holder_type, holder_id, line_key)
) ENGINE=InnoDB');

/* The row control C and D take their lock on. In the real handler there is no such lock at all;
   this table exists only so the broken shapes can be exhibited. */
$db->exec('CREATE TABLE release_parent (
    id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    product_stock INT NOT NULL
) ENGINE=InnoDB');
$db->exec('INSERT INTO release_parent (id, product_stock) VALUES (7, 10)');

check(
    'the engine is InnoDB, so REPEATABLE READ and row locks are in play at all',
    (string) $db->query("SELECT ENGINE FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = '{$database}' AND TABLE_NAME = 'product_stock_holds'")->fetchColumn() === 'InnoDB'
);

/*
 * THE VARIABLE'S NAME DIFFERS BY SERVER AND THE WRONG ONE IS A FATAL ERROR, NOT A FALSE READING.
 * MariaDB 10.11 answers `SQLSTATE[HY000] 1193 Unknown system variable 'transaction_isolation'`;
 * `tx_isolation` is the name there, and MySQL 8 dropped `tx_isolation` for the longer one. Both are
 * tried, which is also why this is a probe rather than an assumption: the whole REPEATABLE READ
 * argument below rests on the answer.
 */
$isolation = '';
foreach (['@@transaction_isolation', '@@tx_isolation'] as $variable) {
    try {
        $isolation = (string) $db->query('SELECT ' . $variable)->fetchColumn();
        break;
    } catch (Throwable $e) {
        continue;
    }
}

check(
    'the transaction isolation level is REPEATABLE READ, which is what the hazard needs',
    stripos($isolation, 'REPEATABLE') !== false,
    $isolation === '' ? 'neither @@transaction_isolation nor @@tx_isolation exists here' : $isolation
);

$sem = sys_get_temp_dir() . '/inv002-release-' . getmypid();
@unlink($sem);

/**
 * Seed one live hold and race RACERS children at it in the given shape.
 *
 * @return array{claims: int, stamps: int, errors: list<string>}
 */
function race(PDO $db, string $dsn, array $opt, string $shape, string $sem): array
{
    $store = 7;
    $holder = 'walk-in-' . $shape;
    $line = '11:0';

    $db->exec('DELETE FROM product_stock_holds');
    $db->exec("INSERT INTO product_stock_holds
        (store_id, product_id, variant_id, line_key, quantity, holder_type, holder_id,
         expires_at, released_at, created_at, updated_at)
        VALUES ({$store}, 11, NULL, '{$line}', 4, 'merchant_commitment', '{$holder}',
                DATE_ADD(NOW(), INTERVAL 5 DAY), NULL, NOW(), NOW())");

    $holdId = (int) $db->lastInsertId();

    $out = sys_get_temp_dir() . '/inv002-release-out-' . $shape . '-' . getmypid();
    @unlink($out);
    touch($out);
    @unlink($sem);

    $env = [
        'REL_SHAPE' => $shape,
        'REL_HOLD' => (string) $holdId,
        'REL_DSN' => $dsn,
        'REL_OUT' => $out,
        'REL_SEM' => $sem,
        'REL_STORE' => (string) $store,
        'REL_HOLDER' => $holder,
        'REL_LINE' => $line,
        'REL_USER' => (string) $opt['user'],
        'REL_PASS' => (string) $opt['pass'],
    ];

    $pairs = [];
    foreach ($env as $k => $v) {
        $pairs[] = $k . '=' . escapeshellarg($v);
    }

    $cmd = implode(' ', $pairs) . ' php ' . escapeshellarg(__FILE__) . ' --child';

    $procs = [];
    for ($i = 0; $i < RACERS; $i++) {
        $pipes = [];
        $procs[] = proc_open($cmd, [], $pipes);
    }

    /* EVERY CHILD IS CONNECTED AND WAITING BEFORE ANY OF THEM DECIDES. */
    usleep(900000);
    touch($sem);

    foreach ($procs as $p) {
        if (is_resource($p)) {
            proc_close($p);
        }
    }

    $claims = 0;
    $errors = [];
    foreach (array_filter(explode("\n", (string) file_get_contents($out))) as $line_) {
        $parts = explode(' ', $line_, 2);
        $claims += (int) $parts[0];
        if (trim((string) ($parts[1] ?? '')) !== '') {
            $errors[] = trim((string) $parts[1]);
        }
    }

    @unlink($out);

    return [
        'claims' => $claims,
        'stamped' => $db->query('SELECT COUNT(*) FROM product_stock_holds WHERE released_at IS NOT NULL')
            ->fetchColumn() > 0,
        'errors' => $errors,
        'hold' => $holdId,
    ];
}

/* ------------------------------------------------------------------ A: what the code really does */

/**
 * Race one shape ATTEMPTS times and return every attempt's claim count.
 *
 * @return list<int>
 */
function attempts(PDO $db, string $dsn, array $opt, string $shape, string $sem): array
{
    $claims = [];
    $errors = [];

    for ($i = 0; $i < ATTEMPTS; $i++) {
        $r = race($db, $dsn, $opt, $shape, $sem);
        $claims[] = $r['claims'];
        $errors = array_merge($errors, $r['errors']);
    }

    check(
        "every racer of `{$shape}` completed without an error",
        $errors === [],
        implode(' | ', array_unique($errors))
    );

    echo '     ' . ATTEMPTS . ' x ' . RACERS . " concurrent releases -> claims "
        . implode(', ', $claims) . "\n";

    return $claims;
}

echo "\nA. SHIPPED -- one conditional UPDATE, no transaction, no lock\n";

$a = attempts($db, $dsn, $opt, 'shipped', $sem);

check(
    'EXACTLY ONE racer claims the release on EVERY attempt -- correctness is universal',
    array_unique($a) === [1],
    'claims per attempt: ' . implode(', ', $a) . ' -- more than one means the merchant is told '
        . 'twice that stock was released; zero means the door silently did nothing'
);

check(
    'the hold is stamped released, and exactly one row carries a released_at',
    (int) $db->query('SELECT COUNT(*) FROM product_stock_holds WHERE released_at IS NOT NULL')
        ->fetchColumn() === 1
);

/* --------------------------------------------------------- B and C: the controls, kept as broken */

echo "\nB. CONTROL (BROKEN) -- a plain read decides, an unconditional UPDATE writes\n";

$b = attempts($db, $dsn, $opt, 'read_then_write', $sem);

check(
    'the control is still broken: it duplicates on at least one attempt',
    max($b) > 1,
    'claims per attempt: ' . implode(', ', $b) . ' -- if this control has become correct on EVERY '
        . "attempt, the engine's behaviour changed and the argument for the shipped shape must be "
        . 're-measured rather than assumed'
);

echo "\nC. CONTROL (BROKEN) -- a plain read, THEN `FOR UPDATE`, then a plain read and a write\n";
echo "     the coupon shape: the snapshot is pinned by the read ABOVE the lock\n";

$c = attempts($db, $dsn, $opt, 'read_lock_read', $sem);

check(
    'the lock bought NOTHING: the locked control duplicates just as the unlocked one does',
    max($c) > 1,
    'claims per attempt: ' . implode(', ', $c)
);

/*
 * **WHICH OF THE TWO BROKEN SHAPES IS NUMERICALLY WORSE IS LUCK HERE, AND THIS SCRIPT ASSERTED THE
 * ORDERING UNTIL IT MEASURED IT.** The first version checked `C >= B`, because the coupon-cap
 * harness measured the locked shape writing MORE duplicates than the unlocked one (8 of a cap of 1,
 * against 5) and CLAUDE.md records that as the surprising half. Measured here across runs it read
 * B=2/C=5, B=4/C=3, B=5/C=3 -- so the check failed on correct code.
 *
 * WHY THE COUPON CASE IS DIFFERENT, which is the part worth keeping: there the decision rested on a
 * COUNT over a set the writers were adding to, so every waiter woke with a pre-queue count still
 * below the cap and the duplicate was DETERMINISTIC -- the lock made it reliable. Here the decision
 * rests on one row being NULL, which every stale reader sees identically whether it waited on a
 * lock or not, so the lock changes only how many racers interleave before the first commit.
 *
 * The property that holds is the weaker one, and it is the one that matters: a lock bought nothing.
 */
echo '     B max=' . max($b) . ' C max=' . max($c) . " -- which is numerically worse varies by run;\n";
echo "     see the note in this file for why the coupon case was deterministic and this is not.\n";

/* ------------------------------------------------------------------- D: measured, not asserted */

echo "\nD. MEASURED -- `FOR UPDATE` before ANY plain read\n";

$d = attempts($db, $dsn, $opt, 'lock_first', $sem);

echo "     CLAUDE.md's rule is that re-ordering the lock is NOT the correction, and the reason is\n";
echo "     that the real caller had already read first -- which is control C. With nothing read\n";
echo "     before the lock this shape may be sound; what matters is that it is three statements\n";
echo "     and a transaction where the shipped door is one statement and neither.\n";

if (array_unique($d) === [1]) {
    echo '     observed: SOUND on all ' . ATTEMPTS . " attempts. Still not worth adopting: it buys a\n";
    echo "     transaction and a lock to reach the answer one conditional UPDATE already gives,\n";
    echo "     and it becomes control C the moment any caller reads the row first.\n";
} else {
    echo '     observed: BROKEN (claims ' . implode(', ', $d) . "), which is CLAUDE.md's claim\n";
    echo "     holding even with nothing read before the lock.\n";
}

/* ------------------------------------------------------------------------------ the retry, serial */

echo "\nE. THE RETRY, SERIALLY -- the double-tap a merchant actually performs\n";

$db->exec('DELETE FROM product_stock_holds');
$db->exec("INSERT INTO product_stock_holds
    (store_id, product_id, variant_id, line_key, quantity, holder_type, holder_id,
     expires_at, released_at, created_at, updated_at)
    VALUES (7, 11, NULL, '11:0', 4, 'merchant_commitment', 'walk-in-retry',
            DATE_ADD(NOW(), INTERVAL 5 DAY), NULL, NOW(), NOW())");

$retryHold = (int) $db->lastInsertId();

$shipped = function () use ($db): int {
    $now = date('Y-m-d H:i:s');
    $st = $db->prepare('UPDATE product_stock_holds SET released_at = ?, updated_at = ?'
        . ' WHERE store_id = ? AND holder_type = ? AND holder_id = ? AND line_key = ?'
        . ' AND released_at IS NULL');
    $st->execute([$now, $now, 7, 'merchant_commitment', 'walk-in-retry', '11:0']);

    return $st->rowCount();
};

$firstRows = $shipped();
$firstStamp = (string) $db->query('SELECT released_at FROM product_stock_holds WHERE id = ' . $retryHold)
    ->fetchColumn();

sleep(1);

$secondRows = $shipped();
$secondStamp = (string) $db->query('SELECT released_at FROM product_stock_holds WHERE id = ' . $retryHold)
    ->fetchColumn();

check('the first release reports one affected row', $firstRows === 1, "rows={$firstRows}");

check(
    'the second release reports ZERO affected rows, which is what `already_released` is read from',
    $secondRows === 0,
    "rows={$secondRows}"
);

/*
 * THE RE-STAMP IS THE DEFECT A STATUS CODE CANNOT SEE. A door that re-stamped on every retry would
 * answer 200 both times and look perfect, while the merchant's answer to "when did that end?" moved
 * every time they tapped. The `sleep(1)` above is what makes a re-stamp detectable at all: with the
 * two calls inside the same second the timestamps would be equal and the check would pass for the
 * wrong reason.
 */
check(
    'the retry did NOT move released_at, so "when did that end?" stays answerable',
    $firstStamp === $secondStamp && $firstStamp !== '',
    "first={$firstStamp} second={$secondStamp}"
);

check(
    'the row was stamped and never deleted -- "released" and "never existed" are different facts',
    (int) $db->query('SELECT COUNT(*) FROM product_stock_holds WHERE id = ' . $retryHold)
        ->fetchColumn() === 1
);

/* ---------------------------------------------------------------------------------------- tidy up */

@unlink($sem);
$server->exec("DROP DATABASE `{$database}`");

echo "\n" . str_repeat('-', 78) . "\n";
echo "{$checks} checks, {$failures} failed\n";

exit($failures > 0 ? 1 : 0);
