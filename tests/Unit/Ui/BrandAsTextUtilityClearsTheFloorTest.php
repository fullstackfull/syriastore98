<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;
use Tests\Support\Ui\LoadedAdminStylesheets;

/**
 * `.ss-text-brand` -- THE BRAND-AS-TEXT UTILITY, AND THE FLOOR IT IS GUARANTEED TO CLEAR.
 * =================================================================================================
 *
 * WHY IT HAD TO EXIST. The design system owned `--ss-brand` (its own blue/cyan pair, solved against
 * the DS surfaces) and the host owned `.text-primary` (the merchant's raw `--theme-color`, solved
 * against nothing). A deliberate brand ACCENT -- a plan price, a figure meant to read as branded --
 * had nowhere to go but `.text-primary`, and measured over the whole space the brand picker accepts
 * that puts 404,631 of 636,056 sampled colours (63.6%) below 4.5:1 and 274,219 (43.1%) below even
 * the 3:1 floor large text is allowed, worst 1.00:1. Three of the eleven shipped presets fail it.
 *
 * WHAT THIS FILE ASSERTS, AND WHY IT IS NOT A SAMPLE. The light and dark guarantees are PROVED
 * rather than scanned, because the proof is available and a scan of a 16.7-million-member space
 * never is:
 *
 *   light  The arm solves to 4.5:1 against the page rgb(249,250,251) and cannot terminate above it,
 *          so its output is always DARKER than the page; the plan card is `#ffffff`, which is
 *          LIGHTER than the page; a darker ink against a lighter ground has a HIGHER ratio.
 *          Therefore >= 4.5:1 on the card for every colour that exists. Every step is asserted.
 *
 *   dark   The arm solves to 4.5:1 against `DARK_SURFACE = [41, 42, 51]`, and the host's dark card
 *          is `--bs-card-bg: #292A33` -- the SAME COLOUR to the byte. So the guarantee is the arm's
 *          own termination condition, on its own ground, with nothing in between. That equality is
 *          asserted, because it is the whole reason the dark row reads exactly 4.50 and not a near
 *          miss, and a host re-theme of the card would end it silently.
 *
 * The cube and grey scans below are therefore a CHECK ON THE MODEL, not the evidence: if this
 * file's PHP and the shipped JavaScript ever disagree, the scan says so while the proof still
 * holds, which is the direction a reader needs.
 *
 * THE DOMAIN IS STATED RATHER THAN IMPLIED. The guarantee is AA on the host card and the host page
 * in both themes; on the two DS dark surfaces that are LIGHTER than the host card
 * (`--ss-surface` #262b33, `--ss-surface-hover` #2d323b) it degrades to the 3:1 large-text floor
 * and no further. Both halves are asserted, so neither "it is AA everywhere" nor "it fails on a DS
 * surface" can be said of it.
 *
 * AND THE FALLBACK IS PART OF THE GUARANTEE, WHICH IS WHERE THIS PARTS COMPANY WITH `custom.css`.
 * The three `.text-primary` re-points fall back to `var(--theme-color)` -- the raw brand, the very
 * value measured at 1.00:1 above -- so with the layout's script not run they paint the defect. This
 * utility falls back to `var(--ss-fg)`: 16.88:1 on the light card, 11.83:1 on the dark one. Every
 * value the property can take clears the floor, script or no script, which is the only way the
 * guarantee is a guarantee. Both fallbacks are asserted, in both files, so the difference is on
 * purpose and stays visible.
 */
final class BrandAsTextUtilityClearsTheFloorTest extends TestCase
{
    use LoadedAdminStylesheets;
    use StripsSourceComments;

    private const DS_SHEET = 'public/css/store-syria-ds.css';
    private const LAYOUT = 'resources/views/layouts/app.blade.php';
    private const PLANS_VIEW = 'resources/views/plans/index.blade.php';
    private const HOST_LIGHT = 'public/assets/css/style.css';
    private const HOST_DARK = 'public/assets/css/style-dark.css';

    /**
     * WCAG 2.1 AA for normal text, and the floor large text is allowed. These are the STANDARD's
     * numbers and are the only thresholds this file hard-codes.
     *
     * THE SOLVE TARGET IS NOT HERE, AND THAT IS THE DIFFERENCE THAT MATTERS. The first draft used
     * `self::AA` as both the standard AND the figure the modelled loops solve to, so editing one
     * constant moved the bar and the measurement together and every assertion still passed -- a
     * mutant lowering the product's threshold to 4.0 would have survived. The loops now read their
     * target out of the shipped script (`shippedThreshold()`), so the bar and the thing being
     * measured can never be the same number again.
     */
    private const AA = 4.5;
    private const AA_LARGE = 3.0;

    /** @var array<string, string> memoised stripped sources -- the DS sheet alone is 330 KB. */
    private static array $stripped = [];

