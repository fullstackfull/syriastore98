<?php

namespace Tests\Unit\Security;

use App\Support\Theme\ThemeSettingValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Security\ReadOnlyPdoConnection;
use Tests\Support\Security\ThemeSettingRetroSweep;
use Tests\TestCase;

/**
 * `GAP-392`, THE RETRO-VALIDATION LIMB -- THE INSTRUMENT'S OWN TESTS.
 * =================================================================================================
 *
 * WHAT THE OWNER DECIDED, AND THE BOUNDARY OF IT. `GAP-392` is closed for the RULE: the event-handler
 * expression in `App\Support\Theme\ThemeSettingValidator` now refuses every inline-handler spelling
 * Chromium executes. What is still open is that **settings written before that validator existed
 * were never checked**, so `J43`'s `T` disposition is only true of writes made SINCE it landed --
 * and 71 raw-print sites rest on it. Offered a sweep now, a sweep-and-remediate, and a time-bounded
 * deferral, the owner chose **"build a report-only sweep now"**: an instrument that reports which
 * stored values the current rule would refuse and **writes nothing**.
 *
 * So these tests are about an INSTRUMENT, not about a fix. Remediation is a separate decision the
 * owner has explicitly not taken, and nothing here rewrites a stored value.
 *
 * WHY THE INSTRUMENT IS A SCRIPT AND THESE ARE ONLY ITS UNIT TESTS. The run that matters needs a
 * real MySQL (the corpus column is `longtext`, and SQLite's type affinity hides real MySQL defects --
 * CLAUDE.md §3, which is how P01-SEC-13 survived), a throwaway database it creates and drops, and a
 * before/after byte-identical proof. That cannot live in the suite, so it is
 * `tests/Support/Security/bin/report-theme-setting-retro-validation-on-mysql.php`, which states its
 * own preconditions. This file pins the two pieces of logic that CAN be tested in process:
 *
 *   1. `ReadOnlyPdoConnection` -- the handle the sweep is given. It refuses, at runtime, any
 *      statement that is not a read, so "the instrument writes nothing" is enforced rather than
 *      asserted over the source. A source census would be the wrong instrument here anyway: a
 *      census that hunts for dangerous spellings is always short by the one nobody thought of
 *      (CLAUDE.md §3), so the permitted VERBS are enumerated and everything else is refused.
 *   2. `ThemeSettingRetroSweep` -- the classification. It calls `ThemeSettingValidator` itself and
 *      takes its refusal REASONS out of the validator's own constant, so the sweep cannot drift
 *      from the rule it is reporting on. A re-implemented pattern list would under-report the day
 *      the rule changed, which is the exact failure this instrument exists to avoid.
 *
 * A SWEEP THAT REPORTS "0 AFFECTED" IS WORTHLESS UNLESS IT CAN REPORT NON-ZERO. Every case below is
 * a control with a stated expectation, positive or negative, and the positive ones are keyed on the
 * refusal's REASON rather than on the fact of a refusal -- CLAUDE.md records that a refusal asserted
 * without its reason is satisfied by a different rule, a crash, or the storage layer.
 */
final class ThemeSettingRetroSweepTest extends TestCase
{
    /** A theme that really ships `theme_json`, so `ThemeFieldCatalog` has something to answer from. */
    private const THEME = 'stylique';

    /** Measured: `footer_description` is declared `textarea` and `blog_title` `text` in all three themes. */
    private const FREE_TEXT_FIELD = 'footer_description';

    /** Measured: `slider_repeater` is declared `slider` -- a repeater whose value is a JSON string. */
    private const REPEATER_FIELD = 'slider_repeater';

    private function sweep(array $activeThemeByStore = []): ThemeSettingRetroSweep
    {
        return new ThemeSettingRetroSweep(new ThemeSettingValidator(), null, $activeThemeByStore);
    }

    // =============================================================================================
    //  1. THE READ-ONLY HANDLE -- "the instrument writes nothing", enforced
    // =============================================================================================

    public function test_the_read_only_handle_admits_a_read(): void
    {
        $handle = new ReadOnlyPdoConnection($this->memory());

        $this->assertSame(1, (int) $handle->column('SELECT 1'),
            'the handle must still be able to READ, or every refusal below is satisfied by a handle '
            . 'that does nothing at all');
    }

