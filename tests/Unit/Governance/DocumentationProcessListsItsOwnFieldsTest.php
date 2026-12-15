<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * THE WRITTEN RELEASE PROCESS LISTS EXACTLY THE FRONT-MATTER FIELDS THE PARSER READS.
 * =================================================================================================
 *
 * `P03-D-04` asks for *"editorial ownership … and a content release process"*. The process exists
 * and is written down in `PHASE-03-DOCS-EDITORIAL-WORKFLOW.md` §3, and §3.2b of that document
 * carries a table of **the front-matter fields the process uses and what enforces each**.
 *
 * **THAT TABLE WAS ADDED BECAUSE THE DOCUMENT HAD ALREADY GONE STALE, AND ITS OWN HEADING SAYS SO:**
 * *"Added 2026-11-30 with the `audience` field (`GAP-105` / `P03-D-02`), because a process document
 * that does not list the fields goes stale the first time one is added — and this one did."*
 *
 * **AND NOTHING ASSERTED IT.** The only test that reads that document reads §6, the Arabic string
 * pairs. So the table that exists *because* it went stale was free to go stale again, which is this
 * project's most-repeated failure in the one document that defines how help content reaches
 * readers: a release process whose own field list is wrong is a process nobody can follow.
 *
 * ------------------------------------------------------------------------------------------------
 *  THE RULE IS MECHANICAL, SO A NEW FIELD IS CLASSIFIED WITHOUT ANYBODY DECIDING
 * ------------------------------------------------------------------------------------------------
 *
 * `DocumentationLibrary` assembles one array per article. A key of that array is **front-matter
 * derived iff its expression mentions `$meta`** — the parsed front matter — and **structural
 * otherwise**. Measured against the real source:
 *
 *   front matter : title, summary, order, related, updated, version   -> `$meta['<key>']`
 *                  status, audience                                   -> `DocumentationStatus::of($meta)`,
 *                                                                        `DocumentationAudience::of($meta)`
 *   structural   : id, slug, category, locale   -> built from the file's path, no `$meta` at all
 *   the body     : body -> `$meta['__body']`, which is the content AFTER the front matter rather
 *                  than a field in it, and is excluded by name for that reason
 *
 * So nothing here hand-classifies a field. Add a key that reads `$meta` and this test demands it
 * appear in §3.2b; add one that does not and it demands the opposite. A hand-written list of
 * "the eight fields" would be a third copy of the same facts, and this project has measured a
 * duplicated figure drifting more times than any other defect.
 *
 * ------------------------------------------------------------------------------------------------
 *  THE COMMENTS MUST BE STRIPPED, AND THIS IS THE WORST-SHAPED BLOCK IN THE REPOSITORY FOR IT
 * ------------------------------------------------------------------------------------------------
 *
 * That return block is roughly two-thirds explanatory comment, and the prose **names the fields it
 * is about**: the `version` entry's comment says *"NOT A VERSION … no `version` in
 * `composer.json`, none in `config/app.php`"*, and the `updated` entry's says *"NOT A VERSION"*
 * as well. A census that read the comments would find `version` attributed to four places and
 * `composer` as a field. CLAUDE.md records this trap eight times; here the subject matter is a
 * block of prose about field names, so it is not a hazard to guard against but the default
 * outcome of not guarding.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHAT THIS DELIBERATELY DOES NOT ASSERT
 * ------------------------------------------------------------------------------------------------
 *
 * **The two unnamed roles.** §3.1 leaves the documentation owner and the Arabic reviewer blank and
 * explains why: *"the process is engineering's, the names are the owner's, and inventing a name
 * here would be inventing an authority."* That is `P03-D-04`'s other half, it is owner decision
 * `I19`, and no test can supply a person.
 *
 * ------------------------------------------------------------------------------------------------
 *  MUTATION-PROVED IN BOTH DIRECTIONS, PLUS THE ENFORCEMENT COLUMN
 * ------------------------------------------------------------------------------------------------
 *
 *   - the `audience` row deleted from §3.2b -- which is literally the 2026-11-30 defect that
 *     caused the table to be written -> **caught**, "1 front-matter field … appears in NO row";
 *   - a phantom `reviewer` row added to §3.2b that nothing reads -> **caught**, "read by NOTHING";
 *   - a new `reviewer` field added to the PARSER and left undocumented -> **caught**, the other
 *     direction of the same assertion;
 *   - `version`'s enforcement cell emptied -> **caught** by the enforcement-column case.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHAT THIS DELIBERATELY DOES NOT ASSERT (continued)
 * ------------------------------------------------------------------------------------------------
 *
 * **The `version` field having no source.** `P03-D-05`'s residual is that no article declares one
 * and nothing in the repository numbers a release — measured: no `version` in `composer.json`, none
 * in `config/app.php`, no `VERSION` file. `DocumentationLibrary` records that in its own comment
 * and calls it an owner decision, and `DocumentationReleaseLabelTest` proves the parse and the
 * render against FIXTURES precisely because a corpus declaring none would make a corpus test
 * vacuous forever. **A version label with nothing deciding what increments it is a field, not a
 * release process** — and inventing a release number on a help page would look authoritative while
 * meaning nothing.
 */
