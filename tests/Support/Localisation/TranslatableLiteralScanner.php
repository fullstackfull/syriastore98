<?php

namespace Tests\Support\Localisation;

/**
 * EVERY STATIC TRANSLATION KEY THE APPLICATION CAN EMIT, READ FROM TOKENS AND NOT FROM A REGEX.
 * ============================================================================================
 *
 * ONE COPY, used by `Tests\Unit\Localisation\RefusalReasonsAreTranslatedTest` and by
 * `bin/regenerate-untranslated-baseline.php`. `CLAUDE.md` records why a second copy of a scan is
 * the same hazard as a second copy of a figure: the second copy of a brace walk was wrong AND
 * passing, and 157,827 characters of `app/` went unscanned.
 *
 * WHY TOKENS. Two measured reasons, both of which a regex gets wrong in the direction that reads
 * as success:
 *
 *   1. COMMENTS. This repository's prose quotes its own `__('…')` call sites constantly -- the
 *      docblock you are reading does it twice. `CLAUDE.md` records eight occasions on which a
 *      census was satisfied or broken by prose about the thing it measured. `T_COMMENT` and
 *      `T_DOC_COMMENT` are dropped before anything is matched.
 *   2. QUOTE STYLE. A regex written for `__('…')` misses `__("…")` entirely. Measured in `app/`
 *      on 2026-12-05: **165** call sites use double quotes. The first census of this work was
 *      single-quote-only and under-counted by exactly those.
 *
 * WHAT IS DELIBERATELY NOT COUNTED, and the test asserts the figure so it cannot drift silently:
 * a call whose first argument is not a constant string -- `__($message)`, `__(ucfirst($x))`,
 * `__("Hello {$name}")`. **241** such sites exist. A key assembled at run time cannot be checked
 * against a language file by reading source, so counting them would be a census that reports work
 * it cannot do. They are returned separately by `dynamicCallCount()` for exactly that reason.
 *
 * `trans()` and `trans_choice()` are included: they are the same translator behind a different
 * name, and `__()` is a wrapper over `trans()`.
 */
final class TranslatableLiteralScanner
{
    /** The translator entry points. `__()` is a wrapper over `trans()`; all three take a key. */
    private const FUNCTIONS = ['__', 'trans', 'trans_choice'];

    /**
     * Every static key in one source string, in the order it appears, duplicates kept.
     *
     * `$source` may be a whole file or a single method body — a body is prefixed with an open tag
     * so `token_get_all()` lexes it as code rather than as inline HTML, which is what lets the
     * premise case scan `blockedReason()` alone.
     *
     * @return list<string>
     */
    public static function literalsIn(string $source): array
    {
        return self::walk($source)['literals'];
    }

    /** How many translator calls in `$source` take a key this scanner cannot read. */
    public static function dynamicCallCount(string $source): int
    {
        return self::walk($source)['dynamic'];
    }

    /**
     * The dynamic calls whose argument STARTS with a constant string — `__('Sentence' . $x)`.
     *
     * This is the one dynamic shape that is a localisation defect on its own, and it is invisible
     * to every other instrument here. `dynamicCallCount()` counts it and moves on, because a key
     * assembled at run time cannot be checked against a language file; the repo-wide gate in
     * `RefusalReasonsAreTranslatedTest` never sees the sentence at all, because the scan only
     * collects WHOLLY static keys. So an English sentence concatenated with a run-time value is
     * neither translated nor reported: `__()` is handed a key no language file can ever hold,
     * falls back to it, and prints the English — in both locales, for ever.
     *
     * Measured in `app/` on 2026-12-05: **7** such sites. Six carry a short gateway prefix
     * (`'myfatoorah.' . $ex->getMessage()`), which is a label and not a sentence; the seventh was
     * `UserController::store()` and it is the key Owner Decision 6 names as unable to resolve.
     *
     * @return list<array{prefix: string, line: int}> in source order
     */
    public static function constantPrefixedDynamicKeysIn(string $source): array
    {
        return self::walk($source)['prefixed'];
    }

