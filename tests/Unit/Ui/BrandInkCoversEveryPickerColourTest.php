<?php

namespace Tests\Unit\Ui;

use App\Support\Branding\StoreColour;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P06-06` — THE BRAND INK IS CHOSEN FOR EVERY COLOUR THE PICKER CAN EMIT, NOT FOR TEN PRESETS.
 * =================================================================================================
 *
 * THE RESIDUAL THIS CLOSES, in the traceability row's own words: *"NINE OF THE TEN PRESETS ARE
 * ARITHMETIC, NOT RENDERING"* — the ten `theme-N` brands are checked by running the layout's
 * arithmetic over ten sampled values, and *"a colour typed into the picker is covered by the rule
 * and by nothing else"*. This file is the instrument for the rest of the space.
 *
 * WHAT THE SPACE IS. `setting/brand_setting.blade.php` offers `<input type="color" name="custom_color">`,
 * which emits a six-digit hex — all 16,777,216 of them — and `SettingController` stores what it is
 * handed once `StoreColour::refusalFor()` has approved it. That rule, `StoreColour::isValid()`, also
 * accepts a colour NAME, a 3-to-8 digit hex and `rgb()`/`rgba()` whose components may be
 * PERCENTAGES, so the space is wider still than the widget's own output.
 *
 * THE DEFECT THE SPACE EXPOSED, measured 2026-12-13 by running the shipped script itself over the
 * cube rather than over a list. Two of them, both in the first arm:
 *
 *   1. THE TWO FIXED CANDIDATES CANNOT COVER THE SPACE THEY ARE CHOSEN FROM. White and the
 *      near-black `#11181c` cross at 4.23:1 — below AA — so for a brand near that crossover the
 *      script returned the BETTER OF TWO FAILURES. 6.17% of the cube (39,244 of 636,056 sampled at
 *      stride 3) came out under 4.5:1; `#787878` measured 4.42:1 and PURE RED, `#ff0000`, measured
 *      4.48:1. The crossover figure was already asserted, by
 *      `SharedChromeBrandInkContrastTest::test_the_script_rule_cannot_move_a_brand_that_white_already_cleared`,
 *      which used it to prove that a brand white already cleared cannot be moved by the re-point.
 *      The consequence for a brand INSIDE the band was never drawn, and no sampled measurement
 *      could have drawn it: all ten presets and the platform default sit outside the band.
 *
 *   2. THREE OF THE FIVE SHAPES THE RULE ACCEPTS DID NOT PARSE. A name matched nothing and the
 *      script returned, leaving the CSS fallback `#fff` on an unknown fill (white on `yellow` is
 *      1.07:1); `rgb(95%, 95%, 90%)` was read as the channels 95, 95, 90, i.e. a near-BLACK brand,
 *      so white was chosen for a near-WHITE fill (1.13:1); `#abcd` and `#aabbccdd` returned like a
 *      name. The early return is not a safe default — it leaves a literal ink standing on a fill
 *      nobody measured.
 *
 * THE REPAIR, and why it moves no screen that was already right: the chooser still takes whichever
 * of white and the near-black MEASURES higher, and only when that one also misses AA does it darken
 * the near-black towards black until it clears. White against pure black covers the whole cube at a
 * worst case of 4.58:1, so the loop always terminates with AA met, and every brand that resolved an
 * ink before resolves the same ink now — which is what keeps that file's seven-unchanged /
 * four-changed reading true. `test_no_brand_that_already_resolved_an_ink_resolves_a_different_one`
 * is the ratchet on that.
 *
 * HOW THIS FILE COVERS AN INFINITE SPACE WITHOUT SAMPLING IT. The first arm's candidates are all
 * FIXED — white, the near-black, and the 26-step ladder between the near-black and black — and
 * `ratio()` is a function of two luminances, so the ink and its ratio depend on the brand's
 * RELATIVE LUMINANCE ALONE. Scanning that one variable across [0, 1] in 100,001 steps therefore
 * covers every colour that exists, including the ones integer RGB cannot express. The cube scan
 * beside it is the empirical cross-check on that reasoning, not the coverage.
 *
 * THE SECOND AND THIRD ARMS ARE PER-CHANNEL and do not collapse that way, so they are scanned over
 * the cube. They were already sound — both loop to AA and their worst case over the cube is exactly
 * 4.50:1 — and this file is where that stops being an unmeasured belief: `BrandTextOnDarkContrastTest`
 * runs the third arm over the eleven brands, which is a sample of the same shape as the one above.
 *
 * WHAT THIS FILE DOES NOT CLAIM. An `rgba()` fill with alpha is treated as opaque, here and in the
 * script: the ink for a translucent brand is chosen against the colour as typed rather than against
 * the colour as composited, because the backdrop differs per surface and the script cannot see it.
 * `test_an_alpha_fill_is_read_as_opaque_and_that_is_the_stated_limit` pins that as a decision rather
 * than leaving it to be rediscovered as a defect.
 */
