#!/usr/bin/env php
<?php

/**
 * `GAP-962` — THE PREPARED PRECISION MIGRATION, DRIVEN ON A REAL ENGINE.
 * =================================================================================================
 *
 * The owner authorised the remediation on 2026-12-04: *"correct decimal precision for referral
 * reward rates and monetary balances. Preserve legitimate fractional rewards. **Do not round a 2.5%
 * configured rate into 3%.** Do not lose fractional recoveries. Maintain consistent semantics
 * between host and vendored-module consumers. Prepare the correct migration and compatibility
 * approach. **Preserve historical financial evidence.**"* Independent financial review is required.
 * **No production migration is authorised and none has been performed.** This script creates and
 * drops its OWN throwaway database.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS CANNOT BE A PHPUNIT TEST, which is the reason the defect survived 9,000+ of them
 * -------------------------------------------------------------------------------------------------
 *
 * `phpunit.xml` runs SQLite `:memory:`, where a column has type AFFINITY rather than a type: an
 * `INTEGER` column handed `2.50` reads back `2.5`, so every assertion a test could make about these
 * four columns passes while the production engine rounds. Section [1] measures both engines in one
 * run so the blindness is evidence rather than a claim. That is the mechanism by which `P01-SEC-13`
 * survived, and `CLAUDE.md` puts evidence of this shape in this directory rather than in the suite,
 * because a conditionally-skipped test would break `.github/known-test-outcomes.json`'s declared
 * skip set.
 *
 * **THE PART THE SUITE *CAN* SEE IS ALREADY A TEST AND IS NOT DUPLICATED HERE.** The `(int)` cast
 * that under-recovered every fractional commission is visible on SQLite precisely BECAUSE its
 * affinity keeps the fraction — `tests/Feature/Marketing/ReferralFractionalRatePrecisionTest` drives
 * it, with a whole-rate control. This script measures what only an engine can answer: the COLUMN
 * TYPES, the rounding, and the end-to-end money once both halves are in place.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IT ESTABLISHES BY EXECUTION
 * -------------------------------------------------------------------------------------------------
 *
 *   [1] THE PREMISE AND THE BLINDNESS. The repository's own `2026_12_02_*` migrations really do
 *       build `integer` columns on MySQL, the engine really does round a fractional write, and
 *       SQLite really does not — the same Blueprint, the same insert, in one run.
 *   [2] THE PREPARED MIGRATION CHANGES ALL FOUR, read from `information_schema` and not inferred
 *       from the Blueprint call. `CLAUDE.md`: *"the migrations are not the schema, and a migration's
 *       WORDING is not its column"* — and `$table->float()` emits a `double` here, so a type is read
 *       from the server or not stated.
 *   [3] THE OWNER'S CLAUSE, VERBATIM: a 2.5% configured rate is no longer 3%.
 *   [4] THE DEFAULT AND THE NULLABILITY SURVIVE `change()`, which is the thing that breaks silently:
 *       Laravel replaces the whole definition and drops any modifier not restated, and every
 *       `Customer::create()` in the product omits `commission_amount`.
 *   [5] THE MONEY, END TO END, THROUGH THE FIRST-PARTY SERVICE on the real engine: a fractional
 *       commission granted and reversed leaves 0.00 and NO shortfall row — so `GAP-1142`'s false
 *       `J310` entry is gone, measured rather than argued.
 *   [6] THE CONTROL: a whole-unit commission behaves identically, so [5] is about the fraction.
 *   [7] THE HISTORICAL-EVIDENCE GUARD, IN BOTH DIRECTIONS. A planted out-of-range rate makes the
 *       migration THROW and change nothing; without it the engine would clamp the row and warn.
 *       And the money columns are a pure widening, so they are not refused.
 *   [8] THE VENDORED CONSUMERS' ARITHMETIC on the real engine's own return types, because PDO hands
 *       a MySQL `decimal` back as a STRING and every vendored reader does PHP arithmetic on it.
 *
 * -------------------------------------------------------------------------------------------------
 * PRECONDITIONS, STATED BECAUSE THEY ARE NOT SATISFIED EVERYWHERE
 * -------------------------------------------------------------------------------------------------
 *
 * A throwaway MySQL or MariaDB this script may CREATE and DROP a database on. `CLAUDE.md` §3 records
 * that whether one is present is a fact about the CONTAINER which has been wrong in BOTH directions,
 * so re-measure rather than believing either way — and the first thing to do in a container with no
 * `mysqld` is `apt-get update`, not to conclude the roster cannot run:
 *
 *     apt-get update -qq && apt-get install -y mariadb-server && service mariadb start
 *     php tests/Support/Security/bin/verify-referral-decimal-precision-on-mysql.php
 *
 * MariaDB's `root` authenticates by unix SOCKET, so PDO over `127.0.0.1` answers *"Access denied"*
 * even where the CLI works. The socket is auto-discovered unless a host is named.
 *
 * `'strict' => false`, WHICH MATCHES `config/database.php` AND IS LOAD-BEARING. Section [7]'s claim
 * is that the engine would CLAMP rather than refuse, and that is only true in production's mode —
 * `verify-referral-money-integer-columns-on-mysql.php` measured that strict mode changes nothing for
 * the rounding, after the opposite hypothesis had been written down and found false.
 *
 * Exit 0 = every assertion held. 2 = refused, or no server reachable.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

/*
 * `cache.default` forced to `array` for the reason recorded as `GAP-1405`: the `database` cache store
 * has no `connection` of its own, so it falls back to the DEFAULT one and reached the gitignored
 * `database/database.sqlite`.
 */
