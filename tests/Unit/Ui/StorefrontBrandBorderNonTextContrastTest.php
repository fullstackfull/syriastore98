<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P03-A-03` — EVERY BRAND-COLOURED **NON-TEXT STATE INDICATOR** ON THE PRODUCT PAGE, AT 3:1.
 * =================================================================================================
 *
 * WHY A SECOND FILE AND NOT MORE CASES IN THE TAB-STRIP TEST. The tab strip's own test covers one
 * component, and on 2026-12-02 its evidence had to NAME a second brand-coloured border as *"not
 * measured by this instrument"* — which is the shape of the defect that component already produced:
 * `.tab-btn.active` was repaired in M2-E and `.tab-button.active`, ten lines below it in the same
 * file, was not. So this file is keyed by a SET of selectors rather than by one, and the set is
 * ratcheted against the browser instrument's own list.
 *
 * THE SET, and why each is in scope under WCAG 2.1 SC 1.4.11 (3:1 for non-text):
 *
 *   `.tab-button.active`  — the product tab strip's **2px bottom** border. The INACTIVE tab's
 *     border is `rgba(0, 0, 0, 0)` (browser-measured, 32 rows), so this border is the only
 *     geometric difference between the active tab and its siblings.
 *   `.thumbnail-slider .swiper-slide-thumb-active .thumb-image` — the gallery thumbnail's **1px**
 *     border, which marks WHICH image is showing. **1.4.11 sets no minimum thickness**, so 1px is
 *     in scope exactly as 2px is.
 *
 * WHAT axe DOES AND DOES NOT SEE. `color-contrast` reads a text node against its background. It has
 * no opinion about a border, so the three axe sweeps of this page — stylique, then
 * techzonix/greentic, then the 232-load five-store run that measured **0** nodes — were blind to
 * both of these by construction.
 *
 * THE ARITHMETIC IS A SECOND, INDEPENDENT COPY AND THAT IS DELIBERATE. `FinanceMoneyFigureContrastTest`,
 * `GridCardIconContrastTest`, `ConfirmDialogButtonContrastTest`, `HeaderContrastTokensTest` and the
 * tab-strip ink test each carry their own; sharing one helper would make a single arithmetic bug
 * agree with itself across every contrast claim in the repository. The browser instrument
 * (`verify-non-text-contrast.cjs`) is the third, and the three agreeing to the second decimal is
 * the evidence — not one of them being authoritative.
 *
 * THE SURFACES ARE THE MEASURED ONES, not nominated: `#ffffff` and `#262b33` are the backdrops the
 * browser reported behind BOTH indicators on all 32 rows, and `#262b33` is `--ss-surface`'s dark
 * value in `public/css/store-syria-ds.css`.
 */
class StorefrontBrandBorderNonTextContrastTest extends TestCase
{
    /** The themes a store can render. */
    private const THEMES = ['stylique', 'greentic', 'techzonix'];

    /** The browser instrument whose indicator list this file must mirror. */
    private const INSTRUMENT = 'docs/development/phase-3/tools/verify-non-text-contrast.cjs';

    /** selector => the name the browser instrument gives it. */
    private const INDICATORS = [
        '.tab-button.active' => 'tab-strip',
        '.thumbnail-slider .swiper-slide-thumb-active .thumb-image' => 'gallery-thumb',
    ];

    /** The backdrops measured behind both indicators, per appearance. */
    private const SURFACE = ['light' => '#ffffff', 'dark' => '#262b33'];

    /** WCAG 2.1 SC 1.4.11. Not 4.5:1 — these are not text. */
    private const FLOOR = 3.0;

    /** @return array<string,array{0:string,1:string}> */
    public static function themeIndicators(): array
    {
        $out = [];

        foreach (self::THEMES as $theme) {
            foreach (self::INDICATORS as $selector => $name) {
                $out["{$theme} {$name}"] = [$theme, $selector];
            }
        }

        return $out;
    }

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function read(string $relative): string
    {
        $path = self::root() . '/' . $relative;

        $this->assertFileExists($path, "premise: {$relative} is not on disk.");

        return (string) file_get_contents($path);
    }

    private static function withoutComments(string $css): string
    {
        return (string) preg_replace('~/\*.*?\*/~s', '', $css);
    }