    /* ---------------------------------------------------------------------------------------
     * PREMISES -- the model below is only worth reading if each of these still holds.
     * ------------------------------------------------------------------------------------ */

    public function test_premise_the_design_system_sheet_ships_and_wins_source_order(): void
    {
        $loaded = $this->loadedAdminStylesheets();

        $this->assertNotEmpty($loaded, 'the layout census found no stylesheets at all.');
        $this->assertContains(
            $this->root() . '/' . self::DS_SHEET,
            $loaded,
            'store-syria-ds.css is not linked by the admin layout, so a utility added to it ships nowhere.'
        );

        /* SOURCE ORDER, not specificity: `.ss-text-brand` and the host's own utilities are both
           single classes, so whichever sheet is linked LAST paints. The layout must link the DS
           sheet after the host sheet and after custom.css, or the class is dead on arrival. */
        $layout = (string) file_get_contents($this->root() . '/' . self::LAYOUT);
        $dsAt = strpos($layout, "asset('css/store-syria-ds.css')");
        $customAt = strpos($layout, "asset('css/custom.css')");
        $hostAt = strpos($layout, "asset('assets/css/style.css')");

        $this->assertIsInt($dsAt, 'the design-system sheet is no longer linked by name.');
        $this->assertIsInt($customAt, 'custom.css is no longer linked by name.');
        $this->assertIsInt($hostAt, 'the host light sheet is no longer linked by name.');
        $this->assertGreaterThan($customAt, $dsAt, 'the design system is linked BEFORE custom.css, so custom.css paints over it.');
        $this->assertGreaterThan($hostAt, $dsAt, 'the design system is linked BEFORE the host sheet.');
    }

    public function test_premise_the_utility_is_declared_with_both_arms_and_the_safe_fallback(): void
    {
        $css = $this->stripped(self::DS_SHEET);

        $this->assertStringContainsString(
            '.ss-text-brand { color: var(--ss-brand-ontext, var(--ss-fg)); }',
            $css,
            'the light arm of .ss-text-brand is not declared as the model assumes.'
        );
        $this->assertStringContainsString(
            '[data-ss-theme="dark"] .ss-text-brand { color: var(--ss-brand-ontext-dark, var(--ss-fg)); }',
            $css,
            'the dark arm of .ss-text-brand is not declared as the model assumes.'
        );

        /* NO `auto` ARM, MEASURED RATHER THAN FORGOTTEN. `[data-ss-theme="auto"]` flips the DS
           TOKENS from the OS preference and does not flip the host stylesheet, while the ground
           here is the host's `--bs-card-bg`. An `auto` arm would put the lifted ink on a white
           card at about 1.1:1, so its ABSENCE is the correct state and is asserted as such. */
        $this->assertStringNotContainsString(
            '[data-ss-theme="auto"] .ss-text-brand',
            $css,
            'an `auto` arm was added: the host sheet does not follow the OS preference, so the '
            . 'lifted dark ink would be painted on the LIGHT card. See the rule comment.'
        );

        /* TWO declarations and no more -- the light arm and the dark arm. Counting the shared
           prefix `.ss-text-brand { color:` is deliberate: the dark selector ENDS with the light
           one, so a count of 1 here was this test's own first mistake and a count of 2 is the
           state that says "both arms, no third copy". A third would be free to drift from the
           proof above without anything noticing. */
        $this->assertSame(2, substr_count($css, '.ss-text-brand { color:'));
        $this->assertSame(1, substr_count($css, '.ss-text-brand { color: var(--ss-brand-ontext, var(--ss-fg)); }'));
        $this->assertSame(1, substr_count($css, '.ss-text-brand { color: var(--ss-brand-ontext-dark, var(--ss-fg)); }'));
    }

    public function test_premise_custom_css_keeps_the_raw_brand_fallback_and_this_utility_does_not(): void
    {
        /* The difference is the point, so it is asserted in both files rather than described.
           `DesignSystemTokensAreDeclaredTest`'s exemption for these tokens names this test as
           where the shape is checked; if that stops being true, this is the case that says so. */
        foreach (['public/css/custom.css', 'public/css/rtl-custom.css'] as $sheet) {
            $css = $this->stripped($sheet);
            $this->assertSame(
                3,
                substr_count($css, 'var(--ss-brand-ontext, var(--theme-color))'),
                $sheet . ' no longer carries the three light re-points with the live brand fallback.'
            );
            $this->assertSame(
                2,
                substr_count($css, 'var(--ss-brand-ontext-dark, var(--theme-color))'),
                $sheet . ' no longer carries the two dark re-points with the live brand fallback.'
            );
            $this->assertStringNotContainsString(
                'var(--ss-brand-ontext, var(--ss-fg))',
                $css,
                $sheet . ' has taken the design system\'s fallback; the two were kept different on purpose.'
            );
        }
    }

