#!/usr/bin/env php
<?php

/**
 * `ORD-008` — THE PROMOTED MIGRATION, VERIFIED ON A REAL MariaDB/MySQL SERVER AGAINST EACH OF THE
 * OWNER'S FIVE CONDITIONS.
 * =================================================================================================
 *
 * THE DECISION THIS ANSWERS, verbatim (owner, 2026-11-30):
 *
 *     ORD-008 migration: Authorize migration promotion into the normal development and test
 *     migration sequence. Verify fresh installation, upgrade compatibility, rollback safety,
 *     existing order integrity and backward API compatibility on real MySQL/MariaDB.
 *     Production migration execution is NOT authorized.
 *
 * **PRODUCTION MIGRATION EXECUTION IS NOT AUTHORISED AND THIS SCRIPT PERFORMS NONE.** It creates
 * its own throwaway databases, uses only those, and drops every one of them before it exits. It
 * never reads, copies or restores a production dump, and it refuses a database prefix whose name
 * does not say it is throwaway.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A SCRIPT AND NOT A TEST
 * -------------------------------------------------------------------------------------------------
 *
 * The suite runs on SQLite `:memory:` (`phpunit.xml`), where type affinity makes `varchar(32)` a
 * suggestion — CLAUDE.md records that as how P01-SEC-13 survived — and `tests/Support/
 * TestDatabaseGuard.php` correctly ABORTS any PHPUnit run pointed at MySQL, because
 * `RefreshDatabase` would `migrate:fresh` the target database. Every question below is about the
 * PRODUCTION DRIVER: what `SHOW CREATE TABLE` really says, whether a unique key really refuses a
 * duplicate, what `migrate:rollback` really leaves behind, and whether a `double`-typed money column
 * survives a migration byte-for-byte. A conditionally-skipped test would also break the declared
 * outcome set in `.github/known-test-outcomes.json`.
 *
 * `tests/Unit/Database/Ord008MigrationPromotionTest` holds the half the suite CAN assert, driving
 * the same migration file's `up()` and `down()` on SQLite.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIVE CONDITIONS, EACH ITS OWN SECTION, EACH NAMED IN THE OUTPUT
 * -------------------------------------------------------------------------------------------------
 *
 *   A. **FRESH INSTALLATION** — a brand-new database takes `php artisan migrate` from zero, and the
 *      table's structure is read back from `SHOW CREATE TABLE` and compared against
 *      `App\Support\Database\OrderFulfilmentStageSchema::MEASURED`. **Read back from the server, not
 *      from the migration**: CLAUDE.md's first schema rule is that the migrations are not the
 *      schema and a migration's WORDING is not its column. The unique key is then tested by
 *      EXECUTION — a duplicate `(store_id, order_id)` must be refused by the engine and the same
 *      `order_id` under a DIFFERENT store must be accepted, which is the difference between the key
 *      this table needs and a key over `order_id` alone.
 *
 *   B. **UPGRADE COMPATIBILITY** — a database that already holds orders, wallets, wallet
 *      transactions and order financials, at the PRE-ORD-008 schema, takes this migration. Three
 *      things are then asserted: it reports DONE, every OTHER table's `SHOW CREATE TABLE` is
 *      byte-identical, and the table count moved by exactly one. The migration is then un-recorded
 *      and run AGAIN, because `down()` is a no-op and a rollback therefore leaves the table in
 *      place — so "a re-run is a true no-op" is not a nicety here, it is the path a real operator
 *      takes.
 *
 *   C. **ROLLBACK SAFETY** — `php artisan migrate:rollback` is run for real and what it does and
 *      does not do is MEASURED: the table survives, every stage row survives, and the migration is
 *      un-recorded so the next `migrate` re-applies it. Two GATE F drafts dropped a column *because*
 *      it existed and a rollback destroyed 45 real `cost_price` values; the rows here are a
 *      merchant's own record of which parcels were picked and packed, and nothing reconstructs them,
 *      so a reversible-looking `down()` would be a loaded gun. The rollback is set up to be
 *      unambiguous: the migration is put in a BATCH OF ITS OWN first, so `migrate:rollback` cannot
 *      revert a neighbour instead — which is exactly what `--step=1` did to
 *      verify-theme-order-theme-id-migration, reverting a migration ten later and reporting three
 *      FAILs about the wrong file.
 *
 *   D. **EXISTING ORDER INTEGRITY** — the raw rows of `orders`, `store_order_financials`,
 *      `store_wallets` and `store_wallet_transactions` are compared byte-for-byte across the
 *      migration, and again across a recorded fulfilment stage. **Read through PDO and never through
 *      Eloquent**, because `Order` is `Cachable` and CLAUDE.md records three measured false readings
 *      where a cached row answered for the table.
 *
 *   E. **BACKWARD API COMPATIBILITY** — `/api/admin/vieworder`, the endpoint the shipped Flutter
 *      admin app reaches, is driven with a real Sanctum token on this MySQL database at four points:
 *      with the table ABSENT (production's state), with it PRESENT, with a stage RECORDED, and after
 *      a full rollback-and-re-migrate cycle. The first two payloads must be byte-identical — that is
 *      the claim *"the migration's presence changes nothing"* — and the rest may differ only in the
 *      four keys `ORD-008` declares.
 *
 *      **THIS IS NOT A REWRITE OF WHAT ALREADY EXISTS.** `Tests\Contract\
 *      Ord008StagedOrderIsUnchangedForOldClientsContractTest` asserts the staged-versus-unstaged
 *      payload and `tests/Support/Security/bin/show-ord008-staged-order-payload.php` prints it; both
 *      run on SQLite with the table ALWAYS PRESENT. Neither can ask the question promotion actually
 *      raises — *does the table's PRESENCE move a byte?* — because neither can be run with the table
 *      absent, and neither runs on the production driver where `strict => false` coerces a write
 *      that SQLite refuses. That gap is what this section closes.
 *
 * -------------------------------------------------------------------------------------------------
 * THE NEGATIVE CONTROL — SECTION N, AND WITHOUT IT THIS SCRIPT MEASURES ITSELF
 * -------------------------------------------------------------------------------------------------
 *
 * Every check above would also pass against the PRE-PROMOTION migration, because promotion changed
 * no column: `up()` opened with a blind `if (Schema::hasTable(...)) return;` and now opens with
 * `OrderFulfilmentStageSchema::assertCompatible()`. So section N isolates exactly that one line and
 * shows the two revisions behaving DIFFERENTLY on the same corrupted database:
 *
 *   - the PROMOTED file must exit non-zero, record nothing, and change nothing;
 *   - the PRE-PROMOTION file must exit **0** and be **recorded as Ran** over the corruption — the
 *     wrong schema made permanent and invisible, which is the defect promotion closes.
 *
 * The pre-promotion revision is produced HERE, by reading the live migration and removing its single
 * `assertCompatible()` call, and the removal is asserted to have changed the source exactly once so
 * the control cannot go vacuous. That is deliberate rather than convenient: `git show <sha>^:<path>`
 * holds the same bytes, but a script that depends on a commit being findable stops measuring the day
 * somebody squashes, and a control that silently stops measuring is worse than none.
 *
 * Four corruptions, each one this workstream has really produced or really risks:
 *   N1  a `notes` column — the first draft had one, nothing read it, the header records its removal;
 *   N2  no unique key at all — `OrderFulfilment::record()`'s `upsert()` then has no conflict target
 *       and MySQL writes a SECOND stage row for the same order;
 *   N3  the unique key over `order_id` ALONE — store A recording a stage would block store B's order
 *       of the same id, which is a cross-tenant denial rather than a cosmetic difference;
 *   N4  `stage` widened and made nullable — a hand edit; a NULL stage would be a third spelling of
 *       "nothing recorded" beside an absent row and `not_started`.
 *
 * -------------------------------------------------------------------------------------------------
 * PRECONDITIONS, STATED RATHER THAN ASSUMED — each is checked and named
 * -------------------------------------------------------------------------------------------------
 *
 *   - a reachable MariaDB/MySQL server and an account that may CREATE and DROP DATABASE;
 *   - this repository's `vendor/` installed, and `.env.testing` present (the application is booted
 *     in the TESTING environment and then repointed at a throwaway database);
 *   - a database prefix containing `verify`.
 *
 * Usage:
 *   php tests/Support/Security/bin/verify-ord008-migration-on-mysql.php \
 *       [--socket=/var/run/mysqld/mysqld.sock | --host=127.0.0.1 --port=3306] \
 *       [--user=root] [--pass=] [--prefix=ord008_verify_]
 *
 * Exit status: 0 = every check passed · 1 = a check failed · 2 = a precondition was not met.
 */

