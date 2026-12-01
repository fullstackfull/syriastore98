<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P03-A-03` — THE PRODUCT-DETAIL TAB STRIP PAINTS THE RAW BRAND COLOUR, ON ALL THREE THEMES,
 * AND EACH THEME FAILS AA IN A DIFFERENT APPEARANCE.
 * =================================================================================================
 *
 * MEASURED 2026-12-01 by `docs/development/phase-3/tools/verify-a11y-matrix.cjs` in real Chromium,
 * axe-core 4.10.2, `APP_DEBUG=false`, over the two fixture stores that render `techzonix` and
 * `greentic` — the two themes NO Phase 03 axe run had ever reached, because the published sweep
 * covered `damascus-textiles` (stylique) and `aleppo-soap` (stylique-2) only:
 *
 *     color-contrast  techzonix /product/{slug}  #9952e0 on #262b33  3.14:1   DARK states only
 *     color-contrast  greentic  /product/{slug}  #39843c on #262b33  3.07:1   DARK states only
 *
 * and the committed stylique run reports the same component the other way round:
 *
 *     color-contrast  stylique  /product/{slug}  #f8796c on #ffffff  2.64:1   LIGHT states only
 *
 * SO THE OPEN FINDING WAS NEVER "STYLIQUE'S BRAND COLOUR IN LIGHT MODE". It is one component,
 * `button.tab-button.active`, failing on every theme — in LIGHT where the brand is too light for
 * white, and in DARK where it is too dark for the dark card. `J52` put 8 nodes on one theme to the
 * owner as a brand decision; the real figure is 24 across three themes and two opposite
 * directions, which is the same overclaim shape as M2's *"0 axe violations over 160 loads"* one
 * level out: a figure true of the stores somebody happened to seed.
 *
 * AND THE REMEDY NEEDED NO NEW DECISION, WHICH IS WHY THIS IS A DEFECT FIX AND NOT A REPAINT.
 * Every theme ALREADY declares `--brand-ink-on-surface` — the brand colour deepened for LIGHT text
 * use and lightened for DARK — with both appearance arms, and the shared layer already reads it for
 * `.text-primary`, `.btn-outline` and `.border-[var(--primary-color)]`. stylique even applies the
 * token at source, ten lines above the defect:
 *
 *     .collection-sec ul li .tab-btn.active { color: var(--brand-ink-on-surface, …); }   M2-E, fixed
 *     .tab-button.active                    { color: var(--primary-color) !important; }  NOT fixed
 *
 * `.tab-btn` is the HOME page's collection tabs; `.tab-button` is the PRODUCT page's tab strip.
 * Two components, nearly the same class name, ten lines apart in one file — and only the one on a
 * scanned route was ever fixed. That is the whole mechanism of this defect.
 *
 * WHY THIS TEST COMPUTES RATHER THAN MATCHES. {@see BrandTextOnDarkContrastTest} is the precedent:
 * a string assertion that a rule names a token says nothing about whether the colour clears AA, and
 * the next palette edit would pass it while reintroducing the failure. This file PARSES each
 * theme's tokens out of its shipped stylesheet, resolves the `var()` chain the tab strip really
 * declares in each appearance, and runs the WCAG arithmetic. Change a hue, a lightness, the surface
 * or the declaration and it recomputes and fails.
 *
 * THE SURFACES ARE THE MEASURED ONES, not nominated: `#ffffff` and `#262b33` are the backgrounds
 * axe reported for these very nodes, and `#262b33` is `--ss-surface`'s dark value in
 * `public/css/store-syria-ds.css`.
 *
 * NOT IN SCOPE, AND NAMED SO IT IS NOT READ AS COVERED: the active tab's 2px `border-color` still
 * carries the raw brand colour. That is WCAG 1.4.11 non-text contrast at a 3:1 floor, axe's
 * `color-contrast` rule does not measure it, and nothing here has measured it either.
 */
class StorefrontProductTabStripInkTest extends TestCase
{
    /** The themes that ship a `views/main_file.blade.php`, i.e. the ones a store can render. */
    private const THEMES = ['stylique', 'greentic', 'techzonix'];

    /**
     * The view that owns the tab strip. One file, shared by all three themes — no theme's own
     * `views/front_end/` holds a `theme_common_table.blade.php`, so there is exactly one copy of
     * this markup and the per-theme difference is entirely in the stylesheet. (Unlike
     * `front_end/layouts/app.blade.php`, which exists FOUR times and has to be edited four times.)
     */
    private const VIEW = 'resources/views/front_end/theme_common_table.blade.php';

    /**
     * The surfaces axe measured these nodes against. LIGHT is the card's white; DARK is
     * `--ss-surface` in `public/css/store-syria-ds.css`.
     */
    private const SURFACE = ['light' => '#ffffff', 'dark' => '#262b33'];

    /** WCAG 2.0 AA, 1.4.3, normal-size text. The tab labels are `font-semibold` at 14–16px. */
    private const FLOOR = 4.5;

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function read(string $relative): string
    {
        $path = self::root() . '/' . $relative;
        $this->assertFileExists($path, "premise: {$relative} is missing, so nothing was measured.");

        return (string) file_get_contents($path);
    }

    /**
     * CSS with its comments removed, for the reason every census in this repository strips them:
     * this file's own docblock quotes `color: var(--primary-color)`, and a census that reads
     * comments can be satisfied — or broken — by prose about the thing it measures.
     */
    private static function withoutComments(string $css): string
    {
        return (string) preg_replace('{/\*.*?\*/}s', '', $css);
    }