    /**
     * THE MEASUREMENT. Each theme x each indicator x both appearances, computed from the theme's
     * own shipped tokens, so a palette edit that leaves the pointer intact still fails.
     */
    #[Test]
    #[DataProvider('themeIndicators')]
    public function test_the_indicators_border_clears_the_non_text_floor(string $theme, string $selector): void
    {
        $css = self::withoutComments($this->read("themes/{$theme}/assets/css/main-style.css"));

        $declared = $this->borderColourOf($css, $selector);

        $this->assertNotNull($declared, sprintf(
            'premise: %s declares no `border-color` on `%s`, so that state has no coloured border '
            . 'at all and this case is about nothing. A selector that matches nothing is how a '
            . 'non-text-contrast sweep reports a clean page it never looked at. The rule existed '
            . 'in all three themes when this was written.',
            $theme,
            $selector
        ));

        $failures = [];

        foreach (self::SURFACE as $appearance => $surface) {
            $tokens = $this->tokensFor($css, $appearance);
            $colour = $this->resolve((string) $declared, $tokens);

            $this->assertNotNull($colour, sprintf(
                'premise: %s/%s — `%s` could not be resolved to a colour from the tokens this '
                . 'stylesheet declares. An unresolvable value is not a pass; it means this test '
                . 'cannot see what the browser paints and must be taught the new spelling.',
                $theme,
                $appearance,
                (string) $declared
            ));

            $ratio = self::ratio((array) $colour, (array) self::parse($surface));

            if ($ratio < self::FLOOR) {
                $failures[] = sprintf('%s/%s %s: %s on %s = %.2f:1',
                    $theme, $appearance, $selector, self::hex((array) $colour), $surface, $ratio);
            }
        }

        $this->assertSame([], $failures, sprintf(
            "a brand-coloured state indicator fails WCAG 1.4.11 non-text contrast (%.1f:1):\n  %s\n\n"
            . "axe's `color-contrast` rule does NOT measure this — it measures text — so a clean "
            . "axe run says nothing about it. Point the `border-color` at "
            . "`var(--brand-ink-on-surface, var(--primary-color))`, the token every theme already "
            . "declares with a light AND a dark arm and which the tab strip's ink and border both "
            . "read. Measured from the shipped tokens, every arm then clears 3:1 with margin "
            . "(4.99-5.58:1). Do NOT satisfy this by changing a theme's `--primary-color`: that is "
            . "the FILL colour, it is `J52`, it is the owner's, and the fill is not what failed.",
            self::FLOOR,
            implode("\n  ", $failures)
        ));
    }

    /**
     * EVERY INDICATOR READS THE DEEPENED TOKEN, AND THIS CASE EXISTS BECAUSE THE MUTATION BATTERY
     * PROVED THE ARITHMETIC ABOVE CANNOT COVER FOUR OF THE SIX CHANGES.
     *
     * Only stylique was below 3:1. techzonix measured 3.14:1 and greentic 3.08:1 on the dark card,
     * so reverting either of them to the raw brand colour leaves the ratio ABOVE the floor and the
     * case above passes: run as four separate mutations, all four **SURVIVED**. Those two themes
     * were changed as HARDENING -- margins of 0.14 and 0.08 behind a property no axe rule measures
     * -- and a hardening change with nothing asserting it is a change that silently comes back.
     *
     * So the floor is not the only property. The repair's SHAPE is also a property: one component
     * indicating one state reads one colour, and that colour is the token every theme already
     * declares with a light and a dark arm. Asserting it closes the four survivors and keeps the
     * repair inside what took no brand decision -- the arithmetic alone would accept a border
     * pointed at any other colour that happens to clear 3:1.
     */
    #[Test]
    #[DataProvider('themeIndicators')]
    public function test_every_indicator_reads_the_deepened_brand_token(string $theme, string $selector): void
    {
        $css = self::withoutComments($this->read("themes/{$theme}/assets/css/main-style.css"));

        $declared = $this->borderColourOf($css, $selector);

        $this->assertNotNull($declared,
            "premise: {$theme} declares no `border-color` on `{$selector}`.");

        $this->assertStringContainsString('--brand-ink-on-surface', (string) $declared, sprintf(
            "%s's `%s` border reads `%s` rather than the deepened token.\n\n"
            . 'Both non-text indicators on this page read '
            . '`var(--brand-ink-on-surface, var(--primary-color))`, which is also what the tab '
            . "strip's INK reads -- so the underline and the label are one colour and the "
            . 'thumbnail matches them. `--primary-color` is the FILL colour: it measures 2.64:1 on '
            . 'white in stylique (a 1.4.11 failure), 3.14:1 and 3.08:1 on the dark card in '
            . 'techzonix and greentic (passes, by 0.14 and 0.08). Those two margins are why this '
            . 'case exists at all: the 3:1 arithmetic cannot see a revert that stays above the '
            . 'floor, and four such mutations survived until this was written.',
            $theme,
            $selector,
            (string) $declared
        ));
    }

