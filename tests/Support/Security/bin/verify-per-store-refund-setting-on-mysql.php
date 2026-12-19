<?php

/**
 * `GAP-1112` / `GAP-1009` — THE PER-STORE REFUND SETTING, AND THE OWNER'S RECONCILIATION SQL,
 * MEASURED AGAINST A REAL MySQL SERVER.
 *
 * WHY THIS IS A SCRIPT AND NOT A PHPUNIT TEST. Three of the four questions below cannot be asked on
 * SQLite:
 *
 *   1. **WHICH ROW AN UNORDERED READ RETURNS.** `GAP-1102` recorded the screen/gate divergence as
 *      *"engine-dependent and not reproducible here"* — measured on SQLite, where the unordered read
 *      and the gate both happened to take the higher id. That is a statement about an engine, so it
 *      belongs against an engine. Measured here on MariaDB.
 *   2. **WHETHER THE RECONCILIATION STATEMENT THE OWNER WOULD RUN IS CORRECT.** It is a multi-table
 *      `DELETE ... JOIN`, which SQLite does not have at all. Handing an owner a destructive statement
 *      for production that has never been executed is worse than handing them none.
 *   3. **WHETHER THAT STATEMENT CHANGES ANY READER'S ANSWER.** It is only safe to call a cleanup if
 *      every consumer answers identically before and after, and that has to be executed to be known.
 *
 * The fourth question — does the fixed writer resolve the row the readers resolve — IS in the suite
 * (`tests/Feature/Commerce/RefundSettingIsPerStoreTest.php`); it is asked again here because the
 * answer is about `MAX(id)` and the whole point of this file is to ask the id questions of a real
 * engine.
 *
 * THE TABLE COMES FROM THE REPOSITORY'S OWN MIGRATION, not from a hand-written `CREATE TABLE`.
 * CLAUDE.md: *"a `Schema::create()` in a test is not a discoverable migration, carries none of
 * production's unique keys or foreign keys"*. `order_refund_settings` has a real migration
 * (2024_02_07_090422) with a CASCADE foreign key to `users`, and that key is part of what is being
 * reasoned about, so the migration is required and run.
 *
 * WHAT IT ESTABLISHES, by execution rather than by argument:
 *   A. the reader tuple — `(store_id, name)` at `MAX(id)` — is what `RefundPolicy::allows()`'s own
 *      query returns on MariaDB, and what the three Eloquent screen reads' `pluck('is_active',
 *      'name')` over an ordered set returns;
 *   B. the fixed writer's lookup (`orderByDesc('id')->first()`) resolves THAT row, and the naive
 *      `first()` on the same pair resolves the other one;
 *   C. the owner's INSPECT statement finds exactly the stores holding duplicates;
 *   D. the owner's RECONCILE statement leaves exactly one row per (store_id, name), keeps the row
 *      every reader answers with, and **changes no reader's answer** — asserted by reading every
 *      consumer's value before and after and comparing;
 *   E. the NULL-`store_id` population is handled by that statement rather than silently skipped
 *      (`keep.store_id = s.store_id` is UNKNOWN for two NULLs, which would leave those rows behind);
 *   F. and the cascade consequence the owner must know about: a user named only on a row the
 *      statement removes stops blocking their own hard deletion (`UserDeletionSafety`).
 *
 * NOTHING HERE IS RUN AGAINST ANY REAL DATA. It creates and drops its own throwaway database and
 * refuses a database name that does not say so. **The RECONCILE statement is executed HERE, on that
 * throwaway database, and is NOT run anywhere else by this repository: it is recorded in
 * `GAP-1112` as an owner/production action.**
 *
 * HOW TO RUN. MariaDB's `root` authenticates by unix socket, so PDO over 127.0.0.1 answers
 * *"Access denied"* — pass the socket (CLAUDE.md §3):
 *
 *   GAP1112_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   php tests/Support/Security/bin/verify-per-store-refund-setting-on-mysql.php
 *
 * NEVER POINT IT AT THE DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and
 * DROP DATABASE.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$checks = 0;
$failures = 0;

function check(string $what, $expected, $actual): void
{
    global $checks, $failures;

    $checks++;

    if ($expected === $actual) {
        printf("  ok    %s\n", $what);

        return;
    }

    $failures++;
    printf("  FAIL  %s\n          expected: %s\n          actual:   %s\n",
        $what, json_encode($expected), json_encode($actual));
}

$database = getenv('GAP1112_MYSQL_DATABASE') ?: 'gap1112_verify';

if (! str_contains($database, 'gap1112') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name must contain 'gap1112' or 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

$socket = getenv('GAP1112_MYSQL_SOCKET') ?: '';
$host = getenv('GAP1112_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('GAP1112_MYSQL_PORT') ?: '3306';
$username = getenv('GAP1112_MYSQL_USERNAME') ?: 'root';
$password = getenv('GAP1112_MYSQL_PASSWORD');
$password = $password === false ? '' : $password;

$base = [
    'driver' => 'mysql',
    'host' => $host,
    'port' => $port,
    'username' => $username,
    'password' => $password,
    'unix_socket' => $socket,
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => true,
    'engine' => 'InnoDB',
];

config(['database.connections.gap1112_root' => $base + ['database' => '']]);
config(['database.connections.gap1112' => $base + ['database' => $database]]);

try {
    $version = DB::connection('gap1112_root')->selectOne('select version() as v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: no MySQL/MariaDB reachable.\n  " . $e->getMessage() . "\n"
        . "Set GAP1112_MYSQL_SOCKET (or GAP1112_MYSQL_HOST/PORT) to a throwaway server.\n");
    exit(2);
}

printf("server: %s\ndatabase: %s (throwaway)\n\n", $version, $database);

DB::connection('gap1112_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('gap1112_root')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    config(['database.default' => 'gap1112']);
    DB::setDefaultConnection('gap1112');

    /* ------------------------------------------------------------------------------------------
     * 0. THE SCHEMA, from the repository's own migrations.
     * ---------------------------------------------------------------------------------------- */
    Schema::connection('gap1112')->create('users', function ($table) {
        // Only what the foreign key needs. The real `users` migration pulls in half the schema.
        $table->id();
        $table->string('name')->nullable();
    });

    $migration = require __DIR__ . '/../../../../database/migrations/2024_02_07_090422_create_order_refund_settings_table.php';
    $migration->up();

    check('the migration built `order_refund_settings`', true, Schema::hasTable('order_refund_settings'));
    check('`store_id` is nullable, which is why a store-less row is possible at all',
        true,
        (bool) DB::selectOne("select is_nullable = 'YES' as n from information_schema.columns
            where table_schema = ? and table_name = 'order_refund_settings' and column_name = 'store_id'",
            [$database])->n);
    check('and there is NO unique key on (store_id, name) -- the database never refused the duplicate',
        0,
        (int) DB::selectOne("select count(*) as c from information_schema.statistics
            where table_schema = ? and table_name = 'order_refund_settings' and non_unique = 0
              and column_name in ('store_id','name')", [$database])->c);

    DB::table('users')->insert([
        ['id' => 10, 'name' => 'owner of store 7'],
        ['id' => 11, 'name' => 'staff of store 7'],
        ['id' => 12, 'name' => 'a principal with no store'],
        ['id' => 14, 'name' => 'owner of store 8'],
    ]);

    /* ------------------------------------------------------------------------------------------
     * 1. THE POPULATION THE PER-USER WRITER LEFT BEHIND.
     *
     * Store 7 holds two rows for `require_inspection` (the owner's 0 first, a staff member's 1
     * second) and two for `shiping_deduct`. Store 8 holds one row, and there is one store-less row.
     * ---------------------------------------------------------------------------------------- */
    $seed = function (?int $store, int $user, string $name, int $active) {
        return (int) DB::table('order_refund_settings')->insertGetId([
            'name' => $name, 'user_id' => $user, 'is_active' => $active,
            'store_id' => $store, 'created_at' => now(), 'updated_at' => now(),
        ]);
    };

    $ownerInspection = $seed(7, 10, 'require_inspection', 0);
    $ownerShipping = $seed(7, 10, 'shiping_deduct', 1);
    $staffInspection = $seed(7, 11, 'require_inspection', 1);
    $staffShipping = $seed(7, 11, 'shiping_deduct', 0);
    $otherStore = $seed(8, 14, 'require_inspection', 1);
    $storeless = $seed(null, 12, 'require_inspection', 1);
    $storelessSecond = $seed(null, 12, 'require_inspection', 0);

    /* ------------------------------------------------------------------------------------------
     * A. WHAT EACH READER ANSWERS, ON THIS ENGINE.
     * ---------------------------------------------------------------------------------------- */
    $gate = fn (string $name, $store) => DB::table('order_refund_settings')
        ->where('store_id', $store)->where('name', $name)
        ->orderBy('id')->pluck('is_active')->last();

    $screen = fn ($store) => DB::table('order_refund_settings')
        ->where('store_id', $store)->orderBy('id')->pluck('is_active', 'name')->all();

    check('A1 the gate takes the HIGHEST id for (7, require_inspection) -- the staff row',
        1, (int) $gate('require_inspection', 7));
    check('A2 the ordered screen read agrees with it',
        1, (int) $screen(7)['require_inspection']);
    check('A3 and for shiping_deduct, both take the staff row too',
        [0, 0], [(int) $gate('shiping_deduct', 7), (int) $screen(7)['shiping_deduct']]);

    /*
     * THE UNORDERED READ. `GAP-1102` called the divergence "engine-dependent"; this is the engine.
     * It is NOT asserted to differ -- InnoDB returns primary-key order here for a simple scan, so it
     * agrees, exactly as SQLite did. What is asserted is that the question was ASKED of a real
     * engine rather than inferred, because an agreement by accident of plan is not a guarantee: the
     * same query with a different plan (an index merge, a different optimiser) need not agree, and
     * nothing in SQL promises it. That is why every read pins the order.
     */
    $unordered = DB::table('order_refund_settings')
        ->where('store_id', 7)->pluck('is_active', 'name')->all();

    printf("\n  note  the UNORDERED read on MariaDB answered %s; the ordered read answered %s.\n"
        . "        Agreement here is a property of this plan, not a guarantee -- which is why every\n"
        . "        reader pins `orderBy('id')`.\n\n",
        json_encode($unordered), json_encode($screen(7)));

    /* ------------------------------------------------------------------------------------------
     * B. WHICH ROW EACH CANDIDATE WRITER RESOLVES.
     * ---------------------------------------------------------------------------------------- */
    $fixedWriter = fn (string $name, $store) => (int) DB::table('order_refund_settings')
        ->where('store_id', $store)->where('name', $name)->orderByDesc('id')->value('id');

    $naiveWriter = fn (string $name, $store) => (int) DB::table('order_refund_settings')
        ->where('store_id', $store)->where('name', $name)->value('id');

    check('B1 the FIXED writer resolves the row the readers answer with',
        $staffInspection, $fixedWriter('require_inspection', 7));
    check('B2 the NAIVE writer -- `first()` on the same pair -- resolves the OTHER row, which is '
        . 'why keying on the pair is not the same as keying on the row',
        $ownerInspection, $naiveWriter('require_inspection', 7));

    /* ------------------------------------------------------------------------------------------
     * C / D / E. THE OWNER'S STATEMENTS.
     * ---------------------------------------------------------------------------------------- */
    $inspect = <<<'SQL'
SELECT store_id, name, COUNT(*) AS rows_held,
       GROUP_CONCAT(id ORDER BY id) AS ids,
       GROUP_CONCAT(is_active ORDER BY id) AS values_in_id_order
FROM order_refund_settings
GROUP BY store_id, name
HAVING COUNT(*) > 1
ORDER BY store_id, name
SQL;

    $duplicates = DB::select($inspect);

    check('C1 the INSPECT statement finds exactly the three duplicated (store_id, name) groups',
        3, count($duplicates));
    check('C2 including the NULL-store group, which `GROUP BY` keeps together',
        1, count(array_filter($duplicates, fn ($r) => $r->store_id === null)));

    $before = [
        'gate 7 require_inspection' => (int) $gate('require_inspection', 7),
        'gate 7 shiping_deduct' => (int) $gate('shiping_deduct', 7),
        'gate 8 require_inspection' => (int) $gate('require_inspection', 8),
        'screen 7' => $screen(7),
        'screen 8' => $screen(8),
    ];

    /*
     * THE RECONCILE STATEMENT. The NULL arm is load-bearing: `keep.store_id = s.store_id` is UNKNOWN
     * when both are NULL, so without it every store-less duplicate survives the cleanup.
     */
    $reconcile = <<<'SQL'
DELETE s FROM order_refund_settings AS s
JOIN (
    SELECT store_id, name, MAX(id) AS keep_id
    FROM order_refund_settings
    GROUP BY store_id, name
) AS keep
  ON keep.name = s.name
 AND (keep.store_id = s.store_id OR (keep.store_id IS NULL AND s.store_id IS NULL))
WHERE s.id <> keep.keep_id
SQL;

    $ownersPriorRows = (int) DB::table('order_refund_settings')->where('user_id', 10)->count();

    $removed = DB::delete($reconcile);

    check('D1 it removed exactly the rows no reader answers with', 3, $removed);
    check('D2 and left one row per (store_id, name)',
        0, count(DB::select($inspect)));
    check('D3 the rows kept are the ones every reader answered with',
        [$staffInspection, $staffShipping, $otherStore, $storelessSecond],
        array_map('intval', DB::table('order_refund_settings')->orderBy('id')->pluck('id')->all()));
    check('D4 the lower-id rows are gone',
        [], array_map('intval', DB::table('order_refund_settings')
            ->whereIn('id', [$ownerInspection, $ownerShipping, $storeless])->pluck('id')->all()));

    $after = [
        'gate 7 require_inspection' => (int) $gate('require_inspection', 7),
        'gate 7 shiping_deduct' => (int) $gate('shiping_deduct', 7),
        'gate 8 require_inspection' => (int) $gate('require_inspection', 8),
        'screen 7' => $screen(7),
        'screen 8' => $screen(8),
    ];

    check('D5 NO READER\'S ANSWER CHANGED -- the cleanup is a no-op for every consumer, which is '
        . 'the whole argument for calling it a cleanup rather than a policy change',
        $before, $after);

    check('E1 the store-less duplicate was reconciled too, not skipped by the NULL comparison',
        1, (int) DB::table('order_refund_settings')->whereNull('store_id')->count());

    /* ------------------------------------------------------------------------------------------
     * F. THE CONSEQUENCE THE OWNER MUST BE TOLD ABOUT.
     * ---------------------------------------------------------------------------------------- */
    /*
     * THIS CHECK'S FIRST FORM WAS WRONG AND THE HARNESS SAID SO, which is worth leaving on the
     * record: it asserted user 10 held no row afterwards while the fixture also gave them store 8's
     * single row, so the claim was about a user who was named on a row the statement never touches.
     * The fixture now gives store 8 its own owner, so the claim and the measurement are the same
     * claim. `$ownersPriorRows` is the premise: without it, "0 rows afterwards" is also what a user
     * who never had one reads.
     */
    check('F1 PREMISE: user 10 held the two lower-id rows before the cleanup', 2, $ownersPriorRows);
    check('F2 user 10 is no longer named on any row, so `UserDeletionSafety` stops blocking their '
        . 'hard deletion on this table\'s account. That is a REAL change of a guard\'s answer and '
        . 'is the one effect of the cleanup that is not a no-op for anybody',
        0, (int) DB::table('order_refund_settings')->where('user_id', 10)->count());
    check('F3 user 11 still is, so the guard has not been emptied',
        2, (int) DB::table('order_refund_settings')->where('user_id', 11)->count());
    check('F4 and store 8\'s own single row, which the statement never touches, is untouched',
        1, (int) DB::table('order_refund_settings')->where('user_id', 14)->count());

    /* ------------------------------------------------------------------------------------------
     * G. THE BROKEN VARIANT, KEPT AS A PERMANENT CONTROL.
     *
     * `verify-coupon-redemption-cap-on-mysql.php` keeps its two broken shapes for the same reason:
     * a harness that only ever runs the correct statement cannot show that any particular clause of
     * it is load-bearing, and an owner reading the statement has no way to tell which clauses they
     * may tidy away. The NULL arm is the one that looks redundant and is not — `keep.store_id =
     * s.store_id` is UNKNOWN when both sides are NULL, so without it every store-less duplicate
     * survives a cleanup that reports success.
     * ---------------------------------------------------------------------------------------- */
    DB::table('order_refund_settings')->delete();
    $firstStoreless = $seed(null, 12, 'require_inspection', 1);
    $secondStoreless = $seed(null, 12, 'require_inspection', 0);

    $withoutTheNullArm = <<<'SQL'
DELETE s FROM order_refund_settings AS s
JOIN (
    SELECT store_id, name, MAX(id) AS keep_id
    FROM order_refund_settings
    GROUP BY store_id, name
) AS keep
  ON keep.name = s.name
 AND keep.store_id = s.store_id
WHERE s.id <> keep.keep_id
SQL;

    check('G1 PREMISE: two store-less rows for one name', 2,
        (int) DB::table('order_refund_settings')->whereNull('store_id')->count());
    check('G2 the statement WITHOUT the NULL arm removes nothing and reports success',
        0, DB::delete($withoutTheNullArm));
    check('G3 so both store-less rows survive a cleanup that looked like it worked',
        2, (int) DB::table('order_refund_settings')->whereNull('store_id')->count());
    check('G4 the statement WITH the NULL arm removes the one no reader answers with',
        1, DB::delete($reconcile));
    check('G5 and keeps the higher id',
        [$secondStoreless],
        array_map('intval', DB::table('order_refund_settings')->pluck('id')->all()));
} finally {
    config(['database.default' => 'mysql']);
    DB::setDefaultConnection('mysql');
    DB::connection('gap1112_root')->statement("DROP DATABASE IF EXISTS `{$database}`");
}

printf("\n%d checks, %d failures\n", $checks, $failures);

exit($failures === 0 ? 0 : 1);
