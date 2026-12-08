<?php

namespace Tests\Unit\Ui;

use Tests\Support\Evidence\CaptureAssertionVerdict;
use Tests\TestCase;

/**
 * P2.5-B-02 -- A SCREENSHOT IS EVIDENCE OF CHROME, NOT OF CONTENT.
 * =================================================================================================
 *
 * The coverage matrix's gate is file EXISTENCE. Three measured counterexamples satisfied it:
 *
 *   1. four blank 16x16 tiles claimed for the inline payment-status control;
 *   2. four `_attribute_option__` captures that photographed a permission-denied toast;
 *   3. nine routes a principal could not open, which answered `redirect()->back()` with HTTP 200
 *      and were photographed as the DASHBOARD.
 *
 * And the worst shape has no detector at all: a capture that is neither a duplicate nor a refusal
 * but simply the wrong screen -- or the right screen with nothing on it. CLAUDE.md records the
 * second half as a real, shipped defect: `layouts/app.blade.php` is the WorkDo layout, it holds
 * ZERO `$slot` references and emits content with `@yield('content')`, so the two Breeze views in
 * the `<x-*-layout>` shape drew PERFECT CHROME AROUND AN EMPTY CONTENT AREA at HTTP 200, in all
 * four combinations, and nobody saw it.
 *
 * A capture assertion read out of the page AT CAPTURE TIME is what would have caught it. This is
 * the comparator for that sidecar: pure, so it is testable without a browser, and every rule here
 * is one of the failure modes above rather than a general-purpose schema check.
 *
 * `shoot-fragments.cjs`'s own README records the reading that makes rule `empty-content` the one
 * that matters: the variant panel measured **17,186 characters of `textContent` and an `innerText`
 * of zero** -- so a content check over `textContent` passes on a screen that displays nothing, and
 * the two lengths must both be carried and judged separately.
 */
class CaptureAssertionVerdictTest extends TestCase
{
    /** A sidecar for a capture that really does show the surface it claims. */
    private function good(array $overrides = []): array
    {
        return array_replace_recursive([
            'capture' => 'product_list__dark-ar.png',
            'claimed' => ['surface' => '/product-list', 'theme' => 'dark', 'dir' => 'rtl', 'lang' => 'ar'],
            'observed' => [
                'route' => '/product-list',
                'status' => 200,
                'title' => 'Store Syria - Products',
                'landmarkFound' => true,
                'contentTextLen' => 18422,
                'contentInnerTextLen' => 9013,
                'dataSsTheme' => 'dark',
                'htmlDir' => 'rtl',
                'htmlLang' => 'ar',
                'debugbarRoots' => 0,
            ],
        ], $overrides);
    }

    public function test_a_capture_that_shows_its_own_surface_has_no_findings(): void
    {
        $this->assertSame([], CaptureAssertionVerdict::of($this->good()));
    }

    public function test_perfect_chrome_around_an_empty_content_area_is_refused(): void
    {
        $verdict = CaptureAssertionVerdict::of($this->good([
            'observed' => ['contentInnerTextLen' => 0],
        ]));

        $this->assertNotSame([], $verdict, 'the measured <x-*-layout> failure must be a finding');
        $this->assertStringContainsString('empty-content', implode(' ', $verdict));
    }

    /**
     * The variant panel's exact reading: a long `textContent` and an `innerText` of zero. A
     * content check over `textContent` alone calls this screen populated.
     */
    public function test_a_long_text_content_does_not_excuse_a_zero_inner_text(): void
    {
        $verdict = CaptureAssertionVerdict::of($this->good([
            'observed' => ['contentTextLen' => 17186, 'contentInnerTextLen' => 0],
        ]));

        $this->assertStringContainsString('empty-content', implode(' ', $verdict));
        $this->assertStringContainsString('17186', implode(' ', $verdict));
    }

    public function test_a_capture_of_the_dashboard_claiming_another_route_is_refused(): void
    {
        $verdict = CaptureAssertionVerdict::of($this->good([
            'observed' => ['route' => '/dashboard', 'title' => 'Store Syria - Dashboard'],
        ]));

        $this->assertStringContainsString('wrong-route', implode(' ', $verdict));
        $this->assertStringContainsString('/dashboard', implode(' ', $verdict));
    }

