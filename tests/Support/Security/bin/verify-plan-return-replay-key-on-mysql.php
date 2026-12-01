<?php

/**
 * `GAP-409` — THE ENGINE CONTROL A REFUTED PLAN RAIL DEPENDS ON, ON THE ENGINE THAT ENFORCES IT.
 * =================================================================================================
 *
 * WHY THIS IS A SCRIPT AND NOT A PHPUNIT TEST. The suite runs on SQLite `:memory:` (`phpunit.xml`)
 * and this is a claim about a MySQL constraint. `tests/Feature/Security/PlanReturnReplayFamilyTest`
 * drives the BEHAVIOUR on SQLite, which is good evidence that the handler relies on the
 * constraint — and no evidence at all about what the production engine does with it. A test that
 * needed MySQL would have to SKIP where there is none, and `.github/known-test-outcomes.json`
 * declares the exact skip set, so a conditionally-skipped test would turn the known-outcome gate
 * red. The convention is `tests/Support/Security/bin/verify-sec13-migration-on-mysql.php`'s:
 * evidence that cannot live in the suite lives in an executable script stating its own
 * preconditions.
 *
 * WHAT IT IS FOR. `PlanReturnReplayCensusTest` classifies
 * `PowertranzPaymentController::planGetPowertranzStatus` as `engine-refused/unique order_id`: it
 * is NOT in `GAP-409`'s replayable family, and the only reason is that it stores the provider's own
 * `OrderIdentifier` in `plan_orders.order_id`, which is declared
 * `$table->string('order_id', 100)->unique()`. A replay therefore collides on the unique key. That
 * is a REFUTATION of a money finding, so the premise it rests on has to be measured on a real
 * engine rather than inferred from a migration file — CLAUDE.md's rule is that the migrations are
 * not the schema, and the project has already had a caveat attached and withdrawn over exactly that
 * kind of inference (`$table->float()` emitting a MySQL `double`).
 *
 * WHAT IT ESTABLISHES, by execution:
 *   1. the real column type and length MySQL builds from the real migration;
 *   2. that a UNIQUE index covering exactly `order_id` exists, read from `SHOW INDEX`;
 *   3. that a duplicate `order_id` is REFUSED — error 1062 — which is the control itself;
 *   4. that it is refused with `strict => false` too, so the refusal is the index and not the
 *      session's sql_mode (a coercion defect in this repository already turned on that difference);
 *   5. that the refusal is CASE-INSENSITIVE under the production collation, so `PTZ-REF` and
 *      `ptz-ref` are the same key — which MATTERS IN BOTH DIRECTIONS and is the one result that
 *      could have gone the other way: under a case-sensitive collation a replay that changed one
 *      letter's case would evade the index while the provider still reported the same payment;
 *   6. that two DIFFERENT identifiers are both accepted, so the index refuses replays rather than
 *      second purchases — the control half, without which (3) is consistent with a table that
 *      accepts nothing;
 *   7. that the five rails in `GAP-409`'s family would NOT be refused, by inserting the kind of
 *      value each of them really writes (`uniqid()`, `time()`, a caller-supplied field) twice and
 *      measuring that both rows land. This is the script's point: it proves the engine does not
 *      save them.
 *
 * HOW TO RUN. It creates and drops its own database and touches nothing else. On this container
 * MariaDB's `root` authenticates by UNIX SOCKET, so PDO over 127.0.0.1 answers
 * "Access denied for user 'root'@'localhost'" — that is not a permissions problem, it is the wrong
 * transport. Pass the socket:
 *
 *   service mariadb start
 *   REPLAYKEY_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   php tests/Support/Security/bin/verify-plan-order-id-uniqueness-on-mysql.php
 *
 * IT HAS A SIBLING, AND THE SIBLING CARRIES THE CAVEAT THAT BOUNDS BOTH OF THEM.
 * `verify-plan-order-id-uniqueness-on-mysql.php` (GAP-231, 5 checks, on this roster since
 * 2026-11-29) asks the narrower question — is the column unique — for a different reason: whether
 * `plan_user_coupons.order` may be JOINED to it without multiplying rows. This file was very nearly
 * written OVER it, under that same name, and the duplicate-invocation gate
 * (`MysqlVerificationRosterIsCompleteTest::test_no_harness_is_invoked_more_than_once`) is what
 * caught it, on the gate's first run. Both are kept: the question here is deeper (strict and
 * non-strict sessions, case folding, and the five minted-id rails as a control) and the two have
 * separate stems and separate throwaway databases.
 *
 * **ITS CAVEAT APPLIES HERE IN FULL, AND IT IS THE LIMIT OF THIS REFUTATION:** *"It does NOT prove
 * the LIVE production table carries that index: CLAUDE.md records that the migrations are not the
 * schema, and GATE F's promotion is a no-op against production by design."* So what is established
 * is that THIS REPOSITORY'S migrations build an index that refuses the replay on a real engine. If
 * the live `plan_orders` lacks it — the table dates from 2023 and nothing here can read the live
 * schema — then Powertranz is in `GAP-409`'s family in production and the refutation does not hold
 * there. That is stated in `GAP-409` rather than left for a reader to notice.
 *
 * NEVER POINT IT AT A DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and DROP
 * DATABASE, and refuses a database name that contains neither 'replaykey' nor 'verify'.
 *
 * Exit code 0 means every assertion held.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$failures = [];
$checks = 0;

function ok(string $what): void
{
    global $checks;
    $checks++;
    echo "  PASS  {$what}\n";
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

$database = getenv('REPLAYKEY_MYSQL_DATABASE') ?: 'replaykey_verify';

if (! str_contains($database, 'replaykey') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'replaykey' nor "
        . "'verify'.\nThis script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

$socket = getenv('REPLAYKEY_MYSQL_SOCKET') ?: '';
$host = getenv('REPLAYKEY_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('REPLAYKEY_MYSQL_PORT') ?: '3306';
$username = getenv('REPLAYKEY_MYSQL_USERNAME') ?: 'root';
$password = getenv('REPLAYKEY_MYSQL_PASSWORD');
$password = $password === false ? '' : $password;

$base = [
    'driver' => 'mysql',
    'url' => null,
    'host' => $host,
    'port' => $port,
    'unix_socket' => $socket,
    'database' => $database,
    'username' => $username,
    'password' => $password,
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'prefix_indexes' => true,
    'engine' => null,
];

config([
    // The production-shaped connection.
    'database.connections.replaykey' => $base + ['strict' => true],
    // The same database with strict mode OFF, for check (4).
    'database.connections.replaykey_loose' => $base + ['strict' => false],
    // No database selected, so the database can be created.
    'database.connections.replaykey_root' => ['database' => null, 'strict' => true] + $base,
]);

echo "GAP-409 — plan_orders.order_id UNIQUENESS, AGAINST A REAL MySQL SERVER\n";
echo str_repeat('=', 90) . "\n";

try {
    $version = DB::connection('replaykey_root')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nCould not reach MySQL: " . $e->getMessage() . "\n"
        . "On this container MariaDB's root authenticates by UNIX SOCKET, so a TCP connection to\n"
        . "127.0.0.1 answers 'Access denied' even though the CLI works. That is the transport, not\n"
        . "permissions. Start the server and pass the socket:\n\n"
        . "  service mariadb start\n"
        . "  REPLAYKEY_MYSQL_SOCKET=/run/mysqld/mysqld.sock php " . basename(__FILE__) . "\n");
    exit(3);
}

DB::connection('replaykey_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('replaykey_root')->statement(
    "CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
);

$sqlMode = DB::connection('replaykey')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;

echo "server      : {$version}\n";
echo "database    : {$database}  (created by this script, dropped at the end)\n";
echo "sql_mode    : {$sqlMode}\n";
echo str_repeat('-', 90) . "\n";

$exitCode = 0;

try {
    // -----------------------------------------------------------------------------------
    // BUILD THE TABLE FROM THE REAL MIGRATION, not from hand-written DDL. Hand-written DDL
    // would be a test of this script's author's memory of the migration.
    // -----------------------------------------------------------------------------------
    $migrationPath = __DIR__ . '/../../../../database/migrations/'
        . '2023_12_11_102124_create_plan_orders_table.php';

    if (! is_file($migrationPath)) {
        fwrite(STDERR, "The plan_orders migration is not at the expected path:\n{$migrationPath}\n"
            . "If it was renamed, update this script — do not hand-write the DDL.\n");
        exit(4);
    }

    // `up()` has no connection of its own, so it runs on the DEFAULT one. Point the default at
    // the throwaway database rather than editing the migration, which is the file under
    // examination. Done BEFORE the require so the migration's own schema calls land here.
    config(['database.default' => 'replaykey']);

    Schema::connection('replaykey')->dropIfExists('plan_orders');

    /*
     * `plan_orders` CARRIES A FOREIGN KEY TO `users`, which SQLite's looser enforcement never made
     * visible: the first run of this script died on errno 150 because `users` did not exist. So the
     * real users migration is run first — not a hand-written stub, for the same reason the
     * plan_orders DDL is not hand-written.
     *
     * Worth recording while it is in front of us: the constraint is
     * `plan_orders_user_id_foreign ... on delete cascade`, so deleting a merchant row removes their
     * plan purchase history. That is a `SAAS-003` / `EX-011` question (does ending a subscription
     * destroy merchant data) and NOT this script's; `verify-subscription-downgrade-on-mysql.php`
     * owns that ground and already measures the `stores`->`users` cascade. Noted here so the next
     * reader of this file does not think it went unnoticed.
     */
    $usersMigration = __DIR__ . '/../../../../database/migrations/'
        . '2014_10_12_000000_create_users_table.php';

    if (! is_file($usersMigration)) {
        fwrite(STDERR, "The users migration is not at the expected path:\n{$usersMigration}\n");
        exit(4);
    }

    Schema::connection('replaykey')->dropIfExists('users');
    (require $usersMigration)->up();

    (require $migrationPath)->up();

    echo "\n1. THE COLUMN AS MySQL REALLY BUILDS IT\n";

    $column = DB::connection('replaykey')->selectOne(
        'SELECT COLUMN_TYPE AS t, IS_NULLABLE AS n, COLLATION_NAME AS c
           FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$database, 'plan_orders', 'order_id']
    );

    check(
        $column !== null,
        'plan_orders.order_id exists on MySQL',
        'the migration did not build the column this control depends on'
    );

    echo "    COLUMN_TYPE    : " . ($column->t ?? '(none)') . "\n";
    echo "    COLLATION_NAME : " . ($column->c ?? '(none)') . "\n";

    check(
        ($column->t ?? '') === 'varchar(100)',
        'the column is varchar(100), as the migration declares',
        'measured ' . ($column->t ?? '(none)')
    );

    echo "\n2. THE UNIQUE INDEX, READ FROM SHOW INDEX\n";

    $indexes = DB::connection('replaykey')->select('SHOW INDEX FROM plan_orders');
    $byName = [];

    foreach ($indexes as $row) {
        $byName[$row->Key_name][(int) $row->Seq_in_index] = [
            'column' => $row->Column_name,
            'unique' => ((int) $row->Non_unique) === 0,
        ];
    }

    $uniqueOnOrderId = [];

    foreach ($byName as $name => $parts) {
        ksort($parts);
        $columns = array_column($parts, 'column');

        if ($columns === ['order_id'] && $parts[1]['unique']) {
            $uniqueOnOrderId[] = $name;
        }
    }

    foreach ($byName as $name => $parts) {
        ksort($parts);
        echo "    " . str_pad($name, 36) . ($parts[1]['unique'] ? 'UNIQUE  ' : '        ')
            . implode(', ', array_column($parts, 'column')) . "\n";
    }

    check(
        $uniqueOnOrderId !== [],
        'a UNIQUE index covers exactly order_id',
        'without it, PlanReturnReplayCensusTest\'s ENGINE_REFUSED bucket has nothing behind it and '
        . 'Powertranz belongs in GAP-409\'s family'
    );

    echo "\n3. A DUPLICATE order_id IS REFUSED (the control itself)\n";

    /*
     * THE BUYER HAS TO EXIST, AND THAT IS NOT FIXTURE NOISE — IT IS WHAT SQLITE HID.
     * `plan_orders.user_id` is a real foreign key on MySQL, so the first attempt here failed with
     * 1452 on the connection whose session had already been opened. Under SQLite the same insert
     * would have been accepted with no users row at all.
     */
    DB::connection('replaykey')->table('users')->insert([
        'id' => 1,
        'name' => 'Verification merchant',
        'email' => 'verification-merchant@example.test',
        'password' => 'not-a-real-hash',
        'type' => 'admin',
    ]);

    /*
     * EVERY COLUMN THE REAL HANDLER WRITES, AND `txn_id` IS WHY. The first run omitted it and MySQL
     * answered 1364 "Field 'txn_id' doesn't have a default value" — under SQLite the omission is
     * accepted. Powertranz writes `txn_id = ''`, which is what is used here, because the point of
     * section 3 is that the engine refusal keys on `order_id` and NOT on the reference column.
     */
    $insert = function (string $connection, string $orderId) use ($database): array {
        try {
            DB::connection($connection)->table('plan_orders')->insert([
                'order_id' => $orderId,
                'name' => 'Verification buyer',
                'card_number' => '',
                'card_exp_month' => '',
                'card_exp_year' => '',
                'plan_name' => 'Paid Plan',
                'plan_id' => 1,
                'price' => '499',
                'price_currency' => 'USD',
                'txn_id' => '',
                'payment_type' => 'PowerTranz',
                'payment_status' => 'Succeeded',
                'receipt' => '',
                'user_id' => 1,
            ]);

            return ['ok' => true, 'code' => null, 'message' => ''];
        } catch (\Throwable $e) {
            $code = null;

            if ($e instanceof \Illuminate\Database\QueryException) {
                $code = $e->errorInfo[1] ?? null;
            }

            return ['ok' => false, 'code' => $code, 'message' => $e->getMessage()];
        }
    };

    $first = $insert('replaykey', 'PTZ-ORDER-REF-1');
    check($first['ok'], 'the FIRST row with a provider identifier is accepted',
        'premise: ' . $first['message']);

    $second = $insert('replaykey', 'PTZ-ORDER-REF-1');
    check(
        ! $second['ok'] && (int) $second['code'] === 1062,
        'the SECOND row with the SAME provider identifier is refused with error 1062',
        $second['ok'] ? 'it was ACCEPTED — the replay this repository believes is engine-refused '
            . 'would write a second plan order on MySQL'
            : 'refused with code ' . var_export($second['code'], true)
    );

    echo "\n4. AND REFUSED WITH strict => false TOO, so the refusal is the INDEX and not sql_mode\n";

    $looseMode = DB::connection('replaykey_loose')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;
    echo "    loose sql_mode : " . ($looseMode === '' ? '(empty)' : $looseMode) . "\n";

    $loose = $insert('replaykey_loose', 'PTZ-ORDER-REF-1');
    check(
        ! $loose['ok'] && (int) $loose['code'] === 1062,
        'a duplicate is still 1062 with STRICT_TRANS_TABLES out of the session mode',
        $loose['ok'] ? 'ACCEPTED with strict off — the control would depend on deployment sql_mode'
            : 'refused with code ' . var_export($loose['code'], true)
    );

    echo "\n5. THE REFUSAL IS CASE-INSENSITIVE UNDER THE PRODUCTION COLLATION\n";
    echo "    This is the result that could have gone the other way. Under a case-SENSITIVE\n";
    echo "    collation, a replay changing one letter's case would evade the index while the\n";
    echo "    provider still reported the same payment.\n";

    $cased = $insert('replaykey', 'ptz-order-ref-1');
    check(
        ! $cased['ok'] && (int) $cased['code'] === 1062,
        'a case-variant of the same identifier is also refused',
        $cased['ok']
            ? 'ACCEPTED — the collation is case-sensitive, so the engine refusal Powertranz rests '
            . 'on is evadable by changing case and the rail belongs back in GAP-409\'s family'
            : 'refused with code ' . var_export($cased['code'], true)
    );

    echo "\n6. THE CONTROL HALF — TWO DIFFERENT IDENTIFIERS ARE BOTH ACCEPTED\n";

    $other = $insert('replaykey', 'PTZ-ORDER-REF-2');
    check(
        $other['ok'],
        'a genuinely different provider identifier is accepted',
        'a table that accepts nothing would satisfy section 3 vacuously; measured: '
        . $other['message']
    );

    echo "\n7. THE FIVE RAILS GAP-409 NAMES ARE NOT SAVED BY THIS INDEX\n";
    echo "    Each writes a value that differs per arrival, so the engine has nothing to object\n";
    echo "    to. Inserted twice each, the way the rail really writes it.\n";

    $familyValues = [
        'CinetPay / Khalti / Tap  (uniqid())' => fn () => strtoupper(str_replace('.', '', uniqid('', true))),
        'Flutterwave / Xendit     (time())' => (function () {
            $n = 1700000000;

            return function () use (&$n) {
                return (string) $n++;
            };
        })(),
        'Xendit                   ($request->orderId, caller-supplied)' => (function () {
            $n = 0;

            return function () use (&$n) {
                return 'CALLER-CHOSEN-' . ++$n;
            };
        })(),
    ];

    foreach ($familyValues as $label => $mint) {
        $a = $insert('replaykey', $mint());
        $b = $insert('replaykey', $mint());

        check(
            $a['ok'] && $b['ok'],
            'both arrivals land for ' . $label,
            'if these collide, the rail would be engine-refused after all and GAP-409\'s '
            . 'membership must be re-read'
        );
    }

    echo "\n" . str_repeat('-', 90) . "\n";
    echo "rows in plan_orders at the end: "
        . DB::connection('replaykey')->table('plan_orders')->count() . "\n";
} catch (\Throwable $e) {
    bad('the script threw', $e->getMessage());
    $exitCode = 1;
} finally {
    DB::connection('replaykey_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
    echo "database    : {$database} dropped\n";
}

echo str_repeat('=', 90) . "\n";
echo "checks: {$checks}   failures: " . count($failures) . "\n";

foreach ($failures as $failure) {
    echo "  FAIL  {$failure}\n";
}

exit(count($failures) > 0 ? 1 : $exitCode);
