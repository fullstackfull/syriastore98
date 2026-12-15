<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Ui\MeasuresDesignSystemContrast;
use Tests\TestCase;

/**
 * `PRICE-006` — THE SHOPPER'S PRICE BREAKDOWN IS READABLE IN BOTH APPEARANCES.
 * =================================================================================================
 *
 * The owner's ruling of 2026-12-13 closes with *"Preserve Arabic RTL, English LTR, light/dark modes
 * and all supported themes."* This file is the light/dark half of that, and the `.ss-pricebreak`
 * block's own header comment promises it:
 *
 *     `tests/Unit/Ui/ShopperPriceBreakdownContrastTest` recomputes them from this file rather than
 *     trusting the numbers above.
 *
 * That promise is the point. A measured figure written into a comment is a figure nothing checks —
 * `CLAUDE.md` records eleven docblocks carrying a stale model-caching number, *"all stale, none
 * asserted by anything"* — so the six ratios in that header are recomputed here from the tokens the
 * stylesheet actually declares, and the comment is asserted to still say what they come out at.
 * Move a token and this reddens; move a token and edit the comment to match and it still reddens,
 * because the floor is asserted too.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE PANEL IS BUILT FROM TOKENS AND NOT FROM TAILWIND, WHICH IS WHAT THIS FILE REALLY GUARDS
 * -------------------------------------------------------------------------------------------------
 * The storefront loads the Tailwind **runtime JIT CDN**, so a utility is injected after the theme
 * sheet and wins on source order at equal specificity. Dark mode is delivered by
 * `public/css/storefront-appearance.css`, which re-points a **fixed** set of utilities at tokens —
 * `bg-white`, `bg-gray-50/100/200`, `bg-primary`, `text-black`, `text-white`, `text-primary`,
 * `text-gray-400..900`, `border-gray-100/200/300`, and nothing else. A panel built the obvious way
 * out of `bg-slate-50 text-slate-600` would therefore have stayed **light on a dark page** while
 * passing every light-mode check — the exact shape that let 18 contrast failures survive a
 * stylesheet which had already been fixed. So `test_every_colour_in_the_component_is_a_token`
 * matters more than any single ratio below: it is what keeps the ratios *applicable*.
 *
 * WHAT A STYLESHEET TEST DOES NOT PROVE. Compositing, a translucent tint and an inherited colour on
 * an element with no text are all invisible here, and `CLAUDE.md` records a quick colour probe
 * reporting FAIL twice where the real browser harness read clean. The rendered-page instrument is
 * the Chromium text-node walk; this is the ratchet that stops a token moving unnoticed.
 *
 * @see \Tests\Feature\Commerce\ShopperPriceBreakdownRendersTest  the panel really reaches a shopper
 * @see \Tests\Unit\Ui\DesignSystemStylesheetScopeTest            every selector here is `.ss-` confined
 */
final class ShopperPriceBreakdownContrastTest extends TestCase
{
    use MeasuresDesignSystemContrast;

    /** WCAG 2.1 AA 1.4.3. Every text run in the panel is normal weight at 0.75rem or 0.8125rem. */
    private const TEXT_FLOOR = 4.5;

    /** WCAG 2.1 AA 1.4.11, for the focus indicator. */
    private const NON_TEXT_FLOOR = 3.0;

    /**
     * Every ink the component paints, against the surface it paints it on, with the ratio the
     * `.ss-pricebreak` header states. The pair is pinned, not the ink alone: a ratio without its
     * background is not a measurement of anything.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: float}>
     */
    public static function textPairs(): array
    {
        return [
            // name                        ink token          surface token   appearance  stated
            'light row label' => ['--ss-fg-muted', '--ss-surface', 'light', 6.42],
            'light row value' => ['--ss-fg', '--ss-surface', 'light', 16.88],
            'light note and tax aside' => ['--ss-fg-subtle', '--ss-surface', 'light', 5.05],
            'dark row label' => ['--ss-fg-muted', '--ss-surface', 'dark', 6.17],
            'dark row value' => ['--ss-fg', '--ss-surface', 'dark', 11.81],
            'dark note and tax aside' => ['--ss-fg-subtle', '--ss-surface', 'dark', 4.98],
        ];
    }

    public function test_premise_the_contrast_instrument_is_calibrated(): void
    {
        $this->assertTheContrastInstrumentIsCalibrated();
    }

