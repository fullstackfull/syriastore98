<?php

namespace Tests\Unit\Marketing;

use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `MKT-001` (b) — THE REVERSE DIRECTION, ON EVERY SCREEN IT NAMES.
 * =================================================================================================
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `MKT-001` row: *"(b) NOT IMPLEMENTED — the REVERSE
 * direction. **No analytics, report or finance screen** links to any marketing screen. Buildable
 * with no owner decision: it is the mirror of (a), one shared partial plus an include."*
 *
 * THE PARTIAL AND ONE INCLUDE ARRIVED FIRST, AND ONE INCLUDE IS NOT THE MIRROR.
 * `resources/views/marketing/_marketing_link.blade.php` shipped with `ca487845c` together with a
 * single include, on `analytics/index.blade.php`. Direction (a) is **five** screens — every screen
 * the Marketing menu leads to — so the mirror is every screen the Reports and Finance menu entries
 * lead to, and eleven of the twelve had nothing. Measured before this test was made to pass: one
 * covered, twelve in the derived set.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SUBJECT SET IS DERIVED FROM THE MENU, NOT HAND-KEPT
 * -------------------------------------------------------------------------------------------------
 *
 * A hand-written list of report screens is the duplicated-figure hazard CLAUDE.md records: it is
 * only safe if something reads both. So {@see self::test_the_map_is_exactly_the_set_of_menu_destinations()}
 * re-derives the destinations from `App\Listeners\CompanyMenuListener`'s own source, in BOTH
 * directions — a report screen added to that menu and not to the map fails, and a route in the map
 * that the menu does not register fails too. A thirteenth report screen therefore cannot be added
 * without either carrying the link or reddening this test.
 *
 * READ FROM SOURCE, NOT FROM A BOOTED MENU, for the reason `MenuZoneCoverageTest` states and
 * CLAUDE.md measures: `module_is_active()` resolves its principal from `Auth::check()` first, so a
 * booted menu in a test body with nobody signed in is SHORTER than the registry and a census over
 * it would silently check fewer screens.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS IN THE SET, AND THE ONE BOUNDARY THAT IS A CHOICE
 * -------------------------------------------------------------------------------------------------
 *
 * A **menu destination**: an entry under `reports` or `order_reports` that carries a route, plus the
 * top-level `finance` entry. `reports` and `order_reports` themselves carry `'route' => ''` — they
 * are containers and have no screen to put a link on.
 *
 * `finance.withdrawals` and `finance.unreconciled-captures` are deliberately NOT in the set and the
 * reason is stated rather than left as an omission: they are not menu entries (`CompanyMenuListener`
 * registers no child of `finance`), they are reached from inside `finance.index`, which carries the
 * link. The mirror of (a) is the menu-reachable set, because (a) is the five Marketing-MENU screens.
 *
 * -------------------------------------------------------------------------------------------------
 * THE MAP CANNOT POINT AT THE WRONG FILE
 * -------------------------------------------------------------------------------------------------
 *
 * A route-to-view map could satisfy the coverage assertion while naming a blade the handler never
 * renders — green for exactly the wrong reason. So
 * {@see self::test_each_mapped_view_is_one_its_own_handler_renders()} resolves each route through the
 * router to its controller action, reads that method's body with comments stripped, and requires the
 * mapped view name to appear in it. The handler is the authority on which blade is its screen.
 */
final class ReverseMarketingLinkCoverageTest extends TestCase
{
    use ScansPhpMethods;
    use StripsSourceComments;

    /**
     * The include a screen carries. Asserted literally because that IS the delivery: the gate lives
     * in the partial, so the include is the whole of what each screen contributes.
     */
    private const INCLUDE_STATEMENT = "@include('marketing._marketing_link')";

    /**
     * route name => the blade file that route's own handler renders.
     *
     * Both halves are checked: the KEY SET against the menu registry, and each VALUE against the
     * handler's own source.
     *
     * @var array<string,string>
     */
    private const SCREENS = [
        'analytics.index' => 'resources/views/analytics/index.blade.php',
        'analytics.reports' => 'resources/views/analytics/custom-reports.blade.php',
        'reports.finance' => 'resources/views/reports/finance_report.blade.php',
        'reports.index' => 'resources/views/reports/index.blade.php',
        'reports.order_report' => 'resources/views/reports/order_report.blade.php',
        'reports.order_product_report' => 'resources/views/reports/sale_by_product.blade.php',
        'reports.order_category_report' => 'resources/views/reports/sale_by_category.blade.php',
        'reports.order_downloadable_report' => 'resources/views/reports/downloadable_product_report.blade.php',
        'reports.order_brand_report' => 'resources/views/reports/sale_by_brand.blade.php',
        'reports.orderCountryReport' => 'resources/views/reports/order_country_Report.blade.php',
        'reports.orderStatusReport' => 'resources/views/reports/orderStatusReport.blade.php',
        'reports.top_product' => 'resources/views/reports/top_5_reports.blade.php',
        'reports.stock_report' => 'resources/views/reports/stock_report.blade.php',
        'finance.index' => 'resources/views/finance/index.blade.php',
    ];

    private const LISTENER = 'app/Listeners/CompanyMenuListener.php';

