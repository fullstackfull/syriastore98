<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A REPORT VIEW MUST NOT INITIALISE A CHART ON AN ELEMENT NOTHING RENDERS.
 * =============================================================================================
 *
 * WHAT WAS WRONG, MEASURED 2026-12-17 by driving the running application at 1440x900 in all four
 * combinations. `reports/order_report.blade.php` and `reports/bar_chart_order_report.blade.php`
 * initialised five ApexCharts between them on `.myChart`, `.traffic-chart` and
 * `.radialbar-charts`. None of those three elements exists: the handlers return a fragment built
 * from `order_chart_data` / `order_bar_chart_data`, which ship the numbers through the
 * `ss.bar-chart` component as real tables instead. So every call raised an uncaught
 * "Element not found" -- two on /order-reports and three on /order-reports-data, on EVERY load, in
 * en-LTR and ar-RTL, light and dark. `reports/index.blade.php` had the identical cleanup already
 * and was the only one of the three that loaded clean, which is what made the difference visible.
 *
 * WHY A STATUS ASSERTION CANNOT SEE THIS, and why it sat through a 22,000-case Feature suite: the
 * pages answer HTTP 200, the server-rendered body is correct, the titles and tables are all there,
 * and the only symptom is a JavaScript exception. The capture harness that found it reported
 * "16 rows, 0 not clean" in the same run, because its premises are HTTP, theme, direction and
 * landed title -- a console error is none of those.
 *
 * THIS IS A SAFE-SET CENSUS, NOT A LIST OF BAD SELECTORS. The dangerous-spellings version of this
 * test would name `.myChart` and would be blind to the next selector nobody thought of -- the
 * mistake this repository has made eight times. Instead the SAFE set is enumerated: a selector
 * some view under `resources/views/reports/` actually renders. Anything a chart is initialised on
 * that is in neither the initialising view nor any fragment it could inject is dead BY DEFAULT.
 *
 * Comments are stripped before the census in both directions. A docblock naming `.myChart` while
 * explaining that the call was removed would otherwise satisfy the safe set and hide a real one --
 * the hazard this file's own prose would create, since the paragraph above names all three.
 */
class ReportChartInitialisationIsLiveTest extends TestCase
{
    private const DIR = 'resources/views/reports';

    /** Blade and JavaScript comments both, because a selector named in prose is not rendered. */
    private function live(string $source): string
    {
        $source = preg_replace('/\{\{--.*?--\}\}/s', ' ', $source) ?? $source;
        $source = preg_replace('#/\*.*?\*/#s', ' ', $source) ?? $source;

        return preg_replace('#//[^\n]*#', ' ', $source) ?? $source;
    }

    /** @return array<string, string> file => comment-stripped source */
    private function views(): array
    {
        $out = [];
        foreach (glob(base_path(self::DIR . '/*.blade.php')) ?: [] as $path) {
            $out[basename($path)] = $this->live((string) file_get_contents($path));
        }

        return $out;
    }

    #[Test]
    public function test_the_report_views_are_actually_present(): void
    {
        $views = $this->views();

        $this->assertGreaterThan(
            10,
            count($views),
            'Premise: no report views were read, so every assertion below is vacuous.'
        );
        $this->assertArrayHasKey('order_report.blade.php', $views);
        $this->assertArrayHasKey('bar_chart_order_report.blade.php', $views);
        $this->assertArrayHasKey('index.blade.php', $views);
    }

    #[Test]
    public function test_every_chart_is_initialised_on_an_element_some_report_view_renders(): void
    {
        $views = $this->views();

        // THE SAFE SET: every class this directory's markup actually puts on an element.
        $rendered = [];
        foreach ($views as $source) {
            if (preg_match_all('/class\s*=\s*"([^"]*)"/', $source, $m) > 0) {
                foreach ($m[1] as $attr) {
                    foreach (preg_split('/\s+/', trim($attr)) ?: [] as $cls) {
                        if ($cls !== '') {
                            $rendered[$cls] = true;
                        }
                    }
                }
            }
        }

        $this->assertGreaterThan(
            50,
            count($rendered),
            'Premise: the safe set of rendered classes is implausibly small, so a dead selector '
            . 'would be reported for every chart rather than for the broken ones.'
        );

        $dead = [];
        foreach ($views as $file => $source) {
            if (preg_match_all(
                '/new\s+ApexCharts\s*\(\s*document\.querySelector\(\s*[\'"]\.([A-Za-z0-9_-]+)[\'"]/',
                $source,
                $m
            ) > 0) {
                foreach ($m[1] as $selector) {
                    if (! isset($rendered[$selector])) {
                        $dead[] = "{$file} initialises a chart on .{$selector}";
                    }
                }
            }
        }

        $this->assertSame(
            [],
            $dead,
            "A report view initialises a chart on an element no view under " . self::DIR . " renders. "
            . "ApexCharts throws an uncaught \"Element not found\" when its selector resolves to "
            . "null, so this is a JavaScript exception on every load of that page, in every "
            . "language and theme -- and the page still answers HTTP 200 with a correct "
            . "server-rendered body, so no status assertion and no capture premise can see it. "
            . "Either render the element or remove the initialisation; the fragments ship the "
            . "numbers through the ss.bar-chart component as tables, which is the accessible "
            . "representation the charts never had. Dead: " . implode('; ', $dead)
        );
    }
}