final class BrandInkCoversEveryPickerColourTest extends TestCase
{
    use StripsSourceComments;

    private const LAYOUT = 'resources/views/layouts/app.blade.php';
    private const PICKER = 'resources/views/setting/brand_setting.blade.php';
    private const WRITER = 'app/Http/Controllers/SettingController.php';

    private const AA = 4.5;

    /** The sRGB channel transform, memoised: the cube scans call it millions of times. */
    private static array $channel = [];

    /**
     * The shipped constants, memoised for the same reason. Reading them per colour cost 7.2s on the
     * cube scan alone -- `sourceWithoutComments()` re-reads and re-strips a 60 KB layout each call.
     * Static rather than per-instance because PHPUnit builds one instance per test method.
     */
    private static array $shipped = [];

    // =============================================================================================
    //  PREMISES — what the picker can actually emit, and what reaches the page
    // =============================================================================================

    /**
     * THE WIDGET'S OWN OUTPUT IS THE WHOLE SIX-DIGIT HEX SPACE. `<input type="color">` has no
     * palette and no step: every value below is one a merchant or the operator can produce with the
     * control the product ships, without posting anything by hand.
     */
    public function test_premise_the_screen_offers_a_colour_input_that_emits_any_six_digit_hex(): void
    {
        $picker = $this->sourceWithoutComments(self::PICKER);

        $this->assertMatchesRegularExpression(
            '/<input\s+type="color"[^>]*name="custom_color"/s',
            $picker,
            'the settings screen no longer offers a free colour input. If the control has become a '
            . 'fixed palette, the space this file covers is narrower than it assumes and the '
            . 'reasoning above needs re-deriving rather than the assertions relaxing.'
        );
    }

    /**
     * AND THE RULE THE HANDLER ASKS IS WIDER THAN THE WIDGET. Asserted against the validator itself
     * rather than against its pattern, so a change to how the pattern is spelled cannot quietly
     * narrow what this file believes it must cover.
     */
    public function test_premise_the_stored_colour_may_be_a_name_a_short_hex_or_a_percentage_rgb(): void
    {
        foreach (['#abc', '#abcd', '#aabbcc', '#aabbccdd', 'yellow', 'rgb(95%, 95%, 90%)', 'rgba(255, 255, 255, 0.5)', 'rgb(300, 0, 0)'] as $value) {
            $this->assertTrue(
                StoreColour::isValid($value),
                "`{$value}` is no longer a colour a store may keep. If the rule has NARROWED, the "
                . 'cases below that drive this shape are testing something the product refuses — '
                . 'delete them rather than leaving them green.'
            );
        }
    }