    public function test_premise_the_plan_price_wears_the_utility_on_a_span_inside_the_heading(): void
    {
        $view = $this->stripped(self::PLANS_VIEW);

        $this->assertMatchesRegularExpression(
            '/<h3 class="mb-3 f-w-600 text-start">\s*<span class="ss-text-brand">/',
            $view,
            'the plan price is no longer a span carrying .ss-text-brand directly inside its <h3>.'
        );
        $this->assertStringContainsString(
            '<span class="ss-text-brand">{{ !empty($setting[\'CURRENCY\'])',
            $view,
            'the price expression is no longer inside the branded span.'
        );
        $this->assertStringNotContainsString(
            'f-w-600 text-start text-primary',
            $view,
            'the price heading has taken `.text-primary` back; that is the raw brand and the whole defect.'
        );
        $this->assertStringNotContainsString(
            '</small>',
            $view,
            'the stray unmatched `</small>` is back in the plan card.'
        );
    }

    public function test_premise_the_host_still_paints_headings_important_in_dark(): void
    {
        /* THE REASON THE CLASS IS ON A SPAN. If this rule ever goes, the span is merely harmless
           rather than necessary -- and if it is still here, a utility placed on the <h3> itself
           would be silently dropped in dark mode with no error anywhere. Cited by its selector,
           not by a line: `.ss-text-danger`'s own `style-dark.css:29442` citation above it has
           already drifted. */
        $css = $this->stripped(self::HOST_DARK);

        $this->assertMatchesRegularExpression(
            '/h1\s*,\s*h2\s*,\s*h3\s*,\s*h4\s*,\s*h5\s*,\s*h6\s*\{\s*color:\s*var\(--bs-white\)\s*!important/',
            $css,
            'the host no longer declares the important heading colour, so the span-inside-heading '
            . 'rule the design system records may no longer be necessary. Re-read it before relying on it.'
        );
    }

    public function test_premise_the_grounds_are_the_ones_the_model_assumes(): void
    {
        [$page, $darkSurface] = $this->shippedGrounds();

        $this->assertSame([249, 250, 251], $page, 'the light arm no longer solves against rgb(249,250,251).');
        $this->assertSame([41, 42, 51], $darkSurface, 'the dark arm no longer solves against rgb(41,42,51).');

        $this->assertSame([255, 255, 255], $this->cardBackground(self::HOST_LIGHT), 'the light card is no longer #ffffff.');
        $this->assertSame([41, 42, 51], $this->cardBackground(self::HOST_DARK), 'the dark card is no longer #292A33.');

        /* THE EQUALITY THE DARK PROOF RESTS ON, asserted rather than noticed once. */
        $this->assertSame(
            $darkSurface,
            $this->cardBackground(self::HOST_DARK),
            'the host dark card and the arm\'s own ground have parted: the dark guarantee was the '
            . 'arm\'s termination condition ON ITS OWN GROUND, and it no longer is. Re-derive it.'
        );

        /* The step and threshold literals the PHP model copies. */
        $script = $this->stripped(self::LAYOUT);
        $this->assertStringContainsString('scale -= 0.02;', $script);
        $this->assertStringContainsString('lift += 0.02;', $script);
        $this->assertStringContainsString('while (scale > 0.05)', $script);
        $this->assertStringContainsString('while (lift <= 1)', $script);
        $this->assertStringContainsString('ratio(text, PAGE) >= 4.5', $script);
        $this->assertStringContainsString('ratio(dark, DARK_SURFACE) >= 4.5', $script);

        /* And the number the MODEL solves to is the number the SCRIPT solves to, which is the
           number the standard asks for. Three things, asserted as one chain, because the first
           draft collapsed them into a single constant. */
        $this->assertSame(self::AA, $this->shippedThreshold('light'));
        $this->assertSame(self::AA, $this->shippedThreshold('dark'));
        $this->assertStringContainsString("setProperty(\n                    '--ss-brand-ontext',", $script);
        $this->assertStringContainsString("'--ss-brand-ontext-dark',", $script);
    }

    public function test_premise_the_design_system_foreground_fallback_is_declared_for_both_themes(): void
    {
        $this->assertSame([26, 29, 35], $this->designSystemForeground('light'), '--ss-fg no longer resolves to #1a1d23 in light.');
        $this->assertSame([232, 234, 237], $this->designSystemForeground('dark'), '--ss-fg no longer resolves to #e8eaed in dark.');
    }

    /* ---------------------------------------------------------------------------------------
     * THE PROOF -- exhaustive in the only variable each arm has.
     * ------------------------------------------------------------------------------------ */