    /**
     * A FRAGMENT'S `surface` IS A SLUG, SO IT NAMES ITS HOST ROUTE SEPARATELY.
     *
     * MEASURED 2026-12-01, the first time sidecars were wired into `shoot-fragments.cjs`: all 106
     * captures read `wrong-route: claims x-datatable, the page was at /product`. The comparator
     * was right to complain and was comparing a slug against a path. `claimed.route` now wins when
     * present, and a page sidecar -- which has no `route` -- still compares against `surface`, so
     * no existing sidecar changes meaning. Both directions are driven here, because a field that
     * silently overrides the check is the one way this could pass vacuously.
     */
    public function test_a_fragment_capture_is_judged_against_its_host_route_not_its_slug(): void
    {
        $fragment = $this->good([
            'capture' => 'x-datatable__en_ltr_light.png',
            'claimed' => ['surface' => 'x-datatable', 'route' => '/product', 'theme' => 'light', 'dir' => 'ltr', 'lang' => 'en'],
            'observed' => ['route' => '/product', 'dataSsTheme' => null, 'htmlDir' => 'ltr', 'htmlLang' => 'en'],
        ]);

        $this->assertSame([], CaptureAssertionVerdict::of($fragment, 'x-datatable__en_ltr_light.png'));
    }

    public function test_a_fragment_claiming_a_host_route_it_was_not_taken_on_is_refused(): void
    {
        $fragment = $this->good([
            'capture' => 'x-datatable__en_ltr_light.png',
            'claimed' => ['surface' => 'x-datatable', 'route' => '/product', 'theme' => 'light', 'dir' => 'ltr', 'lang' => 'en'],
            'observed' => ['route' => '/webhook/create', 'dataSsTheme' => null, 'htmlDir' => 'ltr', 'htmlLang' => 'en'],
        ]);

        $verdict = CaptureAssertionVerdict::of($fragment, 'x-datatable__en_ltr_light.png');

        $this->assertStringContainsString('wrong-route', implode(' ', $verdict));
        $this->assertStringContainsString('/webhook/create', implode(' ', $verdict));
    }

    /**
     * A FRAGMENT THAT IS A SWITCH HAS NO TEXT, AND THAT IS NOT AN EMPTY CAPTURE.
     *
     * `shoot-fragments.cjs`'s own arrival test says so: "a status cell is a switch and a badge, so
     * counting its characters measures nothing about whether it rendered". MEASURED 2026-12-01:
     * `customer-status-toggle` and `customer-status-toggle-off` capture at zero characters in all
     * four combinations, correctly, and the page-shaped rule refused all eight. The widening is
     * gated on the sidecar CARRYING a `visibleControls` reading, so a page sidecar is judged
     * exactly as before -- both directions are driven here and below.
     */
    public function test_a_fragment_that_is_a_bare_control_is_not_an_empty_capture(): void
    {
        $toggle = $this->good([
            'capture' => 'customer-status-toggle__en_ltr_light.png',
            'claimed' => ['surface' => 'customer-status-toggle', 'route' => '/customer', 'theme' => 'light', 'dir' => 'ltr', 'lang' => 'en'],
            'observed' => [
                'route' => '/customer', 'dataSsTheme' => null, 'htmlDir' => 'ltr', 'htmlLang' => 'en',
                'contentTextLen' => 0, 'contentInnerTextLen' => 0, 'visibleControls' => 1,
            ],
        ]);

        $this->assertSame([], CaptureAssertionVerdict::of($toggle, 'customer-status-toggle__en_ltr_light.png'));
    }

