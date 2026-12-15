<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `a.alert-link` MEASURED 2.657:1 IN DARK, AND THE OBVIOUS REPAIR IS INERT. (finding (b) of the D-25 shared-chrome run, 2026-11-30)
 * =================================================================================================
 *
 * `/modules/add` renders `alert alert-info` with an `a.alert-link`. Another lane diagnosed this
 * fully and could not judge the repair; this file is the judgement, and it rests on a browser
 * measurement rather than on specificity arithmetic.
 *
 * MEASURED 2026-12-01 by `docs/development/phase-2.5/tools/measure-alert-link-cascade.cjs`, both
 * themes, `APP_DEBUG` off, the compositing text-node walk, with the winning rule read out of the
 * browser's own cascade (`CSS.getMatchedStylesForNode`):
 *
 *     dark    #7894c6 on #d8f4f7   2.657:1  FAIL   winner: the host anchor arm, !important
 *     light   #1e6166 on #d8f4f7   6.156:1  PASS   winner: .alert-info .alert-link  (vendored)
 *
 * So LIGHT NEEDS NOTHING: the vendored theme's own `.alert-info .alert-link { color: #1e6166 }`
 * already clears AA with margin on that ground. Dark fails because
 * `public/css/custom.css`'s brand-ink arm repaints every anchor inside `.dash-content` with
 * `!important`, while `.alert-info`'s `--bs-alert-bg: #d8f4f7` stays LIGHT in dark — the same
 * light-surface-in-dark condition the design notes already carry for `.modal-content`.
 *
 * THE OBVIOUS REPAIR IS INERT, AND THAT IS THE MEASUREMENT THAT DECIDED THIS. Three candidates
 * were injected into the live page and the ratio re-read after each:
 *
 *     A  undo arm, no !important            (0,4,3)   ->  #7894c6  2.657:1  INERT
 *     B  undo arm, WITH !important          (0,4,3)   ->  #7894c6  2.657:1  INERT
 *     C  undo arm repeating the exclusions  (0,10,3)  ->  #24757c  4.655:1  wins
 *
 * **B is the one worth recording.** Adding `!important` is what a developer tries next when A does
 * nothing, and it STILL loses — `!important` against `!important` is decided by specificity, and
 * the host arm is (0,8,3): `:not(.list-group-item.active)` contributes TWO classes, so the
 * handover's (0,5,3) undercounted it. An inert class reads as a finished repair and this project
 * has shipped that twice.
 *
 * C WORKS AND IS STILL NOT THE REPAIR. It clears AA at 4.655:1, but it needs a ten-class selector
 * repeating five `:not()`s, and it would paint the link a DIFFERENT ink in dark than in light on a
 * background that is IDENTICAL in both themes — a divergence with no cause.
 *
 * SO THE REPAIR IS THE EXCLUSION, which is this file's own recorded precedent, twice over.
 * `custom.css` already excludes `.page-link` and `.list-group-item.active` from that arm rather
 * than undoing them below, and says why in terms: *"this arm is (0,6,3) and carries `!important`:
 * no honest undo arm beats it"*, and *"The white ink that belongs on that fill is supplied by
 * store-syria-ds.css, which can win once this stops shouting."* `.alert-link` is the third member
 * of that family. Excluded, the vendored ink applies in dark too, at **6.156:1** — a better ratio
 * than C's, with no new rule and no new hex.
 *
 * AND NO UNDERLINE IS ADDED, because the cue is already there and is not colour: measured, the
 * link is `font-weight: 700` against surrounding text at `400`. WCAG 1.4.1 is satisfied by a
 * non-colour difference, bold is one, and adding an underline would be an unrequested visual
 * change to a surface whose appearance nobody has asked about.
 *
 * `public/css/custom.css` AND `public/css/rtl-custom.css` ARE TWINS, so the change lands twice —
 * and a repair applied to one of a duplicated pair is live in one direction only, which is the
 * shape CLAUDE.md records for the four copies of the storefront layout.
 */
class AlertLinkInkFollowsTheAlertTest extends TestCase
{
    use StripsSourceComments;

    /** Both twins. A fix in one is live in one direction only. */
    private const HOST_SHEETS = [
        'public/css/custom.css',
        'public/css/rtl-custom.css',
    ];

    private const VENDORED = 'public/assets/css/style.css';
    private const VENDORED_DARK = 'public/assets/css/style-dark.css';

    /** The arm's selector, found by its distinctive tail rather than by a line number. */
    private function brandInkAnchorArm(string $sheet): string
    {
        $css = $this->sourceWithoutComments($sheet);

        $this->assertSame(
            1,
            preg_match(
                '/(html\[data-ss-theme="dark"\] body \.dash-content\s+a(?::not\([^)]*\))+)\s*\{/',
                $css,
                $m
            ),
            $sheet . ': the dark brand-ink anchor arm is not in this sheet, so nothing below '
            . 'measures it. It is the rule that repaints every anchor inside `.dash-content`.'
        );

        return $m[1];
    }

