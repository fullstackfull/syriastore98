<?php

namespace Tests\Feature\Security;

use App\Support\ModuleRouteManifest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * GAP-391 — EVERY ROUTE OF THE LANDING-PAGE MODULE IS CLASSIFIED, KEYED ON THE HANDLER.
 * =================================================================================================
 *
 * `LandingPageWriteRoutesAreOperatorOnlyTest` drives a SAMPLE: one writer per controller, with the
 * row each writes. A sample is not a completeness claim, and CLAUDE.md records four separate
 * occasions here where one was mistaken for one — each time because the scan was keyed on a
 * SPELLING (uri words, `Route::post` lines, a uri prefix, the methods somebody happened to read)
 * rather than on the handler. The skill's rule is `$route->getActionName()`, so that is the key
 * here: every route in the resolved table whose action is one of this module's controllers must
 * carry the `operator` rule, whatever its uri looks like and however it was declared.
 *
 * That matters concretely for this module. Its route file mixes `Route::resource` (eight verbs
 * each, including `OPTIONS` through `Route::any`), bare `Route::post`, and two resources declared on
 * one controller; `footer` is declared as a resource AND as four separate paths; `marketplace` has
 * seventy-seven route-and-verb rows behind `Route::any`. No line-based or prefix-based census
 * reaches that set, and the 275 rows below are what the ROUTER really answers.
 *
 * THREE EXCEPTIONS, EACH WITH ITS REASON, and each one required to be classified anonymous-by-design
 * rather than merely absent — an exception that pointed at nothing would be a hole with a comment.
 *
 * NON-VACUITY. The census must still find the module and its routes, or an empty table would make
 * the gate green by finding nothing to complain about. The judging function is pure, so the gate's
 * own bite is shown on a synthetic table as well as on the real one, in both directions.
 *
 * It extends the plain PHPUnit TestCase for the same reason `RouteCensusGateTest` does: it needs no
 * application and must not touch the process-global state the other Feature tests share.
 * `tests/Support/Security/bin/route-census.php` boots its own throwaway application on sqlite
 * `:memory:`, loads all 70 modules through the production loader, and prints the resolved table.
 */
final class LandingPageModuleRoutesAreClassifiedTest extends TestCase
{
    /** The handler namespace this gate is about. Keyed on the ACTION, never on the uri. */
    private const CONTROLLERS = 'Workdo\\LandingPage\\Http\\Controllers\\';

    /** 275 route-and-verb rows were measured on 2026-11-30; a floor, not an exact count. */
    private const ROUTE_FLOOR = 265;

    /**
     * Routes handled by this module's controllers that must NOT require an operator session.
     *
     * @var array<string, string> `METHOD uri` => why
     */
    private const EXCEPTIONS = [
        'GET landing-pages/{slug}' => 'the PUBLIC custom page. `CustomPageController::customPage()` is declared OUTSIDE the module\'s auth group and serves a visitor; classified `storefront`.',
        'POST join_us/store' => 'the PUBLIC newsletter form (`JoinUsController::joinUsUserStore()`, three segments -- NOT the resource\'s two-segment `POST join_us`, which is `operator`); classified `storefront`.',
        'GET 2fa-verify' => 'NOT declared by this module at all. `packages/workdo/GoogleAuthentication/src/routes/web.php` imports `Workdo\\LandingPage\\...\\HomeController` and points its 2FA screen at `index()`, so the census attributes it here by the action FQN. It carries the `2fa` middleware and belongs to that module\'s flow; reclassifying it would change a route this finding is not about. (Its handler requires `super admin`, so a merchant reaching that screen is refused by the module -- a separate module defect, reported and not fixed here.)',
    ];

    private static ?array $census = null;

    private function census(): array
    {
        if (self::$census === null) {
            $root = dirname(__DIR__, 3);
            $out = [];
            $code = 0;
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tests/Support/Security/bin/route-census.php') . ' 2>&1', $out, $code);
            $json = json_decode(implode("\n", $out), true);

            $this->assertSame(0, $code, 'route-census.php failed: ' . substr(implode("\n", $out), 0, 600));
            $this->assertIsArray($json, 'route-census.php did not print JSON: ' . substr(implode("\n", $out), 0, 300));

            self::$census = $json;
        }

        return self::$census;
    }

    /**
     * The rows this gate rejects: a route of these controllers that is neither ruled `operator` nor
     * excepted. Pure, so it can be driven on a synthetic table.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, string>  $administrative
     * @param  array<string, string>  $exceptions
     * @return array<string, string> `METHOD uri` => the rule it actually carries, or '(none)'
     */
    public static function unruled(array $rows, array $administrative, array $exceptions): array
    {
        $bad = [];

        foreach ($rows as $row) {
            if (! str_starts_with((string) $row['action'], self::CONTROLLERS)) {
                continue;
            }

            $key = $row['method'] . ' ' . $row['uri'];

            if (isset($exceptions[$key])) {
                continue;
            }

            if (($administrative[$key] ?? null) !== 'operator') {
                $bad[$key] = $administrative[$key] ?? '(none)';
            }
        }

        ksort($bad);

        return $bad;
    }