    public function test_a_fragment_with_neither_text_nor_a_control_is_still_refused(): void
    {
        $empty = $this->good([
            'capture' => 'customer-status-toggle__en_ltr_light.png',
            'claimed' => ['surface' => 'customer-status-toggle', 'route' => '/customer', 'theme' => 'light', 'dir' => 'ltr', 'lang' => 'en'],
            'observed' => [
                'route' => '/customer', 'dataSsTheme' => null, 'htmlDir' => 'ltr', 'htmlLang' => 'en',
                'contentTextLen' => 0, 'contentInnerTextLen' => 0, 'visibleControls' => 0,
            ],
        ]);

        $verdict = CaptureAssertionVerdict::of($empty, 'customer-status-toggle__en_ltr_light.png');

        $this->assertStringContainsString('empty-content', implode(' ', $verdict));
        $this->assertStringContainsString('visible controls 0', implode(' ', $verdict));
    }

    /**
     * AND A PAGE IS NOT WIDENED BY THE SAME READING. A page sidecar carries no `visibleControls`,
     * so the rule `layouts/app.blade.php` made necessary still bites: zero innerText in the
     * content landmark is refused however many links the chrome around it holds.
     */
    public function test_a_page_with_no_content_text_is_refused_even_though_pages_hold_controls(): void
    {
        $verdict = CaptureAssertionVerdict::of($this->good([
            'observed' => ['contentInnerTextLen' => 0, 'contentTextLen' => 190],
        ]));

        $this->assertStringContainsString('empty-content', implode(' ', $verdict));
        $this->assertStringNotContainsString('visible controls', implode(' ', $verdict));
    }

    /** A PAGE sidecar carries no `claimed.route`, and must still be judged against its surface. */
    public function test_a_page_capture_with_no_host_route_is_still_judged_against_its_surface(): void
    {
        $verdict = CaptureAssertionVerdict::of($this->good([
            'observed' => ['route' => '/dashboard'],
        ]));

        $this->assertStringContainsString('wrong-route', implode(' ', $verdict));
        $this->assertStringContainsString('/product-list', implode(' ', $verdict));
    }

    public function test_a_landmark_the_scan_could_not_find_is_refused(): void
    {
        $verdict = CaptureAssertionVerdict::of($this->good([
            'observed' => ['landmarkFound' => false, 'contentTextLen' => 0, 'contentInnerTextLen' => 0],
        ]));

        $this->assertStringContainsString('no-landmark', implode(' ', $verdict));
    }

    public function test_a_dark_claim_over_a_light_render_is_refused(): void
    {
        $verdict = CaptureAssertionVerdict::of($this->good([
            'observed' => ['dataSsTheme' => null],
        ]));

        $this->assertStringContainsString('theme-mismatch', implode(' ', $verdict));
    }

    public function test_a_light_claim_over_a_dark_render_is_refused(): void
    {
        $verdict = CaptureAssertionVerdict::of($this->good([
            'claimed' => ['theme' => 'light'],
        ]));

        $this->assertStringContainsString('theme-mismatch', implode(' ', $verdict));
    }

    public function test_a_direction_mismatch_is_refused(): void
    {
        $verdict = CaptureAssertionVerdict::of($this->good([
            'observed' => ['htmlDir' => 'ltr'],
        ]));

        $this->assertStringContainsString('dir-mismatch', implode(' ', $verdict));
    }

    public function test_a_locale_mismatch_is_refused(): void
    {
        $verdict = CaptureAssertionVerdict::of($this->good([
            'observed' => ['htmlLang' => 'en'],
        ]));

        $this->assertStringContainsString('lang-mismatch', implode(' ', $verdict));
    }

    /**
     * APP_DEBUG is OBSERVED, not assumed. With the bar on, a contrast harness reports phantom
     * findings on `span.phpdebugbar-badge` and the COUNT of them is however many badges the bar
     * happens to show -- so the sidecar carries the count and a non-zero one is a finding.
     */
    public function test_a_capture_taken_with_the_debug_bar_on_is_refused(): void
    {
        $verdict = CaptureAssertionVerdict::of($this->good([
            'observed' => ['debugbarRoots' => 3],
        ]));

        $this->assertStringContainsString('debug-bar', implode(' ', $verdict));
    }

    public function test_an_empty_document_title_is_refused(): void
    {
        $verdict = CaptureAssertionVerdict::of($this->good([
            'observed' => ['title' => '   '],
        ]));

        $this->assertStringContainsString('no-title', implode(' ', $verdict));
    }

