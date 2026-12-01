<?php

/**
 * `P4-F074` ON A REAL SERVER — WHICH TAX BAND DOES `ORDER BY priority ASC` CHARGE?
 * =================================================================================================
 *
 * WHY THIS EXISTS. `tax_methods.priority` is declared `$table->string('priority')->default(0)`
 * (`2023_12_25_040519_create_tax_methods_table.php`), and `Tax::tax_methods()` orders by it and
 * then returns **every** row at the first row's priority — so the sort does not merely reorder
 * bands, it decides which one is CHARGED and excludes the rest. `Cart::getProductTaxAmount()` and
 * `Product::ProductPrice()` are the consumers, and on a COD order that figure is cash a driver
 * collects.
 *
 * The question is engine behaviour on a money column's ordering, which `CLAUDE.md` is explicit
 * must not be settled on SQLite: its affinity has hidden real MySQL behaviour in BOTH directions,
 * and a comparison that "obviously" agrees is exactly the kind that did not (P01-SEC-13,
 * P1-INV-18). It is also not settleable by reading the migration, because **the migrations are not
 * the schema** — so this script reads the column's REAL type back out of
 * `information_schema.columns` before it believes anything.
 *
 * AND THE SUITE-LEVEL READING WAS WRONG THE FIRST TIME, which is the second reason this exists.
 * The companion test's first fixture used bands 1, 2 and 10 and predicted band 10 would be
 * charged. It is not: `'1' < '10' < '2'`, so band 1 wins and the lexicographic and numeric
 * orderings AGREE. The discriminating pair is one where the numerically lowest priority has more
 * digits than another — 2 against 10, or 9 against 10. Both shapes are measured here so the
 * engine's answer is on the record for each, not just for the one that happens to differ.
 *
 * WHAT IT MEASURES, in a throwaway database built from the migration's own declaration:
 *
 *   [A] the column's real type and collation on this server;
 *   [B] `ORDER BY priority ASC` over 1, 2, 9, 10, 100 and '' — the full order, printed;
 *   [C] the three pairs that decide a charge: (1,10) agree, (2,10) disagree, (9,10) disagree;
 *   [D] what a numeric ordering of the same rows answers, which is what a fix would charge;
 *   [E] that an EMPTY priority outranks every numbered band, the half `Tax::tax_methods()`'s own
 *       docblock describes as having made a (now-closed) cross-tenant injection worse.
 *
 * WHAT IT DOES NOT DO. It touches no production data, reconciles nothing live, and takes no
 * decision: the remedy is a live price change and is the owner's (`GAP-144`; `GAP-262`/I13 is the
 * same ground one column over). It records what the production engine does so the decision rests
 * on a measurement.
 *
 * HOW TO RUN. Needs a throwaway MySQL or MariaDB; it creates and drops its own database and
 * refuses a name that does not say it is throwaway. Registered on
 * `tests/Support/Security/bin/run-mysql-verifications.sh` -- a script off that roster is never
 * re-run.
 *
 *     php tests/Support/Security/bin/verify-tax-band-priority-ordering-on-mysql.php
 *
 * Exit 0 = every check held. Exit 1 = a check FAILED (the engine does not behave as recorded, so
 * the companion test's pins describe a different server). Exit 2 = precondition not met (no
 * server) — NOT a pass and NOT a failure.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$database = getenv('TAXPRIORITY_MYSQL_DATABASE') ?: 'taxpriority_verify';

if (! preg_match('/(fresh|verify)/i', $database)) {
    fwrite(STDERR, "Refusing to run against a database whose name says nothing about being throwaway: {$database}\n");
    exit(2);
}

/*
 * AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST. Laravel's `MySqlConnector::hasSocket()`
 * is `isset && ! empty`, and `getDsn()` then ignores `host` and `port` ENTIRELY -- so without this
 * guard, `TAXPRIORITY_MYSQL_HOST=other-server` on a box that happens to have a local socket connected LOCALLY,
 * created and dropped its database there, and reported a measurement of the local server while the
 * operator believed they had measured the remote one. Found by an independent review on 2026-12-01
 * in two sibling scripts and swept across every script that shares the shape. The direction is safe
 * -- it cannot reach a remote production by accident, only fail to leave the box -- which is why
 * this is a correctness fix rather than an alarm. An explicit socket still wins; an explicit host
 * now suppresses the guess; with neither, the guess stands, which is what keeps these runnable with
 * no environment at all.
 */
