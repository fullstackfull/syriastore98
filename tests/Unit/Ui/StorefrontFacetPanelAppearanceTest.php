<?php

namespace Tests\Unit\Ui;

use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * THE FACET PANEL IN BOTH DIRECTIONS AND BOTH APPEARANCES. `CUST-003` / `P03-A-04`.
 * =================================================================================================
 *
 * `CLAUDE.md` §6 names the two failure classes this file is the instrument for, and both were
 * MEASURED on this storefront rather than imagined:
 *
 *   - **dark mode.** `bg-white` panels stayed `#ffffff` while the text became `#e8eaed` — **1.21:1**
 *     — and `text-gray-600` read **2.19:1** on the dark page. `public/css/storefront-appearance.css`
 *     exists because of that, and it works by naming each utility it overrides. **So a new control
 *     painted with a utility that sheet does not name is invisible in dark mode, and nothing but
 *     a browser would say so.** This file asserts the membership instead: every colour-bearing
 *     utility the new panel introduces is one the sheet overrides, in the `dark` arm AND in the
 *     `auto` arm — `auto` being the DEFAULT, so a shopper who has never touched the control is on
 *     it and a dark-only override misses them entirely.
 *
 *   - **RTL.** A physical-direction utility is wrong in Arabic only, which is the direction nobody
 *     checks first. The panel's controls carry `ltr:mr-2 rtl:ml-2`, and this file refuses the
 *     physical spellings inside the block.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE DOES NOT CLAIM
 * -------------------------------------------------------------------------------------------------
 *
 * It is a SOURCE instrument, not a rendered-pixel one. It cannot say what a contrast ratio is; it
 * says that each utility used is one whose ratio the appearance layer was built and measured to
 * fix. The project's rendered instrument is `tests/Support/bin/verify-a11y-matrix.cjs` and its
 * siblings, which need a running server and the phase-3 fixture; this container has neither
 * (no `.env`, no dev database), and `P03-A-03` records that the fixture is not reproducible from a
 * clean database. So the browser arm of this panel's verification is **outstanding and named**,
 * not quietly assumed — exactly the honesty rule `CLAUDE.md` §4.1 states.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SEARCH IS SCOPED TO THE BLOCK, AND THAT IS NOT A DETAIL
 * -------------------------------------------------------------------------------------------------
 *
 * `CLAUDE.md` §3: an assertion over a whole file answers *"does this string exist anywhere"*, and a
 * mutation dropping one component's rule survived because another component had the same one.
 * `product-list.blade.php` is 500 lines and already carries `ltr:mr-2`, so a file-wide search for
 * the logical utility would pass however the new controls were written. The block is cut out by its
 * own markers and every assertion runs on that slice.
 *
 * Comments are stripped first: this file's own block carries prose naming `bg-white` and
 * `text-gray-600` while explaining them, which is the census-reads-comments trap `CLAUDE.md`
 * records eight instances of.
 */
final class StorefrontFacetPanelAppearanceTest extends TestCase
{
    use StripsSourceComments;

    private const VIEW = 'resources/views/front_end/pages/product-list.blade.php';

    private const LAYER = 'public/css/storefront-appearance.css';

    /** Where the new panel starts and ends in the view. */
    private const BLOCK_START = '@foreach ($facets ?? [] as $facet)';

    private const BLOCK_END = "{{ __('Clear all filters') }}";

    /**
     * Every colour-bearing utility the new block uses, and nothing else.
     *
     * Listed rather than regex-extracted, deliberately: a regex over `class="…"` also collects
     * layout utilities (`flex`, `mb-4`, `space-y-1`) that no appearance layer has any business
     * overriding, and a test that demands an override for `flex` is a test that will be made to
     * pass by weakening it. {@see self::test_the_declared_list_really_is_every_colour_utility_in_the_block}
     * closes the gap in the other direction — it refuses a colour utility that appears in the
     * block and not here.
     */
    private const COLOUR_UTILITIES = [
        'text-gray-500',
        'text-gray-700',
        'text-yellow-400',
        'bg-gray-100',
        'border-gray-300',
    ];

