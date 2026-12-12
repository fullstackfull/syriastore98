<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * THE MEASURED STRUCTURE OF A TABLE **THIS REPOSITORY CREATES**, AND THE GUARD THAT ENFORCES IT.
 * =================================================================================================
 *
 * A migration must not return early on `Schema::hasTable()` alone. That answers *"is there something
 * by this name"* when the question is *"is it the table I would have created"* — so it records the
 * migration as **Ran** against a structure nobody verified, the wrong schema becomes permanent AND
 * invisible, and the migration history has become a false record. `GateFSchemaGuard`'s opening
 * paragraph states it; `ThemeSchemaGuard` measured it on MariaDB 10.11.14, where MySQL's
 * non-transactional DDL let an interrupted `migrate` commit the `CREATE TABLE`, lose the
 * constraints, and then report `DONE` in 0.54ms on the next run.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS NOT `GateFProductionSchema`, AND WHY IT IS A BASE CLASS
 * -------------------------------------------------------------------------------------------------
 *
 * The AUTHORITY is the thing that differs, and it is why GATE F's holder and this one are separate:
 *
 *   - `GateFProductionSchema` holds a **MEASUREMENT OF PRODUCTION**. Its 15 tables already exist on
 *     the live server with live data; on any disagreement *production is the authority, not this
 *     repository*. It is pinned verbatim against `docs/GATE-F-VERIFIED-SCHEMA.md`, so adding a table
 *     production does not have would both break that ratchet and misrepresent where the DDL came
 *     from.
 *   - A subclass of this holds a **MEASUREMENT OF WHAT THIS REPOSITORY'S OWN MIGRATION PRODUCES**,
 *     for a table production does not have and must not have until an owner decides.
 *
 * The COMPARISON is shared with GATE F deliberately — {@see GateFSchemaGuard::differencesFrom()} —
 * because both sides go through the same parser, which is what removes every server-version quirk
 * (integer display widths, `current_timestamp()` versus `CURRENT_TIMESTAMP`, a column collation
 * printed only when it differs from the table's) from the diff. A second comparator beside it would
 * have to re-learn each normalisation, wrongly, once per quirk.
 *
 * **AND THAT IS EXACTLY WHY THIS IS A BASE CLASS RATHER THAN A THIRD COPY.**
 * `App\Support\Database\OrderFulfilmentStageSchema` (`ORD-008`) is the first table of this kind and
 * carries its own copy of everything below. `PRD-003` and `PRD-006` add FIVE more tables. Writing
 * the walk out five more times is the hazard CLAUDE.md records for `Tests\Support\ScansPhpMethods`:
 * *a second copy of a brace walk is the same hazard as a second copy of a figure*, and there the
 * second copy was wrong AND passing. So the behaviour lives here once and a subclass supplies only
 * what is genuinely its own — its table name and its measured DDL.
 *
 * `OrderFulfilmentStageSchema` IS NOT CONVERTED BY THIS CHANGE, and the reason is merge safety
 * rather than taste: it belongs to another workstream's slice, it is pinned by
 * `Ord008MigrationPromotionTest` and by a MySQL verification script on the roster, and rewriting it
 * from a parallel lane is how two branches collide on one file. Folding it in is a one-file change
 * for whoever owns it next; the MySQL verification scripts on the roster drive this class against
 * that table's own measured DDL so the equivalence is asserted rather than asserted-in-prose.
 *
 * -------------------------------------------------------------------------------------------------
 * CHARSET AND COLLATION ARE DEPLOYER CONFIGURATION, NOT STRUCTURE
 * -------------------------------------------------------------------------------------------------
 *
 * {@see template()} returns the measured DDL with the table's charset and collation as the tokens
 * `{charset}` and `{collation}`. `config/database.php` reads them from `DB_CHARSET` / `DB_COLLATION`
 * and Laravel emits whatever is configured — measured in both directions on this project: a database
 * whose OWN default collation is `utf8mb4_general_ci` still receives a table at
 * `utf8mb4_unicode_ci`, because the connection's configured value decides. A literal would therefore
 * make the guard REFUSE a correctly built table in any environment that sets `DB_COLLATION`, which
 * is a guard that cries wolf and then gets suppressed. Substituting the live connection's own values
 * keeps the question exactly right: *is this the table `Schema::create()` would build HERE?*
 *
 * `ENGINE` is NOT tokenised and IS compared: `config/database.php` sets `'engine' => null`, so the
 * server default decides, and a MyISAM table would silently have no transactions.
 */
abstract class RepositoryTableSchema
{
    /** @var list<string> what the last comparison covered, and what it deliberately did not */
    private static array $notes = [];

    /**
     * Every table this subclass describes: `table name => verbatim SHOW CREATE TABLE`, with the
     * table charset and collation replaced by the tokens `{charset}` and `{collation}`.
     *
     * A MAP RATHER THAN ONE TABLE, because a migration that creates a parent and its children
     * creates them together and they are verified together — and because five single-table
     * subclasses would be five files whose only content is a heredoc.
     *
     * Each value is a MEASUREMENT, not a transcription of the migration: CLAUDE.md records that
     * *the migrations are not the schema, and a migration's WORDING is not its column*. Re-measure
     * rather than editing by hand.
     *
     * @return array<string,string>
     */
    abstract public static function templates(): array;

    /** @return list<string> */
    public static function tables(): array
    {
        return array_keys(static::templates());
    }

    /**
     * REFUSE TO CONTINUE unless an existing table really is the one this repository's migration
     * creates. Call it from `up()` INSTEAD of returning early on `Schema::hasTable()` alone.
     *
     * THROWING IS THE SAFE OUTCOME: nothing is created, altered or dropped, the migration is NOT
     * recorded, and `migrate` stops with a field-by-field account a human can act on. It never
     * "repairs" the table — the two GATE F drafts that dropped a column *because* it existed
     * destroyed 45 real `cost_price` values on rollback.
     *
     * @throws RuntimeException naming every disagreement
     */
    public static function assertCompatible(?string $connection = null): void
    {
        foreach (static::tables() as $table) {
            $differences = static::differences($table, $connection);

            if ($differences === []) {
                continue;
            }

            throw new RuntimeException(static::refusal($table, $differences, self::$notes));
        }
    }

    /**
     * Every disagreement between the live table and the measured structure. Empty when compatible,
     * and empty when the table is ABSENT — there is then nothing to check and the caller is about
     * to create it.
     *
     * @return list<string>
     */
    public static function differences(string $table, ?string $connection = null): array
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
                static::expectedDdl($table, $connection),
                $table,
                $connection,
                'this migration'
            );

            self::$notes = GateFSchemaGuard::notes();
            self::$notes[] = "table CHARSET and COLLATION were taken from this connection's own "
                . 'configuration (DB_CHARSET / DB_COLLATION), because Laravel writes the configured '
                . 'value rather than the database default -- measured in both directions';

            return $differences;
        }

        return static::compareWhatThisDriverCanAnswer($table, $connection, $driver);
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

        return static::render(
            $table,
            (string) ($config['charset'] ?? 'utf8mb4'),
            (string) ($config['collation'] ?? 'utf8mb4_unicode_ci')
        );
    }

    /** One entry of {@see templates()} with both tokens filled in. */
    public static function render(string $table, string $charset, string $collation): string
    {
        $template = static::templates()[$table] ?? null;

        if ($template === null) {
            throw new RuntimeException(sprintf(
                '%s does not describe a table called `%s`; it describes %s.',
                static::class,
                $table,
                implode(', ', static::tables())
            ));
        }

        return str_replace(['{charset}', '{collation}'], [$charset, $collation], $template);
    }

    /**
     * WHAT A DRIVER WITHOUT `SHOW CREATE TABLE` CAN STILL BE ASKED, AND IT IS MORE THAN GATE F ASKS.
     *
     * `GateFSchemaGuard` compares COLUMN NAMES ONLY off the production driver, and for ITS tables
     * that is the honest limit: their guarantees are decimal scales and foreign keys, and SQLite
     * reports neither usefully — type affinity makes `decimal(15,2)` a suggestion, and
     * `PRAGMA index_list` does not report the index InnoDB auto-creates for a foreign key.
     *
     * The tables this class guards are different in the one way that matters: they have **no
     * foreign keys at all** (each migration's header gives the reason) and every unique key is
     * created EXPLICITLY rather than as a side effect of one. So the integrity guarantee they
     * actually make — one membership row per product per collection, one answer per field per
     * basket line, both of which an `upsert()` conflicts on — IS checkable on SQLite, and the suite
     * therefore exercises this guard rather than skipping it.
     *
     * NOT compared, and stated rather than implied: column TYPES and DEFAULTS (affinity), the
     * engine, the charset and the collation. Those are measured on a real server.
     *
     * @return list<string>
     */
    protected static function compareWhatThisDriverCanAnswer(
        string $table,
        ?string $connection,
        string $driver
    ): array {
        $expected = GateFSchemaGuard::parse(static::expectedDdl($table, $connection));

        self::$notes[] = "driver is '{$driver}', not mysql/mariadb: COLUMN NAMES, NULLABILITY, the "
            . 'PRIMARY KEY and every UNIQUE and plain INDEX with its columns were compared; column '
            . 'TYPES, DEFAULTS, the engine, the charset and the collation were NOT -- a type '
            . 'comparison on a driver with affinity would prove nothing';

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
                    $out[] = "{$label} `{$name}` (" . implode(', ', $columns) . ') is MISSING from the '
                        . 'live table' . ($bucket === 'unique'
                            ? ' -- a unique key is an INTEGRITY GUARANTEE, not an optimisation'
                            : '');

                    continue;
                }

                if ($liveKeys[$bucket][$name] !== $columns) {
                    $out[] = "{$label} `{$name}`: this migration creates it over ("
                        . implode(', ', $columns) . '), the live table covers ('
                        . implode(', ', $liveKeys[$bucket][$name]) . ')';
                }
            }

            foreach ($liveKeys[$bucket] as $name => $columns) {
                if (! isset($expected[$bucket][$name])) {
                    $out[] = "{$label} `{$name}` (" . implode(', ', $columns) . ') exists on the live '
                        . 'table but not in the measured structure of this migration';
                }
            }
        }

        return array_values($out);
    }

    /**
     * What the merchant's data is, in this table, so the refusal can say what is at stake rather
     * than printing a column diff and leaving the reader to guess whether dropping it is safe.
     */
    abstract protected static function whatTheRowsAre(string $table): string;

    /**
     * @param  list<string>  $differences
     * @param  list<string>  $notes
     */
    protected static function refusal(string $table, array $differences, array $notes): string
    {
        $lines = [];
        $lines[] = sprintf(
            'STOPPED: `%s` already exists but it is NOT the table this migration creates.',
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
        $lines[] = 'HOW TO RECONCILE IT, AND THE ORDER MATTERS. ' . static::whatTheRowsAre($table)
            . ' So: read the rows FIRST. If they are worth keeping, add the missing objects by hand '
            . 'and migrate again. Only drop the table if it holds nothing. Two GATE F drafts dropped '
            . 'a column *because* it existed and a rollback destroyed 45 real `cost_price` values; '
            . 'this guard refuses rather than repeat it.';

        return implode("\n", $lines);
    }
}
