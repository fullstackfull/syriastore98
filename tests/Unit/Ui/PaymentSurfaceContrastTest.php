<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * GAP-664 — THE DPO PAY BUTTON'S TEXT CONTRAST, IN BOTH OF ITS STATES.
 * ================================================================================================
 *
 * MEASURED IN CHROMIUM, not inferred from tokens. `tests/Support/bin/measure-payment-surface-a11y.cjs`
 * walks every text node on all nine payment hand-off documents — both languages, both appearances,
 * `APP_DEBUG=false`, `.phpdebugbar` excluded by ancestor, every semi-transparent layer composited
 * down to an opaque base — and across 36 page loads it returned exactly ONE text-contrast failure,
 * reported four times because the colour does not vary:
 *
 *     dpo/en/light: <button.btn> "Pay"   reads 2.03:1 against a floor of 4.5
 *                                        (rgb(255,255,255) on rgb(84,199,195), 16px/500)
 *     dpo/ar/light: <button.btn> "الدفع"  the same
 *     ...and both again in dark.
 *
 * THE SUBMIT BUTTON OF A PAYMENT FORM, at 2.03:1 against a 4.5:1 floor. WCAG 2.1 SC 1.4.3
 * (Contrast Minimum, AA).
 *
 * THE HOVER STATE FAILS BY EXACTLY THE SAME NUMBER AND THE HARNESS CANNOT SEE IT. `:hover` inverts
 * to `color: #54C7C3` on `background-color: #ffffff` — and white-on-teal and teal-on-white are the
 * SAME ratio, 2.03:1, because a contrast ratio is symmetric. A rendered-DOM walk measures the
 * resting state only, so this test asserts the pair the harness measured AND the pair it structurally
 * cannot reach. That is the reason this file reads CSS rather than deferring entirely to the browser.
 *
 * THE BRAND MARK IS DELIBERATELY UNCHANGED. `#54C7C3` is DPO's teal and the view paints the gateway's
 * logo with it (`.payment-logo svg path { fill: #54C7C3 }`). WCAG 1.4.3 and 1.4.11 both EXEMPT logos
 * and brand marks, so the logo keeps the exact brand colour and only the INTERACTIVE states move — to
 * a darker shade of the same hue (177.9°) at the same saturation (51%), lightness 55% → 32%. The
 * gateway's identity is preserved; its button becomes legible.
 *
 * NOTHING ABOUT WHAT IS SUBMITTED OR CHARGED IS IN THIS CHANGE. A payment view is a money surface;
 * a `background-color` is the one thing in it that is not.
 *
 * WHY A SOURCE TEST AT ALL, when the browser harness is the authority: the harness needs Chromium
 * and a render pass and is not in any CI gate. This is the cheap ratchet that is. The two agree by
 * construction — the pairs below are the pairs the harness read — and if they ever disagree, the
 * harness is right and this file is the thing to re-measure.
 */
class PaymentSurfaceContrastTest extends TestCase
{
    private const DPO = 'resources/views/DPO/pay.blade.php';

    /** WCAG 2.1 SC 1.4.3, normal text. The button is 16px at weight 500, so not large text. */
    private const FLOOR = 4.5;

    /** SC 1.4.11, the visual boundary of a user-interface component. */
    private const NON_TEXT_FLOOR = 3.0;

    /**
     * PREMISE. The declarations this test reasons about are still in the file, and still in the
     * block this test thinks they are in.
     *
     * Keyed on the SELECTOR, never on a line number. `CLAUDE.md` §3: a `\Log::warning` moved from
     * `:2014` to `:2096` — same file, same call — and the ratchet reported it as undocumented. "The
     * entry did not rot; the KEY rotted."
     */
    public function test_premise_the_button_rules_are_still_declared_in_this_view(): void
    {
        $source = $this->read(self::DPO);

        foreach (['.payment-form .btn{', '.payment-form .btn:hover{'] as $selector) {
            $this->assertStringContainsString($selector, $source,
                self::DPO . ': the rule `' . $selector . '` is gone, so the assertions below are '
                . 'about declarations that no longer exist. Re-measure with '
                . 'tests/Support/bin/measure-payment-surface-a11y.cjs and re-point this test.');
        }
    }

