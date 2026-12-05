<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * `INV-008` — THE MEASURED STRUCTURE OF `order_shipments` AND `order_shipment_lines`, AND THE GUARD.
 * =================================================================================================
 *
 * The owner's ruling of 2026-12-05 authorises *"the necessary development/test migrations"* and
 * states *"No production migration authorized."* **Nothing in this file runs a migration anywhere.**
 * It answers one question: whether a table that is already there is the one
 * `2026_12_05_000100_create_order_shipments_table` / `..._000200_create_order_shipment_lines_table`
 * creates.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THIS IS NOT AN ENTRY IN `GateFProductionSchema`, AND WHY ONE FILE COVERS TWO TABLES
 * -------------------------------------------------------------------------------------------------
 *
 * `OrderFulfilmentStageSchema`'s header sets out the first half and it holds verbatim here:
 * `GateFProductionSchema` holds a **MEASUREMENT OF PRODUCTION**, where the live structure is the
 * authority and the migration must be a no-op; this holds a **MEASUREMENT OF WHAT THIS REPOSITORY'S
 * OWN MIGRATION PRODUCES**, where the migration is the authority because the table exists in no
 * production database and must not until an owner decides. Adding a table production does not have
 * to that class would break `GateFProductionSchemaFidelityTest`'s verbatim ratchet against
 * `docs/GATE-F-VERIFIED-SCHEMA.md` AND misrepresent where the DDL came from.
 *
 * ONE FILE FOR BOTH TABLES because they are **one structure**: a shipment with no line rows is not a
 * partial shipment, the `unique(shipment_id, line_key)` on the child is what stops a single parcel
 * double-counting a line, and the over-ship bound reads the two together. Two files would let one
 * drift while the other's guard stayed green — and would duplicate
 * {@see compareWhatThisDriverCanAnswer()}, which is the hazard CLAUDE.md records for a second copy of
 * a brace walk: *the second copy was wrong AND passing*.
 *
 * The COMPARISON is shared with GATE F, deliberately — {@see GateFSchemaGuard::differencesFrom()} —
 * because both sides go through the same parser, which is what removes every server-version quirk
 * (integer display widths, `current_timestamp()` versus `CURRENT_TIMESTAMP`, a column collation
 * printed only when it differs from the table's) from the diff.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHERE THE DDL CAME FROM
 * -------------------------------------------------------------------------------------------------
 *
 * {@see SHIPMENTS_MEASURED} and {@see LINES_MEASURED} are the verbatim `SHOW CREATE TABLE` of a
 * throwaway **MariaDB 10.11.14** database on which these two migrations had just been run, on
 * 2026-12-05, by `tests/Support/Security/bin/verify-inv008-shipment-migrations-on-mysql.php`. They
 * are a MEASUREMENT, not a transcription of the migration: CLAUDE.md records that *the migrations are
 * not the schema, and a migration's WORDING is not its column* — the claim that `delivery_boys`
 * lacked both commission columns was written from a migration and refuted by a dump.
 *
 * The TEMPLATEs are that same text with the table's charset and collation as tokens, because those
 * two are **DEPLOYER CONFIGURATION AND NOT STRUCTURE**: `config/database.php` reads them from
 * `DB_CHARSET` / `DB_COLLATION`, Laravel emits whatever is configured, and measured in both
 * directions on 2026-11-30 a database whose own default collation is `utf8mb4_general_ci` still
 * receives a table at `utf8mb4_unicode_ci`. A literal would make this guard REFUSE a correctly built
 * table in any environment that sets either, which is a guard that cries wolf and then gets
 * suppressed. `ENGINE` is NOT tokenised and IS compared: `config/database.php` sets
 * `'engine' => null`, so the server default decides, and a `MyISAM` table would silently have no
 * transactions — which this slice's over-ship bound depends on.
 */
final class OrderShipmentSchema
{
    public const SHIPMENTS = 'order_shipments';
    public const LINES = 'order_shipment_lines';

    /**
     * Verbatim `SHOW CREATE TABLE order_shipments` from MariaDB 10.11.14, 2026-12-05, on a database
     * these migrations had just built. Do not edit by hand: re-measure with the harness.
     */
    public const SHIPMENTS_MEASURED = <<<'SQL'
CREATE TABLE `order_shipments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `order_id` bigint(20) unsigned NOT NULL,
  `reference` varchar(64) NOT NULL,
  `carrier` varchar(191) DEFAULT NULL,
  `tracking_number` varchar(191) DEFAULT NULL,
  `state` varchar(32) NOT NULL,
  `warehouse_id` bigint(20) unsigned DEFAULT NULL,
  `dispatched_at` timestamp NULL DEFAULT NULL,
  `delivered_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `recorded_by` bigint(20) unsigned DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_shipments_store_reference_unique` (`store_id`,`reference`),
  KEY `order_shipments_store_order_index` (`store_id`,`order_id`),
  KEY `order_shipments_store_state_index` (`store_id`,`state`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    /** Verbatim `SHOW CREATE TABLE order_shipment_lines`, same database and run. */
    public const LINES_MEASURED = <<<'SQL'
CREATE TABLE `order_shipment_lines` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `shipment_id` bigint(20) unsigned NOT NULL,
  `store_id` bigint(20) unsigned NOT NULL,
  `order_id` bigint(20) unsigned NOT NULL,
  `line_key` varchar(64) NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `variant_id` bigint(20) unsigned NOT NULL DEFAULT 0,
  `quantity` int(10) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_shipment_lines_line_unique` (`shipment_id`,`line_key`),
  KEY `order_shipment_lines_store_order_index` (`store_id`,`order_id`),
  KEY `order_shipment_lines_shipment_index` (`shipment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    /** @var list<string> what the last comparison covered, and what it deliberately did not */
    private static array $notes = [];

    /**
     * REFUSE TO CONTINUE unless an existing `order_shipments` is the one this repository creates.
     *
     * @throws RuntimeException naming every disagreement
     */
    public static function assertShipmentsCompatible(?string $connection = null): void
    {
        self::assertCompatible(self::SHIPMENTS, $connection);
    }

    /**
     * The same for `order_shipment_lines`.
     *
     * @throws RuntimeException naming every disagreement
     */
    public static function assertLinesCompatible(?string $connection = null): void
    {
        self::assertCompatible(self::LINES, $connection);
    }

    /**
     * Call it from a migration's `up()` INSTEAD of returning early on `Schema::hasTable()` alone.
     *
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
     * destroyed 45 real `cost_price` values on rollback.
     *
     * @throws RuntimeException
     */
    public static function assertCompatible(string $table, ?string $connection = null): void
    {
        $differences = self::differences($table, $connection);

        if ($differences === []) {
            return;
        }

        throw new RuntimeException(self::refusal($table, $differences, self::$notes));
    }

    /**
     * Every disagreement between the live table and the measured structure. Empty when compatible,
     * and empty when the table is absent — there is then nothing to check and the caller is about to
     * create it.
     *
     * @return list<string>
     */
    public static function differences(string $table, ?string $connection = null): array
    {
        self::$notes = [];

        if (! in_array($table, [self::SHIPMENTS, self::LINES], true)) {
            // Not an outcome a caller can produce from this repository; stated rather than silently
            // answering "compatible" for a table nobody measured.
            throw new RuntimeException('INV-008: `' . $table . '` is not one of this guard\'s two tables.');
        }

        if (! Schema::connection($connection)->hasTable($table)) {
            self::$notes[] = 'the table does not exist, so there was nothing to compare: the caller '
                . 'is about to create it';

            return [];
        }

        $driver = Schema::connection($connection)->getConnection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $differences = GateFSchemaGuard::differencesFrom(
                self::expectedDdl($table, $connection),
                $table,
                $connection,
                'this migration'
            );

            self::$notes = GateFSchemaGuard::notes();
            self::$notes[] = 'table CHARSET and COLLATION were taken from this connection\'s own '
                . 'configuration (DB_CHARSET / DB_COLLATION), because Laravel writes the configured '
                . 'value rather than the database default -- measured in both directions';

            return $differences;
        }

        return self::compareWhatThisDriverCanAnswer($table, $connection, $driver);
    }

    /** @return list<string> */
    public static function notes(): array
    {
        return self::$notes;
    }

    /** The expected `CREATE TABLE` for a connection, with its configured charset and collation. */
    public static function expectedDdl(string $table, ?string $connection = null): string
    {
        $name = $connection ?? (string) config('database.default');
        $config = (array) config('database.connections.' . $name, []);

        return self::render(
            $table,
            (string) ($config['charset'] ?? 'utf8mb4'),
            (string) ($config['collation'] ?? 'utf8mb4_unicode_ci')
        );
    }

    /** The measured text with the two deployer-configured values substituted. */
    public static function render(string $table, string $charset, string $collation): string
    {
        $measured = $table === self::SHIPMENTS ? self::SHIPMENTS_MEASURED : self::LINES_MEASURED;

        /*
         * SUBSTITUTED RATHER THAN HELD AS A SECOND TEMPLATE CONSTANT, which is a deliberate
         * departure from `OrderFulfilmentStageSchema`'s two-constant shape. That class carries
         * `MEASURED` and `TEMPLATE` as near-identical heredocs, and a duplicated structure is the
         * hazard this repository has measured eleven times over: an edit to one is an edit nobody
         * made to the other. Replacing the trailing clause of the one measured text cannot drift
         * from it, and the suite asserts that the substitution really changed something
         * (`OrderShipmentTablesPromotedTest`), so a measured text that stopped containing the
         * clause would say so instead of silently comparing a literal.
         */
        return preg_replace(
            '/DEFAULT CHARSET=\S+ COLLATE=\S+$/',
            'DEFAULT CHARSET=' . $charset . ' COLLATE=' . $collation,
            $measured
        ) ?? $measured;
    }

    /**
     * WHAT A DRIVER WITHOUT `SHOW CREATE TABLE` CAN STILL BE ASKED, AND IT IS MORE THAN GATE F ASKS.
     *
     * `GateFSchemaGuard` compares COLUMN NAMES ONLY off the production driver, and for its tables
     * that is the honest limit: their guarantees are decimal scales and foreign keys, and SQLite
     * reports neither usefully.
     *
     * THESE TWO TABLES ARE DIFFERENT IN THE ONE WAY THAT MATTERS: they have **no foreign keys at
     * all** (the migrations' headers give the reasons) and both unique keys are created EXPLICITLY
     * rather than as a side effect of one — so `Schema::getIndexes()` reports them on SQLite, and the
     * integrity guarantees these tables actually make ARE checkable here: one reference per store,
     * and one row per line per parcel, which is what stops a single parcel double-counting a line.
     * The suite therefore exercises this guard instead of skipping it.
     *
     * NOT compared, and stated rather than implied: column TYPES and DEFAULTS (affinity), the engine,
     * the charset and the collation. In particular **`quantity` being UNSIGNED is invisible here** —
     * SQLite accepts a negative integer in it, and a negative quantity is the one shape that would
     * ADD headroom to the over-ship bound. That is measured on a real server by
     * `tests/Support/Security/bin/verify-inv008-shipment-migrations-on-mysql.php`, which is also why
     * `OrderShipments::record()` refuses it in PHP rather than relying on the column.
     *
     * @return list<string>
     */
    private static function compareWhatThisDriverCanAnswer(string $table, ?string $connection, string $driver): array
    {
        $expected = GateFSchemaGuard::parse(self::expectedDdl($table, $connection));

        self::$notes[] = "driver is '{$driver}', not mysql/mariadb: COLUMN NAMES, NULLABILITY, the "
            . 'PRIMARY KEY and every UNIQUE and plain INDEX with its columns were compared; column '
            . 'TYPES, DEFAULTS, UNSIGNEDNESS, the engine, the charset and the collation were NOT -- a '
            . 'type comparison on a driver with affinity would prove nothing';

        $out = [];

        // --- columns, by name and nullability
        $live = [];
        foreach (Schema::connection($connection)->getColumns($table) as $column) {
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

        // --- keys. The primary key is reported by this driver as an index flagged `primary`.
        $liveKeys = ['primary' => null, 'unique' => [], 'index' => []];
        foreach (Schema::connection($connection)->getIndexes($table) as $index) {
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
                            ? ' -- a unique key is an INTEGRITY GUARANTEE, not an optimisation'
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
    private static function refusal(string $table, array $differences, array $notes): string
    {
        $lines = [];
        $lines[] = sprintf(
            'INV-008 STOPPED: `%s` already exists but it is NOT the table this migration creates.',
            $table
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
        $lines[] = 'HOW TO RECONCILE IT, and the order matters. These two tables hold a MERCHANT\'S OWN '
            . 'RECORD of which parcels left, with which units in them, and nothing reconstructs it from '
            . 'anywhere else -- the design deliberately never writes `orders`. A MISSING UNIQUE KEY is '
            . 'the most dangerous disagreement of all: without '
            . '`order_shipment_lines_line_unique` one parcel can hold the same line twice, so the stored '
            . 'quantity exceeds the bound the engine checked, and units that have already gone out are '
            . 'offered for shipping again. So: read the rows FIRST, add the missing objects by hand, and '
            . 'migrate again. Only drop a table if it holds nothing. Two GATE F drafts dropped a column '
            . '*because* it existed and a rollback destroyed 45 real `cost_price` values; this guard '
            . 'refuses rather than repeat it.';

        return implode("\n", $lines);
    }
}
