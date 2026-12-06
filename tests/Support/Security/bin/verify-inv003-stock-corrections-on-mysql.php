<?php

/**
 * `INV-003` — THE ABSOLUTE-CORRECTION RECORD ON A REAL ENGINE.
 * =================================================================================================
 *
 * «سجل حركات المخزون.» / *a record of stock movements*, `DECISION-ID-REGISTER.md` §04-B.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS CANNOT BE A PHPUNIT TEST, AND WHY A PHPUNIT TEST OF IT WOULD PASS FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * The suite runs on SQLite `:memory:` (`phpunit.xml`), where FOUR of the five facts this script
 * measures are structurally invisible:
 *
 *   1. SQLite HAS NO CHARACTER SET, so an invalid UTF-8 byte sequence is stored without complaint.
 *      `StockCorrections::record()` truncates the merchant's note to fit `varchar(191)`, and a
 *      BYTE-counting truncation cuts an Arabic letter in half -- two bytes a letter in UTF-8.
 *      **WHAT A REAL ENGINE THEN DOES DEPENDS ON ONE CONFIG FLAG, AND THIS SCRIPT'S FIRST DRAFT
 *      GOT IT WRONG IN THE SAFE-LOOKING DIRECTION.** Measured both ways on MariaDB 10.11.14:
 *      with strict mode as the server ships it, `utf8mb4` REFUSES the whole insert (*"Incorrect
 *      string value: '\xD9'"*) and -- because the insert sits inside a `try` whose purpose is not
 *      to fail the product save -- the correction is swallowed into a log line and the merchant's
 *      history silently misses the edit; but THIS repository's own connection carries
 *      `'strict' => false` (`config/database.php`), so the insert is ACCEPTED and the note is
 *      stored MANGLED -- 191 bytes, 96 characters, the broken letter replaced by `?`, **95 of the
 *      merchant's 191 letters gone and nothing said.** Either way the text the merchant wrote is
 *      not what their history shows, on the half of the product that is in Arabic. Section F
 *      asserts the invariant that holds in both worlds and PRINTS which outcome this connection
 *      gave, and it keeps the byte-truncated shape as a PERMANENT CONTROL rather than deleting it
 *      now that the service uses `mb_substr()`: a positive control that can never fail is not a
 *      control.
 *   2. SQLITE HAS NO COLUMN LENGTH AT ALL, so `varchar(191)` is advisory there and a 300-character
 *      note "fits" in the suite.
 *   3. SQLITE'S TYPE AFFINITY hides signedness. `quantity_before` and `quantity_after` are SIGNED
 *      deliberately -- `products.product_stock` can go negative, which is `INV-009`'s whole
 *      subject -- and an UNSIGNED column would store a negative prior figure as 0 in a non-strict
 *      mode, turning the one record that could explain an oversold shelf into a record that hides
 *      it. Only a real engine can be asked.
 *   4. SQLITE HAS NO `SHOW CREATE TABLE`, so {@see App\Support\Database\MeasuredTableGuard} falls
 *      back to comparing names, nullability and indexes and says so in its own notes. The
 *      measured constant in {@see App\Support\Database\StockCorrectionSchema::MEASURED} is a
 *      verbatim `SHOW CREATE TABLE`, and CLAUDE.md's rule is that *the migrations are not the
 *      schema, and a migration's WORDING is not its column*: that constant is only trustworthy
 *      while a run like this one reproduces it byte for byte. **This script is the citation in its
 *      docblock, and the reason that citation is not a promissory note.**
 *
 * The fifth fact is testable in the suite and is measured here anyway, because it is the property
 * the coordinator's instruction turns on: **nothing becomes summable by accident.** Section G asks
 * the ENGINE for a column it could add up and gets nothing, which is a stronger statement than a
 * test asserting that the application does not try.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT EACH SECTION PROVES
 * -------------------------------------------------------------------------------------------------
 *
 *   A  the premise: InnoDB, the migration ran, the table is there, the service reports available
 *   B  the measured DDL is reproduced byte for byte by a fresh migration
 *   C  the guard is NOT VACUOUS -- break the table and it throws, naming the column and the risk
 *   D  the column facts the record rests on: nullable `before`, NOT NULL `after`, SIGNED both,
 *      no self-redating timestamp, both indexes leading with `store_id`
 *   E  the engine really stores what the service claims: NULL stays NULL and is not 0, and a
 *      negative figure round-trips exactly rather than being clamped
 *   F  **THE NOTE.** An Arabic note longer than the column: the service records it whole-lettered,
 *      and the byte-truncating shape it replaced is kept here as a permanent control, which this
 *      connection MANGLES and a strict one REFUSES -- both reported, one invariant asserted
 *   G  **UNSUMMABILITY IS STRUCTURAL.** There is no `direction` and no `quantity` column for any
 *      future reader to add up -- asked of `information_schema`, not of the application
 *   H  `up()` twice is a guarded no-op and `down()` destroys nothing
 *
 * HOW TO RUN. Needs a throwaway server; creates and drops its own database, whose name carries
 * `verify`. NEVER point it at a development or production server.
 *
 *     apt-get update -qq && apt-get install -y mariadb-server && service mariadb start
 *     php tests/Support/Security/bin/verify-inv003-stock-corrections-on-mysql.php
 *
 * MariaDB's `root` authenticates by UNIX SOCKET, so PDO over 127.0.0.1 answers *"Access denied for
 * user 'root'@'localhost'"* -- which reads like a permissions problem and is not. The socket is
 * auto-detected; `--socket=` forces TCP.
 *
 * EXIT 0 all passed | 1 a check failed | 2 could not inspect | 3 a premise did not hold
 */

