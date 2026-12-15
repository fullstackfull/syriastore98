<?php

namespace Tests\Unit\Ui;

use Tests\TestCase;

/**
 * `GAP-378` / `P06-06` — `/platform/approvals` PUSHED THE WHOLE DOCUMENT 484px SIDEWAYS AT PHONE
 * WIDTH, AND THE REGISTER'S OPEN QUESTION HAD THE WRONG SUBJECT.
 * =================================================================================================
 *
 * `GAP-378` recorded the figure, bisected it to the screen's own table, and then stopped at
 * *"its `.table-responsive` wrapper computes `overflow-x: auto` and is 316px wide, and why it does
 * not contain the table is unresolved"*. It does contain the table. What it does not contain is
 * the reject form's VISUALLY HIDDEN LABEL.
 *
 * MEASURED 2026-12-01 on the preview fixture, Chromium via Playwright, `APP_DEBUG` off, toggling
 * one arm at a time at a 390px viewport and reading `document.documentElement.scrollWidth`:
 *
 *     baseline                                     874   (viewport 390 -> +484)
 *     hide the <caption class="visually-hidden">    874   -- no change
 *     table th/td `position: static`                874   -- no change; the sticky headers are innocent
 *     hide label.visually-hidden                    390   -- ZERO
 *     .table-responsive `position: relative`        390   -- ZERO, wrapper still 316/1230
 *     hide table.ss-table                           390
 *
 * Bootstrap's `.visually-hidden` is `position: absolute` with `auto` offsets, so it resolves
 * against the nearest POSITIONED ancestor, and an absolutely positioned box is not clipped by an
 * ancestor's `overflow` unless that ancestor is its containing block. `.table-responsive` is
 * `position: static`, so the label's containing block was outside the scroll container; its static
 * position sits inside the 735px Decision column at x=874, which IS the document width.
 *
 * THE SAME MECHANISM, ALREADY WRITTEN DOWN, ON A WRAPPER THAT HAD NOT BEEN GIVEN THE FIX.
 * `.ss-visually-hidden`'s own docblock in `store-syria-ds.css` records the order board's 57 escaped
 * labels (+295px, `P2.5-DESIGN-B`) and ends *"Any new scrolling component holding one of these
 * needs the same."* `.ss-table-wrap` is such a component and did not have it. So this was not an
 * unresolved mystery in the register — it was a rule in the design system that the next scrolling
 * component had not applied.
 *
 * WHY `.ss-table-wrap` AND NOT BOOTSTRAP'S `.table-responsive`. `position: relative` makes an
 * element a containing block for its absolutely positioned descendants, which is exactly what is
 * wanted here and exactly what would be unwanted on `.table-responsive`: that class wraps the
 * grids of all 70 vendored modules, whose action dropdowns depend on escaping it, and clipping
 * them would be a far larger regression than the one being fixed. `.ss-table-wrap` is
 * first-party, was used by **ten** views before this change and eleven with this screen, and none
 * of the eleven holds a dropdown — checked before changing it. The count is given both ways on
 * purpose: a reader counting today gets eleven and would otherwise read the claim as stale. The
 * screen's tables now use the design system's wrapper beside the design system's table.
 *
 * WHAT THIS FILE CAN AND CANNOT PROVE, stated rather than implied — the same division
 * `KanbanDoesNotOverflowTest` draws for the board. The Unit suite has no browser, so it cannot
 * measure a `scrollWidth`. It asserts the two DECLARATIONS that make the difference and answers
 * *"did somebody take this out again?"*. The behavioural proof is
 * `tests/Support/bin/measure-operator-nav-responsive.cjs`, which drives the real operator screens
 * in Chromium at 390/768/1024/1440 x light/dark x ar-rtl + en-ltr and prints each document's
 * overflow: **8 findings before this change and 0 after**, 64 of 64 cells, 0 premise failures,
 * every other screen unchanged at +0.
 *
 * AND THE SCREEN LOOKS CORRECT AT DESKTOP WIDTHS EITHER WAY, which is why a source ratchet is
 * worth having at all: the overflow is 0 at 1024px and above, so nobody reviewing this screen on a
 * laptop would see the regression if the class were changed back.
 */
class ScrollWrapperIsAPositioningContextTest extends TestCase
{
    private const CSS = 'public/css/store-syria-ds.css';
    private const VIEW = 'resources/views/platform/approvals.blade.php';

    private function css(): string
    {
        $path = base_path(self::CSS);
        $this->assertFileExists($path, 'premise: the design system stylesheet is where it is expected');

        return (string) file_get_contents($path);
    }

    /**
     * The view's SOURCE with Blade comments stripped. This file's own docblock names
     * `.table-responsive` and `.ss-table-wrap`, and so does the view's — CLAUDE.md records eight
     * occasions where a census was satisfied, or broken, by prose about the very thing it
     * measures, and this assertion is a census over markup that is commented in both directions.
     */
    private function viewMarkup(): string
    {
        $path = base_path(self::VIEW);
        $this->assertFileExists($path, 'premise: the approvals view is where it is expected');

        $source = (string) file_get_contents($path);

        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
    }

