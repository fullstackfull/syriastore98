<?php

namespace Tests\Support;

/**
 * THE ONE EXTRACTOR FOR `__()` KEYS, BECAUSE A SECOND COPY OF IT WAS A SECOND PLACE TO BE WRONG.
 * ==============================================================================================
 *
 * Two censuses now ask "which translatable strings are on this view": the glob-scoped
 * `Tests\Unit\Merchant\ArabicUiCoverageTest` and the route-derived
 * `Tests\Feature\Merchant\PanelSurfaceTranslationCensusTest`. They ask it of different
 * POPULATIONS on purpose -- see that second file's docblock -- but the extraction itself must be
 * one implementation, for the reason `CLAUDE.md` gives about the brace walk that was copied and
 * then wrong in the copy: the second copy passed while scanning less.
 *
 * Everything the older census learned about this extraction is preserved here, because each
 * clause was a red run:
 *
 *   - COMMENTS ARE STRIPPED FIRST. A `{{-- --}}` docblock that explains the calling convention
 *     (`:hint="__('...')"`) otherwise yields a key, and a census about translation keys is broken
 *     by prose about translation keys. `StripsSourceComments` does the Blade half first because
 *     `{{-- --}}` can legally contain PHP comment syntax.
 *   - A LITERAL THAT IS NOTHING BUT A PLACEHOLDER IS SKIPPED, and a key that merely BEGINS with
 *     one is not. `str_starts_with($key, ':')` was the earlier rule and it hid ten real sentences.
 *   - `__($variable)` never produces a key: the pattern matches a quoted literal only.
 *   - ESCAPED QUOTES inside the literal are allowed and unescaped afterwards, so
 *     `__('You\'re done')` yields the key the translator has to match.
 *
 * A THIRD CENSUS NOW READS THIS TRAIT, AND IT NEEDED A WIDER QUESTION THAN `__()`.
 * `Tests\Unit\Localisation\FirstPartyKeysAreDeclaredInBothFilesTest` (GAP-642) asks whether a key
 * is declared in EITHER language file, over every first-party file rather than a glob list, so it
 * has to see `@lang`, `trans()`, `trans_choice()` and the `Lang` facade as well -- `__()` is not
 * the only caller, and CLAUDE.md's rule is that a list of dangerous spellings is always short by
 * the one nobody thought of. `everyTranslatableCallIn()` below is that wider reader. It is ADDED
 * rather than substituted: `translationKeysIn()` is unchanged to the character, so neither older
 * census shifts by one key, which is the only honest way to widen a shared extractor.
 */
trait ExtractsTranslationKeys
{
    use StripsSourceComments;

    /**
     * Every translatable literal in one Blade or PHP file, comments stripped.
     *
     * @return list<string>
     */
    protected function translationKeysIn(string $absolutePath): array
    {
        $source = $this->sourceWithoutComments($absolutePath);

        preg_match_all(
            '/__\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*[,)]|__\(\s*"((?:[^"\\\\]|\\\\.)*)"\s*[,)]/',
            $source,
            $matches,
            PREG_SET_ORDER
        );

        $keys = [];

        foreach ($matches as $match) {
            $raw = $match[1] !== '' ? $match[1] : ($match[2] ?? '');

            if ($raw === '') {
                continue;
            }

            $key = str_replace(["\\'", '\\"'], ["'", '"'], $raw);

            if (preg_match('/^:[a-zA-Z_][a-zA-Z0-9_]*$/', $key) === 1) {
                continue;
            }

            $keys[$key] = true;
        }

        return array_keys($keys);
    }

    /**
     * EVERY translatable call in one file, whichever helper spells it, split into the keys that
     * can be resolved statically and the sites that cannot.
     *
     * A SAFE SET, NOT A BLOCKLIST, ON THE ARGUMENT AXIS. The callers are enumerated because they
     * are a closed list the framework defines; what the first ARGUMENT may be is inverted, which
     * is where the hazard lives. Exactly two shapes are SAFE: one single-quoted literal, or one
     * double-quoted literal containing no `$`. Everything else -- a variable, a concatenation, an
     * interpolation, a nested call, a constant, a heredoc -- is UNRESOLVABLE *by default* and is
     * reported, never silently skipped. `__($metricSpec['label'])` is a real translatable site
     * whose key is only known at run time, and a census that drops it quietly understates itself;
     * one that counts it as a literal invents a key. It is counted as neither.
     *
     * The caller list is `__`, `@lang`, `trans`, `trans_choice` and the `Lang` facade's `get`,
     * `has`, `choice` and `getFromJson`, in any of the facade's three spellings. `(?<![\w$])`
     * stops `mytrans(` and `$trans(` matching.
     *
     * @return array{keys: array<string,true>, unresolvable: list<string>}
     */
    protected function everyTranslatableCallIn(string $absolutePath): array
    {
        $source = $this->sourceWithoutComments($absolutePath);

        $pattern = '/(?<![\w$])(?:@lang|__|trans_choice|trans'
            . '|(?:\\\\?(?:Illuminate\\\\Support\\\\Facades\\\\)?Lang)\s*::\s*'
            . '(?:get|has|choice|getFromJson))\s*\(/i';

        $keys = [];
        $unresolvable = [];

        if (preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return ['keys' => $keys, 'unresolvable' => $unresolvable];
        }

        foreach ($matches[0] as [$matched, $offset]) {
            $argument = substr($source, $offset + strlen($matched), 4000);

            if (preg_match('/^\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*[,)]/', $argument, $quoted) === 1) {
                $key = str_replace(["\\'", '\\\\'], ["'", '\\'], $quoted[1]);
            } elseif (preg_match('/^\s*"((?:[^"\\\\$]|\\\\.)*)"\s*[,)]/', $argument, $quoted) === 1) {
                $key = str_replace(['\\"', '\\\\'], ['"', '\\'], $quoted[1]);
            } else {
                $unresolvable[] = trim($matched)
                    . trim((string) preg_replace('/\s+/', ' ', substr($argument, 0, 70)));

                continue;
            }

            if ($key === '' || preg_match('/^:[a-zA-Z_][a-zA-Z0-9_]*$/', $key) === 1) {
                continue;
            }

            $keys[$key] = true;
        }

        return ['keys' => $keys, 'unresolvable' => $unresolvable];
    }
}