$root = dirname(__DIR__, 4);

require $root . '/vendor/autoload.php';

$opt = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => '', 'socket' => null];

foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $arg, $m) && array_key_exists($m[1], $opt)) {
        /* `--socket=` with nothing after it means TCP; the sentinel for absent is null. Five
           sibling harnesses record what an empty string does to PDO here ([2002] no handler). */
        $opt[$m[1]] = ($m[1] === 'socket' && $m[2] === '') ? null : $m[2];
        continue;
    }
    fwrite(STDERR, "usage: php " . basename(__FILE__) . " [--socket=|--host= --port=] [--user=] [--pass=]\n");
    exit(2);
}

if ($opt['socket'] === null) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock'] as $c) {
        if (file_exists($c)) {
            $opt['socket'] = $c;
            echo "  using the unix socket at {$c}\n";
            break;
        }
    }
}

$database = 'inv003_corrections_verify_' . getmypid();

if (! preg_match('/verify/i', $database)) {
    fwrite(STDERR, "Refusing a database name that does not say it is throwaway: {$database}\n");
    exit(2);
}

$checks = 0;
$failures = 0;
$inconclusive = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    echo $ok ? "  ok    {$what}\n" : "  FAIL  {$what}" . ($detail !== '' ? "\n          -- {$detail}" : '') . "\n";
    if (! $ok) {
        $failures++;
    }
}

function premise(string $what, bool $ok, string $detail = ''): void
{
    global $inconclusive;
    if ($ok) {
        echo "  ok    premise: {$what}\n";

        return;
    }
    echo "  INCONCLUSIVE  premise failed: {$what}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
    $inconclusive++;
}

echo "INV-003 -- the absolute-correction record on a real engine\n";
echo str_repeat('-', 78) . "\n";

