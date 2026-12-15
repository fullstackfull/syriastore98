<?php

/**
 * `GAP-962` -- REFERRAL MONEY LIVED IN `integer` COLUMNS. MEASURED, THEN REMEDIATED, ON A REAL ENGINE.
 * =================================================================================================
 *
 * WHY THIS SCRIPT HAD TO EXIST. `GAP-962` recorded that `customers.commission_amount`,
 * `affiliate_settings.percentage` and `affiliate_settings.minimum_threshold_amount` were declared
 * `$table->integer(...)` -- the vendored type, copied verbatim by the host migrations -- so a
 * referrer's earned balance had no cents, a merchant could not set 2.5%, and a payout minimum could
 * not carry a fraction.
 *
 * **THE OWNER AUTHORISED THE REMEDIATION ON 2026-12-04 AND §F MEASURES IT. A FOURTH COLUMN,
 * `affiliate_transactions.commission`, BELONGS TO THE SAME FINDING AND WAS MISSING FROM THIS LIST**
 * -- it records the RATE a rewarded order was granted at and the reversal recomputes the commission
 * from it, so an integer there under-recovered every fractional commission with no shortfall row to
 * show it. That half was visible in the SUITE all along, for the same affinity reason §D gives, and
 * is now driven by `tests/Feature/Marketing/ReferralFractionalRatePrecisionTest`.
 *
 * The row then said the consequence could not be CONFIRMED, for a reason that was true of the suite
 * and false of the project:
 *
 *     "No MySQL is reachable in this container (re-measured the same day: no `mysqld`, no
 *      `mariadbd`, `service mariadb start` -> 'mariadb: unrecognized service', `apt-get insta...'"
 *
 * That measurement was taken without `apt-get update` first, and "Unable to locate package" from a
 * stale index is indistinguishable in the output from a package that is genuinely absent. It is
 * not absent. `apt-get update && apt-get install -y mariadb-server` installs, and this script then
 * measures the finding instead of deferring it.
 *
 * WHAT MAKES THIS MEASURABLE ONLY HERE. `phpunit.xml` runs SQLite, where an `INTEGER` column has
 * type AFFINITY rather than a type: handed `2.50` it reads back `2.5`, so every assertion a PHPUnit
 * test could make about these columns passes while the production engine is losing the cents. That
 * is the exact mechanism by which `P01-SEC-13` survived, and §D below measures BOTH engines in one
 * run so the blindness is evidence rather than an assertion.
 *
 * THE COLUMNS ARE BUILT THROUGH LARAVEL'S OWN BLUEPRINT, not hand-written DDL. The claim under test
 * is about what `$table->integer()` EMITS, so writing `INT` by hand would be assuming the answer.
 *
 * `strict => false` MATCHES PRODUCTION (`config/database.php`), and it is load-bearing here rather
 * than incidental: in strict mode the engine REFUSES a fractional write, which is a different and
 * far more visible failure than the one production has. §C states which mode produced which answer.
 *
 * HOW TO RUN. Needs a throwaway MySQL or MariaDB. It creates and drops its OWN database and
 * refuses a name that does not say it is throwaway, like its siblings:
 *
 *     apt-get update && apt-get install -y mariadb-server && service mariadb start
 *     php tests/Support/Security/bin/verify-referral-money-integer-columns-on-mysql.php
 *
 * NEVER point REFMONEY_MYSQL_DATABASE at the development or production server.
 *
 * PRECONDITIONS, stated rather than assumed: a reachable server. Checked below and reported as a
 * precondition failure rather than a measurement.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$checks = 0;
$failures = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "  ok    {$label}\n";
    } else {
        $failures++;
        echo "  FAIL  {$label}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
    }
}

$database = getenv('REFMONEY_MYSQL_DATABASE') ?: 'referral_money_verify';

if (! preg_match('/(fresh|verify)/i', $database)) {
    fwrite(STDERR, "Refusing to run against a database whose name says nothing about being throwaway: {$database}\n");
    exit(2);
}

/* AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST -- the same guard every sibling carries.
   Laravel's `MySqlConnector::hasSocket()` is `isset && ! empty` and `getDsn()` then ignores `host`
   and `port` ENTIRELY, so without this a named remote host would be silently replaced by a local
   socket and the operator would read a local measurement believing it was the remote one. */
$socket = getenv('REFMONEY_MYSQL_SOCKET');
$hostWasNamed = getenv('REFMONEY_MYSQL_HOST') !== false && getenv('REFMONEY_MYSQL_HOST') !== '';
if ($socket === false && ! $hostWasNamed) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock', '/var/lib/mysql/mysql.sock'] as $candidate) {
        if (file_exists($candidate)) {
            $socket = $candidate;
            echo "using the unix socket at {$candidate} (set REFMONEY_MYSQL_SOCKET='' to force TCP)\n";
            break;
        }
    }
}