    #[DataProvider('textPairs')]
    public function test_each_text_pair_clears_aa_and_matches_the_figure_the_stylesheet_states(
        string $ink,
        string $surface,
        string $appearance,
        float $stated
    ): void {
        $inkHex = $this->designSystemToken($ink, $appearance);
        $surfaceHex = $this->designSystemToken($surface, $appearance);

        $ratio = $this->contrast($inkHex, $surfaceHex);

        $this->assertGreaterThanOrEqual(self::TEXT_FLOOR, $ratio, sprintf(
            '%s on %s in the %s appearance is %.2f:1, below WCAG 2.1 AA\'s %.1f:1 for normal text. '
            . 'The shopper\'s price breakdown is the screen immediately before a card charge; a row '
            . 'they cannot read is a price they were not shown.',
            $ink, $surface, $appearance, $ratio, self::TEXT_FLOOR
        ));

        $this->assertSame($stated, round($ratio, 2), sprintf(
            'the `.ss-pricebreak` header in store-syria-ds.css states %.2f:1 for this pair and it '
            . 'now computes to %.2f:1 (%s on %s). Re-measure and correct the comment — a measured '
            . 'figure nobody checks is the stale-figure hazard CLAUDE.md records eleven times over.',
            $stated, round($ratio, 2), $inkHex, $surfaceHex
        ));
    }

    /**
     * THERE IS A THIRD APPEARANCE AND THE RATIOS ABOVE DO NOT MEASURE IT.
     *
     * `store-syria-ds.css` declares its dark values TWICE: once on `[data-ss-theme="dark"]`, which
     * is what `designSystemToken()` reads, and again on `[data-ss-theme="auto"]` inside
     * `@media (prefers-color-scheme: dark)` — the arm a visitor gets when they have expressed no
     * preference in the product and their OS is dark, which is the common case rather than an edge
     * one. If those two arms drifted, every figure above would still pass while the panel a real
     * shopper sees was unmeasured.
     *
     * FOUND BY A MUTATION THAT WENT TO THE WRONG LINE. Proving the ratchet above meant moving a
     * token; the first attempt edited the `auto` arm's copy of `--ss-fg-muted` and the suite stayed
     * green, which is the correct answer to the question the test asks and the wrong answer to the
     * question a shopper asks. So the arms are compared here rather than the duplication being
     * trusted — `CLAUDE.md`'s rule that *"a duplicated figure is only safe if something checks it"*,
     * arriving in a stylesheet.
     */
    public function test_the_auto_appearance_arm_carries_the_same_values_the_dark_arm_was_measured_on(): void
    {
        $css = $this->designSystemCss();

        foreach (['--ss-surface', '--ss-fg', '--ss-fg-muted', '--ss-fg-subtle', '--ss-border'] as $token) {
            $dark = $this->declarationIn($css, '[data-ss-theme="dark"]', $token);
            $auto = $this->declarationIn($css, '[data-ss-theme="auto"]', $token);

            $this->assertNotNull($dark, sprintf('`%s` is not declared for the dark arm.', $token));
            $this->assertNotNull($auto, sprintf(
                '`%s` is not declared inside the `prefers-color-scheme: dark` arm, so a visitor who '
                . 'has set no preference in the product would get the LIGHT value of it on a dark '
                . 'page — the exact failure the token layer exists to prevent.', $token
            ));

            $this->assertSame($dark, $auto, sprintf(
                '`%s` is `%s` on `[data-ss-theme="dark"]` but `%s` on `[data-ss-theme="auto"]`. The '
                . 'ratios this file asserts are computed from the first and painted from the second, '
                . 'so they no longer describe what a shopper sees. Re-measure both arms.',
                $token, $dark, $auto
            ));
        }
    }