    /**
     * AND THE BROWSER INSTRUMENT MUST MEASURE THE SAME SET, in both directions.
     *
     * A selector added here and not there is a source claim no browser checks; a selector added
     * there and not here is a browser figure with no regression guard. Either way the two
     * instruments stop being about the same thing, which is precisely how the second indicator came
     * to be written down as "not measured" in the first place.
     */
    #[Test]
    public function test_the_browser_instrument_measures_the_same_indicator_set(): void
    {
        $tool = $this->read(self::INSTRUMENT);

        $at = strpos($tool, 'const INDICATORS');
        $this->assertNotFalse($at, 'premise: ' . self::INSTRUMENT . ' declares no INDICATORS list.');

        $block = substr($tool, $at, (int) strpos($tool, '];', $at) - $at);

        foreach (self::INDICATORS as $selector => $name) {
            $this->assertStringContainsString("'{$selector}'", $block, sprintf(
                'The browser instrument does not measure `%s`, which this file asserts from source. '
                . 'A source claim no browser checks is how the `!important` question on this very '
                . 'component became a declared mutation survivor.',
                $selector
            ));
            $this->assertStringContainsString("'{$name}'", $block,
                "The instrument does not name the `{$name}` indicator.");
        }

        /* THE OTHER DIRECTION. Every `active:` selector the instrument measures must be one this
           file computes, so a browser-only indicator cannot drift in unguarded. */
        /* `(?<!in)` IS LOAD-BEARING: the list also carries an `inactive:` selector per indicator,
           and `active:` matches the tail of that word. Without it this case read
           `.tab-button:not(.active)` as an indicator this file fails to compute and failed on a
           correct list -- a false positive that looks exactly like the drift it is written to
           catch. Caught on the first run; recorded rather than silently corrected. */
        preg_match_all("/(?<!in)active:\s*'([^']+)'/", $block, $m);

        $this->assertNotEmpty($m[1], 'premise: no `active:` selectors were read out of the list.');

        foreach ($m[1] as $selector) {
            $this->assertArrayHasKey($selector, self::INDICATORS, sprintf(
                'The browser instrument measures `%s` and this file does not, so that figure has '
                . 'no source-level regression guard.',
                $selector
            ));
        }
    }

    /**
     * The `border-color` declaration on one selector's rule, or null when it carries none.
     *
     * DELIBERATELY `border-color`: all three themes spell it that way for both indicators, the
     * markup supplies the width and the side, and matching a spelling no theme uses would make this
     * read null and the premise above fire — which is the correct failure, not a silent pass.
     */
    private function borderColourOf(string $css, string $selector): ?string
    {
        $pattern = '/(?<![\w.-])' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/';

        if (preg_match($pattern, $css, $rule) !== 1) {
            return null;
        }

        if (preg_match('/(?<![\w-])border-color\s*:\s*([^;}]+)/i', $rule[1], $decl) !== 1) {
            return null;
        }

        return trim(str_ireplace('!important', '', $decl[1]));
    }

    /* ================================================================================= plumbing */

    private function tokensFor(string $css, string $appearance): array
    {
        $base = [];

        /* The LAST base declaration wins, as the cascade does, and declarations inside the dark
           blocks are excluded by removing those blocks first rather than by position. */
        $light = $this->withoutDarkBlocks($css);

        if (preg_match_all('/(--[a-z0-9-]+)\s*:\s*([^;{}]+);/i', $light, $all, PREG_SET_ORDER)) {
            foreach ($all as $m) {
                $base[$m[1]] = trim($m[2]);
            }
        }

        if ($appearance === 'light') {
            return $base;
        }

        $dark = $this->blockFor($css, '[data-ss-theme="dark"]') ?? '';

        if (preg_match_all('/(--[a-z0-9-]+)\s*:\s*([^;{}]+);/i', $dark, $all, PREG_SET_ORDER)) {
            foreach ($all as $m) {
                $base[$m[1]] = trim($m[2]);
            }
        }

        return $base;
    }

    /** The body of the first `<selector> { … }` rule, non-nested. */
    private function blockFor(string $css, string $selector): ?string
    {
        $pattern = '/' . preg_quote($selector, '/') . '\s*\{([^{}]*)\}/';

        return preg_match($pattern, $css, $m) === 1 ? $m[1] : null;
    }

    /** The body of `@media (prefers-color-scheme: dark) { [data-ss-theme="auto"] { … } }`. */
    private function autoDarkBlock(string $css): ?string
    {
        if (preg_match('/@media\s*\(\s*prefers-color-scheme\s*:\s*dark\s*\)\s*\{(.+)/is', $css, $m) !== 1) {
            return null;
        }

        return $this->blockFor($m[1], '[data-ss-theme="auto"]');
    }

