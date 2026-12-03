<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\TestCase;

/**
 * P1-SEC-77 -- EVERY `unserialize()` IN app/ SAYS WHICH CLASSES IT MAY BUILD.
 * =================================================================================================
 *
 * `unserialize($bytes)` builds whatever class the bytes name and runs its `__wakeup()` / `__destruct()`. That is safe only over bytes nobody but the application
 * wrote, and an independent review of the encrypter change found one in first-party code that reads bytes from somewhere else: `SettingController` unserialized
 * the answer of `http://ip-api.com/php/<ip>` -- plain HTTP, so the remote host's, or anybody on the path's -- with no class restriction. Its vendored twin in the
 * Marketing module (`packages/workdo/Marketing/.../StoreController.php`, the same line) cannot be edited and is recorded with the work queue's P1-SEC-77.
 *
 * `['allowed_classes' => false]` turns every object into an inert `__PHP_Incomplete_Class`. (It does NOT stop an enum -- `ObjectFreeEncrypterTest` pins that -- which
 * is why request bytes go through the encrypter's plain-data check instead, and why this census is about the calls that read something else.)
 *
 * The census asks one thing of every call in app/: that its argument list contains `allowed_classes`. A call that really needs to build an
 * object (none does) would be listed in `ALLOWED_TO_BUILD` with its reason, which is the place a reviewer would look.
 *
 * -------------------------------------------------------------------------------------------------
 *  A STRING LITERAL IS NOT A COMMENT, AND STRIPPING COMMENTS DOES NOT HELP
 * -------------------------------------------------------------------------------------------------
 *
 * This census used to find its calls with a regex over the source with comments removed, and on
 * 2026-12-02 it reported `app/Support/Modules/VendoredMarketingRouteInventory.php` as an
 * unrestricted call. Measured: that file contains **zero** `T_STRING` tokens spelled `unserialize`
 * and exactly ONE textual occurrence -- inside a long single-quoted string in the inventory's data
 * table, a note recording that a VENDORED handler unserializes an HTTP response. There was no call
 * to restrict. Adding the file to `ALLOWED_TO_BUILD` would have recorded a call that does not
 * exist, in a security control, which is worse than the red check.
 *
 * It is CLAUDE.md's census-reads-its-own-prose trap one step further out: comment stripping is the
 * documented fix and it cannot reach this, because the prose is DATA. The same file already met the
 * same trap from a different census and solved it by avoiding the spelling (see the note on
 * `ContactController@index`, which says so). Avoiding the spelling again would have been the cheap
 * repair and would have left the instrument wrong for the next file, so the instrument was fixed.
 *
 * WHAT IT DOES NOW, AND WHY THE SAFE SET IS ENUMERATED RATHER THAN THE DANGEROUS ONE. CLAUDE.md §3:
 * *"when a census hunts for something dangerous, enumerate the SAFE set instead"* -- a list of
 * dangerous spellings is always short by the one nobody thought of. So every token that could be
 * this function's name is classified by its neighbours, and anything falling in no known bucket is
 * REPORTED rather than skipped. Measured on PHP 8.3, which is why the buckets are these:
 *
 *   | spelling                  | token                        | verdict               |
 *   |---------------------------|------------------------------|-----------------------|
 *   | `unserialize($x)`         | `T_STRING`                   | the global call       |
 *   | `UNSERIALIZE($x)`         | `T_STRING`                   | the global call -- function names are case-insensitive, and the old regex was case-SENSITIVE |
 *   | `\unserialize($x)`        | `T_NAME_FULLY_QUALIFIED`     | the global call -- **not a `T_STRING` at all**, so a T_STRING-only scan would have MISSED what the old regex caught |
 *   | `Foo\unserialize($x)`     | `T_NAME_QUALIFIED`           | a namespaced function, not this one |
 *   | `$o->unserialize($x)`     | `T_STRING` after `->`        | a method            |
 *   | `Foo::unserialize($x)`    | `T_STRING` after `::`        | a static method     |
 *   | `function unserialize()`  | `T_STRING` after `function`  | a declaration       |
 *   | `'unserialize()s ...'`    | `T_CONSTANT_ENCAPSED_STRING` | data -- excluded by construction |
 *   | `"unserialize() here"`    | `T_CONSTANT_ENCAPSED_STRING` | data                |
 *   | a heredoc body            | `T_ENCAPSED_AND_WHITESPACE`  | data                |
 *   | `// unserialize($x)`      | `T_COMMENT`                  | prose               |
 *   | `$unserialize`            | `T_VARIABLE`                 | a variable          |
 *
 * The last five are the ones that mattered: none of them is a name token, so the tokeniser excludes
 * every one of them without a list of spellings to keep up to date. `@unserialize(...)` keeps its
 * `@`, which is not a disqualifier, so `SettingController`'s call is still read.
 */
