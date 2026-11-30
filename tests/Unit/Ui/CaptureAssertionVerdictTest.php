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

    public function test_every_rule_the_comparator_applies_is_reachable(): void
    {
        $reasons = CaptureAssertionVerdict::reasons();

        $this->assertSame([
            'bad-status',
            'capture-name-mismatch',
            'debug-bar',
            'dir-mismatch',
            'empty-content',
            'incomplete-sidecar',
            'lang-mismatch',
            'no-landmark',
            'no-title',
            'theme-mismatch',
            'wrong-route',
        ], $reasons, 'a reason nothing in this file drives is a rule nobody has shown to bite');

        $drivenHere = [];
        foreach ([
            $this->good(['observed' => ['status' => 500]]),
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
            foreach (CaptureAssertionVerdict::of($sidecar) as $finding) {
                $drivenHere[] = strtok($finding, ':');
            }
        }
        $drivenHere[] = 'capture-name-mismatch';

        $this->assertSame($reasons, array_values(array_unique(array_intersect($reasons, array_unique($drivenHere)))));
    }
}