    public function test_the_light_arm_clears_AA_on_the_plan_card_for_every_colour_that_exists(): void
    {
        [$page] = $this->shippedGrounds();
        $card = $this->cardBackground(self::HOST_LIGHT);

        /* (i) THE LOOP TERMINATES WITH AA MET. Its last iteration is the smallest scale above
               0.05, which drives every channel to near-black; near-black clears the near-white
               page by a wide margin, so no brand can exit the loop still failing. */
        $floorScale = 0.06;
        $darkest = array_map(static fn (int $v): int => (int) round($v * $floorScale), [255, 255, 255]);
        $this->assertGreaterThanOrEqual(
            self::AA,
            $this->ratio($darkest, $page),
            'the loop\'s darkest reachable ink no longer clears AA against the page, so termination '
            . 'with AA met is no longer guaranteed and the whole proof below falls.'
        );

        /* (ii) THE OUTPUT IS ALWAYS DARKER THAN THE PAGE. Nothing lighter than the page can reach
               4.5:1 against it -- even pure white is barely above 1:1 -- so an ink that satisfies
               the loop's exit test is necessarily on the dark side of it. */
        $this->assertLessThan(
            self::AA,
            $this->ratio([255, 255, 255], $page),
            'a colour lighter than the page now clears AA against it, so the arm could terminate '
            . 'with a LIGHT ink and the card comparison below would not follow.'
        );

        /* (iii) THE CARD IS LIGHTER THAN THE PAGE, so a dark ink gains contrast when it moves
                 from the page to the card. */
        $this->assertGreaterThan(
            $this->luminance($page),
            $this->luminance($card),
            'the light card is no longer lighter than the arm\'s own ground, so clearing AA on the '
            . 'page no longer implies clearing it on the card.'
        );

        /* Therefore: ratio(ink, card) >= ratio(ink, page) >= 4.5 for every colour in the space. */
        $this->assertTrue(true);
    }

    public function test_the_dark_arm_clears_AA_on_the_plan_card_for_every_colour_that_exists(): void
    {
        [, $darkSurface] = $this->shippedGrounds();

        $this->assertSame(
            $darkSurface,
            $this->cardBackground(self::HOST_DARK),
            'the dark proof needs the card and the arm\'s ground to be the same colour.'
        );

        /* The loop's last reachable lift is 1, which is pure white; white clears the dark card by
           a wide margin, so every brand exits with AA met against exactly this ground. */
        $this->assertGreaterThanOrEqual(
            self::AA,
            $this->ratio([255, 255, 255], $darkSurface),
            'the loop\'s lightest reachable ink no longer clears AA against the dark card.'
        );
    }

    /* ---------------------------------------------------------------------------------------
     * THE CHECK ON THE MODEL -- scans, which can only disagree with the proof, never replace it.
     * ------------------------------------------------------------------------------------ */

    public function test_the_scans_agree_with_the_proof_on_both_plan_card_grounds(): void
    {
        $lightCard = $this->cardBackground(self::HOST_LIGHT);
        $darkCard = $this->cardBackground(self::HOST_DARK);

        $worstLight = [100.0, null];
        $worstDark = [100.0, null];
        $checked = 0;

        foreach ($this->probeColours() as $brand) {
            $checked++;

            $v = $this->ratio($this->lightInk($brand), $lightCard);
            if ($v < $worstLight[0]) {
                $worstLight = [$v, $brand];
            }

            $v = $this->ratio($this->darkInk($brand), $darkCard);
            if ($v < $worstDark[0]) {
                $worstDark = [$v, $brand];
            }
        }

        $this->assertGreaterThan(24000, $checked, 'the probe set has shrunk; it is no longer a check on anything.');

        $this->assertGreaterThanOrEqual(
            self::AA,
            $worstLight[0],
            sprintf('light: worst %.4f:1 at rgb(%s) -- the model and the proof disagree.',
                $worstLight[0], implode(',', (array) $worstLight[1]))
        );
        $this->assertGreaterThanOrEqual(
            self::AA,
            $worstDark[0],
            sprintf('dark: worst %.4f:1 at rgb(%s) -- the model and the proof disagree.',
                $worstDark[0], implode(',', (array) $worstDark[1]))
        );

        /* THE MEASURED WORST CASES, recorded as bounds rather than as equalities, because a
           stride change moves which colour wins while the bound stays the claim. The full
           stride-3 sweep of 636,056 colours read 4.7026 light and 4.5000 dark. */
        $this->assertLessThan(4.8, $worstLight[0], 'light worst case has risen above the measured 4.70:1 band.');
        $this->assertLessThan(4.6, $worstDark[0], 'dark worst case has risen above the measured 4.50:1 band.');
    }

