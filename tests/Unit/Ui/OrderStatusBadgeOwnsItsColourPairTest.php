<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * TWO PHASE-2.5 CONTRAST REPAIRS COLLIDED IN DARK MODE, AND THE `!important` ONE WON: 1.8:1.
 * =================================================================================================
 *
 * FOUND BY MEASUREMENT, 2026-12-01, by the first UNFILTERED run of the fragment harness
 * (`shoot-fragments.cjs`, 27 of 29 surfaces, 106 captures, 48 findings):
 *
 *     order-note-author / en-ltr-dark   1.8:1 needs 4.5   button.btn-badge…  "Status : Pending"
 *     order-note-author / ar-rtl-dark   1.8:1 needs 4.5   button.btn-badge…  "الوضع : معلق"
 *     order-view-modal  / en-ltr-dark   2.5:1 needs 4.5   a.btn.btn-sm.btn-success  "Edit Order"
 *     order-view-modal  / ar-rtl-dark   2.5:1 needs 4.5   a.btn.btn-sm.btn-success  "تعديل الطلب"
 *
 * WHICH RULE WINS WAS READ FROM THE BROWSER, not reasoned about: `CSS.getMatchedStylesForNode`
 * over CDP, in cascade order, on the live `.order_status_btn` in dark mode. Both of these had a
 * colour nobody could find by grep.
 *
 * FINDING 1 -- THE STATUS BUTTON. Three rules matched its colour, in this order:
 *
 *     .ss-badge--warning                                   color: var(--ss-warning-fg)
 *     html[data-ss-theme="dark"] body .order_status_btn    color: var(--ss-fg, #e6eceb)
 *                                                          background: var(--ss-surface-sunken)
 *     [data-ss-theme="dark"] .btn-info                     color: var(--ss-cyan-900) !important
 *
 * The middle rule is a deliberate dark-mode repair: a light label on a SUNKEN surface, measured
 * at rgb(31,35,42). The last rule is a different deliberate repair, and its own note states its
 * premise -- "`.btn-info` IS THE ONE CHIP THE HOST DOES NOT CHANGE WITH THE THEME -- it is
 * `#e8f8ff` in both sheets". That premise is FALSE on this element, because the rule above it
 * replaced the background; so `--ss-cyan-900` (#13525f, chosen to clear 8.04:1 on pale cyan)
 * landed on near-black and measured 1.8:1.
 *
 * THE REPAIR IS A SCOPE, NOT A COLOUR. `.ss-badge` already pairs its own foreground with its own
 * fill, which is the whole point of the token pair, so the host-chip override now yields to it:
 * `:not(.ss-badge)`. One rule still, one colour still -- `SoftButtonContrastOverrideTest`'s
 * conditions are untouched -- and the chip keeps its repair everywhere it really is a pale chip.
 *
 * FINDING 2 -- "EDIT ORDER". `a.btn.btn-sm.btn-success` measured fg rgb(94,184,57) on a COMPOSITED
 * WHITE background, in DARK mode, because `.modal-content` stays white on these screens (the F126
 * condition the fragment evidence README records). The design system already analyses this class
 * in terms: `--bs-btn-bg` is `var(--third-color)`, which resolves transparent, "so it is green
 * text on the PAGE with a 0px border -- not a soft button at all". It fixes the light-mode text
 * colour and states plainly that the FILL is out of scope, because `.btn-success` is used across
 * 70 vendored modules.
 *
 * So this one is repaired AT THE CALL SITE, which is the precedent this repository already set
 * twice (finance/withdrawals' reject submit, AppSetting's Delete Store): a `.ss-btn--*` variant
 * carries a fill and a label that flip together, so it is correct on a white modal and on a dark
 * page alike. A blanket dark-mode `color: var(--ss-success-fg)` would have been WRONG in the
 * other direction -- #7fd6a0 is a light green, and on this white modal that is worse than what
 * was there.
 */
class OrderStatusBadgeOwnsItsColourPairTest extends TestCase
{
    use StripsSourceComments;

    private const SHEET = 'public/css/store-syria-ds.css';
    private const ORDER_SHOW = 'resources/views/order/order_show.blade.php';

    /**
     * THE SCOPE, ON EVERY `.btn-info` SELECTOR IN THE OVERRIDE. Scoped to the rule, not to the
     * file: CLAUDE.md records a 44px mutation that survived because another component in the same
     * 7,000-line sheet carried the same rule, so this reads the one declaration block and counts
     * its selectors.
     */
    public function test_the_host_info_chip_override_yields_to_the_design_system_badge(): void
    {
        $css = $this->sourceWithoutComments(self::SHEET);

        $this->assertSame(
            1,
            preg_match('/((?:[^{}]*\.btn-info[^{}]*,\s*)*[^{}]*\.btn-info[^{}]*)\{([^}]*--ss-cyan-900[^}]*)\}/s', $css, $m),
            'the `.btn-info` colour override that takes `--ss-cyan-900` is not in the stylesheet, '
            . 'so this file is asserting nothing. If it was deliberately removed, re-measure '
            . '`.order_status_btn` in dark mode before deleting this test.'
        );

        $selectors = array_values(array_filter(array_map('trim', explode(',', $m[1]))));

        $this->assertGreaterThanOrEqual(
            4,
            count($selectors),
            'the override lost selectors; it covers both themes and the :not(:hover) arm'
        );

        foreach ($selectors as $selector) {
            $this->assertStringContainsString(
                ':not(.ss-badge)',
                $selector,
                "the selector `$selector` still reaches an element that carries `.ss-badge`. "
                . '`.ss-badge` pairs its own foreground with its own fill; this override assumes a '
                . "pale `#e8f8ff` chip, and on the order status button -- where\n"
                . "`html[data-ss-theme=\"dark\"] body .order_status_btn` replaces the background "
                . "with `--ss-surface-sunken` -- that assumption put #13525f on rgb(31,35,42) and "
                . 'measured 1.8:1.'
            );
        }
    }

    /**
     * PREMISE, BOTH DIRECTIONS. The badge pair has to exist for the override to yield TO something,
     * and the sunken-surface repair has to still be there for the collision to be the one measured.
     */
    public function test_premise_the_badge_pairs_its_own_foreground_and_fill(): void
    {
        $css = $this->sourceWithoutComments(self::SHEET);

        foreach (['success', 'warning', 'danger', 'info'] as $tone) {
            $this->assertSame(
                1,
                preg_match('/\.ss-badge--' . $tone . '\s*\{([^}]*)\}/', $css, $m),
                "`.ss-badge--$tone` is not defined, so the override has nothing to yield to"
            );
            $this->assertStringContainsString("--ss-$tone-bg", $m[1], "`.ss-badge--$tone` sets no fill");
            $this->assertStringContainsString("--ss-$tone-fg", $m[1], "`.ss-badge--$tone` sets no label colour");
        }

        /* THE SUNKEN REPAIR IS IN `custom.css`, NOT IN THE DESIGN SYSTEM, and the RTL sheet
           carries its own copy. Measured 2026-12-01: `public/css/custom.css` and
           `public/css/rtl-custom.css` each hold the rule, which is why both are read here -- a
           fix applied to one of a duplicated pair is live in one direction only, the same shape
           as the four copies of the storefront layout CLAUDE.md records. */
        foreach (['public/css/custom.css', 'public/css/rtl-custom.css'] as $hostSheet) {
            $this->assertMatchesRegularExpression(
                /* `[,)]` ENDS THE TOKEN NAME, because a mutation renaming it to
                   `--ss-surface-sunken-removed` SURVIVED the first draft of this assertion: the
                   new name contains the old one as a prefix. A token census has to end the name. */
                '/\.order_status_btn[^{]*\{[^}]*--ss-surface-sunken[,)]/s',
                $this->sourceWithoutComments($hostSheet),
                $hostSheet . ': the dark-mode sunken-surface repair for `.order_status_btn` is '
                . 'gone. It is the rule whose background the `.btn-info` override was colliding '
                . 'with, so without it this test measures a collision that no longer happens -- '
                . 're-measure before changing the scope above.'
            );
        }

        $this->assertMatchesRegularExpression(
            '/--ss-surface-sunken\s*:/',
            $css,
            'the design system no longer defines `--ss-surface-sunken`, so the host rule that '
            . 'reads it falls back to its literal and the measurement above no longer describes '
            . 'the product'
        );
    }

    /**
     * "EDIT ORDER" TAKES A DESIGN-SYSTEM BUTTON. `.btn-success` has no fill at all here, so its
     * label is measured against whatever is behind it -- a white modal in dark mode, at 2.5:1.
     */
    public function test_the_order_modal_primary_action_uses_a_paired_button(): void
    {
        $source = $this->sourceWithoutComments(self::ORDER_SHOW);

        $this->assertSame(
            1,
            preg_match('/<a[^>]*>\s*\{\{ __\(\'Edit Order\'\) \}\}/s', $source, $m),
            self::ORDER_SHOW . ': no "Edit Order" anchor to measure'
        );

        $this->assertStringNotContainsString(
            'btn-success',
            $m[0],
            self::ORDER_SHOW . ': "Edit Order" still carries `.btn-success`, whose `--bs-btn-bg` is '
            . '`var(--third-color)` and resolves TRANSPARENT -- so the label is measured against '
            . 'whatever is behind it. In dark mode inside the order-view modal, whose '
            . '`.modal-content` stays white, that measured 2.5:1.'
        );
        $this->assertMatchesRegularExpression(
            '/class="[^"]*\bss-btn\b[^"]*\bss-btn--primary\b/',
            $m[0],
            self::ORDER_SHOW . ': "Edit Order" does not use the design system button. '
            . '`.ss-btn--primary` pairs `--ss-brand` with `--ss-on-brand`, so foreground and '
            . 'background flip together and no surface can separate them -- the same repair, for '
            . "the same reason, as finance/withdrawals' reject submit and AppSetting's Delete Store."
        );
    }
}
