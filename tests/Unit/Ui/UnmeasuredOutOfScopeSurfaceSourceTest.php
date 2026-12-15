<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P2.5-B-03`, ROW 333 — "Top brand/category chart fragment (OUT OF SCOPE — Phase 05)", MEASURED.
 * =================================================================================================
 *
 * The row's whole reason is "Phase 05 (Marketing & Analytics), as the inventory row title itself
 * states", which is the shape B-03's gap names: a classification read off the row's own name. Two
 * measurements, and they point the other way.
 *
 * (1) THE FRAGMENT IS THE MERCHANT DASHBOARD'S. `resources/views/order/brand_category_chart.blade.php`
 *     is replaced into `#category-tab-data` / `#brand-tab-data` by `route('top.brand.category.chart')`,
 *     and that route is named in EXACTLY ONE view in the tree: `resources/views/dashboard.blade.php`,
 *     the merchant dashboard. `App\Support\MerchantDashboardAbilities` describes it as a
 *     merchant-dashboard ability in the same words. So by its single caller it is Phase 02 / 2.5
 *     merchant scope, not Phase 05's.
 *
 * (2) AND THE SAME MATRIX ALREADY CARRIES IT AS DONE, UNDER ANOTHER NAME. Row 399, "Top Category /
 *     Top Brand 'By Sales' body", cites `POST /top-brand-category-chart` and is REDESIGNED AND
 *     VERIFIED under `P2.5-PKG-A-03` with four captures. Row 333 and row 399 are the same surface.
 *     So the honest disposition is not "out of scope" but DUPLICATE OF A COMPLETED ROW — which is a
 *     better answer than the one B-03 asked for, and the opposite of an opinion.
 *
 * AND ROW 399'S OWN CITATION IS STALE, which is the third thing this file pins. It says
 * `routes/web.php:414`; the declaration is at a different line today and `:414` holds an unrelated
 * route. So the citation is converted here to the thing that cannot drift — the route NAME and the
 * handler METHOD — exactly as CLAUDE.md's convention says. No line number appears in this file.
 *
 * NOT CLAIMED: nothing here promotes, demotes or edits a matrix row. `PHASE-2.5-COVERAGE-MATRIX.md`
 * is generated and ratcheted, and reclassifying a row between authoritative counts is a decision,
 * not a measurement. This file is the measurement the decision would rest on.
 */
final class UnmeasuredOutOfScopeSurfaceSourceTest extends TestCase
{
    private const FRAGMENT = 'resources/views/order/brand_category_chart.blade.php';

    private const DASHBOARD = 'resources/views/dashboard.blade.php';

    private const ROUTES = 'routes/web.php';

    private const HANDLER = 'app/Http/Controllers/HomeController.php';

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function read(string $rel): string
    {
        $path = self::root() . '/' . $rel;
        $this->assertFileExists($path, "premise: {$rel} is not where this file expects it");

        return (string) file_get_contents($path);
    }

    #[Test]
    public function test_the_fragment_is_the_merchant_dashboards_and_has_exactly_one_caller(): void
    {
        $fragment = $this->read(self::FRAGMENT);

        /* The fragment says where it goes, and the two target ids are the dashboard's own tabs. */
        foreach (['#category-tab-data', '#brand-tab-data'] as $target) {
            $this->assertStringContainsString($target, $fragment,
                "the fragment no longer names {$target}, so the caller claim below needs re-reading");
        }

        /* THE CALLER SET, enumerated over the whole view tree rather than asserted. A census that
           only looked at the dashboard would answer "the dashboard calls it", which is a different
           question from "nothing else does". */
        $callers = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::root() . '/resources/views')
        );
        foreach ($it as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $src = (string) preg_replace('/\{\{--.*?--\}\}/s', '',
                (string) file_get_contents($file->getPathname()));

            if (str_contains($src, 'top.brand.category.chart')) {
                $callers[] = str_replace(self::root() . '/', '', $file->getPathname());
            }
        }

        sort($callers);

        $this->assertSame([self::DASHBOARD], $callers,
            'the Top Brand / Top Category fragment is reached from a different set of views than '
            . 'the merchant dashboard alone. Row 333 of the coverage matrix calls it Phase 05 '
            . 'scope on the strength of its own row title; its caller is what decides.');
    }

    #[Test]
    public function test_the_route_and_its_handler_are_cited_by_name_rather_than_by_line(): void
    {
        $routes = $this->read(self::ROUTES);

        $this->assertStringContainsString(
            "Route::post('/top-brand-category-chart', [HomeController::class, 'top_brand_category_chart'])->name('top.brand.category.chart')",
            $routes,
            'the route declaration this measurement rests on has changed shape');

        $this->assertStringContainsString(
            'public function top_brand_category_chart(Request $request)',
            $this->read(self::HANDLER),
            'HomeController::top_brand_category_chart() is gone, so the surface named by rows 333 '
            . 'and 399 is no longer the one measured here');
    }

    /**
     * THE STALE CITATION, PINNED AS STALE. Row 399 of the matrix cites `routes/web.php:414` for
     * this route. Asserting that line does NOT hold it is what keeps the finding from decaying
     * into "somebody probably fixed that" — and if a future edit happens to move the route onto
     * that line, this case fails and says the citation became correct by accident, which is still
     * a reason to convert it rather than trust it.
     */
    #[Test]
    public function test_the_matrix_citation_for_this_route_points_at_an_unrelated_line(): void
    {
        $lines = explode("\n", $this->read(self::ROUTES));

        $this->assertArrayHasKey(413, $lines, 'premise: routes/web.php is shorter than the cited line');

        $this->assertStringNotContainsString('top-brand-category-chart', $lines[413],
            'routes/web.php line 414 now DOES declare this route, so the coverage matrix\'s '
            . 'citation is accidentally correct. Convert it to the route name anyway: a line key '
            . 'that happens to be right is the case CLAUDE.md records as the most misleading.');
    }
}
