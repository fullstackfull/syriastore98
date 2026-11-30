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
 * WHAT IT DELIBERATELY DOES NOT DO. It does not hand back the inner `PDO`: a guard a caller can step
 * around by asking for the raw connection is decoration, and `ThemeSettingRetroSweepTest` asserts by
 * reflection that no public method returns one. The harness that creates a throwaway fixture holds
 * its own, separate, writable connection and never gives it to the sweep.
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

    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * The verb this statement will run as, or an exception naming the violation.
     *
     * Static so the rule can be tested without a connection, and so the harness can ask the
     * question about a statement it has not run.
     */
    public static function guard(string $sql): string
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

        return $verb;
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
