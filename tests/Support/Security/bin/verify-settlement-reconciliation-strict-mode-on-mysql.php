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
 * WHAT THIS SCRIPT MEASURED, AND IT REFUTES THE ROW IN THE DIRECTION THAT MATTERS.
 * -------------------------------------------------------------------------------------------------
 *
 * Measured 2026-12-01 on 10.11.14-MariaDB with `sql_mode` forced to
 * `ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,...`, schema built by the repository's own migrations:
 *
 *   A. `items()` on an EMPTY database issues every leg and raises NOTHING. All five legs execute;
 *      the reconciler answers `[]`, which is its documented "the two sides reconcile" result.
 *   B. Each leg's statement is independently legal under `ONLY_FULL_GROUP_BY` -- including the
 *      third, the one the review named. Both grouped legs name every selected non-aggregate column
 *      in their `GROUP BY`, which is exactly what the mode requires, so there is no fault to fix.
 *   C. THE NEGATIVE CONTROL IS WHAT MAKES (A) AND (B) EVIDENCE RATHER THAN A SHRUG. A leg of the
 *      same shape with one column dropped from the `GROUP BY` is REFUSED here (SQLSTATE 42000,
 *      error 1055) and ACCEPTED with the mode off. So the instrument can see the fault class; it
 *      is the reconciler that does not carry it.
 *   D. `strict => false` in the CLI wrapper is therefore NOT escaping a GROUP BY fault. Measured
 *      both ways: every leg runs identically with the mode on and off, same row counts.
 *
 * SO THE DISPOSITION IS "REFUTED, WITH THE INSTRUMENT COMMITTED", NOT "VERIFIED". The row should
 * stop asking for a fix to a fault that is not there -- and this script stays on the roster so that
 * if a later edit drops a column from one of those `GROUP BY` lists, the required run says so
 * instead of a production server saying it. That is the real value here: the legs are raw SQL
 * strings that no SQLite test can type-check.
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