    public function test_an_error_status_is_refused(): void
    {
        $verdict = CaptureAssertionVerdict::of($this->good([
            'observed' => ['status' => 500],
        ]));

        $this->assertStringContainsString('bad-status', implode(' ', $verdict));
    }

    /**
     * A sidecar missing the fields the rules judge must FAIL, never pass by absence. That is the
     * silent-guard shape this repository has filed as a green release gate once already.
     */
    public function test_a_sidecar_missing_the_fields_the_rules_judge_cannot_pass_vacuously(): void
    {
        $this->assertNotSame([], CaptureAssertionVerdict::of([]));
        $this->assertNotSame([], CaptureAssertionVerdict::of(['claimed' => [], 'observed' => []]));
        $this->assertStringContainsString(
            'incomplete-sidecar',
            implode(' ', CaptureAssertionVerdict::of(['capture' => 'x.png']))
        );
    }

    public function test_a_sidecar_naming_a_different_capture_than_the_one_beside_it_is_refused(): void
    {
        $verdict = CaptureAssertionVerdict::of($this->good(), 'order_view__dark-ar.png');

        $this->assertStringContainsString('capture-name-mismatch', implode(' ', $verdict));
    }

    /*
     * -------------------------------------------------------------------------------------------
     * `content-shrank` -- THE RULE THE 2026-12-01 MEASUREMENT FORCED, DRIVEN ON THE REAL NUMBERS.
     *
     * Every figure below is a reading, not an invention: `/customer` really produced 288 and 576,
     * `/dashboard` 2136 and 2346, `/support_ticket` 92 and 174, `/users` 170 every time.
     * -------------------------------------------------------------------------------------------
     */

    /** Settled readings for the cells these cases use. `evidence/sweep-determinism-2026-12-01/`. */
    private const MEASURED_BASELINE = [
        'customer__light-en.png' => 576,
        'dashboard__light-en.png' => 2346,
        'support_ticket__light-en.png' => 174,
        'users__light-en.png' => 170,
        'product_list__dark-ar.png' => 9013,
    ];

    /** @param array<string,int>|null $baseline */
    private function verdict(array $sidecar, ?array $baseline = null): array
    {
        return CaptureAssertionVerdict::of($sidecar, null, $baseline ?? self::MEASURED_BASELINE);
    }

    /**
     * THE CASE THE WHOLE RULE EXISTS FOR, and the one the gate admitted before it.
     */
    public function test_the_under_populated_customer_capture_that_used_to_pass_is_now_refused(): void
    {
        $racy = $this->good([
            'capture' => 'customer__light-en.png',
            'claimed' => ['surface' => '/customer', 'theme' => 'light', 'dir' => 'ltr', 'lang' => 'en'],
            'observed' => [
                'route' => '/customer',
                'contentInnerTextLen' => 288,
                'contentTextLen' => 1120,
                'dataSsTheme' => null,
                'htmlDir' => 'ltr',
                'htmlLang' => 'en',
            ],
        ]);

        /* FIRST, THE FACT THAT MADE THIS NECESSARY: with no baseline every other rule passes it. */
        $this->assertSame([], CaptureAssertionVerdict::of($racy),
            'The premise of this whole rule is that the comparator USED to admit this capture. If '
            . 'it is now refused for some other reason, the 288-against-576 reading is no longer '
            . 'the thing being demonstrated and this test proves nothing about the floor.');

        $findings = $this->verdict($racy);

        $this->assertCount(1, $findings);
        $this->assertStringStartsWith('content-shrank:', $findings[0]);
        $this->assertStringContainsString('288 characters', $findings[0]);
        $this->assertStringContainsString('produced 576', $findings[0]);
        $this->assertStringContainsString('50.0% short', $findings[0]);
    }

    /**
     * AND A FLOOR THAT FAILS EVERYTHING IS AS USELESS AS ONE THAT FAILS NOTHING. The settled
     * reading of the same cell must pass, and so must the whole settled set.
     */
    public function test_every_settled_reading_passes_the_floor_it_seeded(): void
    {
        foreach (self::MEASURED_BASELINE as $capture => $settled) {
            $findings = $this->verdict($this->good([
                'capture' => $capture,
                'observed' => ['contentInnerTextLen' => $settled],
            ]));

            $this->assertSame([], $findings, sprintf(
                'The settled reading for %s (%d characters) is refused by the floor it seeded: %s',
                $capture,
                $settled,
                implode(' | ', $findings)
            ));
        }
    }

