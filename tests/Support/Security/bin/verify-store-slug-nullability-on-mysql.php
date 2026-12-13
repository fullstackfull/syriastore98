#!/usr/bin/env php
<?php

/**
 * P1-SEC-99 (writer limb) -- WHAT THE PRODUCTION ENGINE DOES WITH A NULL SLUG, MEASURED.
 * =================================================================================================
 *
 * WHY THIS IS A SCRIPT AND NOT A TEST. The suite runs on SQLite (`phpunit.xml`), and SQLite REFUSES a
 * NULL into a NOT NULL column -- so the Feature test for this finding can only observe an HTTP 500,
 * and the thing the third refusal in `ModuleAdministrativeRouteGuard::mayWriteStoreSlug()` actually
 * protects is invisible there. The application's `mysql` connection sets **`'strict' => false`**
 * (`config/database.php`), which `Illuminate\Database\Connectors\MySqlConnector::getSqlMode()` turns
 * into the session mode `NO_ENGINE_SUBSTITUTION` -- no `STRICT_TRANS_TABLES`. Under that mode the
 * same UPDATE does not fail: the engine COERCES the NULL. This script measures which, on a real
 * server, because a claim about an engine written from a claim about a review is exactly the shape
 * CLAUDE.md records going wrong (the Paystack paragraph).
 *
 * WHAT IT MEASURED, and one half of it refuted this script's own first draft: under
 * `NO_ENGINE_SUBSTITUTION` an `UPDATE ... SET slug = NULL` is COERCED to `''` with a warning, while a
 * SINGLE-ROW `INSERT` of the same NULL RAISES 1048 -- and a MULTI-ROW insert coerces. So "non-strict
 * means it never fails" is wrong, and for this finding it means the four CREATE writers cannot blank
 * the column this way while the RENAME door could.
 *
 * WHAT IT DOES NOT CLAIM. It does not drive the door; `tests/Feature/Security/MarketingStoreSlugWriteRuleTest`
 * does that. It measures one thing: what `UPDATE stores SET slug = NULL` does to a `$table->string('slug')`
 * column under each of the two session modes Laravel's own connector produces.
 *
 * PRECONDITIONS, stated rather than skipped (a conditionally-skipped test would break the declared
 * outcome set in `.github/known-test-outcomes.json`):
 *
 *   - a running MySQL or MariaDB. In a container with none: `apt-get update` FIRST, then
 *     `apt-get install -y mariadb-server`, then `service mariadb start`. CLAUDE.md records that
 *     "Unable to locate package" from a stale index is indistinguishable from an absent package and
 *     cost four lanes a wrong conclusion.
 *   - a connection to it. MariaDB's `root` authenticates by UNIX SOCKET, so PDO over `127.0.0.1`
 *     answers "Access denied for user 'root'@'localhost'" -- which reads like a permissions problem
 *     and is not. Pass the socket:
 *
 *       SLUGPROBE_MYSQL_SOCKET=/run/mysqld/mysqld.sock php tests/Support/Security/bin/verify-store-slug-nullability-on-mysql.php
 *
 *     Overrides: SLUGPROBE_MYSQL_{SOCKET,HOST,PORT,USER,PASSWORD}.
 *
 * It creates and DROPS its own throwaway database and touches nothing else.
 */

/* `?:` WOULD TREAT AN EXPLICITLY EMPTY VALUE LIKE AN UNSET ONE, and the roster passes
   `SLUGPROBE_MYSQL_SOCKET=${SOCK}` -- empty on a runner that has no socket. Twelve harnesses had
   that bug: they were handed a path that does not exist, answered "No such file or directory" and
   measured nothing. `MysqlVerificationRosterIsCompleteTest` caught this line in exactly that shape,
   which is the whole reason that ratchet exists. */