config(['cache.default' => 'array']);

use App\Models\Customer;
use App\Support\Referrals\ReferralPrecisionSchema;
use App\Support\Referrals\ReferralRewards;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$checks = 0;
$failures = [];

function ok(string $what): void
{
    global $checks;
    $checks++;
    echo "  ok    {$what}\n";
}

function bad(string $what, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    $failures[] = $what . ($detail !== '' ? " -- {$detail}" : '');
    echo "  FAIL  {$what}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
}

function check(bool $condition, string $what, string $detail = ''): void
{
    $condition ? ok($what) : bad($what, $detail);
}

// ---------------------------------------------------------------------------------------
// PRECONDITIONS
// ---------------------------------------------------------------------------------------

$database = getenv('REFPREC_MYSQL_DATABASE') ?: 'referral_precision_verify';

if (! preg_match('/(referral|verify)/i', $database)) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' says nothing about being throwaway.\n"
        . "This script issues DROP DATABASE. Name it accordingly.\n");
    exit(2);
}

/*
 * AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST -- the guard every sibling carries.
 * Laravel's `MySqlConnector::hasSocket()` is `isset && ! empty` and `getDsn()` then ignores `host`
 * and `port` ENTIRELY, so without this a named remote host would be silently replaced by a local
 * socket and the operator would read a LOCAL measurement believing it was the remote one.
 */
$socket = getenv('REFPREC_MYSQL_SOCKET');
$hostWasNamed = getenv('REFPREC_MYSQL_HOST') !== false && getenv('REFPREC_MYSQL_HOST') !== '';

if ($socket === false && ! $hostWasNamed) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock', '/var/lib/mysql/mysql.sock'] as $candidate) {
        if (file_exists($candidate)) {
            $socket = $candidate;
            echo "using the unix socket at {$candidate} (set REFPREC_MYSQL_SOCKET='' to force TCP)\n";
            break;
        }
    }
}