$socket = getenv('TAXPRIORITY_MYSQL_SOCKET');
$hostWasNamed = getenv('TAXPRIORITY_MYSQL_HOST') !== false && getenv('TAXPRIORITY_MYSQL_HOST') !== '';
if ($socket === false && ! $hostWasNamed) {
    foreach (['/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock', '/var/lib/mysql/mysql.sock', '/run/mysqld/mysqld.sock'] as $candidate) {
        if (file_exists($candidate)) {
            $socket = $candidate;
            break;
        }
    }
}

$connection = [
    'driver' => 'mysql',
    'host' => getenv('TAXPRIORITY_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('TAXPRIORITY_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket ?: '',
    'database' => $database,
    'username' => getenv('TAXPRIORITY_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('TAXPRIORITY_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    /* Production's setting (config/database.php). A reading taken in strict mode would describe a
       server this application never runs on. */
    'strict' => false,
];

$bootstrap = $connection;
$bootstrap['database'] = null;
config(['database.connections.taxpriority_bootstrap' => $bootstrap]);
config(['database.connections.taxpriority' => $connection]);

try {
    DB::connection('taxpriority_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('taxpriority_bootstrap')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4");
} catch (Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: could not create a throwaway database -- {$e->getMessage()}\n");
    exit(2);
}

$failed = 0;
$checks = 0;

$check = function (string $label, $expected, $actual) use (&$failed, &$checks): void {
    $checks++;
    $ok = $expected === $actual;
    $failed += $ok ? 0 : 1;
    printf("  %-62s %-22s %s\n", $label, var_export($actual, true),
        $ok ? 'ok' : '*** FAILED, expected ' . var_export($expected, true) . ' ***');
};

try {
    $server = DB::connection('taxpriority')->selectOne('SELECT VERSION() AS v')->v;
    echo "P4-F074 -- which tax band ORDER BY priority ASC charges\n";
    echo str_repeat('=', 86), "\n";
    echo "server: {$server}\n\n";

    /*
     * The column exactly as the migration declares it, so the reading is about THIS declaration.
     * `tax_rate` and `name` are carried because the selection returns whole rows.
     */
    DB::connection('taxpriority')->statement(
        'CREATE TABLE tax_methods_f074 ('
        . ' id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,'
        . ' name VARCHAR(255) NOT NULL,'
        . " tax_rate VARCHAR(255) NOT NULL DEFAULT '0',"
        . " priority VARCHAR(255) NOT NULL DEFAULT '0',"
        . ' tax_id INT UNSIGNED NOT NULL'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );

    echo "[A] what the column really is on this server\n";

    $column = DB::connection('taxpriority')->selectOne(
        'SELECT DATA_TYPE AS t, COLLATION_NAME AS c FROM information_schema.columns '
        . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$database, 'tax_methods_f074', 'priority']
    );

    $check('priority DATA_TYPE', 'varchar', strtolower((string) $column->t));
    $check('priority is a string type, so the sort is a STRING comparison',
        true, in_array(strtolower((string) $column->t), ['varchar', 'char', 'text'], true));
    printf("  %-62s %s\n", 'priority COLLATION_NAME', var_export($column->c, true));

    /* Insertion order deliberately NOT the sorted order, so a server that ignored the ORDER BY
       would answer insertion order and be caught. */
    foreach ([
        ['band-2', '2'],
        ['band-100', '100'],
        ['band-9', '9'],
        ['band-empty', ''],
        ['band-1', '1'],
        ['band-10', '10'],
    ] as [$name, $priority]) {
        DB::connection('taxpriority')->table('tax_methods_f074')->insert([
            'name' => $name, 'priority' => $priority, 'tax_rate' => '10', 'tax_id' => 1,
        ]);
    }

    echo "\n[B] the full ORDER BY priority ASC, printed rather than summarised\n";

    $ordered = DB::connection('taxpriority')->table('tax_methods_f074')
        ->orderBy('priority', 'ASC')->pluck('name')->all();

    printf("  %s\n", implode(' < ', $ordered));

    $check('the lexicographic order this engine produces',
        ['band-empty', 'band-1', 'band-10', 'band-100', 'band-2', 'band-9'], $ordered);

    /* The application's own selection, reproduced: first row's priority, then every row at it. */
    $selection = function (array $priorities) use ($database): array {
        $query = DB::connection('taxpriority')->table('tax_methods_f074')
            ->whereIn('priority', $priorities);

        $top = (clone $query)->orderBy('priority', 'ASC')->first();

        if ($top === null) {
            return [];
        }

        return (clone $query)->where('priority', $top->priority)
            ->orderBy('name')->pluck('name')->all();
    };

    echo "\n[C] the three pairs that decide a charge\n";

    $check("bands 1 and 10 AGREE under both orderings (so this pair pins nothing)",
        ['band-1'], $selection(['1', '10']));
    $check('bands 2 and 10 DISAGREE: the engine charges band 10',
        ['band-10'], $selection(['2', '10']));
    $check('bands 9 and 10 DISAGREE: the engine charges band 10',
        ['band-10'], $selection(['9', '10']));
    $check('bands 2 and 100 DISAGREE: the engine charges band 100',
        ['band-100'], $selection(['2', '100']));

    echo "\n[D] what a NUMERIC ordering of the same rows would charge -- i.e. what a fix charges\n";

    $numeric = function (array $priorities) use ($database): array {
        $query = DB::connection('taxpriority')->table('tax_methods_f074')
            ->whereIn('priority', $priorities);

        $top = (clone $query)->orderByRaw('CAST(priority AS SIGNED) ASC')->first();

        if ($top === null) {
            return [];
        }

        return (clone $query)->where('priority', $top->priority)
            ->orderBy('name')->pluck('name')->all();
    };

    $check('bands 2 and 10, ordered numerically', ['band-2'], $numeric(['2', '10']));
    $check('bands 9 and 10, ordered numerically', ['band-9'], $numeric(['9', '10']));
    $check('bands 2 and 100, ordered numerically', ['band-2'], $numeric(['2', '100']));
    $check('bands 1 and 10, ordered numerically (unchanged)', ['band-1'], $numeric(['1', '10']));

    echo "\n[E] an EMPTY priority outranks every numbered band\n";

    $check('empty against 1', ['band-empty'], $selection(['', '1']));
    $check('empty against 10', ['band-empty'], $selection(['', '10']));
    /*
     * `CAST('' AS SIGNED)` is 0 on MySQL, so a numeric fix does NOT change this one -- an empty
     * priority still wins, as priority zero. Recorded because it is the half somebody would
     * otherwise expect the cast to repair, and it does not.
     */
    $check('empty against 1, ordered numerically -- a cast does NOT repair this half',
        ['band-empty'], $numeric(['', '1']));

    echo "\n", str_repeat('-', 86), "\n";
    printf("%d checks, %d failed\n", $checks, $failed);
    echo $failed === 0
        ? "The engine sorts this column as a STRING: bands 2/10 and 9/10 charge the HIGHER number\n"
          . "and exclude the lower one entirely. P4-F074 is reproduced on the production driver.\n"
          . "No decision is taken here: the remedy is a live price change (GAP-144, owner).\n"
        : "The engine does NOT behave as the companion test's pins record. Re-read both before\n"
          . "quoting either.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: {$e->getMessage()}\n{$e->getTraceAsString()}\n");
    $failed++;
} finally {
    try {
        DB::connection('taxpriority_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    } catch (Throwable $e) {
        fwrite(STDERR, "WARNING: could not drop {$database} -- {$e->getMessage()}\n");
    }
}

exit($failed === 0 ? 0 : 1);
