<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * P01-G8 — THE RENDERED-PAGE TEXT-CONTRAST FINDINGS, MADE DURABLE WITHOUT A BROWSER.
 * =================================================================================================
 *
 * §G step 8 asks for the storefront *"contrast-checked"* in Arabic (RTL) and English (LTR) on
 * RENDERED pages. `tests/Support/bin/measure-storefront-text-contrast-live.cjs` is that
 * measurement: 42 captures (7 pages x 3 themes x 2 directions) x 2 appearances, 2,404 text runs,
 * 2,078 of them decidable by a colour-only instrument, **30 below the WCAG 1.4.3 floor**.
 *
 * THAT HARNESS CANNOT RUN IN CI -- it needs Chromium and a `php artisan test` subprocess -- so the
 * figures it produced would decay silently. This file is what stops that: it pins the SOURCE each
 * finding came from and recomputes the ratio in PHP, so a lane that changes one of those colours
 * reddens here and has to re-measure rather than discovering the drift in a browser session nobody
 * runs.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE TWO FINDINGS, AND WHY THEY ARE PINNED RATHER THAN FIXED
 * -------------------------------------------------------------------------------------------------
 *
 * **A. THE NOTIFIER BODY — 24 of the 30, on every theme, both directions, both appearances.**
 * `public/assets/css/plugins/notifier.css` sets `color:#999` on `.notifier-container` and
 * `background:#fff` on `.notifier`, and `.notifier-body` is 13px — so 2.85:1 against a 4.5:1 floor.
 * This is the component EVERY storefront error and success message uses (`show_toastr`), so it is
 * an error a shopper cannot read, and it is theme- and appearance-independent because the
 * stylesheet is.
 *
 * NOT FIXED HERE, and the reason is scope rather than doubt: that file is a bundled plugin
 * stylesheet shared with the merchant panel, so changing `#999` is a cross-surface visual change,
 * and this repository's own pattern for that is an override layer
 * (`public/css/storefront-appearance.css` exists for exactly this) plus a both-directions,
 * both-appearances re-measurement. That is a design-system change with its own verification, not a
 * one-line edit to smuggle into a measurement task.
 *
 * **B. THE PRODUCT PAGE'S "Description" TAB — 6 of the 30, and the asymmetry is the interesting
 * part.** Each theme paints that tab's label in its OWN `--primary-color` as INK on the page
 * background:
 *
 *     stylique   #f8796c  2.64:1   fails in LIGHT
 *     greentic   #39843c  3.08:1   fails in DARK
 *     techzonix  #9952e0  3.14:1   fails in DARK
 *
 * A single total would have said "6 failures" and hidden that the themes fail in DIFFERENT
 * appearances, which is precisely what the harness's by-subject table exists to prevent.
 *
 * AND THE THEMES' OWN STYLESHEETS ALREADY DOCUMENT THE RATIO. `main-style.css` carries
 * `#ffffff on #f8796c = 2.64:1   AA for normal text needs 4.5:1` for stylique — the same number
 * this file recomputes, because contrast is symmetric. So the pair was known to fail as a
 * background-and-ink pair; what nobody had measured is that the product page uses it the other way
 * round, as INK on the page, where the same ratio applies and the same floor is missed.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS FILE DOES NOT CLAIM
 * -------------------------------------------------------------------------------------------------
 *  - It is NOT the measurement. It pins the inputs the measurement used. The measurement is the
 *    harness, and `docs/development/phase-1/PHASE-01-G8-CONTRAST-EVIDENCE.md` records its output.
 *  - It says NOTHING about text painted over an image. 326 of the 2,404 readings are undecidable by
 *    a colour-only instrument -- `getComputedStyle` cannot see an image's pixels -- and 22 of the
 *    harness's FIRST 50 findings were exactly that mistake, reported as "white on white, 1:1" for a
 *    caption sitting on a category photograph. Those are declared, not counted.
 */
final class StorefrontTextContrastFindingsTest extends TestCase
{
    use StripsSourceComments;

    /** WCAG 2.1 AA 1.4.3 for normal text. Both findings are normal text at their measured sizes. */
    private const FLOOR = 4.5;

    /**
     * FINDING B's three colours, with the ratio the browser measured against the page background
     * each theme paints behind that tab.
     *
     * THE BACKGROUND IS THE MEASURED ONE, READ OUT OF THE HARNESS, NOT GUESSED — and that
     * distinction cost two red cases before it was respected. The first version of this table
     * invented `#15181d` and `#1a1d23` for the two dark themes from what their stylesheets
     * discuss, and the recomputation came out 3.85:1 and 3.73:1 against measured 3.08 and 3.14.
     * The harness had been printing each element's OWN `background-color` — `rgba(0,0,0,0)` for
     * every finding — so the composited value was not in the report to read. It prints the
     * composited pair now, which is what the ratio is computed from and therefore what a reader
     * needs. Both dark themes composite to the same canvas, `#262b33`.
     *
     * Pinning the PAIR rather than the ink alone is what makes the recomputation meaningful.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: float, 4: string}>
     */
    public static function brandInkPairs(): array
    {
        return [
            'stylique light' => ['themes/stylique/assets/css/main-style.css', '#f8796c', '#ffffff', 2.64, 'light'],
            'greentic dark' => ['themes/greentic/assets/css/main-style.css', '#39843c', '#262b33', 3.08, 'dark'],
            'techzonix dark' => ['themes/techzonix/assets/css/main-style.css', '#9952e0', '#262b33', 3.14, 'dark'],
        ];
    }