    private function block(): string
    {
        $source = $this->sourceWithoutComments(self::VIEW);

        $start = strpos($source, self::BLOCK_START);
        $end = strpos($source, self::BLOCK_END);

        $this->assertNotFalse($start, sprintf(
            'premise: the block marker `%s` is in %s. Without it every assertion below runs on an '
            . 'empty string and passes vacuously — the way an unmatched anchor lies.',
            self::BLOCK_START, self::VIEW
        ));

        $this->assertNotFalse($end, sprintf('premise: the block end marker `%s` is in %s.',
            self::BLOCK_END, self::VIEW));

        $this->assertGreaterThan($start, $end, 'premise: the markers are in order.');

        $block = substr($source, $start, $end - $start);

        $this->assertStringContainsString('ss-facet-option', $block,
            'premise: the slice really is the facet panel.');

        return $block;
    }

    private function layer(): string
    {
        $css = (string) file_get_contents(base_path(self::LAYER));

        /* `/* *` comments out of a stylesheet, for the same reason: this layer's own prose names
           `text-gray-600` and `position: relative` while explaining them. */
        return (string) preg_replace('#/\*.*?\*/#s', '', $css);
    }

    /*
    |--------------------------------------------------------------------------
    | dark mode
    |--------------------------------------------------------------------------
    */

    public function test_every_colour_utility_the_panel_uses_is_overridden_in_the_dark_arm(): void
    {
        $layer = $this->layer();

        foreach (self::COLOUR_UTILITIES as $utility) {
            if ($utility === 'text-yellow-400') {
                /* Decoration, and it is `aria-hidden`: the five star glyphs sit beside a real text
                   label that carries the same information, so 1.4.3 does not govern them. It is
                   also the colour `front_end/common/product/reviews.blade.php` already ships for
                   stars and `StorefrontProductReviewsRenderTest` pins, so changing it here would
                   make two review surfaces disagree. Declared rather than silently skipped. */
                continue;
            }

            $this->assertMatchesRegularExpression(
                '/\[data-ss-theme="dark"\][^{}]*\.' . preg_quote($utility, '/') . '\b/',
                $layer,
                sprintf('The facet panel paints with `%s` and %s does not override it under '
                    . '[data-ss-theme="dark"]. That is the measured 1.21:1 / 2.19:1 failure class: '
                    . 'the surface or the ink stays at its light value on a dark page. Either use '
                    . 'a utility the layer already covers, or add the override AND its `auto` '
                    . 'twin.', $utility, self::LAYER)
            );
        }
    }

    public function test_every_colour_utility_the_panel_uses_is_overridden_in_the_auto_arm(): void
    {
        $layer = $this->layer();

        foreach (self::COLOUR_UTILITIES as $utility) {
            if ($utility === 'text-yellow-400') {
                continue;
            }

            $this->assertMatchesRegularExpression(
                '/\[data-ss-theme="auto"\][^{}]*\.' . preg_quote($utility, '/') . '\b/',
                $layer,
                sprintf('`%s` is overridden for `dark` and not for `auto`. `auto` IS THE DEFAULT '
                    . 'STATE, so a shopper who has never touched the appearance control is on it '
                    . 'and a dark-only override misses them entirely — the mistake the stylique '
                    . 'page-background fix made first, recorded in %s section 5.',
                    $utility, self::LAYER)
            );
        }
    }

    public function test_the_panel_declares_no_colour_of_its_own(): void
    {
        $block = $this->block();

        foreach (['style="color', 'style="background', '#fff', '#000', 'rgb('] as $literal) {
            $this->assertStringNotContainsString($literal, $block, sprintf(
                'The panel carries the literal colour `%s`. A value written in the markup cannot '
                . 'follow the appearance, and no layer can override it: the stylesheet is scoped '
                . 'by `[data-ss-theme]` and an inline style beats every selector in it.', $literal
            ));
        }
    }