    /** The resting state: the text the harness measured at 2.03:1. */
    public function test_the_dpo_pay_button_text_clears_the_contrast_floor_at_rest(): void
    {
        $rule = $this->rule(self::DPO, '.payment-form .btn{');

        $ink = $this->declaration($rule, 'color');
        $fill = $this->declaration($rule, 'background-color');

        $this->assertNotNull($ink, 'the resting rule declares no `color`');
        $this->assertNotNull($fill, 'the resting rule declares no `background-color`');

        $ratio = $this->contrast($ink, $fill);

        $this->assertGreaterThanOrEqual(self::FLOOR, $ratio, sprintf(
            'The DPO Pay button reads %.2f:1 at rest (%s on %s) against a floor of %s. This is the '
            . 'submit button of a payment form. WCAG 2.1 SC 1.4.3.',
            $ratio, $ink, $fill, self::FLOOR));
    }

    /**
     * The hover state, which the browser harness structurally cannot reach — and which fails by
     * the same number as the resting state, because a contrast ratio is symmetric and this rule
     * simply swaps the two colours.
     */
    public function test_the_dpo_pay_button_text_clears_the_contrast_floor_on_hover(): void
    {
        $rule = $this->rule(self::DPO, '.payment-form .btn:hover{');

        $ink = $this->declaration($rule, 'color');
        $fill = $this->declaration($rule, 'background-color');

        $this->assertNotNull($ink, 'the hover rule declares no `color`');
        $this->assertNotNull($fill, 'the hover rule declares no `background-color`');

        $ratio = $this->contrast($ink, $fill);

        $this->assertGreaterThanOrEqual(self::FLOOR, $ratio, sprintf(
            'The DPO Pay button reads %.2f:1 on hover (%s on %s) against a floor of %s. The '
            . 'resting state and the hover state swap the same two colours, so fixing one and not '
            . 'the other leaves the identical failure behind a pointer.',
            $ratio, $ink, $fill, self::FLOOR));
    }

    /**
     * SC 1.4.11. On hover the fill becomes white, so the only thing identifying the button as a
     * button is its border — which must itself clear 3:1 against that white.
     */
    public function test_the_dpo_pay_button_border_identifies_it_on_hover(): void
    {
        $rule = $this->rule(self::DPO, '.payment-form .btn:hover{');

        $border = $this->declaration($rule, 'border-color');
        $fill = $this->declaration($rule, 'background-color');

        $this->assertNotNull($border, 'the hover rule declares no `border-color`');

        $ratio = $this->contrast($border, $fill);

        $this->assertGreaterThanOrEqual(self::NON_TEXT_FLOOR, $ratio, sprintf(
            'On hover the DPO Pay button fills with %s, so its border (%s) is the only thing that '
            . 'says it is a button — and it reads %.2f:1 against that fill, below SC 1.4.11\'s %s.',
            $fill, $border, $ratio, self::NON_TEXT_FLOOR));
    }

    /**
     * THE BRAND MARK KEEPS THE BRAND COLOUR, asserted so a later "tidy the palette" sweep cannot
     * quietly repaint the gateway's logo. Logos are exempt from 1.4.3 and 1.4.11; this is the line
     * this slice drew, and a line nothing asserts is prose.
     */
    public function test_the_dpo_logo_keeps_the_exact_brand_teal(): void
    {
        $this->assertMatchesRegularExpression(
            '/\.payment-logo\s+svg\s+path\s*\{\s*fill:\s*#54C7C3/i',
            (string) preg_replace('/\s+/', ' ', $this->read(self::DPO)),
            self::DPO . ': the DPO logo no longer carries the brand teal #54C7C3. The interactive '
            . 'states were darkened for SC 1.4.3; the brand mark was deliberately NOT, because '
            . 'WCAG exempts logos. Changing it is a brand decision, not an accessibility one.');
    }