    #[DataProvider('writeStatementProvider')]
    public function test_the_read_only_handle_refuses_every_write(string $sql, string $what): void
    {
        $handle = new ReadOnlyPdoConnection($this->memory());

        try {
            $handle->rows($sql);
            $this->fail("the read-only handle accepted {$what}: {$sql}");
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith(ReadOnlyPdoConnection::VIOLATION, $e->getMessage(),
                "the handle refused {$what}, but not as a read-only violation -- a refusal that "
                . 'comes from the driver, a syntax error or a missing table is not this control '
                . "working. Message: {$e->getMessage()}");
        }
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function writeStatementProvider(): iterable
    {
        yield 'update' => ["UPDATE theme_customizes SET value = 'x'", 'an UPDATE'];
        yield 'delete' => ['DELETE FROM theme_customizes', 'a DELETE'];
        yield 'insert' => ["INSERT INTO theme_customizes (name) VALUES ('x')", 'an INSERT'];
        yield 'replace' => ["REPLACE INTO theme_customizes (name) VALUES ('x')", 'a REPLACE'];
        yield 'truncate' => ['TRUNCATE TABLE theme_customizes', 'a TRUNCATE'];
        yield 'drop' => ['DROP TABLE theme_customizes', 'a DROP'];
        yield 'alter' => ['ALTER TABLE theme_customizes ADD COLUMN x INT', 'an ALTER'];
        yield 'create' => ['CREATE TABLE x (id INT)', 'a CREATE'];
        yield 'grant' => ['GRANT ALL ON *.* TO x', 'a GRANT'];
        yield 'set' => ['SET autocommit = 0', 'a SET'];
        yield 'call' => ['CALL some_procedure()', 'a CALL'];
        yield 'load' => ["LOAD DATA INFILE '/etc/passwd' INTO TABLE x", 'a LOAD DATA'];

        /*
         * A WRITE HIDDEN BEHIND A PERMITTED VERB. Three shapes, each of which would pass a guard
         * that only looked at the first word of the raw string:
         */
        yield 'stacked after a select' => ['SELECT 1; DELETE FROM theme_customizes', 'a stacked DELETE'];
        yield 'leading line comment' => ["-- SELECT\nDELETE FROM theme_customizes", 'a DELETE behind a line comment'];
        yield 'leading block comment' => ['/* SELECT */ UPDATE theme_customizes SET value = 1', 'an UPDATE behind a block comment'];
        yield 'with-clause write' => ['WITH t AS (SELECT 1) DELETE FROM theme_customizes', 'a CTE DELETE'];
        yield 'select into outfile' => ["SELECT * FROM theme_customizes INTO OUTFILE '/tmp/x'", 'a SELECT ... INTO OUTFILE'];
        yield 'empty' => ['', 'an empty statement'];

        /*
         * A TRANSACTION. None of these writes a row by itself, and every one of them is the frame a
         * write is wrapped in -- so a handle that admitted them would admit a caller that opens a
         * transaction, writes, and commits across three calls.
         */
        yield 'begin' => ['BEGIN', 'a BEGIN'];
        yield 'start transaction' => ['START TRANSACTION', 'a START TRANSACTION'];
        yield 'commit' => ['COMMIT', 'a COMMIT'];
        yield 'rollback' => ['ROLLBACK', 'a ROLLBACK'];
        yield 'savepoint' => ['SAVEPOINT s1', 'a SAVEPOINT'];
        yield 'transaction wrapping a write' => [
            "BEGIN; UPDATE theme_customizes SET value = 'x'; COMMIT",
            'a whole transaction with a write inside it',
        ];
        yield 'lock tables' => ['LOCK TABLES theme_customizes WRITE', 'a LOCK TABLES'];

        /*
         * MORE DDL AND MORE SERVER-SIDE WRITES, because the whitelist is the control and these
         * prove it is the control rather than a list of the five verbs somebody remembered.
         */
        yield 'rename' => ['RENAME TABLE theme_customizes TO x', 'a RENAME'];
        yield 'vacuum' => ['VACUUM', 'a VACUUM'];
        yield 'analyze' => ['ANALYZE theme_customizes', 'an ANALYZE'];
        yield 'reindex' => ['REINDEX theme_customizes', 'a REINDEX'];
        yield 'attach' => ["ATTACH DATABASE '/tmp/x.db' AS other", 'an ATTACH DATABASE'];
        yield 'insert select' => ['INSERT INTO x SELECT * FROM theme_customizes', 'an INSERT ... SELECT'];
        yield 'create table as select' => ['CREATE TABLE x AS SELECT * FROM theme_customizes', 'a CREATE TABLE AS SELECT'];

        /*
         * THE TWO HOLES THE FIRST DRAFT OF THE HANDLE HAD, both measured. `pragma` and `explain`
         * were on the verb whitelist with nothing below them, and both can carry a write.
         */
        yield 'pragma undoing the latch' => ['PRAGMA query_only = 0',
            'the statement that turns the DRIVER latch off'];
        yield 'pragma undoing the latch, call form' => ['PRAGMA query_only(0)',
            "the same thing in SQLite's synonym spelling, which an `=` check misses"];
        yield 'pragma journal mode' => ['PRAGMA journal_mode = WAL', 'a PRAGMA that rewrites the file'];
        yield 'pragma writable schema' => ['PRAGMA writable_schema = ON',
            'the PRAGMA that makes sqlite_master writable'];
        yield 'pragma not on the list' => ['PRAGMA foreign_keys = ON', 'a settable PRAGMA'];

        /*
         * A PRAGMA THAT WRITES AND TAKES NO ARGUMENT AT ALL -- and these four are the reason the
         * NAME whitelist exists rather than just the argument rule. Mutation 6 of
         * `mutate-gap392-retro-sweep.py` (the whitelist removed) SURVIVED the first battery,
         * because every pragma case here was being refused by the argument rule a step earlier, so
         * nothing drove the whitelist at all. `PRAGMA optimize` runs ANALYZE and writes;
         * `wal_checkpoint` rewrites the database file; `incremental_vacuum` moves pages;
         * `shrink_memory` is the harmless one of the four and is refused for the same reason,
         * because the control is the enumerated safe set and not a list of the dangerous ones.
         */
        yield 'pragma optimize' => ['PRAGMA optimize',
            'an argument-free PRAGMA that runs ANALYZE and WRITES'];
        yield 'pragma wal checkpoint' => ['PRAGMA wal_checkpoint',
            'an argument-free PRAGMA that rewrites the database file'];
        yield 'pragma incremental vacuum' => ['PRAGMA incremental_vacuum',
            'an argument-free PRAGMA that moves pages'];
        yield 'pragma shrink memory' => ['PRAGMA shrink_memory',
            'an argument-free PRAGMA that is not on the read-only list'];
        yield 'explain analyze a write' => ["EXPLAIN ANALYZE UPDATE theme_customizes SET value = 'x'",
            'an EXPLAIN ANALYZE, which EXECUTES the statement on servers that support it'];
        yield 'explain a write' => ['EXPLAIN DELETE FROM theme_customizes', 'an EXPLAIN of a DELETE'];
        yield 'explain query plan a write' => ['EXPLAIN QUERY PLAN DELETE FROM theme_customizes',
            "an EXPLAIN QUERY PLAN of a DELETE in SQLite's spelling"];
        yield 'explain format a write' => ['EXPLAIN FORMAT=JSON DELETE FROM theme_customizes',
            'an EXPLAIN FORMAT=... of a DELETE'];
        yield 'statement in a pragma subject' => ['PRAGMA table_info((SELECT 1))',
            'a statement in the one argument slot a read-only PRAGMA has'];
        yield 'stacked behind a subject pragma' => ['PRAGMA table_info(x); DROP TABLE theme_customizes',
            'a DROP stacked behind a legitimate schema read'];
    }

    /**
     * A WRITE HIDDEN BEHIND A COMMENT IS REFUSED *AS THAT WRITE*, which is a stronger claim than
     * "it was refused" and is the one that proves the statement was normalised.
     *
     * MUTATION 3 (`withoutLeadingComments()` no longer called) SURVIVED THE FIRST BATTERY, and the
     * reason is the failure mode CLAUDE.md names: a refusal asserted without its REASON. Without
     * normalisation, `-- SELECT\nDELETE FROM x` begins with a hyphen, so the verb expression matches
     * nothing and the handle refuses it anyway -- under *"it begins with no SQL verb at all"*. Still
     * a refusal, so the provider above passed; but the guard was no longer reading past the comment,
     * and the next statement shaped `/* x *\/ SELECT 1; DELETE ...` would not be read past either.
     * So these two assert the message names `delete` and `update`.
     */
    #[DataProvider('commentHiddenWriteProvider')]
    public function test_a_write_hidden_behind_a_comment_is_refused_naming_that_write(
        string $sql,
        string $verb
    ): void {
        $handle = new ReadOnlyPdoConnection($this->memory());

        try {
            $handle->rows($sql);
            $this->fail("the handle accepted a {$verb} hidden behind a comment: {$sql}");
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString("`{$verb}` is not one of", $e->getMessage(),
                "the handle refused the statement but did not see the {$verb} in it, so it is no "
                . 'longer reading past the comment -- it is refusing because the string does not '
                . "start with a letter. Message: {$e->getMessage()}");
        }
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function commentHiddenWriteProvider(): iterable
    {
        yield 'a line comment' => ["-- SELECT\nDELETE FROM theme_customizes", 'delete'];
        yield 'a block comment' => ['/* SELECT */ UPDATE theme_customizes SET value = 1', 'update'];
        yield 'a hash comment' => ["# SELECT\nDELETE FROM theme_customizes", 'delete'];
        yield 'stacked comments' => ["-- one\n/* two */  -- three\nTRUNCATE TABLE theme_customizes", 'truncate'];
    }

    /**
     * THE REFUSALS ABOVE ARE ONLY LOAD-BEARING IF THE HANDLE CAN STILL READ.
     *
     * Every one of them would also pass against a handle that refused everything, which is the
     * shape of a control that looks perfect and measures nothing. These are the reads the sweep and
     * its report actually make, and the pragma ones are here because the first draft of the handle
     * refused `PRAGMA table_info(theme_customizes)` -- a schema read, not a write -- in the same
     * change that closed the pragma hole. Over-refusal is the safe direction and it is still wrong.
     */
    #[DataProvider('readStatementProvider')]
    public function test_the_read_only_handle_still_admits_the_reads_a_report_needs(string $sql, string $what): void
    {
        $pdo = $this->memory();
        $pdo->exec('CREATE TABLE theme_customizes (id INTEGER, store_id INT, theme_id TEXT, name TEXT, value TEXT)');
        $pdo->exec("INSERT INTO theme_customizes VALUES (1, 7, 'stylique', 'blog_title', 'hello')");

        $handle = new ReadOnlyPdoConnection($pdo);

        $this->assertIsArray($handle->rows($sql), "the handle refused {$what}, which is a read");
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function readStatementProvider(): iterable
    {
        yield 'the corpus read' => ['SELECT id, store_id, theme_id, name, value FROM theme_customizes ORDER BY id',
            'the statement the sweep itself runs'];
        yield 'a trailing semicolon' => ['SELECT 1;', 'a SELECT with the semicolon people write'];
        yield 'a leading comment' => ["-- what this reads
SELECT 1", 'a SELECT behind a comment'];
        yield 'the latch read' => ['PRAGMA query_only', 'reading the latch the report prints'];
        yield 'a column list' => ['PRAGMA table_info(theme_customizes)', 'a schema read'];
        yield 'a table list' => ['PRAGMA table_list', 'a pragma that takes no argument'];
        yield 'an index list' => ['PRAGMA index_list(theme_customizes)', 'an index read'];
        yield 'a query plan' => ['EXPLAIN QUERY PLAN SELECT 1', "SQLite's own EXPLAIN spelling"];
    }

    /**
     * AND THE DRIVER ITSELF REFUSES A WRITE, which is what makes the statement guard a second
     * control rather than the only one.
     *
     * Driven the way a caller would actually get round the guard: the inner `PDO` is reached by
     * REFLECTION -- the class exposes no accessor, so this is the bypass that exists -- and a DELETE
     * is executed straight through it. The driver refuses it, the row is still there afterwards, and
     * a read through the same latched handle still works. Without this, "read-only" would rest
     * entirely on a regex over a string.
     */
    public function test_the_driver_is_latched_so_even_a_reflection_bypass_cannot_write(): void
    {
        $pdo = $this->memory();
        $pdo->exec('CREATE TABLE theme_customizes (id INTEGER, value TEXT)');
        $pdo->exec("INSERT INTO theme_customizes VALUES (1, 'hello')");

        $handle = new ReadOnlyPdoConnection($pdo);

        $this->assertStringStartsWith('sqlite: PRAGMA query_only = 1', $handle->latch(),
            'the handle does not report a driver latch, so the statement whitelist is the only '
            . 'control and the report must not say otherwise');

        $inner = (new \ReflectionProperty(ReadOnlyPdoConnection::class, 'pdo'))->getValue($handle);
        $this->assertInstanceOf(\PDO::class, $inner);

        $refused = null;

        try {
            $inner->exec('DELETE FROM theme_customizes');
        } catch (\Throwable $e) {
            $refused = $e->getMessage();
        }

        $this->assertNotNull($refused,
            'the DRIVER accepted a write on a handle this class calls read-only. The guard is then '
            . 'a convention over a string and nothing enforces "this instrument writes nothing"');

        $this->assertStringContainsString('readonly', strtolower($refused),
            "the write failed, but not because the handle is read-only: {$refused}");

        $this->assertSame(1, (int) $handle->column('SELECT count(*) FROM theme_customizes'),
            'the row is gone, so the write landed despite the refusal');
    }

    /**
     * THE HANDLE IS THE ONLY WAY IN, which is what makes the refusals above load-bearing.
     *
     * A guard that can be stepped around by asking for the inner PDO is decoration. This asserts
     * the class exposes no accessor for it -- the harness's fixture writes go through a SEPARATE,
     * writable connection that the sweep is never handed.
     */
    public function test_the_handle_does_not_hand_back_a_writable_connection(): void
    {
        $reflection = new \ReflectionClass(ReadOnlyPdoConnection::class);

        $leaks = [];

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $type = $method->getReturnType();

            if ($type instanceof \ReflectionNamedType && ltrim($type->getName(), '\\') === 'PDO') {
                $leaks[] = $method->getName();
            }
        }

        $this->assertSame([], $leaks,
            'ReadOnlyPdoConnection returns the raw PDO from ' . implode(', ', $leaks)
            . ' -- a caller can then write through it and the guard is decoration');
    }

    // =============================================================================================
    //  2. POSITIVE CONTROLS -- the sweep can report non-zero, and names the right limb
    // =============================================================================================

    #[DataProvider('knownBadProvider')]
    public function test_a_known_bad_stored_value_is_reported_with_the_rule_that_refuses_it(
        string $field,
        string $value,
        string $expectedReason,
        string $expectedKind,
        string $what
    ): void {
        $verdict = $this->sweep()->judge(7, self::THEME, $field, $value);

        $this->assertTrue($verdict['refused'],
            "the sweep did NOT report {$what}. A sweep that cannot report this value cannot report "
            . 'any value, and its "0 affected" would mean nothing');

        $this->assertSame($expectedReason, $verdict['reason'],
            "the sweep reported {$what} under the wrong rule. A refusal asserted without its REASON "
            . 'is satisfied by a different limb, so the breakdown the owner decides on would be wrong');

        $this->assertSame($expectedKind, $verdict['kind'],
            "the sweep classified {$what} into the wrong kind -- a markup refusal and an allowlist "
            . 'refusal are different decisions for the owner');
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: string, 4: string}> */
    public static function knownBadProvider(): iterable
    {
        $handler = 'contains an inline event handler attribute (onclick, onerror and similar)';
        $tag = 'contains an HTML tag that can execute or exfiltrate (<script>, <iframe>, <style> and similar)';
        $scheme = 'contains an executable URL scheme (javascript: or vbscript:)';

        /*
         * GAP-392's OWN FINDING: a `>` inside a QUOTED attribute value. The interesting legacy rows
         * are not only the obvious `onerror=` strings, and this is the shape round 2 closed.
         */
        yield 'a handler behind a quoted angle bracket' => [
            self::FREE_TEXT_FIELD, '<img alt=">" onerror=confirm(1)>', $handler, ThemeSettingRetroSweep::KIND_MARKUP,
            "GAP-392's own shape: a handler reached past a `>` inside a quoted attribute value",
        ];

        // Round 1's shape: HTML5 ends a tag name on a solidus as well as on whitespace.
        yield 'a handler behind a solidus' => [
            self::FREE_TEXT_FIELD, '<img/onerror=confirm(1)>', $handler, ThemeSettingRetroSweep::KIND_MARKUP,
            'a handler separated from the tag name by a solidus',
        ];

        yield 'a script block' => [
            self::FREE_TEXT_FIELD, '<script>fetch("//evil.example")</script>', $tag, ThemeSettingRetroSweep::KIND_MARKUP,
            'a stored <script> block',
        ];

        yield 'an executable scheme' => [
            self::FREE_TEXT_FIELD, '<a href="JavaScript:confirm(1)">x</a>', $scheme, ThemeSettingRetroSweep::KIND_MARKUP,
            'a stored javascript: URL scheme',
        ];

        yield 'a NUL byte' => [
            self::FREE_TEXT_FIELD, "before\x00after", 'contains a NUL byte', ThemeSettingRetroSweep::KIND_MARKUP,
            'a stored NUL byte',
        ];

        /*
         * A REPEATER LEAF. The validator decodes a `slider` value and checks its leaf strings, so
         * the sweep inherits that -- and the reason arrives wrapped (`contains an entry that ...`),
         * which is the composition the sweep has to unwrap to classify the limb. Without this case
         * a repeater row would be counted as "other" and the markup figure would be short.
         */
        yield 'a handler inside a repeater leaf' => [
            self::REPEATER_FIELD,
            '[{"big_text":"<img alt=\">\" onerror=confirm(1)>","content":"ok"}]',
            'contains an entry that ' . $handler,
            ThemeSettingRetroSweep::KIND_MARKUP,
            'a handler inside a repeater leaf string',
        ];

        // A name no theme declares: refused, but by the ALLOWLIST and not by a markup rule.
        yield 'a name the theme does not declare' => [
            'a_setting_no_theme_declares', 'perfectly ordinary text',
            'is not a field this theme declares', ThemeSettingRetroSweep::KIND_OTHER,
            'a stored row for a setting this theme no longer declares',
        ];
    }

    /**
     * THE `preg_match()` FAIL-OPEN, WHICH IS THE ONE A SWEEP GETS WRONG QUIETLY.
     *
     * `preg_match()` has THREE outcomes and returns **`false`** when PCRE gives up -- measured at
     * about 24.5 KiB of quote-dense text inside one tag, well under the 256 KiB value ceiling and so
     * reachable by a stored value. A sweep that reads `false` as "clean" under-reports exactly the
     * values most likely to be dangerous. The validator fails closed with its own stated reason, and
     * this asserts the sweep PROPAGATES that rather than flattening it into "no finding" -- and
     * that it is counted as its own kind, because "the rule could not decide" is a different fact
     * for the owner from "this is markup".
     */
    public function test_a_value_the_engine_cannot_judge_is_reported_as_undecidable_not_as_clean(): void
    {
        /*
         * THE ENGINE IS MADE TO GIVE UP BY SQUEEZING ITS OWN LIMIT, NOT BY SIZING A FIXTURE -- AND
         * THE FIXTURE VERSION OF THIS TEST WAS ALREADY WRONG WHEN IT WAS COMMITTED.
         *
         * `GAP-392`'s row records the give-up point as 8,185 quoted groups, about 24.5 KiB, and
         * calls it *"well under the 256 KiB value ceiling and so reachable by a posted value"*. In
         * THIS container that is false: measured on PHP 8.3.6 / PCRE 10.42 with `pcre.jit=1`, the
         * union errors at 166,666 groups (500,002 bytes) and NOT at 166,665 -- binary-searched --
         * and with `pcre.jit=0` it does not error at 200,000 groups (600 KiB) at all. The threshold
         * is a property of the PCRE BUILD's JIT stack, not of the value, so a fixture sized to one
         * build silently stops driving the limb on another: committed as `9000` groups, it was
         * asserting nothing here, which is how it arrived red.
         *
         * `pcre.backtrack_limit` is PHP_INI_ALL, so squeezing it makes `preg_match()` return
         * `false` for ANY build, with the engine's own error, on an ordinary short value. The limb
         * is then driven rather than hoped for, and the premise test below proves the squeeze
         * really produced the third outcome.
         */
        $restore = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $verdict = $this->sweep()->judge(7, self::THEME, self::FREE_TEXT_FIELD,
                '<a href="/x">ordinary merchant copy</a>');
        } finally {
            ini_set('pcre.backtrack_limit', (string) $restore);
        }

        $this->assertTrue($verdict['refused'],
            'the sweep read a PCRE give-up as a clean value. That is the fail-open this instrument '
            . 'must not reproduce: the values PCRE gives up on are the large, quote-dense ones');

        $this->assertSame(ThemeSettingValidator::ENGINE_GAVE_UP, $verdict['reason'],
            'the undecidable value was reported under some other rule, so the owner would read it '
            . 'as a markup finding rather than as "the rule cannot decide this one"');

        $this->assertSame(ThemeSettingRetroSweep::KIND_UNDECIDABLE, $verdict['kind']);

        $this->assertSame(ThemeSettingRetroSweep::SHAPE_UNDECIDABLE, $verdict['shape'],
            'a value the engine could not judge must not be attributed to either GAP-392 shape, AND '
            . 'must not be filed under "not a handler finding" either -- it may well be one, nothing '
            . 'measured which, and the reassuring bucket is the wrong place for it');
    }

    /**
     * A PREMISE FOR THE CASE ABOVE: the squeeze really does produce `preg_match()`'s third outcome.
     *
     * Without this, a test that squeezed the limit and saw no refusal would read as "the engine
     * coped", and the undecidable limb would be passing for the wrong reason -- the exact failure
     * the fixture-sized version of this test actually suffered.
     */
    public function test_premise_the_squeezed_backtrack_limit_really_does_defeat_pcre(): void
    {
        [$pattern] = ThemeSettingRetroSweep::liveHandlerRule();

        $restore = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $outcome = @preg_match($pattern, '<a href="/x">ordinary merchant copy</a>');
            $error = preg_last_error();
        } finally {
            ini_set('pcre.backtrack_limit', (string) $restore);
        }

        $this->assertFalse($outcome,
            'preg_match() did not return false under a backtrack limit of 1, so the undecidable '
            . 'case above is not driving the fail-closed limb at all');

        $this->assertNotSame(PREG_NO_ERROR, $error,
            'preg_match() returned false without an engine error, which is not the outcome '
            . 'checkFreeText() fails closed on');
    }

    /**
     * AND THE SQUEEZE IS PUT BACK, which is not decoration: `pcre.backtrack_limit` is process-wide
     * and PHPUnit runs every later test in this process. A leaked limit of 1 would make the whole
     * Unit suite refuse ordinary copy, and it would look like a finding.
     */
    public function test_the_engine_limit_is_restored_so_later_tests_are_not_poisoned(): void
    {
        $this->assertSame(1, preg_match('~<[a-z][^>]*\son[a-z]+\s*=~i', '<img src=x onerror=1>'),
            'the engine is still squeezed from an earlier case in this file, so every rule in the '
            . 'suite is now failing closed and the next failure will be read as a defect');
    }

    // =============================================================================================
    //  3. NEGATIVE CONTROLS -- ordinary merchant copy is not reported
    // =============================================================================================

    #[DataProvider('knownGoodProvider')]
    public function test_ordinary_stored_content_is_not_reported(string $field, string $value, string $what): void
    {
        $verdict = $this->sweep()->judge(7, self::THEME, $field, $value);

        $this->assertFalse($verdict['refused'],
            "the sweep reported {$what} as affected. Over-reporting is the S-09 failure mode this "
            . 'whole area exists to avoid, and it would turn the owner\'s number into noise. '
            . 'Reported reason: ' . (string) $verdict['reason']);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string}> */
    public static function knownGoodProvider(): iterable
    {
        yield 'the word alert' => [self::FREE_TEXT_FIELD, 'Smart alerts for shoppers', 'ordinary copy containing "alerts"'];
        yield 'the word javascript' => [self::FREE_TEXT_FIELD, 'Get javascript tips weekly', 'ordinary copy containing "javascript" as a word'];
        yield 'data as prose' => [self::FREE_TEXT_FIELD, 'Big data: our approach', 'the phrase "Big data:"'];
        yield 'metadata as prose' => [self::FREE_TEXT_FIELD, 'metadata: see below', 'the word "metadata:"'];
        yield 'an ampersand' => [self::FREE_TEXT_FIELD, 'Alert & Co, since 1994', 'a trading name with an ampersand'];
        yield 'arabic copy' => [self::FREE_TEXT_FIELD, 'تسوق الآن واحصل على خصم ٢٠٪', 'Arabic merchant copy'];

        /*
         * The value the TOLERANT form of the fix was rejected over: a link followed by prose
         * containing an `=`. Ordinary merchant copy, and refusing it would be the S-09 failure mode.
         */
        yield 'a link followed by prose with an equals sign' => [
            self::FREE_TEXT_FIELD, '<a href="/x">x one = 1</a>', 'a link followed by prose containing "="',
        ];

        yield 'legacy markup that is not executable' => [
            self::FREE_TEXT_FIELD, '<p>Legacy <b>HTML</b> already stored</p>',
            'the legacy markup the validator\'s own docblock records as present in the corpus',
        ];

        yield 'a valid repeater' => [
            self::REPEATER_FIELD, '[{"big_text":"Summer","content":"Shop now","image":"uploads/1/a.png"}]',
            'a well-formed repeater with no markup in any leaf',
        ];

        yield 'an empty value' => [self::FREE_TEXT_FIELD, '', 'an empty stored value'];
    }

    public function test_a_null_stored_value_is_not_reported(): void
    {
        $verdict = $this->sweep()->judge(7, self::THEME, self::FREE_TEXT_FIELD, null);

        $this->assertFalse($verdict['refused'],
            'a NULL `value` column was reported as affected. The column is nullable and a NULL is '
            . 'not stored markup');
    }

    // =============================================================================================
    //  4. REACHABILITY -- the second axis the owner's number is broken down by
    // =============================================================================================

    /**
     * THE MAP IS DERIVED FROM THE `J43` CENSUS, NOT FROM A HAND LIST.
     *
     * The 71 sites the `T` disposition covers are the ones this limb is about, so the reachability
     * tiers are read out of `UnescapedOutputCensusTest::INVENTORY` -- the same inventory whose `T`
     * entries the claim rests on. A hand-maintained list of "settings printed raw" would be the
     * second source of truth that drifts the first time a theme view changes.
     */
    public function test_the_reachability_map_comes_from_the_census_and_is_not_empty(): void
    {
        $map = ThemeSettingRetroSweep::rawPrintMap($this->root());

        $this->assertNotSame([], $map['storefront'],
            'the storefront raw-print set is empty, so every row would be classified as unreachable '
            . 'and the reachability breakdown would be a column of zeroes. Either the census moved '
            . 'or the extractor stopped matching');

        $this->assertArrayHasKey('footer_description', $map['storefront'],
            'footer_description is printed raw by all three themes\' footers in the census; if the '
            . 'extractor cannot find it, it is not reading the inventory the claim rests on');

        $this->assertNotSame([], $map['storefrontLeaf'],
            'no repeater-leaf chain was resolved. `@foreach (json_decode($themeSettings[...]), true) '
            . 'as $v)` then `{!! $v[...] !!}` is how the sliders print, and a sweep blind to it '
            . 'would report every repeater as unreachable');

        $this->assertContains(self::REPEATER_FIELD, array_keys($map['storefrontLeaf']));
    }

    public function test_a_setting_printed_raw_on_the_storefront_is_classified_as_such(): void
    {
        $verdict = $this->sweep()->judge(7, self::THEME, self::FREE_TEXT_FIELD, '<script>x</script>');

        $this->assertSame(ThemeSettingRetroSweep::REACH_STOREFRONT_NAMED, $verdict['reach']);
    }

    public function test_a_repeater_whose_leaves_print_raw_is_classified_as_such(): void
    {
        $verdict = $this->sweep()->judge(7, self::THEME, self::REPEATER_FIELD,
            '[{"big_text":"<script>x</script>"}]');

        $this->assertSame(ThemeSettingRetroSweep::REACH_STOREFRONT_LEAF, $verdict['reach']);
    }

    public function test_a_setting_no_raw_print_site_names_is_not_claimed_to_be_reachable(): void
    {
        $verdict = $this->sweep()->judge(7, self::THEME, 'a_setting_no_theme_declares', '<script>x</script>');

        $this->assertSame(ThemeSettingRetroSweep::REACH_NOT_FOUND, $verdict['reach'],
            'the sweep claimed a raw-print site for a name no site names. The honest tier is "no '
            . 'raw-print site FOUND", which is what the blind-spot block in the report is for');
    }

    /**
     * THE INSTRUMENT DECLARES WHAT IT CANNOT SEE, every run.
     *
     * Two shapes defeat expression-level extraction: a COMPUTED subscript
     * (`$settings[$section . '_' . $field]`, which the merchant's editor really uses) and a loop
     * variable whose source the extractor could not trace back to a setting. CLAUDE.md §7: state
     * what was read **and what was not**. A reachability figure with a silent blind spot is the
     * census failure this project has recorded four times.
     */
    public function test_the_map_reports_its_own_blind_spots_rather_than_hiding_them(): void
    {
        $map = ThemeSettingRetroSweep::rawPrintMap($this->root());

        $this->assertNotSame([], $map['computedSubscriptSites'],
            'the extractor found no computed-subscript site. `theme_customize/customize.blade.php` '
            . 'prints a repeater value through `$settings[$json_setting[...] . "_" . $fields[...]]`, '
            . 'so if this is empty the extractor has stopped recognising the shape it cannot resolve '
            . '-- and a blind spot that stops being reported is worse than one that is');

        $this->assertNotSame([], $map['unresolvedLeafSites'],
            'the extractor resolved every loop variable, which would be good news -- but '
            . '`$page_json->checkout_page->...` and `$abouts_counter->content` are in the T set and '
            . 'come from neither a theme setting subscript nor a traceable foreach. Check the '
            . 'extractor before deleting this assertion');
    }

    // =============================================================================================
    //  5. THE WHOLE SWEEP -- the shape of the number the owner gets
    // =============================================================================================

    public function test_the_sweep_counts_a_mixed_corpus_the_way_the_report_prints_it(): void
    {
        $rows = [
            ['id' => 1, 'store_id' => 7, 'theme_id' => self::THEME, 'name' => self::FREE_TEXT_FIELD, 'value' => 'Our shop, since 1994'],
            ['id' => 2, 'store_id' => 7, 'theme_id' => self::THEME, 'name' => 'blog_title', 'value' => '<img alt=">" onerror=confirm(1)>'],
            ['id' => 3, 'store_id' => 8, 'theme_id' => self::THEME, 'name' => 'category_title', 'value' => '<script>x</script>'],
            ['id' => 4, 'store_id' => 8, 'theme_id' => self::THEME, 'name' => 'a_setting_no_theme_declares', 'value' => 'ordinary'],
        ];

        $report = $this->sweep([7 => self::THEME])->sweep($rows);

        $this->assertSame(4, $report['rows']);
        $this->assertSame(3, $report['refused'], 'three of these four rows are refused by the current rule');
        $this->assertSame(2, $report['byKind'][ThemeSettingRetroSweep::KIND_MARKUP]);
        $this->assertSame(1, $report['byKind'][ThemeSettingRetroSweep::KIND_OTHER]);
        $this->assertSame(0, $report['byKind'][ThemeSettingRetroSweep::KIND_UNDECIDABLE]);

        /*
         * The snapshot consequence, which is the part of the number that is not about a browser:
         * `ThemePublishingService::apply()` RE-VALIDATES a whole snapshot and refuses it entirely if
         * any value fails, so a (store, theme) pair holding one affected row cannot publish or roll
         * back at all. Both pairs here hold one.
         */
        $this->assertSame(['7|' . self::THEME => 1, '8|' . self::THEME => 2], $report['blockedSnapshots']);

        /* Only store 7's theme is the active one in this fixture, so only its rows render. */
        $this->assertSame(1, $report['onActiveTheme'],
            'the active-theme count must follow stores.theme_id: a row on a theme the store does '
            . 'not use is stored but not rendered, and conflating the two overstates the exposure');

        $this->assertSame([], $report['errors']);
    }

    public function test_the_sweep_reports_a_row_it_could_not_judge_instead_of_dropping_it(): void
    {
        /*
         * ONE UNREADABLE ROW MUST NOT END THE RUN, AND MUST NOT BE COUNTED AS CLEAN. A sweep that
         * swallows a throwable reports a SMALLER number for the wrong reason, which is the direction
         * that matters when the number is what the owner decides on. Driven with a row that throws
         * when its `value` is read, which is the shape of a corpus the driver cannot hand back
         * (an invalid byte sequence under a strict connection charset, a column type nobody expected).
         */
        $hostileRow = new class implements \ArrayAccess
        {
            public function offsetExists(mixed $offset): bool
            {
                return true;
            }

            public function offsetGet(mixed $offset): mixed
            {
                if ($offset === 'value') {
                    throw new \RuntimeException('this row could not be read back');
                }

                return $offset === 'store_id' ? 7 : 'blog_title';
            }

            public function offsetSet(mixed $offset, mixed $value): void {}

            public function offsetUnset(mixed $offset): void {}
        };

        $report = (new ThemeSettingRetroSweep())->sweep([$hostileRow]);

        $this->assertCount(1, $report['errors']);
        $this->assertStringContainsString('could not be read back', $report['errors'][0]);
        $this->assertSame(1, $report['rows']);
        $this->assertSame(0, $report['refused'],
            'a row the sweep could not judge must not be counted as refused OR as clean -- it is '
            . 'its own outcome and the report has to show it');
    }

    /**
     * THE ONE PLACE THIS SWEEP BUILDS SQL BY CONCATENATION, AND THE CHECK OVER IT.
     *
     * `sweepCorpus()` interpolates a table NAME, because an identifier cannot be bound. That is the
     * shape CLAUDE.md §1 names: a concatenation census keyed on `'literal' . $var` was blind to
     * `sprintf`, `implode` and a bare variable, and reported ONE dynamic raw-SQL site where there
     * were FIFTEEN -- after a live cross-tenant injection had already been found among them. So the
     * value is checked against the one shape an identifier may have, and nothing else reaches the
     * statement. Driven with the shapes that would matter: a second statement, a comment, a quote,
     * a space, and the empty string.
     */
    #[DataProvider('hostileTableNameProvider')]
    public function test_the_sweeps_one_concatenated_identifier_is_checked_before_it_is_used(
        string $table,
        string $what
    ): void {
        $corpus = new ReadOnlyPdoConnection($this->memory());

        try {
            (new ThemeSettingRetroSweep())->sweepCorpus($corpus, $table);
            $this->fail("the sweep built a statement out of {$what}: {$table}");
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('is not a bare table identifier', $e->getMessage(),
                "the sweep refused {$what} but not as a bad identifier, so the refusal came from "
                . "the engine rather than from the check: {$e->getMessage()}");
        }
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function hostileTableNameProvider(): iterable
    {
        yield 'a stacked statement' => ['theme_customizes; DROP TABLE x', 'a stacked DROP'];
        yield 'a comment' => ['theme_customizes --', 'a trailing comment'];
        yield 'a quote' => ["theme_customizes' ", 'an unbalanced quote'];
        yield 'a space' => ['theme customizes', 'two words'];
        yield 'a subquery' => ['(SELECT 1)', 'a subquery in the identifier slot'];
        yield 'the empty string' => ['', 'no identifier at all'];
        yield 'a leading digit' => ['1theme_customizes', 'a name no identifier can have'];
    }

    // =============================================================================================
    //  5b. WHICH OF GAP-392'S TWO EXPRESSION SHAPES -- the owner's row records two, one reason
    //      covers both, and a count by reason therefore cannot tell them apart
    // =============================================================================================

    /**
     * THE PREMISE THAT MAKES THE ATTRIBUTION MEAN ANYTHING, and it is asserted against the LIVE
     * rule rather than against the two historical ones.
     *
     * `shapeOf()` separates the shapes by re-asking the question with the rule as it stood before
     * each round, and those two expressions are hard-coded because they are history. What could go
     * stale is the relationship: if the live rule changed so that it no longer refused a shape-2
     * value, every shape-2 finding would quietly become something else. So both ends are driven --
     * the live rule REFUSES both samples, and round 0 ADMITS both -- and the attribution is only
     * then read.
     */
    public function test_premise_the_live_rule_refuses_both_gap392_shapes_and_the_original_admitted_them(): void
    {
        [$live, $reason] = ThemeSettingRetroSweep::liveHandlerRule();

        $round0 = (new \ReflectionClass(ThemeSettingRetroSweep::class))->getConstant('ROUND_0_HANDLER');
        $this->assertIsString($round0);

        foreach ([
            'shape 1, the solidus separator' => '<img src=x/onerror=confirm(1)>',
            'shape 2, a quoted > inside the tag' => '<img alt=">" onerror=confirm(1)>',
        ] as $what => $value) {
            $this->assertSame(1, preg_match($live, $value),
                "the live rule no longer refuses {$what}. GAP-392's row says it does, and the shape "
                . 'attribution is derived from exactly that difference');

            $this->assertSame(0, preg_match($round0, $value),
                "the rule as it stood when GAP-392 opened already refused {$what}, so this sample "
                . 'cannot distinguish the shapes and the attribution would be measuring nothing');
        }

        $this->assertStringContainsString('inline event handler', $reason);
    }

    #[DataProvider('shapeProvider')]
    public function test_a_handler_finding_is_attributed_to_the_shape_that_explains_it(
        string $value,
        string $expected,
        string $what
    ): void {
        $verdict = $this->sweep()->judge(7, self::THEME, self::FREE_TEXT_FIELD, $value);

        $this->assertTrue($verdict['refused'], "{$what} was not refused at all");
        $this->assertSame($expected, $verdict['shape'],
            "{$what} was attributed to the wrong GAP-392 shape. The owner's row records two shapes "
            . 'and one refusal reason covers both, so a report that cannot separate them cannot '
            . 'answer the question that was asked');
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string}> */
    public static function shapeProvider(): iterable
    {
        yield 'an ordinary space separator' => [
            '<img src=x onerror=confirm(1)>',
            ThemeSettingRetroSweep::SHAPE_PRE_EXISTING,
            'a handler the rule already refused before GAP-392',
        ];
        yield 'the solidus separator' => [
            '<img src=x/onerror=confirm(1)>',
            ThemeSettingRetroSweep::SHAPE_SEPARATOR,
            "GAP-392 shape 1 -- HTML5 ends an attribute on a solidus and PCRE's `\s` does not",
        ];
        yield 'a quoted greater-than, double' => [
            '<img alt=">" onerror=confirm(1)>',
            ThemeSettingRetroSweep::SHAPE_TAG_INTERNALS,
            'GAP-392 shape 2 -- a quoted value carries a `>` that `[^>]*` cannot cross',
        ];
        yield 'a quoted greater-than, single' => [
            "<img alt='>' onerror=confirm(1)>",
            ThemeSettingRetroSweep::SHAPE_TAG_INTERNALS,
            'GAP-392 shape 2 in the single-quoted spelling',
        ];
        yield 'a script block' => [
            '<script>fetch("//evil.example")</script>',
            ThemeSettingRetroSweep::SHAPE_NOT_A_HANDLER,
            'a refusal that is not the handler rule at all',
        ];
        yield 'an executable scheme' => [
            '<a href="javascript:confirm(1)">x</a>',
            ThemeSettingRetroSweep::SHAPE_NOT_A_HANDLER,
            'a scheme refusal, which the shape question does not apply to',
        ];
    }

    // =============================================================================================
    //  5c. THE WRITE PATH ALSO REFUSES BY THROWING, AND A ROW IT THROWS ON IS NOT UNCLASSIFIED
    // =============================================================================================

    /**
     * A STORED VALUE OVER THE WRITE-TIME CEILING IS A REFUSAL, NOT A ROW NOBODY COULD JUDGE.
     *
     * The column is `longtext`, so the corpus can hold a value larger than the 256 KiB ceiling the
     * writer enforces, and the sweep has to say which bucket that is. It is a refusal, with
     * `checkValue()`'s own byte-count reason -- NOT an unclassifiable row, which would understate
     * the refusal count and overstate the honest "could not classify" one at the same time.
     *
     * THE SWEEP NEEDED NO CODE FOR THIS AND A MUTATION IS HOW THAT WAS FOUND OUT. A `try`/`catch`
     * round `validate()` was written for it, on the reasoning that `canonicalise()` throws over the
     * ceiling; narrowing the caught class left this test GREEN, because `checkValue()` returns a
     * reason several steps earlier and the catch never ran. The catch is gone and this case stands:
     * it pins the BEHAVIOUR, which is what it was always about, and it is the reason the behaviour
     * is now known to come from the validator rather than from here.
     */
    public function test_a_stored_value_over_the_write_time_ceiling_is_reported_as_refused(): void
    {
        $ceiling = (new \ReflectionClass(\App\Support\Theme\ThemePayload::class))->getConstant('MAX_VALUE_BYTES');
        $this->assertIsInt($ceiling);

        $value = str_repeat('a', $ceiling + 1);

        $report = (new ThemeSettingRetroSweep())->sweep([
            ['id' => 1, 'store_id' => 7, 'theme_id' => self::THEME, 'name' => self::FREE_TEXT_FIELD, 'value' => $value],
        ]);

        $this->assertSame([], $report['errors'],
            'the over-ceiling row landed in the unclassified bucket. It IS refused by the current '
            . 'rule, so reporting it as unjudgeable both hides a refusal and inflates the one '
            . 'bucket whose value is that it is honest');

        $this->assertSame(1, $report['refused']);
        $this->assertStringContainsString('ceiling', $report['findings'][0]['reason']);
        $this->assertSame(ThemeSettingRetroSweep::KIND_OTHER, $report['findings'][0]['kind'],
            'an over-ceiling value is a housekeeping refusal, not markup: folding it into the '
            . 'markup figure would overstate the number the owner decides on');
    }

    // =============================================================================================
    //  5d. THE FALSE-POSITIVE RATE, MEASURED OVER THE WHOLE NEGATIVE CORPUS IN ONE SWEEP
    // =============================================================================================

    /**
     * A SWEEP'S FALSE-POSITIVE RATE IS A NUMBER OR IT IS AN ASSUMPTION.
     *
     * The per-case negative controls above each prove one value is not reported. This runs the whole
     * negative corpus through `sweep()` in one pass and states the rate as a COUNT over a COUNT, so
     * the report's own total is measured against a corpus whose expected answer is zero. If a future
     * rule change starts eating ordinary merchant copy, this says how much of it and names which.
     */
    public function test_the_false_positive_rate_over_the_known_good_corpus_is_measured(): void
    {
        $rows = [];
        $id = 1;

        foreach (self::knownGoodProvider() as $case) {
            $rows[] = [
                'id' => $id++,
                'store_id' => 7,
                'theme_id' => self::THEME,
                'name' => $case[0],
                'value' => $case[1],
            ];
        }

        $this->assertGreaterThanOrEqual(10, count($rows),
            'the negative corpus is too small for its rate to mean anything');

        $report = (new ThemeSettingRetroSweep())->sweep($rows);

        $named = array_map(
            fn (array $finding) => $finding['name'] . ' = ' . $finding['excerpt'] . ' (' . $finding['reason'] . ')',
            $report['findings']
        );

        $this->assertSame(0, $report['refused'], sprintf(
            'the sweep reported %d of %d ordinary stored values as findings, so its total is '
            . "inflated by that many: \n  %s",
            $report['refused'], $report['rows'], implode("\n  ", $named)));

        $this->assertSame([], $report['errors']);
        $this->assertSame(count($rows), $report['rows'],
            'the sweep did not read every row of the negative corpus, so the rate is over a '
            . 'different denominator from the one stated');
    }

    // =============================================================================================
    //  5e. THE REPORT A PERSON READS
    // =============================================================================================

    /**
     * THE RENDERED REPORT CARRIES EVERY FACT THE OWNER NEEDS, AND NAMES WHAT IT DOES NOT KNOW.
     *
     * Counts, never percentages. The sections that would be a clean bill of health if they vanished
     * -- the unclassified bucket, the blind spots, the read-only control -- are printed even when
     * they are empty, and the findings section states how many of how many it printed even when
     * those two numbers are equal. A sample presented as a total is the failure this project has
     * recorded four times.
     */
    public function test_the_rendered_report_states_counts_blind_spots_and_what_it_could_not_classify(): void
    {
        $report = (new ThemeSettingRetroSweep(new ThemeSettingValidator(), null, [7 => self::THEME]))->sweep([
            ['id' => 1, 'store_id' => 7, 'theme_id' => self::THEME, 'name' => 'blog_title',
                'value' => '<img src=x/onerror=confirm(1)>'],
            ['id' => 2, 'store_id' => 8, 'theme_id' => self::THEME, 'name' => self::FREE_TEXT_FIELD,
                'value' => 'Alert & Co, since 1994'],
        ]);

        $rendered = ThemeSettingRetroSweep::render($report);

        foreach ([
            'REPORT ONLY, NOTHING WAS WRITTEN' => 'the instrument\'s own promise',
            'rows read                  2' => 'the denominator',
            'rows the rule would refuse  1' => 'the numerator',
            'rows it could not judge     0' => 'the unclassified bucket, printed at zero',
            'BY GAP-392 EXPRESSION SHAPE' => 'the shape breakdown',
            ThemeSettingRetroSweep::SHAPE_SEPARATOR => 'the shape this finding actually is',
            'BY STORE' => 'which stores',
            'BY SETTING KEY' => 'which setting keys',
            'blog_title' => 'the setting key itself',
            'read-only control on the corpus handle' => 'what was protecting the corpus',
            'BLIND SPOTS' => 'what the map could not resolve',
            'WHAT THIS INSTRUMENT COULD NOT CLASSIFY' => 'the unclassified section, present at zero',
            '(no row raised while being judged)' => 'its placeholder, so its absence cannot read as '
                . 'a clean bill of health -- mutation 18 made the section vanish when empty and '
                . 'survived the first battery because nothing asserted the heading',
            'FINDINGS -- printing 1 of 1' => 'how many of how many, stated even when equal',
            'makes no claim about that' => 'the limit of what the report says',
        ] as $needle => $what) {
            $this->assertStringContainsString($needle, $rendered,
                "the rendered report does not state {$what}");
        }

        $this->assertStringNotContainsString('%', $rendered,
            'the report prints a percentage. Counts only: a percentage of an unknown corpus is a '
            . 'figure the owner cannot act on and this project has been bitten by one');
    }

    // =============================================================================================
    //  6. THE DISPOSITION WORDING -- the claim this limb corrects
    // =============================================================================================

    /**
     * THE CLAIM THIS LIMB CORRECTS IS WRITTEN DOWN WHERE THIS LANE OWNS IT, AND SO IS THE HANDOFF.
     *
     * `J43`'s `T` disposition reads *"refused at the writer"*, and nothing in `GAP-392` makes the
     * unqualified form true: the validator gates WRITES and never retro-validates, so it holds for
     * writes made SINCE it landed and 71 raw-print sites rest on the sentence. The qualifier
     * therefore belongs in `UnescapedOutputCensusTest::DISPOSITIONS` and in
     * `docs/security/J43-OUTPUT-ESCAPING-CENSUS.md`.
     *
     * **THOSE TWO FILES ARE NOT THIS LANE'S AND THIS TEST DELIBERATELY DOES NOT ASSERT THEM.** They
     * are the `J43` disposition-`M` lane's, which is editing both, and two lanes editing one census
     * is how a contribution is lost at a merge. The edit was made here, reverted on the
     * integrator's instruction, and handed over instead -- so what this asserts is that the
     * REPLACEMENT SENTENCE still exists in the files this lane does own, verbatim and with the
     * sentence it replaces beside it. A handoff nobody can find is a handoff that does not happen,
     * and CLAUDE.md §4 records eleven docblocks carrying a stale figure that nothing asserted.
     *
     * It is also written so that it stays green in both directions: it says nothing about whether
     * the other lane has landed the change yet, so landing it breaks nothing here.
     */
    public function test_the_time_bound_this_limb_establishes_is_recorded_with_its_handoff(): void
    {
        $qualifier = 'for writes made since the validator landed';
        $unqualified = 'refused at the writer';

        foreach ([
            'tests/Support/Security/ThemeSettingRetroSweep.php' => 'the sweep itself',
            'tests/Support/Security/bin/report-theme-setting-retro-validation-on-mysql.php'
                => 'the instrument a person runs',
        ] as $path => $what) {
            $source = (string) file_get_contents($this->root() . '/' . $path);

            $this->assertStringContainsString($unqualified, $source,
                "{$what} no longer names the J43 disposition sentence this limb is about, so a "
                . 'reader cannot tell what claim the sweep exists to qualify');

            $this->assertStringContainsString($qualifier, $source,
                "{$what} no longer carries the replacement wording. It is the one sentence this "
                . 'whole limb produces, and the two documents that must receive it belong to '
                . 'another lane -- so if it is not written here it is nowhere');
        }

        /*
         * AND THE HANDOFF NAMES ITS DESTINATIONS, so the next person does not have to find them.
         */
        $sweep = (string) file_get_contents($this->root() . '/tests/Support/Security/ThemeSettingRetroSweep.php');

        foreach ([
            'UnescapedOutputCensusTest' => 'the census constant that carries the disposition',
            'J43-OUTPUT-ESCAPING-CENSUS.md' => 'the report the owner reads it in',
        ] as $destination => $what) {
            $this->assertStringContainsString($destination, $sweep,
                "the sweep no longer names {$what}, so the handoff does not say where the "
                . 'replacement sentence has to go');
        }
    }

    /**
     * AND THE INSTRUMENT ITSELF EXISTS AND IS EXECUTABLE.
     *
     * Evidence that cannot live in the suite goes in `tests/Support/Security/bin/` as an executable
     * script stating its own preconditions (CLAUDE.md §3). A disposition that points at an
     * instrument nobody can run is the same unmeasured claim in different words.
     */
    public function test_the_instrument_exists_states_its_preconditions_and_is_executable(): void
    {
        $path = $this->root() . '/tests/Support/Security/bin/report-theme-setting-retro-validation-on-mysql.php';

        $this->assertFileExists($path);
        $this->assertTrue(is_executable($path), 'the instrument is not executable');

        $source = (string) file_get_contents($path);

        foreach (['PRECONDITIONS', 'WRITES NOTHING', 'EXIT CODES'] as $heading) {
            $this->assertStringContainsString($heading, $source,
                "the instrument's header no longer states its {$heading}. Two sibling scripts "
                . 'printed a clean bill of health twice for a screen they had never rendered, '
                . 'because their preconditions were undeclared');
        }
    }

    // =============================================================================================

    private function memory(): \PDO
    {
        return new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

}