    /** The posted value is what reaches `--color-customColor`, so the script really sees it. */
    public function test_premise_the_handler_stores_the_posted_colour_and_the_layout_prints_it(): void
    {
        $writer = $this->sourceWithoutComments(self::WRITER);
        $layout = $this->sourceWithoutComments(self::LAYOUT);

        $this->assertMatchesRegularExpression(
            "/\\\$post\\['color'\\]\s*=\s*\\\$request->custom_color/",
            $writer,
            'the settings writer no longer stores the picker value as the store colour.'
        );
        $this->assertStringContainsString(
            '--color-customColor',
            $layout,
            'the layout no longer prints the store colour, so nothing drives `--theme-color`.'
        );
        $this->assertStringContainsString(
            "getPropertyValue('--theme-color')",
            $layout,
            'the chooser no longer reads the brand off the body, so it is choosing an ink for a '
            . 'colour it cannot see.'
        );
    }

    // =============================================================================================
    //  THE DEFECT — two fixed candidates cannot cover the space they are chosen from
    // =============================================================================================

    /**
     * THE BAND IS REAL AND ITS BOUNDS ARE ARITHMETIC. Both candidates are read out of the shipped
     * script, so this is a statement about the product and not about two numbers typed here.
     */
    public function test_two_fixed_candidate_inks_leave_a_band_of_brands_below_aa(): void
    {
        $ink = $this->luminance($this->shippedInk());

        /* where white stops clearing AA, and where the near-black starts: 1.05 / (L + 0.05) = 4.5 */
        $whiteBound = 1.05 / self::AA - 0.05;
        $inkBound = self::AA * ($ink + 0.05) - 0.05;

        $this->assertLessThan(
            $inkBound,
            $whiteBound,
            'white and the near-black now overlap, so no brand luminance is left below AA and the '
            . 'solve step this file ratchets is dead code. If that is deliberate — a different '
            . 'near-black, say — remove the step and this case together, but measure first.'
        );

        /* and the worst of it, which is the crossover the sibling file also asserts */
        $crossover = sqrt(1.05 * ($ink + 0.05)) - 0.05;
        $this->assertSame(
            4.23,
            round(1.05 / ($crossover + 0.05), 2),
            'the two candidates no longer cross at 4.23:1.'
        );
        $this->assertSame(
            [0.18, 0.21],
            [round($whiteBound, 2), round($inkBound, 2)],
            'the band\'s bounds have moved; the brands named below may no longer be inside it.'
        );
    }

    /**
     * AND IT IS REACHED BY COLOURS NOBODY WOULD CALL AN EDGE CASE — a mid grey and PURE RED. This
     * is the case that makes the band a product defect rather than an arithmetic curiosity.
     *
     */
    #[DataProvider('brandsInsideTheBand')]
    public function test_the_band_holds_ordinary_brands_and_the_old_rule_failed_them(string $hex, float $expected): void
    {
        $brand = $this->rgb($hex);
        $old = max($this->ratio([255, 255, 255], $brand), $this->ratio($this->shippedInk(), $brand));

        $this->assertSame(
            $expected,
            round($old, 2),
            "the better of the two fixed candidates on {$hex} is no longer the measured figure."
        );
        $this->assertLessThan(
            self::AA,
            $old,
            "{$hex} is no longer under AA on the two-candidate rule, so this case has stopped "
            . 'describing the defect it was written for.'
        );
    }

    public static function brandsInsideTheBand(): array
    {
        return [
            'a mid grey' => ['#787878', 4.42],
            'pure red' => ['#ff0000', 4.48],
            'the crossover worst case' => ['#9c63c0', 4.23],
        ];
    }

    // =============================================================================================
    //  THE REPAIR — over the whole space, not over a list
    // =============================================================================================

    /**
     * EXHAUSTIVE IN THE ONLY VARIABLE THE FIRST ARM READS. 100,001 luminances across the closed
     * interval, which is every colour that exists and some that integer RGB cannot express.
     */
    public function test_the_chooser_clears_aa_for_every_brand_luminance_that_exists(): void
    {
        $candidates = $this->candidateLuminances();
        $worst = INF;
        $worstAt = null;

        for ($i = 0; $i <= 100000; $i++) {
            $l = $i / 100000;
            $got = $this->ratioOfChosenInk($l, $candidates);

            if ($got < $worst) {
                $worst = $got;
                $worstAt = $l;
            }
        }

        $this->assertGreaterThanOrEqual(
            self::AA,
            $worst,
            sprintf(
                'the shipped chooser leaves a brand of relative luminance %.5f at %.2f:1. That is a '
                . 'readable label on the merchant\'s own brand fill failing AA, and the colour is '
                . 'one the picker can emit.',
                (float) $worstAt,
                $worst
            )
        );
        $this->assertSame(
            4.5,
            round($worst, 2),
            'the worst case over the whole space is no longer 4.50:1. Higher is not automatically '
            . 'better here: the solve step stops AT AA deliberately, so a different figure means '
            . 'the step, the threshold or a candidate has changed and the comment in the layout '
            . 'that quotes this number is now wrong too.'
        );
    }

