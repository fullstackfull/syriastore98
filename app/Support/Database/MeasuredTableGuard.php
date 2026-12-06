<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * THE SHARED COMPARISON BETWEEN A LIVE TABLE AND THE STRUCTURE ONE OF THIS REPOSITORY'S OWN
 * MIGRATIONS PRODUCES.
 * =================================================================================================
 *
 * Three classes already do this privately — {@see OrderShipmentSchema},
 * {@see OrderFulfilmentStageSchema} and the `cod_collection_events` guard — and each carries its own
 * copy of the driver-limited comparison. **This class exists so a fourth does not.** CLAUDE.md
 * records the cost of a second copy of a structural walk in the sharpest possible terms: a duplicate
 * brace walk was *wrong AND passing*, truncating 85 methods and 157,827 characters of `app/` that
 * nothing ever scanned. A comparator that silently reports "compatible" is the same failure with a
 * schema instead of a method body.
 *
 * **IT DOES NOT CONVERT THE THREE PREDECESSORS, AND THAT IS A STATED RESIDUAL RATHER THAN AN
 * OVERSIGHT.** Each of them is pinned by its own ratchet (`OrderShipmentTablesPromotedTest` and its
 * siblings) against its own refusal wording, so rewriting them is a change to three green guards for
 * no behavioural gain — the same argument CLAUDE.md makes for not converting a line-keyed inventory
 * that is already safe: *"converting something already safe is wasted risk"*. A later slice touching
 * one of them for its own reasons should move it here.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IT IS **NOT**: A MEASUREMENT OF PRODUCTION
 * -------------------------------------------------------------------------------------------------
 *
 * {@see GateFProductionSchema} holds a measurement of PRODUCTION, where the live structure is the
 * authority and the migration must be a no-op. This holds the opposite: a measurement of what this
 * repository's own migration produces, where the MIGRATION is the authority because the table exists
 * in no production database and must not until an owner decides. Putting such a table in the GATE F
 * class would break `GateFProductionSchemaFidelityTest`'s verbatim ratchet AND misrepresent where
 * the DDL came from.
 *
 * The comparison itself is shared with GATE F on purpose — {@see GateFSchemaGuard::differencesFrom()}
 * — because both sides go through one parser, which is what removes every server-version quirk
 * (integer display widths, `current_timestamp()` versus `CURRENT_TIMESTAMP`, a column collation
 * printed only when it differs from the table's) from the diff.
 */
final class MeasuredTableGuard
{
    /** @var list<string> what the last comparison covered, and what it deliberately did not */
    private static array $notes = [];

    /**
     * REFUSE TO CONTINUE unless an existing table is the one the named migration creates.
     *
     * THROWING IS THE SAFE OUTCOME: nothing is created, altered or dropped, the migration is NOT
     * recorded, and `migrate` stops with a field-by-field account a human can act on. It never
     * "repairs" the table — two of the original GATE F drafts dropped a column *because* it existed
     * and a rollback destroyed 45 real `products.cost_price` values.
     *
     * @param  string  $requirement  the id a reader should look up, e.g. `INV-002`
     * @param  string  $measured     the verbatim `SHOW CREATE TABLE` this migration was measured to produce
     * @param  string  $reconcile    what a human must do, in the words of the table's own risk
     *
     * @throws RuntimeException naming every disagreement
     */
    public static function assertCompatible(
        string $requirement,
        string $table,
        string $measured,
        string $reconcile,
        ?string $connection = null
    ): void {
        $differences = self::differences($table, $measured, $connection);

        if ($differences === []) {
            return;
        }

        throw new RuntimeException(self::refusal($requirement, $table, $differences, self::$notes, $reconcile));
    }

    /**
     * Every disagreement between the live table and the measured structure.
     *
     * Empty when compatible, and empty when the table is ABSENT — there is then nothing to check and
     * the caller is about to create it. The note says which of the two it was, because "no
     * differences" and "nothing was compared" are different facts and a caller that cannot tell them
     * apart is the vacuous-guard failure this class is here to avoid.
     *
     * @return list<string>
     */
    public static function differences(string $table, string $measured, ?string $connection = null): array
    {
        self::$notes = [];

        if (! Schema::connection($connection)->hasTable($table)) {
            self::$notes[] = 'the table does not exist, so there was nothing to compare: the caller '
                . 'is about to create it';

            return [];
        }

        $driver = Schema::connection($connection)->getConnection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $differences = GateFSchemaGuard::differencesFrom(
                self::expectedDdl($measured, $connection),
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

        return self::compareWhatThisDriverCanAnswer($table, $measured, $connection, $driver);
    }

    /** @return list<string> */
    public static function notes(): array
    {
        return self::$notes;
    }

    /**
     * The measured text with the two DEPLOYER-CONFIGURED values substituted.
     *
     * `config/database.php` reads charset and collation from `DB_CHARSET` / `DB_COLLATION`, Laravel
     * emits whatever is configured, and measured in both directions on 2026-11-30 a database whose
     * own default collation is `utf8mb4_general_ci` still receives a table at `utf8mb4_unicode_ci`.
     * A literal would make this guard REFUSE a correctly built table in any environment that sets
     * either, which is a guard that cries wolf and then gets suppressed.
     *
     * `ENGINE` is NOT tokenised and IS compared: `config/database.php` sets `'engine' => null`, so
     * the server default decides, and a `MyISAM` table would silently have no transactions.
     */
    public static function expectedDdl(string $measured, ?string $connection = null): string
    {
        $name = $connection ?? (string) config('database.default');
        $config = (array) config('database.connections.' . $name, []);

        return preg_replace(
            '/DEFAULT CHARSET=\S+ COLLATE=\S+$/',
            'DEFAULT CHARSET=' . (string) ($config['charset'] ?? 'utf8mb4')
                . ' COLLATE=' . (string) ($config['collation'] ?? 'utf8mb4_unicode_ci'),
            $measured
        ) ?? $measured;
    }

    /**
     * WHAT A DRIVER WITHOUT `SHOW CREATE TABLE` CAN STILL BE ASKED.
     *
     * COLUMN NAMES, NULLABILITY, the PRIMARY KEY and every UNIQUE and plain INDEX with its columns.
     * NOT compared, and stated rather than implied: column TYPES, DEFAULTS, UNSIGNEDNESS, the
     * engine, the charset and the collation — a type comparison on a driver with affinity would
     * prove nothing, and UNSIGNEDNESS in particular is invisible here, which is why a quantity
     * column's sign is checked in PHP by its writer and on a real server by a harness.
     *
     * @return list<string>
     */
    private static function compareWhatThisDriverCanAnswer(
        string $table,
        string $measured,
        ?string $connection,
        string $driver
    ): array {
        $expected = GateFSchemaGuard::parse(self::expectedDdl($measured, $connection));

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
    private static function refusal(
        string $requirement,
        string $table,
        array $differences,
        array $notes,
        string $reconcile
    ): string {
        $lines = [];
        $lines[] = sprintf(
            '%s STOPPED: `%s` already exists but it is NOT the table this migration creates.',
            $requirement,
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
        $lines[] = 'HOW TO RECONCILE IT: ' . $reconcile;

        return implode("\n", $lines);
    }
}