    /**
     * The focus ring, which is the one non-text thing in the panel that WCAG 1.4.11 does reach.
     *
     * The panel edge is NOT asserted against 3:1 and that is deliberate rather than an omission:
     * 1.4.11 covers *"visual information required to identify user interface components"*, and the
     * disclosure is identified by its own text label and chevron, both of which clear 4.5:1 and are
     * asserted above. The border is decorative at 1.33:1 light / 1.26:1 dark. The carriers are
     * asserted instead, so the reasoning cannot be quietly inverted later.
     */
    public function test_the_focus_ring_clears_the_non_text_floor_in_both_appearances(): void
    {
        foreach (['light', 'dark'] as $appearance) {
            /* `--ss-focus-ring` SINCE 2026-12-13, because that is now the token the rule paints.
               This case used to measure `--ss-border-brand`, and when the integration moved the rule
               onto the shared indicator token the two assertions below would still have passed --
               they ask only that the block contain `focus-visible` and `outline` -- while this
               ratio described a colour no keyboard user sees. That is the exact failure its own
               message warns about, arriving from the direction the message did not anticipate. */
            $ring = $this->designSystemToken('--ss-focus-ring', $appearance);
            $surface = $this->designSystemToken('--ss-surface', $appearance);

            $ratio = $this->contrast($ring, $surface);

            $this->assertGreaterThanOrEqual(self::NON_TEXT_FLOOR, $ratio, sprintf(
                'the %s focus ring is %.2f:1 on the panel; a keyboard user cannot see where they '
                . 'are. WCAG 2.1 AA 1.4.11 asks %.1f:1.', $appearance, $ratio, self::NON_TEXT_FLOOR
            ));
        }

        $block = $this->block();

        $this->assertStringContainsString('focus-visible', $block,
            'the disclosure has no focus-visible rule at all, so the ratio above is being measured '
            . 'on an indicator that is never painted.');
        $this->assertStringContainsString('outline', $block,
            'the focus indicator is not an outline, so `--ss-focus-ring` is not what a keyboard '
            . 'user sees and this case is measuring the wrong colour.');

        /* And the control: the toggle really does carry text and a chevron, which is the reason the
           panel edge is exempt from 1.4.11 above. Asserted in the MARKUP, where they live. */
        $partial = (string) file_get_contents(
            dirname(__DIR__, 3) . '/resources/views/front_end/partials/price-breakdown.blade.php'
        );
        $markup = (string) preg_replace('~\{\{--.*?--\}\}~s', '', $partial);

        $this->assertStringContainsString('ss-pricebreak__toggle', $markup);
        $this->assertStringContainsString('ss-pricebreak__chevron', $markup);
        $this->assertMatchesRegularExpression('~ss-pricebreak__toggle[^>]*>.*?\{\{~s', $markup,
            'the disclosure summary carries no printed text, so the control is identified by its '
            . 'border after all and the 1.4.11 exemption reasoned above does not hold.');
    }

    /**
     * EVERY COLOUR IN THE COMPONENT IS A TOKEN — the assertion that keeps the ratios applicable.
     *
     * A literal hex would not invert in dark mode; a Tailwind colour utility in the markup would be
     * injected at runtime, outrank this block on source order, and be re-pointed by
     * `storefront-appearance.css` only if it happens to be one of the dozen names that file covers.
     * Both failures look perfect in light mode, which is why this is asserted and not reviewed.
     */
    public function test_every_colour_in_the_component_is_a_token(): void
    {
        $block = $this->block();

        $this->assertNotSame('', trim($block),
            'premise: the `.ss-pricebreak` block was found, so the assertions below scan something.');

        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b/i', $block,
            'the price-breakdown block contains a literal colour. Every colour must be a `--ss-*` '
            . 'token, because the token is what `store-syria-ds.css` re-declares under '
            . '`[data-ss-theme="dark"]`; a hex stays light on a dark page.');

        foreach (['rgb(', 'rgba(', 'hsl(', 'hsla('] as $literal) {
            $this->assertStringNotContainsString($literal, $block, sprintf(
                'the block contains a `%s` colour function rather than a token.', $literal
            ));
        }

        /* The markup half of the same rule: the storefront's utilities are the hazard, not the
           stylesheet's. Blade comments stripped — this partial's own docblock discusses the class
           names it does not use, which is CLAUDE.md's census-reads-comments trap. */
        $markup = (string) preg_replace(
            '~\{\{--.*?--\}\}~s',
            '',
            (string) file_get_contents(
                dirname(__DIR__, 3) . '/resources/views/front_end/partials/price-breakdown.blade.php'
            )
        );