    /**
     * THE EMPIRICAL CROSS-CHECK ON THAT REASONING — real hexes through the real arithmetic. Stride
     * nine over the cube, plus every value on the grey axis, where the band's worst case sits.
     */
    public function test_the_chooser_clears_aa_across_the_hex_cube_and_the_whole_grey_axis(): void
    {
        $worst = INF;
        $worstAt = null;

        for ($r = 0; $r < 256; $r += 9) {
            for ($g = 0; $g < 256; $g += 9) {
                for ($b = 0; $b < 256; $b += 9) {
                    $brand = [$r, $g, $b];
                    $got = $this->ratio($this->chosenInk($brand), $brand);

                    if ($got < $worst) {
                        $worst = $got;
                        $worstAt = $brand;
                    }
                }
            }
        }

        for ($v = 0; $v < 256; $v++) {
            $brand = [$v, $v, $v];
            $got = $this->ratio($this->chosenInk($brand), $brand);

            if ($got < $worst) {
                $worst = $got;
                $worstAt = $brand;
            }
        }

        $this->assertGreaterThanOrEqual(
            self::AA,
            $worst,
            sprintf('rgb(%s) is left at %.2f:1 by the shipped chooser.', implode(',', (array) $worstAt), $worst)
        );
    }

    /**
     * THE OWNER'S CONDITION FROM THE `D-25` REPAIR, CARRIED FORWARD. The solve step runs only when
     * both candidates fail, so no brand that already resolved an ink may resolve a different one —
     * otherwise `SharedChromeBrandInkContrastTest`'s seven-unchanged / four-changed reading, and
     * every capture taken against it, silently stops describing the product.
     */
    public function test_no_brand_that_already_resolved_an_ink_resolves_a_different_one(): void
    {
        $moved = [];

        foreach ($this->shippedBrands() as $label => $hex) {
            $brand = $this->rgb($hex);
            $before = $this->ratio([255, 255, 255], $brand) >= $this->ratio($this->shippedInk(), $brand)
                ? [255, 255, 255]
                : $this->shippedInk();

            if ($this->chosenInk($brand) !== $before) {
                $moved[$label] = $hex;
            }
        }

        $this->assertSame(
            [],
            $moved,
            'the solve step has changed the ink on a brand the two candidates already served: '
            . json_encode($moved) . '. It must fire only where both candidates miss AA.'
        );
    }

    /**
     * THE OTHER TWO ARMS, OVER THE CUBE RATHER THAN OVER ELEVEN BRANDS. They were already sound;
     * this is where that stops being a sample. Both grounds and both steps are read from source.
     */
    public function test_the_brand_as_text_clears_aa_on_both_grounds_for_every_colour_in_the_cube(): void
    {
        [$page, $darkSurface] = $this->shippedGrounds();
        $worstLight = INF;
        $worstDark = INF;
        $atLight = null;
        $atDark = null;

        for ($r = 0; $r < 256; $r += 9) {
            for ($g = 0; $g < 256; $g += 9) {
                for ($b = 0; $b < 256; $b += 9) {
                    $brand = [$r, $g, $b];

                    $light = $this->ratio($this->darkenedToClear($brand, $page), $page);
                    if ($light < $worstLight) {
                        $worstLight = $light;
                        $atLight = $brand;
                    }

                    $dark = $this->ratio($this->liftedToClear($brand, $darkSurface), $darkSurface);
                    if ($dark < $worstDark) {
                        $worstDark = $dark;
                        $atDark = $brand;
                    }
                }
            }
        }

        $this->assertGreaterThanOrEqual(
            self::AA,
            $worstLight,
            sprintf('`--ss-brand-ontext` leaves rgb(%s) at %.2f:1 on the light page.', implode(',', (array) $atLight), $worstLight)
        );
        $this->assertGreaterThanOrEqual(
            self::AA,
            $worstDark,
            sprintf('`--ss-brand-ontext-dark` leaves rgb(%s) at %.2f:1 on the dark card.', implode(',', (array) $atDark), $worstDark)
        );
    }