    public function test_the_eleven_shipped_brands_clear_AA_on_both_plan_card_grounds(): void
    {
        $lightCard = $this->cardBackground(self::HOST_LIGHT);
        $darkCard = $this->cardBackground(self::HOST_DARK);

        foreach ($this->shippedBrands() as $label => $hex) {
            $brand = $this->rgb($hex);

            $this->assertGreaterThanOrEqual(self::AA, $this->ratio($this->lightInk($brand), $lightCard),
                $label . ' (' . $hex . ') is below AA on the light plan card.');
            $this->assertGreaterThanOrEqual(self::AA, $this->ratio($this->darkInk($brand), $darkCard),
                $label . ' (' . $hex . ') is below AA on the dark plan card.');
        }
    }

    public function test_the_guarantee_degrades_only_to_the_large_text_floor_on_the_lighter_dark_surfaces(): void
    {
        /* THE DOMAIN, DERIVED RATHER THAN LISTED. Which dark grounds keep AA and which drop to the
           large-text floor is decided by ONE property -- whether the ground is lighter or darker
           than the host card the arm solves against -- so the split is computed from the declared
           colours instead of written down. A first draft listed the two lighter surfaces by name
           and value; the mutant that darkens one of them below the card survived it, because a
           listed value cannot disagree with the sheet.

           BOTH DIRECTIONS, PER GROUND. A ground lighter than the card must clear 3:1 and must NOT
           clear 4.5:1 -- asserting only the floor would read identically if the gap closed, and
           asserting only the gap would hide a drop below 3:1. A ground at or darker than the card
           must clear AA. */
        $card = $this->cardBackground(self::HOST_DARK);
        $cardLuminance = $this->luminance($card);

        $lighter = 0;
        $darker = 0;

        foreach ($this->darkSurfaces() as $label => $ground) {
            $worst = 100.0;
            foreach ($this->probeColours() as $brand) {
                $worst = min($worst, $this->ratio($this->darkInk($brand), $ground));
            }

            if ($this->luminance($ground) > $cardLuminance) {
                $lighter++;
                $this->assertGreaterThanOrEqual(self::AA_LARGE, $worst, sprintf(
                    '%s is lighter than the host card and its worst case %.4f:1 is below the 3:1 '
                    . 'large-text floor, so the documented domain is wrong.', $label, $worst));
                $this->assertLessThan(self::AA, $worst, sprintf(
                    '%s is lighter than the host card yet its worst case %.4f:1 clears AA -- the '
                    . 'documented domain UNDER-states the guarantee. Re-measure and widen the '
                    . 'rule comment rather than leaving a reader a pessimistic bound.', $label, $worst));

                continue;
            }

            $darker++;
            $this->assertGreaterThanOrEqual(self::AA, $worst, sprintf(
                '%s is at or darker than the host card, where the rule comment claims AA, and its '
                . 'worst case is %.4f:1.', $label, $worst));
        }

        /* The split must be a real split, or this case is vacuous in whichever half is empty. */
        $this->assertGreaterThan(0, $lighter, 'no dark ground is lighter than the host card, so the 3:1 half of the domain is untested.');
        $this->assertGreaterThan(0, $darker, 'no dark ground is at or darker than the host card, so the AA half of the domain is untested.');
    }

