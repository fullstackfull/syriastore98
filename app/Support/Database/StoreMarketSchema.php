<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * `PRICE-002` — THE MEASURED STRUCTURE OF `store_markets`, AND THE GUARD THAT ENFORCES IT.
 * =================================================================================================
 *
 * The sibling of {@see PriceListSchema}, for the table that names the markets a store sells into.
 * Nothing here runs a migration anywhere; it answers whether a `store_markets` that is already there
 * is the one `2026_12_15_000100_create_store_markets_table` creates.
 *
 * THE SAME AUTHORITY AS `PriceListSchema`, AND OPPOSITE TO `GateFProductionSchema`: `store_markets`
 * does NOT exist in production and must not until an owner decides, so the expected structure here is
 * A MEASUREMENT OF WHAT THIS REPOSITORY'S OWN MIGRATION PRODUCES, not of production. The COMPARISON
 * is shared — {@see GateFSchemaGuard::differencesFrom()} — so every server-version quirk (integer
 * display widths, `current_timestamp()` spelling, a column collation printed only when it differs
 * from the table's) is normalised by the one parser rather than re-learned here.
 *
 * {@see MEASURED} is the verbatim `SHOW CREATE TABLE store_markets` of a throwaway MariaDB 10.11.14
 * database `php artisan migrate` had just built from zero on 2026-12-15
 * (`tests/Support/Security/bin/verify-price002-markets-on-mysql.php`). {@see TEMPLATE} is that text
 * with the deployer-configured charset and collation as tokens, for the reason `PriceListSchema`
 * gives: Laravel writes the connection's configured `DB_CHARSET` / `DB_COLLATION` into the
 * `CREATE TABLE`, not the database default, so a literal would make this guard refuse a correctly
 * built table wherever `DB_COLLATION` is set.
 *
 * THE UNIQUE KEY IS THE ONE STRUCTURAL FACT WORTH READING TWICE. `(store_id, code)` is unique, so a
 * merchant cannot create two markets that a feed or an import would read as one — and it is unique
 * PER STORE, so two merchants naming the same region `gulf` do not collide. A GLOBAL unique on
 * `code` would have been a cross-tenant coupling: one store's choice of handle would have denied it
 * to every other store, which is the shape of defect this project's tenancy rules exist to prevent.
 */
final class StoreMarketSchema
{
    public const TABLE = 'store_markets';

    /**
     * Verbatim `SHOW CREATE TABLE` from MariaDB 10.11.14, 2026-12-15, on a database `php artisan
     * migrate` had just built from zero. Do not edit by hand: re-measure with
     * `verify-price002-markets-on-mysql.php`.
     */
    public const MEASURED = <<<'SQL'
CREATE TABLE `store_markets` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `code` varchar(40) NOT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `store_markets_store_code_unique` (`store_id`,`code`),
  KEY `store_markets_store_active_index` (`store_id`,`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    /** {@see MEASURED} with the two deployer-configured values as tokens. See the class docblock. */
    private const TEMPLATE = <<<'SQL'
CREATE TABLE `store_markets` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `code` varchar(40) NOT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `store_markets_store_code_unique` (`store_id`,`code`),
  KEY `store_markets_store_active_index` (`store_id`,`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collation}
SQL;

    /** @var list<string> what the last comparison covered, and what it deliberately did not */
    private static array $notes = [];

    /**
     * REFUSE TO CONTINUE unless an existing `store_markets` really is the one this repository's
     * migration creates. Call it from `up()` INSTEAD of returning on `Schema::hasTable()` alone:
     * `hasTable()` answers "is there something by this name"; a migration needs "is it the table I
     * would have created". Throwing creates/alters/drops nothing and does not record the migration.
     *
     * @throws RuntimeException naming every disagreement
     */
    public static function assertCompatible(?string $connection = null): void
    {
        $differences = self::differences($connection);

        if ($differences === []) {
            return;
        }

        throw new RuntimeException(self::refusal($differences, self::$notes));
    }

    /**
     * Every disagreement between the live table and the measured structure. Empty when compatible,
     * and empty when the table is absent — the caller is then about to create it.
     *
     * @return list<string>
     */
    public static function differences(?string $connection = null): array
    {
        self::$notes = [];

        if (! Schema::connection($connection)->hasTable(self::TABLE)) {
            self::$notes[] = 'the table does not exist, so there was nothing to compare: the caller '
                . 'is about to create it';

            return [];
        }

        $driver = Schema::connection($connection)->getConnection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $differences = GateFSchemaGuard::differencesFrom(
                self::expectedDdl($connection),
                self::TABLE,
                $connection,
                'this migration'
            );

            self::$notes = GateFSchemaGuard::notes();
            self::$notes[] = 'table CHARSET and COLLATION were taken from this connection\'s own '
                . 'configuration (DB_CHARSET / DB_COLLATION), because Laravel writes the configured '
                . 'value rather than the database default';

            return $differences;
        }

        return self::compareWhatThisDriverCanAnswer($connection, $driver);
    }

    /** @return list<string> */
    public static function notes(): array
    {
        return self::$notes;
    }

    /** The expected `CREATE TABLE` for a connection, with its configured charset and collation. */
    public static function expectedDdl(?string $connection = null): string
    {
        $name = $connection ?? (string) config('database.default');
        $config = (array) config('database.connections.' . $name, []);

        return self::render(
            (string) ($config['charset'] ?? 'utf8mb4'),
            (string) ($config['collation'] ?? 'utf8mb4_unicode_ci')
        );
    }

    /** {@see TEMPLATE} with both tokens filled in. */
    public static function render(string $charset, string $collation): string
    {
        return str_replace(['{charset}', '{collation}'], [$charset, $collation], self::TEMPLATE);
    }

    /**
     * WHAT A DRIVER WITHOUT `SHOW CREATE TABLE` (SQLite) CAN STILL BE ASKED: column names and
     * nullability, the PRIMARY KEY, and every UNIQUE / plain INDEX with its columns. NOT compared on
     * such a driver: column TYPES and DEFAULTS (affinity makes a type comparison prove nothing), the
     * engine, the charset and the collation — those are measured on a real server by
     * `verify-price002-markets-on-mysql.php`.
     *
     * @return list<string>
     */
    private static function compareWhatThisDriverCanAnswer(?string $connection, string $driver): array
    {
        $expected = GateFSchemaGuard::parse(self::expectedDdl($connection));

        self::$notes[] = "driver is '{$driver}', not mysql/mariadb: COLUMN NAMES, NULLABILITY, the "
            . 'PRIMARY KEY and every UNIQUE and plain INDEX with its columns were compared; column '
            . 'TYPES, DEFAULTS, the engine, the charset and the collation were NOT';

        $out = [];

        $live = [];
        foreach (Schema::connection($connection)->getColumns(self::TABLE) as $column) {
            $live[$column['name']] = (bool) $column['nullable'];
        }

        foreach (array_diff(array_keys($expected['columns']), array_keys($live)) as $missing) {
            $out[] = "column `{$missing}` is MISSING from the live table";
        }
        foreach (array_diff(array_keys($live), array_keys($expected['columns'])) as $extra) {
            $out[] = "column `{$extra}` exists on the live table but not in the measured structure "
                . 'of this migration';
        }
        foreach ($expected['columns'] as $name => $want) {
            if (! array_key_exists($name, $live) || $live[$name] === (bool) $want['nullable']) {
                continue;
            }
            $out[] = sprintf(
                'column `%s` nullability: this migration creates it %s, the live table has it %s',
                $name,
                $want['nullable'] ? 'NULLABLE' : 'NOT NULL',
                $live[$name] ? 'NULLABLE' : 'NOT NULL'
            );
        }

        $liveKeys = ['primary' => null, 'unique' => [], 'index' => []];
        foreach (Schema::connection($connection)->getIndexes(self::TABLE) as $index) {
            $columns = array_values((array) $index['columns']);

            if ($index['primary']) {
                $liveKeys['primary'] = $columns;

                continue;
            }

            $liveKeys[$index['unique'] ? 'unique' : 'index'][(string) $index['name']] = $columns;
        }

        if (($expected['primary'] ?? null) !== $liveKeys['primary']) {
            $out[] = 'PRIMARY KEY: this migration creates (' . implode(', ', $expected['primary'] ?? [])
                . '), the live table has (' . implode(', ', $liveKeys['primary'] ?? []) . ')';
        }

        foreach (['unique' => 'UNIQUE KEY', 'index' => 'INDEX'] as $bucket => $label) {
            foreach ($expected[$bucket] as $name => $columns) {
                if (! isset($liveKeys[$bucket][$name])) {
                    $out[] = "{$label} `{$name}` (" . implode(', ', $columns) . ') is MISSING from the live table';

                    continue;
                }
                if ($liveKeys[$bucket][$name] !== $columns) {
                    $out[] = "{$label} `{$name}`: this migration creates it over (" . implode(', ', $columns)
                        . '), the live table covers (' . implode(', ', $liveKeys[$bucket][$name]) . ')';
                }
            }
            foreach ($liveKeys[$bucket] as $name => $columns) {
                if (! isset($expected[$bucket][$name])) {
                    $out[] = "{$label} `{$name}` (" . implode(', ', $columns) . ') exists on the live table '
                        . 'but not in the measured structure of this migration';
                }
            }
        }

        return array_values($out);
    }

    /**
     * @param  list<string>  $differences
     * @param  list<string>  $notes
     */
    private static function refusal(array $differences, array $notes): string
    {
        $lines = [];
        $lines[] = sprintf(
            'PRICE-002 STOPPED: `%s` already exists but it is NOT the table this migration creates.',
            self::TABLE
        );
        $lines[] = '';
        $lines[] = 'Nothing was created, altered or dropped, and this migration was NOT recorded.';
        $lines[] = '';
        $lines[] = sprintf('%d disagreement%s:', count($differences), count($differences) === 1 ? '' : 's');

        foreach ($differences as $i => $difference) {
            $lines[] = sprintf('  %2d. %s', $i + 1, $difference);
        }

        if ($notes !== []) {
            $lines[] = '';
            $lines[] = 'What the comparison did and did not cover:';
            foreach ($notes as $note) {
                $lines[] = '  - ' . $note;
            }
        }

        $lines[] = '';
        $lines[] = 'HOW TO RECONCILE IT: this table names the markets a MERCHANT sells into, and '
            . '`price_lists.market_id` points at its rows. Read both tables FIRST. Dropping this one '
            . 'would not error -- it would quietly return every market-specific price row to the '
            . 'store-wide rate, which is the same silent re-pricing a reversible-looking `down()` on a '
            . 'pricing table produced here before: two GATE F drafts dropped a column because it '
            . 'existed and a rollback destroyed 45 real `cost_price` values.';

        return implode("\n", $lines);
    }
}
