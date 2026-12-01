<?php

/**
 * `F9` OF THE THIRD INDEPENDENT FINANCIAL REVIEW — WHAT A REAL ENGINE DOES WITH AN OVER-LENGTH
 * GATEWAY REFERENCE, AND WHY THE SUITE CANNOT SEE IT.
 * =================================================================================================
 *
 * `order_gateway_references.reference` is `varchar(191)` and its value comes from the REQUEST:
 * `cpm_trans_id`, `payload.token`, `tap_id`. The review named this the worst shape in its report
 * and chose not to execute it; this script executes it.
 *
 * WHY IT CANNOT BE A PHPUNIT CASE. The suite runs on SQLite `:memory:`, where `varchar(191)` is
 * advisory — type affinity stores whatever it is given. So neither failure mode below is
 * reproducible there, which is exactly the shape that let `P01-SEC-13` survive. The Feature case
 * `GatewayReturnDurableClaimTest::test_an_over_length_gateway_reference_is_bounded_and_does_not_collide`
 * asserts that the application BOUNDS the value; this asserts what the engine would have done
 * without that bound, and that the bound survives a real column.
 *
 * THE TWO FAILURE MODES, which differ by CONNECTION and are both bad:
 *
 *   - `mysql` in this repository is `strict => false`: an over-length value is TRUNCATED. Two
 *     distinct references sharing their first 191 characters then collide on
 *     `UNIQUE (store_id, gateway, reference)`, and a LEGITIMATE payment is refused as a replay.
 *   - `mariadb` is `strict => true`, **and production is MariaDB**: the insert RAISES. Its SQLSTATE
 *     is not `23000`, so `GatewayReference::claimState()` classifies it as
 *     `CLAIM_UNPROTECTED_STORE_FAULT` and **fails open** — a shopper could switch the durable claim
 *     off for their own return by sending a long reference.
 *
 * The cache claim has neither property because it `sha1()`s its input, so an unbounded durable
 * claim was weaker than the control it backs up, at the caller's choosing.
 *
 * PRECONDITIONS, stated because this script cannot create them:
 *   - a reachable MySQL or MariaDB, and credentials that may CREATE and DROP a database;
 *   - a database name containing `fresh` or `verify`, which it refuses to run without.
 *
 * Run: `php tests/Support/Security/bin/verify-gateway-reference-length-on-mysql.php`
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$database = getenv('OGR_MYSQL_DATABASE') ?: 'ogr_length_verify';

if (!preg_match('/(fresh|verify)/i', $database)) {
    fwrite(STDERR, "Refusing to run against a database whose name says nothing about being throwaway: {$database}\n");
    exit(2);
}

/*
 * AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST. Laravel's `MySqlConnector::hasSocket()`
 * is `isset && ! empty`, and `getDsn()` then ignores `host` and `port` ENTIRELY -- so without this
 * guard, `OGR_MYSQL_HOST=other-server` on a box that happens to have a local socket connected LOCALLY,
 * created and dropped its database there, and reported a measurement of the local server while the
 * operator believed they had measured the remote one. Found by an independent review on 2026-12-01
 * in two sibling scripts and swept across every script that shares the shape. The direction is safe
 * -- it cannot reach a remote production by accident, only fail to leave the box -- which is why
 * this is a correctness fix rather than an alarm. An explicit socket still wins; an explicit host
 * now suppresses the guess; with neither, the guess stands, which is what keeps these runnable with
 * no environment at all.
 */
$socket = getenv('OGR_MYSQL_SOCKET');
$hostWasNamed = getenv('OGR_MYSQL_HOST') !== false && getenv('OGR_MYSQL_HOST') !== '';
if ($socket === false && ! $hostWasNamed) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock'] as $candidate) {
        if (file_exists($candidate)) { $socket = $candidate; echo "using the unix socket at {$candidate}\n"; break; }
    }
}