    /**
     * GAP-664 (b) — SC 1.4.11 ON INPUT BOUNDARIES, ON THE FIVE SURFACES THAT STYLED THEM WRONG.
     * =============================================================================================
     *
     * A DIFFERENT CRITERION FROM EVERYTHING ABOVE, and a different question: not "can I read the
     * value" but "can I see where the field is". The browser harness grew a boundary walk for it —
     * every visible input, the composited colour on BOTH sides of every border, the worse side
     * deciding, `.phpdebugbar` excluded by ancestor, `APP_DEBUG=false` — and measured, across the
     * same 36 page loads:
     *
     *     108 of 188 input boundaries below 3:1   BEFORE
     *       0 of 188                              AFTER
     *
     * WHAT THE 108 WERE, by surface and by cause:
     *
     *     plan-cybersource   56   1.49:1   rgb(206,212,218), white on both sides
     *     dpo                20   1.24:1   rgb(231,231,231), the lowest of the nine
     *     plan-powertranz    16   1.49:1   rgb(206,212,218)
     *     storefront-authorizenet  8   NO BORDER ON ANY SIDE, and none within three ancestors
     *     plan-authorizenet        8   the same
     *
     * THE LAST TWO WERE NOT IN THE ROW AND THE INSTRUMENT FOUND THEM. Their expiry field is a
     * `div.expiration.form-control` wrapper holding two bare inputs, and all four of their
     * stylesheet links double the `public/` segment — so every sheet 404s, the wrapper computes
     * `border: none / 0px`, and `.expiration input { border: 0 }` in the inline block removes the
     * user agent's border from the only elements that still had one. Nothing marked the field at
     * all. Worth carrying: `document.styleSheets` still LISTS a failed sheet, with zero rules, so a
     * stylesheet COUNT is not a load check.
     *
     * THE REPLACEMENT IS THE USER AGENT'S OWN BORDER COLOUR, `#767676`, at 4.54:1 on white. It was
     * chosen rather than invented: four of the nine payment surfaces already paint exactly that,
     * because their stylesheets never style the input border, and the row records it at 4.54:1.
     * Matching it makes the whole set consistent instead of adding a fifth border colour, and it
     * removes the oddity where styling the border made a field HARDER to find than not styling it.
     *
     * EACH FIX IS IN ITS OWN VIEW'S `<style>` BLOCK, not in `public/assets/css/style.css`: that
     * sheet is the entire merchant panel and carries the Bootstrap grey at 22 sites, so editing it
     * is a panel-wide change with a different blast radius and different callers to verify.
     *
     * WHY A SOURCE TEST FOR THIS TOO. The browser harness is the authority and is in no CI gate.
     * This is the ratchet that is. Keyed on SELECTORS, never on lines.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function inputBoundaryProvider(): array
    {
        /* view => [selector, property, the colour behind the border, what it measured before] */
        return [
            'plan-cybersource' => [
                'resources/views/plans/cybersourcerequest.blade.php',
                '.payment-form .form-control {', 'border-color', '#ffffff',
            ],
            'plan-powertranz' => [
                'resources/views/plans/Powertranz-planpayment.blade.php',
                '.payment-info-form .payment-inner .form-control{', 'border-color', '#ffffff',
            ],
            'dpo' => [
                self::DPO, 'select, textarea {', 'border', '#ffffff',
            ],
            'storefront-authorizenet' => [
                'resources/views/payment/authorizenet.blade.php',
                '.expiration {', 'border', '#ffffff',
            ],
            'plan-authorizenet' => [
                'resources/views/plans/request.blade.php',
                '.expiration {', 'border', '#ffffff',
            ],
        ];
    }

    /**
     * PREMISE. Each rule is still declared, and still declared ONCE. The base `rule()` reader takes
     * the first match and would silently measure the wrong block if a selector were duplicated.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('inputBoundaryProvider')]
    public function test_premise_each_repaired_boundary_rule_is_declared_exactly_once(
        string $view, string $selector, string $property, string $behind): void
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $this->read($view));
        $css = (string) preg_replace('/\s+/', ' ', $css);

        $this->assertSame(1, substr_count($css, (string) preg_replace('/\s+/', ' ', $selector)),
            $view . ': `' . $selector . '` is not declared exactly once, so the reader below is '
            . 'measuring an arbitrary one of them. Re-point this provider.');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('inputBoundaryProvider')]
    public function test_the_input_boundary_clears_the_non_text_contrast_floor(
        string $view, string $selector, string $property, string $behind): void
    {
        $rule = $this->rule($view, $selector);
        $declared = $this->effectiveDeclaration($rule, $property);

        $this->assertNotNull($declared,
            $view . ': `' . $selector . '` declares no `' . $property . '`, so the field has no '
            . 'boundary this test can measure. SC 1.4.11.');

        $colour = $this->colourIn($declared);

        $this->assertNotNull($colour,
            $view . ': `' . $property . ': ' . $declared . '` names no hex colour. If it moved to '
            . 'a token or a named colour, measure it in the browser harness instead.');

        $ratio = $this->contrast($colour, $behind);

        $this->assertGreaterThanOrEqual(self::NON_TEXT_FLOOR, $ratio, sprintf(
            '%s: the input boundary reads %.2f:1 (%s against %s) below SC 1.4.11\'s %s. This is '
            . 'the visual boundary of a card-entry field on a payment form — the thing that says '
            . 'where to type. Re-measure with tests/Support/bin/measure-payment-surface-a11y.cjs, '
            . 'whose boundary walk reported 108 of 188 below the floor before this was fixed.',
            $view, $ratio, $colour, $behind, self::NON_TEXT_FLOOR));
    }

    /**
     * THE BRAND TEAL IS STILL THE FOCUS COLOUR AND THE LOGO. The resting border went neutral; the
     * focused state must stay distinguishable by hue as well as by contrast, and a palette sweep
     * must not quietly turn DPO's whole form grey.
     */
    public function test_the_dpo_focus_border_keeps_the_gateway_accent(): void
    {
        $rule = $this->rule(self::DPO, '.payment-form .form-control:focus {');

        $this->assertSame('#287B78', (string) $this->colourIn(
            (string) $this->effectiveDeclaration($rule, 'border-color')),
            self::DPO . ': the focused field no longer carries the gateway accent. The RESTING '
            . 'border was made neutral for SC 1.4.11; the focused one is what tells a payer which '
            . 'field they are in, and hue is half of that signal.');
    }

    /* ======================================================== the instrument's self-test ======= */

    /**
     * The arithmetic, against the figures the browser harness independently produced in Chromium.
     * Without this, a sign error in `luminance()` would make every assertion above pass.
     */
    public function test_the_contrast_arithmetic_agrees_with_the_browser_harness(): void
    {
        /* The exact pair the harness reported, to the 2dp it printed. */
        $this->assertSame('2.03', sprintf('%.2f', $this->contrast('#ffffff', '#54C7C3')));

        /* Symmetric, which is why the hover state fails by the same number. */
        $this->assertSame('2.03', sprintf('%.2f', $this->contrast('#54C7C3', '#ffffff')));

        /* The two ends of the scale. */
        $this->assertSame('21.00', sprintf('%.2f', $this->contrast('#000000', '#ffffff')));
        $this->assertSame('1.00', sprintf('%.2f', $this->contrast('#abcdef', '#abcdef')));
    }

    /* ============================================================== the CSS reader ============= */

    /** The declaration block for a selector, from the view's own inline `<style>`. */
    private function rule(string $view, string $selector): string
    {
        /* CSS comments stripped: `CLAUDE.md` §3 records a census satisfied by a CSS comment that
           recorded what a draft had used. */
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $this->read($view));
        $css = (string) preg_replace('/\s+/', ' ', $css);

        $needle = (string) preg_replace('/\s+/', ' ', $selector);
        $at = strpos($css, $needle);

        $this->assertNotFalse($at, $view . ': no rule `' . $selector . '`');

        $open = $at + strlen($needle);
        $close = strpos($css, '}', $open);

        $this->assertNotFalse($close, $view . ': the rule `' . $selector . '` is never closed');

        return substr($css, $open, $close - $open);
    }

    /** One property's value from a declaration block, or null. Shorthands are not unpacked. */
    private function declaration(string $rule, string $property): ?string
    {
        if (preg_match('/(?:^|;)\s*' . preg_quote($property, '/') . '\s*:\s*([^;]+)/i',
            $rule, $matches)) {
            return trim($matches[1]);
        }

        return null;
    }

    /**
     * THE LAST declaration of a property in a block, which is the one the browser uses.
     *
     * NOT the first, and that is a real trap rather than pedantry: `DPO/pay`'s field rule declares
     * `border` TWICE — `1px solid transparent` and then the real one — so a reader that took the
     * first would assert against a declaration the cascade discards and pass on a broken value.
     */
    private function effectiveDeclaration(string $rule, string $property): ?string
    {
        if (preg_match_all('/(?:^|;)\s*' . preg_quote($property, '/') . '\s*:\s*([^;]+)/i',
            $rule, $matches) < 1) {
            return null;
        }

        return trim((string) end($matches[1]));
    }

    /** The first hex colour in a declaration value, so a shorthand can be measured. */
    private function colourIn(string $value): ?string
    {
        return preg_match('/#([0-9a-f]{3}|[0-9a-f]{6})\b/i', $value, $m) ? $m[0] : null;
    }

    private function contrast(string $a, string $b): float
    {
        $first = $this->luminance($a);
        $second = $this->luminance($b);

        return (max($first, $second) + 0.05) / (min($first, $second) + 0.05);
    }

    /** WCAG 2.1 relative luminance of a `#rgb` or `#rrggbb` colour. */
    private function luminance(string $colour): float
    {
        $hex = ltrim(trim($colour), '#');

        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        $this->assertMatchesRegularExpression('/^[0-9a-f]{6}$/i', $hex,
            'not a hex colour this test can measure: ' . $colour . '. If the view moved to a '
            . 'token, a function or a named colour, measure it in the browser harness instead.');

        $channel = static function (int $value): float {
            $srgb = $value / 255;

            return $srgb <= 0.03928 ? $srgb / 12.92 : (($srgb + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel((int) hexdec(substr($hex, 0, 2)))
            + 0.7152 * $channel((int) hexdec(substr($hex, 2, 2)))
            + 0.0722 * $channel((int) hexdec(substr($hex, 4, 2)));
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