// ------------------------------------------------------------------ arguments

$opt = [
    'host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => '',
    'socket' => null, 'prefix' => null,
];

foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $a, $m) && array_key_exists($m[1], $opt)) {
        $opt[$m[1]] = $m[2];
    } elseif ($a === '--help' || $a === '-h') {
        fwrite(STDERR, 'usage: php ' . basename(__FILE__)
            . " [--socket=|--host= --port=] [--user=] [--pass=] [--prefix=]\n");
        exit(2);
    }
}

$root = dirname(__DIR__, 4);

if (! is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "PRECONDITION NOT MET: vendor/ is not installed. Run `composer install` first.\n");
    exit(2);
}

if (! is_file($root . '/.env.testing')) {
    fwrite(STDERR, "PRECONDITION NOT MET: .env.testing is absent, so the application cannot be booted safely.\n");
    exit(2);
}

$prefix = ($opt['prefix'] ?? null) !== null && $opt['prefix'] !== ''
    ? rtrim($opt['prefix'], '_') . '_'
    : 'ord008_verify_';

/*
 * THE SAFETY REFUSAL, and it is first because everything after it creates and drops databases. Every
 * script in this directory refuses a database name that does not say it is throwaway; this one keys
 * on the PREFIX, because it derives several names from it.
 */
if (! preg_match('/verify/i', $prefix)) {
    fwrite(STDERR, "PRECONDITION NOT MET: refusing a database prefix that does not contain 'verify': {$prefix}\n");
    fwrite(STDERR, "This script CREATES AND DROPS the databases it names. Never point it at a real one.\n");
    exit(2);
}

require $root . '/vendor/autoload.php';

use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\OrderFulfilment;
use App\Support\Database\GateFSchemaGuard as Guard;
use App\Support\Database\OrderFulfilmentStageSchema as Measured;
use App\Support\Orders\FulfilmentStage;
use App\Support\Orders\FulfilmentStateMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$dsnFor = static function (?string $db) use ($opt): string {
    $tail = $db !== null ? ";dbname={$db}" : '';

    return $opt['socket'] !== null && $opt['socket'] !== ''
        ? "mysql:unix_socket={$opt['socket']}{$tail};charset=utf8mb4"
        : "mysql:host={$opt['host']};port={$opt['port']}{$tail};charset=utf8mb4";
};