$connection = [
    'driver' => 'mysql',
    'url' => null,
    'host' => getenv('REFPREC_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('REFPREC_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket ?: '',
    'database' => $database,
    'username' => getenv('REFPREC_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('REFPREC_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'prefix_indexes' => true,
    // PRODUCTION'S MODE. Section [7]'s clamp claim is only true here. See the docblock.
    'strict' => false,
    'engine' => null,
];

config(['database.connections.refprec' => $connection]);
config(['database.connections.refprec_root' => ['database' => null] + $connection]);
config(['database.connections.refprec_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);

echo "GAP-962: THE PREPARED REFERRAL PRECISION MIGRATION, ON A REAL ENGINE\n";
echo str_repeat('=', 92) . "\n";

try {
    $version = DB::connection('refprec_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nPRECONDITION NOT MET -- could not reach MySQL: " . $e->getMessage() . "\n\n"
        . "This script's preconditions are in its own docblock and one of them is a server. The\n"
        . "first thing to try in a container with no `mysqld` is `apt-get update`, which CLAUDE.md\n"
        . "records as the measurement four lanes got wrong in the other direction. Do NOT substitute\n"
        . "a SQLite test: its type affinity gives the opposite answer and cannot fail here.\n");
    exit(2);
}

DB::connection('refprec_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('refprec_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$sqlMode = DB::connection('refprec')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;

echo "server   : {$version}\n";
echo "database : {$database}  (created by this script, dropped at the end)\n";
echo "sql_mode : {$sqlMode}\n";
echo "strict?  : " . (str_contains($sqlMode, 'STRICT_TRANS_TABLES') ? 'YES' : 'no  <- production\'s mode') . "\n";
echo str_repeat('-', 92) . "\n";

$previousDefault = config('database.default');

$migrations = __DIR__ . '/../../../../database/migrations/';

$useRefprec = function () {
    config(['database.default' => 'refprec']);
    DB::setDefaultConnection('refprec');
    Schema::clearResolvedInstances();
    DB::clearResolvedInstances();
    app()->forgetInstance('db.schema');
};

$typeOf = function (string $table, string $column) use ($database): string {
    $row = DB::connection('refprec')->selectOne(
        'SELECT COLUMN_TYPE AS t FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$database, $table, $column]
    );

    return strtolower((string) ($row->t ?? '(absent)'));
};

try {
    // ───────────────────────────────────────────────────────────── [0] the substrate
    echo "\n[0] Build the referral substrate from the repository's OWN migrations\n";

    $useRefprec();

    check(DB::connection()->getDriverName() === 'mysql',
        'the default connection resolves to MySQL, so the migrations and the service under test use it',
        'driver is ' . DB::connection()->getDriverName());

    foreach ([
        '2023_12_15_112855_create_customers_table.php',
        '2024_01_23_061635_create_orders_table.php',
        '2026_12_02_000100_create_affiliate_settings_table.php',
        '2026_12_02_000200_create_affiliate_transactions_table.php',
        '2026_12_02_000300_create_transaction_orders_table.php',
        '2026_12_02_000400_add_referral_columns_to_customers_table.php',
    ] as $file) {
        (require $migrations . $file)->up();
    }

    /*
     * `GAP-1413`. SOFT DELETES ON `customers` ARE PART OF THE SUBSTRATE and leaving them out is what
     * made every grant in the sibling harness read 0.00: `Customer` boots a `SoftDeletingScope`, so
     * every Eloquent read appends `customers.deleted_at is null`, and `grantFor()` catches every
     * `Throwable` and returns `0.0` -- a refusal with no visible reason. Resolved by glob, because a
     * hard-coded dated filename is the stale-citation hazard.
     */
    foreach (glob($migrations . '*_add_soft_deletes_to_customers_table.php') ?: [] as $file) {
        (require $file)->up();
    }

    foreach (glob($migrations . '*_create_audit_logs_table.php') ?: [] as $file) {
        (require $file)->up();
    }

    check(Schema::hasColumn('customers', 'deleted_at'),
        'PREMISE: `customers.deleted_at` exists, so the SoftDeletingScope every Customer read '
        . 'appends can resolve and a grant of 0.00 would mean the logic refused and not the schema');

    check(ReferralRewards::available(),
        'PREMISE: ReferralRewards::available() is true, so the service will not refuse for a '
        . 'missing substrate');

    // ──────────────────────────────────── [1] the premise, and why the suite is blind
    echo "\n[1] THE PREMISE -- `integer` columns, a rounding engine, and a blind test engine\n";

    foreach (ReferralPrecisionSchema::TARGETS as $target) {
        $type = $typeOf($target['table'], $target['column']);
        check(str_contains($type, 'int'),
            "PREMISE: `{$target['table']}`.`{$target['column']}` starts as an integer type, built by "
            . 'the repository\'s own migration',
            "COLUMN_TYPE={$type} -- if it is already decimal the premise has moved and this whole "
            . 'script needs re-reading');
    }

    $probeStore = 9910;

    $plantBalance = function (float $value) use ($probeStore): string {
        DB::connection('refprec')->table('customers')->where('store_id', $probeStore)->delete();
        DB::connection('refprec')->table('customers')->insert([
            'email' => 'probe' . uniqid('', true) . '@refprec.test', 'password' => 'x',
            'store_id' => $probeStore, 'created_by' => 1, 'commission_amount' => $value,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return (string) DB::connection('refprec')->table('customers')->where('store_id', $probeStore)->value('commission_amount');
    };

    $before250 = $plantBalance(2.50);
    $before001 = $plantBalance(0.01);

    echo "        on the integer column: 2.50 -> {$before250}   0.01 -> {$before001}\n";

    check($before250 !== '2.50' && $before250 !== '2.5',
        'PREMISE: a 2.50 balance does not survive the integer column -- the engine ROUNDS, so the '
        . 'error has no direction', "stored={$before250}");
    check($before001 === '0',
        'PREMISE: a one-cent commission is stored as ZERO, so the smallest real payout vanishes',
        "stored={$before001}");

    // The SAME Blueprint on SQLite, in this one run, so the blindness is measured and not asserted.
    Schema::connection('refprec_sqlite')->create('affinity', function (Blueprint $table) {
        $table->bigIncrements('id');
        $table->integer('commission_amount')->default(0);
    });
    DB::connection('refprec_sqlite')->table('affinity')->insert(['commission_amount' => 2.50]);
    $affinity = (string) DB::connection('refprec_sqlite')->table('affinity')->value('commission_amount');

    echo "        the SAME Blueprint on SQLite: 2.50 -> {$affinity}\n";

    check((float) $affinity === 2.5 && (float) $affinity !== (float) $before250,
        'the two engines genuinely disagree on this write, which is why no test in the suite could '
        . 'see the column half of this finding',
        "sqlite={$affinity} mysql={$before250}");

    /*
     * AND THE DEPLOY-ORDER QUESTION, ASKED HERE BECAUSE THIS IS THE ONLY POINT IN THE RUN WHERE THE
     * *BEFORE* SCHEMA STILL EXISTS -- and the answer REFUTES the hazard rather than documenting it.
     *
     * The worry is the obvious one for a two-part change: the code half of `GAP-962` reaches a
     * MySQL environment before the migration does. `grant()` no longer casts the rate to `int`, so
     * on an UNMIGRATED engine it would hand 2.5 to an `integer` `affiliate_transactions.commission`
     * -- and this engine ROUNDS, as the two checks above have just measured. The log row would then
     * say 3 where the arithmetic used 2.5, and `reverse()` recomputes the granted amount FROM THAT
     * ROW: it would recover 30.00 against a 25.00 grant. That is the OPPOSITE direction from the
     * defect being fixed, and the worse one, because it takes money off a referrer who was given
     * less.
     *
     * IT CANNOT HAPPEN, and the reason is one column upstream. `affiliate_settings.percentage` is
     * an integer in the same *before* schema -- asserted for all four targets at the top of this
     * section -- so a merchant posting 2.5 has 3 STORED, and `rewardRule()` can only ever read a
     * whole number out of it. On an unmigrated engine there is no fractional rate for `grant()` to
     * write. Both consistent states are therefore internally consistent: integer+integer grants and
     * reverses at the rounded rate (which is `GAP-962`'s recorded loss, not a new one), and
     * decimal+decimal grants and reverses at the configured one.
     *
     * THIS PARAGRAPH USED TO END *"the migration moves all four columns in one statement list, so a
     * half-state is not a thing an operator can be in"* -- FALSE, and refuted by an independent
     * review rather than by this harness, which is the finding §[9] below exists to carry. A
     * refusal on a non-first target used to leave the earlier ones altered. The half state is
     * unreachable because `up()` now asks every target BEFORE it applies any, which is a control;
     * the column list never was one.
     *
     * MEASURED RATHER THAN ARGUED, because the whole point of this directory is that a claim about
     * an engine is worth nothing until an engine answers it -- and because the refutation is what a
     * reviewer needs: without it the correct conclusion is "do not ship the code without the
     * migration", which is a deployment constraint nobody could enforce.
     */
    DB::connection('refprec')->table('affiliate_settings')->insert([
        'percentage' => '2.5', 'minimum_threshold_amount' => '10.50', 'is_enable' => 1,
        'store_id' => $probeStore, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $beforeRate = (string) DB::connection('refprec')->table('affiliate_settings')
        ->where('store_id', $probeStore)->value('percentage');

    echo "        BEFORE the migration, a merchant posting 2.5% has stored: {$beforeRate}%\n";

    check($beforeRate !== '2.5' && $beforeRate !== '2.50',
        'PREMISE AND REFUTATION: on the unmigrated schema a 2.5% rate CANNOT be stored, so '
        . '`rewardRule()` can read only a whole number and the code half of this change cannot '
        . 'write a fractional rate into the integer log column -- the deploy-order hazard is not '
        . 'reachable in either consistent state',
        "stored={$beforeRate} -- if this ever reads 2.5 the settings column has been widened "
        . 'independently of the log column, and THEN the ordering constraint is real');

    DB::connection('refprec')->table('affiliate_settings')->where('store_id', $probeStore)->delete();

    DB::connection('refprec')->table('customers')->where('store_id', $probeStore)->delete();

    // ──────────────────────────── [2] the prepared migration, and what it really emits
    echo "\n[2] RUN THE PREPARED MIGRATION, then read the types back from information_schema\n";

    (require $migrations . '2026_12_04_000100_widen_referral_money_columns_to_decimal.php')->up();

    foreach (ReferralPrecisionSchema::TARGETS as $target) {
        $expected = "decimal({$target['precision']},{$target['scale']})";
        $type = $typeOf($target['table'], $target['column']);

        check($type === $expected || $type === $expected . ' unsigned',
            "`{$target['table']}`.`{$target['column']}` is now {$expected} -- " . $target['kind'],
            "COLUMN_TYPE={$type}");
    }

    // ─────────────────────────────────────────── [3] the owner's clause, verbatim
    echo "\n[3] «DO NOT ROUND A 2.5% CONFIGURED RATE INTO 3%» -- the owner's clause, measured\n";

    /*
     * WRITTEN THE WAY THE VENDORED CONTROLLER WRITES IT. `ProductAffiliateController::store()` is
     * `$setting->percentage = $request->percentage` with a `'required'` rule and no numeric one, so
     * the merchant's posted TEXT reaches the column. Passing a PHP float here would be testing a
     * path the product does not have.
     */
    DB::connection('refprec')->table('affiliate_settings')->insert([
        'percentage' => '2.5', 'minimum_threshold_amount' => '10.50', 'is_enable' => 1,
        'store_id' => $probeStore, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $settings = DB::connection('refprec')->table('affiliate_settings')->where('store_id', $probeStore)->first();

    echo "        a merchant posting 2.5 and 10.50 now stores: {$settings->percentage}% and {$settings->minimum_threshold_amount}\n";

    check((float) $settings->percentage === 2.5,
        'A 2.5% CONFIGURED RATE IS STORED AS 2.50 AND NOT 3 -- the owner\'s clause, through the '
        . 'unmodified vendored writer', 'stored=' . $settings->percentage);
    check((float) $settings->minimum_threshold_amount === 10.50,
        'a 10.50 payout minimum survives, so a merchant can set a threshold with cents',
        'stored=' . $settings->minimum_threshold_amount);

    $after250 = $plantBalance(2.50);
    $after001 = $plantBalance(0.01);
    $after1235 = $plantBalance(12.35);

    echo "        balances now: 2.50 -> {$after250}   0.01 -> {$after001}   12.35 -> {$after1235}\n";

    check((float) $after250 === 2.50, 'a 2.50 balance round-trips exactly', "stored={$after250}");
    check((float) $after001 === 0.01, 'A ONE-CENT COMMISSION SURVIVES, which is the smallest real '
        . 'payout the product can owe anybody', "stored={$after001}");
    check((float) $after1235 === 12.35,
        'and 12.35 -- the amount the sibling harness measured recovering as 12 -- round-trips exactly',
        "stored={$after1235}");

    DB::connection('refprec')->table('customers')->where('store_id', $probeStore)->delete();

    // ─────────────────────── [4] the modifiers `change()` silently drops
    echo "\n[4] THE DEFAULT AND THE NULLABILITY SURVIVED `change()` -- the thing that breaks silently\n";

    $meta = DB::connection('refprec')->selectOne(
        'SELECT COLUMN_DEFAULT AS d, IS_NULLABLE AS n FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = \'customers\' AND COLUMN_NAME = \'commission_amount\'',
        [$database]
    );

    echo "        customers.commission_amount: default=" . var_export($meta->d, true) . " nullable={$meta->n}\n";

    check($meta->d !== null && (float) $meta->d === 0.0,
        'the `->default(0)` is still there. Laravel\'s `change()` REPLACES the whole definition and '
        . 'drops any modifier not restated, and every `Customer::create()` in the product omits '
        . 'this column -- losing the default would have broken customer creation everywhere',
        'default=' . var_export($meta->d, true));

    check(strtoupper((string) $meta->n) === 'NO',
        'and the column is still NOT NULL, so no row can hold an unreadable balance',
        "IS_NULLABLE={$meta->n}");

    $omitted = DB::connection('refprec')->table('customers')->insertGetId([
        'email' => 'omit' . uniqid('', true) . '@refprec.test', 'password' => 'x',
        'store_id' => $probeStore, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);

    check((float) DB::connection('refprec')->table('customers')->where('id', $omitted)->value('commission_amount') === 0.0,
        'a customer created WITHOUT the column -- which is what the product does everywhere -- '
        . 'still gets a 0.00 balance');

    DB::connection('refprec')->table('customers')->where('store_id', $probeStore)->delete();

    // ────────────────── [5] and [6] the money, end to end, through the real service
    echo "\n[5] THE MONEY, END TO END, THROUGH `ReferralRewards` ON THIS ENGINE\n";

    $nextOrder = 7700;

    /** @return array{granted: float, recovered: float, balance: float, shortfalls: int, shortfall: float, rate: string} */
    $driveOneOrder = function (string $rate, float $basket, int $code, int $storeId) use (&$nextOrder): array {
        DB::connection('refprec')->table('affiliate_settings')->where('store_id', $storeId)->delete();
        DB::connection('refprec')->table('affiliate_settings')->insert([
            'percentage' => $rate, 'minimum_threshold_amount' => 0, 'is_enable' => 1,
            'store_id' => $storeId, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        /*
         * `forceCreate` THROUGH ELOQUENT AND NOT A RAW INSERT. `Customer` is `Cachable`: the sibling
         * harness's own notes record a raw fixture making a correct fix read as 0.00, because the
         * caching package had memoised the empty answer and a raw write never reaches the model
         * layer. CLAUDE.md measures three false readings of this shape.
         */
        $referrer = Customer::withoutGlobalScopes()->forceCreate([
            'email' => 'r' . $code . '@refprec.test', 'password' => 'x', 'store_id' => $storeId,
            'created_by' => 1, 'affiliate_code' => $code, 'used_affiliate_code' => 0,
            'commission_amount' => 0,
        ]);

        $buyer = Customer::withoutGlobalScopes()->forceCreate([
            'email' => 'b' . $code . '@refprec.test', 'password' => 'x', 'store_id' => $storeId,
            'created_by' => 1, 'affiliate_code' => $code + 1, 'used_affiliate_code' => $code,
            'commission_amount' => 0,
        ]);

        $orderId = ++$nextOrder;

        DB::connection('refprec')->table('orders')->insert([
            'id' => $orderId, 'store_id' => $storeId, 'customer_id' => $buyer->id,
            'product_order_id' => $orderId, 'final_price' => $basket, 'payment_status' => 'Paid',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $order = DB::connection('refprec')->table('orders')->where('id', $orderId)->first();

        $granted = ReferralRewards::grantFor($order, $buyer);
        $recordedRate = (string) DB::connection('refprec')->table('affiliate_transactions')
            ->where('order_id', $orderId)->value('commission');
        $recovered = ReferralRewards::reverseFor($order, 'refunded');

        $rows = DB::connection('refprec')->table('audit_logs')
            ->where('action', ReferralRewards::SHORTFALL)
            ->where('subject_id', $orderId)
            ->get();

        $shortfall = 0.0;

        foreach ($rows as $row) {
            $values = json_decode((string) $row->new_values, true);
            $shortfall += (float) ($values['shortfall'] ?? 0);
        }

        return [
            'granted' => $granted,
            'recovered' => $recovered,
            'balance' => (float) DB::connection('refprec')->table('customers')->where('id', $referrer->id)->value('commission_amount'),
            'shortfalls' => $rows->count(),
            'shortfall' => $shortfall,
            'rate' => $recordedRate,
        ];
    };

    // 2.5% of 123.50 = 3.0875 -> 3.09. The sibling harness measured this recovering as 3 of 3.09.
    $fractional = $driveOneOrder('2.5', 123.50, 222200, 9921);

    echo '        2.5% of 123.50: granted ' . $fractional['granted']
        . ', log rate ' . $fractional['rate']
        . ', recovered ' . $fractional['recovered']
        . ', balance ' . $fractional['balance']
        . ', shortfall rows ' . $fractional['shortfalls'] . "\n";

    check($fractional['granted'] === 3.09,
        'PREMISE: the fractional commission is granted at 3.09, so the reversal below measures the '
        . 'recovery and not the grant', 'granted ' . $fractional['granted']);

    check((float) $fractional['rate'] === 2.5,
        'the reward log records the RATE at full precision, so the reversal recomputes the amount '
        . 'that was actually granted', 'recorded ' . $fractional['rate']);

    check($fractional['recovered'] === 3.09,
        'A FRACTIONAL COMMISSION IS NOW RECOVERED IN FULL on a real engine',
        'recovered ' . $fractional['recovered']);

    check($fractional['balance'] === 0.00,
        'and the referrer keeps nothing from a reversed order -- the sibling harness measured 0.35 '
        . 'of 12.35 staying behind on the integer column',
        'balance ' . $fractional['balance']);

    check($fractional['shortfalls'] === 0,
        'AND NO `referral.commission.shortfall` ROW IS WRITTEN. That row is, by its own constant\'s '
        . 'docblock, the SOLE evidence behind the owner question `J310`; `GAP-1142` measured the '
        . 'integer column salting it with rows for orders that were in substance fully recovered',
        $fractional['shortfalls'] . ' shortfall row(s) totalling ' . $fractional['shortfall']);

    echo "\n[6] THE CONTROL -- a whole-unit commission on the same server\n";

    $whole = $driveOneOrder('10', 250.00, 333300, 9922);

    echo '        10% of 250.00: granted ' . $whole['granted']
        . ', recovered ' . $whole['recovered']
        . ', balance ' . $whole['balance']
        . ', shortfall rows ' . $whole['shortfalls'] . "\n";

    check($whole['granted'] === 25.00 && $whole['recovered'] === 25.00 && $whole['balance'] === 0.00
        && $whole['shortfalls'] === 0,
        'a WHOLE-unit commission behaves identically, so section [5] is about the fraction and not '
        . 'about the reversal being fixed for everything at once',
        'granted ' . $whole['granted'] . ', recovered ' . $whole['recovered']
        . ', balance ' . $whole['balance'] . ', shortfalls ' . $whole['shortfalls']);

    // ─────────────── [7] «PRESERVE HISTORICAL FINANCIAL EVIDENCE» -- the guard, both ways
    echo "\n[7] THE GUARD. A row the target type cannot hold makes the migration REFUSE, not clamp\n";

    $rateTarget = null;
    $moneyTarget = null;

    foreach (ReferralPrecisionSchema::TARGETS as $target) {
        if ($target['table'] === 'affiliate_settings' && $target['column'] === 'percentage') {
            $rateTarget = $target;
        }
        if ($target['table'] === 'customers' && $target['column'] === 'commission_amount') {
            $moneyTarget = $target;
        }
    }

    check($rateTarget !== null && $moneyTarget !== null,
        'PREMISE: the targets table still names both a narrowing rate column and a widening money '
        . 'column, so this section measures both directions');

    check(ReferralPrecisionSchema::narrows($rateTarget) === true,
        'the rate column\'s target NARROWS the range (an `int` reaches 2,147,483,647 and '
        . 'decimal(5,2) stops at 999.99), so it is the one that needs asking about');

    check(ReferralPrecisionSchema::narrows($moneyTarget) === false,
        'the money column\'s target does NOT narrow -- decimal(15,2) holds every value an `int` '
        . 'can -- so the guard does not query it, which is a cost avoided rather than a check '
        . 'forgotten');

    /*
     * THE COLUMN IS PUT BACK TO `int` FIRST, because after section [2] it is already decimal(5,2)
     * and the engine would refuse or clamp the planted row itself. What is under test is the GUARD,
     * so the starting state has to be the one the guard is written for.
     */
    DB::connection('refprec')->statement('ALTER TABLE affiliate_settings MODIFY percentage INT NOT NULL');

    DB::connection('refprec')->table('affiliate_settings')->insert([
        'percentage' => 5000, 'minimum_threshold_amount' => 0, 'is_enable' => 0,
        'store_id' => 9931, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $planted = (string) DB::connection('refprec')->table('affiliate_settings')->where('store_id', 9931)->value('percentage');

    check($planted === '5000',
        'PREMISE: a 5000 rate really is stored on the integer column, so the guard has something '
        . 'to find', "stored={$planted}");

    $refusal = null;

    try {
        (require $migrations . '2026_12_04_000100_widen_referral_money_columns_to_decimal.php')->up();
    } catch (\Throwable $e) {
        $refusal = $e->getMessage();
    }

    check($refusal !== null, 'THE MIGRATION REFUSED rather than changing the column');

    foreach (['5000', '999.99', 'percentage', 'preserve historical financial evidence'] as $needle) {
        check($refusal !== null && stripos($refusal, $needle) !== false,
            "the refusal names [{$needle}], so a reader can act on it without reading the migration",
            'message: ' . substr((string) $refusal, 0, 160));
    }

    check($typeOf('affiliate_settings', 'percentage') === 'int(11)'
        || str_contains($typeOf('affiliate_settings', 'percentage'), 'int'),
        'AND NOTHING WAS CHANGED -- the column is still an integer type, so the refusal is a refusal '
        . 'and not a half-applied migration',
        'COLUMN_TYPE=' . $typeOf('affiliate_settings', 'percentage'));

    check($planted === (string) DB::connection('refprec')->table('affiliate_settings')->where('store_id', 9931)->value('percentage'),
        'and the 5000 row still reads 5000. Under production\'s non-strict mode the engine would '
        . 'have CLAMPED it to 999.99 with only a warning -- silently rewriting a merchant\'s stored '
        . 'configuration, which is the historical evidence the authorisation reserves');

    /*
     * AND THE OTHER DIRECTION: with the offending row corrected, the SAME migration proceeds. A
     * guard that refuses for ever is not a guard, and this is what tells a reader the refusal was
     * about the row and not about the migration being broken.
     */
    DB::connection('refprec')->table('affiliate_settings')->where('store_id', 9931)->delete();

    $secondAttempt = null;

    try {
        (require $migrations . '2026_12_04_000100_widen_referral_money_columns_to_decimal.php')->up();
    } catch (\Throwable $e) {
        $secondAttempt = $e->getMessage();
    }

    check($secondAttempt === null,
        'with the offending row gone the SAME migration proceeds, so the guard refuses a ROW and '
        . 'does not simply refuse', 'threw: ' . substr((string) $secondAttempt, 0, 160));

    check($typeOf('affiliate_settings', 'percentage') === 'decimal(5,2)',
        'and the column is decimal(5,2) afterwards',
        'COLUMN_TYPE=' . $typeOf('affiliate_settings', 'percentage'));

    // ───────────── [8] the vendored consumers, on the engine's own return types
    echo "\n[8] THE VENDORED CONSUMERS' OWN ARITHMETIC, on what PDO actually hands them\n";

    /*
     * PDO RETURNS A MySQL `decimal` AS A STRING, and every vendored reader of these columns does PHP
     * arithmetic or a comparison on it. Nothing in `packages/workdo/` was changed, so this section
     * runs the module's own expressions against real values. PHP 8 compares and multiplies numeric
     * strings numerically -- asserted here rather than assumed, because "it is only a type change"
     * is exactly the claim that should be executed.
     */
    DB::connection('refprec')->table('customers')->where('store_id', $probeStore)->delete();
    DB::connection('refprec')->table('customers')->insert([
        'email' => 'vendored' . uniqid('', true) . '@refprec.test', 'password' => 'x',
        'store_id' => $probeStore, 'created_by' => 1, 'commission_amount' => 42.35,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $balance = DB::connection('refprec')->table('customers')->where('store_id', $probeStore)->value('commission_amount');

    echo '        PDO hands the balance back as ' . gettype($balance) . ' ' . var_export($balance, true) . "\n";

    // `ProductAffiliateController::requestedAmount()`: `$user->commission_amount - $paidAmount`
    check(($balance - 12.00) === 30.35,
        'the module\'s `$user->commission_amount - $paidAmount` gives 30.35, so its net-entitlement '
        . 'arithmetic is correct on the new type with no vendored change',
        'answered ' . var_export($balance - 12.00, true));

    // `tabs_view.blade.php`: `@if (...->commission_amount > $paidAmount)`
    check($balance > 12.00 && ! ($balance > 50.00),
        'and its `commission_amount > $paidAmount` comparison still answers numerically, in both '
        . 'directions');

    // `affiliateTransactionData()`: `($transaction->final_price * $transaction->commission) / 100`
    $logRow = DB::connection('refprec')->table('affiliate_transactions')->orderBy('id')->first();

    check($logRow !== null
        && round(($logRow->final_price * $logRow->commission) / 100, 2) === 3.09,
        'and the module\'s own transaction-list cell -- `($t->final_price * $t->commission) / 100` '
        . '-- now prints 3.09 for the 2.5% order, where the integer rate made it print 2.47',
        $logRow === null ? 'no log row' : 'answered ' . round(($logRow->final_price * $logRow->commission) / 100, 2));

    // ---- [9] THE SAME GUARD, POISONED ON A NON-FIRST TARGET -- A DIFFERENT QUESTION -------------
    echo "\n[9] THE REFUSAL IS ALL-OR-NOTHING, measured on target 3 and not on target 1\n";

    /*
     * WHY THIS SECTION EXISTS, AND IT IS THE FINDING AN INDEPENDENT REVIEW MADE AGAINST SECTION [7].
     *
     * IT RUNS LAST, AND THAT IS NOT COSMETIC: it rewrites all four column types back to `int` to
     * reach the state the guard is written for, which rounds the 2.5% log row section [8] reads. The
     * first draft sat between [7] and [8] and turned [8]'s vendored-arithmetic cell from 3.09 into
     * 3.71 -- a harness breaking a LATER section's fixture, measured rather than reasoned about.
     *
     * Section [7] plants its out-of-range value in `affiliate_settings.percentage`, which is the
     * FIRST entry of `ReferralPrecisionSchema::TARGETS`. Its *"nothing was changed"* check therefore
     * passed for a STRUCTURAL REASON THAT DOES NOT GENERALISE: when the first target refuses,
     * nothing has been applied yet whatever `up()` looks like. The check read clean because of which
     * target the harness chose to poison -- a harness measuring its own fixture's position rather
     * than the migration's behaviour, which is the "test that cannot fail" shape CLAUDE.md records.
     *
     * `affiliate_transactions.commission` is target **3**. Before the two-pass fix this section was
     * RED on the all-or-nothing check below: `up()` was ONE loop that per target asserted-then-
     * applied, so a refusal on target 3 left targets 1 and 2 ALREADY ALTERED, and nothing rolls them
     * back -- MySQL's and SQLite's schema grammars inherit `protected $transactions = false` (only
     * Postgres and SQL Server set it true), so `Migrator` does not wrap `up()` in a transaction, and
     * a thrown `up()` is never recorded in `migrations`, so the next `migrate` refuses again and the
     * half state persists until somebody resolves the row by hand.
     *
     * AND THE HALF STATE IS NOT BENIGN, which is why this is a money check and not a tidiness one.
     * With `percentage` decimal and `commission` still `int`, a merchant can store 2.5% and
     * `ReferralRewards::grant()` credits 25.00 on a 1,000.00 basket while the log row rounds to 3;
     * `ReferralRewards::reverse()` recomputes 1,000 * 3 / 100 = 30.00 and debits a referrer 30.00
     * for a 25.00 grant -- or, where the entitlement caps at 25.00, writes a FALSE 5.00 shortfall
     * into the one ledger `J310` is to be decided on. That is `GAP-1142`'s error arriving by the
     * route this migration was supposed to close, in the direction the migration's own docblock
     * calls the worse one.
     */
    foreach ([['affiliate_settings', 'percentage'], ['affiliate_settings', 'minimum_threshold_amount'],
              ['affiliate_transactions', 'commission'], ['customers', 'commission_amount']] as [$t, $c]) {
        DB::connection('refprec')->statement("ALTER TABLE {$t} MODIFY {$c} INT NOT NULL DEFAULT 0");
    }

    DB::connection('refprec')->table('affiliate_transactions')->insert([
        'company_id' => 1, 'order_id' => 99310, 'product_order_id' => 0, 'final_price' => 1000.00,
        'commission' => 5000, 'affiliate_code' => 0, 'store_id' => 9931,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    check((string) DB::connection('refprec')->table('affiliate_transactions')->where('order_id', 99310)->value('commission') === '5000',
        'PREMISE: a 5000 historical rate really is stored on target 3\'s integer column');
    check($typeOf('affiliate_settings', 'percentage') === 'int(11)',
        'PREMISE: target 1 is back to `int(11)`, so an alteration of it would be visible',
        'COLUMN_TYPE=' . $typeOf('affiliate_settings', 'percentage'));

    $thirdRefusal = null;

    try {
        (require $migrations . '2026_12_04_000100_widen_referral_money_columns_to_decimal.php')->up();
    } catch (\Throwable $e) {
        $thirdRefusal = $e->getMessage();
    }

    check($thirdRefusal !== null && stripos($thirdRefusal, 'commission') !== false,
        'the migration refuses, naming the TARGET-3 column',
        'message: ' . substr((string) $thirdRefusal, 0, 160));

    $untouched = [];

    foreach ([['affiliate_settings', 'percentage'], ['affiliate_settings', 'minimum_threshold_amount'],
              ['customers', 'commission_amount']] as [$t, $c]) {
        $untouched[] = "{$t}.{$c}=" . $typeOf($t, $c);
    }

    check(str_contains($typeOf('affiliate_settings', 'percentage'), 'int')
        && str_contains($typeOf('affiliate_settings', 'minimum_threshold_amount'), 'int')
        && str_contains($typeOf('customers', 'commission_amount'), 'int'),
        'ALL-OR-NOTHING: a refusal on target 3 left NO OTHER TARGET ALTERED, so the refusal cannot '
        . 'produce the `percentage` decimal + `commission` int half state in which a referrer is '
        . 'over-debited for a grant they never received',
        implode('  ', $untouched));

    DB::connection('refprec')->table('affiliate_transactions')->where('order_id', 99310)->delete();

    $afterRepair = null;

    try {
        (require $migrations . '2026_12_04_000100_widen_referral_money_columns_to_decimal.php')->up();
    } catch (\Throwable $e) {
        $afterRepair = $e->getMessage();
    }

    check($afterRepair === null,
        'and with that row gone the same migration proceeds, so target 3\'s refusal was about a ROW '
        . 'too', 'threw: ' . substr((string) $afterRepair, 0, 160));

    check($typeOf('affiliate_settings', 'percentage') === 'decimal(5,2)'
        && $typeOf('affiliate_transactions', 'commission') === 'decimal(5,2)',
        'and both rate columns are decimal(5,2) once nothing is in the way');
} finally {
    config(['database.default' => $previousDefault]);
    DB::setDefaultConnection($previousDefault);

    try {
        DB::connection('refprec_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
        echo "\n(dropped throwaway database {$database})\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, "\ncould not drop {$database}: {$e->getMessage()}\n");
    }
}

echo "\n" . str_repeat('=', 92) . "\n";
echo "{$checks} checks, " . count($failures) . " failed\n";

foreach ($failures as $failure) {
    echo "  - {$failure}\n";
}

echo "\nDISPOSITION. The migration is PREPARED AND VERIFIED ON A THROWAWAY ENGINE. It has NOT been\n";
echo "run against production and no retrospective adjustment has been made: no historical balance\n";
echo "was recomputed, no compensation amount was invented, and the guard above exists so that a\n";
echo "promotion cannot silently rewrite a stored rate. Independent financial review is required\n";
echo "before any production change, which the owner reserves.\n";

exit($failures === [] ? 0 : 1);