    /** The declaration that stops the hidden labels resolving against the page. */
    public function test_the_table_scroll_wrapper_is_a_positioning_context(): void
    {
        $this->assertMatchesRegularExpression(
            '/\.ss-table-wrap\s*\{[^}]*position:\s*relative/s',
            $this->css(),
            '`.ss-table-wrap` must declare `position: relative`. Without it every '
            . '`visually-hidden` label inside a horizontally scrolling table resolves against an '
            . 'ancestor outside the scroll container and widens the document -- measured at +484px '
            . 'on /platform/approvals at a 390px viewport, and 0 with it.'
        );
    }

    /**
     * It must still be the thing that scrolls. A "fix" that dropped `overflow-x: auto` would also
     * zero the document overflow, by making a 1230px table unreachable on a phone.
     */
    public function test_the_wrapper_is_still_its_own_scroll_container(): void
    {
        $css = $this->css();

        $this->assertMatchesRegularExpression(
            '/\.ss-table-wrap\s*\{[^}]*overflow-x:\s*auto/s',
            $css,
            'the wrapper must still scroll horizontally, or a wide table cannot be read on a phone'
        );
        $this->assertMatchesRegularExpression(
            '/\.ss-table-wrap\s*\{[^}]*width:\s*100%/s',
            $css,
            'and it must still take its parent\'s width rather than its content\'s'
        );
    }

    /**
     * `contain: paint` zeroes the same figure — measured, it does — and is rejected for the reason
     * the board rejected it: it clips focus rings and any deliberate overflow with them. If it
     * ever appears here, this test says why not.
     */
    public function test_the_wrapper_is_not_fixed_with_paint_containment(): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/\.ss-table-wrap\s*\{[^}]*contain:\s*paint/s',
            $this->css(),
            '`contain: paint` on `.ss-table-wrap` would clip the focus ring of every control '
            . 'inside a scrolling table. The positioning context is the fix.'
        );
    }

    /**
     * BOOTSTRAP'S WRAPPER IS DELIBERATELY UNTOUCHED, and that is an assertion rather than a note:
     * a reader who finds this fix and generalises it to `.table-responsive` would clip the action
     * dropdowns of every vendored module's grid.
     */
    public function test_the_fix_is_not_generalised_onto_bootstraps_wrapper(): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/^\s*\.table-responsive\s*\{[^}]*position:\s*relative/ms',
            $this->css(),
            'the design system must not make Bootstrap\'s `.table-responsive` a containing block. '
            . 'It wraps the grids of all 70 vendored modules and their action dropdowns rely on '
            . 'escaping it; this fix belongs on the first-party wrapper.'
        );
    }

    /**
     * THE SCREEN MUST KEEP USING THE WRAPPER THAT CARRIES THE FIX. The declaration above is
     * useless to this screen if its tables go back into `.table-responsive`, and at a laptop width
     * the two are indistinguishable.
     */
    public function test_the_approvals_screen_wraps_its_tables_in_the_design_systems_wrapper(): void
    {
        $markup = $this->viewMarkup();

        $this->assertSame(
            2,
            preg_match_all('/<div class="ss-table-wrap">/', $markup),
            'both tables on /platform/approvals must sit in `.ss-table-wrap`, which is the '
            . 'positioning context their visually hidden labels need.'
        );
        $this->assertSame(
            0,
            preg_match_all('/class="[^"]*\btable-responsive\b/', $markup),
            'a table on this screen is back in Bootstrap\'s `.table-responsive`, which is not a '
            . 'containing block: `GAP-378` measured +484px of document overflow at 390px that way.'
        );
    }

    /**
     * THE PREMISE THE WHOLE FIX RESTS ON: there really is an absolutely positioned box inside
     * those wrappers. If the label ever goes away the fix becomes preventative rather than load
     * bearing, and this assertion is where that is noticed — it is not a reason to remove it.
     */
    public function test_premise_the_screen_really_holds_a_visually_hidden_box_inside_a_table(): void
    {
        $markup = $this->viewMarkup();

        $this->assertGreaterThan(
            0,
            preg_match_all('/class="visually-hidden"/', $markup),
            'premise: the screen carries visually hidden boxes (the reject form\'s label and the '
            . 'tables\' captions). They are the escapees `GAP-378` measured.'
        );

        /* AND SPECIFICALLY THE ONE THAT WAS MEASURED ESCAPING. The captions match the assertion
           above and are innocent -- hiding them changed the document width by nothing, because a
           caption's static position is at the table's left edge, inside the viewport. The box that
           sat at x=874 is the reject form's label, in the 735px Decision column, so the premise
           has to name it or it is satisfied by the two boxes that were never the problem. */
        $this->assertSame(
            1,
            preg_match_all('/<label class="visually-hidden" for="reason-/', $markup),
            'premise: the reject form\'s hidden label -- the box measured at x=874, which IS the '
            . 'document width -- is still inside the scrolling table. If it has gone, the '
            . 'positioning context above is preventative rather than load bearing, which is worth '
            . 'knowing and is not a reason to remove it.'
        );
    }
}