    #[Test]
    public function test_the_premise_that_the_census_found_this_module_and_its_routes(): void
    {
        $census = $this->census();

        $this->assertSame([], $census['load_failures'], 'A module failed to load; the gate would be judging a partial table.');

        $mine = array_filter($census['routes'], fn ($r) => str_starts_with((string) $r['action'], self::CONTROLLERS));

        $this->assertGreaterThanOrEqual(self::ROUTE_FLOOR, count($mine),
            'The census found suspiciously few LandingPage routes (' . count($mine) . '). A truncated '
            . 'table would make the gate below pass by having nothing to judge.');
    }

    #[Test]
    public function test_every_landing_page_route_requires_an_operator_session(): void
    {
        $bad = self::unruled($this->census()['routes'], ModuleRouteManifest::ADMINISTRATIVE, self::EXCEPTIONS);

        $this->assertSame([], $bad, "These routes are handled by `Workdo\\LandingPage` controllers and do NOT carry the `operator` rule in "
            . "App\\Support\\ModuleRouteManifest::ADMINISTRATIVE.\n\nEvery table this module writes is global (`landing_page_settings`, "
            . "`marketplace_page_settings`, `join_us`, `owner_menu*`: not one has a `store_id`), every one of its `index()` methods already "
            . "requires the operator or a permission seeded onto the `super admin` role alone, and none of its other methods carries any "
            . "authorization at all. So add `=> 'operator'`, or add an entry to this file's EXCEPTIONS with the reason it is public:\n"
            . implode("\n", array_map(fn ($k, $rule) => "  {$k}  (currently: {$rule})", array_keys($bad), $bad)));
    }

    /**
     * An exception must point at a route that IS classified anonymous by design. Without this, the
     * list could quietly become "routes we decided not to think about".
     */
    #[Test]
    public function test_every_exception_is_really_classified_anonymous_by_design(): void
    {
        foreach (self::EXCEPTIONS as $key => $why) {
            $this->assertArrayHasKey($key, ModuleRouteManifest::ANONYMOUS_BY_DESIGN,
                "{$key} is excepted from the operator rule here but is in no table at all. Reason given: {$why}");

            $this->assertNotEmpty(trim($why), "{$key} has an empty reason.");
        }
    }

    /** Every exception must still name a real route, for the reason the manifest's own stale-key gate exists. */
    #[Test]
    public function test_every_exception_still_names_a_real_route_of_this_module(): void
    {
        $keys = [];

        foreach ($this->census()['routes'] as $row) {
            if (str_starts_with((string) $row['action'], self::CONTROLLERS)) {
                $keys[$row['method'] . ' ' . $row['uri']] = true;
            }
        }

        foreach (array_keys(self::EXCEPTIONS) as $key) {
            $this->assertArrayHasKey($key, $keys, "{$key} is excepted but is no longer a route of this module's controllers.");
        }
    }

    #[Test]
    public function test_the_gate_names_an_unruled_route_and_accepts_a_ruled_one(): void
    {
        $row = fn (string $method, string $uri, string $action) => [
            'method' => $method, 'uri' => $uri, 'action' => $action, 'module' => 'LandingPage',
            'name' => null, 'authenticated' => true, 'middleware' => ['auth'],
        ];

        $rows = [
            $row('POST', 'fake-writer', self::CONTROLLERS . 'FakeController@store'),
            $row('GET', 'fake-public', self::CONTROLLERS . 'FakeController@publicPage'),
            $row('POST', 'other-module', 'Workdo\\Other\\Http\\Controllers\\Thing@store'),
        ];

        $this->assertSame(
            ['GET fake-public' => '(none)', 'POST fake-writer' => '(none)'],
            self::unruled($rows, [], []),
            'The gate did not name an unruled route of this module -- or it named another module\'s.'
        );

        $this->assertSame([], self::unruled($rows, [
            'POST fake-writer' => 'operator',
            'GET fake-public' => 'operator',
        ], []), 'A fully ruled table was reported.');

        // `auth` is not enough, and that is the whole finding: registration is open, so every
        // signed-in user passes it.
        $this->assertSame(['POST fake-writer' => 'auth'], self::unruled($rows, [
            'POST fake-writer' => 'auth',
            'GET fake-public' => 'operator',
        ], []), 'A weaker rule satisfied the gate.');

        $this->assertSame(['POST fake-writer' => '(none)'], self::unruled($rows, [], ['GET fake-public' => 'public by design']),
            'An exception did not exempt exactly its own key.');
    }
}
