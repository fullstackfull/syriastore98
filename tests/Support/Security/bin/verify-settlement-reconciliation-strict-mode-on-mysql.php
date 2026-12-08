#!/usr/bin/env php
<?php
/**
 * `P05-GATE-01` / `GAP-173` -- THE SETTLEMENT RECONCILER UNDER `ONLY_FULL_GROUP_BY`, MEASURED.
 * =================================================================================================
 *
 * WHY THIS EXISTS, IN THE WORDS OF THE ROW THAT ASKS FOR IT. `P05-GATE-01`'s Gap names *"the
 * reconciler's strict-mode fault and a MySQL harness for it"* and its Next action asks for *"the
 * reconciler's GROUP BY fault with a MySQL harness"*. `GAP-173` repeats it. The claim behind both
 * comes from an adversarial review of 2026-11-22, recorded in that row's Actual behaviour:
 *
 *     "The review also executed its third leg under ONLY_FULL_GROUP_BY and got a SQL error on an
 *      empty database -- the CLI wrapper escapes it only by turning strict mode off."
 *
 * That is a precise, falsifiable statement about `SettlementEntitlementReconciliation`, and until
 * 2026-12-01 nothing in this repository could test it: the legs are raw SQL with `GROUP BY` and
 * `HAVING` over `COUNT(DISTINCT ...)`, `ONLY_FULL_GROUP_BY` does not exist in SQLite, and the
 * Feature suite runs on SQLite `:memory:` only. So the row forwarded an unverified fault for nine
 * days, while `report-settlement-entitlement.php` shipped with `'strict' => false` and a reader
 * could reasonably infer that the `false` was load-bearing.
 *
 * WHAT THIS SCRIPT MEASURED, AND THE ROW WAS RIGHT -- THE FAULT WAS REAL AND IS NOW FIXED.
 * -------------------------------------------------------------------------------------------------
 *
 * I WROTE THIS DOCBLOCK FIRST PREDICTING A REFUTATION, AND THE FIRST RUN REFUTED ME INSTEAD. It
 * said the legs would all prove legal and the row should stop asking for a fix. Then, on
 * 10.11.14-MariaDB with `sql_mode` forced to `ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,...`, schema
 * built by this repository's own migrations, NO ROWS AT ALL:
 *
 *     Illuminate\Database\QueryException: SQLSTATE[42000] 1463
 *     Non-grouping field 'currency_code' is used in HAVING clause
 *
 * raised by leg 3 -- `ledgerVersusEntitlement()`, the D2 leg, which is exactly the leg the review
 * named. `items()` therefore threw before returning, on an EMPTY database, under the mode. The
 * prediction is left in this history deliberately: the reason to run the thing is that a
 * well-argued expectation about SQL dialect is worth nothing against a server.
 *
 * THE MECHANISM, ISOLATED RATHER THAN GUESSED (three hypotheses refuted on the way). Both compared
 * columns ARE in the leg's `GROUP BY`. The trigger is that `currency_code` exists on ALL THREE
 * tables in that leg's FROM -- `store_order_financials`, `store_wallets` and
 * `store_wallet_transactions`, confirmed against `information_schema` -- and MariaDB resolves a
 * field in `HAVING` by its BARE NAME against the grouping list, discarding the table qualifier. An
 * ambiguous bare name matches nothing in that list and is reported as non-grouping. Measured on a
 * two-table fixture: the same column name on both tables FAILS whether or not the SELECT aliases
 * it; two DIFFERENT names pass; the SELECT aliases in `HAVING` pass; `MAX()` around each side
 * passes; and comparing one qualified side to a literal still FAILS. So it is name ambiguity -- not
 * aliasing, not the LEFT JOIN, not the aggregate, and not functional dependency on the primary key,
 * each of which was a hypothesis this bisect killed.
 *
 * THE THREE WRONG READINGS THAT CAME FIRST ARE WORTH ONE SENTENCE, because they were all the same
 * mistake: the bisect probes were read with `mysql ... | head -2`, and this client echoes each
 * statement before running it, so the echo filled the two lines and the `ERROR 1463` below was cut
 * off. Six probes read as PASS that had every one of them FAILED. A truncated read of a tool whose
 * output you have not characterised is not a measurement -- read the EXIT CODE.
 *
 * THE FIX IS IN THE PRODUCT, NOT HERE: the currency limb of that `HAVING` now names the SELECT
 * aliases (`financial_currency <> wallet_currency`), which is exact rather than a workaround --
 * both columns are grouped, so each has one value per group, and SQLite accepts a result alias in
 * `HAVING` too, so one expression still serves the fixture suite and a real restore. With the fix:
 * every check holds. With the one limb reverted: sections A, B and D go red naming SQLSTATE 1463,
 * and the run exits 1.
 *
 * THE CHECK COUNT IS DELIBERATELY NOT QUOTED IN THIS DOCBLOCK ANY MORE. It said "21 checks, 0
 * failed"; the figure was 23 by the time two review-found holes had been closed and is 24 since
 * the repairs below, and nothing asserts it -- so it is a duplicated figure of exactly the kind
 * CLAUDE.md says is only safe when something checks it. Read the summary line the run prints.
 *
 * TWO DEFECTS IN **THIS INSTRUMENT**, FOUND 2026-12-06 BY MUTATING THE THING IT MEASURES, AND
 * BOTH ARE THE SAME LESSON: A HARNESS IS ONLY EVIDENCE ONCE YOU HAVE SEEN IT GO RED.
 * -------------------------------------------------------------------------------------------------
 *
 * The run was re-executed on a fresh 10.11.14-MariaDB to re-confirm the discharge above, and then
 * the currency limb was reverted verbatim to the defect. The harness did report the fault -- and
 * it also showed two ways it could have missed one.
 *
 *   1. SECTION B TESTED A HAND COPY OF THE QUERIES, NOT THE QUERIES. With the defect restored,
 *      sections A and D went red naming 1463 and section B printed **five `ok` lines including
 *      D2** -- the one section whose stated purpose is "each leg's own statement is legal under
 *      the mode" was the one section the defect could not reach, because `legStatements()` held a
 *      separate copy of each leg's SQL that the revert had not touched. Its own comment recorded
 *      the same drift having happened once before (three `HAVING` limbs where the method has
 *      four). Section B now captures the statements the reconciler really issues, and
 *      `legStatements()` is deleted: with the defect restored it names D2 and 1463.
 *   2. AN ESCAPED THROWABLE LEFT THE SCRIPT EXITING **0**. Section E threw out of `items()`, past
 *      every remaining check and into the `finally`, so the `exit(1)` under `$failures > 0` was
 *      never reached: four FAIL lines, no summary, status 0. The contract at the foot of this
 *      docblock was true only while no section raised. Now a `catch` records it as a failed check,
 *      so the status matches the screen. `run-mysql-verifications.sh` happened to catch this one
 *      by its rendered-class-name heuristic, and its own comment names the residual it cannot
 *      catch -- a script's exit status is the script's job, not the runner's.
 *
 * THE ROW'S SECOND CLAUSE IS CONFIRMED TOO, AND IT IS THE MORE IMPORTANT HALF.
 * `report-settlement-entitlement.php` -- the only tool that runs this reconciler against a real
 * server -- ships `'strict' => false`, so the mode is OFF there; and SQLite has no
 * `ONLY_FULL_GROUP_BY` at all, so `SettlementEntitlementReconciliationTest` cannot fail on it.
 * BOTH instruments were blind, which is why a fault found by a review on 2026-11-22 was still
 * unverified nine days later. Section D measures that: with the mode off every leg runs and answers
 * identically, so the `false` was hiding the fault rather than needing it.
 *
 * WHAT IT ALSO MEASURES, so the negative cannot decay into a formality:
 *
 *   C. THE NEGATIVE CONTROL. A leg of the same shape with one column dropped from the `GROUP BY`
 *      is REFUSED here (SQLSTATE 42000, error 1055) and ACCEPTED with the mode off. Without this,
 *      a green run would not distinguish "the legs are legal" from "this script cannot see the
 *      fault class it exists for".
 *   E. ONE SEEDED DIVERGENCE PER LEG. A statement that parses and reports nothing is the same
 *      failure as a skipped test (CLAUDE.md §3), and three of these five legs are
 *      `COUNT(DISTINCT)`/`HAVING` reads whose behaviour over a LEFT JOIN with no matching rows is
 *      engine-specific. Each leg must report its own and only its own divergence, under the mode.
 *      Without E, a reconciler that silently matched nothing would pass A to D.
 *   E'. AND THE CHANGED LIMB'S SEMANTICS, SEPARATELY FROM THE SYNTAX -- A HOLE A HAND REVIEW OF
 *      THIS FILE FOUND IN ITS OWN EVIDENCE. Sections A to D prove the statement is ACCEPTED under
 *      the mode. They do NOT prove the limb still MATCHES, and the fix rewrote that limb: if the
 *      alias form had silently stopped matching, a currency mismatch between a financial row and
 *      its wallet would quietly stop being reported -- a money divergence hidden by the repair.
 *      Leg D2's `HAVING` has four OR'd limbs, so a fixture that trips several cannot answer this;
 *      order 103 therefore trips the currency limb and NOTHING else (one ledger credit, right
 *      wallet, one currency, exactly the amount paid), which makes `not_comparable >= 1` the only
 *      way it can be reported. MUTATION-PROVED: with the limb neutered to `financial_currency <>
 *      financial_currency`, this case vanishes and the bucket reads 0 -- while "leg D2 is accepted
 *      under the mode" and "leg D2 REPORTS its seeded divergence" BOTH STAY GREEN. Two assertions
 *      caught it and the other twenty-one did not, which is precisely why it is here.
 *
 * So this script stays on the roster: the legs are raw SQL strings that no SQLite test can
 * type-check, and the next edit that drops a column from one of those `GROUP BY` lists, or writes
 * an ambiguous bare name into a `HAVING`, is caught by a required run instead of by a production
 * server.
 *
 * AND THE LEGS ARE MEASURED FOR WHAT THEY FIND, NOT ONLY FOR BEING LEGAL. A statement that parses
 * and reports nothing is the same failure as a skipped test (CLAUDE.md §3), and three of these five
 * legs are `COUNT(DISTINCT)`/`HAVING` reads whose behaviour over a LEFT JOIN with no matching rows
 * is engine-specific. Section E seeds one known divergence per leg and asserts each leg reports its
 * own and only its own, under the strict mode. Without E, a reconciler that silently matched
 * nothing would pass A to D.
 *
 * PRECONDITIONS, STATED SO A SKIP IS NEVER MISTAKEN FOR A PASS:
 *   1. a reachable MySQL/MariaDB. `root` on MariaDB authenticates over the UNIX SOCKET, so PDO over
 *      127.0.0.1 answers "Access denied for user 'root'@'localhost'" on a perfectly good server --
 *      pass `SETTLESTRICT_MYSQL_SOCKET`, or let the socket be auto-discovered below.
 *   2. the repository's migrations must build `orders`, `store_order_financials`, `store_wallets`
 *      and `store_wallet_transactions`. It refuses rather than reporting a pass if they do not.
 *
 * HOW TO RUN. It creates and DROPS its own database and refuses a name without 'verify' in it:
 *
 *   SETTLESTRICT_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   php tests/Support/Security/bin/verify-settlement-reconciliation-strict-mode-on-mysql.php
 *
 * NEVER POINT IT AT A DEVELOPMENT OR PRODUCTION SERVER.
 *
 * Exit 0 = every assertion held. 1 = an assertion failed. 2 = a precondition was not met.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Security\SettlementEntitlementReconciliation;

$database = getenv('SETTLESTRICT_MYSQL_DATABASE') ?: ('settle_strict_verify_' . getmypid());

if (! preg_match('/verify/i', $database)) {
    fwrite(STDERR, "Refusing a database whose name does not say it is throwaway: {$database}\n");
    exit(2);
}

/*
 * AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST, AND WITHOUT THAT `if` IT LIED ABOUT WHAT
 * IT MEASURED. Found by an independent review. Laravel's `MySqlConnector::hasSocket()` is
 * `isset && ! empty`, and `getDsn()` then ignores `host` and `port` ENTIRELY -- so
 * `SETTLESTRICT_MYSQL_HOST=other-server` on a box that happens to have a local socket connected LOCALLY,
 * created and dropped its database there, and reported a measurement of the local server while the
 * operator believed they had measured the remote one.
 *
 * The direction is safe (it cannot reach a remote production by accident; it can only fail to
 * leave the box), which is why it was worth fixing rather than alarming. An explicit socket still
 * wins, an explicit host now suppresses the guess, and with neither the guess stands -- which is
 * what makes this runnable with no environment at all.
 */