    public function test_the_rule_comments_domain_table_still_describes_the_measurement(): void
    {
        /* THE TABLE IN THE RULE'S OWN COMMENT IS A DUPLICATED FIGURE, SO SOMETHING HAS TO CHECK IT.
           Seven -- now eight -- rows of "this ground, this worst case, this verdict" is precisely
           the shape this project has watched go stale everywhere else, and a reader trusts it
           because it sits beside the rule. So the comment is READ ON PURPOSE here. That is the
           census-reads-comments trap deliberately inverted: every other case in this file strips
           comments first because prose about a thing is not the thing; this one's SUBJECT is the
           prose, and the two must never be mixed in one reader.

           WHAT IS CHECKED IS THE VERDICT AND THE GROUND, NOT THE DECIMAL. The numbers came from a
           stride-3 sweep of 636,056 colours on a dated run and a coarser probe cannot reproduce
           them exactly; the VERDICT (AA, or the 3:1 floor only) is exact, and the ground's colour
           is checkable against the sheet that declares it. A mutant that re-themes a surface so
           its verdict flips is caught here even though the test's own domain case correctly
           reclassifies it -- which is the gap that mutant found. */
        $comment = (string) file_get_contents($this->root() . '/' . self::DS_SHEET);
        $start = strpos($comment, 'P2.5-F-02 / P06-06. THE BRAND AS TEXT, MADE LEGIBLE');
        $this->assertIsInt($start, 'the rule comment is gone, and the table with it.');

        $end = strpos($comment, '.ss-text-brand { color:', $start);
        $this->assertIsInt($end, 'the rule no longer follows its own comment.');
        $comment = substr($comment, $start, $end - $start);

        preg_match_all(
            '/^\s+(light|dark)\s+.*?(#[0-9a-fA-F]{6}|rgb\(\d+,\d+,\d+\)).*?worst\s+\d+\.\d+:1\s+(AA|3:1 only)\s*$/m',
            $comment,
            $rows,
            PREG_SET_ORDER
        );

        $this->assertCount(8, $rows, 'the domain table no longer has eight readable rows.');

        $lightCard = $this->cardBackground(self::HOST_LIGHT);
        $darkCard = $this->cardBackground(self::HOST_DARK);
        [$page] = $this->shippedGrounds();

        $claimed = [];

        foreach ($rows as $row) {
            [, $theme, $colour, $verdict] = $row;
            $ground = str_starts_with($colour, '#')
                ? $this->rgb($colour)
                : array_map('intval', explode(',', trim(substr($colour, 4), ')')));

            $claimed[strtolower($colour)] = $verdict;

            $worst = 100.0;
            foreach ($this->probeColours() as $brand) {
                $ink = $theme === 'light' ? $this->lightInk($brand) : $this->darkInk($brand);
                $worst = min($worst, $this->ratio($ink, $ground));
            }

            $measured = $worst >= self::AA ? 'AA' : ($worst >= self::AA_LARGE ? '3:1 only' : 'FAILS 3:1');

            $this->assertSame($verdict, $measured, sprintf(
                'the table says %s %s is "%s" and it measures %.4f:1, i.e. "%s". The comment beside '
                . 'the rule is now wrong about the rule.', $theme, $colour, $verdict, $worst, $measured));
        }

        /* AND THE TABLE MUST COVER EVERY GROUND THE DOMAIN CASE MEASURES, or a surface can be added
           to the sheet, measured by the test, and quietly left out of what a reader is told. */
        $expected = [strtolower(sprintf('#%02x%02x%02x', ...$lightCard)), 'rgb(' . implode(',', $page) . ')'];
        foreach ($this->darkSurfaces() as $label => $ground) {
            $expected[] = strtolower(sprintf('#%02x%02x%02x', ...$ground));
        }
        $expected[] = strtolower(sprintf('#%02x%02x%02x', ...$darkCard));

        sort($expected);
        $listed = array_keys($claimed);
        sort($listed);

        $this->assertSame($expected, $listed,
            'the domain table and the grounds this file measures have parted company.');
    }

    public function test_the_fallback_keeps_the_floor_when_the_script_never_runs(): void
    {
        $lightCard = $this->cardBackground(self::HOST_LIGHT);
        $darkCard = $this->cardBackground(self::HOST_DARK);

        $this->assertGreaterThanOrEqual(self::AA, $this->ratio($this->designSystemForeground('light'), $lightCard));
        $this->assertGreaterThanOrEqual(self::AA, $this->ratio($this->designSystemForeground('dark'), $darkCard));

        /* 16.88:1 and 11.83:1 -- quoted as bounds so a token tweak does not read as a regression. */
        $this->assertGreaterThan(15.0, $this->ratio($this->designSystemForeground('light'), $lightCard));
        $this->assertGreaterThan(10.0, $this->ratio($this->designSystemForeground('dark'), $darkCard));
    }

    public function test_the_raw_brand_is_why_the_utility_exists(): void
    {
        /* THE MOTIVATING MEASUREMENT, reproduced rather than quoted: `.text-primary`'s light value
           IS the raw brand, and over the probe set it fails the floor for a large part of the
           space. The figures in the comments (63.6% below AA, 43.1% below 3:1, worst 1.00:1) come
           from the stride-3 sweep; this asserts the SHAPE on the probe set, which is what a
           regression in the opposite direction would change. */
        $lightCard = $this->cardBackground(self::HOST_LIGHT);

        $belowAa = 0;
        $belowLarge = 0;
        $total = 0;
        $worst = 100.0;

        foreach ($this->probeColours() as $brand) {
            $total++;
            $v = $this->ratio($brand, $lightCard);
            $worst = min($worst, $v);
            if ($v < self::AA) {
                $belowAa++;
            }
            if ($v < self::AA_LARGE) {
                $belowLarge++;
            }
        }

        $this->assertGreaterThan(0.55, $belowAa / $total, 'the raw brand now fails AA for less of the space than measured.');
        $this->assertGreaterThan(0.35, $belowLarge / $total, 'the raw brand now fails 3:1 for less of the space than measured.');
        $this->assertLessThan(1.1, $worst, 'the raw brand\'s worst case is no longer the 1.00:1 the row records.');
    }

    /* ---------------------------------------------------------------------------------------
     * THE MODEL -- the two shipped arms, as PHP, with their literals read from the shipped script.
     * ------------------------------------------------------------------------------------ */