class UnserializeInAppNamesItsAllowedClassesTest extends TestCase
{
    /** file => reason, for a call that may build objects. Empty on purpose. */
    private const ALLOWED_TO_BUILD = [];

    /** The name tokens that could carry this function's name. */
    private const NAME_TOKENS = [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED];

    /**
     * Every `unserialize` name token under `$root`, classified.
     *
     * @return array{calls: list<string>, unrestricted: list<string>, unclassified: list<string>}
     */
    private function scan(string $root): array
    {
        $calls = [];
        $unrestricted = [];
        $unclassified = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            /* A superset pre-filter, so a file that never mentions the word is not tokenised. It is
               deliberately case-insensitive and deliberately looser than the classifier below. */
            if (stripos($source, 'unserialize') === false) {
                continue;
            }

            $relative = substr($file->getPathname(), strlen(dirname($root)) + 1);
            $tokens = token_get_all($source);

            foreach ($tokens as $index => $token) {
                if (! is_array($token) || ! in_array($token[0], self::NAME_TOKENS, true)) {
                    continue;
                }

                /* `\unserialize` and `Foo\unserialize` carry their separators in the token text. */
                if (strtolower(ltrim($token[1], '\\')) !== 'unserialize') {
                    continue;
                }

                $previous = $this->significantToken($tokens, $index, -1);
                $next = $this->significantToken($tokens, $index, 1);

                /* Not in call position at all: a constant, or a name used as something else. */
                if ($next !== '(') {
                    continue;
                }

                /* A namespaced function of the same name is a different function. */
                if ($token[0] === T_NAME_QUALIFIED) {
                    continue;
                }

                if (is_array($previous)) {
                    /* A method, a static method, or the one way to declare a function. */
                    if (in_array($previous[0], [
                        T_OBJECT_OPERATOR,
                        T_NULLSAFE_OBJECT_OPERATOR,
                        T_DOUBLE_COLON,
                        T_FUNCTION,
                    ], true)) {
                        continue;
                    }

                    /* `new unserialize(` is a class, not this function. */
                    if ($previous[0] === T_NEW) {
                        continue;
                    }

                    /* Anything else that is an ARRAY token in front of a call: report it rather
                       than guess, which is what keeps this from being a dangerous-spellings list. */
                    if (! in_array($previous[0], [T_RETURN, T_ECHO, T_PRINT, T_VARIABLE], true)) {
                        $unclassified[] = $relative . ': preceded by ' . token_name($previous[0])
                            . ' (' . trim($previous[1]) . ') -- classify it';

                        continue;
                    }
                }

                /* A global call. `$previous` is now a plain char token (`=`, `(`, `,`, `@`, `.`,
                   `;`) or one of the statement keywords above, none of which changes what is
                   called. */
                $calls[] = $relative;

                $arguments = $this->argumentList($source, $token, $tokens, $index);

                if (! str_contains($arguments, 'allowed_classes') && ! isset(self::ALLOWED_TO_BUILD[$relative])) {
                    $unrestricted[] = $relative . ': ' . preg_replace('/\s+/', ' ', substr($arguments, 0, 90));
                }
            }
        }

        sort($calls);
        sort($unrestricted);
        sort($unclassified);