        $this->assertDoesNotMatchRegularExpression(
            '/\bclass="[^"]*\b(?:bg|text|border)-(?:gray|slate|zinc|neutral|stone|red|green|blue|'
            . 'emerald|amber|yellow|indigo|purple|pink)-\d{2,3}\b/',
            $markup,
            'the partial paints a Tailwind colour utility. The storefront injects Tailwind at '
            . 'runtime, so the utility wins on source order, and `storefront-appearance.css` '
            . 're-points only a fixed dozen utility names at tokens — anything else stays light on '
            . 'a dark page while looking correct in every light-mode check.'
        );
    }

    /**
     * RTL, from the stylesheet's side. The markup's side is in `ShopperPriceBreakdownRendersTest`.
     *
     * Arabic is the direction nobody checks first, so a physical property here is wrong in exactly
     * the half of the product that gets looked at last.
     */
    public function test_the_component_is_laid_out_logically_so_it_mirrors_in_arabic(): void
    {
        $block = $this->block();

        foreach ([
            'margin-left', 'margin-right', 'padding-left', 'padding-right',
            'border-left', 'border-right', 'border-top', 'border-bottom',
            'text-align: left', 'text-align: right', 'left:', 'right:',
        ] as $physical) {
            $this->assertStringNotContainsString($physical, $block, sprintf(
                'the price-breakdown block uses the physical property `%s`. The component is built '
                . 'on logical properties (`margin-inline-start`, `border-block-start`, '
                . '`text-align: end`) so it mirrors itself under `dir="rtl"` with no second rule; '
                . 'one physical property defeats that in Arabic and in Arabic only.', $physical
            ));
        }

        foreach (['margin-inline', 'border-block-start', 'text-align: end', 'padding-block-start'] as $logical) {
            $this->assertStringContainsString($logical, $block, sprintf(
                'control: the block no longer uses `%s`, so the absences asserted above may simply '
                . 'be a component that stopped laying anything out.', $logical
            ));
        }
    }

    public function test_the_chevron_animation_is_inside_a_reduced_motion_guard(): void
    {
        $block = $this->block();

        $this->assertStringContainsString('transition: transform', $block,
            'premise: the chevron really is animated, so the guard below has something to guard.');
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $block,
            'the chevron transition has no reduced-motion guard.');
        $this->assertMatchesRegularExpression(
            '/prefers-reduced-motion: reduce\)\s*\{[^}]*\.ss-pricebreak__chevron\s*\{\s*transition: none/s',
            $block,
            'the reduced-motion block does not actually switch the chevron transition off.'
        );

        /* The duration and easing are tokens, not literals — the same reason the colours are. The
           first draft of this component used `var(--ss-motion-fast, 120ms)`, a property the design
           system does not declare, so every reader got the fallback and the token layer was
           decorative. */
        $this->assertStringContainsString('var(--ss-duration-fast)', $block,
            'the chevron transition does not use the declared duration token.');
        $this->assertNotNull($this->declarationIn($this->designSystemCss(), ':root', '--ss-duration-fast'),
            '`--ss-duration-fast` is not declared, so the transition above resolves to nothing.');
    }

    /**
     * The `.ss-pricebreak` section of store-syria-ds.css, comments stripped, bounded by the next
     * top-level banner.
     *
     * BOTH BOUNDS ARE LOAD-BEARING AND EACH IS A DEFECT THIS REPOSITORY HAS ALREADY HAD. Reading to
     * end-of-file makes the assertions above answer *"does this string exist anywhere below here"*,
     * which is how `StorefrontTextContrastFindingsTest` came to fail against this very component.
     * Not stripping comments makes them answer against the block's own prose, which quotes `#ffffff`,
     * `#262b33` and `position` while explaining the colours it uses — the census-reads-comments trap.
     */
    private function block(): string
    {
        $css = $this->designSystemCssWithComments();

        $open = strpos($css, 'PRICE BREAKDOWN  —  `PRICE-006`');

        $this->assertNotFalse($open,
            'the `.ss-pricebreak` section banner is gone from store-syria-ds.css, so every '
            . 'assertion in this file would be scanning an empty string.');

        $block = substr($css, (int) $open);

        if (($next = strpos($block, "\n/* ==========", 1)) !== false) {
            $block = substr($block, 0, $next);
        }

        /*
         * THE BLOCK STARTS INSIDE THE OPENING COMMENT, AND THE STRIP BELOW CANNOT SEE THAT.
         *
         * The anchor above is a line of banner PROSE, so the block opens with a dangling comment
         * tail whose opening delimiter is behind it. The non-greedy comment strip below then pairs
         * the first OPENING delimiter it can see — the next comment, further down — with that
         * comment's own terminator, and the banner tail survives the strip. The tail is the measured table: `#5b5f66 on #ffffff`,
         * `#262b33`, `6.42:1`. So `test_every_colour_in_the_component_is_a_token` failed against the
         * very prose that records which tokens the component uses, with every rule intact. Measured
         * on the first run of this file, and it is the third recorded instance of the same trap —
         * `StorefrontTextContrastFindingsTest::gap481Block()` and `ToastContrastTest::block()` both
         * carry it, which is the argument for each file carrying the guard rather than the comment.
         *
         * (And writing that strip's pattern out in this very comment ended the comment early and
         * broke the file, for the same reason: a comment terminator inside a comment. Measured.)
         */
        if (($close = strpos($block, '*/')) !== false) {
            $first = strpos($block, '/*');

            if ($first === false || $close < $first) {
                $block = substr($block, $close + 2);
            }
        }

        return (string) preg_replace('{/\*.*?\*/}s', '', $block);
    }

    private function designSystemCssWithComments(): string
    {
        return (string) file_get_contents(
            dirname(__DIR__, 3) . '/public/css/store-syria-ds.css'
        );
    }
}
