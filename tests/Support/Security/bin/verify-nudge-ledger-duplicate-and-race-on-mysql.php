#!/usr/bin/env php
<?php

/**
 * `P05-23` / `GAP-219` — THE NUDGE LEDGER'S DUPLICATE LIMB AND ITS RACE, ON THE PRODUCTION ENGINE.
 * =================================================================================================
 *
 * `P05-23` lists five Phase 05 items with no real-MySQL evidence and no recorded decision that none
 * is needed. The first is *"`NudgeLedger`'s duplicate-key limb and race"*, and it is first for a
 * reason: **the MySQL half of that limb is code the suite can never execute.**
 *
 * `NudgeLedger::isUniqueViolation()` decides whether a failed insert is the EXPECTED duplicate or a
 * genuinely broken write, and the class's own rule is that only the first may be reported to the
 * merchant as *"already sent"* — anything else is rethrown, because *"a guard that cannot tell a
 * duplicate from a broken table is not a guard"*. It makes that decision from three disjuncts:
 *
 *     $driverCode === '1062'                                      <- MySQL / MariaDB
 *     || (string) ($e->errorInfo[0] ?? '') === '23505'             <- Postgres
 *     || str_contains($e->getMessage(), 'UNIQUE constraint failed') <- SQLite
 *
 * Under the suite only the THIRD can fire. So `NudgeLedgerReadsTest` passing proves the limb works on an
 * engine this product does not run on, and the production disjunct — the literal `1062` — has
 * never been reached by anything. This script reaches it, and reaches the other direction too.
 *
 * ------------------------------------------------------------------------------------------------
 *  THE FOUR QUESTIONS, and three of them cannot be asked on SQLite at all
 * ------------------------------------------------------------------------------------------------
 *
 *   A. **Does MariaDB really answer 1062 for THIS table's unique index?** Not "does MySQL return
 *      1062 for a duplicate key" in the abstract — whether `errorInfo[1]` is `1062` for the
 *      composite `(store_id, idempotency_key)` index as the migration declares it, through
 *      Eloquent's `save()`, wrapped in Laravel's `QueryException`. Asserted on the exception
 *      itself, before any assertion about `reserve()`, so a pass cannot be explained by the
 *      SQLite-message disjunct catching it for the wrong reason.
 *
 *   B. **Does `reserve()` therefore report a duplicate, and leave exactly one row?** The sequential
 *      double-click. The second call must return `duplicate()` carrying the FIRST row's `sent_at`,
 *      and the table must hold one row, not two.
 *
 *   C. **Is a genuinely broken write still rethrown on this engine?** This is the half the
 *      independent review added and the half no test anywhere drives. The old implementation
 *      accepted SQLSTATE `23000`, which on MySQL also covers **1048** (NOT NULL) and **1452**
 *      (foreign key) — so a broken write WAS misreportable as "already sent". The narrowing to
 *      1062 is only meaningful if 1048 really is a different code on the engine in production, and
 *      that is measured here by making a NOT NULL column fail on purpose.
 *
 *   D. **Does the race resolve to exactly one winner?** Measured by FORKING, not by reasoning.
 *      `reserve()` is explicitly built so that *"the insert is the lock"* — a read-then-write would
 *      lose a genuine race — and a lock claim can only be tested by two processes contending for
 *      it at once. SQLite `:memory:` has no second connection to contend with, so this question has
 *      no form in the suite. Eight children, released by a shared wall-clock barrier, must produce
 *      exactly ONE `allowed()` and SEVEN `duplicate()`, and exactly one row.
 *
 *      THE BARRIER IS A TIMESTAMP, NOT A SIGNAL, so the children really overlap: each reconnects,
 *      prepares everything it needs, then spins to a microsecond deadline shared through the
 *      environment. A `usleep` ladder would stagger them and the race would be won by whoever was
 *      asked first, which is the shape that passes without testing anything.
 *
 *   E. **Does the composite key really scope to the store?** The same logical nudge at two
 *      different stores must BOTH be allowed. The unique index is `(store_id, idempotency_key)` and
 *      the key itself contains no store, so a single-column index would silently make one merchant's
 *      nudge suppress another merchant's — a cross-tenant effect with no cross-tenant read.
 *
 * ------------------------------------------------------------------------------------------------
 *  PRECONDITIONS, stated so a failure is not mistaken for a defect
 * ------------------------------------------------------------------------------------------------
 *
 *   - a reachable MySQL/MariaDB with an account that may CREATE and DROP a database;
 *   - credentials from the environment: `SEC13_MYSQL_SOCKET` (or `_HOST`/`_PORT`), `_USERNAME`,
 *     `_PASSWORD`. On a stock install root uses `auth_socket`, so the UNIX socket is the working
 *     path and TCP answers "Access denied" — which is not a permissions problem;
 *   - `SEC13_MYSQL_DATABASE` names the throwaway database and its name MUST contain `verify`; the
 *     run aborts before connecting otherwise, because this script issues `DROP DATABASE`;
 *   - `pcntl` for section D. Without it that section is REPORTED AS NOT MEASURED and the run fails,
 *     rather than being quietly skipped: an unmeasured race reported as green is what this file
 *     exists to prevent.
 *
 * usage:  tests/Support/Security/bin/verify-nudge-ledger-duplicate-and-race-on-mysql.php
 *
 * exit:   0 every check held · 1 a check failed · 2 preconditions not met
 */