$socket = getenv('SLUGPROBE_MYSQL_SOCKET') === false ? '/run/mysqld/mysqld.sock' : getenv('SLUGPROBE_MYSQL_SOCKET');
$host = getenv('SLUGPROBE_MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('SLUGPROBE_MYSQL_PORT') ?: '3306';
$user = getenv('SLUGPROBE_MYSQL_USER') ?: 'root';
$password = getenv('SLUGPROBE_MYSQL_PASSWORD') ?: '';

$dsn = is_string($socket) && $socket !== '' && file_exists($socket)
    ? 'mysql:unix_socket=' . $socket
    : 'mysql:host=' . $host . ';port=' . $port;

echo "P1-SEC-99 -- stores.slug nullability on a real engine\n";
echo str_repeat('=', 80), "\n";
echo "DSN: {$dsn}\n";

try {
    $pdo = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: cannot connect -- " . $e->getMessage() . "\n");
    fwrite(STDERR, "This is a precondition, not a result. See the docblock: start the server and pass the socket.\n");
    exit(2);
}

$version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
echo "Server: {$version}\n\n";

$database = 'slug_probe_' . getmypid();
$failures = 0;
$checks = 0;

/** The two session modes Laravel's own connector produces, quoted from MySqlConnector::getSqlMode(). */
const MODE_NOT_STRICT = 'NO_ENGINE_SUBSTITUTION';
const MODE_STRICT = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

$check = function (string $label, bool $ok, string $detail = '') use (&$failures, &$checks): void {
    $checks++;

    if (! $ok) {
        $failures++;
    }

    echo ($ok ? '  PASS  ' : '  FAIL  '), $label, ($detail === '' ? '' : '  [' . $detail . ']'), "\n";
};

try {
    $pdo->exec("CREATE DATABASE `{$database}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `{$database}`");

    /* The column as `database/migrations/2023_12_14_090259_create_stores_table.php` declares it:
       `$table->string('slug')` -- varchar(255), NOT NULL, no default. */
    $pdo->exec('CREATE TABLE stores_probe (id INT NOT NULL PRIMARY KEY, slug VARCHAR(255) NOT NULL) ENGINE=InnoDB');

    $create = (string) ($pdo->query('SHOW CREATE TABLE stores_probe')->fetch(PDO::FETCH_NUM)[1] ?? '');

    $check(
        'A1 the probe column really is the migration\'s shape: varchar(255) NOT NULL, no default',
        stripos($create, '`slug` varchar(255) NOT NULL') !== false && stripos($create, "`slug` varchar(255) NOT NULL DEFAULT") === false,
        preg_replace('/\s+/', ' ', (string) strstr($create, '`slug`')) ?: $create
    );

    // ---------------------------------------------------------------------------------------
    // B. NOT STRICT -- exactly what `'strict' => false` gives every request this application serves.
    // ---------------------------------------------------------------------------------------
    $pdo->exec("SET SESSION sql_mode = '" . MODE_NOT_STRICT . "'");
    $pdo->exec("DELETE FROM stores_probe");
    $pdo->exec("INSERT INTO stores_probe (id, slug) VALUES (1, 'the-merchants-storefront')");

    $raised = null;

    try {
        $pdo->exec('UPDATE stores_probe SET slug = NULL WHERE id = 1');
    } catch (Throwable $e) {
        $raised = $e->getMessage();
    }

    /* READ THE WARNINGS FIRST. `SHOW WARNINGS` describes the LAST statement, and the first draft of
       this script read them after a `SELECT` -- which cleared them, so it reported "no warning" on a
       statement that had issued one. The diagnostic was indistinguishable from the engine refusing
       silently. */
    $warnings = $pdo->query('SHOW WARNINGS')->fetchAll(PDO::FETCH_ASSOC);

    $check('B1 the UPDATE does NOT raise under the application\'s own session mode', $raised === null, (string) $raised);

    $after = $pdo->query('SELECT slug FROM stores_probe WHERE id = 1')->fetchColumn();

    $check(
        'B2 THE STOREFRONT IDENTITY IS BLANKED: the NULL is coerced to the empty string',
        $after === '',
        'stored: ' . var_export($after, true)
    );

    $check(
        'B3 the engine recorded a warning rather than refusing -- nothing in the application reads it',
        $warnings !== [],
        implode(' | ', array_map(fn (array $w) => ($w['Code'] ?? '?') . ': ' . ($w['Message'] ?? ''), $warnings))
    );

    // ---------------------------------------------------------------------------------------
    // C. STRICT -- the CONTROL. `'strict' => true` (the `mysql_test` connection) and SQLite both
    //    refuse, which is why the Feature test can only ever see a 500 and why this script exists.
    // ---------------------------------------------------------------------------------------
    $pdo->exec("SET SESSION sql_mode = '" . MODE_STRICT . "'");
    $pdo->exec("DELETE FROM stores_probe");
    $pdo->exec("INSERT INTO stores_probe (id, slug) VALUES (2, 'the-merchants-storefront')");

    $strictRaised = null;

    try {
        $pdo->exec('UPDATE stores_probe SET slug = NULL WHERE id = 2');
    } catch (Throwable $e) {
        $strictRaised = $e->getMessage();
    }

    $check(
        'C1 CONTROL: the same UPDATE RAISES under strict mode, so the two engines disagree',
        $strictRaised !== null,
        (string) $strictRaised
    );

    $strictAfter = $pdo->query('SELECT slug FROM stores_probe WHERE id = 2')->fetchColumn();

    $check(
        'C2 CONTROL: strict mode left the row intact',
        $strictAfter === 'the-merchants-storefront',
        'stored: ' . var_export($strictAfter, true)
    );

    // ---------------------------------------------------------------------------------------
    // D. INSERT IS NOT THE SAME AS UPDATE, AND THE FIRST DRAFT OF THIS SCRIPT ASSUMED IT WAS.
    //
    //    Measured here, not reasoned: in the application's own non-strict mode a SINGLE-ROW insert
    //    of an explicit NULL into a NOT NULL column RAISES (1048), while the UPDATE above coerces.
    //    A MULTI-ROW insert coerces, which is the documented asymmetry and the reason "non-strict
    //    means it never fails" is wrong. For this finding it means the four CREATE writers of
    //    `stores.slug` cannot blank the column this way and the RENAME door could.
    // ---------------------------------------------------------------------------------------
    $pdo->exec("SET SESSION sql_mode = '" . MODE_NOT_STRICT . "'");

    $insertRaised = null;

    try {
        $pdo->exec('INSERT INTO stores_probe (id, slug) VALUES (3, NULL)');
    } catch (Throwable $e) {
        $insertRaised = $e->getMessage();
    }

    $check(
        'D1 a SINGLE-ROW insert of a NULL slug RAISES even in the application\'s non-strict mode',
        $insertRaised !== null,
        (string) $insertRaised
    );

    $multiRaised = null;

    try {
        $pdo->exec("INSERT INTO stores_probe (id, slug) VALUES (4, 'a-real-slug'), (5, NULL)");
    } catch (Throwable $e) {
        $multiRaised = $e->getMessage();
    }

    $multi = $pdo->query('SELECT slug FROM stores_probe WHERE id = 5')->fetchColumn();

    $check(
        'D2 ... while a MULTI-ROW insert coerces instead: the asymmetry is the engine\'s, not the mode\'s',
        $multiRaised === null && $multi === '',
        'raised: ' . var_export($multiRaised, true) . ', stored: ' . var_export($multi, true)
    );
} finally {
    try {
        $pdo->exec("DROP DATABASE IF EXISTS `{$database}`");
        echo "\nthrowaway database dropped: {$database}\n";
    } catch (Throwable $e) {
        fwrite(STDERR, "could not drop {$database}: " . $e->getMessage() . "\n");
    }
}

echo str_repeat('=', 80), "\n";
echo "{$checks} checks, {$failures} failed, on {$version}\n";

exit($failures === 0 ? 0 : 1);