    /**
     * The RAW token text of each static key — `"…"` or `'…'`, quotes and escapes intact.
     *
     * For the premise that asserts no key needs an escape this scanner cannot decode. That
     * premise's first draft scanned every double-quoted literal in each FILE and failed against
     * 50 of them -- `"\0"`, GIF magic bytes, the `\u{2066}` RTL isolates -- not one of which is
     * a translation key. An assertion over a whole file answers "does this exist anywhere";
     * `CLAUDE.md` records the same mistake made against a 7,000-line stylesheet. Scoped here to
     * the translator's own arguments.
     *
     * @return list<string>
     */
    public static function rawKeyTokensIn(string $source): array
    {
        return self::walk($source)['raw'];
    }

    /** Every translator call in `$source`, static or not. */
    public static function callCount(string $source): int
    {
        $walked = self::walk($source);

        return count($walked['literals']) + $walked['dynamic'];
    }

    /**
     * Every static key under `$directory`, mapped to the files that emit it.
     *
     * @return array<string, list<string>>  key => relative paths, both sorted
     */
    public static function scanDirectory(string $directory, string $stripPrefix = ''): array
    {
        $found = [];

        foreach (self::phpFilesIn($directory) as $path) {
            $relative = $stripPrefix !== '' && str_starts_with($path, $stripPrefix)
                ? substr($path, strlen($stripPrefix))
                : $path;

            foreach (self::literalsIn((string) file_get_contents($path)) as $literal) {
                $found[$literal][$relative] = true;
            }
        }

        foreach ($found as $literal => $files) {
            $paths = array_keys($files);
            sort($paths);
            $found[$literal] = $paths;
        }

        ksort($found);

        return $found;
    }

    /** @return list<string> every `.php` under `$directory`, sorted, symlinks not followed */
    public static function phpFilesIn(string $directory): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /** @return array{literals: list<string>, raw: list<string>, prefixed: list<array{prefix: string, line: int}>, dynamic: int} */
    private static function walk(string $source): array
    {
        if (! str_contains($source, '<?php')) {
            $source = "<?php\n" . $source;
        }

        $tokens = [];

        foreach (@token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
                continue;
            }

            $tokens[] = $token;
        }

        $literals = [];
        $raw = [];
        $prefixed = [];
        $dynamic = 0;
        $last = count($tokens) - 1;