    /** @param array{0:int,1:int,2:int} $brand */
    private function lightInk(array $brand): array
    {
        [$page] = $this->shippedGrounds();

        $target = $this->shippedThreshold('light');
        $floor = $this->shippedLoopBound('light');

        $scale = 1.0;
        $text = $brand;
        while ($scale > $floor) {
            $text = array_map(static fn (int $v): int => (int) round($v * $scale), $brand);
            if ($this->ratio($text, $page) >= $target) {
                break;
            }
            $scale -= 0.02;
        }

        return $text;
    }

    /** @param array{0:int,1:int,2:int} $brand */
    private function darkInk(array $brand): array
    {
        [, $surface] = $this->shippedGrounds();

        $target = $this->shippedThreshold('dark');
        $ceiling = $this->shippedLoopBound('dark');

        $lift = 0.0;
        $dark = $brand;
        while ($lift <= $ceiling) {
            $dark = array_map(static fn (int $v): int => (int) round($v + (255 - $v) * $lift), $brand);
            if ($this->ratio($dark, $surface) >= $target) {
                break;
            }
            $lift += 0.02;
        }

        return $dark;
    }

    /**
     * The probe set: a stride-9 walk of the cube, every grey, and the measured stride-3 worst
     * cases, which do not sit on the stride-9 grid and are the only colours a coarse scan would
     * miss on purpose.
     *
     * @return list<array{0:int,1:int,2:int}>
     */
    private function probeColours(): array
    {
        static $colours = null;

        if ($colours !== null) {
            return $colours;
        }

        $colours = [];
        for ($r = 0; $r < 256; $r += 9) {
            for ($g = 0; $g < 256; $g += 9) {
                for ($b = 0; $b < 256; $b += 9) {
                    $colours[] = [$r, $g, $b];
                }
            }
        }
        for ($v = 0; $v < 256; $v++) {
            $colours[] = [$v, $v, $v];
        }
        $colours[] = [93, 126, 27];
        $colours[] = [231, 18, 162];
        $colours[] = [156, 99, 192];
        $colours[] = [255, 0, 0];
        $colours[] = [120, 120, 120];

        return $colours;
    }

    /* ---------------------------------------------------------------------------------------
     * READERS
     * ------------------------------------------------------------------------------------ */

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function stripped(string $relative): string
    {
        return self::$stripped[$relative] ??= $this->sourceWithoutComments($relative);
    }

    /** @return array{0:array{0:int,1:int,2:int},1:array{0:int,1:int,2:int}} PAGE then DARK_SURFACE */
    private function shippedGrounds(): array
    {
        static $grounds = null;

        if ($grounds !== null) {
            return $grounds;
        }

        $script = $this->stripped(self::LAYOUT);

        preg_match('/var PAGE = \[(\d+), (\d+), (\d+)\];/', $script, $p);
        preg_match('/var DARK_SURFACE = \[(\d+), (\d+), (\d+)\];/', $script, $d);

        $this->assertCount(4, $p, 'the light arm\'s PAGE literal is no longer readable from the layout.');
        $this->assertCount(4, $d, 'the dark arm\'s DARK_SURFACE literal is no longer readable from the layout.');

        return $grounds = [
            [(int) $p[1], (int) $p[2], (int) $p[3]],
            [(int) $d[1], (int) $d[2], (int) $d[3]],
        ];
    }

    /** The ratio each arm of the shipped script actually solves to, read from the script. */
    private function shippedThreshold(string $arm): float
    {
        static $targets = [];

        if ($targets !== []) {
            return $targets[$arm];
        }

        $script = $this->stripped(self::LAYOUT);

        preg_match('/ratio\(text, PAGE\) >= ([0-9.]+)/', $script, $l);
        preg_match('/ratio\(dark, DARK_SURFACE\) >= ([0-9.]+)/', $script, $d);

        $this->assertCount(2, $l, 'the light arm\'s exit test is no longer readable from the layout.');
        $this->assertCount(2, $d, 'the dark arm\'s exit test is no longer readable from the layout.');

        $targets = ['light' => (float) $l[1], 'dark' => (float) $d[1]];

        return $targets[$arm];
    }

    /**
     * How far each arm's loop may run, read from the script.
     *
     * HARD-CODING THESE WAS A SURVIVING MUTANT, not a tidiness point. With the bounds written here
     * instead of read, shortening the SHIPPED loop to a single step left every brand barely
     * darkened in the product while this model kept solving properly and reported the guarantee
     * met -- caught only by a premise that happened to assert the literal. Two mutants in
     * `mutate-p25-f02-brand-as-text-utility.py` exist for exactly that, and they survive the moment
     * this method goes back to constants.
     */
    private function shippedLoopBound(string $arm): float
    {
        static $bounds = [];

        if ($bounds !== []) {
            return $bounds[$arm];
        }

        $script = $this->stripped(self::LAYOUT);

        preg_match('/while \(scale > ([0-9.]+)\)/', $script, $l);
        preg_match('/while \(lift <= ([0-9.]+)\)/', $script, $d);

        $this->assertCount(2, $l, 'the light arm\'s loop bound is no longer readable from the layout.');
        $this->assertCount(2, $d, 'the dark arm\'s loop bound is no longer readable from the layout.');

        $bounds = ['light' => (float) $l[1], 'dark' => (float) $d[1]];

        return $bounds[$arm];
    }