    /**
     * EVERY `$menu->add([...])` BLOCK, as `name`/`parent`/`route` triples.
     *
     * Comments are stripped first. CLAUDE.md records eight times a census was satisfied — or broken
     * — by prose about the thing it measures, and this file's own docblock quotes `'route' => ''`.
     *
     * @return list<array{name: string, parent: ?string, route: string}>
     */
    private function menuEntries(): array
    {
        $source = $this->sourceWithoutComments(self::LISTENER);

        $entries = [];

        foreach (explode('$menu->add([', $source) as $index => $chunk) {
            if ($index === 0) {
                continue;
            }

            $end = strpos($chunk, ']);');

            if ($end === false) {
                continue;
            }

            $block = substr($chunk, 0, $end);

            $entries[] = [
                'name' => $this->stringKey($block, 'name'),
                'parent' => preg_match('/\'parent\'\s*=>\s*null/', $block) === 1
                    ? null
                    : $this->stringKey($block, 'parent'),
                'route' => $this->stringKey($block, 'route'),
            ];
        }

        return $entries;
    }

    private function stringKey(string $block, string $key): string
    {
        return preg_match('/\'' . $key . '\'\s*=>\s*\'([^\']*)\'/', $block, $m) === 1 ? $m[1] : '';
    }

    /**
     * THE DESTINATIONS THE REQUIREMENT NAMES: the Reports section's screens and the Finance screen.
     *
     * @return list<string>
     */
    private function menuDestinations(): array
    {
        $routes = [];

        foreach ($this->menuEntries() as $entry) {
            if ($entry['route'] === '') {
                continue;
            }

            $isReportChild = in_array($entry['parent'], ['reports', 'order_reports'], true);
            $isFinance = $entry['parent'] === null && $entry['name'] === 'finance';

            if ($isReportChild || $isFinance) {
                $routes[] = $entry['route'];
            }
        }

        sort($routes);

        return array_values(array_unique($routes));
    }

    public function test_the_menu_registry_is_actually_being_read(): void
    {
        /*
         * THE SANITY CHECK FIRST, because every assertion below rests on the parse. CLAUDE.md:
         * "a census that credits none of a known census's coverage should be suspected on that
         * alone" — a regex that matched nothing would make the set comparison compare two empty
         * arrays and pass for the worst possible reason.
         */
        $entries = $this->menuEntries();

        $this->assertGreaterThan(
            50,
            count($entries),
            'the $menu->add() parse found almost nothing, so every assertion in this file is vacuous'
        );

        $names = array_column($entries, 'name');

        foreach (['reports', 'order_reports', 'finance', 'marketing'] as $expected) {
            $this->assertContains(
                $expected,
                $names,
                'the parse did not find the menu entry named ' . $expected
            );
        }
    }

    public function test_the_map_is_exactly_the_set_of_menu_destinations(): void
    {
        $derived = $this->menuDestinations();
        $mapped = array_keys(self::SCREENS);
        sort($mapped);

        $this->assertSame(
            $derived,
            $mapped,
            'the Reports/Finance menu destinations and this file\'s map have diverged. A new report '
            . 'screen must carry the reverse marketing link and be listed here; a route removed from '
            . 'the menu must leave this map.'
        );
    }

    public function test_each_mapped_view_is_one_its_own_handler_renders(): void
    {
        foreach (self::SCREENS as $routeName => $relative) {
            $route = $this->app->make('router')->getRoutes()->getByName($routeName);

            $this->assertNotNull($route, 'no route is named ' . $routeName);

            $action = (string) $route->getAction('controller');

            $this->assertStringContainsString(
                '@',
                $action,
                $routeName . ' is not a controller action, so its screen cannot be resolved'
            );

            [$class, $method] = explode('@', $action, 2);

            $file = 'app/' . str_replace('\\', '/', substr($class, strlen('App\\'))) . '.php';

            $body = null;

            foreach ($this->methodsIn($file) as $candidate) {
                if ($candidate['name'] === $method) {
                    $body = $candidate['body'];
                    break;
                }
            }

            $this->assertNotNull($body, $file . ' has no method ' . $method);

            // `resources/views/reports/index.blade.php` -> `reports.index`
            $viewName = str_replace(
                '/',
                '.',
                substr($relative, strlen('resources/views/'), -strlen('.blade.php'))
            );

            $this->assertStringContainsString(
                "'" . $viewName . "'",
                $body,
                $routeName . ' is mapped to ' . $relative . ', but ' . $class . '::' . $method
                . '() never names that view — the map points at a blade this handler does not render'
            );
        }
    }

    public function test_every_mapped_screen_carries_the_reverse_marketing_link(): void
    {
        $missing = [];

        foreach (self::SCREENS as $routeName => $relative) {
            $path = base_path($relative);

            $this->assertFileExists($path, $routeName . ' is mapped to a file that is not there');

            /*
             * COMMENTS STRIPPED, so a Blade docblock that QUOTES the include — and this delivery's
             * docblocks do quote it — cannot satisfy the assertion. That is CLAUDE.md's
             * census-reads-comments trap arriving in the test that depends on it.
             */
            $source = $this->sourceWithoutComments($path);

            if (! str_contains($source, self::INCLUDE_STATEMENT)) {
                $missing[] = $routeName . ' (' . $relative . ')';
            }
        }

        $this->assertSame(
            [],
            $missing,
            "MKT-001 (b): these analytics/report/finance screens do not link back to marketing:\n  "
            . implode("\n  ", $missing)
        );
    }
}
