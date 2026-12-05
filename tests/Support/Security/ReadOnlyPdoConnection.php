<?php

namespace Tests\Support\Security;

/**
 * A DATABASE HANDLE THAT CANNOT WRITE, SO "THIS INSTRUMENT WRITES NOTHING" IS ENFORCED.
 * =================================================================================================
 *
 * WHY THIS IS A RUNTIME GUARD AND NOT A SOURCE CENSUS. `GAP-392`'s remaining limb is a REPORT-ONLY
 * sweep of the stored theme-setting corpus: the owner was offered *sweep and remediate in one pass*
 * and chose *report only*, so remediation is a decision they have deliberately not taken yet. The
 * promise the instrument makes is therefore load-bearing, and a promise made in a docblock is not a
 * control. A text census over the script's source would be the obvious alternative and it is the
 * weaker one twice over: comments about writing satisfy it (CLAUDE.md §3 records that trap firing
 * eight times, in three syntaxes), and a list of forbidden verbs is always short by the one nobody
 * thought of.
 *
 * SO THE SAFE SET IS ENUMERATED, WHICH IS CLAUDE.md §3's RULE THE RIGHT WAY ROUND. `PERMITTED_VERBS`
 * is the whitelist; anything else is refused BY DEFAULT, including a verb that does not exist yet.
 * The statement is normalised before the verb is read -- leading SQL comments and leading whitespace
 * removed -- because `/* SELECT *\/ UPDATE ...` begins with the letters of a permitted verb and is
 * an UPDATE, and a guard that looks at the first word of the raw string admits it.
 *
 * AND STACKED STATEMENTS ARE REFUSED, not just a leading write. `SELECT 1; DELETE FROM x` passes any
 * check that reads only the verb. PDO's MySQL driver does not execute multiple statements unless
 * `PDO::MYSQL_ATTR_MULTI_STATEMENTS` is on, and SQLite's `PDO::exec` does -- so this does not rest
 * on the driver's default. A single trailing semicolon is allowed, because it is how people write
 * SQL and it cannot carry a second statement.
 *
 * `SELECT ... INTO OUTFILE` and `INTO DUMPFILE` are refused as well. They are SELECTs by verb and
 * they WRITE -- to the server's filesystem rather than to a table, which is a distinction the
 * owner's instruction does not draw and neither does this.
 *
 * `PRAGMA` AND `EXPLAIN` ARE NOT READS JUST BECAUSE THEY ARE NOT `UPDATE` -- BOTH WERE HOLES IN THE
 * FIRST DRAFT OF THIS FILE AND BOTH ARE MEASURED. A verb whitelist that admits `pragma` admits
 * `PRAGMA journal_mode = WAL` and `PRAGMA writable_schema = ON`, which write; and it admits
 * `PRAGMA query_only = 0`, which UNDOES the driver latch below -- driven against a real in-memory
 * SQLite handle, the latch is set, the statement is run, and `PRAGMA query_only` reads back `0`. So
 * the safe set is enumerated one level further down: `READ_ONLY_PRAGMAS` is the pragma NAMES a
 * schema report needs, and ANY argument form is refused -- `= value` and the `(value)` form alike,
 * because SQLite accepts `PRAGMA name(value)` as a synonym for the assignment and a guard that
 * looked only for `=` would admit the write spelling of every pragma on the list. `EXPLAIN` is
 * narrowed the same way: what follows it must itself be a permitted read, or a bare table
 * identifier (`DESCRIBE theme_customizes`), so `EXPLAIN ANALYZE UPDATE ...` -- which EXECUTES the
 * statement on servers that support it -- cannot ride in behind a permitted verb.
 *
 * AND THE DRIVER ITSELF IS LATCHED, so the statement guard is not the only control. The constructor
 * applies the connection's own read-only switch -- SQLite `PRAGMA query_only = 1`, MySQL
 * `SET SESSION TRANSACTION READ ONLY` -- through the raw handle, before any caller can use it.
 * Measured on SQLite: with the latch set, INSERT, UPDATE, DELETE, CREATE and DROP are all refused by
 * the DRIVER with *"attempt to write a readonly database"*, and `SELECT` still works. That matters
 * because the two controls close each other's gaps: the latch catches a write spelling the verb
 * whitelist has not thought of, and the whitelist catches the statement that would turn the latch
 * off. `latch()` reports which one was applied, in words, so a report can print what is actually
 * protecting it rather than assert it -- a driver with no session read-only switch says so, and is
 * not quietly described as latched.
 *
 * WHAT IT DELIBERATELY DOES NOT DO. It does not hand back the inner `PDO`: a guard a caller can step
 * around by asking for the raw connection is decoration, and `ThemeSettingRetroSweepTest` asserts by
 * reflection that no public method returns one. The harness that creates a throwaway fixture holds
 * its own, separate, writable connection and never gives it to the sweep.
 *
 * IT IS ALSO NEVER POINTED AT PRODUCTION, and that is a rule about the OPERATOR, not about this
 * class: nothing here can tell a production server from a throwaway one. The instrument that uses
 * it (`tests/Support/Security/bin/report-theme-setting-retro-validation-on-mysql.php`) refuses a
 * database name that does not contain `verify`, which is the sibling scripts' own convention, and
 * no production host, user or connection string appears anywhere in this tree.
 */
