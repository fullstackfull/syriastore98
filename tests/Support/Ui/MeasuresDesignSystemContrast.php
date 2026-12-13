<?php

namespace Tests\Support\Ui;

/**
 * THE WCAG CONTRAST INSTRUMENT, AND THE DESIGN SYSTEM'S TOKEN RESOLVER, IN ONE PLACE.
 * =================================================================================================
 *
 * WHY THIS EXISTS. `CLAUDE.md` records that a second copy of a source-scanning walk is the same
 * hazard as a second copy of a figure, and that the second copy was *"wrong AND passing"*. The
 * contrast arithmetic in this repository was at **eleven** copies when this trait was written —
 *
 *     tests/Unit/Ui/DarkTextUtilityContrastTest.php
 *     tests/Unit/Ui/DashboardSalesTabAjaxFailureTest.php
 *     tests/Unit/Ui/FileUploadKeyboardReachabilityTest.php
 *     tests/Unit/Ui/FinanceMoneyFigureContrastTest.php
 *     tests/Unit/Ui/GridCardIconContrastTest.php
 *     tests/Unit/Ui/PageHeaderPrimaryActionNameTest.php
 *     tests/Unit/Ui/PaymentSurfaceContrastTest.php
 *     tests/Unit/Ui/RefundActionBarHierarchyTest.php
 *     tests/Unit/Ui/ReviewSettingsPanelAppearanceTest.php
 *     tests/Unit/Ui/SettingsTabRailKeyboardTest.php
 *     tests/Unit/Ui/StorefrontTextContrastFindingsTest.php
 *
 * — and they are not identical: one reads `red` as a named colour because the markup it measures
 * uses it, one composites nothing, one resolves no `var()` hops. **The eleven are deliberately NOT
 * migrated here**, because each is pinned to measurements taken against its own sheets and a sweep
 * across eleven files belongs to whoever owns those surfaces, not to a storefront slice. The census
 * above is left so the next person inherits it instead of recounting. `StorefrontTextContrastFindingsTest`
 * IS migrated, because it is the storefront sibling of the component this trait was extracted for
 * and the migration could be verified by re-running it.
 *
 * WHAT A STYLESHEET TEST CAN AND CANNOT SAY. It computes the ratio a pair of TOKEN VALUES gives.
 * It does not prove the rendered result: compositing, a translucent tint, inherited colour on an
 * element with no text, and a Tailwind utility injected at runtime are all invisible here, and
 * `CLAUDE.md` records a quick colour probe reporting FAIL twice where the real browser harness read
 * clean for exactly those reasons. The browser walk is the instrument for a rendered page; this is
 * the ratchet that stops a token moving without somebody re-measuring.
 */
trait MeasuresDesignSystemContrast
{
    /**
     * Resolve a `--ss-*` token to a literal colour in one appearance.
     *
     * The light values are declared on `:root, [data-ss-theme="light"]` and most of them point at a
     * primitive (`var(--ss-grey-600)`), so ONE hop into `:root` is followed and no more. A value
     * that is still not a literal after that hop fails loudly rather than being coerced — widening
     * the regex until a test passes is how an instrument stops measuring anything.
     */
    protected function designSystemToken(string $name, string $appearance): string
    {
        $css = $this->designSystemCss();

        $marker = $appearance === 'dark' ? '[data-ss-theme="dark"]' : '[data-ss-theme="light"]';
        $raw = $this->declarationIn($css, $marker, $name);

        $this->assertNotNull($raw, sprintf(
            '`%s` is not declared in the `%s` block of store-syria-ds.css, so any %s figure '
            . 'computed from it would be computed from nothing.', $name, $marker, $appearance
        ));

        if (preg_match('/^var\(\s*(--[a-z0-9-]+)\s*\)$/i', (string) $raw, $m) === 1) {
            $raw = $this->declarationIn($css, ':root', $m[1]);

            $this->assertNotNull($raw, sprintf(
                '`%s` resolves to `%s`, which the `:root` block does not declare.', $name, $m[1]
            ));
        }

        $this->assertMatchesRegularExpression('/^#[0-9a-f]{3,8}$/i', (string) $raw, sprintf(
            '`%s` in the %s appearance resolves to `%s`, which is not a literal colour after one '
            . 'hop. This resolver deliberately goes no deeper — extend it on purpose, with a '
            . 'reason, rather than widening the regex until it passes.', $name, $appearance, $raw
        ));

        return (string) $raw;
    }

    /** The design system's stylesheet with its comments stripped. */
    protected function designSystemCss(): string
    {
        return (string) preg_replace(
            '{/\*.*?\*/}s',
            '',
            (string) file_get_contents(dirname(__DIR__, 3) . '/public/css/store-syria-ds.css')
        );
    }

    /** The last value `$name` is given inside any rule whose selector list names `$marker`. */
    protected function declarationIn(string $css, string $marker, string $name): ?string
    {
        if (preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER) === false) {
            return null;
        }

        $found = null;

        foreach ($rules as $rule) {
            if (! str_contains($rule[1], $marker)) {
                continue;
            }

            if (preg_match_all('/' . preg_quote($name, '/') . '\s*:\s*([^;{}]+);/i', $rule[2], $hits)) {
                $found = trim(end($hits[1]));
            }
        }

        return $found;
    }

    /** WCAG 2.1 relative-luminance contrast ratio. */
    protected function contrast(string $a, string $b): float
    {
        $l = [$this->luminance($a), $this->luminance($b)];
        rsort($l);

        return ($l[0] + 0.05) / ($l[1] + 0.05);
    }

    protected function luminance(string $hex): float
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

    /**
     * THE INSTRUMENT CONTROL, and every user of this trait should call it.
     *
     * Each threshold in a contrast test is an `assertGreaterThan`, so an arithmetic bug returning a
     * large number for every pair would pass all of them. The third assertion is a figure this
     * implementation did not write: stylique's own stylesheet comment states `#ffffff on #f8796c =
     * 2.64:1`, measured by a different instrument.
     */
    protected function assertTheContrastInstrumentIsCalibrated(): void
    {
        $this->assertSame(21.0, round($this->contrast('#000000', '#ffffff'), 2),
            'black on white is 21:1; the instrument is miscalibrated');
        $this->assertSame(1.0, round($this->contrast('#777777', '#777777'), 2),
            'a colour on itself is 1:1; the instrument is not discriminating');
        $this->assertSame(2.64, round($this->contrast('#ffffff', '#f8796c'), 2),
            'this arithmetic does not reproduce the 2.64:1 stylique\'s own stylesheet states, so '
            . 'no figure computed with it means anything');
    }
}