    /** Everything outside the two dark blocks, so a base lookup cannot read a dark value. */
    private function withoutDarkBlocks(string $css): string
    {
        $out = (string) preg_replace('/\[data-ss-theme="dark"\]\s*\{[^{}]*\}/', '', $css);

        return (string) preg_replace(
            '/@media\s*\(\s*prefers-color-scheme\s*:\s*dark\s*\)\s*\{(?:[^{}]|\{[^{}]*\})*\}/is',
            '',
            $out
        );
    }

    private function tokenIn(string $block, string $name): ?string
    {
        $pattern = '/' . preg_quote($name, '/') . '\s*:\s*([^;{}]+);/i';

        return preg_match($pattern, $block, $m) === 1 ? trim($m[1]) : null;
    }

    /**
     * Resolve a CSS colour value, following `var(--x, fallback)` through the token map.
     *
     * @param  array<string,string>  $tokens
     * @return array{0:int,1:int,2:int}|null
     */
    private function resolve(string $value, array $tokens, int $depth = 0): ?array
    {
        $value = trim($value);

        if ($depth > 8) {
            return null;
        }

        if (preg_match('/^var\(\s*(--[a-z0-9-]+)\s*(?:,\s*(.+))?\)$/is', $value, $m) === 1) {
            $name = $m[1];
            $fallback = $m[2] ?? null;

            if (isset($tokens[$name])) {
                $resolved = $this->resolve($tokens[$name], $tokens, $depth + 1);

                if ($resolved !== null) {
                    return $resolved;
                }
            }

            return $fallback === null ? null : $this->resolve($fallback, $tokens, $depth + 1);
        }

        return self::parse($value);
    }

    /** @return array{0:int,1:int,2:int}|null */
    private static function parse(string $value): ?array
    {
        $value = trim($value);

        if (preg_match('/^#([0-9a-f]{6})$/i', $value, $m) === 1) {
            return [
                (int) hexdec(substr($m[1], 0, 2)),
                (int) hexdec(substr($m[1], 2, 2)),
                (int) hexdec(substr($m[1], 4, 2)),
            ];
        }

        if (preg_match('/^#([0-9a-f]{3})$/i', $value, $m) === 1) {
            $d = $m[1];

            return [
                (int) hexdec($d[0] . $d[0]),
                (int) hexdec($d[1] . $d[1]),
                (int) hexdec($d[2] . $d[2]),
            ];
        }

        if (preg_match('/^rgba?\(\s*([\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)/i', $value, $m) === 1) {
            return [(int) round((float) $m[1]), (int) round((float) $m[2]), (int) round((float) $m[3])];
        }

        if (preg_match('/^hsla?\(\s*([\d.]+)(?:deg)?[\s,]+([\d.]+)%[\s,]+([\d.]+)%/i', $value, $m) === 1) {
            return self::fromHsl((float) $m[1], (float) $m[2], (float) $m[3]);
        }

        return null;
    }

    /** @return array{0:int,1:int,2:int} */
    private static function fromHsl(float $h, float $s, float $l): array
    {
        $s /= 100;
        $l /= 100;
        $a = $s * min($l, 1 - $l);

        $channel = static function (int $n) use ($h, $l, $a): int {
            $k = fmod($n + $h / 30, 12);

            return (int) round(255 * ($l - $a * max(-1, min(min($k - 3, 9 - $k), 1))));
        };

        return [$channel(0), $channel(8), $channel(4)];
    }

    /** @param array{0:int,1:int,2:int} $rgb */
    private static function hex(array $rgb): string
    {
        return sprintf('#%02x%02x%02x', $rgb[0], $rgb[1], $rgb[2]);
    }

    /**
     * WCAG 2.x relative luminance. The sRGB transfer function, not a shortcut: the gamma segment
     * is `((x + 0.055) / 1.055) ^ 2.4` and the linear segment below 0.03928 is `x / 12.92`.
     *
     * @param  array{0:int,1:int,2:int}  $rgb
     */
    private static function luminance(array $rgb): float
    {
        $linear = array_map(static function (int $v): float {
            $x = $v / 255;

            return $x <= 0.03928 ? $x / 12.92 : pow(($x + 0.055) / 1.055, 2.4);
        }, $rgb);

        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    }

    /**
     * @param  array{0:int,1:int,2:int}  $a
     * @param  array{0:int,1:int,2:int}  $b
     */
    private static function ratio(array $a, array $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }
}
