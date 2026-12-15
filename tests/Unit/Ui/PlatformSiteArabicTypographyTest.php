<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P03-D-03` — THE PLATFORM SITE APPLIES NO LATIN-ONLY TYPOGRAPHIC TREATMENT TO ARABIC TEXT.
 * =================================================================================================
 *
 * `P03-D-03` is *"Preserve correct Arabic typography, RTL layout, navigation, code samples and
 * English LTR reading direction."* RTL layout, navigation and the code samples are closed and
 * measured elsewhere. The typography limb had been left entirely to *"a native-speaker judgement
 * that has not been made"* — and part of it is not a judgement at all.
 *
 * MEASURED IN REAL CHROMIUM on the Arabic and English renders of the documentation index and an
 * article (`docs/development/phase-3/evidence/p03-d03-arabic-typography-2026-12-06/`):
 *
 *     .ss-ps-eyebrow      «الوثائق»        letter-spacing 0.48px   uppercase changes the text: NO
 *     .ss-ps-toc__title   «في هذه الصفحة»  letter-spacing 0.48px   uppercase changes the text: NO
 *     .ss-ps-pager__label «السابق»         letter-spacing 0.48px   uppercase changes the text: NO
 *     the same three in English                                    uppercase changes the text: YES
 *
 * So `text-transform: uppercase` was a **no-op in Arabic** and real in English: the treatment
 * landed in one language only. In English these labels were small caps with tracking; in Arabic
 * they were small muted text, and the stylesheet had **zero** `[dir="rtl"]` rules, so nothing was
 * compensating.
 *
 * -------------------------------------------------------------------------------------------------
 *  AND THE OTHER HALF OF THE LEAD WAS REFUTED, WHICH IS WHY IT IS WRITTEN DOWN HERE
 * -------------------------------------------------------------------------------------------------
 *
 * I came to those rules believing the second, better-known thing: that `letter-spacing: 0.04em`
 * breaks Arabic cursive joining. **It does not, in this engine, with this text.** Measured in one
 * document, one method, two scripts, so a width that will not move is read beside one that does
 * (`probe-04-letter-spacing-is-not-applied-to-arabic.cjs`):
 *
 *     set       Arabic «الوثائق»    Latin «Documentation»
 *     0                   33.55                    80.72
 *     0.04em              33.55                    86.95
 *     2em                 33.55                   392.72
 *
 * The computed value is the one that was set in every row, for both elements. At 2em — twenty-four
 * pixels a character — the Arabic does not move by a hundredth of a pixel while the Latin control
 * grows by a factor of nearly five. Chromium does not apply letter-spacing within a cursive run.
 *
 * SO THE TRACKING CHANGE IN THIS FIX IS A LATIN-SIDE CONSISTENCY CHANGE WITH AN ARABIC ORIGIN, and
 * this test asserts it on those grounds. The negative is recorded because it is the expensive half:
 * a future reader who sweeps Arabic tracking across the product on the premise that it harms
 * joining would be changing Latin rendering for an Arabic reason, and nothing else in the
 * repository says otherwise.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THE FIX IS NOT AN RTL UNDO, WHICH IS WHAT THIS TEST REALLY GUARDS
 * -------------------------------------------------------------------------------------------------
 *
 * `[dir="rtl"] { text-transform: none; letter-spacing: 0 }` is the obvious repair, and
 * `store-syria-ds.css`'s `.ss-table thead th` had exactly that rule, met the question twice and
 * removed it — because the same question was answered the other way on the DataTables side, and
 * *"either answer is defensible; BOTH ANSWERS IN ONE PRODUCT IS NOT"*. Its resolution was to drop
 * the case transform in both languages and keep `letter-spacing: 0.01em`, on the grounds that the
 * treatment already carries weight, size and colour — so case was the only part one language could
 * not render, which makes it the part to drop — and that an RTL undo *"would preserve the asymmetry
 * in miniature through `letter-spacing` alone"*.
 *
 * This test therefore asserts BOTH halves, and the second is the one that matters: the three
 * classes carry no case transform and the design system's residual tracking, AND the stylesheet
 * still has no `[dir="rtl"]` rule — because a future reader's instinct will be to add one, and that
 * would reintroduce the two-answers-in-one-product problem this followed a recorded decision to
 * avoid.
 *
 * COMMENTS ARE STRIPPED FIRST, and here that is load-bearing rather than hygienic: the fix's own
 * comment in that stylesheet quotes `letter-spacing: 0.04em`, `text-transform: uppercase` and
 * `[dir="rtl"]` as the things it removed. An unstripped read would pass against a full revert.
 * Proved by reverting.
 */
class PlatformSiteArabicTypographyTest extends TestCase
{
    private const STYLESHEET = 'public/css/store-syria-platform.css';

    /** The three that carried the Latin treatment, measured. */
    private const TREATED = [
        '.ss-ps-eyebrow',
        '.ss-ps-toc__title',
        '.ss-ps-pager__label',
    ];

    /** What `.ss-table thead th` settled on, and therefore what these must match. */
    private const RESIDUAL_TRACKING = 'letter-spacing: 0.01em;';

    private function css(): string
    {
        $raw = (string) file_get_contents(__DIR__ . '/../../../' . self::STYLESHEET);

        return (string) preg_replace('~/\*.*?\*/~s', '', $raw);
    }

    /** One rule's declaration block, keyed on the selector rather than on a line. */
    private function block(string $selector): string
    {
        $css = $this->css();
        $needle = "\n" . $selector . " {";
        $start = strpos($css, $needle);

        $this->assertNotFalse($start,
            "`{$selector}` is no longer a rule of its own in " . self::STYLESHEET
            . '. If it was renamed or merged, this test must follow it; if it was deleted, '
            . 're-measure the Arabic renders before assuming the question went away.');

        $end = strpos($css, '}', (int) $start);

        $this->assertNotFalse($end, "`{$selector}` has no closing brace");

        return substr($css, (int) $start, (int) $end - (int) $start);
    }

    #[Test]
    public function test_no_treated_class_uppercases_text_the_arabic_cannot_render(): void
    {
        foreach (self::TREATED as $selector) {
            $block = $this->block($selector);

            $this->assertStringNotContainsString('text-transform: uppercase', $block, sprintf(
                '`%s` uppercases its text. Measured in Chromium, that changes nothing in Arabic '
                . '(«الوثائق» and «السابق» are unaffected by toUpperCase) and everything in '
                . 'English, so the treatment lands in one language only. The design system met '
                . 'this question on `.ss-table thead th` and dropped the transform in BOTH '
                . 'languages rather than undoing it for one.',
                $selector
            ));
        }
    }

    #[Test]
    public function test_every_treated_class_uses_the_design_systems_residual_tracking(): void
    {
        foreach (self::TREATED as $selector) {
            $block = $this->block($selector);

            $this->assertStringContainsString(self::RESIDUAL_TRACKING, $block, sprintf(
                '`%s` does not carry %s. This is a consistency assertion and not a claim that '
                . '0.04em harms the Arabic — measured, Chromium applies no letter-spacing inside a '
                . 'cursive run, even at 2em. 0.01em is what `.ss-table thead th` settled on after '
                . 'meeting this question twice, and matching it is the point: one answer in one '
                . 'product rather than two that render identically in Arabic and differ in English.',
                $selector, self::RESIDUAL_TRACKING
            ));
        }
    }

    /**
     * THE HALF A FUTURE READER WILL WANT TO BREAK.
     *
     * Adding `[dir="rtl"] { text-transform: none; letter-spacing: 0 }` looks like a careful
     * localisation and is the thing the design system removed, by name, for a recorded reason. If
     * this ever becomes the right answer it must be the right answer for `.ss-table thead th`
     * too, and that decision belongs in the design system, not here.
     */
    #[Test]
    public function test_the_platform_stylesheet_still_carries_no_direction_specific_rule(): void
    {
        $css = $this->css();

        $this->assertDoesNotMatchRegularExpression('~\[dir\s*=\s*"rtl"\]~', $css,
            'A `[dir="rtl"]` rule has appeared in ' . self::STYLESHEET . '. The design system '
            . 'removed exactly that shape from `.ss-table thead th` because the same question was '
            . 'answered the other way elsewhere in the product and "both answers in one product" '
            . 'is the defect. If direction-specific typography is now wanted, decide it in '
            . 'store-syria-ds.css for every table and label at once, and move this assertion '
            . 'with the decision rather than around it.');

        $this->assertDoesNotMatchRegularExpression('~:dir\(~', $css,
            'A `:dir()` selector has appeared in ' . self::STYLESHEET . '. Same reasoning as '
            . '`[dir="rtl"]` above — it is the same rule in a newer syntax.');
    }

    /**
     * THE PREMISE: the three classes really do render Arabic text.
     *
     * Without this the assertions above would be about selectors nothing uses, which is how a
     * ratchet survives the deletion of the thing it guards.
     */
    #[Test]
    public function test_premise_the_treated_classes_are_on_real_translated_surfaces(): void
    {
        $views = [
            '.ss-ps-eyebrow' => 'resources/views/platform/docs/index.blade.php',
            '.ss-ps-toc__title' => 'resources/views/platform/docs/article.blade.php',
            '.ss-ps-pager__label' => 'resources/views/platform/docs/article.blade.php',
        ];

        foreach ($views as $selector => $view) {
            $markup = (string) file_get_contents(__DIR__ . '/../../../' . $view);
            $class = ltrim($selector, '.');

            $this->assertStringContainsString($class, $markup,
                "`{$selector}` is no longer rendered by {$view}, so the typography assertions "
                . 'above may be guarding a class nothing uses. Find where it moved, or re-measure.');
        }
    }
}