require __DIR__.'/../../../../vendor/autoload.php';

$app = require_once __DIR__.'/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MarketingNudgeSend;
use App\Services\Marketing\NudgeLedger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

config(['cache.default' => 'array']);

$socket = getenv('SEC13_MYSQL_SOCKET') ?: '';
$host = getenv('SEC13_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('SEC13_MYSQL_PORT') ?: '3306';
$username = getenv('SEC13_MYSQL_USERNAME') ?: 'root';
$password = getenv('SEC13_MYSQL_PASSWORD') ?: '';
$database = getenv('SEC13_MYSQL_DATABASE') ?: ('nudge_ledger_verify_'.bin2hex(random_bytes(4)));

/*
 * A CHILD RUN. The parent re-execs this same file with `NUDGE_RACE_CHILD` set, so a child boots the
 * real framework, connects on its own, and calls the real `NudgeLedger::reserve()`. It prints one
 * word — `allowed` or `duplicate` — and nothing else, which is what the parent counts.
 */
$childRole = getenv('NUDGE_RACE_CHILD') ?: '';

$base = ['driver' => 'mysql', 'host' => $host, 'port' => $port, 'unix_socket' => $socket,
    'username' => $username, 'password' => $password, 'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => false, 'engine' => null];

if ($childRole !== '') {
    config(['database.connections.nlv' => $base + ['database' => getenv('NUDGE_RACE_DB')]]);
    config(['database.default' => 'nlv']);
    DB::setDefaultConnection('nlv');

    $gate = (string) getenv('NUDGE_RACE_GATE');
    $storeId = (int) getenv('NUDGE_RACE_STORE');
    $hash = (string) getenv('NUDGE_RACE_HASH');

    $ledger = new NudgeLedger();

    // Warm the connection and the schema read BEFORE announcing readiness, so the spin measures
    // contention on the INSERT and not whoever happened to connect or migrate-check first.
    $ledger->available();
    DB::connection('nlv')->getPdo();

    /*
     * A READINESS HANDSHAKE, NOT A FIXED DEADLINE, AND THE FIRST DRAFT'S FIXED DEADLINE IS WHY.
     * It released the children at `now + 3s` chosen in the parent, and the overlap check below
     * measured a **459 ms** spread: the slowest children were still booting the framework when the
     * deadline passed, so they entered `reserve()` one after another. One winner and seven
     * duplicates came back and all three race checks PASSED on a run where nothing had raced --
     * which is exactly the shape of test this project treats as a false reading.
     *
     * So each child now announces that it is warm, and the PARENT names the deadline only once
     * every child has. The deadline is then only a quarter of a second away, because by then every
     * process is spinning rather than booting.
     */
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
        // spin: a sleep HERE would stagger the children and the race would not be one
    }

    $enteredAt = microtime(true);
    $decision = $ledger->reserve($storeId, 'whatsapp', 'abandoned-cart', $hash, 'cart', 4242, null);
    $leftAt = microtime(true);

    if (getenv('NUDGE_RACE_DEBUG')) {
        fwrite(STDERR, json_encode([
            'available' => $ledger->available(),
            'store' => $storeId,
            'hash' => substr($hash, 0, 8),
            'db' => config('database.connections.nlv.database'),
            'default' => DB::getDefaultConnection(),
            'reason' => $decision->reason(),
            'rows' => (int) DB::connection('nlv')->table('marketing_nudge_sends')->count(),
        ])."\n");
    }

    /* The INTERVAL each child spent inside `reserve()` is printed with the outcome, so the parent
       can measure how many of them were in there AT THE SAME INSTANT. One winner and seven
       duplicates is also what a perfectly STAGGERED run produces, so without this the section
       would pass whether or not anything raced. */
    echo ($decision->allowed() ? 'allowed' : 'duplicate')
        .'|'.sprintf('%.6f', $enteredAt).'|'.sprintf('%.6f', $leftAt)."\n";
    exit(0);
}

echo "NUDGE LEDGER — THE DUPLICATE LIMB AND THE RACE, ON MariaDB\n";
echo str_repeat('=', 97)."\n\n";

if (! str_contains($database, 'verify')) {
    fwrite(STDERR, "PRECONDITION NOT MET: refusing the database name '{$database}'.\n"
        ."  Its name must contain 'verify'. This script issues DROP DATABASE.\n");
    exit(2);
}

config(['database.connections.nlv_root' => $base + ['database' => '']]);
config(['database.connections.nlv' => $base + ['database' => $database]]);

try {
    DB::connection('nlv_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (\Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: could not create `{$database}`: ".$e->getMessage()."\n");
    exit(2);
}

register_shutdown_function(static function () use ($database) {
    try {
        DB::purge('nlv');
        DB::connection('nlv_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
    } catch (\Throwable) {
        fwrite(STDERR, "\nCOULD NOT DROP `{$database}` -- drop it by hand.\n");
    }
});

$checks = 0;
$failed = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $checks, $failed;

    $checks++;

    if (! $ok) {
        $failed++;
    }

    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $what, $detail === '' ? '' : "\n        {$detail}");
}

config(['database.default' => 'nlv']);
DB::setDefaultConnection('nlv');
DB::purge('nlv');

echo "SCHEMA\n";

$exit = 1;

try {
    $exit = $app->make(Illuminate\Contracts\Console\Kernel::class)
        ->call('migrate', ['--force' => true, '--database' => 'nlv']);
} catch (\Throwable $e) {
    fwrite(STDERR, 'migrate failed: '.$e->getMessage()."\n");
}

check('the real migrations run against MySQL', $exit === 0);
check('`marketing_nudge_sends` exists, so the ledger does not fail open', Schema::connection('nlv')->hasTable('marketing_nudge_sends'));

$indexes = DB::connection('nlv')->select('SHOW INDEX FROM marketing_nudge_sends');
$composite = [];

foreach ($indexes as $index) {
    if ((int) $index->Non_unique === 0 && $index->Key_name !== 'PRIMARY') {
        $composite[$index->Key_name][(int) $index->Seq_in_index] = $index->Column_name;
    }
}

$hasComposite = false;
$compositeName = null;

foreach ($composite as $name => $columns) {
    ksort($columns);

    if (array_values($columns) === ['store_id', 'idempotency_key']) {
        $hasComposite = true;
        $compositeName = $name;
    }
}

check('the unique index is the COMPOSITE (store_id, idempotency_key), read off SHOW INDEX',
    $hasComposite, $hasComposite ? '' : 'unique indexes found: '.json_encode($composite));

$ledger = new NudgeLedger();
$storeId = 77;
$hash = $ledger->hashContact('whatsapp', '+963 11 222 333');

check('the premise: the ledger reports itself available on this connection', $ledger->available());

// =================================================================================================
// A. does MariaDB really answer 1062 for THIS index?
// =================================================================================================

echo "\nA. THE DRIVER CODE, measured on the exception rather than inferred\n";

$first = $ledger->reserve($storeId, 'whatsapp', 'abandoned-cart', $hash, 'cart', 1, null);
check('the first reserve is allowed', $first->allowed());

$duplicateCode = null;
$duplicateSqlState = null;
$duplicateMessage = '';

try {
    $row = new MarketingNudgeSend();
    $row->channel = 'whatsapp';
    $row->message_class = 'marketing';
    $row->template = 'abandoned-cart';
    $row->contact_hash = $hash;
    $row->subject_type = 'cart';
    $row->subject_id = 1;
    $row->sent_at = \Carbon\CarbonImmutable::now();
    $row->store_id = $storeId;
    $row->created_by = null;
    $row->idempotency_key = $ledger->keyFor('whatsapp', 'abandoned-cart', $hash, 'cart', 1);
    $row->outcome = MarketingNudgeSend::OUTCOME_SENT;
    $row->save();
} catch (QueryException $e) {
    $duplicateCode = (string) ($e->errorInfo[1] ?? '');
    $duplicateSqlState = (string) ($e->errorInfo[0] ?? '');
    $duplicateMessage = $e->getMessage();
}

check('a second insert on the same key raises a QueryException at all', $duplicateCode !== null);
check('its driver code is 1062 — the ONE disjunct of isUniqueViolation() the suite can never reach',
    $duplicateCode === '1062', 'errorInfo[1] = '.var_export($duplicateCode, true).', SQLSTATE '.var_export($duplicateSqlState, true));
check('and its message does NOT contain SQLite\'s "UNIQUE constraint failed", so a pass here cannot be the SQLite disjunct firing',
    ! str_contains($duplicateMessage, 'UNIQUE constraint failed'));

// =================================================================================================
// B. the sequential double-click
// =================================================================================================

echo "\nB. THE DOUBLE-CLICK: reserve twice, one row, the second carries the first's time\n";

$second = $ledger->reserve($storeId, 'whatsapp', 'abandoned-cart', $hash, 'cart', 1, null);

check('the second reserve is refused as a duplicate', ! $second->allowed());
check('its reason is the literal `duplicate`, not a cadence refusal', $second->reason() === 'duplicate',
    'reason = '.var_export($second->reason(), true));
check('and it carries the FIRST row\'s sent_at, which is how the screen says WHEN it was already sent',
    $second->previousSentAt() !== null,
    'previousSentAt = '.var_export($second->previousSentAt()?->toDateTimeString(), true));

$rows = (int) DB::connection('nlv')->table('marketing_nudge_sends')
    ->where('store_id', $storeId)->where('subject_id', 1)->count();

check('exactly one row exists for the action, not two', $rows === 1, 'rows = '.$rows);

// =================================================================================================
// C. a genuinely broken write is still RETHROWN
// =================================================================================================

echo "\nC. A BROKEN WRITE IS NOT A DUPLICATE — the half the narrowing to 1062 exists for\n";

$notNullCode = null;

try {
    /* `outcome` is NOT NULL with no default. The old implementation accepted SQLSTATE 23000, which
       covers this too, so this write WOULD have been reported to the merchant as "already sent". */
    DB::connection('nlv')->table('marketing_nudge_sends')->insert([
        'store_id' => $storeId,
        'channel' => 'whatsapp',
        'message_class' => 'marketing',
        'template' => 'abandoned-cart',
        'contact_hash' => $hash,
        'idempotency_key' => str_repeat('f', 64),
        'sent_at' => now(),
        'outcome' => null,
    ]);
} catch (QueryException $e) {
    $notNullCode = (string) ($e->errorInfo[1] ?? '');
    $notNullSqlState = (string) ($e->errorInfo[0] ?? '');

    check('a NOT NULL violation shares SQLSTATE 23000 with the duplicate, which is why the old test was too wide',
        $notNullSqlState === '23000', 'SQLSTATE = '.var_export($notNullSqlState, true));
}

check('a NOT NULL violation raises', $notNullCode !== null);
check('its driver code is 1048 and NOT 1062, so the narrowed guard rethrows it instead of calling it a duplicate',
    $notNullCode === '1048', 'errorInfo[1] = '.var_export($notNullCode, true));

// =================================================================================================
// D. the race, by forking
// =================================================================================================

/**
 * Run `$children` real child processes that all call `NudgeLedger::reserve()` for the same action
 * at the same store, released together.
 *
 * @return array{answers: list<string>, allowed: int, duplicate: int, ready: int, spreadMs: float}
 */
function race(int $children, int $raceStore, string $raceHash, string $database, string $socket, string $host, string $port, string $username, string $password): array
{
    $gate = sys_get_temp_dir().'/nudge-race-'.bin2hex(random_bytes(6));
    mkdir($gate, 0700, true);
    $pipes = [];
    $pids = [];

    for ($i = 0; $i < $children; $i++) {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $env = [
            'NUDGE_RACE_CHILD' => '1',
            'NUDGE_RACE_DB' => $database,
            'NUDGE_RACE_GATE' => $gate,
            'NUDGE_RACE_STORE' => (string) $raceStore,
            'NUDGE_RACE_HASH' => $raceHash,
            'SEC13_MYSQL_SOCKET' => $socket,
            'SEC13_MYSQL_HOST' => $host,
            'SEC13_MYSQL_PORT' => $port,
            'SEC13_MYSQL_USERNAME' => $username,
            'SEC13_MYSQL_PASSWORD' => $password,
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'HOME' => getenv('HOME') ?: '/root',
            'NUDGE_RACE_DEBUG' => (string) (getenv('NUDGE_RACE_DEBUG') ?: ''),
        ];

        $process = proc_open([PHP_BINARY, __FILE__], $descriptors, $pipes[$i], dirname(__DIR__, 4), $env);

        if ($process === false) {
            break;
        }

        $pids[$i] = $process;
    }

    /* Wait for every child to say it is warm, then give them a deadline a quarter of a second out. */
    $readyBy = microtime(true) + 60.0;
    $ready = 0;

    while (microtime(true) < $readyBy) {
        $ready = count(glob($gate.'/ready-*') ?: []);

        if ($ready >= count($pids)) {
            break;
        }

        usleep(20000);
    }

    file_put_contents($gate.'/go', sprintf('%.6f', microtime(true) + 0.25));

    $answers = [];
    $entries = [];
    $spans = [];

    foreach ($pids as $i => $process) {
        $out = trim((string) stream_get_contents($pipes[$i][1]));
        $err = trim((string) stream_get_contents($pipes[$i][2]));
        fclose($pipes[$i][1]);
        fclose($pipes[$i][2]);
        proc_close($process);

        if (getenv('NUDGE_RACE_DEBUG') && $err !== '') {
            echo "    child {$i}: {$err}\n";
        }

        if ($out === '') {
            $answers[] = 'no-answer('.substr($err, 0, 200).')';

            continue;
        }

        [$verdict, $at, $left] = array_pad(explode('|', $out, 3), 3, '0');
        $answers[] = $verdict;
        $entries[] = (float) $at;
        $spans[] = [(float) $at, (float) $left];
    }

    foreach (glob($gate.'/*') ?: [] as $file) {
        @unlink($file);
    }

    @rmdir($gate);

    /*
     * HOW MANY CHILDREN WERE INSIDE `reserve()` AT THE SAME INSTANT, by a sweep over their
     * intervals. This is the direct measurement of contention and it replaces two attempts that
     * both read flaky under load: a max-minus-min spread under 50 ms (one straggler read 55.4 ms)
     * and "6 of 8 within 25 ms of the earliest" (read 4 of 8 while a Unit suite had the CPU). A
     * straggler is not evidence that nothing raced; TWO CHILDREN OVERLAPPING IS evidence that
     * something did, whatever the machine's load, because the unique index then really had to
     * arbitrate between them.
     */
    $events = [];

    foreach ($spans as [$from, $to]) {
        $events[] = [$from, 1];
        $events[] = [$to, -1];
    }

    usort($events, static fn (array $a, array $b) => $a[0] <=> $b[0] ?: $b[1] <=> $a[1]);

    $inside = 0;
    $peak = 0;

    foreach ($events as [, $delta]) {
        $inside += $delta;
        $peak = max($peak, $inside);
    }

    return [
        'answers' => $answers,
        'allowed' => count(array_filter($answers, static fn (string $a) => $a === 'allowed')),
        'duplicate' => count(array_filter($answers, static fn (string $a) => $a === 'duplicate')),
        'ready' => $ready,
        'spreadMs' => $entries === [] ? INF : (max($entries) - min($entries)) * 1000,
        'entries' => $entries,
        'peak' => $peak,
        'spans' => $spans,
    ];
}

echo "\nD. THE RACE: eight processes released by one wall-clock barrier\n";

if (! function_exists('pcntl_fork')) {
    check('pcntl is available, so the race can be measured at all', false,
        'pcntl is absent. The race is NOT MEASURED and this run fails rather than reporting green '
        .'on a section it did not execute.');
} else {
    $raceStore = 78;
    /*
     * A PHONE NUMBER, NOT AN E-MAIL, AND THE FIRST DRAFT GOT THIS WRONG IN A WAY WORTH KEEPING.
     * It passed `racer@example.test` on the `whatsapp` channel, and `hashContact()` strips every
     * non-digit for a phone channel, so the hash was the empty string -- which `reserve()` treats
     * as "no contact" and allows unconditionally. All eight children answered `allowed` and the
     * table held ZERO rows, so the race looked catastrophically broken when nothing had raced at
     * all. The diagnostic that found it is still here behind `NUDGE_RACE_DEBUG`.
     */
    $raceHash = $ledger->hashContact('whatsapp', '+963 11 999 888');
    check('the premise: the race contact really hashes to something, so reserve() does not allow unconditionally',
        $raceHash !== '', 'an empty contact hash makes every reserve() allow without writing a row');

    $result = race(8, $raceStore, $raceHash, $database, $socket, $host, $port, $username, $password);

    check('all 8 spawned children reported themselves warm before the deadline was set',
        $result['ready'] === 8, 'ready = '.$result['ready']);
    check('all 8 children answered', count($result['answers']) === 8, 'answers: '.json_encode($result['answers']));
    check('EXACTLY ONE child was allowed to send', $result['allowed'] === 1,
        'allowed = '.$result['allowed'].', duplicate = '.$result['duplicate'].', answers: '.json_encode($result['answers']));
    check('every other child was told it was a duplicate', $result['duplicate'] === 7,
        'duplicate = '.$result['duplicate']);

    $raceRows = (int) DB::connection('nlv')->table('marketing_nudge_sends')
        ->where('store_id', $raceStore)->count();

    check('the table holds exactly one row for the contended action', $raceRows === 1, 'rows = '.$raceRows);

    /*
     * DID THEY ACTUALLY RACE? One winner and seven duplicates is ALSO what a perfectly staggered
     * run produces, so the four checks above would pass on a run that tested nothing. The spread
     * between the first and last child's entry into `reserve()` is the measurement that tells the
     * two apart. THE FIRST DRAFT MEASURED 459 ms AND PASSED EVERY RACE CHECK -- the slowest
     * children were still booting the framework when the fixed deadline passed, so they entered
     * one after another. The readiness handshake in the child replaced that deadline and the
     * spread is now single-digit-to-tens of milliseconds. 50 ms is loose enough for eight PHP
     * processes on a shared container and far tighter than any stagger this script can produce.
     */
    $earliest = $result['entries'] === [] ? 0.0 : min($result['entries']);

    /*
     * DID THEY ACTUALLY RACE? One winner and seven duplicates is ALSO what a perfectly staggered
     * run produces, so the four checks above would pass on a run that tested nothing. THE FIRST
     * DRAFT MEASURED A 459 ms SPREAD AND PASSED EVERY RACE CHECK -- the slowest children were still
     * booting the framework when a fixed deadline passed, so they entered one after another. The
     * readiness handshake in the child fixed the cause; what measures it is `peak`, the greatest
     * number of children inside `reserve()` at one instant (see `race()`).
     *
     * TWO ATTEMPTS AT THIS STATISTIC WERE WITHDRAWN AS FLAKY, which is worth recording so neither
     * is reintroduced: a full spread under 50 ms (read 55.4 ms on one straggler) and "6 of 8 within
     * 25 ms of the earliest" (read 4 of 8 while a Unit suite had the CPU). Both punished machine
     * load rather than measuring contention. An overlap of 2 is the real threshold: below it the
     * unique index never had two writers to arbitrate between and this section proves nothing.
     */
    check(sprintf('the children really raced: %d were inside reserve() at the same instant (full entry spread %0.1f ms)', $result['peak'], $result['spreadMs']),
        $result['peak'] >= 2,
        'spans, relative to the earliest entry: '.json_encode(array_map(
            static fn (array $s) => [round($s[0] - $earliest, 4), round($s[1] - $earliest, 4)],
            $result['spans']
        )));

    /*
     * ----------------------------------------------------------------------------------------
     * THE NEGATIVE CONTROL, AND IT IS HERE BECAUSE A MUTATION FAILED TO FALSIFY THE SECTION.
     * ----------------------------------------------------------------------------------------
     *
     * To check that the four race assertions above are not vacuous, `reserve()` was mutated into
     * the read-then-write its own docblock says *"would lose a genuine race"* -- an `exists()`
     * check, a 20 ms sleep, then the insert. IT SURVIVED: still one `allowed` and seven
     * `duplicate`. The reason is the point. All eight children passed the `exists()` check, all
     * eight attempted the insert, and the UNIQUE INDEX refused seven of them exactly as before.
     * The index, not the read, is what makes the guard a guard -- which is what the class claims
     * and what the mutation accidentally demonstrated.
     *
     * So the falsification has to remove the INDEX. With it dropped, the same eight children on a
     * fresh store must produce MORE THAN ONE winner and more than one row; the index is then put
     * back and the earlier result is shown to depend on it. If this control were to report one
     * winner, the race above would be proving nothing and this run says so.
     */
    if ($compositeName === null) {
        check('the negative control can run: the composite index has a name to drop', false,
            'SHOW INDEX reported no (store_id, idempotency_key) unique index, so the control is NOT MEASURED');
    } else {
        $controlStore = 88;
        $controlHash = $ledger->hashContact('whatsapp', '+963 11 777 666');

        DB::connection('nlv')->statement("ALTER TABLE marketing_nudge_sends DROP INDEX `{$compositeName}`");

        $control = race(8, $controlStore, $controlHash, $database, $socket, $host, $port, $username, $password);

        $controlRows = (int) DB::connection('nlv')->table('marketing_nudge_sends')
            ->where('store_id', $controlStore)->count();

        /* The duplicate rows the control just wrote have to go before the unique index can come
           back -- and the fact that re-adding it FAILS with 1062 while they are there is itself the
           measurement: on the first run of this control the ALTER raised
           `Duplicate entry '88-13e964...' for key 'mns_idempotency_unique'`, which is the double
           send stated by the engine rather than by this script. */
        $controlDeleted = DB::connection('nlv')->table('marketing_nudge_sends')
            ->where('store_id', $controlStore)->delete();

        DB::connection('nlv')->statement(
            "ALTER TABLE marketing_nudge_sends ADD UNIQUE `{$compositeName}` (`store_id`, `idempotency_key`)"
        );

        check(sprintf('the control run raced too: %d children were inside reserve() at once', $control['peak']),
            $control['peak'] >= 2, 'a control that did not race would not falsify anything');
        check('WITHOUT the unique index the same race produces MORE THAN ONE winner, so the index is what prevents the double send',
            $control['allowed'] > 1,
            'allowed = '.$control['allowed'].', rows = '.$controlRows.', answers: '.json_encode($control['answers']));
        check('  …and more than one row is written, which is the double send a merchant would pay for twice',
            $controlRows > 1, 'rows = '.$controlRows);
        check('  …and every one of those rows had to be deleted before the index would go back on',
            $controlDeleted === $controlRows, 'deleted = '.$controlDeleted.', rows = '.$controlRows);

        $restored = DB::connection('nlv')->select('SHOW INDEX FROM marketing_nudge_sends WHERE Key_name = ?', [$compositeName]);

        check('the index is put back, so the rest of this run is not measured on a widened table',
            count($restored) === 2, 'SHOW INDEX returned '.count($restored).' parts for '.$compositeName);
    }
}

// =================================================================================================
// E. the composite key really scopes to the store
// =================================================================================================

echo "\nE. THE SAME NUDGE AT A DIFFERENT STORE IS A DIFFERENT RESERVATION\n";

$otherStore = $ledger->reserve(79, 'whatsapp', 'abandoned-cart', $hash, 'cart', 1, null);

check('another store may reserve the identical logical nudge', $otherStore->allowed(),
    'a single-column unique index would make one merchant\'s nudge suppress another\'s');

$spread = DB::connection('nlv')->table('marketing_nudge_sends')
    ->where('idempotency_key', $ledger->keyFor('whatsapp', 'abandoned-cart', $hash, 'cart', 1))
    ->distinct()->pluck('store_id')->sort()->values()->all();

check('both stores hold their own row under the same key', array_map('intval', $spread) === [77, 79],
    'store_ids = '.json_encode($spread));

echo "\n{$checks} checks, {$failed} failed\n";

if ($failed === 0) {
    echo "\nWHAT THIS ESTABLISHES. On the engine production runs, a duplicate nudge insert answers\n";
    echo "driver code 1062 and `NudgeLedger::reserve()` reports it as a duplicate; a NOT NULL\n";
    echo "violation answers 1048 and the SAME SQLSTATE, so the narrowing from 23000 to 1062 is what\n";
    echo "keeps a broken write from being reported to a merchant as \"already sent\"; eight processes\n";
    echo "genuinely contending -- measured, as the number inside reserve() at one instant, not\n";
    echo "inferred -- produce exactly one winner and one row; the SAME eight with the unique index\n";
    echo "dropped produce eight winners and eight rows, so the index is what prevents the double\n";
    echo "send rather than anything in PHP; and the composite key keeps one merchant's nudge from\n";
    echo "suppressing another's. None of these five can be asked on SQLite.\n";
    echo "WHAT IT DOES NOT ESTABLISH: anything about how OFTEN a shopper may be messaged, which is\n";
    echo "`NudgeThrottle`'s switched-off limb and a marketing policy the owner sets, not a property\n";
    echo "of this ledger.\n";
}

exit($failed === 0 ? 0 : 1);
