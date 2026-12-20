<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * P2.5-WAVE-4 (shell hygiene) — the merchant button focus ring is brand blue, not pre-rebrand magenta.
 * ================================================================================================
 *
 * `public/css/custom-color.css` (the merchant-default `body.custom-color` sheet, on every merchant
 * screen) set `--bs-btn-focus-shadow-rgb: 146, 44, 136` — the WorkDo pre-rebrand MAGENTA. Bootstrap
 * draws the keyboard focus ring on every `.btn` from that triple
 * (`box-shadow: 0 0 0 .25rem rgba(var(--bs-btn-focus-shadow-rgb), .5)`), so every focused button on
 * every merchant screen haloed magenta — an accessibility affordance in a colour the product
 * retired.
 *
 * A focus ring must stay a visible COLOUR (so it cannot take the hueless `--ss-shadow-md` the sidebar
 * glow took), and `--color-customColor` may be a gradient and so cannot provide an rgb triple. The
 * brand value is the design system's own blue, `--ss-blue-600 = #335da8 = rgb(51, 93, 168)` — "THE
 * LOGO'S OWN BLUE" per the DS — written here as the literal triple Bootstrap's `rgba(var(...), .5)`
 * needs. The ring mechanism is unchanged; only its hue moves from magenta to the brand.
 *
 * THE SHEET DECLARES THE RING TWICE AND LIVE VERIFICATION IS WHY THIS TEST CATCHES BOTH. The first
 * fix touched only the `.btn-outline-primary` block (`146, 44, 136`); a Playwright computed-style
 * probe then read a real `.btn-primary` ring as `162, 76, 154` — a SECOND pre-rebrand tint in the
 * more-specific `.btn-primary` block, which is the one that actually paints the primary CTA. So the
 * final assertion is not "magenta is gone" but "EVERY `--bs-btn-focus-shadow-rgb` in the sheet is
 * the brand blue", which cannot be satisfied by leaving a sibling tint behind.
 */
class MerchantButtonFocusRingIsBrandTest extends TestCase
{
    private const SHEET = 'public/css/custom-color.css';
    private const DS = 'public/css/store-syria-ds.css';

    /** PREMISE. The brand blue this slice hard-codes is the DS's declared logo blue. */
    public function test_the_brand_blue_is_declared_in_the_design_system(): void
    {
        $this->assertMatchesRegularExpression(
            '/--ss-blue-600:\s*#335da8\b/i',
            $this->read(self::DS),
            'The DS brand blue --ss-blue-600 is no longer #335da8, so the focus-ring rgb 51, 93, 168 '
                . 'is no longer justified as the brand.'
        );
    }

    public function test_the_focus_ring_is_not_the_pre_rebrand_magenta(): void
    {
        $this->assertStringNotContainsString(
            '--bs-btn-focus-shadow-rgb: 146, 44, 136',
            $this->read(self::SHEET),
            'The merchant button focus ring is still the pre-rebrand magenta.'
        );
    }

    public function test_the_focus_ring_is_the_brand_blue(): void
    {
        $this->assertStringContainsString(
            '--bs-btn-focus-shadow-rgb: 51, 93, 168',
            $this->read(self::SHEET),
            'The merchant button focus ring is not the brand blue rgb (51, 93, 168 = #335da8).'
        );
    }

    /**
     * EVERY focus-ring declaration in the sheet is the brand blue — not only the first one found.
     * The sheet declares the ring in both the `.btn-primary` and `.btn-outline-primary` blocks, and
     * the primary one is what paints the CTA; a sibling pre-rebrand tint left behind would pass a
     * "magenta is gone" check while still painting the ring off-brand.
     */
    public function test_no_focus_ring_declaration_is_off_brand(): void
    {
        $css = $this->read(self::SHEET);

        preg_match_all('/--bs-btn-focus-shadow-rgb:\s*([^;]+);/', $css, $m);

        $this->assertNotEmpty($m[1], 'The sheet declares no button focus-ring rgb at all.');

        foreach ($m[1] as $value) {
            $this->assertSame(
                '51, 93, 168',
                trim($value),
                'A --bs-btn-focus-shadow-rgb declaration is not the brand blue: "' . trim($value) . '".'
            );
        }
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