class DocumentationProcessListsItsOwnFieldsTest extends TestCase
{
    use StripsSourceComments;

    private const LIBRARY = 'app/Support/Docs/DocumentationLibrary.php';
    private const PROCESS = 'docs/development/phase-3/PHASE-03-DOCS-EDITORIAL-WORKFLOW.md';

    /**
     * The one record key that reads the parsed front matter and is NOT a field in it: the article
     * body is everything after the front matter. Excluded by name, with the reason, rather than by
     * a pattern that might also exclude a real field.
     */
    private const NOT_A_FIELD = ['body'];

    /** Floors, not figures. Measured 2026-12-01: 8 front-matter fields, 4 structural keys. */
    private const MIN_FIELDS = 5;
    private const MIN_STRUCTURAL = 3;

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private static function read(string $relative): string
    {
        $path = self::root() . '/' . $relative;

        self::assertFileExists($path, $relative . ' is missing, so this census has no subject.');

        return (string) file_get_contents($path);
    }

    /**
     * The article record's keys, split into front-matter derived and structural.
     *
     * @return array{fields: list<string>, structural: list<string>}
     */
    private function recordKeys(): array
    {
        /*
         * STRIPPED BY THE PROJECT'S OWN TOKENISING HELPER, AND A HAND-ROLLED REGEX WAS MEASURABLY
         * WRONG HERE. A first draft stripped block comments with a non-greedy regex. This file
         * contains `glob($root . '/-star-', GLOB_ONLYDIR)` -- a glob pattern inside a STRING whose
         * slash-star opens a phantom comment that runs to the next real close and SWALLOWED THE
         * RECORD BUILDER. The file holds 33 block-comment openers and 31 closers, so two of the
         * openers are not comments at all. (The glob is written here with the star spelled out,
         * because a literal closer inside this comment would end it -- which the first draft of
         * THIS comment did, turning its own prose into code and failing `php -l`. The bug,
         * reproduced inside the comment describing the bug.)
         *
         * The census then found 4 of the 8 fields, and its premise floor is what caught it rather
         * than a quiet wrong answer. CLAUDE.md section 3 says to use `StripsSourceComments` for
         * PHP; it runs `token_get_all`, which knows a string from a comment. This is the Blade
         * compiler trap the same file documents -- comment delimiters mis-pairing over a whole
         * file -- in PHP form.
         */
        $code = $this->sourceWithoutComments(self::LIBRARY);

        /*
         * THE ANCHOR IS `$meta['version']` AND NOT `'version'`, MEASURED. A first draft anchored on
         * the bare key, which occurs TWICE in the stripped source — so `strrpos(…, 'return [')`
         * walked back to a DIFFERENT method's return and the census read 4 of the 8 fields while
         * its own premise floor said "plausible". The front-matter read is unique (1 occurrence),
         * and the premise floor below is what turned a wrong answer into a failure instead of a
         * quiet one.
         */
        $anchor = strpos($code, '$meta[\'version\']');
        $this->assertNotFalse($anchor,
            self::LIBRARY . ' no longer reads `$meta[\'version\']`, so the record builder this '
            . 'census reads cannot be located. If the parser was restructured, re-point the anchor.');

        $start = strrpos(substr($code, 0, $anchor), 'return [');
        $this->assertNotFalse($start, self::LIBRARY . ': could not find the record builder.');

        $end = strpos($code, '];', $anchor);
        $block = substr($code, $start, ($end === false ? $anchor : $end) - $start);

        preg_match_all("{^\\s*'([a-z_]+)'\\s*=>(.*?)(?=\\n\\s*'[a-z_]+'\\s*=>|\\z)}ms", $block, $m);

        $fields = [];
        $structural = [];

        foreach ($m[1] as $i => $key) {
            $expression = $m[2][$i] ?? '';

            if (in_array($key, self::NOT_A_FIELD, true)) {
                continue;
            }

            /* THE WHOLE RULE: does this key's value come from the parsed front matter? */
            if (str_contains($expression, '$meta')) {
                $fields[] = $key;
            } else {
                $structural[] = $key;
            }
        }

        sort($fields);
        sort($structural);

        return ['fields' => $fields, 'structural' => $structural];
    }

    /** The field names §3.2b's table lists, in document order. */
    private function documentedFields(): array
    {
        $process = self::read(self::PROCESS);

        $at = strpos($process, '## 3.2b');
        $this->assertNotFalse($at,
            self::PROCESS . ' no longer has a §3.2b front-matter field table. That section exists '
            . 'BECAUSE this document went stale once when a field was added — removing it removes '
            . 'the only place a drafter can read which fields the process uses.');

        $section = substr($process, $at);
        $next = strpos($section, "\n## ");
        $section = $next === false ? $section : substr($section, 0, $next);

        preg_match_all('{^\| `([a-z_]+)`}m', $section, $m);

        $listed = array_values(array_unique($m[1] ?? []));
        sort($listed);

        return $listed;
    }