final class ReadOnlyPdoConnection
{
    /**
     * Every refusal starts with this, so a test can key on the REASON rather than on the fact of an
     * exception. CLAUDE.md records a refusal asserted without its reason being satisfied by a
     * driver error, a syntax error or a missing table -- none of which is this control working.
     */
    public const VIOLATION = 'read-only corpus handle refused a statement that is not a read: ';

    /**
     * The statements a read-only report legitimately needs. `pragma` is SQLite's schema reader and
     * `show` MySQL's; `explain` is how a query plan is read. Nothing here can change a row.
     *
     * `with` is NOT here on purpose: a CTE can precede a `DELETE` or an `UPDATE`, so admitting the
     * keyword would admit a write. A read-only report has no need of one.
     */
    public const PERMITTED_VERBS = ['select', 'show', 'explain', 'pragma', 'describe', 'desc'];

    /**
     * The SQLite pragma NAMES that only read. Enumerated, like the verbs, because the alternative
     * is a list of the pragmas that write and that list is always short by one: `journal_mode`,
     * `writable_schema`, `synchronous`, `secure_delete`, `locking_mode`, `wal_checkpoint`,
     * `incremental_vacuum`, `optimize`, `shrink_memory` and `query_only` itself all change
     * something, and more arrive with each SQLite release.
     *
     * `query_only` is on the list deliberately: READING it is how a report says what is protecting
     * it, and the argument rule below refuses the spelling that would turn it off.
     *
     * These take NO argument. The ones that take a table or index name are the second list.
     */
    public const READ_ONLY_PRAGMAS = [
        'collation_list', 'compile_options', 'database_list', 'function_list', 'module_list',
        'pragma_list', 'query_only',
    ];

    /**
     * The read-only pragmas whose argument is a SUBJECT rather than a setting -- the table or index
     * being described. They have no settable form at all, so `PRAGMA table_info(theme_customizes)`
     * is the only way to ask the question and refusing every argument form (the first draft of this
     * file did) refuses the schema read the report needs. The argument must be a bare identifier:
     * nothing that could carry a statement.
     */
    public const READ_ONLY_PRAGMAS_WITH_SUBJECT = [
        'foreign_key_list', 'index_info', 'index_list', 'index_xinfo', 'table_info', 'table_list',
        'table_xinfo',
    ];

    /** What `EXPLAIN` may be followed by besides another permitted read: a bare identifier. */
    private const IDENTIFIER_TAIL = '~^[`"\[]?[A-Za-z_][A-Za-z0-9_$]*[`"\]]?(?:\s*\.\s*[`"\[]?[A-Za-z_][A-Za-z0-9_$]*[`"\]]?)?(?:\s+[`"\[]?[A-Za-z_][A-Za-z0-9_$]*[`"\]]?)?\s*;?\s*$~';

    /** In words: the connection's own read-only switch, or why there is none. */
    private string $latch;

    public function __construct(private \PDO $pdo)
    {
        $this->latch = $this->applyDriverLatch();
    }

    /**
     * Which read-only switch the DRIVER is holding, in words.
     *
     * Reported rather than assumed. A driver this does not know how to latch says so, and the
     * statement guard is then the only control -- which a report must be able to print.
     */
    public function latch(): string
    {
        return $this->latch;
    }