$socket = getenv('SETTLESTRICT_MYSQL_SOCKET');
if ($socket === false || $socket === '') {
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
            fwrite(STDERR, "PRECONDITION NOT MET: migrations did not create `{$table}`.\n");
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
    $issued = count(array_filter(
        $strictConn->getQueryLog(),
        static fn ($q) => str_contains(strtolower((string) $q['query']), 'store_order_financials')
            || str_contains(strtolower((string) $q['query']), 'store_wallets w')
    ));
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
    check(
        'and the legs really were ISSUED rather than skipped by a hasTable() guard',
        $issued >= 4,
        "statements naming the reconciled tables: {$issued}"
    );

    /* ------------------------------------------------------------------------------------------ *
     *  B. EVERY LEG'S OWN STATEMENT, LEGAL UNDER THE MODE
     * ------------------------------------------------------------------------------------------ */
    echo "\nB. Each leg's statement is independently legal under ONLY_FULL_GROUP_BY\n";

    $legs = legStatements();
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

    check(
        'the reconciler still raises nothing with rows present under the mode',
        true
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
        check(
            'and D2 reports its three buckets separately, not as one number',
            is_array($buckets) && count($buckets) === 3,
            json_encode($buckets)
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
    echo "or does not report what it is for. Production runs under a stricter mode than the suite.\n";
    exit(1);
}

echo "\nCONCLUSION. The reconciler's five legs are all legal under ONLY_FULL_GROUP_BY and all report\n";
echo "their own divergence under it. `P05-GATE-01`'s \"strict-mode fault\" is REFUTED by measurement\n";
echo "-- and the negative control proves this script could have seen one. The CLI wrapper's\n";
echo "`strict => false` escapes nothing; it is the Laravel default for this connection and the\n";
echo "legs do not depend on it.\n";
exit(0);

/**
 * The five legs' statements, copied from `SettlementEntitlementReconciliation` so that each can be
 * put to the server on its own and the failing one NAMED. A leg run only through `items()` reports
 * "something raised"; this reports WHICH.
 *
 * KEPT HONEST BY SECTION A, NOT BY CARE. If one of these drifts from the real method, A still runs
 * the real `items()` under the same mode and would catch what B then missed -- which is why both
 * sections exist rather than only the cheaper one.
 *
 * @return array<string, string>
 */
function legStatements(): array
{
    $normalised = "CASE
        WHEN LOWER(TRIM(COALESCE(o.payment_status,''))) IN ('paid','success','succeeded','completed') THEN 'paid'
        WHEN LOWER(TRIM(COALESCE(o.payment_status,''))) IN ('pending','processing')                   THEN 'pending'
        WHEN LOWER(TRIM(COALESCE(o.payment_status,''))) IN ('partial','partially_paid')               THEN 'partially_paid'
        WHEN LOWER(TRIM(COALESCE(o.payment_status,''))) IN ('refund','refunded')                      THEN 'refunded'
        WHEN LOWER(TRIM(COALESCE(o.payment_status,''))) IN ('cancel','cancelled','canceled')          THEN 'cancelled'
        ELSE 'unpaid' END";

    return [
        'D4' => "SELECT f.id, f.order_id, f.store_id, o.store_id AS order_store_id
                   FROM store_order_financials f
                   LEFT JOIN orders o ON o.id = f.order_id
                   LEFT JOIN store_wallets w ON w.id = f.wallet_id
                  WHERE o.id IS NULL OR o.store_id IS NULL OR o.store_id <> f.store_id
                     OR w.id IS NULL OR w.store_id <> f.store_id",

        'D1' => "SELECT o.id AS order_id, {$normalised} AS settlement_normalised, f.id AS financial_id
                   FROM orders o
                   JOIN store_order_financials f ON f.order_id = o.id
                  WHERE f.payment_status NOT IN ('cancelled','refunded')
                    AND f.payment_status <> {$normalised}",

        'D2' => "SELECT f.order_id, f.store_id, f.wallet_id, f.payment_status,
                        f.currency_code AS financial_currency, w.currency_code AS wallet_currency,
                        f.paid_amount,
                        COALESCE(SUM(CASE WHEN t.direction = 'credit' THEN t.amount ELSE -t.amount END), 0) AS order_ledger_net,
                        COUNT(DISTINCT t.currency_code) AS ledger_currencies,
                        SUM(CASE WHEN t.wallet_id <> f.wallet_id THEN 1 ELSE 0 END) AS foreign_wallet_rows
                   FROM store_order_financials f
                   JOIN store_wallets w ON w.id = f.wallet_id
                   LEFT JOIN store_wallet_transactions t
                          ON t.store_id = f.store_id AND t.reference_type = 'order' AND t.reference_id = f.order_id
                  GROUP BY f.id, f.order_id, f.store_id, f.wallet_id, f.payment_status,
                           f.currency_code, w.currency_code, f.paid_amount
                 HAVING COUNT(DISTINCT t.currency_code) > 1
                     OR SUM(CASE WHEN t.wallet_id <> f.wallet_id THEN 1 ELSE 0 END) > 0
                     OR f.currency_code <> w.currency_code",

        'D3' => "SELECT f.id, f.order_id, f.payment_status, f.customer_total, f.paid_amount
                   FROM store_order_financials f
                  WHERE ABS(f.paid_amount + f.remaining_amount - f.customer_total) > 0.005
                     OR (f.payment_status = 'unpaid' AND f.paid_amount <> 0)",

        'D5' => "SELECT w.id AS wallet_id, w.store_id, w.currency_code, w.available_balance,
                        COALESCE(SUM(CASE WHEN t.direction = 'credit' THEN t.amount ELSE -t.amount END), 0) AS moving_rows_net,
                        COUNT(DISTINCT t.currency_code) AS ledger_currencies
                   FROM store_wallets w
                   LEFT JOIN store_wallet_transactions t
                          ON t.wallet_id = w.id AND t.balance_after <> t.balance_before
                  GROUP BY w.id, w.store_id, w.currency_code, w.available_balance
                 HAVING COUNT(DISTINCT t.currency_code) > 1
                     OR ABS(w.available_balance
                            - COALESCE(SUM(CASE WHEN t.direction = 'credit' THEN t.amount ELSE -t.amount END), 0)) > 0.005",
    ];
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
            'available_balance' => 0, 'pending_balance' => 0, 'lifetime_credited' => 0,
            'lifetime_debited' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    // D4 -- a financial row naming store 1 against an order that belongs to store 2.
    $db->table('orders')->insert([
        'id' => 101, 'order_id' => 101, 'store_id' => 2, 'payment_status' => 'paid',
        'price' => 100, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $db->table('store_order_financials')->insert([
        'id' => 1, 'order_id' => 101, 'store_id' => 1, 'wallet_id' => 1,
        'currency_code' => 'SYP', 'payment_status' => 'paid',
        'customer_total' => 100, 'paid_amount' => 100, 'remaining_amount' => 0,
        'paid_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);

    // D1 -- the order settled 'paid'; the entitlement row still says 'unpaid'.
    $db->table('orders')->insert([
        'id' => 102, 'order_id' => 102, 'store_id' => 1, 'payment_status' => 'paid',
        'price' => 50, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $db->table('store_order_financials')->insert([
        'id' => 2, 'order_id' => 102, 'store_id' => 1, 'wallet_id' => 1,
        'currency_code' => 'SYP', 'payment_status' => 'unpaid',
        'customer_total' => 50, 'paid_amount' => 0, 'remaining_amount' => 50,
        'created_at' => $now, 'updated_at' => $now,
    ]);

    // D2 -- the financial row and its wallet disagree on currency (the `not_comparable` bucket).
    $db->table('orders')->insert([
        'id' => 103, 'order_id' => 103, 'store_id' => 1, 'payment_status' => 'paid',
        'price' => 70, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $db->table('store_order_financials')->insert([
        'id' => 3, 'order_id' => 103, 'store_id' => 1, 'wallet_id' => 1,
        'currency_code' => 'USD', 'payment_status' => 'paid',
        'customer_total' => 70, 'paid_amount' => 70, 'remaining_amount' => 0,
        'paid_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);

    // D3 -- a row that disagrees with ITSELF: paid + remaining does not make the total.
    $db->table('orders')->insert([
        'id' => 104, 'order_id' => 104, 'store_id' => 1, 'payment_status' => 'pending',
        'price' => 90, 'created_at' => $now, 'updated_at' => $now,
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