try {
    $dsn = $opt['socket'] !== null
        ? "mysql:unix_socket={$opt['socket']}"
        : "mysql:host={$opt['host']};port={$opt['port']}";
    $server = new PDO($dsn, $opt['user'], $opt['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Throwable $e) {
    fwrite(STDERR, "No MySQL/MariaDB server reachable: {$e->getMessage()}\n");
    exit(2);
}

$server->exec("DROP DATABASE IF EXISTS `{$database}`");
$server->exec("CREATE DATABASE `{$database}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$env = [
    'DB_CONNECTION' => 'mysql',
    'DB_HOST' => $opt['host'],
    'DB_PORT' => $opt['port'],
    'DB_SOCKET' => $opt['socket'] ?: '',
    'DB_DATABASE' => $database,
    'DB_USERNAME' => $opt['user'],
    'DB_PASSWORD' => $opt['pass'],
    'CACHE_STORE' => 'database',
    'DB_CACHE_TABLE' => 'cache',
    'APP_ENV' => 'testing',
];

$pairs = [];
foreach ($env as $k => $v) {
    $pairs[] = escapeshellarg("{$k}={$v}");
}

echo "  migrating {$database}\n";

/* `env` is required: a shell treats a QUOTED `VAR=value` as a command name. Five sibling harnesses
   record the same trap. */
exec('cd ' . escapeshellarg($root) . ' && env ' . implode(' ', $pairs)
    . ' php artisan migrate --force --no-interaction 2>&1', $out, $code);

if ($code !== 0) {
    fwrite(STDERR, implode("\n", array_slice($out, -14)) . "\n");
    fwrite(STDERR, "migrate failed\n");
    $server->exec("DROP DATABASE IF EXISTS `{$database}`");
    exit(2);
}

foreach ($env as $k => $v) {
    putenv("{$k}={$v}");
    $_ENV[$k] = $v;
    $_SERVER[$k] = $v;
}

$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\StockCorrections;
use App\Support\Database\MeasuredTableGuard;
use App\Support\Database\StockCorrectionSchema;
use Illuminate\Support\Facades\DB;

$table = StockCorrectionSchema::TABLE;

/* ONE STORE AND ONE PRODUCT ID, AND NEITHER IS A REAL ROW -- deliberately. Nothing in this record
   joins to `products`: a correction states what a figure BECAME, and if the product is later
   deleted the merchant's question (*"why did my figure change"*) is unaffected. Measured here
   rather than argued: no foreign key is in the DDL section B compares, so inserting with no parent
   row is the same thing the application does. */
$store = 4242;
$product = 777;

try {
    // ─────────────────────────────────────────────────────────────────────────── A. THE PREMISE
    echo "\nA. THE PREMISE\n";

    $engine = $server->query('SELECT @@default_storage_engine AS e')->fetch(PDO::FETCH_OBJ)->e;
    premise('the default storage engine is InnoDB',
        strtolower((string) $engine) === 'innodb', "engine is {$engine}");

    $version = $server->query('SELECT VERSION() AS v')->fetch(PDO::FETCH_OBJ)->v;
    $mode = (string) $server->query('SELECT @@sql_mode AS m')->fetch(PDO::FETCH_OBJ)->m;
    echo "  server: {$version}\n";
    echo "  sql_mode: {$mode}\n";

    premise("the migration created `{$table}`", DB::getSchemaBuilder()->hasTable($table));
    premise('the record reports itself available on this connection', StockCorrections::available());

    // ───────────────────────────────────────────────────── B. THE MEASURED DDL, BYTE FOR BYTE
    echo "\nB. THE MEASURED DDL IS REPRODUCED BYTE FOR BYTE\n";

    $live = (array) DB::select("SHOW CREATE TABLE `{$table}`")[0];
    $liveDdl = trim((string) array_values($live)[1]);
    $expected = trim(StockCorrectionSchema::expectedDdl());

    check('SHOW CREATE TABLE matches StockCorrectionSchema::MEASURED exactly',
        $liveDdl === $expected,
        $liveDdl === $expected ? '' : "live:\n{$liveDdl}\n\nexpected:\n{$expected}");

    /* THE GUARD'S OWN READING, AND IT IS ASKED THROUGH THE SCHEMA CLASS RATHER THAN THROUGH
       `MeasuredTableGuard::differences()` DIRECTLY. The sibling `INV-002` harness called the guard
       directly and passed its MEASURED constant where the TABLE NAME goes: `hasTable()` then
       answered false for a table called *"CREATE TABLE `product_stock_holds` (..."*, the guard
       returned "nothing to compare", and FOUR checks passed unconditionally for two weeks. Fixed
       there in the same change as this file; the lesson is written here because this is the file a
       reader copies. */
    $differences = StockCorrectionSchema::differences();

    check('the guard agrees, and names no difference',
        $differences === [], implode(' | ', $differences));

    check('and it compared something -- the note does NOT say the table was absent',
        ! in_array('the table does not exist, so there was nothing to compare: the caller '
            . 'is about to create it', MeasuredTableGuard::notes(), true),
        implode(' | ', MeasuredTableGuard::notes()));

    // ──────────────────────────────────────────────────────── C. THE GUARD IS NOT VACUOUS
    echo "\nC. THE GUARD IS NOT VACUOUS -- a broken table makes it throw, naming what it found\n";

    $server->exec("USE `{$database}`");
    $server->exec("ALTER TABLE `{$table}` DROP COLUMN `quantity_before`");

    $threw = '';
    try {
        StockCorrectionSchema::assertCompatible();
    } catch (Throwable $e) {
        $threw = $e->getMessage();
    }

    check('dropping `quantity_before` makes assertCompatible() THROW rather than pass',
        $threw !== '', 'the guard accepted a table with no prior-figure column at all');
    check('and the refusal names the column',
        str_contains($threw, 'quantity_before'), substr($threw, 0, 400));
    check('and it names what a human must reconcile -- the pair, not the table',
        str_contains($threw, 'quantity_before` OR `quantity_after') || str_contains($threw, 'DANGEROUS'),
        substr($threw, 0, 400));
    check('and the guard did NOT report it as absent, which is the vacuous reading',
        ! in_array('the table does not exist, so there was nothing to compare: the caller '
            . 'is about to create it', MeasuredTableGuard::notes(), true),
        implode(' | ', MeasuredTableGuard::notes()));

    $server->exec("ALTER TABLE `{$table}` ADD COLUMN `quantity_before` int(11) DEFAULT NULL AFTER `variant_id`");

    check('the table is restored, so the sections below measure the real structure',
        StockCorrectionSchema::differences() === [],
        implode(' | ', StockCorrectionSchema::differences()));

    // ───────────────────────────────────────────── D. THE COLUMN FACTS THE RECORD RESTS ON
    echo "\nD. THE COLUMN FACTS THE RECORD RESTS ON\n";

    $columns = [];
    foreach ($server->query(
        "SELECT COLUMN_NAME, IS_NULLABLE, COLUMN_TYPE, EXTRA, CHARACTER_MAXIMUM_LENGTH
           FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}'"
    ) as $row) {
        $columns[$row['COLUMN_NAME']] = $row;
    }

    check('`quantity_after` is NOT NULL -- the statement the row exists to make',
        ($columns['quantity_after']['IS_NULLABLE'] ?? '') === 'NO',
        json_encode($columns['quantity_after'] ?? null));

    check('`quantity_before` IS nullable -- "no prior figure was observed" is a real state, '
        . 'and is not 0',
        ($columns['quantity_before']['IS_NULLABLE'] ?? '') === 'YES',
        json_encode($columns['quantity_before'] ?? null));

    foreach (['quantity_before', 'quantity_after'] as $signed) {
        check("`{$signed}` is SIGNED -- `products.product_stock` can be negative (INV-009), and an "
            . 'unsigned column would store an oversold shelf as 0',
            ! str_contains(strtolower((string) ($columns[$signed]['COLUMN_TYPE'] ?? '')), 'unsigned'),
            (string) ($columns[$signed]['COLUMN_TYPE'] ?? '?'));
    }

    foreach (['store_id', 'product_id'] as $required) {
        check("`{$required}` is NOT NULL -- a correction that cannot name its tenant or its row is "
            . 'not evidence',
            ($columns[$required]['IS_NULLABLE'] ?? '') === 'NO',
            json_encode($columns[$required] ?? null));
    }

    check('`variant_id` is nullable rather than a sentinel 0 -- a near-miss waiting to be joined',
        ($columns['variant_id']['IS_NULLABLE'] ?? '') === 'YES',
        json_encode($columns['variant_id'] ?? null));

    check('`note` is 191 CHARACTERS, which is the figure section F truncates to',
        (int) ($columns['note']['CHARACTER_MAXIMUM_LENGTH'] ?? 0) === 191,
        json_encode($columns['note'] ?? null));

    /* A SELF-REDATING ROW WOULD BE WORSE THAN NO ROW: the merchant's question is *when* a figure
       changed, and `ON UPDATE CURRENT_TIMESTAMP` would move every answer forward the next time
       anything touched the row. Laravel's `timestamps()` does not emit it; this asks the server. */
    foreach (['created_at', 'updated_at'] as $stamp) {
        check("`{$stamp}` carries no ON UPDATE clause, so a row cannot re-date itself",
            ! str_contains(strtolower((string) ($columns[$stamp]['EXTRA'] ?? '')), 'on update'),
            (string) ($columns[$stamp]['EXTRA'] ?? ''));
    }

    $indexes = [];
    foreach ($server->query(
        "SELECT INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE
           FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}'
          ORDER BY INDEX_NAME, SEQ_IN_INDEX"
    ) as $row) {
        $indexes[$row['INDEX_NAME']][(int) $row['SEQ_IN_INDEX']] = $row['COLUMN_NAME'];
    }

    check('the line index is (store_id, product_id, variant_id) IN THAT ORDER -- every read this '
        . 'record serves starts from a store',
        ($indexes['stock_corrections_line_index'] ?? []) === [1 => 'store_id', 2 => 'product_id', 3 => 'variant_id'],
        json_encode($indexes['stock_corrections_line_index'] ?? null));

    check('the recent index is (store_id, id), so a paged catalogue read cannot walk another '
        . "store's rows to find its own",
        ($indexes['stock_corrections_store_recent_index'] ?? []) === [1 => 'store_id', 2 => 'id'],
        json_encode($indexes['stock_corrections_store_recent_index'] ?? null));

    check('there is NO unique key, and that is deliberate: two identical corrections a minute '
        . 'apart are two facts, and a unique key would silently drop the second',
        array_keys(array_filter($indexes, fn ($cols, $name) => $name !== 'PRIMARY'
            && ($cols === [] || false), ARRAY_FILTER_USE_BOTH)) === []
        && count(array_filter(
            $server->query("SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS
                             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}'
                               AND NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY'")->fetchAll()
        )) === 0,
        'a unique key other than PRIMARY exists');

    // ────────────────────────────────── E. THE ENGINE REALLY STORES WHAT THE SERVICE CLAIMS
    echo "\nE. THE ENGINE REALLY STORES WHAT THE SERVICE CLAIMS\n";

    StockCorrections::record([
        'store_id' => $store,
        'product_id' => $product,
        'variant_id' => null,
        'quantity_before' => null,
        'quantity_after' => 9,
        'source' => StockCorrections::SOURCE_MERCHANT_FORM,
        'event' => StockCorrections::EVENT_PRODUCT_CREATE,
    ]);

    $created = DB::table($table)->where('store_id', $store)->orderByDesc('id')->first();

    check('a creation records NULL before, not 0 -- the row does not invent an empty shelf',
        $created !== null && $created->quantity_before === null,
        json_encode($created));
    check('and it records the resulting figure',
        $created !== null && (int) $created->quantity_after === 9, json_encode($created));

    StockCorrections::record([
        'store_id' => $store,
        'product_id' => $product,
        'variant_id' => null,
        'quantity_before' => 9,
        'quantity_after' => -3,
        'source' => StockCorrections::SOURCE_MERCHANT_FORM,
        'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
    ]);

    $negative = DB::table($table)->where('store_id', $store)->orderByDesc('id')->first();

    check('A NEGATIVE RESULTING FIGURE ROUND-TRIPS EXACTLY -- an oversold shelf is recordable, '
        . 'which is the whole reason the column is signed',
        $negative !== null && (int) $negative->quantity_after === -3, json_encode($negative));
    check('and the prior figure is kept beside it, so the pair reads 9 -> -3',
        $negative !== null && (int) $negative->quantity_before === 9, json_encode($negative));

    /* THE VOCABULARY IS DEFAULT-DENIAL, AND THE ENGINE IS NOT WHAT ENFORCES IT -- `source` is a
       plain `varchar(32)`. Measured here because a reader of the DDL might assume an ENUM does the
       work; it is {@see StockCorrections::record()} that refuses, and this is the only place both
       halves can be seen at once. */
    $before = (int) DB::table($table)->where('store_id', $store)->count();

    StockCorrections::record([
        'store_id' => $store,
        'product_id' => $product,
        'quantity_after' => 5,
        'source' => 'csv_upload_that_does_not_exist',
        'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
    ]);

    check('an unknown source writes NO row, even though the column would have accepted the string',
        (int) DB::table($table)->where('store_id', $store)->count() === $before,
        'the vocabulary was coerced rather than refused');

    // ───────────────────────────────────────────────────────────────────────── F. THE NOTE
    echo "\nF. THE NOTE -- an Arabic note longer than the column\n";

    /* 300 Arabic letters: 600 bytes in UTF-8, so a byte-truncation at 191 lands INSIDE a letter. */
    $arabic = str_repeat('ك', 300);

    premise('the note is longer than the column in characters',
        mb_strlen($arabic) > 191, (string) mb_strlen($arabic));
    premise('and more than twice as long in bytes, so byte and character truncation differ',
        strlen($arabic) > 2 * 191, (string) strlen($arabic));

    /* ---------------------------------------------------------------- THE PERMANENT CONTROL.
     *
     * `substr()` was the shape `StockCorrections::record()` shipped with for about an hour on
     * 2026-12-06, and it is kept here FOR EVER rather than deleted now that the service uses
     * `mb_substr()`. The lane coordinator's standing rule, from `INV-002`'s binding race: *keep
     * that arm forever; a positive control that can never fail is not a control.* If a future
     * change puts `substr()` back, section F below still goes green on its own and only this arm
     * says what was lost.
     */
    $byteTruncated = substr($arabic, 0, 191);

    check('CONTROL: a BYTE-truncated Arabic note is not valid UTF-8 at all',
        ! mb_check_encoding($byteTruncated, 'UTF-8'),
        'byte truncation happened to land on a letter boundary; the control proves nothing on this '
        . 'input and needs a different one');

    $engineRefused = '';
    try {
        DB::table($table)->insert([
            'store_id' => $store,
            'product_id' => $product,
            'quantity_after' => 1,
            'source' => StockCorrections::SOURCE_MERCHANT_FORM,
            'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
            'note' => $byteTruncated,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    } catch (Throwable $e) {
        $engineRefused = $e->getMessage();
    }

    $mangled = DB::table($table)->orderByDesc('id')->value('note');

    /*
     * TWO OUTCOMES, AND WHICH ONE YOU GET DEPENDS ON ONE CONFIG FLAG -- WHICH IS WHY THIS ARM
     * ASSERTS THE INVARIANT AND *REPORTS* THE OUTCOME INSTEAD OF REQUIRING ONE OF THEM.
     *
     * Measured 2026-12-06, both ways, on the same MariaDB 10.11.14:
     *
     *   - a RAW PDO connection (strict mode on, as the server ships) REFUSES the insert:
     *     `SQLSTATE 1366 Incorrect string value: '\xD9'`. `StockCorrections::record()` catches it
     *     by design -- it must never fail the product save -- so the correction is LOST and only a
     *     log line remains;
     *   - THIS APPLICATION'S OWN CONNECTION has `'strict' => false` in `config/database.php`, so
     *     `sql_mode` is `NO_ENGINE_SUBSTITUTION` alone and the insert is ACCEPTED: the value is
     *     stored as **191 bytes / 96 characters**, the broken trailing letter replaced by `?`.
     *     The merchant keeps 95 of 191 letters and is told nothing.
     *
     * So the first draft of this arm, which required the refusal, FAILED against correct behaviour
     * on the connection the product actually uses -- the date-dependent-harness failure in a
     * different costume. The invariant that holds in both worlds is the one that matters: a
     * byte-truncated Arabic note NEVER round-trips as the text the merchant wrote.
     */
    check('CONTROL: a BYTE-truncated Arabic note never survives the trip -- the engine either '
        . 'REFUSES it (strict: `record()` swallows the refusal and the edit is lost) or MANGLES it '
        . "(this repository's `'strict' => false`: 95 of 191 letters kept, silently)",
        $engineRefused !== '' || ($mangled !== null && (string) $mangled !== $byteTruncated),
        'the engine stored the invalid byte sequence unchanged, which is a third outcome this '
        . 'harness has never seen and which makes the stored note unreadable rather than short');

    echo '          -- outcome on this connection: '
        . ($engineRefused !== ''
            ? 'REFUSED (' . substr($engineRefused, 0, 90) . ')'
            : sprintf(
                'ACCEPTED and MANGLED -- %d bytes, %d characters, %d of %d letters lost',
                strlen((string) $mangled),
                mb_strlen((string) $mangled),
                mb_strlen(mb_substr($arabic, 0, 191)) - mb_strlen((string) $mangled),
                mb_strlen(mb_substr($arabic, 0, 191))
            ))
        . "\n";

    check('CONTROL: and `strict` is still false on this connection, so the reading above is the '
        . 'one the product gets -- if this ever flips, the refusal arm is the live one and a lost '
        . 'correction is the symptom',
        config('database.connections.mysql.strict') === false,
        var_export(config('database.connections.mysql.strict'), true));

    /* ------------------------------------------------------------------- AND THE REAL PATH. */
    $rowsBefore = (int) DB::table($table)->where('store_id', $store)->count();

    StockCorrections::record([
        'store_id' => $store,
        'product_id' => $product,
        'quantity_before' => 7,
        'quantity_after' => 12,
        'source' => StockCorrections::SOURCE_MERCHANT_FORM,
        'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
        'note' => $arabic,
    ]);

    $noted = DB::table($table)->where('store_id', $store)->orderByDesc('id')->first();

    check('THE SERVICE RECORDS IT: the row is there',
        (int) DB::table($table)->where('store_id', $store)->count() === $rowsBefore + 1
            && $noted !== null && (int) $noted->quantity_after === 12,
        'the correction was lost; `record()` logs rather than throws, so look for '
        . '"INV-003: stock correction not recorded" in the log');

    check('the stored note is valid UTF-8',
        $noted !== null && mb_check_encoding((string) $noted->note, 'UTF-8'),
        'the stored bytes are not a UTF-8 string');

    check('it is exactly 191 CHARACTERS -- the column\'s own unit, not 191 bytes',
        $noted !== null && mb_strlen((string) $noted->note) === 191,
        $noted === null ? 'no row' : (string) mb_strlen((string) $noted->note));

    check('and it is a PREFIX of what the merchant wrote, so the text is shortened and not mangled',
        $noted !== null && mb_substr($arabic, 0, 191) === (string) $noted->note,
        'the stored note is not a prefix of the input');

    // ──────────────────────────────────────────────── G. UNSUMMABILITY IS STRUCTURAL
    echo "\nG. UNSUMMABILITY IS STRUCTURAL -- asked of the engine, not of the application\n";

    $names = array_keys($columns);

    foreach (['direction', 'quantity'] as $absent) {
        check("there is NO `{$absent}` column, so no future reader can SUM this table into a "
            . 'balance even by mistake (D-15)',
            ! in_array($absent, $names, true), implode(', ', $names));
    }

    check('the only numeric figures are the before/after PAIR, and a pair states a position '
        . 'rather than a delta',
        array_values(array_intersect($names, ['quantity_before', 'quantity_after']))
            === ['quantity_before', 'quantity_after'],
        implode(', ', $names));

    /* AND THE DEMONSTRATION, because the paragraph above is an argument and this is a measurement:
       three corrections on one line sum to a number that is not the stock and never was. */
    $sum = (int) DB::table($table)->where('store_id', $store)->sum('quantity_after');
    $last = (int) DB::table($table)->where('store_id', $store)->orderByDesc('id')->value('quantity_after');

    check('summing `quantity_after` over a line produces a figure that is NOT the stock, which is '
        . 'why the screen prints the authoritative column instead',
        $sum !== $last, "sum={$sum} last={$last}");

    // ──────────────────────────────────────────── H. up() TWICE AND down() DESTROY NOTHING
    echo "\nH. up() TWICE IS A GUARDED NO-OP AND down() DESTROYS NOTHING\n";

    $rows = (int) DB::table($table)->count();
    premise('there are rows to lose', $rows > 0, (string) $rows);

    $migration = require $root . '/database/migrations/2026_12_06_000300_create_stock_corrections_table.php';

    $second = '';
    try {
        $migration->up();
    } catch (Throwable $e) {
        $second = $e->getMessage();
    }

    check('up() a second time throws nothing -- it verified the table instead of creating it',
        $second === '', substr($second, 0, 300));
    check('and every row survived it',
        (int) DB::table($table)->count() === $rows,
        'rows were lost by a second up()');

    $migration->down();

    check('down() leaves the table in place -- a documented no-op, because dropping it destroys '
        . 'the only record of who set a figure',
        DB::getSchemaBuilder()->hasTable($table), 'down() dropped the table');
    check('and every row survived down() too',
        (int) DB::table($table)->count() === $rows, 'rows were lost by down()');
} catch (Throwable $fatal) {
    fwrite(STDERR, "\nUNEXPECTED: {$fatal->getMessage()}\n" . $fatal->getTraceAsString() . "\n");
    $server->exec("DROP DATABASE IF EXISTS `{$database}`");
    exit(2);
}

$server->exec("DROP DATABASE IF EXISTS `{$database}`");

echo "\n" . str_repeat('-', 78) . "\n";
echo "{$checks} checks, {$failures} failed";
echo $inconclusive > 0 ? ", {$inconclusive} premises did not hold\n" : "\n";

if ($inconclusive > 0) {
    exit(3);
}

exit($failures === 0 ? 0 : 1);
