<?php

namespace Tests\Unit\Ui;

use App\Support\Branding\StoreColour;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * THE MERCHANT ADMIN'S FOCUS INDICATOR — ASKED THE STOREFRONT'S QUESTION, AND THE ANSWER IS NO.
 * =================================================================================================
 *
 * **AUTHORITY AND OUTCOME, recorded here so a later reader cannot mistake what happened.** A
 * two-tone focus indicator was authorised for the STOREFRONT on 2026-12-06: a single ring colour
 * cannot reach 3:1 against three theme brand colours plus a merchant's own configured colour, and
 * 104 weak-indicator findings were measured there. The same authorisation covered the merchant
 * admin **if the admin layer had the same defect**. It was measured on 2026-12-06 and **it does
 * not**, so the ring's COLOUR is unchanged and this file is the arithmetic that says why — which is
 * the answer that was asked for in preference to a change made for symmetry.
 *
 * **BUT THE SHEET DID CHANGE LATER THE SAME DAY, FOR A DIFFERENT REASON, AND THIS PARAGRAPH ONCE
 * SAID "THE ADMIN FOCUS LAYER IS UNCHANGED" FULL STOP — WHICH WOULD NOW MISLEAD.** A prior question
 * arrived from the platform-site lane: does the ring paint on every interactive element at all?
 * Measured, it did not. `public/css/store-syria-a11y.css` §1 has no selector hole — it is
 * `*:focus-visible` — but the vendored host theme suppresses the outline on every form-control
 * family at (0,2,0), which beats §1's (0,1,0), and the substitute it leaves fails in dark (six of
 * the host's ten swatches, and the design-system default, under 3:1 as a focused field's only
 * indicator; the Choices.js multi-select is left with nothing in BOTH schemes). §4 of that sheet is
 * the repair, and `MerchantFocusRingPaintsOnFormControlsTest` holds the census and the arithmetic.
 * **The two findings are different axes of the same layer: colour was adequate, coverage was not**,
 * and the repair is still single-tone for the geometric reason set out below.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE ADMIN IS STRUCTURALLY DIFFERENT, AND NOT MERELY LUCKY
 * -------------------------------------------------------------------------------------------------
 *
 * The admin indicator is an `outline` with a POSITIVE `outline-offset` (2px). An outline at a
 * positive offset is painted OUTSIDE the element's border edge, and the band between them shows
 * whatever is behind the element — its PARENT's background. So the colour the ring must contrast
 * with is the parent surface, on both sides of the ring, and **never the focused element's own
 * background**.
 *
 * That is the whole difference. The merchant's configurable colour does reach the admin — it is
 * `--color-customColor`, which `public/css/custom-color.css` paints 18 backgrounds from, the
 * focused sidebar link among them (`body.custom-color .dash-sidebar .dash-navbar > .dash-item:focus
 * > .dash-link`). But it reaches the ELEMENT, and the ring sits 2px outside it on the sidebar's own
 * fixed `#1c232f`. Every surface the ring is actually drawn on in the admin is a design-system
 * token or fixed host chrome, and all of them clear 3:1:
 *
 *                              light (ring #4f77c0)        dark (ring #68cbe1)
 *   --ss-surface               #ffffff   4.44:1            #262b33   7.60:1
 *   --ss-bg                    #f6f7f8   4.14:1            #1b1f25   8.84:1
 *   --ss-surface-sunken        #eeeff1   3.86:1            #1f232a   8.42:1
 *   --ss-surface-hover         #f6f7f8   4.14:1            #2d323b   6.88:1
 *   --ss-brand-subtle          #f4f5f8   4.07:1            #0e2a33   8.03:1
 *   --ss-danger-bg             #fdeeee   3.94:1            #2c1413   9.22:1
 *   host header                #ffffff   4.44:1            #292a33   7.61:1
 *   host sidebar               #1c232f   **3.56:1**        #1c232f   8.43:1
 *
 * **3.56:1 IS THE WHOLE MARGIN, and it is in light mode on the dark sidebar** — the one place a
 * mid-blue ring meets a near-black navy. It passes WCAG 1.4.11 (AA, 3:1 for a non-text indicator)
 * and it is the figure to watch: any change to `--ss-blue-500` or to the host's sidebar grey eats
 * into half a point. Case 2 below fails on it rather than leaving it to be noticed.
 *
 * WHAT IS *NOT* CLAIMED. 1.4.11 is the AA bar and this file holds it. WCAG 2.2's **Focus
 * Appearance (2.4.13) is AAA** and asks additionally about the indicator's AREA and about contrast
 * against the adjacent *component* colour; it is not claimed here, and a two-tone pair is what
 * would be needed for it. No pixel was measured: these are ratios computed from the declared
 * token values, in the two scopes kept separate. Nobody has looked at a focused control in a
 * browser in this session.
 *
 * -------------------------------------------------------------------------------------------------
 * NO GUARD WAS RE-POINTED, BECAUSE NONE EXISTS TO RE-POINT
 * -------------------------------------------------------------------------------------------------
 *
 * The condition attached to the authorisation was: if a guard asserts the focus layer declares no
 * `box-shadow`, re-point it deliberately to the two-tone contract rather than letting a reader
 * conclude a slice weakened a safeguard. Measured: **no test in this repository asserts the
 * absence of `box-shadow` from either first-party focus layer.** `FocusIndicatorRestorationTest`
 * guards that the restoration exists, uses `:focus-visible` rather than `:focus`, loads after the
 * theme on every branch and is NOT in the design-system stylesheet (whose confinement guarantee
 * `*:focus-visible` would destroy); `ShellSearchAndFocusTest` records `box-shadow: none` as a dead
 * declaration it read, not as a rule. Nothing was weakened and nothing was re-pointed; this file
 * is additive.
 */
class MerchantFocusIndicatorContrastTest extends TestCase
{
    private const DS = 'public/css/store-syria-ds.css';
    private const A11Y = 'public/css/store-syria-a11y.css';
    private const BRAND = 'public/css/custom-color.css';

    private const LIGHT = ':root, [data-ss-theme="light"]';
    private const DARK = '[data-ss-theme="dark"]';

    /** Every surface an admin focus ring is drawn on, with the ratio quoted in the docblock. */
    private const SURFACES = [
        ['--ss-surface', '4.44', '7.60'],
        ['--ss-bg', '4.14', '8.84'],
        ['--ss-surface-sunken', '3.86', '8.42'],
        ['--ss-surface-hover', '4.14', '6.88'],
        ['--ss-brand-subtle', '4.07', '8.03'],
        ['--ss-danger-bg', '3.94', '9.22'],
    ];

    /**
     * The host theme's own chrome, which `*:focus-visible` reaches because it is unconfined.
     * Literals because the host does not tokenise them; `AppbarGlyphInkTest` measured the header
     * greys the same way and from the same sheets.
     */
    private const HOST_CHROME = [
        'host header' => ['#ffffff', '#292a33', '4.44', '7.61'],
        'host sidebar' => ['#1c232f', '#1c232f', '3.56', '8.43'],
    ];

    /**
     * `:focus-visible` rules whose indicator is NOT `var(--ss-focus-ring)`, each with the reason
     * and what replaces it. The SAFE SET, enumerated — a rule that drops the token without being
     * named here fails case 1.
     *
     * @var array<string, string>
     */
    private const SUBSTITUTE_INDICATORS = [
        '.ss-command__input:focus-visible' =>
            'the command palette input draws its indicator as a brand-coloured bottom border '
            . 'instead of a ring, because the input spans the dialog edge to edge and a ring on it '
            . 'would trace the dialog. Measured by its own case below.',
    ];

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function read(string $relative): string
    {
        $path = $this->root() . '/' . $relative;

        $this->assertFileExists($path, 'premise: ' . $relative . ' is not there');

        return (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents($path));
    }

    /* --------------------------------------------------------------------------------------- */

    /**
     * EVERY FIRST-PARTY FOCUS RULE TAKES ITS COLOUR FROM THE ONE TOKEN — enumerated as the SAFE
     * set, so a rule that hard-codes a colour fails by default rather than by being thought of.
     *
     * Three things count as safe and nothing else: the token, a `forced-colors: active` block
     * (where the OS palette must win and `Highlight` is the right answer), and a named entry in
     * `SUBSTITUTE_INDICATORS` with its reason.
     */
    #[Test]
    public function test_premise_every_first_party_focus_rule_takes_its_colour_from_the_token(): void
    {
        $offenders = [];
        $examined = 0;

        foreach ([self::DS, self::A11Y] as $sheet) {
            foreach ($this->focusRules($this->read($sheet)) as $rule) {
                if (preg_match('~(?:^|;|\s)outline\s*:\s*([^;]+);~', $rule['body'], $m) !== 1) {
                    continue;
                }

                $examined++;
                $value = trim($m[1]);

                if (str_contains($value, 'var(--ss-focus-ring')) {
                    continue;
                }

                if ($rule['forcedColors']) {
                    continue;
                }

                if (array_key_exists($rule['selector'], self::SUBSTITUTE_INDICATORS)) {
                    continue;
                }

                $offenders[] = $sheet . ': ' . $rule['selector'] . ' { outline: ' . $value . ' }';
            }
        }

        $this->assertGreaterThan(15, $examined, 'premise: only ' . $examined . ' focus outlines '
            . 'were examined, so a clean result is a statement about a scan that did not run.');

        $this->assertSame([], $offenders, sprintf(
            "A `:focus-visible` rule sets an outline that is not `var(--ss-focus-ring)`:\n\n  %s\n\n"
            . 'The whole argument for leaving the admin indicator single-tone is that ONE token '
            . 'carries it and that token clears 3:1 against every surface it is drawn on. A rule '
            . 'with its own colour is outside that measurement, so either put it on the token, or '
            . 'name it in SUBSTITUTE_INDICATORS with a reason and give it a case that measures it.',
            implode("\n  ", $offenders)));
    }

    /**
     * THE RING CLEARS 3:1 AGAINST EVERY SURFACE IT IS DRAWN ON, in both schemes, and the figures
     * quoted in the docblock are the arithmetic.
     *
     * Both halves matter. The threshold is the requirement; the exact figure is what makes the
     * 3.56:1 margin visible, because a token change that takes it to 2.9 and a token change that
     * takes it to 3.1 are the same event to a threshold assertion and opposite events to a reader.
     */
    #[Test]
    public function test_the_focus_ring_clears_three_to_one_against_every_surface_it_is_drawn_on(): void
    {
        $css = $this->read(self::DS);

        foreach (['light' => self::LIGHT, 'dark' => self::DARK] as $scheme => $scope) {
            $ring = $this->resolve($css, '--ss-focus-ring', $scope);

            foreach (self::SURFACES as [$token, $quotedLight, $quotedDark]) {
                $surface = $this->resolve($css, $token, $scope);
                $quoted = $scheme === 'light' ? $quotedLight : $quotedDark;
                $measured = $this->ratio($ring, $surface);

                $this->assertSame($quoted, $measured, sprintf(
                    '%s / %s: the docblock quotes %s:1 for the focus ring on this surface and the '
                    . 'stylesheet now gives %s:1. If a token moved deliberately, update the table '
                    . 'AND re-read the 3.56:1 margin on the host sidebar, which is the tightest '
                    . 'figure in the set.', $scheme, $token, $quoted, $measured));

                $this->assertGreaterThanOrEqual(3.0, (float) $measured, sprintf(
                    '%s / %s: the focus ring is at %s:1, below WCAG 1.4.11\'s 3:1 for a non-text '
                    . 'indicator. THIS IS THE POINT AT WHICH THE STOREFRONT\'S TWO-TONE PAIR '
                    . 'BECOMES THE ANSWER HERE TOO -- a single ring colour that has stopped '
                    . 'reaching 3:1 against its own surfaces is the defect that authorisation '
                    . 'covers. Read this file\'s docblock before choosing a different fix.',
                    $scheme, $token, $measured));
            }

            foreach (self::HOST_CHROME as $name => [$light, $dark, $quotedLight, $quotedDark]) {
                $surface = $scheme === 'light' ? $light : $dark;
                $quoted = $scheme === 'light' ? $quotedLight : $quotedDark;
                $measured = $this->ratio($ring, $surface);

                $this->assertSame($quoted, $measured, sprintf(
                    '%s / %s (%s): quoted %s:1, measured %s:1. These two are host-theme literals, '
                    . 'not tokens, so a change here means the RING moved -- the host cannot have '
                    . 'changed from inside this repository.', $scheme, $name, $surface, $quoted, $measured));

                $this->assertGreaterThanOrEqual(3.0, (float) $measured, sprintf(
                    '%s / %s: %s:1. `*:focus-visible` in `store-syria-a11y.css` is UNCONFINED by '
                    . 'design -- it has to be, because the host theme suppresses the ring for '
                    . 'every element -- so the ring is painted on host chrome as well as on '
                    . 'design-system surfaces, and the chrome counts.', $scheme, $name, $measured));
            }
        }
    }

    /**
     * THE ONE NEGATIVE OFFSET IS NAMED AND ITS OWN BACKGROUNDS ARE MEASURED.
     *
     * A negative `outline-offset` draws the ring INSIDE the element, on the element's own
     * background — which is the geometry that would expose the admin to the storefront's problem,
     * because the element's background is where a configurable colour can reach. There is exactly
     * one such rule, `.ss-menu__item:focus-visible` at `-1px`, and all four backgrounds that
     * element can carry are design-system tokens measured by the case above: `transparent` (so the
     * menu surface shows), `--ss-surface-hover`, `--ss-brand-subtle` for the current item, and
     * `--ss-danger-bg` for the destructive variant.
     *
     * So this case is the default-deny half: a NEW negative offset has to be added to the list and
     * its backgrounds measured, rather than inheriting an argument that was made about rings
     * painted on parent surfaces.
     */
    #[Test]
    public function test_the_only_negative_focus_offset_is_the_one_whose_backgrounds_are_measured(): void
    {
        $negative = [];

        foreach ([self::DS, self::A11Y] as $sheet) {
            foreach ($this->focusRules($this->read($sheet)) as $rule) {
                if (preg_match('~outline-offset\s*:\s*(-[0-9.]+[a-z%]*)~', $rule['body'], $m) !== 1) {
                    continue;
                }

                $negative[] = $rule['selector'] . ' (' . $m[1] . ')';
            }
        }

        $this->assertSame(['.ss-menu__item:focus-visible (-1px)'], $negative, sprintf(
            "The set of `:focus-visible` rules with a NEGATIVE outline-offset has changed:\n  %s\n\n"
            . 'A negative offset paints the ring on the ELEMENT\'s own background instead of its '
            . "parent's, which is the geometry the admin's single-tone argument does not cover: "
            . 'the merchant\'s configurable colour reaches element backgrounds (18 of them, through '
            . '`custom-color.css`) and never reaches a parent surface the ring sits on. Measure the '
            . 'new rule\'s own backgrounds against `--ss-focus-ring` in both schemes and add them to '
            . 'SURFACES, or give the rule a positive offset.', implode("\n  ", $negative)));
    }

    /**
     * NO FIRST-PARTY ADMIN VIEW PUTS A FOCUSABLE INSIDE A BRAND-COLOURED CONTAINER.
     *
     * This is the case that actually decides the question, and its safe set is DERIVED rather than
     * listed: the brand-painted selectors are read out of `custom-color.css` itself, as the full
     * COMPOUND each one requires. A first draft kept only the individual class names from each
     * selector's last compound and reported TEN offenders — every one of them a false positive on
     * a bare `active`, which is painted only in `.nav-link.active`, never alone. Requiring the
     * whole compound takes it to zero, and it means a future declaration in that stylesheet brings
     * its own selector into this census without anybody editing a list here.
     *
     * Measured 2026-12-06: **0 of 567** first-party admin views, and 2 of 682 vendored ones.
     */
    #[Test]
    public function test_no_first_party_view_puts_a_focusable_inside_a_brand_coloured_container(): void
    {
        $compounds = $this->brandPaintedCompounds();

        $this->assertGreaterThanOrEqual(10, count($compounds), 'premise: only ' . count($compounds)
            . ' brand-painted selector compounds were derived from ' . self::BRAND . ', so this '
            . 'census is looking for almost nothing.');

        $this->assertContains(['bg-primary'], $compounds, 'premise: `.bg-primary` is no longer '
            . 'painted from the merchant colour, which is the compound both known vendored cases '
            . 'use. Either the stylesheet changed or the derivation broke.');

        [$scanned, $offenders] = $this->focusableInsideBrandContainer(
            $this->bladeFiles('resources/views', '/front_end/'), $compounds);

        $this->assertGreaterThan(500, $scanned, 'premise: only ' . $scanned . ' admin views were '
            . 'read, so a clean result is a statement about a census that did not run.');

        $this->assertSame([], $offenders, sprintf(
            "A focusable element is inside a container painted from the merchant's own colour:\n\n"
            . "  %s\n\nThat is the ONE geometry in which the admin focus ring is drawn on an "
            . 'arbitrary colour: `outline-offset: 2px` paints the ring on the PARENT\'s background, '
            . 'and `--color-customColor` is not restricted to the ten swatches on the brand screen '
            . "(`StoreColour::isValid()` accepts any CSS colour -- see the premise case).\n\n"
            . 'So the single-tone ring cannot be shown to clear 3:1 there, and this file\'s whole '
            . 'argument stops holding. Either move the focusable out of the painted container, or '
            . 'the storefront\'s two-tone authorisation now applies to the admin and a two-tone '
            . 'pair is the fix.', implode("\n  ", $offenders)));
    }

    /**
     * THE VENDORED LIMIT, stated as a ratchet rather than as a sentence nobody re-reads.
     *
     * Two vendored views DO nest a focusable inside `<section class="bg-primary">`:
     * `LandingPage/.../layouts/landingpage.blade.php` and
     * `Campaigns/.../superAdmin/campaigns.blade.php`. `packages/workdo/` must not be edited, so
     * this is a limit and not a defect to fix here — but a THIRD one is a new fact somebody should
     * read, so the set is asserted in the direction that only additions fail.
     *
     * One of the two is probably inert: `LandingPage`'s own layout does not declare
     * `--color-customColor` at all (only `layouts/app`, `layouts/guest` and `layouts/theme_layout`
     * do), so `background: linear-gradient(..., var(--color-customColor) ...)` is invalid at
     * computed-value time, the declaration is dropped and Bootstrap's own `.bg-primary` paints.
     * "Probably" is deliberate: that is a reading of the cascade, not a measurement in a browser.
     */
    #[Test]
    public function test_the_vendored_exceptions_to_that_census_are_still_the_two_known_ones(): void
    {
        [$scanned, $offenders] = $this->focusableInsideBrandContainer(
            $this->bladeFiles('packages/workdo', null), $this->brandPaintedCompounds());

        $this->assertGreaterThan(600, $scanned, 'premise: only ' . $scanned . ' vendored views '
            . 'were read.');

        $known = [
            'packages/workdo/Campaigns/src/resources/views/superAdmin/campaigns.blade.php',
            'packages/workdo/LandingPage/src/Resources/views/layouts/landingpage.blade.php',
        ];

        $found = array_map(static fn (string $o): string => explode(' (', $o)[0], $offenders);
        sort($found);

        $this->assertSame([], array_values(array_diff($found, $known)), sprintf(
            "A VENDORED view now nests a focusable inside a brand-coloured container, beyond the "
            . "two already recorded:\n  %s\n\n`packages/workdo/` must not be edited, so this is "
            . 'not a defect to fix in this file. It is a fact to read: on any screen where that '
            . 'markup renders under a layout that declares `--color-customColor`, the focus ring '
            . 'inside it is painted on the merchant\'s arbitrary colour and its contrast is '
            . 'unmeasurable from here. Record it, and if it is a merchant-facing screen it is an '
            . 'argument for the two-tone pair after all.', implode("\n  ", array_diff($found, $known))));
    }

    /**
     * PREMISE: THE MERCHANT COLOUR IS NOT RESTRICTED TO THE TEN SWATCHES.
     *
     * Without this, the two censuses above are guarding a hypothetical. The brand screen offers
     * ten named swatches (`theme-1` … `theme-10`), which are not CSS colours at all — so
     * `--color-customColor` is then invalid and the host's own class-based palette paints. But
     * `StoreColour::isValid()` also accepts any value `RichText::cssColor()` recognises, and
     * `refusalFor()` reads a second field, `custom_color`, so an arbitrary colour is a value the
     * product accepts and prints into the admin layout.
     */
    #[Test]
    public function test_premise_the_merchant_panel_colour_can_be_an_arbitrary_css_colour(): void
    {
        $this->assertTrue(StoreColour::isValid('theme-7'),
            'premise: the ten named swatches are no longer valid, so the brand screen is broken.');

        $this->assertTrue(StoreColour::isValid('#4f77c0'), 'premise: `StoreColour::isValid()` no '
            . 'longer accepts an arbitrary CSS colour. If the merchant panel colour has been '
            . 'narrowed to the ten swatches, the two censuses above are guarding against something '
            . 'the product no longer allows -- which is worth knowing, and worth recording here '
            . 'rather than leaving them to look stricter than they need to be.');

        $this->assertSame('#4f77c0', StoreColour::forCss('#4f77c0', 'fallback'),
            'premise: an arbitrary colour is no longer printed into the layout verbatim.');

        /*
         * COMMENTS STRIPPED, AND A MUTATION IS WHY. The first version grepped the layout for the
         * bare name `--color-customColor` and SURVIVED a mutation that renamed the declaration --
         * because `layouts/app.blade.php`'s own comment says *"39 selectors off
         * `--color-customColor`"*, so the prose about the custom property satisfied an assertion
         * about the custom property. That is `CLAUDE.md` §3's census-reads-comments trap, arriving
         * inside a test written by someone who had hit it twice the same day. It now strips
         * `{{-- --}}` first and asserts the DECLARATION shape, with the trailing colon, rather
         * than the name.
         */
        $layout = (string) preg_replace('~\{\{--.*?--\}\}~s', '',
            (string) file_get_contents($this->root() . '/resources/views/layouts/app.blade.php'));

        $this->assertMatchesRegularExpression('~--color-customColor\s*:~', $layout,
            'premise: the admin layout no longer DECLARES `--color-customColor`, so nothing in the '
            . 'panel is painted from the merchant colour and both censuses above are inert. (The '
            . 'file may still mention the name in a comment; this assertion ignores comments.)');
    }

    /**
     * THE ONE SUBSTITUTE INDICATOR IS MEASURED TOO.
     *
     * `.ss-command__input:focus-visible` sets `outline: none` and moves the indicator to
     * `border-block-end-color: var(--ss-border-brand)`. That is a single-colour indicator against
     * a single surface, i.e. exactly the shape the storefront's finding is about, so it gets the
     * same arithmetic rather than an exemption: 4.44:1 light, 6.80:1 dark.
     */
    #[Test]
    public function test_the_command_inputs_substitute_indicator_clears_three_to_one(): void
    {
        $css = $this->read(self::DS);

        /*
         * THE TOKEN IS READ OUT OF THE RULE, NOT NAMED HERE, AND A SURVIVING MUTATION IS WHY. The
         * first version resolved `--ss-border-brand` straight from the stylesheet's scopes, so
         * repointing the rule itself at the neutral `--ss-border` -- the change a reader makes
         * while tidying, which leaves the command palette with no visible focus at all -- was
         * INVISIBLE to it: the token it measured was still declared and still fine. The same
         * lesson as the `P05-16` audit that re-derived its own exemption set instead of calling
         * the predicate: an assertion about a rule has to read the rule.
         */
        $declaration = $this->cssBlock($css, '.ss-command__input:focus-visible');

        $this->assertSame(1, preg_match('~border-block-end-color\s*:\s*var\(\s*(--ss-[a-z0-9-]+)\s*\)~',
            $declaration, $m), 'the command input\'s focus indicator is no longer a '
            . '`border-block-end-color` taken from a token: ' . $declaration);

        $token = $m[1];

        foreach (['light' => [self::LIGHT, '4.44'], 'dark' => [self::DARK, '6.80']] as $scheme => [$scope, $quoted]) {
            $indicator = $this->resolve($css, $token, $scope);
            $surface = $this->resolve($css, '--ss-surface', $scope);
            $measured = $this->ratio($indicator, $surface);

            $this->assertSame($quoted, $measured, sprintf(
                '%s: the command input\'s focus border (%s) is quoted at %s:1 and measures %s:1.',
                $scheme, $token, $quoted, $measured));

            $this->assertGreaterThanOrEqual(3.0, (float) $measured, sprintf(
                '%s: the command input\'s only focus indicator is at %s:1. It has no outline at '
                . 'all (`outline: none`), so this border IS the indicator and below 3:1 the '
                . 'palette has no visible focus.', $scheme, $measured));
        }
    }

    /* --------------------------------------------------------------------------------------- */

    /**
     * Every `:focus-visible` rule in a stylesheet, with its selector, body, and whether it sits
     * inside a `forced-colors: active` block.
     *
     * @return list<array{selector: string, body: string, forcedColors: bool}>
     */
    private function focusRules(string $css): array
    {
        $rules = [];
        $offset = 0;

        while (($open = strpos($css, '{', $offset)) !== false) {
            $previous = max(
                (int) strrpos(substr($css, 0, $open), '}'),
                (int) strrpos(substr($css, 0, $open), '{'),
            );

            $selector = trim((string) preg_replace('~\s+~', ' ',
                substr($css, $previous + 1, $open - $previous - 1)));

            $close = strpos($css, '}', $open);

            if ($close === false) {
                break;
            }

            if (str_contains($selector, ':focus-visible')) {
                /* The enclosing at-rule, if any: the nearest `@media` whose block has not closed
                   before this selector. Read by looking back rather than by parsing the whole
                   sheet, which is enough for the one nesting level these files use. */
                $before = substr($css, 0, $previous);
                $at = strrpos($before, '@media');

                $rules[] = [
                    'selector' => $selector,
                    'body' => substr($css, $open + 1, $close - $open - 1),
                    'forcedColors' => $at !== false
                        && str_contains(substr($before, $at, 60), 'forced-colors')
                        && substr_count($before, '}', $at) < 2,
                ];
            }

            $offset = $open + 1;
        }

        return $rules;
    }

    /**
     * The class compounds `custom-color.css` paints a background from, each as the complete set of
     * classes the painted element must carry.
     *
     * @return list<list<string>>
     */
    private function brandPaintedCompounds(): array
    {
        $css = $this->read(self::BRAND);
        $compounds = [];
        $offset = 0;

        while (($open = strpos($css, '{', $offset)) !== false) {
            $previous = max(
                (int) strrpos(substr($css, 0, $open), '}'),
                (int) strrpos(substr($css, 0, $open), '{'),
            );

            $selector = trim((string) preg_replace('~\s+~', ' ',
                substr($css, $previous + 1, $open - $previous - 1)));

            $close = strpos($css, '}', $open);

            if ($close === false) {
                break;
            }

            $body = substr($css, $open + 1, $close - $open - 1);
            $offset = $open + 1;

            if (preg_match('~(?:^|;|\s)background(?:-color|-image)?\s*:[^;]*var\(\s*--color-customColor~', $body) !== 1) {
                continue;
            }

            foreach (explode(',', $selector) as $part) {
                $parts = preg_split('~\s+~', trim($part), -1, PREG_SPLIT_NO_EMPTY) ?: [];

                if ($parts === []) {
                    continue;
                }

                /* The LAST compound is the painted element; `>` is a combinator, not a compound. */
                $last = end($parts);

                if ($last === '>' || $last === '+' || $last === '~') {
                    continue;
                }

                preg_match_all('~\.([A-Za-z0-9_-]+)~', $last, $classes);

                if ($classes[1] === []) {
                    continue;
                }

                $compound = array_values(array_unique($classes[1]));
                sort($compound);

                if (! in_array($compound, $compounds, true)) {
                    $compounds[] = $compound;
                }
            }
        }

        return $compounds;
    }

    /**
     * Views in which a focusable element is a DESCENDANT of a container carrying one of the
     * brand-painted compounds.
     *
     * The element itself carrying the compound is NOT a hit, and that is the structural point: its
     * ring is painted on its parent at `outline-offset: 2px`, not on its own brand-coloured
     * background.
     *
     * @param list<string> $files
     * @param list<list<string>> $compounds
     * @return array{0: int, 1: list<string>}
     */
    private function focusableInsideBrandContainer(array $files, array $compounds): array
    {
        /* Tags that are themselves focusable or void, so carrying the compound makes them the
           PAINTED ELEMENT rather than a painted container. */
        $notAContainer = ['a', 'button', 'input', 'select', 'textarea', 'img', 'span', 'i', 'br',
            'label', 'li', 'td', 'th'];

        $offenders = [];

        foreach ($files as $file) {
            $source = (string) preg_replace('~\{\{--.*?--\}\}~s', '',
                (string) file_get_contents($file));

            if (preg_match_all('~<(\w+)[^>]*\bclass="([^"]*)"[^>]*>~', $source, $tags,
                PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }

            foreach ($tags as $tag) {
                [$openingTag, $at] = $tag[0];
                $name = strtolower($tag[1][0]);

                if (in_array($name, $notAContainer, true)) {
                    continue;
                }

                $classes = preg_split('~\s+~', trim($tag[2][0]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $painted = null;

                foreach ($compounds as $compound) {
                    if (array_diff($compound, $classes) === []) {
                        $painted = implode('.', $compound);

                        break;
                    }
                }

                if ($painted === null) {
                    continue;
                }

                $inner = $this->innerMarkup($source, (int) $at, $openingTag, $name);

                if (preg_match('~<(?:a|button|input|select|textarea|summary)\b~i', $inner) === 1) {
                    $offenders[] = str_replace($this->root() . '/', '', $file)
                        . ' (' . $name . '.' . $painted . ')';

                    break;
                }
            }
        }

        sort($offenders);

        return [count($files), $offenders];
    }

    /**
     * The markup BETWEEN the element's opening tag and its matching close, depth-counted on the
     * element's own tag name.
     *
     * THIS METHOD IS WHERE THIS FILE'S ONE REAL BUG LIVED, AND TWO INDEPENDENT CENSUSES
     * DISAGREEING IS WHAT FOUND IT. A throwaway probe in another language reported ZERO
     * first-party hits and this implementation reported SIX. Reading the markup settled it: in
     * `resources/views/category/create.blade.php` the `<div class="image-upload bg-primary ...">`
     * CLOSES before the `<input type="file">` that follows it, so the input is a SIBLING and not a
     * descendant, and ZERO was right.
     *
     * The defect: the first version returned the closing tag's offset measured from the start of
     * the OPENING TAG, and the caller then read that many bytes starting AFTER the opening tag --
     * so every element over-read by the length of its own opening tag, about sixty characters, and
     * swallowed whatever followed it. A census that reads sixty characters too far finds a
     * focusable in the next element and reports a defect that is not there; it would have had me
     * change six first-party views, and conclude that the admin needs a two-tone focus pair, on an
     * off-by-N.
     *
     * The caller also used `strpos($source, $openingTag)` to locate the element -- the FIRST
     * occurrence of that exact tag text, not the occurrence being iterated -- so in a file with
     * two identical upload tiles (both of these views have exactly that) the second was measured
     * at the first one's position. It now carries its own offset from `PREG_OFFSET_CAPTURE`.
     */
    private function innerMarkup(string $source, int $at, string $openingTag, string $tag): string
    {
        $innerStart = $at + strlen($openingTag);
        $depth = 0;

        if (preg_match_all('~</?' . preg_quote($tag, '~') . '\b~i', substr($source, $at), $marks,
            PREG_OFFSET_CAPTURE) === 0) {
            return '';
        }

        foreach ($marks[0] as $mark) {
            $depth += str_starts_with($mark[0], '</') ? -1 : 1;

            if ($depth !== 0) {
                continue;
            }

            $innerEnd = $at + (int) $mark[1];

            return $innerEnd > $innerStart ? substr($source, $innerStart, $innerEnd - $innerStart) : '';
        }

        /* Unclosed: everything after the opening tag, which is the conservative reading -- a
           container that is never closed really does contain the rest of the document. */
        return substr($source, $innerStart);
    }

    /** @return list<string> */
    private function bladeFiles(string $directory, ?string $excluding): array
    {
        $path = $this->root() . '/' . $directory;

        $this->assertDirectoryExists($path, 'premise: ' . $directory . ' is not there');

        $files = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $path, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            if ($excluding !== null && str_contains($file->getPathname(), $excluding)) {
                continue;
            }

            $files[] = $file->getPathname();
        }

        sort($files);

        return $files;
    }

    /** A token's value in one scheme, following `var()` indirection to a literal. */
    private function resolve(string $css, string $token, string $scope): string
    {
        for ($hop = 0; $hop < 6; $hop++) {
            $block = $this->cssBlock($css, $scope);

            if (preg_match('~' . preg_quote($token, '~') . '\s*:\s*([^;]+);~', $block, $m) !== 1) {
                $this->fail($token . ' has no value in `' . $scope . '`');
            }

            $value = trim($m[1]);

            if (preg_match('~^var\(\s*(--ss-[a-z0-9-]+)\s*\)$~', $value, $inner) === 1) {
                $token = $inner[1];
                /* A primitive is declared once, in `:root`, and is the same in both schemes --
                   that is what makes it a primitive. The hop leaves the scheme behind on purpose. */
                $scope = ':root';

                continue;
            }

            $this->assertMatchesRegularExpression('~^#[0-9a-fA-F]{6}$~', $value, $token . ' in `'
                . $scope . '` is `' . $value . '`, which this test cannot composite. A token that '
                . 'became an `rgba()` needs the compositing walk, not a hex pair.');

            return $value;
        }

        $this->fail($token . ': more than six `var()` hops, so something is circular.');
    }

    /** The declaration block of the rule whose selector is EXACTLY $selector, space-normalised. */
    private function cssBlock(string $css, string $selector): string
    {
        $wanted = trim((string) preg_replace('~\s+~', ' ', $selector));
        $offset = 0;

        while (($open = strpos($css, '{', $offset)) !== false) {
            $previous = max(
                (int) strrpos(substr($css, 0, $open), '}'),
                (int) strrpos(substr($css, 0, $open), '{'),
            );

            $close = strpos($css, '}', $open);

            if ($close === false) {
                break;
            }

            if (trim((string) preg_replace('~\s+~', ' ',
                substr($css, $previous + 1, $open - $previous - 1))) === $wanted) {
                return substr($css, $open + 1, $close - $open - 1);
            }

            $offset = $open + 1;
        }

        $this->fail('no rule in ' . self::DS . ' has the selector `' . $selector . '`');
    }

    private function ratio(string $a, string $b): string
    {
        $first = $this->luminance($a);
        $second = $this->luminance($b);

        return number_format(
            (max($first, $second) + 0.05) / (min($first, $second) + 0.05), 2, '.', '');
    }

    private function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');

        $channel = static function (int $value): float {
            $srgb = $value / 255;

            return $srgb <= 0.03928 ? $srgb / 12.92 : (($srgb + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel((int) hexdec(substr($hex, 0, 2)))
            + 0.7152 * $channel((int) hexdec(substr($hex, 2, 2)))
            + 0.0722 * $channel((int) hexdec(substr($hex, 4, 2)));
    }
}