    /**
     * THE STATED LIMIT, PINNED AS A DECISION. An `rgba()` brand is read as opaque — the ink is
     * chosen against the colour as typed, not as composited over a backdrop the script cannot see.
     * Written down here so the next reader finds a decision rather than rediscovering a defect.
     */
    public function test_an_alpha_fill_is_read_as_opaque_and_that_is_the_stated_limit(): void
    {
        $layout = $this->sourceWithoutComments(self::LAYOUT);

        $this->assertMatchesRegularExpression(
            '/parts\.slice\(0,\s*3\)/',
            $layout,
            'the script no longer takes the first three components only. If alpha is now read, the '
            . 'ink can be composited properly and this limit should be removed from the docblock '
            . 'above rather than left as a stale caveat.'
        );
        $this->assertTrue(
            StoreColour::isValid('rgba(255, 255, 255, 0.5)'),
            'a translucent brand is no longer storable, so the limit no longer applies.'
        );
    }

    // =============================================================================================
    //  BINDING TO SOURCE — the arithmetic above is the shipped arithmetic
    // =============================================================================================

    /**
     * THE SOLVE STEP IS IN THE PRODUCT. Without this, every case above measures a PHP model of a
     * repair that could have been reverted, which is the way a ratchet passes for the wrong reason.
     */
    public function test_premise_the_layout_solves_the_ink_when_both_candidates_miss_aa(): void
    {
        $layout = $this->sourceWithoutComments(self::LAYOUT);

        $this->assertMatchesRegularExpression(
            '/var onbrand = ratio\(WHITE, rgb\) >= ratio\(INK, rgb\) \? WHITE : INK;/',
            $layout,
            'the chooser no longer starts from the measured better of the two candidates.'
        );
        $this->assertMatchesRegularExpression(
            '/if \(ratio\(onbrand, rgb\) < ' . preg_quote((string) self::AA, '/') . '\)/',
            $layout,
            'the layout no longer checks whether the ink it chose actually clears AA, so a brand '
            . 'in the band is handed the better of two failures again.'
        );
        $this->assertMatchesRegularExpression(
            '/onbrand = INK\.map\(function \(v\) \{ return Math\.round\(v \* \(steps - k\) \/ steps\); \}\);/',
            $layout,
            'the solve step no longer darkens the near-black towards black. Lifting it towards '
            . 'white is the wrong direction on a mid-tone fill — white is already the other '
            . 'candidate and it has lost.'
        );
        $this->assertMatchesRegularExpression(
            "/setProperty\('--ss-onbrand', hexOf\(onbrand\)\)/",
            $layout,
            'the chosen ink is no longer written as a hex, so the resolved-ink model in '
            . 'SharedChromeBrandInkContrastTest compares a hex against something else.'
        );
    }

