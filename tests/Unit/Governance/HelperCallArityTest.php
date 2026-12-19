<?php

namespace Tests\Unit\Governance;

use Tests\TestCase;

/**
 * GAP-529.  NO CALL IN `app/` PASSES MORE ARGUMENTS THAN ITS HELPER DECLARES.
 *
 * PHP discards extra arguments to a USER-DEFINED function in silence -- no warning, no error, no
 * deprecation, at any error_reporting level.  So `getSuperAdminAllSetting($objUser->id, getCurrentStore())`
 * against a `function getSuperAdminAllSetting()` that declares nothing is not a type error a run
 * would surface: it is a call that *reads as* scoped and is not, and four first-party sites had it.
 * One of them, `default_currency_format_with_sym()`, named a store id and then formatted every
 * figure with the PLATFORM OPERATOR's symbol and separators.
 *
 * WHY THIS IS A CENSUS AND NOT FOUR ASSERTIONS.  The four were found by grepping for one spelling,
 * `getSuperAdminAllSetting([^)]`, which is a dangerous-spellings list -- this repository's own rule
 * is to enumerate the SAFE set instead, because the list is always short by the spelling nobody
 * thought of.  The safe set here is exact and checkable: a call passes AT MOST as many arguments as
 * its target declares.  Anything else is a defect by default, including in a helper nobody has
 * looked at yet.
 *
 * THE DECLARED ARITY COMES FROM REFLECTION, NOT FROM PARSING.  `ReflectionFunction` answers against
 * the function the container actually loaded, so a declaration this test cannot parse cannot give it
 * a wrong answer either -- and a helper that moves file, or gains a parameter, is re-measured rather
 * than re-pointed.  The CALL sites come from `token_get_all()`, which skips comments for free, so
 * prose naming a call cannot satisfy or break the census (that trap has fired eight times here).
 *
 * SCOPE, STATED RATHER THAN IMPLIED.  First-party `app/` PHP only.  Blade is excluded because
 * `token_get_all()` hands back `{{ helper(1, 2) }}` as one `T_INLINE_HTML` blob and a raw-text paren
 * walk over a template mis-counts on any string holding a comma; the three Blade call sites of the
 * helper that produced this defect pass one argument each and were checked by hand.  Vendored
 * `packages/workdo/` is excluded because it is not ours to change.
 */
