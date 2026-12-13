<?php

namespace Tests\Feature\Security;

use App\Support\ModuleRouteManifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * P05-18 BOUNDARY (b)(3) — THE MODULE LAYER'S ANALYTICS ROUTES, AND WHY THE BOUNDARY'S OWN REASON
 * WAS WRONG.
 * =================================================================================================
 *
 * `P05-18` files three boundaries on the analytics authorization census. (b)(1) was closed on
 * 2026-12-01 by deriving the subject set from the filesystem; (b)(2) was settled on 2026-12-02 as a
 * closed design decision. (b)(3) reads: *"neither census can see a route declared by a WorkDo module,
 * since none loads in a test run"*, filed as **open by nature**.
 *
 * THE REASON IS FALSE IN BOTH HALVES, AND THIS FILE MEASURES BOTH:
 *
 *   1. **Modules DO load in a test run.** `LandingPage` and `LynomiaChat` are in
 *      `PackageServiceProvider::register()`'s `$staticAddons`, so they resolve with
 *      `add_on_managers` EMPTY — CLAUDE.md §1 records it and `StaticAddonsStayFirstPartyTest` pins
 *      the pair. Measured here: the booted route table of an ordinary test carries module routes
 *      with that table empty.
 *   2. **A census does not need the module to load.** The subject is a route DECLARATION, which is a
 *      file. `route-census.php` already loads every module through the production loader (452
 *      module routes with no authentication), `RouteCensusGateTest` fails on an unclassified one,
 *      and `Tests\Support\Security\EnablesWorkdoModules` loads any module inside a Feature test.
 *
 * SO WHAT IS GENUINELY MISSING IS A DIFFERENT AXIS, AND IT HAS A MEASURED PRECEDENT HERE.
 * `route-census.php` classifies routes with NO authentication. `P1-SEC-68` is the case of that axis
 * missing something: *"the census above classifies only routes with NO authentication, so the seven
 * Helpdesk routes behind `auth` + a permission + the plan check were never read"* — and each of them
 * looked a ticket up by its identifier alone. A module analytics route declared INSIDE an `auth`
 * group is in no census today: not in `route-census.php`'s (it has authentication), not in
 * `AnalyticsRouteAuthorizationCensusTest`'s (its subject set is `app/Http/Controllers/` and the
 * `platform/` prefix), and not in `ReportAuthorizationTest`'s (it filters on `ReportController@`).
 *
 * This file is that census, keyed on the SUBJECT rather than on the gate: every analytics-shaped
 * literal in every vendored module's route files, asserted equal to a declared map in both
 * directions, with each entry's host-side rule read from `ModuleRouteManifest::ADMINISTRATIVE`
 * rather than from a comment.
 *
 * THERE IS EXACTLY ONE TODAY, so the census is not vacuous by luck:
 * `GET campaigns/campaigns-analytics/{id}` → `CampaignsController@productAnalytics`, declared
 * `owner:campaign-route`. Its route group is `['web']` + `PlanModuleCheck:Campaigns` and carries **no
 * `auth`**, and `PlanModuleCheck::handle()` opens with `if (auth()->user() && ...)`, so it falls
 * through to `$next($request)` for a null user: the host-side manifest is the whole control, and
 * `AnonymousAdministrativeModuleRoutesTest` drives it anonymously, cross-tenant and as its owner.
 *
 * WHY THE SCAN IS TOKENISED AND WIDER THAN STRING LITERALS. A dangerous-spellings list is always
 * short by the one nobody thought of, so the recognition axis is every NAME in the file — string
 * literals, identifiers and qualified names alike. A URI (`campaigns-analytics/{id}`), a route name
 * (`campaigns.analytics`) and a handler method (`productAnalytics`) are literals; a single-action
 * controller written `[AnalyticsController::class]` is an identifier and no literal scan would see
 * it. Comments are NOT collected, which is deliberate and is asserted on a fixture: this project has
 * been bitten eight times by a census that reads prose about the thing it measures.
 */