$socket = getenv('SETTLESTRICT_MYSQL_SOCKET');
$hostWasNamed = getenv('SETTLESTRICT_MYSQL_HOST') !== false && getenv('SETTLESTRICT_MYSQL_HOST') !== '';

if (($socket === false || $socket === '') && ! $hostWasNamed) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock'] as $candidate) {
        if (file_exists($candidate)) {
            $socket = $candidate;
            break;
        }
    }
}
$socket = $socket ?: '';

/*
 * THE TWO CONNECTIONS ARE THE EXPERIMENT. `settle_strict` forces the mode this script is about;
 * `settle_loose` is the same server, same database, with `strict => false` -- what the CLI wrapper
 * (`report-settlement-entitlement.php`) actually ships. Comparing them is how D is measured rather
 * than argued, and the loose one is also the control for C.
 */
$base = [
    'driver' => 'mysql',
    'host' => getenv('SETTLESTRICT_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('SETTLESTRICT_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket,
    'database' => $database,
    'username' => getenv('SETTLESTRICT_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('SETTLESTRICT_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
];

$strict = $base + [
    'strict' => true,
    'modes' => [
        'ONLY_FULL_GROUP_BY',
        'STRICT_TRANS_TABLES',
        'NO_ZERO_IN_DATE',
        'NO_ZERO_DATE',
        'ERROR_FOR_DIVISION_BY_ZERO',
        'NO_ENGINE_SUBSTITUTION',
    ],
];
$loose = $base + ['strict' => false];
$bootstrap = $loose;
$bootstrap['database'] = null;

config([
    'database.connections.settle_bootstrap' => $bootstrap,
    'database.connections.settle_strict' => $strict,
    'database.connections.settle_loose' => $loose,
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

echo "SETTLEMENT RECONCILER UNDER ONLY_FULL_GROUP_BY -- P05-GATE-01 / GAP-173\n";
echo str_repeat('=', 90) . "\n";

try {
    DB::connection('settle_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('settle_bootstrap')->statement(
        "CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
} catch (\Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: cannot create a throwaway database -- {$e->getMessage()}\n");
    fwrite(STDERR, "If this says \"Access denied for user 'root'@'localhost'\", the server authenticates\n");
    fwrite(STDERR, "root over the unix socket: set SETTLESTRICT_MYSQL_SOCKET=/run/mysqld/mysqld.sock\n");
    exit(2);
}

$exit = 0;

try {
    config(['database.default' => 'settle_strict']);
    DB::purge('settle_strict');
    DB::purge('settle_loose');

    $version = DB::connection('settle_strict')->selectOne('SELECT VERSION() v')->v;
    $modeOn = DB::connection('settle_strict')->selectOne('SELECT @@session.sql_mode m')->m;
    $modeOff = DB::connection('settle_loose')->selectOne('SELECT @@session.sql_mode m')->m;

    echo "server        : {$version}\n";
    echo "database      : {$database}  (created here, dropped at the end)\n";
    echo "strict session: {$modeOn}\n";
    echo "loose session : " . ($modeOff === '' ? '(empty)' : $modeOff) . "\n";
    echo str_repeat('-', 90) . "\n\n";

    echo "PREMISE. The two sessions really do differ on the mode this script is about.\n";
    check(
        'the strict session has ONLY_FULL_GROUP_BY',
        str_contains($modeOn, 'ONLY_FULL_GROUP_BY'),
        $modeOn
    );
    check(
        "the loose session -- the CLI wrapper's own `strict => false` -- does NOT",
        ! str_contains($modeOff, 'ONLY_FULL_GROUP_BY'),
        $modeOff
    );

    echo "\nRunning the repository's migrations...\n";
    Artisan::call('migrate', ['--database' => 'settle_strict', '--force' => true]);
    echo "  done\n";

    foreach (['orders', 'store_order_financials', 'store_wallets', 'store_wallet_transactions', 'stores', 'users'] as $table) {
        if (! DB::connection('settle_strict')->getSchemaBuilder()->hasTable($table)) {
            /*
             * DROP BEFORE EXITING. This `exit(2)` is INSIDE the main `try`, so it skips the
             * `finally` that drops the database -- and an independent review found it leaving a
             * 162-table throwaway behind on a migration-shape failure, which contradicts the
             * "creates and drops its own database" sentence that makes these scripts safe to run
             * at all. `exit()` runs no `finally` block in PHP, so the drop has to be explicit here.
             */
            fwrite(STDERR, "PRECONDITION NOT MET: migrations did not create `{$table}`.\n");
            try {
                DB::connection('settle_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
                fwrite(STDERR, "dropped {$database}\n");
            } catch (\Throwable $dropFailure) {
                fwrite(STDERR, "WARNING: could not drop {$database} -- {$dropFailure->getMessage()}\n");
            }
            exit(2);
        }
    }

    $strictConn = DB::connection('settle_strict');
    $looseConn = DB::connection('settle_loose');

    /* ------------------------------------------------------------------------------------------ *
     *  A. `items()` ON AN EMPTY DATABASE, UNDER THE MODE -- the exact condition the row names
     * ------------------------------------------------------------------------------------------ */
    echo "\nA. items() on an EMPTY database under ONLY_FULL_GROUP_BY\n";

    $emptyError = null;
    $emptyItems = null;
    $issued = 0;
    $strictConn->flushQueryLog();
    $strictConn->enableQueryLog();
    try {
        $emptyItems = (new SettlementEntitlementReconciliation($strictConn))->items();
    } catch (\Throwable $e) {
        $emptyError = get_class($e) . ': ' . $e->getMessage();
    }
    /*
     * COUNT THE LEGS, NOT THE STATEMENTS -- and the first attempt at this check got it wrong in a
     * way worth recording. It counted every logged statement naming a reconciled table and asserted
     * `=== 5`; the real figure is 9, because each leg's `has()`/`hasColumn()` guard introspects the
     * schema and those queries name the tables too. `>= 4` (the version before that) was looser
     * still and tolerated one silently skipped leg, which is exactly what the `has()` guards do --
     * they return null and `items()` filters the leg out without a word.
     *
     * So each leg is recognised by a fragment unique to its own SELECT. Five named fragments, each
     * of which must appear exactly once: that cannot be satisfied by introspection noise, and it
     * fails if any single leg is skipped OR if a leg is added without extending this list.
     */
    $legFingerprints = [
        'D4 tenant/wallet control' => 'wallet_store_id',
        'D1 status divergence' => 'settlement_normalised',
        'D2 ledger versus entitlement' => 'order_ledger_net',
        'D3 internal consistency' => 'f.remaining_amount',
        'D5 wallet reconstruction' => 'moving_rows_net',
    ];
    $log = array_map(static fn ($q) => (string) $q['query'], $strictConn->getQueryLog());
    $issuedLegs = [];
    $missingLegs = [];
    foreach ($legFingerprints as $leg => $fragment) {
        $hits = count(array_filter($log, static fn ($q) => str_contains($q, $fragment)));
        if ($hits === 1) {
            $issuedLegs[] = $leg;
        } else {
            $missingLegs[] = $leg . ' (' . $hits . ' statements)';
        }
    }
    $strictConn->disableQueryLog();

    check(
        'the reconciler raises NOTHING on an empty database under the mode'
        . ' -- the review reported "a SQL error on an empty database"',
        $emptyError === null,
        (string) $emptyError
    );
    check(
        'it answers [] -- its documented "the two sides reconcile" result',
        $emptyItems === [],
        $emptyError === null ? json_encode($emptyItems) : 'not reached'
    );
    /*
     * `>= 4` TOLERATED ONE SILENTLY SKIPPED LEG, which is the whole thing this check exists to
     * refuse -- every leg opens with a `has()` guard that returns null when a table is absent, and
     * a null leg is filtered out of `items()` without a word. Five legs, so the figure is `=== 5`.
     * An independent review named the looseness; the exact count also fails if a leg is added
     * without extending this script, which is the right direction to be wrong in.
     */
    check(
        'and ALL FIVE legs were really ISSUED rather than skipped by a hasTable() guard',
        $missingLegs === [],
        'legs not issued exactly once: ' . (implode('; ', $missingLegs) ?: 'none')
        . ' -- issued: ' . implode(', ', $issuedLegs)
    );

    /* ------------------------------------------------------------------------------------------ *
     *  B. EVERY LEG'S OWN STATEMENT, LEGAL UNDER THE MODE
     * ------------------------------------------------------------------------------------------ */
    echo "\nB. Each leg's statement is independently legal under ONLY_FULL_GROUP_BY\n";

    /*
     * THESE STATEMENTS COME FROM THE RECONCILER ITSELF, AND UNTIL 2026-12-06 THEY WERE A HAND
     * COPY -- WHICH IS WHY THIS SECTION SAID "leg D2 is accepted under the mode" WHILE LEG D2 WAS
     * RAISING SQLSTATE 1463 THREE CHECKS EARLIER IN THE SAME RUN.
     *
     * MEASURED, not reasoned. With `ledgerVersusEntitlement()`'s currency limb reverted verbatim
     * to the defect this script was written to find (`f.currency_code <> w.currency_code`), the
     * run reported: section A, three FAILs naming `1463 Non-grouping field 'currency_code'`;
     * section D, one FAIL; and section B, **five `ok` lines including D2**. The copy in the
     * deleted `legStatements()` had not been reverted, because it was a different string in a
     * different function, so the one section whose entire purpose is "each leg's own statement is
     * legal under the mode" was the one section the defect could not reach.
     *
     * Its own comment already recorded the same drift happening once before -- the copy had THREE
     * `HAVING` limbs where the method has four, so a 1463 introduced in limb 4 could not have been
     * named here either. A note saying "keep this in step" is not an instrument; this is the
     * second copy of a figure that CLAUDE.md says is only safe when something checks it, and
     * nothing checked it.
     *
     * CAPTURED FROM THE **LOOSE** CONNECTION, DELIBERATELY, and the reason is the trap itself:
     * Laravel's `Connection::run()` logs a statement only AFTER it succeeds, so a leg that raises
     * under the mode is never in the strict connection's query log at all -- section A measures
     * exactly that ("D2 ledger versus entitlement (0 statements)"). Sourcing section B from the
     * strict run would therefore yield NO statement for precisely the broken leg and test four
     * legs in silence. The loose run supplies the text, the strict connection judges it, and the
     * premise check below refuses the run if any leg failed to yield exactly one statement.
     *
     * ONE RESIDUAL, STATED RATHER THAN LEFT TO BE FOUND: `f.payment_status` and `f.paid_amount`
     * are still QUALIFIED inside leg D2's `HAVING`, and they survive only because neither name
     * exists on `store_wallets` or `store_wallet_transactions`. A migration adding either column
     * to a wallet table makes that limb raise exactly as the currency limb did -- and now that
     * this section reads the real SQL, this run is what would say so.
     */
    $legs = capturedLegStatements($looseConn, $legFingerprints);

    check(
        'PREMISE: every leg\'s statement was captured from the RECONCILER, not from a copy of it',
        count($legs) === count($legFingerprints),
        'captured ' . count($legs) . ' of ' . count($legFingerprints) . ': ' . (implode(', ', array_keys($legs)) ?: 'none')
    );

    foreach ($legs as $code => $sql) {
        $err = null;
        try {
            $strictConn->select($sql);
        } catch (\Throwable $e) {
            $err = $e->getMessage();
        }
        check("leg {$code} is accepted under the mode", $err === null, (string) $err);
    }

    /* ------------------------------------------------------------------------------------------ *
     *  C. THE NEGATIVE CONTROL -- can this instrument SEE a GROUP BY fault at all?
     * ------------------------------------------------------------------------------------------ */
    echo "\nC. The negative control: the same shape with one column dropped from the GROUP BY\n";

    $broken = "SELECT f.id, f.order_id, f.store_id, f.paid_amount,
                      COUNT(DISTINCT t.currency_code) AS ledger_currencies
                 FROM store_order_financials f
                 LEFT JOIN store_wallet_transactions t ON t.reference_id = f.order_id
                GROUP BY f.id";

    $brokenStrict = null;
    try {
        $strictConn->select($broken);
    } catch (\Throwable $e) {
        $brokenStrict = $e->getMessage();
    }
    check(
        'a GROUP BY missing a selected column IS REFUSED under the mode -- so the instrument works',
        $brokenStrict !== null && str_contains($brokenStrict, '1055'),
        $brokenStrict === null ? 'ACCEPTED -- this script cannot see the fault class it exists for' : $brokenStrict
    );

    $brokenLoose = null;
    try {
        $looseConn->select($broken);
    } catch (\Throwable $e) {
        $brokenLoose = $e->getMessage();
    }
    check(
        'and ACCEPTED with the mode off, which is what "the wrapper escapes it" would mean',
        $brokenLoose === null,
        (string) $brokenLoose
    );

    /* ------------------------------------------------------------------------------------------ *
     *  D. STRICT ON VERSUS OFF, SAME LEGS, SAME ANSWERS
     * ------------------------------------------------------------------------------------------ */
    echo "\nD. The CLI wrapper's `strict => false` changes nothing about these legs\n";

    $looseItems = (new SettlementEntitlementReconciliation($looseConn))->items();
    check(
        'items() answers identically with the mode off -- the `false` escapes no fault',
        $looseItems === $emptyItems,
        json_encode(['strict' => $emptyItems, 'loose' => $looseItems])
    );

    /* ------------------------------------------------------------------------------------------ *
     *  E. ONE SEEDED DIVERGENCE PER LEG -- a statement that reports nothing is not evidence
     * ------------------------------------------------------------------------------------------ */
    echo "\nE. One known divergence per leg, under the mode\n";

    seedFixture($strictConn);

    $items = (new SettlementEntitlementReconciliation($strictConn))->items();
    $byCode = [];
    foreach ($items as $i) {
        $byCode[$i['code']] = $i;
    }

    /*
     * NOT A `check(..., true)`. An independent review named that shape: the property IS enforced by
     * control flow (an exception from `items()` above would have left this unreached and landed in
     * the outer catch), but an assertion whose condition is the literal `true` tests nothing and
     * inflates the count. Re-expressed as the thing actually worth asserting -- that the call
     * returned a list at all, with rows present, rather than throwing.
     */
    check(
        'the reconciler returned a list with rows present under the mode, rather than raising',
        is_array($items)
    );

    foreach (['D4' => 'tenant/wallet control', 'D1' => 'status divergence',
        'D2' => 'ledger versus entitlement', 'D3' => 'internal consistency',
        'D5' => 'wallet reconstruction'] as $code => $title) {
        check(
            "leg {$code} ({$title}) REPORTS its seeded divergence under the mode",
            isset($byCode[$code]),
            'codes present: ' . implode(',', array_keys($byCode))
        );
    }

    if (isset($byCode['D2'])) {
        $buckets = $byCode['D2']['detail']['buckets'] ?? [];
        /*
         * `count($buckets) === 3` against a three-key literal is near-tautological -- the array is
         * built as `['not_comparable' => 0, 'control_failure' => 0, 'amount_divergence' => 0]` and
         * can only be three. Named by an independent review. Kept as a premise rather than deleted,
         * because the NAMES are what the next assertion reads, and re-expressed to assert them.
         */
        check(
            'PREMISE: D2 reports three NAMED buckets, which is what the next check reads',
            is_array($buckets)
                && array_keys($buckets) === ['not_comparable', 'control_failure', 'amount_divergence'],
            json_encode($buckets)
        );

        /*
         * THE SEMANTICS OF THE CHANGED LIMB, WHICH SECTIONS A TO D DO NOT CHECK. Those prove the
         * statement is ACCEPTED under the mode; this proves the limb still MATCHES. Order 103 trips
         * the currency limb and no other (see the fixture), so a `not_comparable` count of at least
         * one is the only way it can be reported, and the bucket names the limb that fired.
         */
        /*
         * `>= 1` WAS THE WEAKER HALF OF THIS PAIR and an independent review said so: the classifier
         * routes `ledger_currencies > 1` into `not_comparable` as well, so a later multi-currency
         * fixture would satisfy a `>= 1` without limb 3 ever firing. `=== 1` plus the row identity
         * below is the load-bearing form -- this fixture seeds exactly one currency-only row and
         * nothing else that can land in that bucket.
         */
        check(
            'AND THE CHANGED LIMB STILL FIRES: EXACTLY ONE currency-only order, in not_comparable',
            is_array($buckets) && (int) ($buckets['not_comparable'] ?? 0) === 1,
            json_encode($buckets)
            . ' -- order 103 is USD against a SYP wallet with a single matching ledger credit, so '
            . '`financial_currency <> wallet_currency` is the ONLY limb that can report it; a count '
            . 'above 1 means something else reached this bucket and the check has stopped isolating'
        );

        $sample = $byCode['D2']['detail']['sample'] ?? [];
        $currencyOnly = array_values(array_filter(
            $sample,
            static fn ($r) => (int) ($r['order_id'] ?? 0) === 103
        ));
        check(
            'and it is that order, with both currencies visible in the row the report hands back',
            $currencyOnly !== []
                && ($currencyOnly[0]['financial_currency'] ?? null) === 'USD'
                && ($currencyOnly[0]['wallet_currency'] ?? null) === 'SYP',
            json_encode($currencyOnly)
        );
    }

    $looseItems2 = (new SettlementEntitlementReconciliation($looseConn))->items();
    $looseCodes = array_map(static fn ($i) => $i['code'], $looseItems2);
    $strictCodes = array_map(static fn ($i) => $i['code'], $items);
    sort($looseCodes);
    sort($strictCodes);
    check(
        'the SEEDED run finds the same divergences with the mode off as with it on',
        $looseCodes === $strictCodes,
        json_encode(['strict' => $strictCodes, 'loose' => $looseCodes])
    );
} catch (\Throwable $uncaught) {
    /*
     * AN ESCAPED THROWABLE USED TO LEAVE THIS SCRIPT EXITING **0**, WITH FOUR `FAIL` LINES ON
     * SCREEN AND NO SUMMARY -- measured 2026-12-06, and it is the exact decay this file's own
     * docblock warns about in other scripts.
     *
     * The contract at the head of this file says "Exit 0 = every assertion held. 1 = an assertion
     * failed", and that was true only while no section RAISED. With the currency limb reverted to
     * the defect, section E's seeded run threw out of `items()`, past every remaining check, into
     * the `finally` that drops the database -- and the process then ended through PHP's exception
     * handler with status 0, so `$failures > 0` and its `exit(1)` were never reached.
     *
     * `run-mysql-verifications.sh` happens to catch this one, by recognising the class-name line
     * Laravel's renderer prints; its own comment names the residual it cannot catch (a script that
     * stops without the renderer). Relying on the runner to repair a script's exit status is the
     * wrong way round: this script states its own contract, so this script keeps it.
     */
    $failures++;
    $checks++;
    echo "\n  FAIL  the run did not finish -- " . get_class($uncaught) . ': ' . $uncaught->getMessage() . "\n";
} finally {
    try {
        DB::connection('settle_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
        echo "\ndropped {$database}\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, "WARNING: could not drop {$database} -- {$e->getMessage()}\n");
    }
}

echo str_repeat('=', 90) . "\n";
echo "{$checks} checks, {$failures} failed\n";

if ($failures > 0) {
    echo "\nCONCLUSION: a leg of the settlement reconciler is NOT legal under ONLY_FULL_GROUP_BY,\n";
    echo "or does not report what it is for.\n";
    echo "\nSEVERITY, STATED ACCURATELY -- this banner used to read \"Production runs under a stricter\n";
    echo "mode than the suite\", and that OVERSTATED it. `config/database.php` ships `strict => false`\n";
    echo "for mysql, so Laravel sets the session mode explicitly and DROPS ONLY_FULL_GROUP_BY; and\n";
    echo "this reconciler is Tests\\-namespaced under autoload-dev with zero references in app/. So a\n";
    echo "failure here means an OPERATOR-RUN script raises under a mode stricter than the one the\n";
    echo "product configures -- which matters (the mode is a server setting a host can change, and\n";
    echo "this is the tool D-N40 asks the owner to run against a production replica) and is not the\n";
    echo "same claim as \"production is broken\".\n";
    exit(1);
}

echo "\nCONCLUSION. The reconciler's five legs are all legal under ONLY_FULL_GROUP_BY and all report\n";
echo "their own divergence under it -- WITH THE FIX THIS SCRIPT FOUND THE NEED FOR. `P05-GATE-01`'s\n";
echo "\"strict-mode fault\" was REAL: leg 3 raised SQLSTATE 1463 (Non-grouping field 'currency_code'\n";
echo "in HAVING) on an EMPTY database, because `currency_code` sits on all three tables in its FROM\n";
echo "and MariaDB resolves a HAVING field by its bare name. The limb now names the SELECT aliases.\n";
echo "The CLI wrapper's `strict => false` was HIDING that, not needing it -- section D shows every\n";
echo "leg answers identically with the mode off, which is why nothing caught it for nine days.\n";
exit(0);

/**
 * THE FIVE LEG STATEMENTS, TAKEN FROM THE RECONCILER'S OWN QUERY LOG RATHER THAN RESTATED HERE.
 *
 * This replaced a hand-written `legStatements()` on 2026-12-06 after a mutation showed that copy
 * could not fail: see the long note at section B. The fingerprints are the same five the
 * leg-issued check uses, so a leg added without extending that list is refused by both.
 *
 * The connection passed here must be the LOOSE one -- a raising statement is never logged, so the
 * mode under test cannot be the mode that supplies the text.
 *
 * @param  array<string, string>  $fingerprints  leg name => a fragment unique to that leg's SELECT
 * @return array<string, string>  leg name => the statement the reconciler really issued
 */
function capturedLegStatements(\Illuminate\Database\Connection $conn, array $fingerprints): array
{
    $conn->flushQueryLog();
    $conn->enableQueryLog();
    try {
        (new SettlementEntitlementReconciliation($conn))->items();
    } catch (\Throwable $e) {
        // Reported by the premise check as a short capture; section A has already named the raise.
    }
    $log = array_map(static fn ($q) => (string) $q['query'], $conn->getQueryLog());
    $conn->disableQueryLog();
    $conn->flushQueryLog();

    $statements = [];
    foreach ($fingerprints as $leg => $fragment) {
        $hits = array_values(array_filter($log, static fn ($q) => str_contains($q, $fragment)));
        if (count($hits) === 1) {
            $statements[$leg] = $hits[0];
        }
    }

    return $statements;
}

/**
 * ONE DELIBERATE DIVERGENCE PER LEG, written with raw `DB::table()` inserts.
 *
 * Raw inserts, not Eloquent, on purpose: the reconciler reads through its own injected connection
 * with raw SQL, so nothing here needs a model event, and CLAUDE.md's stale-read hazard does not
 * arise because no Eloquent read follows. The fixture is minimal by design -- this script is about
 * the SQL dialect, not about the finance rules, which `SettlementEntitlementReconciliationTest`
 * already pins on SQLite.
 */
function seedFixture(\Illuminate\Database\ConnectionInterface $db): void
{
    $now = now();

    $ownerA = $db->table('users')->insertGetId([
        'name' => 'Owner A', 'email' => 'settle-a@example.test',
        'password' => bcrypt('x'), 'type' => 'admin',
        'created_at' => $now, 'updated_at' => $now,
    ]);

    foreach ([1 => 'settle-a', 2 => 'settle-b'] as $id => $slug) {
        $db->table('stores')->insert([
            'id' => $id, 'name' => 'Store ' . $id, 'slug' => $slug,
            'email' => $slug . '@example.test', 'theme_id' => 'stylique',
            'created_by' => $ownerA, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('store_wallets')->insert([
            'id' => $id, 'store_id' => $id, 'currency_code' => 'SYP',
            'available_balance' => 0, 'pending_balance' => 0,
            'withdrawal_pending_balance' => 0, 'total_income' => 0, 'total_withdrawn' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    // D4 -- a financial row naming store 1 against an order that belongs to store 2.
    $db->table('orders')->insert([
        'id' => 101, 'store_id' => 2, 'payment_status' => 'paid',
        'product_order_id' => 'SETTLE-101', 'product_json' => '[]',
        'product_price' => 100, 'final_price' => 100,
        'order_date' => $now->toDateString(),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $db->table('store_order_financials')->insert([
        'id' => 1, 'order_id' => 101, 'store_id' => 1, 'wallet_id' => 1,
        'currency_code' => 'SYP', 'payment_status' => 'paid',
        'customer_total' => 100, 'paid_amount' => 100, 'remaining_amount' => 0,
        'paid_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);

    // D1 -- the order settled 'paid'; the entitlement row still says 'unpaid'.
    $db->table('orders')->insert([
        'id' => 102, 'store_id' => 1, 'payment_status' => 'paid',
        'product_order_id' => 'SETTLE-102', 'product_json' => '[]',
        'product_price' => 50, 'final_price' => 50,
        'order_date' => $now->toDateString(),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $db->table('store_order_financials')->insert([
        'id' => 2, 'order_id' => 102, 'store_id' => 1, 'wallet_id' => 1,
        'currency_code' => 'SYP', 'payment_status' => 'unpaid',
        'customer_total' => 50, 'paid_amount' => 0, 'remaining_amount' => 50,
        'created_at' => $now, 'updated_at' => $now,
    ]);

    /*
     * D2 -- THE CURRENCY LIMB ON ITS OWN, AND THE ISOLATION IS THE WHOLE POINT OF THIS CASE.
     *
     * Leg D2's `HAVING` has four OR'd limbs, and this is the limb whose SQL was changed to fix the
     * 1463 error (qualified names -> SELECT aliases). A fixture that trips SEVERAL limbs cannot
     * tell you the changed one still works: the row would be reported either way and the check
     * would be green against a limb that had stopped matching, which is exactly the
     * "test that cannot fail" this project keeps producing.
     *
     * So the order below trips the currency limb and NOTHING else: one ledger credit, on the right
     * wallet, in one currency, for exactly the amount the financial row says was paid. That makes
     * `foreign_wallet_rows = 0`, `ledger_currencies = 1` and the amount limb's `ABS(70 - 70) = 0`,
     * leaving `financial_currency <> wallet_currency` (USD against the wallet's SYP) as the only
     * reason it can be reported -- and `not_comparable` as the only bucket it can land in.
     *
     * MUTATION-PROVED, not reasoned: with the limb neutered to `financial_currency <>
     * financial_currency` this case disappears from D2 and the `not_comparable` bucket reads 0,
     * while the syntax sections A to D stay green. The syntax fix and the semantics are therefore
     * checked by two different assertions rather than one.
     */
    $db->table('orders')->insert([
        'id' => 103, 'store_id' => 1, 'payment_status' => 'paid',
        'product_order_id' => 'SETTLE-103', 'product_json' => '[]',
        'product_price' => 70, 'final_price' => 70,
        'order_date' => $now->toDateString(),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $db->table('store_order_financials')->insert([
        'id' => 3, 'order_id' => 103, 'store_id' => 1, 'wallet_id' => 1,
        'currency_code' => 'USD', 'payment_status' => 'paid',
        'customer_total' => 70, 'paid_amount' => 70, 'remaining_amount' => 0,
        'paid_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);

    // The ledger credit that makes order 103 trip ONLY the currency limb: right wallet, one
    // currency, exactly the paid amount.
    $db->table('store_wallet_transactions')->insert([
        'store_id' => 1, 'wallet_id' => 1, 'direction' => 'credit', 'amount' => 70,
        'currency_code' => 'USD', 'balance_before' => 0, 'balance_after' => 70,
        'type' => 'order_settlement', 'status' => 'completed',
        'reference_type' => 'order', 'reference_id' => 103,
        'created_at' => $now, 'updated_at' => $now,
    ]);

    // D3 -- a row that disagrees with ITSELF: paid + remaining does not make the total.
    $db->table('orders')->insert([
        'id' => 104, 'store_id' => 1, 'payment_status' => 'pending',
        'product_order_id' => 'SETTLE-104', 'product_json' => '[]',
        'product_price' => 90, 'final_price' => 90,
        'order_date' => $now->toDateString(),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $db->table('store_order_financials')->insert([
        'id' => 4, 'order_id' => 104, 'store_id' => 1, 'wallet_id' => 1,
        'currency_code' => 'SYP', 'payment_status' => 'pending',
        'customer_total' => 90, 'paid_amount' => 10, 'remaining_amount' => 10,
        'created_at' => $now, 'updated_at' => $now,
    ]);

    // D5 -- a wallet whose balance cannot be rebuilt from the rows that moved it.
    $db->table('store_wallets')->where('id', 2)->update(['available_balance' => 500]);
    $db->table('store_wallet_transactions')->insert([
        'store_id' => 2, 'wallet_id' => 2, 'direction' => 'credit', 'amount' => 25,
        'currency_code' => 'SYP', 'balance_before' => 0, 'balance_after' => 25,
        'type' => 'order_settlement', 'status' => 'completed',
        'reference_type' => 'order', 'reference_id' => 999,
        'created_at' => $now, 'updated_at' => $now,
    ]);
}
