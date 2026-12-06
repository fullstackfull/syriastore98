<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * P2.5-C-03 — THE PRIMARY ACTION CHANGES HUE WITH THE THEME, AND THAT IS NOW A MEASURED
 * DISPOSITION RATHER THAN AN OPEN QUESTION.
 *
 * The requirement is D-41, "preserve ... dark-mode contrast". The open item recorded against it
 * (`ACCOUNT-HANDOFF.md` §3 item 35, carried into the traceability ledger) was that `--ss-brand`
 * resolves to a BLUE in light and to a CYAN in dark, so the primary action is not one colour, and
 * that the existing brand-token ratchet cannot catch the shift because it asks only whether each
 * token lands inside the logo's hue band — which both ends do.
 *
 * WHAT WAS MEASURED, 2026-12-06, and why the stylesheet is UNCHANGED by the slice that measured it.
 * The alternative the item asks about — one hue for the primary action in both themes — was costed
 * arithmetically against this sheet's own dark surfaces, not argued:
 *
 *   Pinning the light brand `#335da8` (`--ss-blue-600`, the logo's own blue) into dark gives a fill
 *   that cannot be told from the surface it sits on:
 *
 *     --ss-bg            #1b1f25   2.58:1
 *     --ss-surface       #262b33   2.22:1
 *     --ss-surface-sunken #1f232a  2.46:1
 *     --ss-surface-hover #2d323b   2.01:1
 *     host dark page     #292a33   2.22:1
 *
 *   Every one of the five is under WCAG 2.1 1.4.11's 3:1 for the boundary of a UI component, so
 *   the literal single-hex reading of "one brand hue" is refused by measurement.
 *
 *   The same-hue alternative is a LIGHTER STEP of the same ramp, and the ramp was walked whole
 *   rather than sampled. Qualifying means both thresholds at once: >= 3:1 against all five dark
 *   surfaces AND a label ink (white, or the dark `--ss-on-brand`) at >= 4.5:1.
 *
 *     blue-500  #4f77c0   fill 2.90   best ink 4.44   fails BOTH, narrowly and on both axes
 *     blue-400  #809ac9   fill 4.53   best ink 5.83   qualifies — two steps lighter than the logo's
 *     blue-300  #aebcd6   fill 6.72   best ink 8.65   qualifies — three steps lighter
 *     (50..200 qualify too, and are tints of the brand rather than the brand)
 *
 *   So a same-hue dark primary IS reachable — "arithmetically impossible" would be too strong and
 *   is not claimed here — but only by going at least two steps lighter than the logo's own blue,
 *   which is a TINT: white can no longer sit on it (2.84:1 on blue-400), so it needs the same dark
 *   ink the cyan needs, and a merchant does not then see "the same blue" either. It is also worse
 *   on both axes than what is in the sheet:
 *
 *     cyan-500  #2ac3e5   fill 6.15   ink #04222a 7.92
 *     blue-400  #809ac9   fill 4.53   ink #04222a 5.83
 *
 * THE DISPOSITION TAKEN: accept the theme-dependent primary hue, because the pair is the mark's
 * own two hues rather than a drift. The logo's blue is at 218.5 degrees and its cyan at 190.7; the
 * dark brand `--ss-cyan-500` sits at 190.9, i.e. **within 0.2 degrees of the logo's own cyan**. The
 * light end is the gradient's first stop EXACTLY. So the primary action is the blue anchor of the
 * brand mark on a light page and the cyan anchor on a dark one, each at the lightness its own
 * ground requires. Nothing in the sheet moved.
 *
 * WHAT THIS TEST ADDS, WHICH IS THE GAP THE LEDGER NAMED. The hue-band ratchet admits any cyan.
 * This one pins the PAIR to the gradient's two stops and re-derives the arithmetic above on every
 * run, so (a) an arbitrary third hue cannot arrive as "the dark brand", and (b) if the dark
 * surfaces are ever lightened enough for the single-hue option to clear 3:1, the refusal case goes
 * red and says so instead of the prose quietly going stale. The decision is recorded in
 * `docs/development/phase-2.5/PHASE-2.5-C-03-BRAND-HUE-DISPOSITION-2026-12-06.md`; no requirement
 * row's status was promoted by it.
 *
 * NOT CLAIMED: that anyone has looked at the two themes side by side and accepted the pair
 * aesthetically. That is human visual acceptance, it is outstanding across this phase, and no
 * capture was taken here.
 */
class BrandHuePairAcrossThemesTest extends TestCase
{
    private const SHEET = 'public/css/store-syria-ds.css';

    /** The five grounds a primary fill can sit on in dark. The first four are the sheet's own
     *  tokens and are resolved, not quoted; the fifth is the vendored host chrome's page colour,
     *  which the sheet itself records (and which `MerchantFocusIndicatorContrastTest` measures the
     *  focus ring against), so it is pinned as a literal the sheet must still name. */
    private const DARK_TOKEN_SURFACES = ['--ss-bg', '--ss-surface', '--ss-surface-sunken', '--ss-surface-hover'];
    private const HOST_DARK_PAGE = '#292a33';

    #[Test]
    public function test_premise_the_brand_token_really_is_a_different_hue_in_each_theme(): void
    {
        $themes = $this->themes($this->parsed());

        $light = $this->resolve($themes['light'], 'var(--ss-brand)');
        $dark  = $this->resolve($themes['dark'], 'var(--ss-brand)');

        $this->assertSame('#335da8', $light, '`--ss-brand` no longer resolves to the logo blue in light.');
        $this->assertSame('#2ac3e5', $dark, '`--ss-brand` no longer resolves to the dark cyan.');

        $separation = abs($this->hue($light) - $this->hue($dark));

        $this->assertGreaterThan(
            20.0,
            $separation,
            'The two themes\' brand hues are now within 20 degrees of each other, so the open item '
            . 'P2.5-C-03 was recorded against (a primary action that changes hue with the theme) no '
            . 'longer describes the sheet. Re-read the disposition before trusting the arithmetic '
            . 'in this file: it costed an alternative to a shift that is apparently gone.'
        );

        $this->assertEqualsWithDelta(27.6, $separation, 0.2, 'The measured hue separation moved.');
    }

    #[Test]
    public function test_each_theme_s_brand_is_one_of_the_logo_s_own_two_anchors(): void
    {
        $css    = $this->parsed();
        $themes = $this->themes($css);

        [$stopOne, $stopTwo] = $this->gradientStops($themes['light']);

        $this->assertSame(
            $stopOne,
            $this->resolve($themes['light'], 'var(--ss-brand)'),
            'The light brand is no longer the first stop of `--ss-brand-gradient`, which is the '
            . 'logo\'s own blue. P2.5-C-03 was disposed of on the ground that each theme\'s primary '
            . 'is one of the mark\'s two anchors; that ground has moved.'
        );

        $dark = $this->resolve($themes['dark'], 'var(--ss-brand)');

        $this->assertEqualsWithDelta(
            $this->hue($stopTwo),
            $this->hue($dark),
            1.0,
            'The dark brand is no longer the hue of the gradient\'s second stop (the logo\'s own '
            . 'cyan). THIS IS THE ASSERTION THE LEDGER SAID WAS MISSING: the brand-token ratchet '
            . 'admits any colour inside the logo\'s hue BAND, so a third hue could arrive as the '
            . 'dark primary without it noticing. The disposition rests on the dark brand being the '
            . 'mark\'s cyan anchor at a lightness the dark page requires -- not on it being cyan-ish.'
        );

        /* And it has to be a step of that anchor's own ramp, not a one-off hex beside it. */
        $primitives = $this->declarations($this->block($css, ':root {'));
        $cyanSteps  = [];
        foreach ($primitives as $name => $value) {
            if (preg_match('/^--ss-cyan-\d+$/', $name)) {
                $cyanSteps[$name] = strtolower(trim($value));
            }
        }

        $this->assertContains($dark, $cyanSteps,
            'The dark brand is not a declared `--ss-cyan-*` step any more.');
    }

    #[Test]
    public function test_pinning_one_hue_across_both_themes_is_refused_by_the_dark_surfaces(): void
    {
        $themes = $this->themes($this->parsed());

        $light     = $this->resolve($themes['light'], 'var(--ss-brand)');
        $measured  = [];

        foreach ($this->darkSurfaces($themes) as $label => $ground) {
            $measured[$label] = round($this->ratio($light, $ground), 2);
        }

        foreach ($measured as $label => $ratio) {
            $this->assertLessThan(
                3.0,
                $ratio,
                sprintf(
                    'The light brand %s now clears 3:1 against %s (%.2f:1), so the single-hue '
                    . 'option P2.5-C-03 asks about is no longer refused there. The dark surfaces '
                    . 'have been lightened since 2026-12-06 and THE DISPOSITION MUST BE RE-TAKEN '
                    . 'rather than inherited: pinning the primary to one hue may now be available.',
                    $light,
                    $label,
                    $ratio
                )
            );
        }

        $this->assertSame(
            ['--ss-bg' => 2.58, '--ss-surface' => 2.22, '--ss-surface-sunken' => 2.46,
             '--ss-surface-hover' => 2.01, 'host dark page' => 2.22],
            $measured,
            'The figures quoted in this file\'s header for the pinned-hue option have moved.'
        );
    }

    #[Test]
    public function test_the_same_hue_alternative_only_qualifies_as_a_tint_two_steps_lighter(): void
    {
        $css    = $this->parsed();
        $themes = $this->themes($css);
        $ink    = $this->resolve($themes['dark'], 'var(--ss-on-brand)');

        $this->assertSame('#04222a', $ink, 'The dark ink on the brand fill moved.');

        $qualifying = [];
        $primitives = $this->declarations($this->block($css, ':root {'));

        foreach ($primitives as $name => $value) {
            if (! preg_match('/^--ss-blue-(\d+)$/', $name)) {
                continue;
            }

            $fill    = strtolower(trim($value));
            $minFill = min(array_map(fn (string $g): float => $this->ratio($fill, $g), array_values($this->darkSurfaces($themes))));
            $bestInk = max($this->ratio($fill, '#ffffff'), $this->ratio($fill, $ink));

            if ($minFill >= 3.0 && $bestInk >= 4.5) {
                $qualifying[] = $name;
            }
        }

        $this->assertSame(
            ['--ss-blue-50', '--ss-blue-100', '--ss-blue-200', '--ss-blue-300', '--ss-blue-400'],
            $qualifying,
            'The set of blue steps that could serve as a SAME-HUE dark primary has changed. The '
            . 'disposition for P2.5-C-03 turns on this set containing no step at or darker than '
            . 'blue-500 -- i.e. on the same-hue option being a TINT of the brand rather than the '
            . 'brand. If a darker step now qualifies, one hue in both themes may be reachable '
            . 'without a tint and the decision should be re-taken.'
        );

        /* The closest qualifying step to the logo's own blue, costed against what is in the sheet.
           Both axes are worse, which is the second leg of the disposition. */
        $tint = $this->resolve($themes['light'], 'var(--ss-blue-400)');
        $dark = $this->resolve($themes['dark'], 'var(--ss-brand)');

        $surfaces = array_values($this->darkSurfaces($themes));

        $tintFill = min(array_map(fn (string $g): float => $this->ratio($tint, $g), $surfaces));
        $cyanFill = min(array_map(fn (string $g): float => $this->ratio($dark, $g), $surfaces));

        $this->assertEqualsWithDelta(4.53, $tintFill, 0.01, 'blue-400\'s worst dark ground moved.');
        $this->assertEqualsWithDelta(6.15, $cyanFill, 0.01, 'The dark brand\'s worst ground moved.');
        $this->assertEqualsWithDelta(5.83, $this->ratio($tint, $ink), 0.01, 'blue-400\'s ink ratio moved.');
        $this->assertEqualsWithDelta(7.92, $this->ratio($dark, $ink), 0.01, 'The dark brand\'s ink ratio moved.');

        $this->assertGreaterThan($tintFill, $cyanFill,
            'The same-hue tint now has MORE boundary margin than the cyan in use, so the second leg '
            . 'of the P2.5-C-03 disposition no longer holds.');

        /* White is what a merchant's eye reads as "the primary button" in light; it cannot follow
           the brand into a tint, which is why the tint is not the same button either. */
        $this->assertLessThan(4.5, $this->ratio($tint, '#ffffff'),
            'White ink now clears AA on blue-400, so the tint could carry the light theme\'s own '
            . 'label and the disposition\'s "it is not the same button either" leg has moved.');
    }

    #[Test]
    public function test_the_dark_brand_in_use_clears_both_thresholds_on_every_dark_ground(): void
    {
        $themes = $this->themes($this->parsed());

        $dark = $this->resolve($themes['dark'], 'var(--ss-brand)');
        $ink  = $this->resolve($themes['dark'], 'var(--ss-on-brand)');

        foreach ($this->darkSurfaces($themes) as $label => $ground) {
            $this->assertGreaterThanOrEqual(3.0, $this->ratio($dark, $ground), sprintf(
                'The dark primary fill %s is under 3:1 against %s, so its boundary fails WCAG '
                . '1.4.11 and D-41\'s "preserve dark-mode contrast" is not met.',
                $dark,
                $label
            ));
        }

        $this->assertGreaterThanOrEqual(4.5, $this->ratio($dark, $ink),
            'The dark primary action\'s label is under 4.5:1 on its own fill.');
    }

    #[Test]
    public function test_premise_the_grounds_measured_are_the_sheet_s_own_dark_tokens(): void
    {
        $css    = $this->parsed();
        $themes = $this->themes($css);
        $dark   = $this->declarations($this->block($css, '[data-ss-theme="dark"] {'));

        foreach (self::DARK_TOKEN_SURFACES as $token) {
            $this->assertArrayHasKey($token, $dark, sprintf(
                '%s is no longer redefined in the dark scope, so this file would be measuring the '
                . 'LIGHT value of a surface and calling the result a dark-mode figure.',
                $token
            ));

            $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/',
                $this->resolve($themes['dark'], 'var(' . $token . ')'));
        }

        /* RAW, not parsed: this colour is recorded in a comment, and the record is the claim. */
        $this->assertStringContainsString(self::HOST_DARK_PAGE, $this->sheet(),
            'The sheet no longer names the vendored host chrome\'s dark page colour ' . self::HOST_DARK_PAGE
            . ', which is the fifth ground this file measures a primary fill against. Either the '
            . 'host\'s dark page moved -- in which case every ratio here is against a colour that is '
            . 'not on screen -- or the record of it was deleted.');
    }

    // ---------------------------------------------------------------- helpers

    private function sheet(): string
    {
        $path = dirname(__DIR__, 3) . '/' . self::SHEET;

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /**
     * The sheet with its `/* * /` comments removed, for anything that PARSES it.
     *
     * The first draft of this file parsed the raw text and died with
     * `Not a hex and not a plain var(): a card must sit above that page...` -- the dark scope's own
     * comment contains the sentence "rather than to --ss-bg: a card must sit above that page", and
     * a declaration reader looking for `--token:` matched the PROSE. That is the
     * census-reads-comments trap arriving inside a test written by someone who had just been
     * warned about it, so it is recorded here rather than silently fixed. `sheet()` is still used
     * raw by the premise case, deliberately: the host chrome's page colour is recorded in a
     * comment, and a record is exactly what that case is asserting the sheet still keeps.
     */
    private function parsed(): string
    {
        return (string) preg_replace('#/\*.*?\*/#s', '', $this->sheet());
    }

    /** @return array<string,string> label => ground */
    private function darkSurfaces(array $themes): array
    {
        $out = [];
        foreach (self::DARK_TOKEN_SURFACES as $token) {
            $out[$token] = $this->resolve($themes['dark'], 'var(' . $token . ')');
        }
        $out['host dark page'] = self::HOST_DARK_PAGE;

        return $out;
    }

    /** @return array{0:string,1:string} the gradient's two stops, in its own order */
    private function gradientStops(array $tokens): array
    {
        $this->assertArrayHasKey('--ss-brand-gradient', $tokens);

        preg_match_all('/var\(\s*(--[a-z0-9-]+)\s*\)/i', $tokens['--ss-brand-gradient'], $m);

        $this->assertCount(2, $m[1],
            '`--ss-brand-gradient` no longer names exactly two token stops, so "the logo\'s two '
            . 'anchors" cannot be read off it.');

        return [$this->resolve($tokens, 'var(' . $m[1][0] . ')'), $this->resolve($tokens, 'var(' . $m[1][1] . ')')];
    }

    private function hue(string $hex): float
    {
        $hex = ltrim($hex, '#');
        [$r, $g, $b] = [hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255];

        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $d   = $max - $min;

        if ($d === 0.0) {
            return 0.0;
        }

        $h = match (true) {
            $max === $r => fmod((($g - $b) / $d) + 6, 6),
            $max === $g => (($b - $r) / $d) + 2,
            default     => (($r - $g) / $d) + 4,
        };

        return $h * 60;
    }

    private function themes(string $css): array
    {
        $primitives = $this->declarations($this->block($css, ':root {'));
        $light      = $this->declarations($this->block($css, ":root,\n[data-ss-theme=\"light\"] {"));
        $dark       = $this->declarations($this->block($css, '[data-ss-theme="dark"] {'));

        return [
            'light' => array_merge($primitives, $light),
            'dark'  => array_merge($primitives, $light, $dark),
        ];
    }

    private function block(string $css, string $needle): string
    {
        $at = strpos($css, $needle);
        $this->assertNotFalse($at, "Block {$needle} is gone from " . self::SHEET);

        $open  = strpos($css, '{', $at);
        $depth = 0;
        for ($i = $open; $i < strlen($css); $i++) {
            if ($css[$i] === '{') {
                $depth++;
            } elseif ($css[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($css, $open + 1, $i - $open - 1);
                }
            }
        }

        $this->fail("Unbalanced braces after {$needle}");
    }

    /** @return array<string,string> */
    private function declarations(string $body): array
    {
        preg_match_all('/(--[a-z0-9-]+)\s*:\s*([^;}]+)/i', $body, $m, PREG_SET_ORDER);

        $out = [];
        foreach ($m as $d) {
            $out[$d[1]] = trim($d[2]);
        }

        return $out;
    }

    private function resolve(array $tokens, string $value): string
    {
        for ($hop = 0; $hop < 10; $hop++) {
            $value = trim($value);

            if (preg_match('/^#[0-9a-f]{6}$/i', $value)) {
                return strtolower($value);
            }

            if (! preg_match('/^var\(\s*(--[a-z0-9-]+)\s*\)$/i', $value, $m)) {
                $this->fail("Not a hex and not a plain var(): {$value}");
            }

            $this->assertArrayHasKey($m[1], $tokens, "Token {$m[1]} is declared nowhere");
            $value = $tokens[$m[1]];
        }

        $this->fail("var() chain did not terminate: {$value}");
    }

    private function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');

        $channel = function (int $byte): float {
            $c = $byte / 255;

            return $c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4);
        };

        return 0.2126 * $channel((int) hexdec(substr($hex, 0, 2)))
            + 0.7152 * $channel((int) hexdec(substr($hex, 2, 2)))
            + 0.0722 * $channel((int) hexdec(substr($hex, 4, 2)));
    }

    private function ratio(string $a, string $b): float
    {
        $la = $this->luminance($a);
        $lb = $this->luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }
}
