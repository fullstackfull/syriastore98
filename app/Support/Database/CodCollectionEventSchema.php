<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * `P04-COD-01` / `GAP-1409` — THE MEASURED STRUCTURE OF `cod_collection_events`, AND ITS GUARD.
 * =================================================================================================
 *
 * The owner authorised, on 2026-12-04: *"Development and test preparation of the COD
 * collection-evidence table and surface is authorized. No production execution is authorized."*
 * Nothing in this file runs a migration anywhere; it only answers whether a table that is already
 * there is the one `2026_12_04_000100_create_cod_collection_events_table` creates.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THIS IS NOT A 16TH ENTRY IN `GateFProductionSchema` — THE `ORD-008` CASE, AGAIN
 * -------------------------------------------------------------------------------------------------
 *
 * The two look alike and the AUTHORITY is opposite:
 *
 *   - `GateFProductionSchema` holds a **MEASUREMENT OF PRODUCTION**. Its 15 tables exist on the live
 *     server with live data, the migrations must be a no-op there, and on any disagreement the
 *     production structure wins. It is asserted verbatim against `docs/GATE-F-VERIFIED-SCHEMA.md`,
 *     so adding a table production does not have would break that ratchet AND misrepresent where
 *     the DDL came from.
 *   - This holds a **MEASUREMENT OF WHAT THIS REPOSITORY'S OWN MIGRATION PRODUCES**.
 *     `cod_collection_events` exists in production **by decision D-15** — `docs/GATE-F-VERIFIED-SCHEMA.md`
 *     §5 measured its absence — and must not until an owner decides. The authority here is the
 *     migration.
 *
 * `App\Support\Database\OrderFulfilmentStageSchema` is the same shape for the same reason and is
 * what this file follows. **The COMPARISON is not re-implemented**: it is
 * {@see GateFSchemaGuard::differencesFrom()}, which is public for exactly this, because both sides go
 * through the same parser and that is what removes every server-version quirk (integer display
 * widths, `current_timestamp()` versus `CURRENT_TIMESTAMP`, a column collation printed only when it
 * differs from the table's) from the diff. A second comparator written beside it would have to
 * re-learn each of those normalisations, wrongly, once per quirk — the duplicated-brace-walk hazard
 * CLAUDE.md records.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHERE THE DDL CAME FROM, AND WHY TWO CONSTANTS RATHER THAN ONE
 * -------------------------------------------------------------------------------------------------
 *
 * {@see MEASURED} is the verbatim `SHOW CREATE TABLE cod_collection_events` of a throwaway MariaDB
 * **10.11.14** database on which this migration's own `up()` had just run, on 2026-12-04. It is a
 * measurement, not a transcription of the migration: CLAUDE.md records that *the migrations are not
 * the schema, and a migration's WORDING is not its column*. Do not edit it by hand — re-measure with
 * `tests/Support/Security/bin/verify-cod-collection-events-migration-on-mysql.php`.
 *
 * {@see TEMPLATE} is that text with the table's charset and collation as tokens, because those two
 * are **DEPLOYER CONFIGURATION AND NOT STRUCTURE**: `config/database.php` reads them from
 * `DB_CHARSET` / `DB_COLLATION` and Laravel emits whatever is configured, so a literal would make
 * this guard refuse a correctly built table in any environment that sets either — a guard that cries
 * wolf and then gets suppressed.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ONE THING THIS GUARD CATCHES THAT NO OTHER INSTRUMENT HERE CAN
 * -------------------------------------------------------------------------------------------------
 *
 * `collected_at` is the FIRST `timestamp NOT NULL` column in the table and carries no explicit
 * default. On a server with `explicit_defaults_for_timestamp` **OFF** — the default on MySQL 5.7 and
 * on MariaDB before 10.10 — MySQL promotes exactly that column to
 * `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`, so **any later UPDATE of the row rewrites
 * the time the cash changed hands**: the one field reconciliation keys on, falsified by an unrelated
 * edit, with no error anywhere. `MEASURED` records the column as clean, `GateFSchemaGuard` compares
 * on-update expressions, and the migration asserts this guard **after** its own `Schema::create()` —
 * so a server that would mangle the shape is reported, naming the column, instead of migrated. The
 * remedy is one server setting, not a column change.
 *
 * @see \App\Services\CodCollectionService  the write rules and the single read
 * @see \App\Services\CodSettlementRule     what the presence of this table unlocks
 */
final class CodCollectionEventSchema
{
    public const TABLE = 'cod_collection_events';

    /**
     * Verbatim `SHOW CREATE TABLE` from MariaDB 10.11.14, 2026-12-04, on a throwaway database this
     * migration's `up()` had just run against. Do not edit by hand: re-measure.
     */
    public const MEASURED = <<<'SQL'
CREATE TABLE `cod_collection_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `store_id` bigint(20) unsigned NOT NULL,
  `collector_type` varchar(32) NOT NULL,
  `collector_id` bigint(20) unsigned NOT NULL,
  `amount` decimal(15,2) NOT NULL,
  `collected_at` timestamp NOT NULL,
  `evidence` text NOT NULL,
  `recorded_by` bigint(20) unsigned NOT NULL,
  `recorded_by_type` varchar(20) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cod_collection_events_order_id_unique` (`order_id`),
  KEY `cod_collection_events_store_collected_index` (`store_id`,`collected_at`),
  KEY `cod_collection_events_collector_index` (`collector_type`,`collector_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    /** {@see MEASURED} with the two deployer-configured values as tokens. See the class docblock. */
    private const TEMPLATE = <<<'SQL'
CREATE TABLE `cod_collection_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `store_id` bigint(20) unsigned NOT NULL,
  `collector_type` varchar(32) NOT NULL,
  `collector_id` bigint(20) unsigned NOT NULL,
  `amount` decimal(15,2) NOT NULL,
  `collected_at` timestamp NOT NULL,
  `evidence` text NOT NULL,
  `recorded_by` bigint(20) unsigned NOT NULL,
  `recorded_by_type` varchar(20) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cod_collection_events_order_id_unique` (`order_id`),
  KEY `cod_collection_events_store_collected_index` (`store_id`,`collected_at`),
  KEY `cod_collection_events_collector_index` (`collector_type`,`collector_id`)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collation}
SQL;

    /** @var list<string> what the last comparison covered, and what it deliberately did not */
    private static array $notes = [];

    /**
     * Refuse to continue unless the live table is the one this migration creates.
     *
     * **IT CHANGES NOTHING.** It does not alter, drop or "repair" the table: the two GATE F drafts
     * that dropped a column *because* it existed destroyed 45 real `products.cost_price` values on
     * rollback, and these rows are evidence that cash was collected.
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
     * Every disagreement between the live table and the measured structure.
     *
     * Empty when compatible, and empty when the table is absent — there is then nothing to compare
     * and the caller is about to create it.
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

        /*
         * ONE CALL, BOTH DRIVERS. `differencesFrom()` compares deeply on mysql/mariadb and falls
         * back to COLUMN NAMES on any other driver, saying so in its own notes -- a deep comparison
         * on a driver with type affinity would prove nothing. So nothing here re-implements either
         * half.
         */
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

        $driver = Schema::connection($connection)->getConnection()->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            /*
             * AND ON SUCH A DRIVER, THE ONE INTEGRITY GUARANTEE THIS TABLE MAKES IS STILL ASKED.
             *
             * `differencesFrom()` stops at column names off MySQL, which is honest about types.
             * But the unique key on `order_id` is not an optimisation: it is the REPLAY AND
             * DUPLICATE-COLLECTION guard the owner's ruling names, and `CodCollectionService::
             * record()` relies on the write FAILING to report a second collection. A table built
             * without it would accept two full settlements for one order and every rule above it
             * would still read as working. `getIndexes()` reports it on SQLite -- measured -- so it
             * is checkable here, and this is a dozen lines for one claim rather than a second copy
             * of the whole comparator.
             */
            self::$notes[] = 'the UNIQUE key on `order_id` was compared as well, because on this '
                . 'driver it is the one integrity guarantee that is both checkable and load-bearing';

            $unique = [];

            foreach (Schema::connection($connection)->getIndexes(self::TABLE) as $index) {
                if (! $index['unique'] || $index['primary']) {
                    continue;
                }

                $unique[(string) $index['name']] = array_values((array) $index['columns']);
            }

            $name = 'cod_collection_events_order_id_unique';

            if (! isset($unique[$name])) {
                $differences[] = "UNIQUE KEY `{$name}` (order_id) is MISSING from the live table -- "
                    . 'it is the replay and duplicate-collection guard, not an optimisation, and '
                    . 'without it one order can carry two full settlements';
            } elseif ($unique[$name] !== ['order_id']) {
                $differences[] = "UNIQUE KEY `{$name}`: this migration creates it over (order_id), "
                    . 'the live table covers (' . implode(', ', $unique[$name]) . '). A pair '
                    . 'including `store_id` admits one more row than this does -- another store '
                    . "writing an event against this order under its own store_id";
            }
        }

        return array_values($differences);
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
     * @param  list<string>  $differences
     * @param  list<string>  $notes
     */
    private static function refusal(array $differences, array $notes): string
    {
        $lines = [];
        $lines[] = sprintf(
            'P04-COD-01 STOPPED: `%s` is not the table this migration creates.',
            self::TABLE
        );
        $lines[] = '';
        $lines[] = 'Nothing was created, altered or dropped. If the table was absent a moment ago, '
            . 'this migration built it and the SERVER changed the shape -- read the first '
            . 'disagreement: `collected_at` acquiring an ON UPDATE means '
            . '`explicit_defaults_for_timestamp` is OFF on this server, which would let any later '
            . 'UPDATE rewrite the time the cash changed hands. Turn that setting ON; do not change '
            . 'the column.';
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
        $lines[] = 'These rows are evidence that cash was collected. Reconcile the table by hand, '
            . 'with a backup; this guard will not touch it.';

        return implode("\n", $lines);
    }
}