        return ['calls' => $calls, 'unrestricted' => $unrestricted, 'unclassified' => $unclassified];
    }

    /**
     * The nearest token in `$direction` that is not whitespace, a comment or an attribute.
     *
     * @param  array<int, array{0: int, 1: string}|string>  $tokens
     * @return array{0: int, 1: string}|string|null
     */
    private function significantToken(array $tokens, int $from, int $direction)
    {
        for ($i = $from + $direction; $i >= 0 && $i < count($tokens); $i += $direction) {
            $candidate = $tokens[$i];

            if (is_array($candidate) && in_array($candidate[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $candidate;
        }

        return null;
    }

    /**
     * The call's own `unserialize( ... )` text, balanced on parentheses.
     *
     * @param  array{0: int, 1: string}  $token
     * @param  array<int, array{0: int, 1: string}|string>  $tokens
     */
    private function argumentList(string $source, array $token, array $tokens, int $index): string
    {
        /* The token stream carries the byte offset only with TOKEN_PARSE, so the open paren is
           found from the token index and the text is cut from the source by re-walking the tokens
           -- which keeps this independent of how the call is spaced. */
        $text = '';
        $depth = 0;

        for ($i = $index, $length = count($tokens); $i < $length; $i++) {
            $piece = is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            $text .= $piece;

            if ($piece === '(') {
                $depth++;
            } elseif ($piece === ')' && --$depth === 0) {
                break;
            }
        }

        return $text;
    }

    public function test_every_unserialize_call_in_app_names_the_classes_it_may_build(): void
    {
        $result = $this->scan(dirname(__DIR__, 3) . '/app');

        $this->assertContains('app/Support/Security/ObjectFreeEncrypter.php', $result['calls'], 'Premise: the scan finds the encrypter\'s own unserialize(), or it matches nothing.');
        $this->assertContains('app/Http/Controllers/SettingController.php', $result['calls'], 'Premise: the scan finds the ip-api.com call, or it matches nothing.');
        $this->assertSame([], $result['unclassified'], 'An `unserialize` name token in call position sits in a shape this census has no bucket for. Read it and add one -- do not widen the global-call default, which is what makes an unthought-of spelling land here instead of being missed.');
        $this->assertSame([], $result['unrestricted'], 'An unserialize() in app/ may build any class its bytes name. Pass [\'allowed_classes\' => false] (or list the call in ALLOWED_TO_BUILD with its reason).');
    }

    /**
     * THE INSTRUMENT ITSELF, IN BOTH DIRECTIONS.
     *
     * A census is the one kind of test that can find nothing and report success, and this one was
     * just rewritten to find LESS. Without this case, a classifier that had stopped recognising
     * calls altogether would pass the case above -- the two premise assertions would catch a total
     * collapse, but not a narrowing that happened to spare those two spellings.
     *
     * The fixture lives OUTSIDE the repository, which is not fussiness: a `.php` file holding a
     * real `unserialize($x)` with no `allowed_classes` committed under `app/` would be read by this
     * census and by every other census that walks `app/`, and it would be a true finding about a
     * file that exists only to be a fixture. `ScansPhpMethods` documents the same reasoning for the
     * same reason.
     */
    public function test_the_scan_reads_calls_and_not_prose_about_them(): void
    {
        $dir = sys_get_temp_dir() . '/g1-unserialize-fixture-' . getmypid();
        @mkdir($dir, 0777, true);

        $fixture = <<<'PHP'
            <?php
            /* A COMMENT: unserialize($commentBytes) with no restriction at all. */
            // another one: unserialize($lineCommentBytes)
            class Fixture
            {
                /** A DOC COMMENT naming unserialize($docBytes). */
                public const NOTE = 'a vendored handler that unserialize()s an HTTP response';
                public const DOUBLE = "prose about unserialize($interpolated) in a string";

                public function caught($bytes)
                {
                    return unserialize($bytes);
                }

                public function alsoCaught($bytes)
                {
                    return \unserialize($bytes);
                }

                public function restricted($bytes)
                {
                    return unserialize($bytes, ['allowed_classes' => false]);
                }

                public function notThisFunction($bytes)
                {
                    $this->unserialize($bytes);
                    Other::unserialize($bytes);
                    return \Vendor\Space\unserialize($bytes);
                }

                public function unserialize($bytes)
                {
                    $unserialize = $bytes;

                    return $unserialize;
                }
            }
            PHP;

        file_put_contents($dir . '/Fixture.php', $fixture);

        try {
            $result = $this->scan($dir);

            // THE CATCHING DIRECTION: both unrestricted global calls, and only those two.
            $this->assertCount(3, $result['calls'],
                'the scan no longer reads the three global calls in the fixture (two bare, one '
                . 'restricted). Found: ' . implode(', ', $result['calls']));

            $this->assertCount(2, $result['unrestricted'],
                'the scan must flag exactly the two global calls with no `allowed_classes` -- the '
                . 'plain one and the `\\`-qualified one, which is NOT a T_STRING and is the '
                . 'spelling a naive tokeniser rewrite drops. Found: '
                . implode(' | ', $result['unrestricted']));

            // THE NOT-CATCHING DIRECTION: no comment, string, heredoc, method, static call,
            // namespaced function, declaration or variable may contribute anything.
            $this->assertSame([], $result['unclassified'],
                'the fixture produced an unclassified shape: ' . implode(' | ', $result['unclassified']));

            // And the prose spellings specifically: if any had been read, the counts above would
            // be higher, but this names WHICH failure it is rather than leaving a number to read.
            foreach (['commentBytes', 'lineCommentBytes', 'docBytes', 'unserialize()s', 'interpolated'] as $prose) {
                $this->assertStringNotContainsString($prose, implode(' ', $result['unrestricted']),
                    "prose containing `{$prose}` was read as a call, which is the trap this "
                    . 'instrument was rewritten to close');
            }
        } finally {
            @unlink($dir . '/Fixture.php');
            @rmdir($dir);
        }
    }
}
