<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * P2.5-WAVE-4 (shell hygiene) — the merchant code-block stripe is not pre-rebrand magenta.
 * ================================================================================================
 *
 * `public/css/custom-color.css` is the merchant-default sheet (`body.custom-color`), so every rule
 * in it reaches every merchant screen. A Prism-highlighted code block
 * (`pre[class*="language-"] > code`) takes its left border from the store's own
 * `--color-customColor` — correct — but its alternating-line background stripe was frozen at
 * `rgba(146, 44, 136, 0.04)`, the WorkDo pre-rebrand MAGENTA at 4% opacity, so every store, whatever
 * brand colour it chose, got a faint magenta tint behind its code.
 *
 * `--color-customColor` cannot feed the stripe: it is produced by `StoreColour::forCss()` and may be
 * a GRADIENT, not a colour, so there is no rgb to build the alpha stop from. This is a DECORATIVE
 * element (like the sidebar glow, which this sweep moved to the hueless `--ss-shadow-md`), not a
 * functional indicator (like the focus ring, which kept the brand rgb because it must stay a visible
 * colour). The brand-correct replacement for a decorative faint stripe is therefore a HUELESS tint
 * at the same alpha, which harmonises under any store colour and in dark mode.
 *
 * This ratchet also carries the DURABLE whole-sheet guard: with CSS comments stripped, no
 * DECLARATION in the merchant-default sheet may carry the pre-rebrand magenta in either spelling.
 * The prose above names the magenta on purpose; the census strips `/* ... *\/` first so the
 * comment that documents the removed value cannot satisfy — or break — the test.
 */
class MerchantCodeBlockStripeIsBrandNeutralTest extends TestCase
{
    private const SHEET = 'public/css/custom-color.css';

    /** PREMISE. The code-block rule this slice fixes actually exists in the sheet. */
    public function test_the_code_block_rule_is_present(): void
    {
        $this->assertStringContainsString(
            'pre[class*="language-"] > code',
            $this->read(self::SHEET),
            'The Prism code-block rule is gone, so this ratchet guards nothing.'
        );
    }

    public function test_the_code_block_stripe_is_not_the_pre_rebrand_magenta(): void
    {
        $declarations = $this->declarations(self::SHEET);

        $this->assertDoesNotMatchRegularExpression(
            '/rgba\(\s*146\s*,\s*44\s*,\s*136/i',
            $declarations,
            'The pre-rebrand magenta stripe tint is still declared on the code block.'
        );
    }

    /** DURABLE GUARD. No declaration anywhere in the merchant-default sheet carries the magenta. */
    public function test_no_declaration_in_the_merchant_sheet_carries_pre_rebrand_magenta(): void
    {
        $declarations = $this->declarations(self::SHEET);

        $this->assertDoesNotMatchRegularExpression(
            '/146\s*,\s*44\s*,\s*136/',
            $declarations,
            'A pre-rebrand magenta rgb survives in a declaration of the merchant-default sheet.'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/#922c88/i',
            $declarations,
            'A pre-rebrand magenta hex survives in a declaration of the merchant-default sheet.'
        );
    }

    /** ANTI-VACUITY. The code block's left border still uses the store colour — untouched here. */
    public function test_the_code_block_border_is_still_the_store_colour(): void
    {
        $this->assertMatchesRegularExpression(
            '/pre\[class\*="language-"\]\s*>\s*code\s*\{[^}]*border-left-color:\s*var\(--color-customColor\)/s',
            $this->declarations(self::SHEET),
            'The code block no longer takes its left border from the store colour, which this slice must not change.'
        );
    }

    /** The sheet text with CSS comments removed, so prose about a removed value cannot sway a census. */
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
