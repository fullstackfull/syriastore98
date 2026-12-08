<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P03-D-07` — THE PLATFORM SITE'S FOCUS RING COVERS FORM CONTROLS, WHICH IT DID NOT.
 * =================================================================================================
 *
 * `public/css/store-syria-platform.css` carries one site-wide `:focus-visible` rule, introduced
 * with the comment *"it is identical on every interactive element on the site"*. The selector list
 * was `a`, `button`, `summary`, `[tabindex]` — which is every interactive element on that site
 * EXCEPT an `<input>`, a `<select>` and a `<textarea>`, none of which carries a `tabindex` because
 * none of them needs one. So the documentation search field fell through to the user agent's ring.
 *
 * MEASURED IN REAL CHROMIUM, reached by Tab, by
 * `tests/Support/bin/check-platform-docs-keyboard-live.cjs`: outline `rgb(16,16,16)` on
 * `rgb(27,31,37)` = **1.15:1**, against WCAG 1.4.11's 3:1 floor, on the three documentation
 * surfaces that render the field, in both languages, **DARK ONLY** — 6 findings. Light mode passed,
 * which is why nothing had caught it: the UA ring is near-black and the light surface near-white,
 * so it reads about 10:1 there by luck rather than by design. One element away, the neighbouring
 * `<button>` read **7.60:1**: the design system's dark ring landing exactly as declared. Evidence:
 * `docs/development/phase-3/evidence/p03-d07-docs-keyboard-2026-12-06/`.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY A SOURCE RATCHET AS WELL AS THE BROWSER RUN
 * -------------------------------------------------------------------------------------------------
 *
 * The browser run is the instrument and this is not a substitute for it: this file reads a
 * stylesheet and cannot prove a browser paints anything. What it can do is run in the ordinary
 * suite, in seconds, on every change — the live harness needs Playwright, a capture stage and about
 * a minute, so it is not what will notice the next time somebody rewrites a selector list.
 *
 * AND THE COMMENT IS STRIPPED BEFORE THE ASSERTION, which is not pedantry here: the fix's own
 * explanatory comment, three lines above the rule, contains the words `input`, `select` and
 * `textarea` as prose. A census that reads comments can be satisfied by prose about the thing it
 * measures — CLAUDE.md records eight instances, one of them a CSS comment recording that a draft
 * had used `position: relative`. This test would have passed against the reverted fix.
 *
 * Proved by reverting: with the three element names removed from the selector list, every case here
 * fails; with the comment left in place and the selector reverted, the stripped read still fails,
 * which is the half that matters.
 */
class PlatformSiteFocusRingCoversFormControlsTest extends TestCase
{
    private const STYLESHEET = 'public/css/store-syria-platform.css';

    /** The three the list was missing, and the three it already had. */
    private const CONTROLS = ['input', 'select', 'textarea'];
    private const ALREADY_COVERED = ['a', 'button', 'summary'];

    /** The stylesheet with every `/* … *\/` comment removed. */
    private function css(): string
    {
        $raw = (string) file_get_contents(__DIR__ . '/../../../' . self::STYLESHEET);

        return (string) preg_replace('~/\*.*?\*/~s', '', $raw);
    }

    /**
     * The one rule, as a selector list, read from the stripped stylesheet.
     *
     * Keyed on the DECLARATION rather than on a line, so an insertion above it cannot make this
     * test cite the wrong block — the project's convention, and the reason the gateway inventory
     * was converted from line keys to method keys.
     */
    private function selectorList(): string
    {
        $css = $this->css();

        $this->assertStringContainsString('.ss-ps a:focus-visible', $css,
            'The platform site\'s shared focus rule is gone from ' . self::STYLESHEET
            . '. If it moved, this test must move with it; if it was deleted, every keyboard '
            . 'user on the public site has lost their focus ring.');

        $start = strpos($css, '.ss-ps a:focus-visible');
        $brace = strpos($css, '{', $start);

        $this->assertNotFalse($brace, 'the focus rule has no body');

        return substr($css, $start, $brace - $start);
    }

    #[Test]
    public function test_the_shared_focus_rule_covers_every_form_control(): void
    {
        $selectors = $this->selectorList();

        foreach (self::CONTROLS as $element) {
            $this->assertStringContainsString(".ss-ps {$element}:focus-visible", $selectors, sprintf(
                'The platform site\'s shared focus rule does not cover <%s>. A form control carries '
                . 'no `tabindex`, so it is not reached by the `[tabindex]` arm either, and it falls '
                . 'through to the user agent\'s own ring — measured at 1.15:1 in dark mode on the '
                . 'documentation search field, against WCAG 1.4.11\'s 3:1. The whole fix is the '
                . 'element name in this list.',
                $element
            ));
        }
    }

    /**
     * BOTH DIRECTIONS. A list that covers form controls and has lost `a` or `button` is not a
     * repair, and a test that only checked the three new names would call it one.
     */
    #[Test]
    public function test_it_still_covers_what_it_always_covered(): void
    {
        $selectors = $this->selectorList();

        foreach (array_merge(self::ALREADY_COVERED, ['[tabindex]']) as $element) {
            $this->assertStringContainsString(".ss-ps {$element}:focus-visible", $selectors,
                "The shared focus rule has stopped covering `{$element}`, which it covered before "
                . 'the form controls were added to it.');
        }
    }

    /**
     * THE RING IS THE DESIGN SYSTEM'S TOKEN, not a colour written into this rule.
     *
     * This is what makes the fix a one-line change rather than a new colour decision: the token
     * already answers differently in the two appearances (`--ss-focus-ring` is `--ss-blue-500` in
     * light and `--ss-cyan-400` in dark), which is why the neighbouring button measured 7.60:1 in
     * dark while the UA's ring measured 1.15:1 on the input beside it.
     */
    #[Test]
    public function test_the_ring_is_drawn_with_the_design_system_token(): void
    {
        $css = $this->css();
        $start = strpos($css, '.ss-ps a:focus-visible');
        $end = strpos($css, '}', (int) $start);
        $rule = substr($css, (int) $start, (int) $end - (int) $start);

        $this->assertStringContainsString('var(--ss-focus-ring)', $rule,
            'The shared focus rule no longer draws the design system\'s ring token, so the two '
            . 'appearances would get the same colour and one of them would be the wrong one.');
        $this->assertStringContainsString('var(--ss-focus-width)', $rule);
        $this->assertStringContainsString('var(--ss-focus-offset)', $rule);
    }

    /**
     * THE PREMISE THIS TEST RESTS ON: the search field really has no `tabindex`.
     *
     * Without it the `[tabindex]` arm would have covered the field all along and the measurement
     * above would have no explanation — so the explanation is asserted rather than asserted of.
     */
    #[Test]
    public function test_premise_the_documentation_search_field_carries_no_tabindex(): void
    {
        $form = (string) file_get_contents(
            __DIR__ . '/../../../resources/views/platform/docs/_search-form.blade.php'
        );

        $this->assertStringContainsString('class="ss-ps-docsearch__input"', $form,
            'the documentation search field is not where this premise expects it');
        $this->assertStringNotContainsString('tabindex', $form,
            'The documentation search form now sets a `tabindex`. If it does, the `[tabindex]` arm '
            . 'of the focus rule covers the field and the measured 1.15:1 has a different cause '
            . 'than the one recorded here — re-measure before trusting either.');
    }
}