    /** @return array<int,array{0:string}> */
    public static function themes(): array
    {
        return array_map(static fn (string $t) => [$t], self::THEMES);
    }

    /* ======================================================= premises, so nothing passes vacuously */

    /**
     * THE MARKUP STILL CARRIES THE CLASS THE STYLESHEET PAINTS. If the view is rewritten to use a
     * different class, every assertion below would keep passing against a rule that paints
     * nothing — which is precisely how `.tab-btn` and `.tab-button` came to be confused.
     */
    #[Test]
    public function test_the_product_tab_strip_markup_still_carries_tab_button_and_active(): void
    {
        $view = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $this->read(self::VIEW));

        $this->assertGreaterThanOrEqual(3, preg_match_all('/class="[^"]*\btab-button\b/', $view), sprintf(
            'premise: %s no longer writes `tab-button` on at least three controls. axe measured '
            . 'FOUR tabs (Description, Specification, Question & Answer, Variant Information). If '
            . 'the class changed, re-point the rules in all three themes and this test with it.',
            self::VIEW
        ));

        $this->assertMatchesRegularExpression('/class="[^"]*\bactive\b/', $view, sprintf(
            'premise: %s no longer marks a tab `active`, so `.tab-button.active` paints nothing '
            . 'and every ratio below is computed against a rule the browser never applies.',
            self::VIEW
        ));
    }

    /**
     * EVERY THEME DECLARES BOTH APPEARANCE ARMS OF THE INK TOKEN, AND THE `auto` ARM IS NOT
     * OPTIONAL. `auto` is the DEFAULT state, so a token written only for `[data-ss-theme="dark"]`
     * misses every shopper who has never touched the control — the mistake stylique's page
     * background made first, and the reason the axe run reports `auto/os-dk` as its own state.
     */
    #[Test]
    #[DataProvider('themes')]
    public function test_each_theme_declares_the_ink_token_in_both_dark_arms(string $theme): void
    {
        $css = self::withoutComments($this->read("themes/{$theme}/assets/css/main-style.css"));

        $explicit = $this->blockFor($css, '[data-ss-theme="dark"]');
        $auto = $this->autoDarkBlock($css);

        foreach (['[data-ss-theme="dark"]' => $explicit, 'the prefers-color-scheme auto arm' => $auto] as $where => $block) {
            $this->assertNotNull($block, sprintf(
                '%s declares no %s block, so a shopper in that state gets the LIGHT ink value on a '
                . 'dark card.',
                $theme,
                $where
            ));
            $this->assertNotNull($this->tokenIn($block ?? '', '--brand-ink-on-surface'), sprintf(
                '%s does not set --brand-ink-on-surface inside %s.',
                $theme,
                $where
            ));
        }
    }

    /* ============================================================== the finding, as arithmetic */

    /**
     * THE ASSERTION THIS FILE EXISTS FOR. For each theme, in each appearance, resolve what
     * `.tab-button.active` really paints and measure it against the surface axe measured it on.
     *
     * Red before the fix on all three themes: stylique 2.64:1 in light, techzonix 3.14:1 and
     * greentic 3.07:1 in dark.
     */
    #[Test]
    #[DataProvider('themes')]
    public function test_the_active_product_tab_clears_aa_in_both_appearances(string $theme): void
    {
        $css = self::withoutComments($this->read("themes/{$theme}/assets/css/main-style.css"));

        $declared = $this->activeTabColour($css);
        $this->assertNotNull($declared, sprintf(
            'premise: %s declares no `color` on `.tab-button.active`, so the tab strip inherits '
            . 'the view\'s `text-gray-500` utility in every state and this measurement is about '
            . 'nothing. The rule existed when this was written.',
            $theme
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
                $failures[] = sprintf(
                    '%s/%s: %s on %s = %.2f:1',
                    $theme,
                    $appearance,
                    self::hex((array) $colour),
                    $surface,
                    $ratio
                );
            }
        }

        $this->assertSame([], $failures, sprintf(
            "the active product-detail tab fails WCAG AA (%.1f:1) for normal text:\n  %s\n\n"
            . "Every theme already declares `--brand-ink-on-surface` with a light AND a dark arm, "
            . "and the shared layer already reads it for `.text-primary`, `.btn-outline` and "
            . "`.border-[var(--primary-color)]`. Point `.tab-button.active`'s `color` at that "
            . "token — `var(--brand-ink-on-surface, var(--primary-color))` — rather than at "
            . "`--primary-color`, which is the FILL colour and is not required to work as text. "
            . "Do NOT satisfy this by changing a theme's brand colour: that is `J52`, it is the "
            . "owner's, and the fill is not what failed.",
            self::FLOOR,
            implode("\n  ", $failures)
        ));
    }

    /* ================================================================================= plumbing */

    /** The `color` declaration on `.tab-button.active`, or null when the rule carries none. */
    private function activeTabColour(string $css): ?string
    {
        if (preg_match('/(?<![\w.-])\.tab-button\.active\s*\{([^}]*)\}/', $css, $rule) !== 1) {
            return null;
        }

        if (preg_match('/(?<![\w-])color\s*:\s*([^;]+)/i', $rule[1], $decl) !== 1) {
            return null;
        }

        return trim(str_ireplace('!important', '', $decl[1]));
    }

    /**
     * The custom properties in force for one appearance: the stylesheet's base declarations, then
     * the dark block layered over them. `dark` and the `auto` media arm declare the same values —
     * {@see test_each_theme_declares_the_ink_token_in_both_dark_arms()} is what holds that true —
     * so one dark resolution covers all four of the axe run's dark states.
     *
     * @return array<string,string>
     */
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