    public function test_the_dark_anchor_arm_excludes_the_alert_link_in_both_twins(): void
    {
        foreach (self::HOST_SHEETS as $sheet) {
            $this->assertStringContainsString(
                ':not(.alert-link)',
                $this->brandInkAnchorArm($sheet),
                $sheet . ": the dark brand-ink anchor arm still reaches `a.alert-link`.\n"
                . "MEASURED: #7894c6 on #d8f4f7 = 2.657:1 in dark, against 6.156:1 in light where\n"
                . "the vendored `.alert-info .alert-link` wins. An undo arm cannot fix this -- one\n"
                . "at (0,4,3) is INERT against this arm even WITH `!important`, measured both ways.\n"
                . 'The exclusion is the same remedy this sheet already applies to `.page-link` and '
                . '`.list-group-item.active`, for the same stated reason.'
            );
        }
    }

    /**
     * THE TWINS AGREE, CHARACTER FOR CHARACTER. Two sheets with the "same" rule written slightly
     * differently is how a repair ends up live in one direction only.
     */
    public function test_both_twins_carry_the_identical_arm(): void
    {
        $arms = array_map(fn (string $sheet): string => $this->brandInkAnchorArm($sheet), self::HOST_SHEETS);

        $this->assertSame(
            $arms[0],
            $arms[1],
            'public/css/custom.css and public/css/rtl-custom.css declare DIFFERENT brand-ink anchor '
            . 'arms. They are twins: a selector that differs between them is a rule that behaves '
            . 'differently in LTR and RTL, which no reader would expect and no test but this one '
            . 'would catch.'
        );
    }

    /**
     * PREMISE, AND IT IS THE WHOLE BASIS OF THE REPAIR: the vendored theme supplies the ink the
     * exclusion falls back to, in BOTH its sheets, and it is the value measured at 6.156:1.
     *
     * If the vendored rule ever changes, the exclusion stops being a repair and becomes a removal,
     * and this is the assertion that says so instead of the screen going quiet.
     */
    public function test_premise_the_vendored_theme_supplies_the_alert_link_ink_in_both_sheets(): void
    {
        foreach ([self::VENDORED, self::VENDORED_DARK] as $sheet) {
            $css = $this->sourceWithoutComments($sheet);

            $this->assertSame(
                1,
                preg_match('/\.alert-info \.alert-link\s*\{([^}]*)\}/', $css, $m),
                $sheet . ' no longer declares `.alert-info .alert-link`. The exclusion in the host '
                . 'sheets relies on it: with the brand-ink arm no longer reaching the link, THIS is '
                . 'the rule that paints it, and it measured 6.156:1 on #d8f4f7.'
            );
            $this->assertStringContainsString(
                '#1e6166',
                $m[1],
                $sheet . ": `.alert-info .alert-link`'s colour has moved from #1e6166, which is the "
                . 'value measured at 6.156:1 on the alert ground. Re-measure before accepting a '
                . 'different one -- the exclusion hands the link to this rule.'
            );
        }

        /* And the ground itself, which is what makes this a light-surface-in-dark problem. */
        $this->assertMatchesRegularExpression(
            '/\.alert-info\s*\{[^}]*--bs-alert-bg:\s*#d8f4f7/s',
            $this->sourceWithoutComments(self::VENDORED_DARK),
            self::VENDORED_DARK . ": `.alert-info`'s background is no longer the light #d8f4f7 in "
            . 'the DARK sheet. That light ground in dark mode is the whole reason this defect '
            . 'existed; if it has become dark, re-measure, because the vendored dark ink #1e6166 '
            . 'would then be the failure instead.'
        );
    }

    /**
     * AND THE EXCLUSION LIST IS THE MEASURED ONE, not a growing habit. Each member is a rule the
     * host arm must not reach, and `custom.css` records a measurement for each. Counting them
     * stops a sixth arriving unexamined — the arm's whole risk is breadth.
     */
    public function test_the_exclusion_list_is_exactly_the_six_measured_members(): void
    {
        foreach (self::HOST_SHEETS as $sheet) {
            $arm = $this->brandInkAnchorArm($sheet);

            preg_match_all('/:not\(([^)]*)\)/', $arm, $m);

            $this->assertSame(
                ['.btn', '.ss-btn', '.nav-link', '.page-link', '.list-group-item.active', '.alert-link'],
                $m[1],
                $sheet . ": the dark anchor arm's exclusion list has moved. Every member is a\n"
                . "measurement recorded in that sheet: `.btn` and `.ss-btn` are filled buttons\n"
                . "whose white label is already compliant (`.ss-btn` slipped through `:not(.btn)`\n"
                . "once and put rgb(120,148,198) on cyan at 1.47:1), `.nav-link` and\n"
                . "`.list-group-item.active` sit on the brand fill, `.page-link`'s active state\n"
                . 'does too, and `.alert-link` sits on a LIGHT alert ground that stays light in '
                . 'dark. A seventh needs its own measurement, not just room in the list.'
            );
        }
    }
}