    /**
     * The connection's own read-only switch, set through the raw handle before any caller sees it.
     *
     * Not through `guard()`: the latch statements are a `PRAGMA` with an argument and a `SET`, both
     * of which this class refuses on purpose. That is the point -- the switch is thrown once, here,
     * and no statement a caller can pass is allowed to throw it back.
     */
    private function applyDriverLatch(): string
    {
        $driver = '';

        try {
            $driver = strtolower((string) $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
        } catch (\Throwable) {
            $driver = '';
        }

        if ($driver === 'sqlite') {
            $this->pdo->exec('PRAGMA query_only = 1');

            if ((string) $this->pdo->query('PRAGMA query_only')->fetchColumn() !== '1') {
                throw new \RuntimeException(self::VIOLATION
                    . 'the SQLite handle would not accept `PRAGMA query_only = 1`, so it cannot be '
                    . 'latched read-only and must not be used');
            }

            return 'sqlite: PRAGMA query_only = 1 (the driver refuses every write on this handle)';
        }

        if ($driver === 'mysql') {
            $this->pdo->exec('SET SESSION TRANSACTION READ ONLY');

            return 'mysql: SET SESSION TRANSACTION READ ONLY (the server refuses every write on '
                . 'this session, autocommit statements included)';
        }

        /*
         * NOT SILENTLY DESCRIBED AS LATCHED. An unknown driver gets the statement guard and nothing
         * else, and the report prints that sentence rather than a reassuring one.
         */
        return sprintf('none: driver `%s` has no session read-only switch this class knows, so the '
            . 'statement whitelist is the only control on this handle', $driver === '' ? 'unknown' : $driver);
    }

    /**
     * The verb this statement will run as, or an exception naming the violation.
     *
     * Static so the rule can be tested without a connection, and so the harness can ask the
     * question about a statement it has not run.
     */
    public static function guard(string $sql, int $depth = 0): string
    {
        $normalised = self::withoutLeadingComments($sql);

        if (! preg_match('/^([a-z]+)\b/i', $normalised, $match)) {
            throw new \RuntimeException(self::VIOLATION . 'it begins with no SQL verb at all');
        }

        $verb = strtolower($match[1]);

        if (! in_array($verb, self::PERMITTED_VERBS, true)) {
            throw new \RuntimeException(self::VIOLATION . "`{$verb}` is not one of "
                . implode(', ', self::PERMITTED_VERBS));
        }

        /*
         * A SECOND STATEMENT. Everything after the first unquoted semicolon is refused unless it is
         * whitespace: that is where `SELECT 1; DELETE FROM x` hides. Quoted semicolons are left
         * alone -- a value containing one is ordinary.
         */
        if (preg_match('/;\s*\S/', self::withoutStringLiterals($normalised))) {
            throw new \RuntimeException(self::VIOLATION
                . 'it carries a second statement after a semicolon');
        }

        /*
         * A SELECT THAT WRITES. These two clauses write a FILE rather than a row, which is still a
         * write and is still refused.
         */
        if (preg_match('/\binto\s+(?:outfile|dumpfile)\b/i', self::withoutStringLiterals($normalised))) {
            throw new \RuntimeException(self::VIOLATION
                . 'a SELECT ... INTO OUTFILE/DUMPFILE writes to the server filesystem');
        }

        if ($verb === 'pragma') {
            self::guardPragma($normalised);
        }

        if (in_array($verb, ['explain', 'describe', 'desc'], true)) {
            self::guardExplain($normalised, $verb, $depth);
        }

        return $verb;
    }

    /**
     * A PRAGMA that only reads: a name on the whitelist, and no argument in either spelling.
     *
     * Both spellings, because SQLite takes `PRAGMA name(value)` as a synonym for `PRAGMA name =
     * value`. A guard that looked only for `=` would admit the write form of every pragma here.
     */
    private static function guardPragma(string $normalised): void
    {
        $body = (string) preg_replace('/^pragma\s+/i', '', $normalised);
        $body = (string) preg_replace('/^[A-Za-z_][A-Za-z0-9_]*\s*\.\s*/', '', $body);

        if (! preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*(.*)$/s', $body, $match)) {
            throw new \RuntimeException(self::VIOLATION . 'a PRAGMA with no readable name');
        }

        $name = strtolower($match[1]);
        $argument = rtrim(trim($match[2]), ';');

        /*
         * A SUBJECT-TAKING READ. `PRAGMA table_info(theme_customizes)` -- and ONLY the parenthesised
         * identifier form, which is all these pragmas accept and cannot carry a statement.
         */
        if (in_array($name, self::READ_ONLY_PRAGMAS_WITH_SUBJECT, true)) {
            if ($argument === '' || preg_match('/^\(\s*[`"\[]?[A-Za-z_][A-Za-z0-9_$]*[`"\]]?\s*\)$/', $argument) === 1) {
                return;
            }

            throw new \RuntimeException(self::VIOLATION
                . "`PRAGMA {$name}` was given `{$argument}`, which is not the bare identifier that "
                . 'is the only argument a schema read needs');
        }

        /*
         * ANYTHING ELSE TAKES NO ARGUMENT, IN EITHER SPELLING. SQLite accepts `PRAGMA name(value)`
         * as a synonym for `PRAGMA name = value`, so a guard that looked only for `=` would admit
         * the write form of every pragma -- `PRAGMA query_only(0)` undoes the driver latch exactly
         * as `PRAGMA query_only = 0` does, and both are measured refused.
         */
        if ($argument !== '') {
            throw new \RuntimeException(self::VIOLATION
                . "`PRAGMA {$name}` was given an argument (`{$argument}`), which SETS it rather than "
                . 'reading it -- and `PRAGMA query_only = 0` would undo the driver latch');
        }

        if (! in_array($name, self::READ_ONLY_PRAGMAS, true)) {
            throw new \RuntimeException(self::VIOLATION . "`PRAGMA {$name}` is not one of the pragmas "
                . 'known to only read: ' . implode(', ', array_merge(self::READ_ONLY_PRAGMAS, self::READ_ONLY_PRAGMAS_WITH_SUBJECT)));
        }
    }

    /**
     * What follows EXPLAIN must itself be a permitted read, or a bare table identifier.
     *
     * `EXPLAIN ANALYZE <statement>` EXECUTES the statement on servers that support it, so the verb
     * alone is not the question -- and `DESCRIBE theme_customizes`, which names a table and no verb
     * at all, is the one legitimate shape that is not a statement.
     */
    private static function guardExplain(string $normalised, string $verb, int $depth): void
    {
        if ($depth > 4) {
            throw new \RuntimeException(self::VIOLATION
                . 'it nests EXPLAIN deeper than any read needs, so what it finally runs cannot be read');
        }

        $tail = trim((string) preg_replace('/^' . $verb . '\b/i', '', $normalised));
        $tail = trim((string) preg_replace('/^(?:format\s*=\s*[A-Za-z_]+|format\s+[A-Za-z_]+)\b/i', '', $tail));

        /* SQLite's own spelling of the same read. `ANALYZE` is deliberately NOT stripped. */
        $tail = trim((string) preg_replace('/^query\s+plan\b/i', '', $tail));

        if ($tail === '' || preg_match(self::IDENTIFIER_TAIL, $tail) === 1) {
            return;
        }

        self::guard($tail, $depth + 1);
    }

    /**
     * Every row of a read.
     *
     * @param  list<mixed>  $bindings
     * @return list<array<string, mixed>>
     */
    public function rows(string $sql, array $bindings = []): array
    {
        self::guard($sql);

        $statement = $this->pdo->prepare($sql);
        $statement->execute($bindings);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Rows one at a time, so a corpus larger than memory can still be swept.
     *
     * @param  list<mixed>  $bindings
     * @return \Generator<int, array<string, mixed>>
     */
    public function each(string $sql, array $bindings = []): \Generator
    {
        self::guard($sql);

        $statement = $this->pdo->prepare($sql);
        $statement->execute($bindings);

        while (($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
            yield $row;
        }
    }

    /** The first column of the first row of a read. */
    public function column(string $sql, array $bindings = []): mixed
    {
        self::guard($sql);

        $statement = $this->pdo->prepare($sql);
        $statement->execute($bindings);

        return $statement->fetchColumn();
    }

    /** Leading whitespace and leading SQL comments removed, repeatedly, until neither remains. */
    private static function withoutLeadingComments(string $sql): string
    {
        $previous = null;
        $current = $sql;

        while ($previous !== $current) {
            $previous = $current;
            $current = (string) preg_replace('~^\s+~', '', $current);
            $current = (string) preg_replace('~^--[^\n]*(\n|$)~', '', $current);
            $current = (string) preg_replace('~^#[^\n]*(\n|$)~', '', $current);
            $current = (string) preg_replace('~^/\*.*?\*/~s', '', $current);
        }

        return $current;
    }

    /**
     * String literals blanked, so a semicolon or the word `outfile` inside a quoted value is not
     * mistaken for syntax. Blanked rather than removed, so offsets and the rest of the statement
     * stay recognisable.
     */
    private static function withoutStringLiterals(string $sql): string
    {
        return (string) preg_replace(
            ['~\'(?:[^\'\\\\]|\\\\.)*\'~s', '~"(?:[^"\\\\]|\\\\.)*"~s'],
            ["''", '""'],
            $sql
        );
    }
}