    /**
     * AND IT READS EVERY SHAPE THE RULE ACCEPTS. Each assertion names the shape that used to fall
     * through to the early return, because a count would not say which one came back.
     */
    public function test_premise_the_layout_reads_every_shape_a_stored_colour_can_take(): void
    {
        $layout = $this->sourceWithoutComments(self::LAYOUT);

        $this->assertMatchesRegularExpression(
            '#/\^\[0-9a-f\]\{3,4\}\$/i#',
            $layout,
            'the four-digit hex arm is gone; `#abcd` returns early again and the CSS fallback paints.'
        );
        $this->assertMatchesRegularExpression(
            '#/\^\[0-9a-f\]\{8\}\$/i#',
            $layout,
            'the eight-digit hex arm is gone.'
        );
        $this->assertMatchesRegularExpression(
            "/indexOf\('%'\) >= 0 \? n \* 2\.55 : n/",
            $layout,
            'percentage components are no longer converted, so `rgb(95%, 95%, 90%)` is read as the '
            . 'channels 95, 95, 90 — a near-black brand — and white is chosen for a near-white fill.'
        );
        $this->assertMatchesRegularExpression(
            "/getContext\('2d'\)/",
            $layout,
            'the canvas normalisation is gone, so a colour NAME matches nothing and the script '
            . 'returns, leaving the CSS fallback `#fff` on a fill nobody measured.'
        );
        $this->assertMatchesRegularExpression(
            '/Math\.min\(255, Math\.max\(0, Math\.round\(v\)\)\)/',
            $layout,
            'channels are no longer clamped, so `rgb(300, 0, 0)` — a value the rule accepts and CSS '
            . 'clamps when it paints — puts the luminance above 1 and picks the ink for a colour '
            . 'that does not exist.'
        );
        $this->assertMatchesRegularExpression(
            '/rgb\.length !== 3/',
            $layout,
            'the component count is no longer checked; a space-separated `rgb()` yields one '
            . 'component, whose missing neighbours make every ratio NaN and every comparison false.'
        );
    }

    // =============================================================================================
    //  THE SHIPPED CONSTANTS AND THE MODEL THAT RUNS THEM
    // =============================================================================================

    /** The near-black candidate, read from the layout rather than restated here. */
    private function shippedInk(): array
    {
        if (isset(self::$shipped['ink'])) {
            return self::$shipped['ink'];
        }

        preg_match(
            '/var INK = \[\s*(\d+),\s*(\d+),\s*(\d+)\s*\]/',
            $this->layout(),
            $m
        );
        $this->assertCount(4, $m, 'the layout no longer declares the near-black candidate.');

        return self::$shipped['ink'] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    }

    /** The layout's code, read and stripped once per process. */
    private function layout(): string
    {
        return self::$shipped['layout'] ??= $this->sourceWithoutComments(self::LAYOUT);
    }

    /** How many steps the solve takes from the near-black to black. */
    private function shippedSteps(): int
    {
        if (isset(self::$shipped['steps'])) {
            return self::$shipped['steps'];
        }

        preg_match('/var steps = (\d+);/', $this->layout(), $m);
        $this->assertCount(2, $m, 'the layout no longer declares the solve step count.');

        return self::$shipped['steps'] = (int) $m[1];
    }

    /** The two grounds the brand-as-text arms measure against. */
    private function shippedGrounds(): array
    {
        $layout = $this->layout();

        preg_match('/var PAGE = \[\s*(\d+),\s*(\d+),\s*(\d+)\s*\]/', $layout, $p);
        preg_match('/var DARK_SURFACE = \[\s*(\d+),\s*(\d+),\s*(\d+)\s*\]/', $layout, $d);
        $this->assertCount(4, $p, 'the light page ground is gone.');
        $this->assertCount(4, $d, 'the dark card ground is gone.');

        return [
            [(int) $p[1], (int) $p[2], (int) $p[3]],
            [(int) $d[1], (int) $d[2], (int) $d[3]],
        ];
    }