    /**
     * THE SMALLEST DEFECT ACTUALLY OBSERVED must be caught, or the gate is tuned to the easy case.
     * `/dashboard` read 2136 against a settled 2346 -- 8.95% -- and its CONTROL count was stable
     * at 51 throughout, so a control-count check passed it and only the text length saw it.
     */
    public function test_the_smallest_observed_shortfall_is_still_caught(): void
    {
        $findings = $this->verdict($this->good([
            'capture' => 'dashboard__light-en.png',
            'observed' => ['contentInnerTextLen' => 2136],
        ]));

        $this->assertCount(1, $findings);
        $this->assertStringStartsWith('content-shrank:', $findings[0]);
        $this->assertStringContainsString('210 fewer', $findings[0]);
    }

    /** Content ADDED is ordinary work, and `/support_ticket` growing 92 -> 174 is the real case. */
    public function test_a_capture_longer_than_its_baseline_is_never_a_finding(): void
    {
        $this->assertSame([], $this->verdict($this->good([
            'capture' => 'support_ticket__light-en.png',
            'observed' => ['contentInnerTextLen' => 174 * 3],
        ])), 'A reading above the baseline is content added, not content missing.');
    }

    /**
     * THE ABSOLUTE FLOOR IS WHAT KEEPS A SHORT SURFACE USABLE. `/users` renders 170 characters, so
     * five per cent of it is eight -- and a changed digit or a pluralisation can cross that. Both
     * thresholds must be exceeded, so an eight-character drop on that surface is not a finding and
     * a twenty-character one is.
     */
    public function test_a_tiny_drop_on_a_short_surface_is_not_a_finding_but_a_real_one_is(): void
    {
        /*
         * 11 CHARACTERS, NOT 8, AND THE DIFFERENCE IS WHY THIS TEST NOW PROVES ANYTHING.
         *
         * The first draft used 162 -- an 8-character drop on a 170-character surface -- which is
         * below BOTH thresholds (16 absolute, 9 at five per cent). So the fraction arm refused it
         * on its own and the absolute floor was never under test: two mutants that gutted the
         * absolute floor, setting it to one character and turning the `&&` into an `||`, both
         * SURVIVED. 159 is the discriminating case: 11 lost clears the fraction arm (>= 9) and not
         * the absolute one (>= 16), so this assertion now passes only while BOTH are required.
         */
        $this->assertSame([], $this->verdict($this->good([
            'capture' => 'users__light-en.png',
            'observed' => ['contentInnerTextLen' => 159],
        ])), 'An 11-character drop on a 170-character surface clears the 5% arm but not the '
            . '16-character one, and both are required.');

        $this->assertStringStartsWith('content-shrank:', $this->verdict($this->good([
            'capture' => 'users__light-en.png',
            'observed' => ['contentInnerTextLen' => 150],
        ]))[0]);
    }

    /**
     * A CELL WITH NO BASELINE IS AN ABSENCE, NOT A VERDICT -- in either direction. Inventing a
     * finding would redden every new surface on the day it is added; passing it silently would let
     * the coverage rot, which is why the caller counts and prints these instead.
     */
    public function test_a_cell_with_no_baseline_entry_is_neither_passed_nor_failed_by_this_rule(): void
    {
        $unknown = $this->good([
            'capture' => 'a_surface_nobody_has_measured__light-en.png',
            'observed' => ['contentInnerTextLen' => 3],
        ]);

        $this->assertSame([], $this->verdict($unknown),
            'A cell absent from the baseline must not be refused by the floor.');
        $this->assertSame([], CaptureAssertionVerdict::of($unknown, null, null),
            'And passing no baseline at all must leave the comparator exactly as it was.');
    }