final class VendoredModuleAnalyticsRouteCensusTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every analytics-shaped name a vendored module's route files declare, and the host-side control
     * that stands in front of it. Measured 2026-12-13 over 139 route files in 70 modules.
     *
     * @var array<string, array{literals: list<string>, manifest_key: string, rule: string, driven_by: string}>
     */
    private const DECLARED = [
        'Campaigns' => [
            'literals' => ['campaigns-analytics/{id}', 'campaigns.analytics', 'productAnalytics'],
            'manifest_key' => 'GET campaigns/campaigns-analytics/{id}',
            'rule' => 'owner:campaign-route',
            'driven_by' => 'tests/Feature/Security/AnonymousAdministrativeModuleRoutesTest.php',
        ],
    ];

    /** The shapes an analytics or reporting surface is named with. */
    private const SHAPES = '/analytic|report|chart|statistic/i';

    /** @var list<string> */
    private array $temporaryTrees = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryTrees as $tree) {
            if (is_dir($tree)) {
                exec('rm -rf '.escapeshellarg($tree));
            }
        }

        $this->temporaryTrees = [];

        parent::tearDown();
    }

    /**
     * @return list<string>
     */
    private function routeFilesUnder(string $modulesRoot): array
    {
        // BOTH SPELLINGS OF THE DIRECTORY. `LandingPage` ships `src/Routes/` with a capital R while
        // every other module uses `src/routes/`, and the same layout difference (`src/Models` vs
        // `src/app/Models`) silently returned zero for all four modules in the first pass of
        // VendoredCampaignModuleInventoryTest's count.
        $files = array_merge(
            glob($modulesRoot.'/*/src/routes/*.php') ?: [],
            glob($modulesRoot.'/*/src/Routes/*.php') ?: [],
        );

        sort($files);

        return array_values($files);
    }

    /**
     * @return array<string, list<string>> module => sorted analytics-shaped names
     */
    private function analyticsShapedNames(string $modulesRoot): array
    {
        $found = [];

        foreach ($this->routeFilesUnder($modulesRoot) as $file) {
            $module = basename(dirname($file, 3));

            foreach (token_get_all((string) file_get_contents($file)) as $token) {
                if (! is_array($token)) {
                    continue;
                }

                $name = match ($token[0]) {
                    T_CONSTANT_ENCAPSED_STRING => substr($token[1], 1, -1),
                    T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED => $token[1],
                    default => null,
                };

                if ($name === null || preg_match(self::SHAPES, $name) !== 1) {
                    continue;
                }

                $found[$module][$name] = true;
            }
        }

        foreach ($found as $module => $names) {
            $names = array_keys($names);
            sort($names);
            $found[$module] = $names;
        }

        ksort($found);

        return $found;
    }

    // -- premises ---------------------------------------------------------------------------------

    public function test_premise_the_scan_reaches_the_vendored_route_files(): void
    {
        $files = $this->routeFilesUnder(base_path('packages/workdo'));

        $this->assertGreaterThan(
            100,
            count($files),
            'The glob found almost no module route files, so this census measures nothing. The '
            .'module layout has changed, or packages/workdo/ is not where it was.'
        );

        $modules = array_unique(array_map(fn ($f) => basename(dirname($f, 3)), $files));

        $this->assertGreaterThan(50, count($modules), 'Only a handful of modules were reached.');
    }

    /**
     * NON-VACUITY, ON A FIXTURE. The real answer below is one entry, so an empty-set comparison
     * would be satisfied by two empty arrays if the scanner ever stopped working — the exact failure
     * `P05-18`'s own 2026-12-02 entry records ("its first draft passed against an EMPTY
     * declaration"). This drives the same scanner over a tree carrying every shape it must catch and
     * every shape it must not.
     */
    public function test_premise_the_scanner_finds_every_shape_and_no_comment(): void
    {
        $tree = sys_get_temp_dir().'/module-analytics-census-'.bin2hex(random_bytes(6));
        $this->temporaryTrees[] = $tree;

        mkdir($tree.'/FauxAnalytics/src/routes', 0o777, true);
        mkdir($tree.'/FauxPlain/src/Routes', 0o777, true);

        file_put_contents($tree.'/FauxAnalytics/src/routes/web.php', <<<'FIXTURE'
        <?php
        /* This prose mentions analytics and a report, and must not be collected. */
        // Nor must this chart comment.
        use Faux\ChartController;
        use Faux\OrderController;

        Route::get('faux-reports/{id}', [OrderController::class, 'salesAnalytics'])->name('faux.index');
        Route::get('faux-orders', [ChartController::class, 'index'])->name('faux.orders');
        FIXTURE);

        file_put_contents($tree.'/FauxPlain/src/Routes/web.php', <<<'FIXTURE'
        <?php
        Route::get('plain-orders', [Faux\OrderController::class, 'index'])->name('plain.orders');
        FIXTURE);

        $found = $this->analyticsShapedNames($tree);

        // BOTH SPELLINGS OF THE CLASS ARE REPORTED, and that is the point rather than noise: the
        // `use` line is a qualified name and the reference below it is a bare identifier, so a
        // module that imports the controller and one that writes it fully qualified at the call
        // site are each caught, whichever of the two it happens to use.
        $this->assertSame(
            ['FauxAnalytics' => ['ChartController', 'Faux\\ChartController', 'faux-reports/{id}', 'salesAnalytics']],
            $found,
            'The scanner must catch a URI literal, a handler method literal and a class name in '
            .'either spelling, must ignore comments, and must not report a module whose route file '
            .'has no analytics-shaped name at all.'
        );
    }

    /**
     * AND THE MODULE LAYER IS NOT EMPTY IN A TEST RUN, which is the half of boundary (b)(3) that is
     * stated as its reason. Measured with `add_on_managers` EMPTY, so the routes present are there
     * because of `$staticAddons`, not because a fixture enabled anything.
     */
    public function test_premise_a_vendored_directory_module_is_loaded_with_the_addon_table_empty(): void
    {
        $this->assertSame(
            0,
            DB::table('add_on_managers')->count(),
            'premise: this case is about what loads WITHOUT an add_on_managers row.'
        );

        $modules = [];

        // THE LEADING BACKSLASH IS OPTIONAL ON PURPOSE, and it is not a defensive flourish: the
        // first probe written for this measurement matched on the literal `\Workdo\` and read
        // ZERO LandingPage routes against a real 213, because `getActionName()` returns the
        // controller as the route declared it and these carry no leading separator. The reading
        // that followed -- "only LynomiaChat loads" -- was an artefact of the pattern, not a fact
        // about the loader. Note also that the two modules do not agree on their own layout:
        // LynomiaChat is `Workdo\LynomiaChat\app\Http\Controllers\…` and LandingPage is
        // `Workdo\LandingPage\Http\Controllers\…`, so only the first segment may be relied on.
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (preg_match('/^\\\\?Workdo\\\\([A-Za-z0-9_]+)\\\\/', $route->getActionName(), $m) === 1) {
                $modules[$m[1]] = ($modules[$m[1]] ?? 0) + 1;
            }
        }

        $this->assertNotEmpty(
            $modules,
            'No module route is in the booted route table, so `$staticAddons` has stopped loading '
            .'anything and P05-18 boundary (b)(3) would be true again.'
        );

        $names = array_keys($modules);
        sort($names);

        // BOTH DIRECTIONS, AND THE SET IS THE CLAIM RATHER THAN THE COUNTS. A module outside
        // `$staticAddons` appearing here is a loader change that widens what every route-table
        // census sees; one of these two disappearing is the boundary's reason becoming true again.
        // The counts (213 and 99 when this was written) are deliberately not asserted: they move
        // with every module change, and this project's duplicated figures are only safe when
        // something checks them.
        $this->assertSame(
            ['LandingPage', 'LynomiaChat'],
            $names,
            'The modules declaring routes with add_on_managers empty are no longer exactly the '
            .'$staticAddons pair that StaticAddonsStayFirstPartyTest pins.'
        );
    }

    // -- the census ---------------------------------------------------------------------------------

    public function test_every_analytics_shaped_name_a_vendored_module_declares_is_declared_here(): void
    {
        $found = $this->analyticsShapedNames(base_path('packages/workdo'));

        $declared = [];

        foreach (self::DECLARED as $module => $entry) {
            $literals = $entry['literals'];
            sort($literals);
            $declared[$module] = $literals;
        }

        ksort($declared);

        $this->assertSame(
            $declared,
            $found,
            'A vendored module declares an analytics-shaped route this census does not account for, '
            .'or an accounted-for one is gone. A module analytics route is in NO other census here: '
            .'route-census.php classifies only routes with no authentication (P1-SEC-68 is the '
            .'measured case of that axis missing seven routes), and the analytics censuses take '
            .'their subject set from app/Http/Controllers/ and the platform/ prefix. Add the route '
            .'to App\Support\ModuleRouteManifest::ADMINISTRATIVE with its rule, drive it, and '
            .'declare it here.'
        );
    }

    public function test_each_declared_module_analytics_route_carries_its_host_side_rule(): void
    {
        // NON-EMPTY ON BOTH SIDES. With the map emptied this loop asserts nothing, and PHPUnit
        // reports the case as RISKY rather than failed — measured, and it is the "two empty arrays"
        // shape CLAUDE.md names, wearing a different colour. The set comparison above is what fails
        // in that case; this makes this one fail too.
        $this->assertNotEmpty(self::DECLARED, 'premise: an emptied map would make this case vacuous.');

        foreach (self::DECLARED as $module => $entry) {
            $this->assertArrayHasKey(
                $entry['manifest_key'],
                ModuleRouteManifest::ADMINISTRATIVE,
                $module.': the route is no longer in the host-side manifest. packages/workdo/ is '
                .'vendored, so the manifest IS the control — the module cannot be fixed in place.'
            );

            $this->assertSame(
                $entry['rule'],
                ModuleRouteManifest::ADMINISTRATIVE[$entry['manifest_key']],
                $module.': the manifest rule changed. `auth` alone would admit ANY signed-in user to '
                .'another tenant\'s campaign analytics; the id comes from the route.'
            );
        }
    }

    /**
     * DECLARED IS NOT DRIVEN. A manifest entry is a declaration, and `GAP-307` is this project's
     * measured case of a check that was never reached being invisible to the tests that photograph
     * it. Keyed on the URI rather than on a line or a method, so an insertion cannot rot it.
     */
    public function test_each_declared_module_analytics_route_is_driven_over_http_somewhere(): void
    {
        // NON-EMPTY ON BOTH SIDES. With the map emptied this loop asserts nothing, and PHPUnit
        // reports the case as RISKY rather than failed — measured, and it is the "two empty arrays"
        // shape CLAUDE.md names, wearing a different colour. The set comparison above is what fails
        // in that case; this makes this one fail too.
        $this->assertNotEmpty(self::DECLARED, 'premise: an emptied map would make this case vacuous.');

        foreach (self::DECLARED as $module => $entry) {
            $uri = explode(' ', $entry['manifest_key'], 2)[1];
            $uri = preg_replace('/\{[^}]+\}$/', '', $uri);

            $source = (string) file_get_contents(base_path($entry['driven_by']));

            $this->assertStringContainsString(
                (string) $uri,
                $source,
                $module.': nothing drives this route over HTTP any more. The gate is declared in a '
                .'manifest and asserted by a census; neither of those reaches the handler.'
            );
        }
    }
}