class HelperCallArityTest extends TestCase
{
    /** Helpers whose call sites this census checks: the global functions `app/Helper/helper.php` declares. */
    private function helperArities(): array
    {
        $source = file_get_contents(base_path('app/Helper/helper.php'));

        // The declaration names, read off the tokens rather than a regex over raw text.
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($t) => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));

        $declared = [];
        foreach ($tokens as $i => $token) {
            if (is_array($token) && $token[0] === T_FUNCTION
                && isset($tokens[$i + 1]) && is_array($tokens[$i + 1]) && $tokens[$i + 1][0] === T_STRING) {
                $declared[] = $tokens[$i + 1][1];
            }
        }

        $arities = [];
        $unresolved = [];
        foreach (array_unique($declared) as $name) {
            if (! function_exists($name)) {
                // A helper that does not resolve takes its OWN call sites out of the census with
                // it, silently. `app/Helper/helper.php` is in composer's `autoload.files`, so all
                // of them resolve today; the caller asserts this list is empty rather than
                // trusting that.
                $unresolved[] = $name;

                continue;
            }
            $reflection = new \ReflectionFunction($name);
            $arities[$name] = $reflection->isVariadic() ? PHP_INT_MAX : $reflection->getNumberOfParameters();
        }

        return [$arities, $unresolved, array_values(array_unique($declared))];
    }

    /** Every call of a named function in one file, as `['name' => ..., 'args' => ..., 'line' => ...]`. */
    private function callsIn(string $path, array $names): array
    {
        $tokens = token_get_all(file_get_contents($path));
        $clean = [];
        foreach ($tokens as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $clean[] = $token;
        }

        $qualified = defined('T_NAME_FULLY_QUALIFIED') ? T_NAME_FULLY_QUALIFIED : null;

        $calls = [];
        foreach ($clean as $i => $token) {
            if (! is_array($token)) {
                continue;
            }

            // `\foo(` is ONE token on PHP 8 -- `T_NAME_FULLY_QUALIFIED`, text `\foo` -- not a
            // `T_STRING`, and the leading backslash is idiomatic in this codebase. Keying on
            // `T_STRING` alone skipped it twice over: wrong token id, and a name that would not
            // have matched the map either.
            if ($token[0] === T_STRING) {
                $called = $token[1];
            } elseif ($qualified !== null && $token[0] === $qualified) {
                $called = ltrim($token[1], '\\');
            } else {
                continue;
            }

            if (! isset($names[$called])) {
                continue;
            }
            // A declaration, a method call, a static call or a property is not a call of the global function.
            $before = $clean[$i - 1] ?? null;
            if (is_array($before) && in_array($before[0], [T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW], true)) {
                continue;
            }
            if (is_array($before) && defined('T_NULLSAFE_OBJECT_OPERATOR') && $before[0] === T_NULLSAFE_OBJECT_OPERATOR) {
                continue;
            }
            if (($clean[$i + 1] ?? null) !== '(') {
                continue;
            }

            // Walk to the matching ')' counting commas at depth 1.  A spread makes the count unknowable.
            /* THREE OPENERS ARE ARRAY TOKENS WHOSE TEXT IS NOT A BARE BRACKET, and each one that
               increments nothing while its `}` or `]` still decrements ends the walk early and
               UNDER-counts -- silently, which is the direction that reads as clean. `{` inside a
               double-quoted string is `T_CURLY_OPEN`; `${` is `T_DOLLAR_OPEN_CURLY_BRACES`; `#[`
               opening an attribute is `T_ATTRIBUTE`. Closers are always single-character tokens,
               so a string literal that merely ENDS in `(` cannot open a level here. */
            $openTokens = array_values(array_filter([
                T_CURLY_OPEN,
                defined('T_DOLLAR_OPEN_CURLY_BRACES') ? T_DOLLAR_OPEN_CURLY_BRACES : null,
                defined('T_ATTRIBUTE') ? T_ATTRIBUTE : null,
            ], static fn ($id) => $id !== null));

            $depth = 0;
            $args = 0;
            $sawAny = false;
            $spread = false;
            $lastAtDepthOne = null;
            for ($j = $i + 1, $n = count($clean); $j < $n; $j++) {
                $t = $clean[$j];
                $text = is_array($t) ? $t[1] : $t;
                if ((! is_array($t) && in_array($text, ['(', '[', '{'], true))
                    || (is_array($t) && in_array($t[0], $openTokens, true))) {
                    $depth++;
                    continue;
                }
                if (! is_array($t) && in_array($text, [')', ']', '}'], true)) {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                    continue;
                }
                if ($depth === 1) {
                    $sawAny = true;
                    $lastAtDepthOne = $text;
                    if ($text === ',') {
                        $args++;
                    }
                    if (is_array($t) && defined('T_ELLIPSIS') && $t[0] === T_ELLIPSIS) {
                        $spread = true;
                    }
                }
            }

            /* A TRAILING COMMA IS NOT AN ARGUMENT. `foo($a, $b,)` leaves a depth-1 `,` after the
               last one, so the count would read 3 for a two-parameter helper and name a CORRECT
               call as an offender. `app/` holds hundreds of comma-before-`)` sites, so the style
               is live here. */
            if ($lastAtDepthOne === ',') {
                $args--;
            }

            if ($spread) {
                continue;
            }

            $calls[] = [
                'name' => $called,
                'args' => $sawAny ? $args + 1 : 0,
                'line' => $token[2],
            ];
        }

        return $calls;
    }

    private function phpFilesUnder(string $relative): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path($relative), \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    public function test_no_call_in_app_passes_more_arguments_than_its_helper_declares(): void
    {
        [$arities, $unresolved, $declared] = $this->helperArities();

        // Premise: the helper file really did yield a substantial set, so an empty map cannot pass.
        $this->assertGreaterThan(50, count($arities), 'the helper census resolved almost nothing, so it is measuring nothing');
        $this->assertArrayHasKey('getSuperAdminAllSetting', $arities);
        $this->assertSame(0, $arities['getSuperAdminAllSetting'], 'the helper at the centre of GAP-529 gained a parameter; re-read the four call sites');

        /* EVERY DECLARED HELPER RESOLVED. One that does not takes its own call sites out of the
           census with it and nothing says so -- the quiet reduction this file exists to prevent,
           arriving inside the file. */
        $this->assertSame([], $unresolved,
            'These helpers are declared in app/Helper/helper.php but do not resolve at run time, so '
            . "their call sites are NOT being checked:\n  " . implode("\n  ", $unresolved)
            . "\nThe file is in composer's `autoload.files`, so this is normally empty.");
        $this->assertSame(count($declared), count($arities),
            'the resolved map is smaller than the declared set, so some call sites are unmeasured');

        /* THE CALL-SITE POPULATION, which the arity floor above does NOT cover: that one asserts
           the map, this one asserts the WALK. With an empty file list or a recogniser that stopped
           matching, `$offenders` is `[]` and the assertion below is green over nothing -- which is
           exactly the failure mode a ratchet is written to prevent, so it is asserted here rather
           than assumed. */
        $files = $this->phpFilesUnder('app');
        $this->assertGreaterThan(500, count($files),
            'almost no PHP files were walked under app/, so this census has no population and '
            . 'passes against anything');

        $recognised = 0;

        $offenders = [];
        foreach ($files as $path) {
            foreach ($this->callsIn($path, $arities) as $call) {
                $recognised++;
                if ($call['args'] > $arities[$call['name']]) {
                    $offenders[] = sprintf(
                        '%s:%d  %s() declares %d parameter(s), called with %d',
                        str_replace(base_path() . '/', '', $path),
                        $call['line'],
                        $call['name'],
                        $arities[$call['name']],
                        $call['args']
                    );
                }
            }
        }

        $this->assertGreaterThan(1000, $recognised,
            'the walk recognised almost no helper calls across app/, so the offender list is empty '
            . 'for want of input rather than for want of offenders');

        $this->assertSame([], $offenders, "A call passes arguments its helper discards in silence:\n" . implode("\n", $offenders));
    }

    public function test_the_census_sees_an_over_argumented_call_and_is_quiet_when_the_arity_is_right(): void
    {
        $dir = storage_path('framework/testing/helper-arity-' . getmypid());
        @mkdir($dir, 0777, true);

        // `str_repeat` declares exactly two, so three is over and two is right -- a real function, so
        // reflection answers without this fixture having to declare anything.
        $arities = ['str_repeat' => 2];

        $over = $dir . '/over.php';
        file_put_contents($over, "<?php\n\$x = str_repeat('a', 2, 3);\n");
        $bad = $this->callsIn($over, $arities);
        $this->assertCount(1, $bad);
        $this->assertSame(3, $bad[0]['args']);

        $ok = $dir . '/ok.php';
        file_put_contents($ok, "<?php\n\$x = str_repeat('a', 2);\n\$y = \$obj->str_repeat(1, 2, 3);\n");
        $good = $this->callsIn($ok, $arities);
        $this->assertCount(1, $good, 'a method call of the same name must not be counted as the global function');
        $this->assertSame(2, $good[0]['args']);

        // A nested call must not inflate the outer count, and a comma inside a string must not count.
        $nested = $dir . '/nested.php';
        file_put_contents($nested, "<?php\n\$x = str_repeat(implode(',', [1, 2, 3]), 2);\n");
        $n = $this->callsIn($nested, $arities);
        $this->assertSame(2, $n[0]['args'], 'commas inside a nested call or a string literal are not arguments of the outer call');

        /* A FULLY-QUALIFIED CALL IS SEEN. `\str_repeat(` is one `T_NAME_FULLY_QUALIFIED` token on
           PHP 8, not a `T_STRING`, so keying on `T_STRING` skipped it entirely -- and a census that
           cannot see a spelling reports zero offenders in it. Leading backslashes are idiomatic
           here, so this arm is the one that would have gone quiet first. */
        $fq = $dir . '/fq.php';
        file_put_contents($fq, "<?php\n\$x = \\str_repeat('a', 2, 3);\n");
        $q = $this->callsIn($fq, $arities);
        $this->assertCount(1, $q, 'a `\\`-prefixed call of the same helper must be recognised');
        $this->assertSame('str_repeat', $q[0]['name'], 'the leading backslash must be stripped before the map is consulted');
        $this->assertSame(3, $q[0]['args']);

        /* A TRAILING COMMA IS NOT AN ARGUMENT, and this is the arm that fails in the LOUD
           direction: without it the walk reports 3 for a correct two-argument call and names it as
           an offender -- a false positive against code that is right. */
        $trailing = $dir . '/trailing.php';
        file_put_contents($trailing, "<?php\n\$x = str_repeat(\n    'a',\n    2,\n);\n");
        $tr = $this->callsIn($trailing, $arities);
        $this->assertCount(1, $tr);
        $this->assertSame(2, $tr[0]['args'], 'a trailing comma before the closing paren is not a third argument');

        /* AN ARGUMENT LIST CARRYING `${` OR AN INTERPOLATED `{` MUST NOT END THE WALK EARLY. Both
           are array tokens whose text is not a bare bracket, so they increment nothing while their
           `}` still decrements -- which closes the list at the wrong place and UNDER-counts, the
           silent direction. */
        $interp = $dir . '/interp.php';
        file_put_contents($interp, "<?php\n\$k = 'x';\n\$x = str_repeat(\"a{\$k}b\", 2, 3);\n");
        $in = $this->callsIn($interp, $arities);
        $this->assertCount(1, $in, 'a call whose argument interpolates a variable must still be recognised');
        $this->assertSame(3, $in[0]['args'], 'the interpolation braces must not close the argument list early');

        array_map('unlink', [$over, $ok, $nested, $fq, $trailing, $interp]);
        @rmdir($dir);
    }
}