    /**
     * THE PREMISE: this file's arithmetic is the harness's arithmetic.
     *
     * Without it, every figure below could be self-consistently wrong. The control is stylique's
     * OWN stylesheet comment, which states `#ffffff on #f8796c = 2.64:1` — a number written by
     * somebody else, from a different instrument, which this implementation has to reproduce.
     */
    public function test_premise_the_ratio_this_file_computes_reproduces_a_figure_it_did_not_write(): void
    {
        $this->assertSame(2.64, round($this->contrast('#ffffff', '#f8796c'), 2),
            'this file\'s contrast arithmetic does not reproduce the figure stylique\'s own '
            . 'stylesheet states, so none of the assertions below mean anything');

        /* And the two ends of the scale, so a formula that returned a constant would be caught. */
        $this->assertSame(21.0, round($this->contrast('#000000', '#ffffff'), 2));
        $this->assertSame(1.0, round($this->contrast('#777777', '#777777'), 2));
    }

    /** FINDING A, pinned at its source. */
    public function test_finding_a_the_notifier_body_text_still_fails_aa_on_white(): void
    {
        $css = (string) file_get_contents(base_path('public/assets/css/plugins/notifier.css'));

        $this->assertStringContainsString('.notifier-container{', $css,
            'the notifier plugin stylesheet no longer declares `.notifier-container`, so this '
            . 'finding\'s source has moved and the browser measurement must be re-run');

        $this->assertMatchesRegularExpression('/\.notifier-container\{[^}]*color:#999/', $css,
            'the notifier container\'s `color:#999` is gone. If that is a FIX, re-run '
            . 'tests/Support/bin/measure-storefront-text-contrast-live.cjs and replace this '
            . 'assertion with the new measured pair — do not simply delete it, because 24 of the '
            . '30 rendered-page findings were this one colour.');

        $this->assertMatchesRegularExpression('/\.notifier\{[^}]*background:#fff/', $css,
            'the notifier panel\'s white background is gone, so the pair this finding is about has '
            . 'changed on the other side');

        $ratio = $this->contrast('#999999', '#ffffff');

        $this->assertLessThan(
            self::FLOOR,
            $ratio,
            'the notifier body now CLEARS the AA floor at ' . round($ratio, 2) . ':1. That is good '
            . 'news and this test must be rewritten to assert the pass, with the browser harness '
            . 're-run to confirm it on rendered pages rather than in this arithmetic alone.'
        );

        $this->assertSame(2.85, round($ratio, 2),
            'the measured ratio has moved from the 2.85:1 recorded by the rendered-page harness');
    }

    /** FINDING B, one case per theme, each with its own appearance. */
    #[DataProvider('brandInkPairs')]
    public function test_finding_b_each_themes_brand_ink_still_fails_aa_on_its_own_page(
        string $stylesheet,
        string $ink,
        string $page,
        float $measured,
        string $appearance
    ): void {
        $css = $this->sourceWithoutComments($stylesheet);

        $this->assertStringContainsString('--primary-color: ' . $ink, $css,
            $stylesheet . ' no longer declares `--primary-color: ' . $ink . '`. COMMENTS ARE '
            . 'STRIPPED before this check, because all three of these stylesheets discuss their own '
            . 'contrast ratios in prose and a census that read the prose would pass with the token '
            . 'deleted — the trap CLAUDE.md records eight times.');

        $ratio = $this->contrast($ink, $page);

        $this->assertSame($measured, round($ratio, 2),
            'the ' . $appearance . '-appearance pair ' . $ink . ' on ' . $page . ' now computes '
            . round($ratio, 2) . ':1 where the browser measured ' . $measured . ':1');

        $this->assertLessThan(self::FLOOR, $ratio,
            'this pair now clears AA, which is good news: re-run the rendered-page harness and '
            . 'rewrite this case to assert the pass.');
    }

    /** The harness itself must still exist and still declare what it measures. */
    public function test_the_rendered_page_harness_is_still_present_and_still_names_its_scope(): void
    {
        $path = 'tests/Support/bin/measure-storefront-text-contrast-live.cjs';

        $this->assertFileExists(base_path($path),
            'the rendered-page measurement is gone, and this file only pins its INPUTS — without '
            . 'it, P01-G8 has no measurement at all');

        $source = (string) file_get_contents(base_path($path));

        foreach (['APPEARANCES', 'undecidable', 'plantKnownBad', 'makeSettler'] as $limb) {
            $this->assertStringContainsString($limb, $source,
                'the harness no longer carries its `' . $limb . '` limb. Each one is a way the '
                . 'measurement would otherwise lie: one appearance only, an image counted as a '
                . 'colour, an instrument gone quiet, or a moving page.');
        }
    }

    // ---------------------------------------------------------------------------------------------

    /** WCAG 2.1 relative luminance and contrast — the same formula the harness uses. */
    private function contrast(string $a, string $b): float
    {
        $l = [$this->luminance($a), $this->luminance($b)];
        rsort($l);

        return ($l[0] + 0.05) / ($l[1] + 0.05);
    }

    private function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');

        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        $channel = static function (int $value): float {
            $s = $value / 255;

            return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel((int) hexdec(substr($hex, 0, 2)))
            + 0.7152 * $channel((int) hexdec(substr($hex, 2, 2)))
            + 0.0722 * $channel((int) hexdec(substr($hex, 4, 2)));
    }
}