    /** A zero or negative baseline reading is not an expectation; `empty-content` owns zero. */
    public function test_a_baseline_of_zero_is_not_treated_as_an_expectation(): void
    {
        $this->assertSame([], $this->verdict(
            $this->good(['capture' => 'z.png', 'observed' => ['contentInnerTextLen' => 400]]),
            ['z.png' => 0]
        ));
    }

    // ----------------------------------------------------------------- the theme-pair floor

    /**
     * `P2.5-B-02`'s GAP: A SURFACE WITH NO BASELINE ENTRY GETS NO UNDER-POPULATION CHECK AT ALL.
     *
     * `content-shrank` needs an external baseline from a settled run. That covers captures taken
     * from now on, and the row says plainly what it does not cover: *"the 2,558 captures already in
     * the matrix were taken before it and carry no sidecar"*, so the 249-surfaces-verified claim
     * still rests on file existence for its EXISTING captures. A first capture of a new surface has
     * nothing to compare against either. Against zero — which is all `empty-content` can do — an
     * under-populated capture passes: `/customer` was photographed with its ajax grid EMPTY and
     * read 288 against the populated 576, and **every check the comparator made was satisfied**.
     *
     * THE FLOOR THAT NEEDS NO BASELINE IS THE SURFACE'S OWN FOUR CELLS, and the premise was
     * measured over the 244 committed sidecars of the 2026-12-01 sweep before any of this was
     * written:
     *
     *   THEME pairs (light vs dark, same locale): **117 of 122 identical to the character.**
     *   LOCALE pairs (en vs ar, same theme):      only **4 of 122** identical.
     *
     * So theme does not change content length and locale does. A divergence inside a theme pair
     * therefore cannot be a locale effect, and — both cells coming from the SAME run on the SAME
     * tree — cannot be a source change either, which is the confound the baseline rule has to
     * triage by hand. That makes it the one cross-cell comparison with no cause to guess, and the
     * comparator's own docblock is explicit that guessing cause is forbidden here.
     *
     * AND IT REPRODUCES THE KNOWN RESULT WITHOUT THE BASELINE. The five divergent theme pairs in
     * that sweep are exactly the five races the `content-shrank` docblock already names from
     * baseline comparison — `order`, `product` and `stock_reports` short in `dark-en`; `category`
     * and `menus` in `light-ar`. Five of five, found with no settled run to compare against.
     */
    public function test_a_cell_far_below_its_own_theme_pair_is_refused_without_any_baseline(): void
    {
        $findings = CaptureAssertionVerdict::acrossThemePairs([
            'customer__light-en.png' => 576,
            'customer__dark-en.png' => 288,
            'customer__light-ar.png' => 611,
            'customer__dark-ar.png' => 611,
        ]);

        $this->assertCount(1, $findings, 'exactly one of the two theme pairs diverges');
        $this->assertStringStartsWith('theme-pair-divergence:', $findings[0]);
        $this->assertStringContainsString('customer', $findings[0]);
        $this->assertStringContainsString('288', $findings[0],
            'the finding must carry both readings, or a reader cannot tell which cell to re-take');
        $this->assertStringContainsString('576', $findings[0]);
    }

    /**
     * THE LOCALE PAIR IS NOT COMPARED, and this is the assertion that keeps the rule usable.
     *
     * Measured: only 4 of 122 locale pairs are identical, and legitimate divergences reach 73.6%
     * (`stock_reports`, 160 against 606). A rule that compared `en` against `ar` would refuse
     * almost every surface in the evidence base — which is how a gate gets switched off.
     */
    public function test_a_locale_difference_is_not_a_finding_however_large(): void
    {
        $this->assertSame([], CaptureAssertionVerdict::acrossThemePairs([
            'stock_reports__light-en.png' => 160,
            'stock_reports__dark-en.png' => 160,
            'stock_reports__light-ar.png' => 606,
            'stock_reports__dark-ar.png' => 606,
        ]), 'en against ar is a legitimate difference and must never be compared');
    }