    /**
     * The dark grounds the utility can land on, READ from the sheets that declare them.
     *
     * Same lesson as `shippedLoopBound()`: the first draft listed these as literals and the mutant
     * that darkens `--ss-surface-hover` below the host card -- which would make the documented
     * "3:1 only" domain WRONG in the generous direction -- survived untouched.
     *
     * @return array<string, array{0:int,1:int,2:int}>
     */
    private function darkSurfaces(): array
    {
        $ds = $this->stripped(self::DS_SHEET);

        preg_match('/\[data-ss-theme="dark"\]\s*\{(.*?)\n\}/s', $ds, $block);
        $this->assertCount(2, $block, 'the design system no longer has a top-level dark block to read.');

        $surfaces = [];
        foreach (['--ss-surface', '--ss-surface-hover', '--ss-surface-sunken', '--ss-bg'] as $token) {
            preg_match('/' . preg_quote($token, '/') . ':\s*(#[0-9a-fA-F]{6})/', $block[1], $m);
            $this->assertCount(2, $m, $token . ' is not declared as a literal hex in the dark block.');
            $surfaces[$token . ' ' . strtolower($m[1])] = $this->rgb($m[1]);
        }

        preg_match('/--bs-body-bg:\s*(#[0-9a-fA-F]{6})/', $this->stripped(self::HOST_DARK), $page);
        $this->assertCount(2, $page, 'the host dark page background is no longer a six-digit hex.');
        $surfaces['host page ' . strtolower($page[1])] = $this->rgb($page[1]);

        return $surfaces;
    }

    /** `--bs-card-bg` as the named host sheet declares it. */
    private function cardBackground(string $sheet): array
    {
        $css = $this->stripped($sheet);

        preg_match('/--bs-card-bg:\s*(#[0-9a-fA-F]{6})/', $css, $m);
        $this->assertCount(2, $m, $sheet . ' no longer declares --bs-card-bg as a six-digit hex.');

        return $this->rgb($m[1]);
    }

    /** `--ss-fg` for a theme, resolved through the grey it points at. */
    private function designSystemForeground(string $theme): array
    {
        $css = $this->stripped(self::DS_SHEET);

        if ($theme === 'dark') {
            preg_match('/\[data-ss-theme="dark"\]\s*\{.*?--ss-fg:\s*(#[0-9a-fA-F]{6})/s', $css, $m);
            $this->assertCount(2, $m, 'the dark --ss-fg is no longer a literal hex in the dark block.');

            return $this->rgb($m[1]);
        }

        preg_match('/--ss-fg:\s*var\(--ss-grey-(\d+)\)/', $css, $m);
        $this->assertCount(2, $m, 'the light --ss-fg no longer points at a grey token.');

        preg_match('/--ss-grey-' . $m[1] . ':\s*(#[0-9a-fA-F]{6})/', $css, $g);
        $this->assertCount(2, $g, 'the grey the light --ss-fg points at is not declared.');

        return $this->rgb($g[1]);
    }

    /** The ten `theme-N` presets and the colour the platform itself ships. */
    private function shippedBrands(): array
    {
        $css = $this->stripped(self::HOST_LIGHT);

        preg_match_all('/\.theme-(\d+)\s*\{[^}]*--theme-color:\s*(#[0-9a-fA-F]{3,6})/s', $css, $m, PREG_SET_ORDER);

        $brands = [];
        foreach ($m as $hit) {
            $brands['theme-' . $hit[1]] = $hit[2];
        }

        $this->assertCount(10, $brands, 'the host stylesheet no longer ships exactly ten presets.');
        $brands['platform default'] = \App\Support\Branding\StoreSyriaBrand::CHROME_DEFAULT;

        return $brands;
    }

    private function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        return [
            (int) hexdec(substr($hex, 0, 2)),
            (int) hexdec(substr($hex, 2, 2)),
            (int) hexdec(substr($hex, 4, 2)),
        ];
    }

    private function luminance(array $rgb): float
    {
        $channel = static function (int $v): float {
            $c = $v / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel($rgb[0]) + 0.7152 * $channel($rgb[1]) + 0.0722 * $channel($rgb[2]);
    }

    private function ratio(array $a, array $b): float
    {
        $la = $this->luminance($a);
        $lb = $this->luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }
}
