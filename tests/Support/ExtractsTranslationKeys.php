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
}