    // =============================================================================================
    // premises — a census that has stopped reading must say so
    // =============================================================================================

    #[Test]
    public function test_premise_both_sides_parse_into_a_plausible_number_of_keys(): void
    {
        ['fields' => $fields, 'structural' => $structural] = $this->recordKeys();

        $this->assertGreaterThan(self::MIN_FIELDS, count($fields), sprintf(
            'only %d front-matter field(s) were found in %s. The record builder has been '
            . 'restructured and this census is now reading almost nothing: %s',
            count($fields), self::LIBRARY, implode(', ', $fields)
        ));

        $this->assertGreaterThan(self::MIN_STRUCTURAL, count($structural), sprintf(
            'only %d structural key(s) were found, so the front-matter/structural split is no '
            . 'longer working and every key may be being counted as a field: %s',
            count($structural), implode(', ', $structural)
        ));

        $this->assertGreaterThan(self::MIN_FIELDS, count($this->documentedFields()),
            'the process document\'s §3.2b table parses into too few rows to be the field table.');
    }

    /**
     * A POSITIVE AND A NEGATIVE CONTROL ON THE RULE ITSELF.
     *
     * `version` must be classified as front matter and `slug` as structural. Without these the
     * split could invert and both lists would still be "plausible".
     */
    #[Test]
    public function test_premise_the_front_matter_rule_classifies_a_known_field_and_a_known_structural_key(): void
    {
        ['fields' => $fields, 'structural' => $structural] = $this->recordKeys();

        $this->assertContains('version', $fields,
            '`version` is read from the front matter and must be classified as a field.');

        $this->assertContains('slug', $structural,
            '`slug` is derived from the filename and must be classified as structural. If it is '
            . 'being counted as a field, the `$meta` rule has inverted.');

        $this->assertNotContains('body', $fields,
            'the article body is the content AFTER the front matter, not a field in it.');
    }

    // =============================================================================================
    // the rule, both directions
    // =============================================================================================

    /**
     * EVERY FRONT-MATTER FIELD THE PARSER READS IS LISTED IN THE WRITTEN PROCESS, AND NOTHING ELSE
     * IS.
     *
     * Both directions, because both have happened to this document: a field was added and the table
     * did not mention it (which is why §3.2b exists), and a table can equally outlive a field that
     * has been removed, leaving a drafter setting a key nothing reads.
     */
    #[Test]
    public function test_the_written_process_lists_exactly_the_fields_the_parser_reads(): void
    {
        $fields = $this->recordKeys()['fields'];
        $listed = $this->documentedFields();

        $undocumented = array_values(array_diff($fields, $listed));
        $phantom = array_values(array_diff($listed, $fields));

        $this->assertSame([], $undocumented, sprintf(
            "%d front-matter field(s) are read by %s and appear in NO row of §3.2b of the written "
            . "release process:\n  %s\n\nA drafter following that document cannot know the field "
            . "exists. This is the exact failure §3.2b was added to prevent, and its own heading "
            . "records that it happened once already.",
            count($undocumented), self::LIBRARY, implode("\n  ", $undocumented)
        ));

        $this->assertSame([], $phantom, sprintf(
            "%d field(s) are listed in §3.2b of the written release process and are read by "
            . "NOTHING in %s:\n  %s\n\nA drafter following that document would set a key the parser "
            . "ignores, and believe they had done something.",
            count($phantom), self::LIBRARY, implode("\n  ", $phantom)
        ));
    }

    /**
     * AND THE TABLE SAYS WHAT ENFORCES EACH FIELD, which is the column that makes it a process
     * document rather than a list.
     *
     * A field row with an empty enforcement cell is the shape of a promise with nothing behind it —
     * the same shape as a `version` label with nothing deciding what increments it.
     */
    #[Test]
    public function test_every_documented_field_says_what_enforces_it(): void
    {
        $process = self::read(self::PROCESS);
        $section = substr($process, (int) strpos($process, '## 3.2b'));
        $next = strpos($section, "\n## ");
        $section = $next === false ? $section : substr($section, 0, $next);

        $empty = [];

        foreach (explode("\n", $section) as $line) {
            if (preg_match('{^\| `([a-z_]+)`\s*\|(.*)$}', $line, $m) !== 1) {
                continue;
            }

            $cells = array_map('trim', explode('|', rtrim($m[2], '|')));

            /* The last cell is "what enforces it". A row with fewer cells has lost the column. */
            if (count($cells) < 2 || ($cells[count($cells) - 1] ?? '') === '') {
                $empty[] = $m[1];
            }
        }

        $this->assertSame([], $empty, sprintf(
            "%d field row(s) in §3.2b name no enforcement:\n  %s\n\nThe enforcement column is what "
            . 'makes that table a process rather than a list. A row with it blank is a field the '
            . 'process asks for and nothing checks.',
            count($empty), implode("\n  ", $empty)
        ));
    }
}