$connection = [
    'driver' => 'mysql',
    'host' => getenv('REFMONEY_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('REFMONEY_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket ?: '',
    'database' => $database,
    'username' => getenv('REFMONEY_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('REFMONEY_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => false,
];

$bootstrap = $connection;
$bootstrap['database'] = null;
config(['database.connections.refmoney_bootstrap' => $bootstrap]);
config(['database.connections.refmoney' => $connection]);
config(['database.connections.refmoney_strict' => array_merge($connection, ['strict' => true])]);
config(['database.connections.refmoney_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);

try {
    DB::connection('refmoney_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('refmoney_bootstrap')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4");
} catch (Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: could not create a throwaway database -- {$e->getMessage()}\n");
    exit(2);
}

$server = DB::connection('refmoney')->selectOne('SELECT VERSION() AS v')->v;
echo "server  : {$server}\n";
echo "database: {$database}\n\n";

try {
    /* The three columns EXACTLY as the migrations declare them -- `$table->integer()` for all
       three, which is the vendored type. Built through the Blueprint so the emitted SQL type is
       measured rather than assumed. */
    $build = function (string $conn): void {
        Schema::connection($conn)->create('customers', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->integer('commission_amount')->default(0);   // 2026_12_02_000400, verbatim
        });
        Schema::connection($conn)->create('affiliate_settings', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->integer('percentage');                      // 2026_12_02_000100, verbatim
            $table->integer('minimum_threshold_amount');        // 2026_12_02_000100, verbatim
        });
    };
    $build('refmoney');

    $typeOf = fn (string $table, string $column): string => strtolower((string) DB::connection('refmoney')->selectOne(
        'SELECT COLUMN_TYPE AS t FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$database, $table, $column]
    )->t);

    // ────────────────────────────────────────────── [A] premise
    echo "[A] PREMISE -- what `\$table->integer()` actually EMITS on this engine\n";

    check("customers.commission_amount is an integer type, not a decimal",
        str_contains($typeOf('customers', 'commission_amount'), 'int'),
        'COLUMN_TYPE=' . $typeOf('customers', 'commission_amount'));
    check("affiliate_settings.percentage is an integer type",
        str_contains($typeOf('affiliate_settings', 'percentage'), 'int'),
        'COLUMN_TYPE=' . $typeOf('affiliate_settings', 'percentage'));
    check("affiliate_settings.minimum_threshold_amount is an integer type",
        str_contains($typeOf('affiliate_settings', 'minimum_threshold_amount'), 'int'),
        'COLUMN_TYPE=' . $typeOf('affiliate_settings', 'minimum_threshold_amount'));
    check("none of the three is a DECIMAL, so none of them can hold cents at all",
        ! str_contains($typeOf('customers', 'commission_amount'), 'decimal')
        && ! str_contains($typeOf('affiliate_settings', 'percentage'), 'decimal')
        && ! str_contains($typeOf('affiliate_settings', 'minimum_threshold_amount'), 'decimal'));

    // ────────────────────────────────────── [B] the referrer's balance loses money
    echo "\n[B] A REFERRER'S EARNED BALANCE -- the money column, on production's non-strict engine\n";

    $roundTrip = function (float $value): string {
        DB::connection('refmoney')->table('customers')->truncate();
        DB::connection('refmoney')->table('customers')->insert(['commission_amount' => $value]);

        return (string) DB::connection('refmoney')->table('customers')->value('commission_amount');
    };

    $stored250 = $roundTrip(2.50);
    $stored249 = $roundTrip(2.49);
    $stored001 = $roundTrip(0.01);

    check('a 2.50 commission does NOT read back as 2.50', $stored250 !== '2.50' && $stored250 !== '2.5',
        "stored={$stored250}");
    check('a 2.49 commission does NOT read back as 2.49', $stored249 !== '2.49',
        "stored={$stored249}");
    check('A ONE-CENT COMMISSION IS STORED AS ZERO, so the smallest real payout vanishes entirely',
        $stored001 === '0', "stored={$stored001}");
    echo "        measured: 2.50 -> {$stored250}   2.49 -> {$stored249}   0.01 -> {$stored001}\n";
    echo "        so the engine ROUNDS rather than truncating, which means a balance can move in\n";
    echo "        EITHER direction: 2.49 loses 0.49 of the referrer's money, 2.50 gains 0.50 of the\n";
    echo "        merchant's. Neither is a rounding convention anybody chose.\n";

    // ─────────────── [C] and strict mode would NOT have made it visible -- measured
    echo "\n[C] THE OBVIOUS FIX DOES NOTHING -- strict mode rounds identically and refuses nothing\n";

    /* THIS SECTION ASSERTED THE OPPOSITE UNTIL IT WAS RUN, AND THE WRONG VERSION IS WORTH
       RECORDING. The hypothesis was that production's `strict => false` is why this stayed
       invisible, and that strict mode would REFUSE a fractional write -- which is how MySQL's
       strict mode behaves for an out-of-range value or an invalid string, so it reads as plausible.
       It is false for a float handed to an integer column: that is an ordinary implicit conversion
       and the engine rounds it in either mode. Measured on this server with
       `STRICT_TRANS_TABLES` present in `@@SESSION.sql_mode`: 2.50 -> 3, 2.49 -> 2, 0.01 -> 0,
       identical to §B, no exception raised.

       The consequence is the reason this is a check rather than a comment: a reader who believed
       the hypothesis would reach for `strict => true` as the cheap mitigation and it would change
       NOTHING, while costing a production config change on a flag CLAUDE.md records as refusing
       writes production currently accepts. §D holds the real explanation, and it is the only one. */
    DB::connection('refmoney_strict')->table('customers')->truncate();
    $strictAccepted = true;
    $strictStored = '';
    try {
        DB::connection('refmoney_strict')->table('customers')->insert(['commission_amount' => 2.50]);
        $strictStored = (string) DB::connection('refmoney_strict')->table('customers')->value('commission_amount');
    } catch (Throwable $e) {
        $strictAccepted = false;
        $strictStored = 'REFUSED: ' . substr($e->getMessage(), 0, 80);
    }
    $strictMode = (string) DB::connection('refmoney_strict')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;

    check('the strict connection really is in strict mode, so this section is not measuring the '
        . 'non-strict engine twice',
        str_contains($strictMode, 'STRICT_TRANS_TABLES'), "sql_mode={$strictMode}");
    check('STRICT MODE ACCEPTS THE SAME WRITE -- it is not a guard against this, and turning it on '
        . 'would mitigate nothing',
        $strictAccepted, "strict connection answered: {$strictStored}");
    check('and strict mode rounds to the SAME value as production\'s non-strict engine',
        $strictAccepted && $strictStored === $stored250,
        "strict={$strictStored} vs non-strict={$stored250}");
    echo "        measured: strict 2.50 -> {$strictStored}, non-strict 2.50 -> {$stored250}\n";

    // ──────────────────── [D] the suite is structurally blind -- measured, not asserted
    echo "\n[D] THE SUITE CANNOT SEE ANY OF IT -- the same three writes on SQLite, in this one run\n";

    $build('refmoney_sqlite');
    DB::connection('refmoney_sqlite')->table('customers')->insert(['commission_amount' => 2.50]);
    $sqliteStored = (string) DB::connection('refmoney_sqlite')->table('customers')->value('commission_amount');

    check('on SQLite the SAME `integer` column hands back the fraction intact, so a PHPUnit '
        . 'assertion for 2.5 PASSES while production rounds',
        $sqliteStored === '2.5' || (float) $sqliteStored === 2.5,
        "sqlite stored={$sqliteStored}, mysql stored={$stored250}");
    check('the two engines genuinely disagree on this write, which is the whole reason the finding '
        . 'survived 9,000+ tests',
        (float) $sqliteStored !== (float) $stored250,
        "sqlite={$sqliteStored} vs mysql={$stored250}");
    echo "        measured: SQLite {$sqliteStored}   MySQL {$stored250}   (same Blueprint, same insert)\n";

    // ───────────────────────────────── [E] the merchant's own settings
    echo "\n[E] THE MERCHANT'S SETTINGS -- a 2.5% rate and a payout minimum with cents\n";

    DB::connection('refmoney')->table('affiliate_settings')->insert([
        'percentage' => 2.5,
        'minimum_threshold_amount' => 10.50,
    ]);
    $row = DB::connection('refmoney')->table('affiliate_settings')->first();

    check('a 2.5% commission RATE cannot be stored as 2.5', (string) $row->percentage !== '2.5',
        'stored=' . $row->percentage);
    check('a 10.50 payout minimum cannot be stored as 10.50',
        (string) $row->minimum_threshold_amount !== '10.50' && (string) $row->minimum_threshold_amount !== '10.5',
        'stored=' . $row->minimum_threshold_amount);
    echo "        measured: 2.5% -> {$row->percentage}%   10.50 -> {$row->minimum_threshold_amount}\n";
    echo "        A RATE IS WORSE THAN A BALANCE, because it multiplies: a merchant asking for 2.5%\n";
    echo "        is silently given " . $row->percentage . "%, applied to every future order.\n";

    // ───────────────────── [F] THE REMEDIATION, on the same server and the same writes
    echo "\n[F] THE REMEDIATION -- the owner-authorised target types, measured on the same server\n";

    /*
     * WHY THIS SECTION HAD TO BE ADDED. Sections [A]-[E] build their columns from a VERBATIM COPY of
     * the `$table->integer(...)` declarations, so they measure what that Blueprint call emits -- a
     * fact about Laravel and MySQL that is still true. **But the repository no longer declares those
     * types**: the owner authorised the remediation on 2026-12-04 and
     * `2026_12_04_000100_widen_referral_money_columns_to_decimal.php` now changes all four columns.
     * Without this section the script kept exiting 0 while its closing prose told a reader the fix
     * was still reserved -- a staleness no registration census can see, because the script RUNS.
     *
     * So [A]-[E] are now explicitly the BEFORE, kept because they are the measurement behind the
     * finding, and this is the AFTER. The target precisions are read from
     * `ReferralPrecisionSchema::TARGETS`, the one table the migration itself reads, rather than
     * restated here: a duplicated figure is only safe when something checks it (CLAUDE.md §4).
     */
    $after = 'refmoney_after';

    Schema::connection('refmoney')->create($after, function (Blueprint $table) {
        $table->bigIncrements('id');

        foreach (\App\Support\Referrals\ReferralPrecisionSchema::TARGETS as $target) {
            $table->decimal($target['column'], $target['precision'], $target['scale'])->default(0);
        }
    });

    $emitted = fn (string $column): string => strtolower((string) DB::connection('refmoney')->selectOne(
        'SELECT COLUMN_TYPE AS t FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$database, $after, $column]
    )->t);

    foreach (\App\Support\Referrals\ReferralPrecisionSchema::TARGETS as $target) {
        check("{$target['column']} is decimal({$target['precision']},{$target['scale']}) -- {$target['kind']}",
            $emitted($target['column']) === "decimal({$target['precision']},{$target['scale']})",
            'COLUMN_TYPE=' . $emitted($target['column']));
    }

    /* THE SAME THREE WRITES §B AND §E MEASURED LOSING, on the new types. */
    DB::connection('refmoney')->table($after)->insert([
        'commission_amount' => 2.49,
        'percentage' => 2.5,
        'minimum_threshold_amount' => 10.50,
        'commission' => 2.5,
    ]);

    $row = DB::connection('refmoney')->table($after)->first();

    echo "        after: 2.49 -> {$row->commission_amount}   2.5% -> {$row->percentage}%   "
        . "10.50 -> {$row->minimum_threshold_amount}   log rate 2.5 -> {$row->commission}\n";

    check('the 2.49 balance §B measured becoming 2 now round-trips exactly',
        (float) $row->commission_amount === 2.49, 'stored=' . $row->commission_amount);
    check('A 2.5% RATE IS NO LONGER 3% -- the owner\'s clause, verbatim',
        (float) $row->percentage === 2.5, 'stored=' . $row->percentage);
    check('the 10.50 payout minimum §E measured becoming 11 now survives',
        (float) $row->minimum_threshold_amount === 10.50, 'stored=' . $row->minimum_threshold_amount);
    check('and the RATE RECORDED ON A REWARDED ORDER keeps its fraction, which is what makes the '
        . 'reversal recompute the amount that was actually granted',
        (float) $row->commission === 2.5, 'stored=' . $row->commission);

    /* THE ONE-CENT CASE, because §B called it the one that vanishes entirely. */
    DB::connection('refmoney')->table($after)->truncate();
    DB::connection('refmoney')->table($after)->insert(['commission_amount' => 0.01]);

    check('A ONE-CENT COMMISSION SURVIVES -- §B measured it stored as zero, so the smallest real '
        . 'payout the product can owe anybody existed nowhere',
        (float) DB::connection('refmoney')->table($after)->value('commission_amount') === 0.01,
        'stored=' . DB::connection('refmoney')->table($after)->value('commission_amount'));

    echo "\nNOTHING WAS CHANGED OUTSIDE THIS THROWAWAY DATABASE. The migration is PREPARED and is\n";
    echo "verified end to end -- including the first-party grant and reversal, and the guard that\n";
    echo "refuses to narrow a stored rate -- by its sibling\n";
    echo "`verify-referral-decimal-precision-on-mysql.php`. No production migration has been run and\n";
    echo "no historical balance has been recomputed; independent financial review is required before\n";
    echo "any production change, which the owner reserves.\n";
} finally {
    try {
        DB::connection('refmoney_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
        echo "\n(dropped throwaway database {$database})\n";
    } catch (Throwable $e) {
        fwrite(STDERR, "\ncould not drop {$database}: {$e->getMessage()}\n");
    }
}

echo "\n------------------------------------------------------------------------------\n";
echo "{$checks} checks, {$failures} failures\n";

exit($failures === 0 ? 0 : 1);