    /** The ten `theme-N` presets and the colour the platform itself ships. */
    private function shippedBrands(): array
    {
        $css = (string) preg_replace(
            '#/\*.*?\*/#s',
            '',
            (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/css/style.css')
        );

        preg_match_all('/\.theme-(\d+)\s*\{[^}]*--theme-color:\s*(#[0-9a-fA-F]{3,6})/s', $css, $m, PREG_SET_ORDER);
        $brands = [];

        foreach ($m as $hit) {
            $brands['theme-' . $hit[1]] = $hit[2];
        }

        $this->assertCount(10, $brands, 'the host stylesheet no longer ships exactly ten presets.');
        $brands['platform default'] = \App\Support\Branding\StoreSyriaBrand::CHROME_DEFAULT;

        return $brands;
    }

    /** THE SHIPPED FIRST ARM, as PHP: the better candidate, then the solve when it misses AA. */
    private function chosenInk(array $brand): array
    {
        $white = [255, 255, 255];
        $ink = $this->shippedInk();
        $chosen = $this->ratio($white, $brand) >= $this->ratio($ink, $brand) ? $white : $ink;

        if ($this->ratio($chosen, $brand) >= self::AA) {
            return $chosen;
        }

        $steps = $this->shippedSteps();

        for ($k = 0; $k <= $steps; $k++) {
            $chosen = array_map(
                static fn (int $v): int => (int) round($v * ($steps - $k) / $steps),
                $ink
            );

            if ($this->ratio($chosen, $brand) >= self::AA) {
                break;
            }
        }

        return $chosen;
    }

    /** The same arm in the one variable it reads: the luminances of every candidate it can pick. */
    private function candidateLuminances(): array
    {
        $ink = $this->shippedInk();
        $steps = $this->shippedSteps();
        $ladder = [];

        for ($k = 0; $k <= $steps; $k++) {
            $ladder[] = $this->luminance(array_map(
                static fn (int $v): int => (int) round($v * ($steps - $k) / $steps),
                $ink
            ));
        }

        return ['white' => $this->luminance([255, 255, 255]), 'ink' => $ladder[0], 'ladder' => $ladder];
    }

    private function ratioOfChosenInk(float $brand, array $candidates): float
    {
        $white = $this->ratioOf($candidates['white'], $brand);
        $ink = $this->ratioOf($candidates['ink'], $brand);
        $chosen = $white >= $ink ? $white : $ink;

        if ($chosen >= self::AA) {
            return $chosen;
        }

        foreach ($candidates['ladder'] as $luminance) {
            $chosen = $this->ratioOf($luminance, $brand);

            if ($chosen >= self::AA) {
                break;
            }
        }

        return $chosen;
    }

    /** THE SHIPPED SECOND ARM: darken towards black until the light page clears. */
    private function darkenedToClear(array $brand, array $page): array
    {
        $text = $brand;

        for ($scale = 1.0; $scale > 0.05; $scale -= 0.02) {
            $text = array_map(static fn (int $v): int => (int) round($v * $scale), $brand);

            if ($this->ratio($text, $page) >= self::AA) {
                break;
            }
        }

        return $text;
    }

    /** THE SHIPPED THIRD ARM: lift towards white until the dark card clears. */
    private function liftedToClear(array $brand, array $surface): array
    {
        $text = $brand;

        for ($lift = 0.0; $lift <= 1; $lift += 0.02) {
            $text = array_map(static fn (int $v): int => (int) round($v + (255 - $v) * $lift), $brand);

            if ($this->ratio($text, $surface) >= self::AA) {
                break;
            }
        }

        return $text;
    }

    private function rgb(string $hex): array
    {
        $hex = ltrim(trim($hex), '#');

        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        $this->assertSame(6, strlen($hex), "cannot read `{$hex}` as a colour.");

        return [
            (int) hexdec(substr($hex, 0, 2)),
            (int) hexdec(substr($hex, 2, 2)),
            (int) hexdec(substr($hex, 4, 2)),
        ];
    }

    private function luminance(array $rgb): float
    {
        if (self::$channel === []) {
            for ($v = 0; $v < 256; $v++) {
                $s = $v / 255;
                self::$channel[$v] = $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
            }
        }

        return 0.2126 * self::$channel[$rgb[0]] + 0.7152 * self::$channel[$rgb[1]] + 0.0722 * self::$channel[$rgb[2]];
    }

    private function ratio(array $a, array $b): float
    {
        return $this->ratioOf($this->luminance($a), $this->luminance($b));
    }

    private function ratioOf(float $a, float $b): float
    {
        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }
}