try {
    $server = new PDO($dsnFor(null), $opt['user'], $opt['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: cannot reach the server -- {$e->getMessage()}\n");
    fwrite(STDERR, "Start one, or pass --socket=/var/run/mysqld/mysqld.sock.\n");
    exit(2);
}

$version = (string) $server->query('SELECT VERSION()')->fetchColumn();

// ------------------------------------------------------------------ the application

/*
 * BOOTED IN THE TESTING ENVIRONMENT AND THEN REPOINTED. `.env.testing` is sqlite `:memory:`, so the
 * boot cannot reach any real database; a dedicated `ord008_target` connection is then installed and
 * made the default, and only throwaway database names are ever written into it.
 */
$app = require $root . '/bootstrap/app.php';

putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = 'testing';
$_SERVER['APP_ENV'] = 'testing';

$app->loadEnvironmentFrom('.env.testing');
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

config([
    'cache.default' => 'array',
    'session.driver' => 'array',
    'queue.default' => 'sync',
    'database.connections.ord008_target' => [
        'driver' => 'mysql',
        'host' => $opt['host'],
        'port' => $opt['port'],
        'unix_socket' => (string) ($opt['socket'] ?? ''),
        'database' => null,
        'username' => $opt['user'],
        'password' => $opt['pass'],
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
        'prefix_indexes' => true,
        'strict' => false,              // production's setting (config/database.php)
        'engine' => null,
    ],
]);

$pointAt = static function (string $database): void {
    config(['database.connections.ord008_target.database' => $database]);
    DB::purge('ord008_target');
    config(['database.default' => 'ord008_target']);
    DB::setDefaultConnection('ord008_target');
};

// ------------------------------------------------------------------ reporting

$checks = 0;
$fail = 0;

$say = static fn (string $s = '') => print($s . "\n");
$ok = static function (string $s) use (&$checks) {
    $checks++;
    print("  [PASS] {$s}\n");
};
$bad = static function (string $s, string $detail = '') use (&$checks, &$fail) {
    $checks++;
    $fail++;
    print("  [FAIL] {$s}\n");
    if ($detail !== '') {
        print(preg_replace('/^/m', '         ', rtrim($detail)) . "\n");
    }
};

/*
 * THE CHECK COUNT IS DECLARED AND ASSERTED. Booting Laravel installs `HandleExceptions` and with it
 * a `set_exception_handler`, so an uncaught throwable is RENDERED and the process still exits 0 --
 * the runner's own docblock records a script that died at step 4 and reported PASS. A declared total
 * turns an aborted section into a named shortfall instead of a quieter pass.
 */
const EXPECTED_CHECKS = 53;

// ------------------------------------------------------------------ helpers

$created = [];

$makeDb = function (string $suffix) use ($server, $prefix, &$created, $dsnFor, $opt): PDO {
    $name = $prefix . getmypid() . '_' . $suffix;
    $server->exec("DROP DATABASE IF EXISTS `{$name}`");
    $server->exec("CREATE DATABASE `{$name}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created[] = $name;

    return new PDO($dsnFor($name), $opt['user'], $opt['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
};

$nameOf = static fn (string $suffix): string => $prefix . getmypid() . '_' . $suffix;

$artisan = function (string $db, string $command) use ($root, $opt): array {
    $env = [
        'APP_ENV=testing',
        'DB_CONNECTION=mysql',
        'DB_DATABASE=' . $db,
        'DB_USERNAME=' . $opt['user'],
        'DB_PASSWORD=' . $opt['pass'],
        'CACHE_STORE=array',
        'SESSION_DRIVER=array',
    ];
    $env[] = $opt['socket'] !== null && $opt['socket'] !== ''
        ? 'DB_SOCKET=' . $opt['socket']
        : 'DB_HOST=' . $opt['host'];
    if ($opt['socket'] === null || $opt['socket'] === '') {
        $env[] = 'DB_PORT=' . $opt['port'];
    }

    /*
     * `env` is required, not decoration -- the GATE F script's own note: a shell treats a QUOTED
     * `VAR=value` as a command NAME, so the whole thing exits 127 "not found" and reads as a
     * migration failure that never happened.
     */
    $cmd = 'cd ' . escapeshellarg($root) . ' && env ' . implode(' ', array_map('escapeshellarg', $env))
        . ' php artisan ' . $command . ' 2>&1';
    exec($cmd, $out, $code);

    return [$code, implode("\n", $out)];
};

/** Every table's `SHOW CREATE TABLE`, minus the AUTO_INCREMENT counter (a row count, not structure). */
$structures = static function (PDO $pdo): array {
    $out = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $row = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_ASSOC);
        $out[$table] = preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $row['Create Table']);
    }

    return $out;
};

/** Raw rows, through PDO. NEVER Eloquent: `Order` is `Cachable`. */
$rawRows = static function (PDO $pdo, array $tables): array {
    $out = [];
    foreach ($tables as $table) {
        $out[$table] = $pdo->query("SELECT * FROM `{$table}` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    }

    return $out;
};

$MIGRATION = '2026_11_29_000100_create_order_fulfilment_stages_table';
$MIGRATION_PATH = $root . '/database/migrations/' . $MIGRATION . '.php';
$TABLE = Measured::TABLE;
$MONEY_TABLES = ['orders', 'store_order_financials', 'store_wallets', 'store_wallet_transactions'];

/** The four keys `ORD-008` adds, written out so an UNDECLARED fifth one fails rather than passes. */
$ADDED_KEYS = ['fulfilment_stage', 'fulfilment_stage_label', 'fulfilment_picked_at', 'fulfilment_packed_at'];

$temporary = [];

$say('ORD-008 -- MIGRATION PROMOTION VERIFIED ON A REAL SERVER');
$say('=========================================================');
$say('server:     ' . $version);
$say('measured:   MariaDB 10.11.14, App\Support\Database\OrderFulfilmentStageSchema::MEASURED');
$say('databases:  ' . $prefix . getmypid() . '_* (created and dropped by this script)');
$say('authority:  owner decision 2026-11-30. PRODUCTION MIGRATION EXECUTION IS NOT AUTHORISED');
$say('            and none is performed here.');
$say();

try {
    // ===================================================================== premise
    $say('PREMISE -- the recorded structure and the token substitution');
    $say('------------------------------------------------------------');

    Measured::render('utf8mb4', 'utf8mb4_unicode_ci') === Measured::MEASURED
        ? $ok('the charset/collation template, filled with the defaults, IS the verbatim measurement')
        : $bad('the template no longer reproduces the measurement', Measured::render('utf8mb4', 'utf8mb4_unicode_ci'));

    $source = (string) file_get_contents($MIGRATION_PATH);

    /*
     * COMMENTS ARE BLANKED BEFORE COUNTING, and this script got it wrong on its first run exactly as
     * CLAUDE.md predicts: the migration's own docblock carries `{@see
     * OrderFulfilmentStageSchema::assertCompatible()}` to tell a reader where the guard lives, so a
     * raw `substr_count` found TWO and reported that the migration does not call the guard once --
     * a census satisfied, or here broken, by prose about the thing it measures. The lexer does the
     * separating rather than a regex.
     */
    $codeOnly = static function (string $php): string {
        $out = '';
        foreach (token_get_all($php) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $out .= str_repeat("\n", substr_count($token[1], "\n"));

                continue;
            }
            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    };

    substr_count($codeOnly($source), 'OrderFulfilmentStageSchema::assertCompatible()') === 1
        ? $ok('the migration calls the structural guard exactly once (comments blanked first)')
        : $bad('the migration does not call OrderFulfilmentStageSchema::assertCompatible() exactly once');

    $say();

    // ===================================================================== A
    $say('A. FRESH INSTALLATION -- a brand-new database takes migrate from zero');
    $say('---------------------------------------------------------------------');

    $fresh = $makeDb('fresh');
    [$code, $out] = $artisan($nameOf('fresh'), 'migrate --force --no-interaction');

    if ($code !== 0) {
        $bad('migrate from zero exited ' . $code, substr($out, -2000));
    } else {
        $ok('migrate from zero exited 0');

        $recorded = (bool) $fresh->query(
            'SELECT COUNT(*) FROM migrations WHERE migration = ' . $fresh->quote($MIGRATION)
        )->fetchColumn();
        $recorded
            ? $ok("A: `{$MIGRATION}` is recorded in the migrations table")
            : $bad("A: `{$MIGRATION}` is NOT recorded, so `migrate` never ran it");

        $live = (string) $fresh->query("SHOW CREATE TABLE `{$TABLE}`")->fetch(PDO::FETCH_ASSOC)['Create Table'];
        $liveNoCounter = preg_replace('/ AUTO_INCREMENT=\d+/', '', $live);

        /* READ BACK FROM THE SERVER, textually, against the verbatim measurement. */
        $liveNoCounter === Measured::MEASURED
            ? $ok("A: `{$TABLE}`'s SHOW CREATE TABLE is byte-identical to the recorded measurement")
            : $bad("A: `{$TABLE}`'s structure differs from the recorded measurement", "live:\n{$liveNoCounter}\n\nmeasured:\n" . Measured::MEASURED);

        /* And through the guard, which is the comparison a future `migrate` will make. */
        $pointAt($nameOf('fresh'));
        $differences = Measured::differences();
        $differences === []
            ? $ok('A: the structural guard finds no disagreement on a fresh database')
            : $bad('A: the guard disagrees with a database this repository just built', implode("\n", $differences));

        OrderFulfilment::available()
            ? $ok('A: OrderFulfilment::available() answers true where the table exists')
            : $bad('A: OrderFulfilment::available() answers false on a database that HAS the table');

        /*
         * THE UNIQUE KEY BY EXECUTION, BOTH DIRECTIONS. A key over `order_id` alone would pass the
         * first probe and fail the second, and that difference is a cross-tenant denial: store A
         * recording a stage would block store B's order of the same id.
         */
        $insert = static function (PDO $pdo, int $store, int $order) use ($TABLE): void {
            $pdo->prepare(
                "INSERT INTO `{$TABLE}` (store_id, order_id, stage, created_at, updated_at)
                 VALUES (?, ?, 'picked', '2026-11-30 10:00:00', '2026-11-30 10:00:00')"
            )->execute([$store, $order]);
        };

        $insert($fresh, 41, 900);

        try {
            $insert($fresh, 41, 900);
            $bad('A: the engine ACCEPTED a second stage row for the same (store_id, order_id)');
        } catch (PDOException $refused) {
            str_contains(strtolower($refused->getMessage()), 'duplicate')
                ? $ok('A: the engine refuses a second stage row for the same (store_id, order_id)')
                : $bad('A: the duplicate was refused for an unexpected reason', $refused->getMessage());
        }

        try {
            $insert($fresh, 42, 900);
            $ok('A: a DIFFERENT store may record order id 900 -- the key is not over order_id alone');
        } catch (PDOException $wrong) {
            $bad('A: another store was BLOCKED from recording the same order id', $wrong->getMessage());
        }

        $fresh->exec("DELETE FROM `{$TABLE}`");
    }

    $say();

    // ===================================================================== B / D / E setup
    $say('B/D/E SETUP -- a database that already holds orders, wallets and financials');
    $say('---------------------------------------------------------------------------');

    $upgrade = $makeDb('upgrade');
    [$code, $out] = $artisan($nameOf('upgrade'), 'migrate --force --no-interaction');

    if ($code !== 0) {
        $bad('could not build the upgrade baseline (migrate exited ' . $code . ')', substr($out, -1500));
        throw new RuntimeException('the upgrade baseline could not be built; sections B, C, D and E cannot run');
    }

    $ok('the upgrade baseline migrated from zero');

    $pointAt($nameOf('upgrade'));

    /* The fixture, through Eloquent, exactly as show-ord008-staged-order-payload.php builds it. */
    $merchant = new User();
    $merchant->forceFill([
        'name' => 'ORD-008 verify merchant',
        'email' => 'ord008-verify@example.invalid',
        'type' => 'admin',
        'password' => bcrypt('not-a-real-password'),
        'created_by' => null,
    ]);
    $merchant->save();

    $store = Store::create([
        'name' => 'ORD-008 verify store',
        'email' => 'ord008-verify-store@example.invalid',
        'theme_id' => 'stylique',
        'slug' => 'ord008-verify-store',
        'created_by' => $merchant->id,
        'is_active' => 1,
    ]);

    $merchant->current_store = $store->id;
    $merchant->save();

    DB::table('roles')->insert([
        'id' => 90, 'name' => 'admin', 'display_name' => 'admin', 'guard_name' => 'web',
        'store_id' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('permissions')->insert([
        'id' => 90, 'name' => 'Manage Order', 'display_name' => 'Manage Order',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('permission_role')->insert(['permission_id' => 90, 'role_id' => 90]);
    DB::table('role_user')->insert(['role_id' => 90, 'user_id' => $merchant->id, 'user_type' => User::class]);

    $product = Product::forceCreate([
        'name' => 'Desk lamp', 'slug' => 'desk-lamp-ord008-verify',
        'product_stock' => 10, 'track_stock' => 1, 'variant_product' => 0,
        'price' => 100, 'sale_price' => 100, 'stock_status' => 'in_stock',
        'status' => 1, 'store_id' => $store->id, 'created_by' => $merchant->id,
    ]);

    $order = Order::create([
        'product_order_id' => 'ORD-VERIFY-008',
        'order_date' => '2026-11-28 12:00:00',
        'customer_id' => 0,
        'is_guest' => 1,
        'product_json' => json_encode([[
            'product_id' => $product->id, 'name' => $product->name,
            'quantity' => 1, 'price' => 100, 'variant_id' => 0,
        ]]),
        'product_id' => (string) $product->id,
        'product_price' => 100, 'coupon_price' => 0, 'delivery_price' => 0,
        'tax_price' => 0, 'final_price' => 100,
        'payment_type' => 'cod', 'payment_status' => 'paid',
        'delivered_status' => FulfilmentStateMachine::STATE_CONFIRMED,
        'store_id' => $store->id, 'created_by' => $merchant->id,
    ]);

    /*
     * MONEY ROWS WITH DECIMALS THAT WOULD BETRAY A ROUNDING CHANGE, the GATE F script's own tactic.
     * `delivered_status` and `product_json` are the two columns the whole ORD-008 compatibility
     * argument rests on, so both are in the snapshot below.
     */
    /*
     * THE WALLET IS FOUND, NOT INSERTED, and the first run of this script said why: creating a
     * `Store` PROVISIONS a wallet, so a hand-written insert hit
     * `uq_store_wallet_store_id` -- "Duplicate entry '1'". `verify-store-wallet-provisioning-on-mysql`
     * is that behaviour's own evidence. Reading the provisioned row keeps this fixture honest about
     * what the product does rather than fighting it.
     */
    $walletId = (int) DB::table('store_wallets')->where('store_id', $store->id)->value('id');

    if ($walletId > 0) {
        DB::table('store_wallets')->where('id', $walletId)->update([
            'currency_code' => 'USD',
            'available_balance' => '1234.56', 'pending_balance' => '78.90',
            'withdrawal_pending_balance' => '12.34', 'total_income' => '9876.54',
            'total_withdrawn' => '321.00',
            'updated_at' => '2026-11-28 12:00:00',
        ]);
        $ok('the store provisioned its own wallet (id ' . $walletId . '); its balances were set '
            . 'to values a rounding change would betray');
    } else {
        $walletId = 901;
        DB::table('store_wallets')->insert([
            'id' => $walletId, 'store_id' => $store->id, 'currency_code' => 'USD',
            'available_balance' => '1234.56', 'pending_balance' => '78.90',
            'withdrawal_pending_balance' => '12.34', 'total_income' => '9876.54',
            'total_withdrawn' => '321.00',
            'created_at' => '2026-11-28 12:00:00', 'updated_at' => '2026-11-28 12:00:00',
        ]);
        $ok('no wallet was provisioned, so one was inserted (id ' . $walletId . ')');
    }

    DB::table('store_wallet_transactions')->insert([
        'id' => 901, 'store_id' => $store->id, 'wallet_id' => $walletId, 'currency_code' => 'USD',
        'type' => 'order_income', 'direction' => 'credit', 'amount' => '100.07',
        'balance_before' => '1134.49', 'balance_after' => '1234.56', 'status' => 'completed',
        'created_at' => '2026-11-28 12:00:00', 'updated_at' => '2026-11-28 12:00:00',
    ]);

    /*
     * SAME AGAIN FOR THE ORDER'S FINANCIAL ROW: placing an order WRITES one, and
     * `uq_store_order_financial_order` makes "one financial row per order" a real guarantee -- which
     * the GATE F guard's own message calls an INTEGRITY GUARANTEE rather than an optimisation. So
     * the row is found and its decimals set, not inserted.
     */
    $financialId = (int) DB::table('store_order_financials')->where('order_id', $order->id)->value('id');

    $financialValues = [
        'currency_code' => 'USD', 'product_amount' => '100.07', 'customer_total' => '100.07',
        'product_cost' => '40.03', 'gross_profit' => '60.04', 'payment_status' => 'paid',
        'paid_amount' => '100.07', 'updated_at' => '2026-11-28 12:00:00',
    ];

    if ($financialId > 0) {
        DB::table('store_order_financials')->where('id', $financialId)->update($financialValues);
        $ok('the order wrote its own store_order_financials row (id ' . $financialId . '); its '
            . 'decimals were set to values a rounding change would betray');
    } else {
        DB::table('store_order_financials')->insert($financialValues + [
            'id' => 901, 'store_id' => $store->id, 'wallet_id' => $walletId,
            'order_id' => $order->id, 'created_at' => '2026-11-28 12:00:00',
        ]);
        $ok('no financial row was written for the order, so one was inserted');
    }

    $ok('seeded one order with product_json and delivered_status, plus a wallet, a ledger row and an order financial');

    /* THE PRE-ORD-008 SHAPE: drop the table and un-record the migration. */
    $upgrade->exec("DROP TABLE IF EXISTS `{$TABLE}`");
    $upgrade->exec('DELETE FROM migrations WHERE migration = ' . $upgrade->quote($MIGRATION));

    $structuresBefore = $structures($upgrade);
    $rowsBefore = $rawRows($upgrade, $MONEY_TABLES);

    ! array_key_exists($TABLE, $structuresBefore)
        ? $ok("the baseline is the PRE-ORD-008 shape: `{$TABLE}` is absent and un-recorded")
        : $bad("the baseline still has `{$TABLE}`, so section B would measure nothing");

    $say();

    // ===================================================================== E1 (table absent)
    $say('E. BACKWARD API COMPATIBILITY -- /api/admin/vieworder, the endpoint the Flutter app reaches');
    $say('-------------------------------------------------------------------------------------------');

    $token = $merchant->createToken('ord008-verify')->plainTextToken;
    $uri = '/api/admin/vieworder?store_id=' . $store->id . '&order_id=' . $order->id;

    $payload = function (string $what) use ($app, $token, $uri, $say, $bad): ?array {
        /*
         * THE MODEL CACHE IS FLUSHED FIRST, and that is not hygiene -- it is what keeps the
         * comparison from being vacuous. `Order` is `Cachable` and this process runs with
         * CACHE_STORE=array, so without this every later payload would be rebuilt from the FIRST
         * read's cached row and "nothing moved" would hold whatever the database said.
         */
        (new Order())->flushCache();

        $request = Illuminate\Http\Request::create($uri, 'GET');
        $request->headers->set('Authorization', 'Bearer ' . $token);
        $request->headers->set('Accept', 'application/json');

        $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
        $body = json_decode((string) $response->getContent(), true);

        /*
         * THE PREMISE, AND IT IS NOT DECORATION: `ApiResponser::error()` answers HTTP **200** with
         * `{status: 0}`, so a refusal is indistinguishable from success by status code -- and every
         * "nothing changed" comparison below would hold between two identical error payloads.
         */
        if ((int) ($body['status'] ?? 0) !== 1 || ! is_array($body['data'] ?? null)) {
            $bad("E: the endpoint refused ({$what})", (string) json_encode($body));

            return null;
        }

        return (array) $body['data'];
    };

    $absent = OrderFulfilment::available();
    $absent === false
        ? $ok('E: with the table absent, OrderFulfilment::available() answers false -- production\'s state')
        : $bad('E: OrderFulfilment::available() answers true although the table was dropped');

    $p0 = $payload('table ABSENT');

    if ($p0 !== null) {
        $ok('E: the endpoint answers for an order while the table is absent');
        $say(sprintf(
            '         order_status=%s order_status_text=%s order_status_key=%s',
            var_export($p0['order_status'] ?? null, true),
            var_export($p0['order_status_text'] ?? null, true),
            var_export($p0['order_status_key'] ?? null, true)
        ));
        $say(sprintf(
            '         fulfilment_stage=%s picked_at=%s packed_at=%s',
            var_export($p0['fulfilment_stage'] ?? null, true),
            var_export($p0['fulfilment_picked_at'] ?? null, true),
            var_export($p0['fulfilment_packed_at'] ?? null, true)
        ));
    }

    $say();

    // ===================================================================== B
    $say('B. UPGRADE COMPATIBILITY -- the migration against a database that already holds orders');
    $say('--------------------------------------------------------------------------------------');

    [$code, $out] = $artisan($nameOf('upgrade'), 'migrate --force --no-interaction');

    if ($code !== 0) {
        $bad('B: migrate against the populated pre-ORD-008 database exited ' . $code, substr($out, -2000));
    } else {
        $ok('B: migrate against a populated pre-ORD-008 database exited 0');

        substr_count($out, 'DONE') === 1 && str_contains($out, $MIGRATION)
            ? $ok('B: exactly one migration ran, and it was this one')
            : $bad('B: more than this migration ran, so the comparison below is not about it', $out);
    }

    $structuresAfter = $structures($upgrade);

    $changed = [];
    foreach ($structuresBefore as $table => $ddl) {
        if (($structuresAfter[$table] ?? null) !== $ddl) {
            $changed[] = $table;
        }
    }
    $changed === []
        ? $ok('B: not one of the ' . count($structuresBefore) . ' pre-existing table structures changed')
        : $bad('B: these pre-existing structures CHANGED: ' . implode(', ', $changed));

    $appeared = array_values(array_diff(array_keys($structuresAfter), array_keys($structuresBefore)));
    $appeared === [$TABLE]
        ? $ok("B: exactly one table appeared, and it is `{$TABLE}`")
        : $bad('B: the tables that appeared were ' . (implode(', ', $appeared) ?: 'none'));

    if (isset($structuresAfter[$TABLE])) {
        $structuresAfter[$TABLE] === Measured::MEASURED
            ? $ok('B: the upgraded table is byte-identical to the recorded measurement')
            : $bad('B: the upgraded table differs from the measurement', $structuresAfter[$TABLE]);
    }

    $say();

    // ===================================================================== D
    $say('D. EXISTING ORDER INTEGRITY -- raw rows, read through PDO because `Order` is Cachable');
    $say('-------------------------------------------------------------------------------------');

    $rowsAfter = $rawRows($upgrade, $MONEY_TABLES);

    $lost = [];
    foreach ($MONEY_TABLES as $table) {
        if (($rowsAfter[$table] ?? null) !== $rowsBefore[$table]) {
            $lost[] = $table;
        }
    }
    $lost === []
        ? $ok('D: every row of orders, store_order_financials, store_wallets and '
            . 'store_wallet_transactions survived the migration byte-for-byte')
        : $bad('D: rows were LOST OR ALTERED in: ' . implode(', ', $lost), (string) json_encode([
            'before' => array_intersect_key($rowsBefore, array_flip($lost)),
            'after' => array_intersect_key($rowsAfter, array_flip($lost)),
        ], JSON_PRETTY_PRINT));

    $orderBefore = $rowsBefore['orders'][0] ?? [];
    $orderAfter = $rowsAfter['orders'][0] ?? [];

    ($orderAfter['product_json'] ?? null) === ($orderBefore['product_json'] ?? '?')
        ? $ok('D: orders.product_json is byte-identical')
        : $bad('D: orders.product_json MOVED');

    ($orderAfter['delivered_status'] ?? null) === ($orderBefore['delivered_status'] ?? '?')
        ? $ok('D: orders.delivered_status is unchanged (' . var_export($orderAfter['delivered_status'] ?? null, true) . ')')
        : $bad('D: orders.delivered_status MOVED');

    $say();

    // ===================================================================== E2 / E3
    $say('E (continued). the payload with the table PRESENT, and with a stage RECORDED');
    $say('----------------------------------------------------------------------------');

    OrderFulfilment::available()
        ? $ok('E: the table is now installed, so the workflow is reachable')
        : $bad('E: the table was migrated but OrderFulfilment::available() still answers false');

    $p1 = $payload('table PRESENT, nothing recorded');

    if ($p0 !== null && $p1 !== null) {
        /* THE CENTRAL CLAIM: the migration's PRESENCE moves not one byte of the payload. */
        $moved = [];
        foreach (array_keys($p0 + $p1) as $key) {
            if (($p0[$key] ?? null) !== ($p1[$key] ?? null)) {
                $moved[] = $key;
            }
        }
        $moved === []
            ? $ok('E: the payload is byte-identical with the table ABSENT and PRESENT -- every key, '
                . 'including the four ORD-008 declares')
            : $bad('E: the migration\'s presence moved these keys: ' . implode(', ', $moved), (string) json_encode(
                array_map(fn ($k) => ['absent' => $p0[$k] ?? null, 'present' => $p1[$k] ?? null], array_combine($moved, $moved)),
                JSON_PRETTY_PRINT
            ));
    }

    $fulfilment = $app->make(OrderFulfilment::class);

    $fulfilment->record($store->id, $order->id, FulfilmentStage::PICKED, $merchant->id)
        ? $ok('E: a PICKED stage was recorded on MySQL')
        : $bad('E: the PICKED stage could not be recorded');

    $fulfilment->record($store->id, $order->id, FulfilmentStage::PACKED, $merchant->id)
        ? $ok('E: a PACKED stage was recorded on MySQL')
        : $bad('E: the PACKED stage could not be recorded');

    $stageRows = (int) $upgrade->query("SELECT COUNT(*) FROM `{$TABLE}`")->fetchColumn();
    $stageRows === 1
        ? $ok('E: picked then packed left ONE row -- the unique key is the upsert\'s conflict target')
        : $bad('E: picked then packed left ' . $stageRows . ' rows');

    $p2 = $payload('a PACKED stage recorded');

    if ($p1 !== null && $p2 !== null) {
        $moved = [];
        foreach (array_keys($p1 + $p2) as $key) {
            if (in_array($key, $ADDED_KEYS, true)) {
                continue;
            }
            if (($p1[$key] ?? null) !== ($p2[$key] ?? null)) {
                $moved[] = $key;
            }
        }
        $moved === []
            ? $ok('E: recording a stage moved no key an existing consumer reads')
            : $bad('E: recording a stage moved these keys: ' . implode(', ', $moved));

        $p2['fulfilment_stage'] === FulfilmentStage::PACKED
            ? $ok('E: fulfilment_stage reports ' . FulfilmentStage::PACKED . ' on the wire')
            : $bad('E: fulfilment_stage reports ' . var_export($p2['fulfilment_stage'], true));

        (int) $p2['order_status'] === 4 && $p2['order_status_text'] === 'Comfirmed'
            ? $ok('E: a PACKED order still reports order_status=4 / "Comfirmed" -- the host\'s own '
                . 'misspelling, pinned elsewhere, and NOT a tenth status value')
            : $bad('E: the status fields moved for a packed order', (string) json_encode([
                'order_status' => $p2['order_status'] ?? null,
                'order_status_text' => $p2['order_status_text'] ?? null,
            ]));
    }

    /* D2: the strongest statement about `orders`, and the one the whole design rests on. */
    $orderNow = $rawRows($upgrade, ['orders'])['orders'];
    $orderNow === $rowsBefore['orders']
        ? $ok('D: recording picked and packed left the orders row byte-identical, timestamps included')
        : $bad('D: the orders row MOVED when a fulfilment stage was recorded', (string) json_encode([
            'before' => $rowsBefore['orders'], 'after' => $orderNow,
        ], JSON_PRETTY_PRINT));

    $say();

    // ===================================================================== B2
    $say('B (continued). the migration run AGAIN over the table it already built');
    $say('-----------------------------------------------------------------------');

    $upgrade->exec('DELETE FROM migrations WHERE migration = ' . $upgrade->quote($MIGRATION));
    [$code, $out] = $artisan($nameOf('upgrade'), 'migrate --force --no-interaction');

    if ($code !== 0) {
        $bad('B: re-running the migration over its own table exited ' . $code . ' -- the guard refused it', substr($out, -2000));
    } else {
        $ok('B: re-running the migration over its own table exited 0; the guard passed');
    }

    $structures($upgrade)[$TABLE] === Measured::MEASURED
        ? $ok('B: the re-run changed nothing structurally -- the intended no-op')
        : $bad('B: the re-run CHANGED the structure');

    (int) $upgrade->query("SELECT COUNT(*) FROM `{$TABLE}`")->fetchColumn() === 1
        ? $ok('B: the stage row survived the re-run')
        : $bad('B: the stage row did not survive the re-run');

    $say();

    // ===================================================================== C
    $say('C. ROLLBACK SAFETY -- migrate:rollback, run for real, and what it does NOT do');
    $say('-----------------------------------------------------------------------------');

    /*
     * THE BATCH IS MADE UNAMBIGUOUS FIRST. B's re-run above put this migration in a batch of its
     * own, so a plain `migrate:rollback` reverts exactly it. `--step=1` is what reverted a migration
     * ten later for verify-theme-order-theme-id-migration and produced three FAILs about the wrong
     * file; the runner records that, and this avoids it by construction rather than by hoping.
     */
    $batch = (int) $upgrade->query(
        'SELECT batch FROM migrations WHERE migration = ' . $upgrade->quote($MIGRATION)
    )->fetchColumn();
    $inBatch = (int) $upgrade->query("SELECT COUNT(*) FROM migrations WHERE batch = {$batch}")->fetchColumn();

    $inBatch === 1
        ? $ok("C: this migration is alone in batch {$batch}, so migrate:rollback reverts exactly it")
        : $bad("C: batch {$batch} holds {$inBatch} migrations, so a rollback would revert neighbours too");

    $stageBefore = $rawRows($upgrade, [$TABLE])[$TABLE];

    [$code, $out] = $artisan($nameOf('upgrade'), 'migrate:rollback --force --no-interaction');

    $code === 0
        ? $ok('C: migrate:rollback exited 0')
        : $bad('C: migrate:rollback exited ' . $code, substr($out, -1500));

    $stillThere = (bool) $upgrade->query(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
           AND table_name = ' . $upgrade->quote($TABLE)
    )->fetchColumn();

    $stillThere
        ? $ok("C: `{$TABLE}` was NOT dropped -- down() is the documented no-op, and the 45 destroyed "
            . '`cost_price` values are why')
        : $bad("C: `{$TABLE}` was DROPPED by migrate:rollback -- a merchant's picking record destroyed");

    if ($stillThere) {
        $rawRows($upgrade, [$TABLE])[$TABLE] === $stageBefore
            ? $ok('C: every stage row survived the rollback byte-for-byte')
            : $bad('C: the rollback altered or lost a stage row');
    }

    $unrecorded = ! (bool) $upgrade->query(
        'SELECT COUNT(*) FROM migrations WHERE migration = ' . $upgrade->quote($MIGRATION)
    )->fetchColumn();

    $unrecorded
        ? $ok('C: the migration IS un-recorded, so the next migrate re-applies it -- which is why '
            . 'up() has to be, and is, a verified no-op')
        : $bad('C: the migration is still recorded after a rollback');

    [$code, $out] = $artisan($nameOf('upgrade'), 'migrate --force --no-interaction');

    $code === 0
        ? $ok('C: migrate after the rollback exited 0 -- the full down/up cycle completes')
        : $bad('C: migrate after the rollback exited ' . $code, substr($out, -1500));

    $structures($upgrade)[$TABLE] === Measured::MEASURED
        ? $ok('C: the structure after the whole rollback-and-re-migrate cycle is the measurement')
        : $bad('C: the cycle changed the structure');

    $p3 = $payload('after a full rollback and re-migrate');

    if ($p2 !== null && $p3 !== null) {
        $p3 === $p2
            ? $ok('E: the payload after the whole rollback-and-re-migrate cycle is byte-identical')
            : $bad('E: the cycle moved the payload', (string) json_encode(
                array_keys(array_diff_assoc(
                    array_map(fn ($v) => is_scalar($v) ? $v : json_encode($v), $p3),
                    array_map(fn ($v) => is_scalar($v) ? $v : json_encode($v), $p2)
                ))
            ));
    }

    $say();

    // ===================================================================== N
    $say('N. NEGATIVE CONTROL -- the promoted file REFUSES what the pre-promotion file RECORDED');
    $say('-------------------------------------------------------------------------------------');

    /*
     * The two revisions, each alone in its own directory so `migrate --path` runs nothing else. The
     * pre-promotion one is THIS file with its single guard call removed, and the removal is asserted
     * rather than assumed -- a control that quietly stops controlling is worse than none.
     */
    $promotedDir = $root . '/storage/framework/testing/ord008-promoted-' . getmypid();
    $priorDir = $root . '/storage/framework/testing/ord008-pre-promotion-' . getmypid();
    $temporary = [$promotedDir, $priorDir];

    foreach ($temporary as $dir) {
        is_dir($dir) || mkdir($dir, 0777, true);
    }

    $stripped = str_replace("        OrderFulfilmentStageSchema::assertCompatible();\n", '', $source);

    if ($stripped === $source) {
        $bad('N: the guard call could not be removed, so the negative control would measure nothing');
    } else {
        $ok('N: the pre-promotion revision differs from the promoted one by exactly the guard call');

        file_put_contents($promotedDir . '/' . $MIGRATION . '.php', $source);
        file_put_contents($priorDir . '/' . $MIGRATION . '.php', $stripped);

        $corruptions = [
            'a `notes` column -- the first draft had one and nothing ever read it' =>
                "ALTER TABLE `{$TABLE}` ADD COLUMN `notes` text NULL",
            'no unique key at all -- the upsert then has no conflict target' =>
                "ALTER TABLE `{$TABLE}` DROP INDEX `order_fulfilment_stages_order_unique`",
            'the unique key over `order_id` ALONE -- a cross-tenant denial' =>
                "ALTER TABLE `{$TABLE}` DROP INDEX `order_fulfilment_stages_order_unique`, "
                . 'ADD UNIQUE KEY `order_fulfilment_stages_order_unique` (`order_id`)',
            '`stage` widened and made nullable -- a NULL stage is a third spelling of "nothing"' =>
                "ALTER TABLE `{$TABLE}` MODIFY `stage` varchar(255) NULL",
        ];

        $i = 0;
        foreach ($corruptions as $what => $sql) {
            $i++;
            $db = $nameOf('mut' . $i);
            $pdo = $makeDb('mut' . $i);

            /* Only this migration is needed: the table has NO foreign keys, so nothing else is. */
            [$c, $o] = $artisan($db, 'migrate --force --no-interaction --path=' . escapeshellarg($promotedDir) . ' --realpath');

            if ($c !== 0) {
                $bad("N{$i}: could not build the baseline for this corruption", substr($o, -800));

                continue;
            }

            $pdo->exec($sql);
            $pdo->exec('DELETE FROM migrations WHERE migration = ' . $pdo->quote($MIGRATION));

            $corrupted = $structures($pdo)[$TABLE];

            /* 1. The PROMOTED revision must refuse, record nothing, and change nothing. */
            [$c, $o] = $artisan($db, 'migrate --force --no-interaction --path=' . escapeshellarg($promotedDir) . ' --realpath');

            $recorded = (bool) $pdo->query(
                'SELECT COUNT(*) FROM migrations WHERE migration = ' . $pdo->quote($MIGRATION)
            )->fetchColumn();

            $refusedProperly = $c !== 0 && ! $recorded && $structures($pdo)[$TABLE] === $corrupted
                && str_contains($o, 'ORD-008 STOPPED');

            $refusedProperly
                ? $ok("N{$i}: PROMOTED -- refused (exit {$c}), not recorded, nothing altered: {$what}")
                : $bad("N{$i}: PROMOTED -- did not refuse {$what}", sprintf(
                    "exit=%d recorded=%s structure_changed=%s\n%s",
                    $c,
                    var_export($recorded, true),
                    var_export($structures($pdo)[$TABLE] !== $corrupted, true),
                    substr($o, -800)
                ));

            /* 2. The PRE-PROMOTION revision must ACCEPT it and be recorded as Ran. */
            [$c, $o] = $artisan($db, 'migrate --force --no-interaction --path=' . escapeshellarg($priorDir) . ' --realpath');

            $recorded = (bool) $pdo->query(
                'SELECT COUNT(*) FROM migrations WHERE migration = ' . $pdo->quote($MIGRATION)
            )->fetchColumn();

            $acceptedSilently = $c === 0 && $recorded && $structures($pdo)[$TABLE] === $corrupted;

            $acceptedSilently
                ? $ok("N{$i}: PRE-PROMOTION -- accepted it and RECORDED ITSELF AS RAN over the "
                    . 'corruption, which is the defect promotion closes')
                : $bad("N{$i}: PRE-PROMOTION -- behaved like the promoted file, so this control "
                    . 'proves nothing about the promotion', sprintf(
                        "exit=%d recorded=%s\n%s",
                        $c,
                        var_export($recorded, true),
                        substr($o, -800)
                    ));
        }
    }

    $say();
} catch (Throwable $e) {
    $bad('the script ABORTED: ' . get_class($e) . ' -- ' . $e->getMessage(), $e->getTraceAsString());
} finally {
    foreach ($temporary as $dir) {
        if (! is_dir($dir)) {
            continue;
        }
        foreach ((array) glob($dir . '/*') as $file) {
            @unlink((string) $file);
        }
        @rmdir($dir);
    }

    foreach ($created as $name) {
        try {
            $server->exec("DROP DATABASE IF EXISTS `{$name}`");
        } catch (Throwable) {
            fwrite(STDERR, "WARNING: could not drop throwaway database `{$name}`\n");
        }
    }
}

$say(str_repeat('-', 96));

if ($checks < EXPECTED_CHECKS) {
    $fail++;
    $say(sprintf(
        '  [FAIL] only %d of the %d declared checks ran, so a section was skipped or aborted',
        $checks,
        EXPECTED_CHECKS
    ));
}

$say(sprintf('%d checks, %d failed', $checks, $fail));
$say($fail === 0
    ? 'ORD-008 MIGRATION VERIFIED on ' . $version . ': a fresh database gets the measured structure '
        . 'and an enforcing unique key; a populated pre-ORD-008 database takes the migration with no '
        . 'other structure and no row moved; migrate:rollback drops nothing and loses no stage row; '
        . 'the orders row is byte-identical across the migration AND across a recorded stage; the '
        . 'admin API payload is byte-identical with the table absent and present; and the promoted '
        . 'file refuses four corruptions the pre-promotion file recorded as Ran. '
        . 'PRODUCTION MIGRATION EXECUTION IS NOT AUTHORISED AND WAS NOT PERFORMED.'
    : 'ORD-008 MIGRATION NOT VERIFIED -- read the [FAIL] lines above. Do not promote further, and do '
        . 'not change a live table to match this repository.');

exit($fail === 0 ? 0 : 1);