    /**
     * THE THRESHOLD IS BOUNDED FROM BOTH SIDES BY THE SAME READINGS, not picked.
     *
     *   legitimate variation, lower bound: **0** — 117 of 122 theme pairs identical to the char;
     *   smallest real defect, upper bound: **78 characters / 52.3%** (`menus light-ar`, 71 vs 149).
     *
     * The gate reuses `content-shrank`'s 5% AND 16 characters, which sits inside that window with
     * room at both ends: nearly five times more sensitive than the smallest defect observed, and
     * above the zero that legitimate variation actually shows. Both limbs must be exceeded, so a
     * changed digit on a 170-character surface cannot fire it.
     */
    public function test_a_small_divergence_inside_the_measured_tolerance_is_not_a_finding(): void
    {
        $this->assertSame([], CaptureAssertionVerdict::acrossThemePairs([
            'tiny__light-en.png' => 170,
            'tiny__dark-en.png' => 162,
        ]), '8 characters on a 170-character surface is inside both limbs');

        $this->assertSame([], CaptureAssertionVerdict::acrossThemePairs([
            'big__light-en.png' => 7000,
            'big__dark-en.png' => 6900,
        ]), '100 characters on a 7,000-character board is 1.4% -- under the fraction limb');
    }

    /**
     * A HALF PAIR IS AN ABSENCE, NOT A PASS AND NOT A FINDING -- the rule `content-shrank` already
     * takes for an unbaselined cell. A surface captured in one theme only has nothing to compare,
     * and inventing a finding would redden every single-combination fragment.
     */
    public function test_a_surface_with_only_one_theme_is_not_judged(): void
    {
        $this->assertSame([], CaptureAssertionVerdict::acrossThemePairs([
            'only__light-en.png' => 20,
        ]));
    }

    /**
     * THE CURRENT `__<lang>_<dir>_<theme>` NAMING FORMS PAIRS TOO -- the scheme every 2026-12-01
     * sweep directory actually writes. The theme-pair floor parsed only `__<theme>-<lang>` and so
     * read ZERO pairs from `frag-unfiltered-2026-12-01`'s 133 captures, failing its own premise
     * (capture-assertion gate, 2026-12-07). Both schemes must pair, and the writing direction must
     * stay in the locale so an LTR cell never pairs with an RTL one.
     */
    public function test_the_current_combo_naming_scheme_forms_theme_pairs(): void
    {
        $findings = CaptureAssertionVerdict::acrossThemePairs([
            'board__en_ltr_light.png' => 576,
            'board__en_ltr_dark.png' => 288,   // diverges from its light cell
            'board__ar_rtl_light.png' => 611,
            'board__ar_rtl_dark.png' => 611,   // identical -- not a finding
        ]);

        $this->assertCount(1, $findings, 'the en_ltr pair diverges; the ar_rtl pair does not');
        $this->assertStringStartsWith('theme-pair-divergence:', $findings[0]);
        $this->assertStringContainsString('board', $findings[0]);
        $this->assertStringContainsString('en_ltr', $findings[0],
            'the locale must keep its writing direction so LTR and RTL cells never pair');

        // A matched current-scheme pair is clean.
        $this->assertSame([], CaptureAssertionVerdict::acrossThemePairs([
            'clean__en_ltr_light.png' => 900,
            'clean__en_ltr_dark.png' => 900,
        ]));
    }

    public function test_theme_pair_coordinates_parses_both_schemes_and_rejects_neither(): void
    {
        $this->assertSame(
            ['surface' => 'product_list', 'locale' => 'ar', 'theme' => 'dark'],
            CaptureAssertionVerdict::themePairCoordinates('product_list__dark-ar.png'),
            'the older <surface>__<theme>-<lang> scheme'
        );

        $this->assertSame(
            ['surface' => 'x-datatable', 'locale' => 'en_ltr', 'theme' => 'light'],
            CaptureAssertionVerdict::themePairCoordinates('x-datatable__en_ltr_light.png'),
            'the current <surface>__<lang>_<dir>_<theme> scheme'
        );

        $this->assertNull(
            CaptureAssertionVerdict::themePairCoordinates('not-a-capture.png'),
            'a name matching neither scheme is left alone, not guessed at'
        );
    }