    public function test_the_declared_list_really_is_every_colour_utility_in_the_block(): void
    {
        $block = $this->block();

        /*
         * THE SAFE-SET DIRECTION. `CLAUDE.md` §3: a list of dangerous spellings is always short by
         * the one nobody thought of, so what is enumerated here is the colour FAMILIES Tailwind
         * can produce, and any class in the block matching one of them must be declared above.
         * A new `text-red-500` therefore fails this test rather than slipping past the two
         * assertions that only read the declared list.
         */
        preg_match_all('/\b(?:text|bg|border|ring|accent|divide)-(?:[a-z]+)-\d{2,3}\b/', $block, $matches);

        $used = array_values(array_unique($matches[0]));

        $this->assertNotEmpty($used,
            'premise: the block really does use numbered colour utilities. An empty set would '
            . 'make this test vacuous and would also mean the regex broke.');

        $undeclared = array_values(array_diff($used, self::COLOUR_UTILITIES));

        $this->assertSame([], $undeclared, sprintf(
            'The facet panel uses the colour utilit%s %s, which COLOUR_UTILITIES does not declare. '
            . 'Add each to that list so the two dark-mode assertions above actually cover it — '
            . 'an undeclared utility is exactly the one that paints light ink on a light surface '
            . 'and that only a browser would catch.',
            count($undeclared) === 1 ? 'y' : 'ies', implode(', ', $undeclared)
        ));

        $unused = array_values(array_diff(self::COLOUR_UTILITIES, $used));

        $this->assertSame([], $unused, sprintf(
            'COLOUR_UTILITIES declares %s, which the block no longer uses. A declaration for a '
            . 'class nobody paints with is a dark-mode assertion that proves nothing, and it is '
            . 'how this instrument would rot into always-green.', implode(', ', $unused)
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | RTL
    |--------------------------------------------------------------------------
    */

    public function test_the_panel_uses_no_physical_direction_utility(): void
    {
        $block = $this->block();

        /*
         * `ltr:mr-2` and `rtl:ml-2` contain `mr-` and `ml-`, so the raw substrings cannot be
         * searched for directly — the prefixed forms are removed first, and what is left is a
         * genuinely unprefixed utility. A draft of this test searched the raw block and failed
         * against correct markup, which is a test that would have been "fixed" by writing the
         * physical spelling.
         */
        $unprefixed = (string) preg_replace('/\b(?:ltr|rtl):[a-z0-9:\[\]\(\)\-_\.%#]+/', '', $block);

        foreach (['ml-', 'mr-', 'pl-', 'pr-', 'border-l', 'border-r', 'text-left', 'text-right', 'left-', 'right-'] as $physical) {
            $this->assertStringNotContainsString($physical, $unprefixed, sprintf(
                'The facet panel uses the physical-direction utility `%s`. It does not mirror '
                . 'under dir="rtl", so the control is wrong in Arabic only — the direction nobody '
                . 'checks first. Use the `ltr:`/`rtl:` pair, as the categories and brands widgets '
                . 'above it already do.', $physical
            ));
        }
    }

    public function test_the_spacing_on_every_control_is_declared_for_both_directions(): void
    {
        $block = $this->block();

        $ltr = preg_match_all('/\bltr:[a-z]+-/', $block);
        $rtl = preg_match_all('/\brtl:[a-z]+-/', $block);

        $this->assertGreaterThan(0, $ltr, 'premise: the panel really does use logical utilities.');

        $this->assertSame($ltr, $rtl, sprintf(
            'The panel declares %d `ltr:` utilities and %d `rtl:` ones. An unpaired logical '
            . 'utility is a control with spacing in one direction and none in the other, which '
            . 'reads as a misaligned checkbox in Arabic and nothing at all in English.', $ltr, $rtl
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | the accessible shape, asserted on the source as well as the DOM
    |--------------------------------------------------------------------------
    */

    public function test_the_facet_group_is_a_fieldset_with_a_legend(): void
    {
        $block = $this->block();

        $this->assertStringContainsString('<fieldset', $block);
        $this->assertStringContainsString('<legend', $block,
            'A facet is a GROUP. A screen reader announces a `<legend>` with every option inside '
            . 'it; a sibling heading is read once and then each checkbox is read bare — which is '
            . 'how a shopper hears five unexplained terms in a row.');
    }

    public function test_the_decorative_stars_are_hidden_from_assistive_technology(): void
    {
        $block = $this->block();

        $this->assertMatchesRegularExpression('/aria-hidden="true"[^>]*>\s*\{\{\s*str_repeat/', $block,
            'The star glyphs duplicate the text label beside them, so a screen reader must not '
            . 'read them. Unhidden, the shopper hears the rating twice — once as five identical '
            . 'glyph names and once as the real label.');
    }
}
