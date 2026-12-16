<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * `PRICE-002` — THE MEASURED STRUCTURE OF `price_lists`, AND THE GUARD THAT ENFORCES IT.
 * =================================================================================================
 *
 * The owner lifted the J18 / GAP-346 reservation on 2026-12-12 and authorised the first-party
 * price-list vertical, *"additive dev/test schema + migrations; PRODUCTION migration execution is
 * NOT authorized."* Nothing in this file runs a migration anywhere; it answers whether a
 * `price_lists` that is already there is the one
 * `2026_12_12_000100_create_price_lists_table` creates.
 *
 * THE SAME AUTHORITY AS `OrderFulfilmentStageSchema`, AND OPPOSITE TO `GateFProductionSchema`:
 * `price_lists` does NOT exist in production and must not until an owner decides, so the expected
 * structure here is a MEASUREMENT OF WHAT THIS REPOSITORY'S OWN MIGRATION PRODUCES, not of
 * production. The COMPARISON is shared — {@see GateFSchemaGuard::differencesFrom()} — so every
 * server-version quirk (integer display widths, `current_timestamp()` spelling, a column collation
 * printed only when it differs from the table's) is normalised by the one parser rather than
 * re-learned here.
 *
 * {@see MEASURED} is the verbatim `SHOW CREATE TABLE price_lists` of a throwaway MariaDB 10.11.14
 * database `php artisan migrate` had just built from zero on 2026-12-12
 * (`tests/Support/Security/bin/verify-price002-migration-on-mysql.php`). {@see TEMPLATE} is that
 * text with the deployer-configured charset and collation as tokens, for the reason
 * `OrderFulfilmentStageSchema` gives: Laravel writes the connection's configured `DB_CHARSET` /
 * `DB_COLLATION` into the `CREATE TABLE`, not the database default, so a literal would make this
 * guard refuse a correctly built table wherever `DB_COLLATION` is set.
 *
 * -------------------------------------------------------------------------------------------------
 * TWO ACCEPTED SHAPES, AND WHY ONE WOULD HAVE BEEN A TRAP
 * -------------------------------------------------------------------------------------------------
 * `PRICE-002`'s market axis arrives as a SECOND migration
 * (`2026_12_15_000200_add_market_to_price_lists`) that adds `market_id`, so between the two there are
 * legitimately two correct structures for this table and a guard that knows one of them refuses the
 * other. Both failure directions are real and both were reasoned through before this was written:
 *
 *   - KNOW ONLY THE PRE-MARKET SHAPE and a database already carrying `market_id` — a tree migrated
 *     after the axis landed, then re-pointed at a fresh `migrations` table — is refused with
 *     *"column `market_id` exists on the live table but not in the measured structure"*, which is a
 *     correctly built table being told it is wrong.
 *   - KNOW ONLY THE POST-MARKET SHAPE and the ORDER breaks it instead: `000100`'s `assertCompatible()`
 *     runs BEFORE `000200` has added the column, so a database holding the pre-market table is
 *     refused for lacking a column the very next migration is about to add.
 *
 * So {@see acceptedTemplates()} names BOTH, each with the reason it is accepted, and
 * {@see differences()} reports a disagreement only when the live table matches NEITHER — naming which
 * shape it was closest to, so a refusal is still actionable. This is the `GATE F` discipline applied
 * to a table that is mid-evolution rather than frozen.
 */
final class PriceListSchema
{
    public const TABLE = 'price_lists';

    /**
     * Verbatim `SHOW CREATE TABLE` from MariaDB 10.11.14, 2026-12-12, on a database `php artisan
     * migrate` had just built from zero. Do not edit by hand: re-measure with
     * `verify-price002-migration-on-mysql.php`.
     */
    public const MEASURED = <<<'SQL'
CREATE TABLE `price_lists` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `variant_id` bigint(20) unsigned NOT NULL DEFAULT 0,
  `customer_group_id` bigint(20) unsigned DEFAULT NULL,
  `unit_price` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `priority` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `price_lists_store_product_variant_index` (`store_id`,`product_id`,`variant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    /**
     * Verbatim `SHOW CREATE TABLE` from MariaDB 10.11.14, 2026-12-15, on a database `php artisan
     * migrate` had just built from zero WITH the market migration — i.e. {@see MEASURED} plus
     * `market_id`. Do not edit by hand: re-measure with `verify-price002-migration-on-mysql.php`.
     */
    public const MEASURED_WITH_MARKET = <<<'SQL'
CREATE TABLE `price_lists` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `variant_id` bigint(20) unsigned NOT NULL DEFAULT 0,
  `customer_group_id` bigint(20) unsigned DEFAULT NULL,
  `market_id` bigint(20) unsigned DEFAULT NULL,
  `unit_price` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `priority` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `price_lists_store_product_variant_index` (`store_id`,`product_id`,`variant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    /** {@see MEASURED_WITH_MARKET} with the two deployer-configured values as tokens. */
    private const TEMPLATE_WITH_MARKET = <<<'SQL'
CREATE TABLE `price_lists` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `variant_id` bigint(20) unsigned NOT NULL DEFAULT 0,
  `customer_group_id` bigint(20) unsigned DEFAULT NULL,
  `market_id` bigint(20) unsigned DEFAULT NULL,
  `unit_price` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `priority` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `price_lists_store_product_variant_index` (`store_id`,`product_id`,`variant_id`)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collation}
SQL;

    /** {@see MEASURED} with the two deployer-configured values as tokens. See the class docblock. */
    private const TEMPLATE = <<<'SQL'
CREATE TABLE `price_lists` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `variant_id` bigint(20) unsigned NOT NULL DEFAULT 0,
  `customer_group_id` bigint(20) unsigned DEFAULT NULL,
  `unit_price` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `priority` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `price_lists_store_product_variant_index` (`store_id`,`product_id`,`variant_id`)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collation}
SQL;

    /** @var list<string> what the last comparison covered, and what it deliberately did not */
    private static array $notes = [];

    /** Memoised {@see marketColumnExists()}; `null` until asked once. */
    private static ?bool $marketColumn = null;

    /**
     * DOES THIS DATABASE CARRY `price_lists.market_id`? The one place that question is asked, because
     * the hot path and the write path must agree and a second copy of a schema probe is the same
     * hazard as a second copy of a figure.
     *
     * Memoised for the process: a price is read per line per request, and a `Schema::hasColumn()` per
     * read would add a query per product on a catalogue page. A schema does not change under a running
     * process, so one answer is the right answer. On any error the answer is "no", which prices every
     * basket store-wide — the behaviour before the market axis existed, not an outage.
     *
     * **RELOAD THE WORKERS AFTER RUNNING `2026_12_15_000200`, AND THIS IS THE REASON RATHER THAN
     * TIDINESS.** "A schema does not change under a running process" is true of a schema and false of
     * a DEPLOY: a long-lived FPM or Octane worker that answered `false` before the migration ran keeps
     * answering `false` afterwards, for its whole life. An independent review of this axis traced
     * what that costs and it is not inert in either direction:
     *
     *   * READ — `rateFor()` omits the market closure, but `get()` still selects the column, so a
     *     Gulf-only row is read, scores 1 in `specificity()` and BEATS the store-wide row for every
     *     shopper of that store, whichever region they are pinned to.
     *   * WRITE — `PriceListDirectory` omits `market_id` from the insert, so a merchant saving a
     *     Gulf price in that window stores NULL, i.e. a rate that applies everywhere.
     *
     * Same store in both cases — no tenant crosses — and it ends when the worker recycles. The fix is
     * operational, not code: reload PHP-FPM / restart the queue and Octane workers after migrating.
     * Re-probing per request would cost a query per product on every catalogue page to protect a
     * window that a reload closes, so the memo stays and the deploy step is written down instead.
     */
    public static function marketColumnExists(?string $connection = null): bool
    {
        if (self::$marketColumn === null) {
            try {
                self::$marketColumn = Schema::connection($connection)->hasColumn(self::TABLE, 'market_id');
            } catch (\Throwable) {
                self::$marketColumn = false;
            }
        }

        return self::$marketColumn;
    }

    /** Test seam: forget the memoised answer. Only a migration inside one process needs this. */
    public static function forgetMarketColumnMemo(): void
    {
        self::$marketColumn = null;
    }

    /**
     * REFUSE TO CONTINUE unless an existing `price_lists` really is the one this repository's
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

        /* BOTH ACCEPTED SHAPES ARE TRIED, closest-first in the report. See the class docblock: the
           market axis arrives as a second migration, so there are two correct structures and the
           guard must refuse only a table that is NEITHER. */
        $attempts = [];

        foreach (self::acceptedTemplates() as $shape => $why) {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $found = GateFSchemaGuard::differencesFrom(
                    self::expectedDdlFor($shape, $connection),
                    self::TABLE,
                    $connection,
                    'this migration'
                );

                $notes = GateFSchemaGuard::notes();
                $notes[] = 'table CHARSET and COLLATION were taken from this connection\'s own '
                    . 'configuration (DB_CHARSET / DB_COLLATION), because Laravel writes the configured '
                    . 'value rather than the database default';
            } else {
                $notes = [];
                $found = self::compareWhatThisDriverCanAnswer($connection, $driver, $shape, $notes);
            }

            if ($found === []) {
                self::$notes = $notes;
                self::$notes[] = "the live table matches the '{$shape}' structure ({$why})";

                return [];
            }

            $attempts[$shape] = ['differences' => $found, 'notes' => $notes, 'why' => $why];
        }

        /* NEITHER matched. Report the CLOSEST shape, so the refusal names the smallest real set of
           repairs rather than the first one tried, and say that the other was also considered. */
        uasort($attempts, static fn (array $a, array $b): int => count($a['differences']) <=> count($b['differences']));
        $closest = array_key_first($attempts);

        self::$notes = $attempts[$closest]['notes'];
        self::$notes[] = sprintf(
            'the live table matched NEITHER accepted structure; the differences below are against the '
            . "closest one, '%s' (%s). The other%s considered: %s",
            $closest,
            $attempts[$closest]['why'],
            count($attempts) > 2 ? 's' : '',
            implode(', ', array_map(
                static fn (string $shape): string => "'{$shape}'",
                array_values(array_diff(array_keys($attempts), [$closest]))
            ))
        );

        return $attempts[$closest]['differences'];
    }

    /**
     * The structures this guard accepts, each with the reason it is accepted. Order is the order they
     * are tried; the REPORT is ordered by closeness, not by this.
     *
     * @return array<string, string>
     */
    public static function acceptedTemplates(): array
    {
        return [
            'with-market' => 'the current structure, PRICE-002 markets included '
                . '(2026_12_15_000200_add_market_to_price_lists has run)',
            'pre-market' => 'the structure before the market axis, which is still correct between '
                . '2026_12_12_000100 and 2026_12_15_000200 on a fresh migrate',
        ];
    }

    /** @return list<string> */
    public static function notes(): array
    {
        return self::$notes;
    }

    /**
     * The expected `CREATE TABLE` for a connection, with its configured charset and collation.
     * Defaults to the CURRENT structure (markets included) — the one a fully migrated tree has.
     */
    public static function expectedDdl(?string $connection = null): string
    {
        return self::expectedDdlFor('with-market', $connection);
    }

    /** The expected `CREATE TABLE` for one accepted shape. @see acceptedTemplates() */
    public static function expectedDdlFor(string $shape, ?string $connection = null): string
    {
        $name = $connection ?? (string) config('database.default');
        $config = (array) config('database.connections.' . $name, []);

        return self::render(
            (string) ($config['charset'] ?? 'utf8mb4'),
            (string) ($config['collation'] ?? 'utf8mb4_unicode_ci'),
            $shape
        );
    }

    /** The named template with both tokens filled in. */
    public static function render(string $charset, string $collation, string $shape = 'with-market'): string
    {
        $template = $shape === 'pre-market' ? self::TEMPLATE : self::TEMPLATE_WITH_MARKET;

        return str_replace(['{charset}', '{collation}'], [$charset, $collation], $template);
    }

    /**
     * WHAT A DRIVER WITHOUT `SHOW CREATE TABLE` (SQLite) CAN STILL BE ASKED: column names and
     * nullability, the PRIMARY KEY, and every UNIQUE / plain INDEX with its columns. NOT compared on
     * such a driver: column TYPES and DEFAULTS (affinity makes a type comparison prove nothing), the
     * engine, the charset and the collation — those are measured on a real server by
     * `verify-price002-migration-on-mysql.php`.
     *
     * @param  list<string>  $notes  filled in with what this comparison covered
     * @return list<string>
     */
    private static function compareWhatThisDriverCanAnswer(?string $connection, string $driver, string $shape = 'with-market', array &$notes = []): array
    {
        $expected = GateFSchemaGuard::parse(self::expectedDdlFor($shape, $connection));

        $notes[] = "driver is '{$driver}', not mysql/mariadb: COLUMN NAMES, NULLABILITY, the "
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
        $lines[] = 'HOW TO RECONCILE IT: this table holds a MERCHANT\'S configured prices. Read the rows '
            . 'FIRST; if they are worth keeping, add the missing objects by hand and migrate again. Only '
            . 'drop the table if it holds nothing. A reversible-looking `down()` on a pricing table is a '
            . 'loaded gun -- two GATE F drafts dropped a column because it existed and a rollback '
            . 'destroyed 45 real `cost_price` values.';

        return implode("\n", $lines);
    }
}