    /**
     * THE POSITIVE CONTROL OVER THE REAL EVIDENCE BASE, so this rule cannot pass by going quiet.
     *
     * Every assertion above is built from a hand fixture. This one feeds the rule the five
     * divergent theme pairs measured in the committed 2026-12-01 sweep and requires all five to be
     * named -- so a recogniser that stopped parsing capture names, or a threshold edited upwards,
     * fails here rather than reporting a clean evidence base.
     */
    public function test_the_five_measured_races_in_the_committed_sweep_are_all_named(): void
    {
        $findings = CaptureAssertionVerdict::acrossThemePairs([
            'order__light-en.png' => 1331,        'order__dark-en.png' => 537,
            'product__light-en.png' => 1052,      'product__dark-en.png' => 384,
            'stock_reports__light-en.png' => 585, 'stock_reports__dark-en.png' => 160,
            'category__light-ar.png' => 96,       'category__dark-ar.png' => 250,
            'menus__light-ar.png' => 71,          'menus__dark-ar.png' => 149,
            // and a settled surface from the same sweep, which must NOT be named
            'warehouses_stock__light-en.png' => 2357,
            'warehouses_stock__dark-en.png' => 2357,
        ]);

        $this->assertCount(5, $findings, 'five divergent pairs, and the settled one is not among them');

        foreach (['order', 'product', 'stock_reports', 'category', 'menus'] as $surface) {
            $this->assertNotEmpty(
                array_filter($findings, fn ($f) => str_contains($f, $surface)),
                "the measured race on `{$surface}` is not reported, so this rule has stopped biting"
            );
        }

        $this->assertEmpty(
            array_filter($findings, fn ($f) => str_contains($f, 'warehouses_stock')),
            'a surface whose theme pair is identical to the character was reported'
        );
    }

    public function test_every_rule_the_comparator_applies_is_reachable(): void
    {
        $reasons = CaptureAssertionVerdict::reasons();

        $this->assertSame([
            'bad-status',
            'capture-name-mismatch',
            'content-shrank',
            'debug-bar',
            'dir-mismatch',
            'empty-content',
            'incomplete-sidecar',
            'lang-mismatch',
            'no-landmark',
            'no-title',
            'theme-mismatch',
            'theme-pair-divergence',
            'wrong-route',
        ], $reasons, 'a reason nothing in this file drives is a rule nobody has shown to bite');

        $drivenHere = [];
        foreach ([
            $this->good(['observed' => ['status' => 500]]),
            $this->good(['capture' => 'customer__light-en.png', 'observed' => ['contentInnerTextLen' => 288]]),
            $this->good(['observed' => ['debugbarRoots' => 1]]),
            $this->good(['observed' => ['htmlDir' => 'ltr']]),
            $this->good(['observed' => ['contentInnerTextLen' => 0]]),
            ['capture' => 'x.png'],
            $this->good(['observed' => ['htmlLang' => 'en']]),
            $this->good(['observed' => ['landmarkFound' => false]]),
            $this->good(['observed' => ['title' => '']]),
            $this->good(['observed' => ['dataSsTheme' => null]]),
            $this->good(['observed' => ['route' => '/dashboard']]),
        ] as $sidecar) {
            foreach (CaptureAssertionVerdict::of($sidecar, null, self::MEASURED_BASELINE) as $finding) {
                $drivenHere[] = strtok($finding, ':');
            }
        }
        $drivenHere[] = 'capture-name-mismatch';

        /*
         * `theme-pair-divergence` IS DRIVEN THROUGH ITS OWN ENTRY POINT, and it is listed here
         * rather than exempted. The comparator now has two: `of()` judges one sidecar, and
         * `acrossThemePairs()` judges a surface's cells against each other -- which is the only way
         * to check under-population with no baseline, and so cannot be reached from a single
         * sidecar. Adding it to this census rather than carving it out is the point: a reason that
         * no test drives is a rule nobody has shown to bite, whichever method emits it.
         */
        foreach (CaptureAssertionVerdict::acrossThemePairs([
            'customer__light-en.png' => 576,
            'customer__dark-en.png' => 288,
        ]) as $finding) {
            $drivenHere[] = strtok($finding, ':');
        }

        $this->assertSame($reasons, array_values(array_unique(array_intersect($reasons, array_unique($drivenHere)))));
    }
}
