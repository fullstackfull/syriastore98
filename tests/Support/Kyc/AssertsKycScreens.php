<?php

namespace Tests\Support\Kyc;

/**
 * THE TWO ASSERTIONS EVERY KYC SCREEN TEST NEEDS, IN ONE PLACE.
 *
 * EXTRACTED 2026-12-06 FROM `KycScreensRenderBilinguallyTest`, where they were private, rather than
 * copied into the second test that needed them. CLAUDE.md records what a second copy of an
 * instrument costs: a duplicated brace walk was wrong AND passing, and 85 methods went unscanned.
 * These two are smaller than that and the principle is the same — an assertion that exists twice
 * can be fixed once.
 *
 * Both are deliberately NARROW. `assertNoRawTranslationKeys()` is scoped to this feature's own
 * `kyc.` prefix because the vendored theme has untranslated strings of its own and an assertion
 * over every dotted token on the page would be measuring somebody else's work; `assertDirection()`
 * reads the `<html>` element because the layout is what forces `dir` from the principal's language,
 * so a view asserting its own markup would not be testing the thing that breaks.
 */
trait AssertsKycScreens
{
    protected function assertDirection(string $locale, string $html): void
    {
        if ($locale === 'ar') {
            $this->assertMatchesRegularExpression('/<html[^>]*dir="rtl"/', $html, 'Arabic must render RTL');

            return;
        }

        $this->assertMatchesRegularExpression('/<html[^>]*dir="ltr"/', $html, 'English must render LTR');
    }

    /** No `kyc.`-prefixed translation key reached the page as text. */
    protected function assertNoRawTranslationKeys(string $html): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/kyc\.(kind|authority|status)\./',
            $html,
            'a translation key reached the page as text'
        );
    }
}
