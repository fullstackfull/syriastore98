<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * `ORD-008` — THE MEASURED STRUCTURE OF `order_fulfilment_stages`, AND THE GUARD THAT ENFORCES IT.
 * =================================================================================================
 *
 * The owner authorised, on 2026-11-30: *"Authorize migration promotion into the normal development
 * and test migration sequence. Verify fresh installation, upgrade compatibility, rollback safety,
 * existing order integrity and backward API compatibility on real MySQL/MariaDB. **Production
 * migration execution is NOT authorized.**"* Nothing in this file runs a migration anywhere; it only
 * answers whether a table that is already there is the one
 * `2026_11_29_000100_create_order_fulfilment_stages_table` creates.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS NOT A 16TH ENTRY IN `GateFProductionSchema`
 * -------------------------------------------------------------------------------------------------
 *
 * The two look alike and the AUTHORITY is opposite, which is the whole reason they are separate
 * files:
 *
 *   - `GateFProductionSchema` holds a **MEASUREMENT OF PRODUCTION**. Its 15 tables already exist on
 *     the live server with live data, the migrations must be a no-op there, and on any disagreement
 *     *"THE PRODUCTION STRUCTURE IS THE AUTHORITY, not this repository"*. It is asserted verbatim
 *     against `docs/GATE-F-VERIFIED-SCHEMA.md` by `GateFProductionSchemaFidelityTest`, so adding a
 *     table production does not have would both break that ratchet and misrepresent where the DDL
 *     came from.
 *   - This holds a **MEASUREMENT OF WHAT THIS REPOSITORY'S OWN MIGRATION PRODUCES**.
 *     `order_fulfilment_stages` does not exist in production and must not until an owner decides.
 *     The authority here is the migration, and `Ord008MigrationPromotionTest` asserts the two cannot
 *     drift apart.
 *
 * The COMPARISON is shared, deliberately — {@see GateFSchemaGuard::differencesFrom()} — because both
 * sides go through the same parser, which is what removes every server-version quirk (integer display
 * widths, `current_timestamp()` versus `CURRENT_TIMESTAMP`, a column collation printed only when it
 * differs from the table's) from the diff. A second comparator written beside that one would have to
 * re-learn each of those normalisations, wrongly, once per quirk.
 *
 * -------------------------------------------------------------------------------------------------
 * WHERE THE DDL CAME FROM, AND WHY TWO CONSTANTS RATHER THAN ONE
 * -------------------------------------------------------------------------------------------------
 *
 * {@see MEASURED} is the verbatim `SHOW CREATE TABLE order_fulfilment_stages` of a throwaway MariaDB
 * **10.11.14** database that `php artisan migrate` had just built from zero on 2026-11-30. It is a
 * measurement, not a transcription of the migration: CLAUDE.md records that *the migrations are not
 * the schema, and a migration's WORDING is not its column*.
 *
 * {@see TEMPLATE} is that same text with the table's charset and collation as tokens, because those
 * two are **DEPLOYER CONFIGURATION AND NOT STRUCTURE**. `config/database.php` reads them from
 * `DB_CHARSET` / `DB_COLLATION` (defaulting to `utf8mb4` / `utf8mb4_unicode_ci`) and Laravel emits
 * whatever is configured into the `CREATE TABLE`. Measured in both directions on 2026-11-30: a
 * database whose own default collation is `utf8mb4_general_ci` still receives a table at
 * `utf8mb4_unicode_ci`, because the connection's configured value — not the database default — is
 * what Laravel writes. So a literal would make this guard REFUSE a correctly built table in any
 * environment that sets `DB_COLLATION`, which is a guard that cries wolf and then gets suppressed.
 * Substituting the live connection's own values instead keeps the question exactly right: *is this
 * the table `Schema::create()` would build HERE?* A column carrying a collation that differs from the
 * table's is still caught, because `SHOW CREATE TABLE` prints such a column's collation explicitly
 * and the parser resolves an ABSENT one to the table's.
 *
 * `ENGINE` is NOT tokenised and is compared: `config/database.php` sets `'engine' => null`, so the
 * server default decides, and a `MyISAM` table would silently have no transactions.
 */
final class OrderFulfilmentStageSchema
{
    public const TABLE = 'order_fulfilment_stages';

    /**
     * Verbatim `SHOW CREATE TABLE` from MariaDB 10.11.14, 2026-11-30, on a database `php artisan
     * migrate` had just built from zero. Do not edit by hand: re-measure.
     */
    public const MEASURED = <<<'SQL'
CREATE TABLE `order_fulfilment_stages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `order_id` bigint(20) unsigned NOT NULL,
  `stage` varchar(32) NOT NULL,
  `warehouse_id` bigint(20) unsigned DEFAULT NULL,
  `picked_at` timestamp NULL DEFAULT NULL,
  `packed_at` timestamp NULL DEFAULT NULL,
  `recorded_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_fulfilment_stages_order_unique` (`store_id`,`order_id`),
  KEY `order_fulfilment_stages_store_id_index` (`store_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    /** {@see MEASURED} with the two deployer-configured values as tokens. See the class docblock. */
    private const TEMPLATE = <<<'SQL'
CREATE TABLE `order_fulfilment_stages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `order_id` bigint(20) unsigned NOT NULL,
  `stage` varchar(32) NOT NULL,
  `warehouse_id` bigint(20) unsigned DEFAULT NULL,
  `picked_at` timestamp NULL DEFAULT NULL,
  `packed_at` timestamp NULL DEFAULT NULL,
  `recorded_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_fulfilment_stages_order_unique` (`store_id`,`order_id`),
  KEY `order_fulfilment_stages_store_id_index` (`store_id`)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collation}
SQL;

    /** @var list<string> what the last comparison covered, and what it deliberately did not */
    private static array $notes = [];

    /**
     * REFUSE TO CONTINUE unless an existing `order_fulfilment_stages` really is the one this
     * repository's migration creates.
     *
     * Call it from the migration's `up()` INSTEAD of returning early on `Schema::hasTable()` alone.
     * `hasTable()` answers *"is there something by this name"*; a migration needs *"is it the table I
     * would have created"*. Conflating the two records the migration as **Ran** against a structure
     * nobody verified, so the wrong schema becomes permanent AND invisible — `GateFSchemaGuard`'s
     * opening paragraph, and `ThemeSchemaGuard`'s measured defect on MariaDB 10.11.14 (MySQL DDL is
     * not transactional, so an interrupted `migrate` commits the `CREATE TABLE`, loses the
     * constraints, and the blind early return then reports `DONE` in 0.54ms).
     *
     * THROWING IS THE SAFE OUTCOME: nothing is created, altered or dropped, the migration is NOT
     * recorded, and `migrate` stops with a field-by-field account a human can act on. It never
     * "repairs" the table — the two GATE F drafts that dropped a column *because* it existed
     * destroyed 45 real `cost_price` values on rollback, and this table's rows are a merchant's own
     * record of physical work.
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
     * and empty when the table is absent — there is then nothing to check and the caller is about to
     * create it.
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
                'the structure this migration creates'
            );

            self::$notes = GateFSchemaGuard::notes();
            self::$notes[] = 'table CHARSET and COLLATION were taken from this connection\'s own '
                . 'configuration (DB_CHARSET / DB_COLLATION), because Laravel writes the configured '
                . 'value rather than the database default -- measured in both directions';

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
     * WHAT A DRIVER WITHOUT `SHOW CREATE TABLE` CAN STILL BE ASKED, AND IT IS MORE THAN GATE F ASKS.
     *
     * `GateFSchemaGuard` compares COLUMN NAMES ONLY off the production driver, and for its tables
     * that is the honest limit: their guarantees are decimal scales and foreign keys, and SQLite
     * reports neither usefully — type affinity means `decimal(15,2)` is a suggestion, and
     * `PRAGMA index_list` does not report the index InnoDB auto-creates for a foreign key, which is
     * exactly why `ThemeSchemaGuard` exempts SQLite outright.
     *
     * THIS TABLE IS DIFFERENT IN THE ONE WAY THAT MATTERS: it has **no foreign keys at all** (the
     * migration's header gives the reason) and its unique key is created EXPLICITLY rather than as a
     * side effect of one. Measured on 2026-11-30: `Schema::getIndexes()` on SQLite returns
     * `order_fulfilment_stages_order_unique` with columns `(store_id, order_id)` and `unique: true`,
     * `order_fulfilment_stages_store_id_index` with `(store_id)`, and the primary key on `(id)`. So
     * the integrity guarantee this table actually makes — one stage row per order per store, which
     * `OrderFulfilment::record()`'s `upsert()` conflicts on — IS checkable here, and the suite
     * therefore exercises this guard instead of skipping it.
     *
     * NOT compared, and stated rather than implied: column TYPES and DEFAULTS (affinity), the engine,
     * the charset and the collation. Those are measured on a real server by
     * `tests/Support/Security/bin/verify-ord008-migration-on-mysql.php`.
     *
     * @return list<string>
     */
    private static function compareWhatThisDriverCanAnswer(?string $connection, string $driver): array
    {
        $expected = GateFSchemaGuard::parse(self::expectedDdl($connection));

        self::$notes[] = "driver is '{$driver}', not mysql/mariadb: COLUMN NAMES, NULLABILITY, the "
            . 'PRIMARY KEY and every UNIQUE and plain INDEX with its columns were compared; column '
            . 'TYPES, DEFAULTS, the engine, the charset and the collation were NOT -- a type '
            . 'comparison on a driver with affinity would prove nothing';

        $out = [];

        // --- columns, by name and nullability
        $live = [];
        foreach (Schema::connection($connection)->getColumns(self::TABLE) as $column) {
            $live[$column['name']] = (bool) $column['nullable'];
        }

        foreach (array_diff(array_keys($expected['columns']), array_keys($live)) as $missing) {
            $out[] = "column `{$missing}` is MISSING from the live table";
        }
        foreach (array_diff(array_keys($live), array_keys($expected['columns'])) as $extra) {
            $out[] = "column `{$extra}` exists on the live table but not in the structure this "
                . 'migration creates';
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

        // --- keys. The primary key is reported by this driver as an index flagged `primary`.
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
                    $out[] = "{$label} `{$name}` (" . implode(', ', $columns) . ') is MISSING from the live table'
                        . ($bucket === 'unique'
                            ? ' -- a unique key is an INTEGRITY GUARANTEE, not an optimisation, and this '
                                . 'one is what `OrderFulfilment::record()`\'s upsert() conflicts on'
                            : '');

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
                        . 'but not in the structure this migration creates';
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
            'ORD-008 STOPPED: `%s` already exists but it is NOT the table this migration creates.',
            self::TABLE
        );
        $lines[] = '';
        $lines[] = 'Nothing was created, altered or dropped, and this migration was NOT recorded -- so '
            . '`migrate:status` keeps telling the truth and the table can still be reconciled.';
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
        $lines[] = 'HOW TO RECONCILE IT, and the order matters. This table holds a MERCHANT\'S OWN RECORD '
            . 'of physical work -- which parcels were picked and packed, and when -- and nothing '
            . 'reconstructs that from anywhere else, because the workflow deliberately never writes '
            . '`orders`. So: read the rows FIRST. If they are worth keeping, add the missing objects by '
            . 'hand and migrate again. Only drop the table if it holds nothing. Two GATE F drafts dropped '
            . 'a column *because* it existed and a rollback destroyed 45 real `cost_price` values; this '
            . 'guard refuses rather than repeat it.';

        return implode("\n", $lines);
    }
}