$base = [
    'driver' => 'mysql',
    'host' => getenv('OGR_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('OGR_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket ?: '',
    'database' => $database,
    'username' => getenv('OGR_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('OGR_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
];

$boot = $base; $boot['database'] = null; $boot['strict'] = false;

/* BOTH MODES, because the repository ships both and they fail differently. */
$lax = $base; $lax['strict'] = false;
$strict = $base; $strict['strict'] = true;

config(['database.connections.len_boot' => $boot]);
config(['database.connections.len_lax' => $lax]);
config(['database.connections.len_strict' => $strict]);
config(['database.default' => 'len_lax']);

$checks = 0; $failures = 0;
function check(string $what, bool $ok, string $detail = ''): void {
    global $checks, $failures;
    $checks++;
    echo $ok ? "  ok    {$what}\n" : "  FAIL  {$what}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
    if (! $ok) { $failures++; }
}

echo "F9 -- an over-length gateway reference, on a real engine\n";
echo str_repeat('=', 86) . "\n";

try {
    DB::connection('len_boot')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('len_boot')->statement("CREATE DATABASE `{$database}`");
} catch (Throwable $e) {
    fwrite(STDERR, "Could not create the throwaway database: {$e->getMessage()}\n");
    exit(2);
}

try {
    echo 'engine: ' . DB::connection('len_lax')->selectOne('SELECT VERSION() v')->v . "\n\n";

    Schema::connection('len_lax')->create('order_gateway_references', function ($t) {
        $t->bigIncrements('id');
        $t->unsignedBigInteger('store_id');
        $t->string('gateway', 64);
        $t->string('reference', 191);
        $t->unsignedBigInteger('order_id')->nullable();
        $t->string('amount', 32)->nullable();
        $t->string('capture_state', 16)->default('unknown');
        $t->timestamp('bound_at')->nullable();
        $t->timestamps();
        $t->unique(['store_id', 'gateway', 'reference'], 'ogr_store_gateway_reference_unique');
    });

    /* PREMISE: the column really is 191 characters on this server. A shorter or longer column
       would make every measurement below describe a schema nobody ships. */
    $col = DB::connection('len_lax')->selectOne(
        "SELECT CHARACTER_MAXIMUM_LENGTH len FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'order_gateway_references' AND COLUMN_NAME = 'reference'",
        [$database]
    );
    check('PREMISE the reference column is varchar(191)', (int) $col->len === 191, 'measured ' . (int) $col->len);

    $shared = str_repeat('A', 240);
    $first = $shared . str_repeat('B', 160);     // 400 chars
    $second = $shared . str_repeat('C', 160);    // 400 chars, same first 191

    $row = static function (string $reference): array {
        return [
            'store_id' => 1, 'gateway' => 'cinetpay', 'reference' => $reference,
            'capture_state' => 'unknown', 'created_at' => now(), 'updated_at' => now(),
        ];
    };

    /* ---------------------------------------------------------------- (A) the LAX connection */
    echo "\n(A) strict => false (the `mysql` connection): the value is TRUNCATED\n";

    DB::connection('len_lax')->table('order_gateway_references')->insert($row($first));

    $stored = (string) DB::connection('len_lax')->table('order_gateway_references')
        ->where('store_id', 1)->value('reference');

    check('an over-length reference is stored truncated, not whole',
        strlen($stored) === 191 && $stored !== $first,
        'stored ' . strlen($stored) . ' bytes of ' . strlen($first));

    $collided = false;
    try {
        DB::connection('len_lax')->table('order_gateway_references')->insert($row($second));
    } catch (Throwable $e) {
        $collided = str_contains($e->getMessage(), '23000') || str_contains($e->getMessage(), 'Duplicate');
    }

    check('and a DIFFERENT reference then collides on the unique key -- a legitimate payment '
        . 'refused as a replay', $collided,
        $collided ? '' : 'the second insert succeeded, so this engine did not truncate as expected');

    /* ------------------------------------------------------------- (B) the STRICT connection */
    echo "\n(B) strict => true (the `mariadb` connection, and production): the insert RAISES\n";

    DB::connection('len_strict')->table('order_gateway_references')->truncate();

    $sqlState = null;
    try {
        DB::connection('len_strict')->table('order_gateway_references')->insert($row($first));
    } catch (Throwable $e) {
        $sqlState = $e->getCode();
    }

    check('an over-length reference raises rather than truncating', $sqlState !== null,
        'code ' . var_export($sqlState, true));

    /*
     * THE SQLSTATE IS WHY THIS FAILS OPEN. `GatewayReference::claimState()` treats `23000`
     * (integrity constraint) as a REPLAY and everything else as a store fault, which PROCEEDS.
     * So an over-length reference is not refused -- it is admitted unprotected.
     */
    check('and its SQLSTATE is NOT 23000, so claimState() would classify it as a store fault '
        . 'and FAIL OPEN', $sqlState !== null && (string) $sqlState !== '23000',
        'code ' . var_export($sqlState, true));

    /* ----------------------------------------------------- (C) the application's bound holds */
    echo "\n(C) the bound the application applies (GuardsGatewayReturn::boundedDurableReference)\n";

    $bound = static fn (string $r): string => strlen($r) <= 191 ? $r : 'sha1:' . sha1($r);

    DB::connection('len_strict')->table('order_gateway_references')->truncate();

    $threw = false;
    try {
        DB::connection('len_strict')->table('order_gateway_references')->insert($row($bound($first)));
        DB::connection('len_strict')->table('order_gateway_references')->insert($row($bound($second)));
    } catch (Throwable $e) {
        $threw = true;
        echo "    unexpected: {$e->getMessage()}\n";
    }

    check('BOTH bounded references insert on the STRICT connection, with no exception', ! $threw);

    check('and they are stored DISTINCT, so the collision truncation caused is gone',
        (int) DB::connection('len_strict')->table('order_gateway_references')->count() === 2);

    $lengths = DB::connection('len_strict')->table('order_gateway_references')->pluck('reference')
        ->map(fn ($r) => strlen((string) $r))->all();

    check('every stored reference fits the column', $lengths !== [] && max($lengths) <= 191,
        'max ' . (string) (max($lengths ?: [0])));

    /* And a reference that FITS is still stored verbatim, which is what keeps the column
       readable for an operator reconciling against the gateway's dashboard. */
    DB::connection('len_strict')->table('order_gateway_references')->truncate();
    $short = 'cinetpay-txn-' . str_repeat('9', 20);
    DB::connection('len_strict')->table('order_gateway_references')->insert($row($bound($short)));

    check('a reference that FITS is stored verbatim rather than digested',
        (string) DB::connection('len_strict')->table('order_gateway_references')->value('reference') === $short);
} catch (Throwable $e) {
    fwrite(STDERR, "\nthe harness itself failed: {$e->getMessage()}\n");
    $failures++;
} finally {
    try { DB::connection('len_boot')->statement("DROP DATABASE IF EXISTS `{$database}`"); } catch (Throwable $e) {}
}

echo "\n" . str_repeat('=', 86) . "\n";
echo "{$checks} checks, {$failures} failed\n";

exit($failures === 0 ? 0 : 1);
