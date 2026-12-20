<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * P2.5-WAVE-4 (shell hygiene) — the active pagination pill keeps a visible boundary in dark mode.
 * ================================================================================================
 *
 * The active page number (`.page-item.active .page-link`) fills with the store's own
 * `--color-customColor` (`custom-color.css`). Its white label is 6.418:1 on that fill, so the
 * ACTIVE STATE itself is perceivable — but the pill's BOUNDARY is the fill against the page behind
 * it, and in dark mode a dark-ish store colour collapses that non-text contrast below the WCAG
 * 1.4.11 floor of 3:1. MEASURED live on `/order` in dark mode with the store colour at the brand
 * blue `#335da8`: fill `#335da8` against the dark page `#292a33` = 2.221:1, so the pill reads as
 * borderless. Light mode is 6.418:1 and needs nothing; this is dark-only.
 *
 * `--color-customColor` cannot be lightened to repair this (it may be a gradient, and it is the
 * thing being bounded), so the fix is store-colour INDEPENDENT: a hueless neutral ring in dark
 * mode only, drawn with a box-shadow so there is no layout shift. `--ss-grey-400` (#888c93) clears
 * 3:1 against both dark page grounds the pager sits on (4.221:1 on #292a33, 4.673:1 on #1c232f),
 * so the boundary is visible whatever colour, or gradient, the store chose. The rule is carried in
 * BOTH custom.css and rtl-custom.css: the RTL sheet REPLACES custom.css in RTL (which is why the
 * inactive-number rule beside it is duplicated too), so a single copy would leave Arabic merchants
 * with the borderless pill — measured. The brand fill and the white label are untouched.
 */
class MerchantActivePagerPillHasDarkRingTest extends TestCase
{
    private const DARK = 'public/css/custom.css';
    private const DARK_RTL = 'public/css/rtl-custom.css';
    private const FILL = 'public/css/custom-color.css';
    private const DS = 'public/css/store-syria-ds.css';

    /** PREMISE. The neutral token the ring uses is actually declared in the design system. */
    public function test_the_neutral_ring_token_is_declared(): void
    {
        $this->assertMatchesRegularExpression(
            '/--ss-grey-400\s*:/',
            $this->read(self::DS),
            '--ss-grey-400 is gone from the design system, so the pager ring has nothing hueless to use.'
        );
    }

    /** PREMISE. The active pill still fills with the store colour — this slice must not change that. */
    public function test_the_active_pill_still_fills_with_the_store_colour(): void
    {
        $this->assertMatchesRegularExpression(
            '/\.page-item\.active\s+\.page-link\s*\{[^}]*background:\s*var\(--color-customColor\)/s',
            $this->read(self::FILL),
            'The active pill no longer fills with the store colour, which this slice must not touch.'
        );
    }

    /**
     * BOTH sheets must carry the ring — rtl-custom.css replaces custom.css in RTL.
     * @dataProvider sheets
     */
    public function test_the_active_pill_gets_a_neutral_ring_in_dark_mode(string $sheet): void
    {
        $this->assertMatchesRegularExpression(
            '/html\[data-ss-theme="dark"\][^{]*\.page-item\.active[^{]*\.page-link\s*\{[^}]*box-shadow:[^}]*var\(--ss-grey-400\)/s',
            $this->declarations($sheet),
            "The active pagination pill has no neutral dark-mode ring in {$sheet}, so its boundary can fall below 3:1."
        );
    }

    /**
     * The dark-mode ring must be hueless — never the store colour (defeats the purpose) or the magenta.
     * @dataProvider sheets
     */
    public function test_the_dark_ring_rule_is_not_off_brand(string $sheet): void
    {
        $css = $this->declarations($sheet);

        if (! preg_match('/html\[data-ss-theme="dark"\][^{]*\.page-item\.active[^{]*\.page-link\s*\{([^}]*)\}/s', $css, $m)) {
            $this->fail("The dark-mode active-pill rule is missing from {$sheet}, so there is nothing to vet.");
        }
        $body = $m[1];

        $this->assertStringNotContainsString(
            '--color-customColor',
            $body,
            "The dark-mode active-pill ring in {$sheet} uses the store colour, which cannot guarantee a 3:1 boundary."
        );
        $this->assertDoesNotMatchRegularExpression(
            '/146\s*,\s*44\s*,\s*136|#922c88/i',
            $body,
            "The dark-mode active-pill ring in {$sheet} carries pre-rebrand magenta."
        );
    }

    public static function sheets(): array
    {
        return ['ltr sheet' => [self::DARK], 'rtl sheet' => [self::DARK_RTL]];
    }

    private function declarations(string $relative): string
    {
        return (string) preg_replace('#/\*.*?\*/#s', '', $this->read($relative));
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
