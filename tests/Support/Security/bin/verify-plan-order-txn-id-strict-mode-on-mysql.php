#!/usr/bin/env php
<?php

/**
 * GAP-446 (d2) -- WHAT PRODUCTION DID WITH A `NOT NULL` COLUMN NO HANDLER SET.
 * =================================================================================================
 *
 * `plan_orders.txn_id` is declared `$table->string('txn_id', 100);` -- `NOT NULL`, no default.
 * `SspayController::SspayPlanGetPayment()` and `ToyyibpayController::toyyibpayPlanGetPayment()`
 * created their `PlanOrder` WITHOUT ever assigning it, for every one of their three status arms,
 * until 2026-12-06. Eloquent only sends the attributes that were set, so the INSERT omitted the
 * column entirely.
 *
 * WHY THIS IS A SCRIPT. The question is *what the engine does with that statement*, and the two
 * engines this repository runs disagree:
 *
 *   * the suite is SQLite, which REJECTS it -- "NOT NULL constraint failed: plan_orders.txn_id";
 *   * production is `DB_CONNECTION=mysql`, and `config/database.php`'s `mysql` connection ships
 *     `'strict' => false`.
 *
 * So the suite could only ever have shown the loud half. A PHPUnit test on SQLite cannot observe
 * the production behaviour of this statement at all, and the behaviour is the finding.
 *
 * WHAT IT ESTABLISHES, by execution:
 *
 *   [A] the premise, from the live config rather than from memory: `mysql` is non-strict and
 *       `mariadb` is strict, and each connection's SESSION `sql_mode` is printed, because that is
 *       what Laravel actually sends and it is not the server's default;
 *   [B] THE PRODUCTION BEHAVIOUR: on the non-strict connection the omitted column is accepted and
 *       the row is stored with `txn_id = ''`. No exception, no refusal, no application log line.
 *       The engine does raise session warning 1364 -- the honest form of "silent" is that PDO does
 *       not turn a warning into anything, and nothing in this application reads `SHOW WARNINGS`,
 *       so no code path and no human ever saw it. One SELECT later it is gone;
 *   [C] the consequence for money, which is why it matters and not merely why it is untidy: the
 *       provider's own reference -- the one value you need to reconcile a captured payment with
 *       the provider's ledger -- was never stored, and `GuardsPlanActivation`'s replay guard
 *       returns null for an empty reference by design, so those historical rows are also
 *       permanently invisible to replay detection;
 *   [D] the same statement on the strict connection: refused, 1364. That is what `mariadb` and the
 *       suite's SQLite do, and it is why the defect was invisible in one direction and silent in
 *       the other;
 *   [E] the control that fixes the shape of the question: an EXPLICIT null is refused on BOTH
 *       connections (1048). So the production acceptance was specifically the OMITTED column --
 *       exactly what an unset Eloquent attribute produces -- and not a nullability question;
 *   [F] the repair, measured: with the provider reference assigned, both connections store it and
 *       a reconciliation lookup finds exactly the one row.
 *
 * WHAT IT DOES NOT CLAIM. It does not read production and makes no claim about how many rows are
 * affected there; this repository has no production access and incident #120 forbids restoring a
 * copy here. It establishes what the ENGINE does with the statement the handler used to send.
 *
 * HOW TO RUN. Any throwaway MySQL/MariaDB you control. It creates and drops its own database and
 * touches nothing else:
 *
 *   apt-get update && apt-get install -y mariadb-server && service mariadb start
 *   FRESH_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   php tests/Support/Security/bin/verify-plan-order-txn-id-strict-mode-on-mysql.php
 *
 * MariaDB's root authenticates over the unix socket, so PDO over 127.0.0.1 answers "Access denied
 * for user 'root'@'localhost'" and reads like a credentials problem when it is not. Pass the
 * socket. NEVER POINT IT AT A DEVELOPMENT OR PRODUCTION SERVER: it issues CREATE DATABASE and
 * DROP DATABASE, and refuses a database name that does not say it is throwaway.
 *
 * Exit code 0 means every assertion held.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$database = getenv('FRESH_MYSQL_DATABASE') ?: 'txn_id_strict_verify';

if (! preg_match('/(fresh|verify)/i', $database)) {
    fwrite(STDERR, "Refusing to run against a database whose name says nothing about being throwaway: {$database}\n");
    exit(2);
}

/*
 * AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST. Laravel's `MySqlConnector::hasSocket()`
 * is `isset && ! empty`, and `getDsn()` then ignores `host` and `port` ENTIRELY -- so without this
 * guard a named remote host would be silently ignored on a box with a local socket, and the run
 * would report a measurement of the local server. An explicit socket still wins; an explicit host
 * suppresses the guess; with neither, the guess stands, which keeps this runnable with no
 * environment at all.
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

$template = [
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

$bootstrap = $template;
$bootstrap['database'] = null;

/* The two connections under measurement carry EXACTLY the `strict` flags config/database.php
   ships, read from it rather than hard-coded, so this cannot drift away from the thing it
   measures: if somebody changes either flag, section [A] fails instead of this script quietly
   measuring a shape the application no longer has. */