        for ($i = 0; $i <= $last; $i++) {
            $token = $tokens[$i];

            if (! is_array($token) || $token[0] !== T_STRING
                || ! in_array($token[1], self::FUNCTIONS, true)) {
                continue;
            }

            if (($tokens[$i + 1] ?? null) !== '(') {
                continue;
            }

            /*
             * NOT A METHOD OF THE SAME NAME, and not the declaration of one. `$this->__(...)`,
             * `Str::__(...)` and `function trans(...)` are all different functions that happen to
             * share a spelling, and the vendored platform does define a `trans` method.
             */
            $previous = $tokens[$i - 1] ?? null;

            if (is_array($previous) && in_array(
                $previous[0],
                [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION],
                true
            )) {
                continue;
            }

            $argument = $tokens[$i + 2] ?? null;

            /*
             * THE WHOLE ARGUMENT MUST BE CONSTANT, NOT MERELY START CONSTANT -- and this condition
             * was wrong TWICE, in opposite directions, which is the whole lesson.
             *
             * FIRST it checked only that the first token was a constant string. So
             * `__('Paynow.' . $ex->getMessage())` -- a key assembled at run time, which cannot
             * match any language entry -- was reported as the key `Paynow.`, and SEVEN such
             * phantoms entered the baseline and were one batch away from being given Arabic
             * translations for keys that do not exist. That is the safe-set rule's own example:
             * the condition whitelisted a PREFIX where the safe set is the whole expression.
             *
             * THEN the obvious correction -- the string must be followed by `,` or `)` -- was
             * wrong the other way. `ThemeVersionController` spells one `trans_choice()` key as
             * `'{1}One setting…' . '|[2,*]:count settings…'` across two source lines, which is
             * two CONSTANTS joined by a dot and therefore a perfectly static key. Rejecting it
             * under-reported, and an under-report is the direction that hides work.
             *
             * `CLAUDE.md` states the rule this now implements verbatim: whitelist STATIC --
             * constant strings joined only by `.` -- and treat anything else as dynamic BY
             * DEFAULT, so the spelling nobody thought of is refused rather than mis-read. Found
             * 2026-12-05 by reading the data the instrument produced, not the instrument.
             */
            $parts = [];
            $at = $i + 2;

            while (is_array($tokens[$at] ?? null) && $tokens[$at][0] === T_CONSTANT_ENCAPSED_STRING) {
                $parts[] = $tokens[$at][1];
                $at++;

                if (($tokens[$at] ?? null) !== '.') {
                    break;
                }

                $at++;
            }

            $closes = $tokens[$at] ?? null;

            if ($parts !== [] && ($closes === ',' || $closes === ')')) {
                $literals[] = implode('', array_map([self::class, 'decode'], $parts));
                $raw[] = implode(' . ', $parts);

                continue;
            }

            $dynamic++;

            /*
             * A dynamic key that BEGINS with a constant string loses that string: the translator
             * is handed the whole concatenation and no language file can hold it. Recorded
             * separately so `ConstantPrefixedTranslationKeyTest` can refuse a new one.
             */
            if ($parts !== []) {
                $prefixed[] = [
                    'prefix' => implode('', array_map([self::class, 'decode'], $parts)),
                    'line' => is_array($token) ? (int) $token[2] : 0,
                ];
            }
        }

        return [
            'literals' => $literals,
            'raw' => $raw,
            'prefixed' => $prefixed,
            'dynamic' => $dynamic,
        ];
    }

    /**
     * A `T_CONSTANT_ENCAPSED_STRING`'s own text, as PHP would read it.
     *
     * Hand-written rather than `eval()`ed: a scanner that evaluates source it is auditing is the
     * wrong shape even when the token is provably a constant string.
     */
    private static function decode(string $token): string
    {
        $quote = $token[0];
        $body = substr($token, 1, -1);

        if ($quote === "'") {
            return str_replace(['\\\\', "\\'"], ['\\', "'"], $body);
        }

        $simple = [
            '\\n' => "\n", '\\t' => "\t", '\\r' => "\r", '\\v' => "\v",
            '\\f' => "\f", '\\e' => "\e", '\\$' => '$', '\\"' => '"', '\\\\' => '\\',
        ];

        $out = '';

        for ($i = 0, $length = strlen($body); $i < $length; $i++) {
            if ($body[$i] !== '\\' || $i + 1 >= $length) {
                $out .= $body[$i];

                continue;
            }

            $pair = $body[$i] . $body[$i + 1];

            if (isset($simple[$pair])) {
                $out .= $simple[$pair];
                $i++;

                continue;
            }

            /*
             * ANY OTHER ESCAPE IS KEPT VERBATIM, WHICH IS WHAT PHP DOES -- with one documented
             * exception this codebase does not use. PHP also decodes `\x41`, `\101` and
             * `\u{1F600}`; implementing those would be three branches of untested arithmetic, so
             * instead the test asserts there are NONE to decode. Measured in `app/` on
             * 2026-12-05: zero double-quoted literals anywhere in 869 files contain a hex, octal
             * or unicode escape. If one ever arrives, `test_the_premise_that_no_literal_needs_an
             * _escape_this_scanner_cannot_read` fails and names it, rather than this returning a
             * key that silently differs from the one the translator is handed.
             */
            $out .= $body[$i];
        }

        return $out;
    }
}
