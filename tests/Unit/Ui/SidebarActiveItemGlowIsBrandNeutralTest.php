<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * P2.5-WAVE-4 (shell hygiene) — the active sidebar item's glow is not pre-rebrand magenta.
 * ================================================================================================
 *
 * `public/css/custom-color.css` is the merchant-default sheet (`body.custom-color`, set by
 * `layouts/app.blade.php`, so it reaches every merchant screen). The active/hovered sidebar item
 * takes its BACKGROUND from the store's own `--color-customColor` — correct — but its drop-shadow
 * was frozen at `rgba(146, 44, 136, 0.3)`, the WorkDo pre-rebrand MAGENTA, so every store, whatever
 * brand colour it chose, got a magenta halo under its active navigation item.
 *
 * `--color-customColor` cannot feed the shadow: it is produced by `StoreColour::forCss()` and may
 * be a GRADIENT, not a colour, so there is no rgb to build an rgba glow from. The brand-correct
 * replacement is therefore the design system's colour-neutral elevation token `--ss-shadow-md`
 * (declared at `:root` in `store-syria-ds.css` with a dark-mode variant), which carries no hue and
 * adapts to dark mode on its own. The item's coloured background is untouched.
 *
 * This ratchet targets THIS rule only. Two other pre-rebrand magenta sites remain in this sheet
 * (the `--bs-btn-focus-shadow-rgb` focus ring at :91, which must stay a visible COLOUR and so wants
 * the brand rgb rather than a neutral shadow, and a 4%-magenta stripe tint at :226), plus several
 * in `custom.css`; those are a separate slice with their own per-element verification and are not
 * asserted here.
 */
class SidebarActiveItemGlowIsBrandNeutralTest extends TestCase
{
    private const SHEET = 'public/css/custom-color.css';
    private const DS = 'public/css/store-syria-ds.css';

    /** PREMISE. The elevation token the fix points at is actually declared. */
    public function test_the_elevation_token_is_declared_in_the_design_system(): void
    {
        $this->assertMatchesRegularExpression(
            '/--ss-shadow-md\s*:/',
            $this->read(self::DS),
            '--ss-shadow-md is gone from the design system, so the sidebar glow has nothing to use.'
        );
    }

    public function test_the_active_item_glow_uses_the_design_system_shadow(): void
    {
        $css = $this->read(self::SHEET);

        // The active/hover sidebar item's drop-shadow is the design-system elevation, not a hue.
        $this->assertStringContainsString(
            'box-shadow: var(--ss-shadow-md);',
            $css,
            'The active sidebar item no longer uses the design-system elevation token for its glow.'
        );
    }

    public function test_the_active_item_glow_is_not_the_pre_rebrand_magenta(): void
    {
        $css = $this->read(self::SHEET);

        // The specific frozen-magenta drop-shadow must be gone from the active-item rule.
        $this->assertStringNotContainsString(
            'box-shadow: 0 5px 7px -1px rgba(146, 44, 136, 0.3)',
            $css,
            'The pre-rebrand magenta glow is still on the active sidebar item.'
        );
    }

    /** The item's coloured background must still be the store's own colour, not touched by this slice. */
    public function test_the_active_item_background_is_still_the_store_colour(): void
    {
        $this->assertStringContainsString(
            'var(--color-customColor)',
            $this->read(self::SHEET),
            'The active item no longer fills with the store colour, which this slice must not change.'
        );
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