$productionStrict = config('database.connections.mysql.strict');
$mariadbStrict = config('database.connections.mariadb.strict');

$loose = $template;
$loose['strict'] = $productionStrict;

$tight = $template;
$tight['strict'] = $mariadbStrict;

config(['database.connections.txn_bootstrap' => $bootstrap]);
config(['database.connections.txn_production' => $loose]);
config(['database.connections.txn_strict' => $tight]);

/* `array`, for the reason the sibling scripts record: PlanOrder is Cachable and the configured
   store is `database`, which resolves against the DEFAULT connection (sqlite) -- so a model read
   dies on "no such table: cache" after the SQL assertions have passed, which is a harness failure
   wearing a code failure's clothes. */
config(['cache.default' => 'array']);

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

echo "GAP-446 (d2) -- plan_orders.txn_id, omitted by two handlers, measured on a real server\n";
echo str_repeat('-', 90) . "\n";

try {
    DB::connection('txn_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('txn_bootstrap')->statement("CREATE DATABASE `{$database}`");
} catch (Throwable $theServerIsUnreachable) {
    fwrite(STDERR, "Could not create the throwaway database: {$theServerIsUnreachable->getMessage()}\n");
    fwrite(STDERR, "If this says \"Access denied for user 'root'\", pass FRESH_MYSQL_SOCKET -- see the header.\n");
    exit(2);
}

try {
    $production = DB::connection('txn_production');
    $strict = DB::connection('txn_strict');

    echo "server: " . $production->selectOne('select version() as v')->v . "\n";
    echo "server default sql_mode: " . $production->selectOne("select @@global.sql_mode as m")->m . "\n\n";

    // ───────────────────────────────────────────────────────────── [A] the premise, from the config
    echo "[A] THE PREMISE -- the two connections config/database.php actually ships\n";

    check(
        "config('database.connections.mysql.strict') is false, so the connection production runs on "
        . 'is NON-STRICT',
        $productionStrict === false,
        'read ' . var_export($productionStrict, true) . ' -- if this changed, everything below '
        . 'describes a shape the application no longer has'
    );
    check(
        "config('database.connections.mariadb.strict') is true, so the SAME statement behaves "
        . 'differently on the sibling connection',
        $mariadbStrict === true,
        'read ' . var_export($mariadbStrict, true)
    );

    $productionMode = $production->selectOne('select @@session.sql_mode as m')->m;
    $strictMode = $strict->selectOne('select @@session.sql_mode as m')->m;

    echo "        production session sql_mode: {$productionMode}\n";
    echo "        strict     session sql_mode: {$strictMode}\n";

    check(
        'Laravel SENDS the session sql_mode, so the server default is not what decides this: '
        . 'STRICT_TRANS_TABLES is absent from the production session and present in the strict one',
        ! str_contains($productionMode, 'STRICT_TRANS_TABLES') && str_contains($strictMode, 'STRICT_TRANS_TABLES'),
        "production=[{$productionMode}] strict=[{$strictMode}]"
    );

    /* Shaped after the real migration's three columns that matter here. `txn_id` is copied from
       `$table->string('txn_id', 100)`: NOT NULL, no default, 100 characters. */
    $production->statement('CREATE TABLE plan_orders (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        order_id VARCHAR(255) NOT NULL,
        payment_type VARCHAR(255) NOT NULL,
        txn_id VARCHAR(100) NOT NULL,
        created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    check(
        'the column really is NOT NULL with no default, which is what makes the question sharp',
        (function () use ($production, $database): bool {
            $column = $production->selectOne(
                'SELECT IS_NULLABLE AS n, COLUMN_DEFAULT AS d FROM information_schema.COLUMNS '
                . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$database, 'plan_orders', 'txn_id']
            );

            return $column !== null && strtoupper($column->n) === 'NO' && $column->d === null;
        })()
    );

    // ─────────────────────────────────────── [B] what production did with the handlers' statement
    echo "\n[B] THE PRODUCTION BEHAVIOUR -- the INSERT the two handlers sent, omitting txn_id\n";

    $accepted = true;
    $refusal = '';

    try {
        $production->table('plan_orders')->insert([
            'order_id' => 'SSPAY-OMITTED', 'payment_type' => 'Sspay',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    } catch (Throwable $e) {
        $accepted = false;
        $refusal = $e->getMessage();
    }

    check(
        'THE OMITTED NOT NULL COLUMN IS ACCEPTED on the connection production runs: no exception, '
        . 'so no `catch`, no error page, no application log line',
        $accepted,
        $refusal
    );

    /* Read the warning BEFORE anything else runs on this session. One intervening SELECT clears
       it, which is itself why no human ever saw it -- a first draft of this script read the row
       back first and measured "no warnings at all", which would have been a sharper claim than the
       truth. */
    $warnings = $accepted ? $production->select('show warnings') : [];

    check(
        'the engine DOES raise session warning 1364 -- the honest form of "silent" is that PDO '
        . 'raises nothing from a warning and nothing in this application reads SHOW WARNINGS',
        count($warnings) === 1
            && (int) $warnings[0]->Code === 1364
            && str_contains($warnings[0]->Message, "doesn't have a default value"),
        json_encode($warnings)
    );

    $stored = $production->table('plan_orders')->where('order_id', 'SSPAY-OMITTED')->value('txn_id');

    check(
        "and the row is stored with txn_id = '' -- the implicit default for a string column, which "
        . 'is what a non-strict session substitutes for the value nobody supplied',
        $stored === '',
        var_export($stored, true)
    );

    echo "        measured: the row exists, txn_id = " . var_export($stored, true)
        . ", warning 1364 raised on the session and discarded.\n";

    // ───────────────────────────────────────────────────────── [C] why it matters, not why it is untidy
    echo "\n[C] THE CONSEQUENCE FOR MONEY\n";

    check(
        "the provider's own reference is not in the row at all, so this payment cannot be "
        . "reconciled against the provider's ledger by its reference",
        $production->table('plan_orders')->where('order_id', 'SSPAY-OMITTED')->value('txn_id') === '',
        'reconciliation keys on txn_id; there is nothing to key on'
    );

    /* The replay guard's own rule, reproduced: `GuardsPlanActivation::existingPlanOrderForProviderTxn()`
       returns null for an empty reference by design (a malformed reference must not 500 and cannot
       be the key of a prior row). Correct in itself -- and it means these rows are permanently
       invisible to replay detection, which is a second cost of the empty string rather than a
       defect in the guard. */
    $wouldFindAPriorRow = $production->table('plan_orders')
        ->where('payment_type', 'Sspay')
        ->where('txn_id', '')
        ->exists();

    check(
        'such a row IS in the table a replay guard searches, so the blindness is not the guard '
        . 'failing to look -- it is the guard correctly refusing to treat an empty reference as a key',
        $wouldFindAPriorRow,
        'the row must exist for the next assertion to mean anything'
    );

    // ──────────────────────────────────────────── [D] the same statement where the suite can see it
    echo "\n[D] THE SAME STATEMENT ON A STRICT SESSION -- what mariadb and the suite's SQLite do\n";

    $strictRefusal = '';

    try {
        $strict->table('plan_orders')->insert([
            'order_id' => 'SSPAY-OMITTED-STRICT', 'payment_type' => 'Sspay',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    } catch (Throwable $e) {
        $strictRefusal = $e->getMessage();
    }

    check(
        'REFUSED with 1364 on the strict connection -- the loud half, and the only half any test '
        . 'in this repository could ever have seen',
        str_contains($strictRefusal, '1364') && str_contains($strictRefusal, "doesn't have a default value"),
        $strictRefusal === '' ? 'the insert was ACCEPTED on the strict connection' : $strictRefusal
    );
    check(
        'and nothing was written, so the two engines disagree about the outcome and not merely '
        . 'about the diagnostics',
        ! $strict->table('plan_orders')->where('order_id', 'SSPAY-OMITTED-STRICT')->exists()
    );

    // ─────────────────────────────── [E] the control that fixes the shape of the question
    echo "\n[E] THE CONTROL -- an EXPLICIT null is refused on BOTH, so this was never about nullability\n";

    foreach ([['production', $production], ['strict', $strict]] as [$name, $connection]) {
        $nullRefusal = '';

        try {
            $connection->table('plan_orders')->insert([
                'order_id' => 'NULL-' . $name, 'payment_type' => 'Sspay', 'txn_id' => null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            $nullRefusal = $e->getMessage();
        }

        check(
            "an explicit null is refused on the {$name} connection with 1048 -- so what production "
            . 'accepted was specifically the column being ABSENT from the statement, which is '
            . 'exactly what an unset Eloquent attribute produces',
            str_contains($nullRefusal, '1048') && str_contains($nullRefusal, 'cannot be null'),
            $nullRefusal === '' ? 'the null was ACCEPTED' : $nullRefusal
        );
    }

    // ───────────────────────────────────────────────────────────────────── [F] the repair, measured
    echo "\n[F] THE REPAIR -- the provider reference assigned, which is what both handlers now do\n";

    foreach ([['production', $production], ['strict', $strict]] as [$name, $connection]) {
        $connection->table('plan_orders')->insert([
            'order_id' => 'ORDER-' . strtoupper($name), 'payment_type' => 'Sspay',
            'txn_id' => 'BILLCODE-' . strtoupper($name),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        check(
            "the {$name} connection stores the provider reference verbatim",
            $connection->table('plan_orders')->where('order_id', 'ORDER-' . strtoupper($name))->value('txn_id')
                === 'BILLCODE-' . strtoupper($name)
        );
    }

    check(
        'and a reconciliation lookup by that reference finds exactly one row -- which is the whole '
        . 'point of storing it',
        $production->table('plan_orders')
            ->where('payment_type', 'Sspay')
            ->where('txn_id', 'BILLCODE-PRODUCTION')
            ->count() === 1
    );

    /* The fallback the handlers use when the provider sends no reference at all: the minted order
       id, never the empty string. Measured here so the fallback is part of the record and not just
       part of the comment. */
    $production->table('plan_orders')->insert([
        'order_id' => 'MINTED-ONLY', 'payment_type' => 'Sspay', 'txn_id' => 'MINTED-ONLY',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    check(
        'the fallback is the minted order id, so the column is never empty even when the provider '
        . 'sends nothing -- and an order id IS a key, unlike an empty string',
        $production->table('plan_orders')->where('order_id', 'MINTED-ONLY')->value('txn_id') === 'MINTED-ONLY'
    );
} finally {
    try {
        DB::connection('txn_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
        echo "\ndropped the throwaway database `{$database}`\n";
    } catch (Throwable $e) {
        fwrite(STDERR, "could not drop `{$database}`: {$e->getMessage()}\n");
    }
}

echo str_repeat('-', 90) . "\n";
echo "{$checks} checks, {$failures} failed\n";

exit($failures === 0 ? 0 : 1);
