<?php

namespace Tests\Feature\Security;

use App\Support\ModuleRouteManifest;
use PHPUnit\Framework\TestCase;

/**
 * P1-SEC-04 -- THE ROUTE-CENSUS GATE.
 * ===================================
 *
 * The suite is structurally blind to module routes (no WorkDo module loads in a test run unless a test inserts an add_on_managers row), and a
 * module's route file can put a merchant screen in the same `Route::middleware(['web'])` group as a shopper endpoint. This gate re-runs the
 * census in its OWN PROCESS -- tests/Support/Security/bin/route-census.php boots a throwaway application on sqlite :memory:, loads all 70
 * modules through the production loader and prints the resolved route table -- and judges it against App\Support\ModuleRouteManifest:
 *
 *   - every module route with NO authentication middleware must be classified: administrative (ModuleAdministrativeRouteGuard will refuse an
 *     anonymous caller) or anonymous by design. An unclassified one fails the build;
 *   - a classification must still point at a real module route (a stale key would silently pre-classify a future route that reuses it);
 *   - a key cannot be in both tables;
 *   - NON-VACUITY: the census must have loaded the modules and found the routes (floors below), so an empty or truncated table cannot "pass".
 *
 * It extends the plain PHPUnit TestCase on purpose: it needs no application and must not touch the process-global state the others share.
 */
class RouteCensusGateTest extends TestCase
{
    private const MODULE_FLOOR = 70;
    private const ROUTE_FLOOR = 2500;
    private const MODULE_ROUTE_FLOOR = 1400;
    private const ANONYMOUS_MODULE_ROUTE_FLOOR = 400;

    private const RULES = ['auth', 'operator', 'owner:campaign', 'owner:campaign-route', 'owner:helpdesk-ticket', 'owner:helpdesk-ticket-link', 'owner:helpdesk-ticket-row', 'owner:email-template', 'owner:duo-setting', 'settings:store', 'settings:global'];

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

    /** @return array<string,array> `METHOD uri` => row, for module routes */
    private function moduleRoutes(array $census): array
    {
        $routes = [];

        foreach ($census['routes'] as $row) {
            if ($row['module'] !== null) {
                $routes[$row['method'] . ' ' . $row['uri']][] = $row;
            }
        }

        return $routes;
    }

    /**
     * The rows the gate rejects: module routes with no authentication middleware that no table classifies. Pure, so the gate's own bite can be
     * shown on a synthetic table (below) as well as on the real one.
     */
    public static function unclassified(array $rows, array $administrative, array $byDesign): array
    {
        $bad = [];

        foreach ($rows as $row) {
            if ($row['module'] === null || $row['authenticated']) {
                continue;
            }

            $key = $row['method'] . ' ' . $row['uri'];

            if (! isset($administrative[$key]) && ! isset($byDesign[$key])) {
                $bad[$key] = $row['module'];
            }
        }

        ksort($bad);

        return $bad;
    }

    public function test_the_census_really_loaded_every_module_and_found_the_routes(): void
    {
        $census = $this->census();

        $this->assertSame([], $census['load_failures'], 'A module failed to load; the gate would be judging a partial table.');
        $this->assertGreaterThanOrEqual(self::MODULE_FLOOR, $census['modules']);
        $this->assertGreaterThanOrEqual(self::ROUTE_FLOOR, count($census['routes']));
        $this->assertGreaterThanOrEqual(self::MODULE_ROUTE_FLOOR, count(array_filter($census['routes'], fn ($r) => $r['module'] !== null)));

        $anonymous = array_filter($census['routes'], fn ($r) => $r['module'] !== null && ! $r['authenticated']);
        $this->assertGreaterThanOrEqual(self::ANONYMOUS_MODULE_ROUTE_FLOOR, count($anonymous), 'The census found suspiciously few unauthenticated module routes.');
    }

    public function test_every_unauthenticated_module_route_is_classified(): void
    {
        $bad = self::unclassified($this->census()['routes'], ModuleRouteManifest::ADMINISTRATIVE, ModuleRouteManifest::ANONYMOUS_BY_DESIGN);

        $this->assertSame([], $bad, "Module routes with no authentication middleware that App\\Support\\ModuleRouteManifest does not classify (add each to ADMINISTRATIVE, "
            . "where ModuleAdministrativeRouteGuard will require a signed-in user, or to ANONYMOUS_BY_DESIGN with the reason):\n" . implode("\n", array_map(fn ($k, $m) => "  [{$m}] {$k}", array_keys($bad), $bad)));
    }

    /**
     * P1-SEC-64b. EVERY MODULE ROUTE THAT READS OR WRITES AN E-MAIL TEMPLATE IS OWNER-GUARDED.
     *
     * The first gate above judges only routes with NO authentication middleware, so a template writer behind `auth` was never looked at: the independent
     * review of P1-SEC-64 found LotteryPrizes' `PUT lottery_email_lang/{id}` rewriting ANY template (the write-up said seven module copies were guarded;
     * the manifest named six). This judges ALL module routes -- authenticated or not -- whose URI or handler names an e-mail template, and requires the
     * `owner:email-template` rule, except the two below, each with its reason. Pure, so its bite can be shown on a synthetic table.
     *
     * @return array<string,string> `METHOD uri` => module
     */
    public static function unguardedEmailTemplateRoutes(array $rows, array $administrative, array $exceptions): array
    {
        $bad = [];

        foreach ($rows as $row) {
            if ($row['module'] === null || ! preg_match(self::EMAIL_TEMPLATE_ROUTE, $row['uri'] . ' ' . (string) $row['action'])) {
                continue;
            }

            $key = $row['method'] . ' ' . $row['uri'];

            if (isset($exceptions[$key])) {
                continue;
            }

            if (($administrative[$key] ?? null) !== 'owner:email-template') {
                $bad[$key] = $row['module'];
            }
        }

        ksort($bad);

        return $bad;
    }

    private const EMAIL_TEMPLATE_ROUTE = '/email_?(template|lang)|EmailLang|EmailSettings|EmailTemplate|email-template/i';

    /** Routes the pattern matches that are NOT template-row readers or writers, each with the reason. */
    private const EMAIL_TEMPLATE_EXCEPTIONS = [
        'POST couponemail-settings' => 'a settings writer behind settings:global (StoreSettingsAccess); it stores a setting, not an email_templates row',
        'GET lottery_email_template_lang/{lang?}' => "lists only the caller's own rows (created_by = Auth id) behind the 'Manage Lottery Mail Setting' permission",
    ];

    public function test_every_module_route_that_touches_an_email_template_is_owner_guarded(): void
    {
        $rows = $this->census()['routes'];
        $matched = array_filter($rows, fn ($r) => $r['module'] !== null && preg_match(self::EMAIL_TEMPLATE_ROUTE, $r['uri'] . ' ' . (string) $r['action']));

        // NON-VACUITY: 17 routes matched when this was written; a pattern that stops matching must not turn the gate into a pass
        $this->assertGreaterThanOrEqual(14, count($matched), 'The e-mail-template pattern matched suspiciously few module routes.');

        $bad = self::unguardedEmailTemplateRoutes($rows, ModuleRouteManifest::ADMINISTRATIVE, self::EMAIL_TEMPLATE_EXCEPTIONS);

        $this->assertSame([], $bad, "Module routes that read or write an e-mail template and are not classified 'owner:email-template' in App\\Support\\ModuleRouteManifest:\n"
            . implode("\n", array_map(fn ($k, $m) => "  [{$m}] {$k}", array_keys($bad), $bad)));
    }

    public function test_the_email_template_gate_fails_on_an_unguarded_template_writer(): void
    {
        $row = fn (string $method, string $uri, string $action) => ['method' => $method, 'uri' => $uri, 'action' => $action, 'module' => 'Fake', 'name' => null, 'authenticated' => true, 'middleware' => ['auth']];

        $rows = [
            $row('PUT', 'fake/update-mail/{id}', 'Workdo\\Fake\\Controller@updateFakeEmailSettings'),    // matched by the handler name, behind auth
            $row('GET', 'fake/email_template_lang/{id}', 'Workdo\\Fake\\Controller@show'),               // matched by the uri
            $row('GET', 'fake/unrelated', 'Workdo\\Fake\\Controller@index'),                             // not an e-mail template route
        ];

        $this->assertSame(
            ['GET fake/email_template_lang/{id}' => 'Fake', 'PUT fake/update-mail/{id}' => 'Fake'],
            self::unguardedEmailTemplateRoutes($rows, [], []),
            'The gate did not name an authenticated, unguarded template writer.'
        );

        $this->assertSame([], self::unguardedEmailTemplateRoutes($rows, [
            'PUT fake/update-mail/{id}' => 'owner:email-template',
            'GET fake/email_template_lang/{id}' => 'owner:email-template',
        ], []), 'A guarded route was reported.');

        $this->assertSame(['PUT fake/update-mail/{id}' => 'Fake'], self::unguardedEmailTemplateRoutes($rows, ['GET fake/email_template_lang/{id}' => 'owner:email-template'], []), 'No entry must not satisfy the gate.');
        // a route that IS in the table under a weaker rule is still unguarded for this purpose: `auth` admits every signed-in user, which is the defect
        $this->assertSame(
            ['GET fake/email_template_lang/{id}' => 'Fake', 'PUT fake/update-mail/{id}' => 'Fake'],
            self::unguardedEmailTemplateRoutes($rows, ['PUT fake/update-mail/{id}' => 'auth', 'GET fake/email_template_lang/{id}' => 'settings:global'], []),
            'A different rule must not satisfy the gate.'
        );
        $this->assertSame(['GET fake/email_template_lang/{id}' => 'Fake'], self::unguardedEmailTemplateRoutes($rows, [], ['PUT fake/update-mail/{id}' => 'excepted']), 'An exception must exempt exactly its own key.');
    }

    public function test_the_gate_fails_on_a_deliberately_unclassified_administrative_route(): void
    {
        $rows = $this->census()['routes'];
        $rows[] = ['method' => 'POST', 'uri' => 'p1-sec-04/deliberately-ungated-admin-screen', 'action' => 'Workdo\\Fake\\Controller@store', 'module' => 'Fake', 'name' => null, 'authenticated' => false, 'middleware' => ['web']];

        $bad = self::unclassified($rows, ModuleRouteManifest::ADMINISTRATIVE, ModuleRouteManifest::ANONYMOUS_BY_DESIGN);

        $this->assertSame(['POST p1-sec-04/deliberately-ungated-admin-screen' => 'Fake'], $bad);
    }

    public function test_an_authenticated_route_needs_no_classification(): void
    {
        $rows = [['method' => 'POST', 'uri' => 'x', 'action' => 'a', 'module' => 'Fake', 'name' => null, 'authenticated' => true, 'middleware' => ['auth']]];

        $this->assertSame([], self::unclassified($rows, [], []));
    }

    public function test_no_key_is_in_both_tables_and_every_rule_is_known(): void
    {
        $this->assertSame([], array_keys(array_intersect_key(ModuleRouteManifest::ADMINISTRATIVE, ModuleRouteManifest::ANONYMOUS_BY_DESIGN)));

        foreach (ModuleRouteManifest::ADMINISTRATIVE as $key => $rule) {
            $known = in_array($rule, self::RULES, true)
                || preg_match('/^store-row:[a-z_]+:\w+$/', $rule) === 1
                || preg_match('/^tenant-store:\w+$/', $rule) === 1
                // `tenant-store-slug:<request key>`: the store is named by its SLUG in a request key rather
                // than by its id. A SEPARATE pattern and not a widening of the one above, so that a rule
                // spelled `tenant-store-slugx:` is still unknown and still fails closed here.
                || preg_match('/^tenant-store-slug:\w+$/', $rule) === 1
                // `tenant-row:<table>:<param>` (`P1-SEC-76`): the row is named by a ROUTE parameter and its
                // tenant marker is `created_by`, not `store_id` -- the two Helpdesk SETUP tables have no
                // `store_id` column at all, so `store-row:` pointed at them would read a column that is not
                // there and refuse every caller but the operator. A THIRD pattern and not a widening of either
                // above, for the reason the comment above gives: a rule spelled `tenant-rowx:` must still be
                // unknown and must still fail closed here.
                || preg_match('/^tenant-row:[a-z_]+:\w+$/', $rule) === 1;

            $this->assertTrue($known, "{$key} has an unknown rule '{$rule}': the guard would fail it closed for everyone but the operator.");
        }
    }

    public function test_every_by_design_category_is_known_and_a_guarded_one_names_a_guard_the_route_really_carries(): void
    {
        $byKey = [];

        foreach ($this->census()['routes'] as $row) {
            if ($row['module'] !== null) {
                $byKey[$row['method'] . ' ' . $row['uri']] = $row;
            }
        }

        foreach (ModuleRouteManifest::ANONYMOUS_BY_DESIGN as $key => $category) {
            $this->assertTrue(
                in_array($category, ['storefront', 'payment-callback', 'oauth', 'webhook'], true)
                    || preg_match('/^(own-credential|guarded|owner-exemption|inert):[A-Za-z0-9_.-]+$/', $category) === 1,
                "{$key} has an unknown category '{$category}'."
            );

            if (str_starts_with($category, 'guarded:')) {
                $class = 'App\\Http\\Middleware\\' . substr($category, strlen('guarded:'));

                $this->assertTrue(class_exists($class), "{$key}: {$class} does not exist.");
                $this->assertContains($class, $byKey[$key]['middleware'] ?? [], "{$key} is classified as owned by {$class} but the resolved route does not carry it.");
                $this->assertTrue(self::guardActsOn($class, $byKey[$key]), "{$key} is classified as owned by {$class}, which is on the route's group but has no rule for THIS route.");
            }
        }
    }

    /** Does the guard have a rule for this route? Each guard keys on something different; this reads the key from the guard itself. */
    private static function guardActsOn(string $class, array $row): bool
    {
        $const = fn (string $name) => (new \ReflectionClassConstant($class, $name))->getValue();

        return match ($class) {
            \App\Http\Middleware\OrderDocumentAccessGuard::class => array_key_exists($row['uri'], $const('TARGETS')),
            \App\Http\Middleware\Duo2FALoginGuard::class => str_ends_with((string) $row['action'], $const('ACTION_SUFFIX')),
            \App\Http\Middleware\ModuleStorefrontInputGuard::class => in_array($row['name'], $const('ROUTE_NAMES'), true),
            \App\Http\Middleware\CampaignIntentOwnershipGuard::class => in_array($row['uri'], $const('TARGETS'), true),
            default => false,
        };
    }

    public function test_every_classification_still_names_a_real_module_route(): void
    {
        $routes = $this->moduleRoutes($this->census());
        $stale = [];

        foreach (array_keys(ModuleRouteManifest::ADMINISTRATIVE + ModuleRouteManifest::ANONYMOUS_BY_DESIGN) as $key) {
            if (! isset($routes[$key])) {
                $stale[] = $key;
            }
        }

        $this->assertSame([], $stale, 'Classified keys that are no longer module routes (remove them; a stale key pre-classifies a future route that reuses it).');
    }

    public function test_an_administrative_key_is_never_actually_public_by_its_own_module(): void
    {
        // a route the manifest calls administrative must not be one the module authenticated itself with something the census misses --
        // if it IS authenticated the entry is redundant but harmless; what must not happen is an administrative key on a route whose action
        // is one of the shopper-facing {storeSlug} endpoints.
        foreach (array_keys(ModuleRouteManifest::ADMINISTRATIVE) as $key) {
            $uri = explode(' ', $key, 2)[1];

            $this->assertStringStartsNotWith('{storeSlug', $uri, "{$key}: a slug-prefixed storefront route cannot require a merchant session.");
        }
    }

    /**
     * The guard is registered on the `web` group, so it only fires on a route that is IN that group. A module can declare a route in a group
     * without it (CartQuantityControl's `'middleware' => 'web,PlanModuleCheck:...'` is one string; ProductsPDF's product_pdf has none at all).
     * For every ADMINISTRATIVE key, the resolved route must really carry the guard - otherwise the classification is a promise nothing keeps.
     */
    public function test_the_guard_is_really_on_every_route_it_is_supposed_to_protect(): void
    {
        $guard = \App\Http\Middleware\ModuleAdministrativeRouteGuard::class;
        $byKey = [];

        foreach ($this->census()['routes'] as $row) {
            if ($row['module'] !== null) {
                $byKey[$row['method'] . ' ' . $row['uri']] = $row;
            }
        }

        $without = [];

        foreach (array_keys(ModuleRouteManifest::ADMINISTRATIVE) as $key) {
            if (! in_array($guard, $byKey[$key]['middleware'] ?? [], true)) {
                $without[] = $key;
            }
        }

        $this->assertSame([], $without, "These ADMINISTRATIVE routes do not carry ModuleAdministrativeRouteGuard (the module declared them outside the `web` group, or the guard is not registered), so their classification protects nothing:\n" . implode("\n", $without));
    }

    /**
     * GAP-268 -- THE MODULE HALF OF "EVERY ROUTE NAMES A CONTROLLER METHOD THAT EXISTS", WHICH NOTHING ASSERTED.
     * =========================================================================================================
     *
     * `tests/Unit/Routing/EveryRouteActionExistsTest` measured 73 controller actions a route names and no class defines -- every one an HTTP
     * 500 for any request that reaches it -- and ratcheted them in both directions. It can only see the HOST route table, and says so: the 69
     * dynamically-loaded WorkDo modules are in no test run's table, and loading them in-process pollutes the process-global Composer
     * ClassLoader for every later test. So 60 of these were in NO ratchet at all until this gate, including a money route (below).
     *
     * This gate judges the same question over the census's table, which HAS all 70 modules, from the `action_exists` field
     * `tests/Support/Security/bin/route-census.php` computes in its own process using that test's own predicate. There is one census of the
     * route table and one copy of the predicate, which is the point: CLAUDE.md section 3 records that a second copy of a census was wrong AND
     * passing.
     *
     * THE DECLARED SET IS SPLIT ON PURPOSE AND THE SPLIT IS ASSERTED. The eight actions the host table can see are declared ONCE, in
     * `EveryRouteActionExistsTest::KNOWN_BROKEN`, and read from there by reflection rather than copied here; the 60 only this process can see
     * are declared below. `test_the_two_declared_sets_are_disjoint` keeps them from drifting into two copies of one figure. A new entry in
     * either half fails, and an entry that stops being routed to a missing method fails until it is deleted -- so the set can shrink and
     * cannot quietly grow.
     *
     * EVERY ONE OF THE 60 IS VENDORED, in `packages/workdo/`, which must not be edited (CLAUDE.md; `guard-no-workdo-changes.sh` in CI). A host
     * declaration cannot withdraw them either, and that is MEASURED rather than argued, because the same argument was got wrong once for
     * `LandingPage`: these modules load from `loadDynamicAddons()` inside `app->booted()`, which runs AFTER `routes/web.php`, and
     * re-registering a method+URI overwrites the slot. Driven on `POST {storeSlug}/make-payment` -- a host closure registered at
     * routes/web.php time resolves there until the modules load, and afterwards the slot holds
     * `PartialPaymentsController@ManagePartialPayments` again with the host route's NAME gone from the table. `LandingPage` is the exception
     * only because `PackageServiceProvider::register()` loads it in `$staticAddons`, before `routes/web.php`; that is why the MyFatoorah
     * withdrawal worked and why this one cannot. The repair belongs upstream or in a recorded patch.
     *
     * THE ONE WITH MONEY BEHIND IT, AND WHY ITS 500 IS LOAD-BEARING. `POST {storeSlug}/make-payment` ->
     * `PartialPaymentsController@ManagePartialPayments` is a shopper-facing partial-payment submission, and
     * `App\Support\ModuleRouteManifest::ANONYMOUS_BY_DESIGN` classifies it `storefront` -- so NOTHING refuses an anonymous caller on it. The
     * missing method IS the only thing in front of that POST today. It is orphaned, not broken in use: `manage.partial.payments` is
     * referenced by its own declaration and nowhere else in the repository (the shipped deposit flow posts to `manage.deposit.value` ->
     * `ManageDeposit`, which exists), so no shopper reaches it and no payment is lost. This is GAP-319's shape on a money path: implementing
     * the method without a gate would open an anonymous write to a payment path, so the repair is a gate first and a handler second. The
     * assertion below is what makes that unmissable -- the day the method appears, this gate goes RED and asks the question.
     *
     * The other 59 all sit behind `ModuleAdministrativeRouteGuard` or route-level `auth`, measured from the census's own middleware field,
     * so none of those 500s is standing in for a missing gate.
     *
     * @var array<string,string> `Class@method` => the shape it is, which is the reason it is not a one-line deletion
     */
    private const KNOWN_MISSING_MODULE_ACTIONS = [
        'Workdo\\Campaigns\\app\\Http\\Controllers\\CampaignsController@destroy' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\Campaigns\\app\\Http\\Controllers\\CampaignsController@edit' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\Campaigns\\app\\Http\\Controllers\\CampaignsController@show' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\Campaigns\\app\\Http\\Controllers\\CampaignsController@update' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\Campaigns\\app\\Http\\Controllers\\settingmenuController@destroy' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\Campaigns\\app\\Http\\Controllers\\settingmenuController@edit' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\Campaigns\\app\\Http\\Controllers\\settingmenuController@show' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\Campaigns\\app\\Http\\Controllers\\settingmenuController@update' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\CouponEmail\\app\\Http\\Controllers\\CouponEmailController@create' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\CouponEmail\\app\\Http\\Controllers\\CouponEmailController@destroy' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\CouponEmail\\app\\Http\\Controllers\\CouponEmailController@edit' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\CouponEmail\\app\\Http\\Controllers\\CouponEmailController@index' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\CouponEmail\\app\\Http\\Controllers\\CouponEmailController@show' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\CouponEmail\\app\\Http\\Controllers\\CouponEmailController@store' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\CouponEmail\\app\\Http\\Controllers\\CouponEmailController@update' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\CouponList\\app\\Http\\Controllers\\CouponListController@destroy' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\CouponList\\app\\Http\\Controllers\\CouponListController@edit' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\CouponList\\app\\Http\\Controllers\\CouponListController@show' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\CouponList\\app\\Http\\Controllers\\CouponListController@store' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\CouponList\\app\\Http\\Controllers\\CouponListController@update' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\ImportExport\\app\\Http\\Controllers\\ProductImportExportController@fileImportModal' => 'orphan: hand-written, nothing references the route name',
        'Workdo\\Marketing\\app\\Http\\Controllers\\AppointmentController@edit' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\Marketing\\app\\Http\\Controllers\\AppointmentController@show' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\Marketing\\app\\Http\\Controllers\\AppointmentController@update' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\PartialPayments\\app\\Http\\Controllers\\PartialPaymentsController@ManagePartialPayments' => 'orphan: ANONYMOUS-BY-DESIGN MONEY ROUTE, see the note above',
        'Workdo\\ProductCompare\\app\\Http\\Controllers\\ProductCompareController@create' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\ProductCompare\\app\\Http\\Controllers\\ProductCompareController@destroy' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\ProductCompare\\app\\Http\\Controllers\\ProductCompareController@edit' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\ProductCompare\\app\\Http\\Controllers\\ProductCompareController@index' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\ProductCompare\\app\\Http\\Controllers\\ProductCompareController@show' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\ProductCompare\\app\\Http\\Controllers\\ProductCompareController@store' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\ProductCompare\\app\\Http\\Controllers\\ProductCompareController@update' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\ProductReview\\app\\Http\\Controllers\\ProductReviewController@show' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\ReviewReminder\\app\\Http\\Controllers\\ReviewReminderController@create' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\ReviewReminder\\app\\Http\\Controllers\\ReviewReminderController@store' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\ReviewReminder\\app\\Http\\Controllers\\ReviewReminderController@updateEmailTemplateStatus' => 'orphan: hand-written, nothing references the route name',
        'Workdo\\SMS\\app\\Http\\Controllers\\NotificationController@destroy' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\SMS\\app\\Http\\Controllers\\NotificationController@edit' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\SMS\\app\\Http\\Controllers\\NotificationController@update' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\SMS\\app\\Http\\Controllers\\SMSController@create' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\SMS\\app\\Http\\Controllers\\SMSController@destroy' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\SMS\\app\\Http\\Controllers\\SMSController@edit' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\SMS\\app\\Http\\Controllers\\SMSController@index' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\SMS\\app\\Http\\Controllers\\SMSController@show' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\SMS\\app\\Http\\Controllers\\SMSController@store' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\SMS\\app\\Http\\Controllers\\SMSController@update' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\SignInWithLinkedIn\\app\\Http\\Controllers\\SignInWithLinkedInController@create' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\SignInWithLinkedIn\\app\\Http\\Controllers\\SignInWithLinkedInController@destroy' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\SignInWithLinkedIn\\app\\Http\\Controllers\\SignInWithLinkedInController@edit' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\SignInWithLinkedIn\\app\\Http\\Controllers\\SignInWithLinkedInController@index' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\SignInWithLinkedIn\\app\\Http\\Controllers\\SignInWithLinkedInController@show' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\SignInWithLinkedIn\\app\\Http\\Controllers\\SignInWithLinkedInController@store' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\SignInWithLinkedIn\\app\\Http\\Controllers\\SignInWithLinkedInController@update' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\Wizzchat\\app\\Http\\Controllers\\WizzchatController@create' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\Wizzchat\\app\\Http\\Controllers\\WizzchatController@destroy' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\Wizzchat\\app\\Http\\Controllers\\WizzchatController@edit' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\Wizzchat\\app\\Http\\Controllers\\WizzchatController@index' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\Wizzchat\\app\\Http\\Controllers\\WizzchatController@show' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\Wizzchat\\app\\Http\\Controllers\\WizzchatController@store' => 'Route::resource slot the vendored controller never implemented',
        'Workdo\\Wizzchat\\app\\Http\\Controllers\\WizzchatController@update' => 'Route::resource slot the vendored controller never implemented',
    ];

    /**
     * NON-VACUITY FOR THE FIELD, not just for the table. Every floor above guards the ROWS; a census that stopped computing
     * `action_exists` would hand this gate all-null and an empty observed set, and only the "declared but fixed" direction would notice. The
     * field was a real bool on 3,122 of 3,206 rows when this was written (84 are closures or a class with its own `__call`).
     */
    private const ACTION_JUDGED_FLOOR = 2800;

    /**
     * The distinct `Class@method` of every census row whose controller method does not exist. Pure, so the gate's bite can be shown on a
     * synthetic table as well as on the real one.
     *
     * @return list<string>
     */
    public static function missingActions(array $rows): array
    {
        $missing = [];

        foreach ($rows as $row) {
            if (array_key_exists('action_exists', $row) && $row['action_exists'] === false) {
                $missing[(string) $row['action']] = true;
            }
        }

        $out = array_keys($missing);
        sort($out);

        return $out;
    }

    /** @return list<string> the eight the host ratchet owns, read FROM it rather than copied, so there is one copy of that figure */
    private static function hostOwnedMissingActions(): array
    {
        return (array) (new \ReflectionClassConstant(\Tests\Unit\Routing\EveryRouteActionExistsTest::class, 'KNOWN_BROKEN'))->getValue();
    }

    public function test_the_census_really_judged_whether_each_action_exists(): void
    {
        $rows = $this->census()['routes'];
        $judged = array_filter($rows, fn ($r) => array_key_exists('action_exists', $r) && $r['action_exists'] !== null);

        $this->assertGreaterThanOrEqual(self::ACTION_JUDGED_FLOOR, count($judged), 'The census judged suspiciously few actions. If `action_exists` is absent or null everywhere then the observed '
            . 'set is empty and the gate below passes against nothing -- which is exactly how the first version of EveryRouteActionExistsTest examined 0 of 1,500 routes and stayed green.');
    }

    public function test_the_set_of_route_actions_that_do_not_exist_is_the_measured_one(): void
    {
        $observed = self::missingActions($this->census()['routes']);

        $declared = array_merge(array_keys(self::KNOWN_MISSING_MODULE_ACTIONS), self::hostOwnedMissingActions());
        sort($declared);

        $new = array_values(array_diff($observed, $declared));
        $fixed = array_values(array_diff($declared, $observed));

        $this->assertSame([], $new, sprintf("%d route action(s) point at a controller method that does not exist and are in NEITHER declared set, so any request reaching them is an HTTP 500:\n  %s\n\n"
            . 'Route caching does NOT catch this -- Laravel resolves the method lazily at dispatch, so only a missing CLASS fails at cache time. Do not add it to a declared set to get green: '
            . 'those lists are the measured backlog, not a place to put new breakage. A vendored one goes to the integrator with its reason; a first-party one is implemented, or its route is withdrawn.',
            count($new), implode("\n  ", $new)));

        $this->assertSame([], $fixed, sprintf("%d declared action(s) now EXIST. Delete each from KNOWN_MISSING_MODULE_ACTIONS here, or from EveryRouteActionExistsTest::KNOWN_BROKEN:\n  %s\n\n"
            . 'READ THE ENTRY BEFORE DELETING IT. `PartialPaymentsController@ManagePartialPayments` is classified ANONYMOUS_BY_DESIGN, so its missing method is the only thing in front of an '
            . 'anonymous POST on a payment path: if that is the one that appeared here, the question is what gate the new handler carries, not whether to delete a line. '
            . 'The set is asserted in both directions on purpose -- a baseline that only ever grows stops being a measurement, and a fixed entry left in it hides the next regression at that route.',
            count($fixed), implode("\n  ", $fixed)));
    }

    public function test_the_two_declared_sets_are_disjoint(): void
    {
        $both = array_intersect(array_keys(self::KNOWN_MISSING_MODULE_ACTIONS), self::hostOwnedMissingActions());

        $this->assertSame([], array_values($both), 'An action is declared BOTH here and in EveryRouteActionExistsTest::KNOWN_BROKEN. That is two copies of one figure, and they drift independently: '
            . 'the host-visible ones belong to that test and are read from it, and only the ones it cannot see belong here.');

        $this->assertNotSame([], self::hostOwnedMissingActions(), 'PREMISE: the host ratchet declared nothing, so the union above is only half the set and the reflection read has silently failed.');
    }

    public function test_the_missing_action_gate_bites_in_both_directions(): void
    {
        $row = fn (string $action, ?bool $exists) => ['method' => 'GET', 'uri' => 'x/' . $action, 'action' => $action, 'module' => 'Fake', 'name' => null, 'authenticated' => true, 'middleware' => ['auth'], 'action_exists' => $exists];

        $this->assertSame(['Workdo\\Fake\\Controller@gone'], self::missingActions([
            $row('Workdo\\Fake\\Controller@gone', false),
            $row('Workdo\\Fake\\Controller@here', true),
            $row('Closure', null),
        ]), 'The helper did not name the one action whose method does not exist.');

        // a row with no `action_exists` key at all must not read as missing -- that is the vacuity the floor above guards
        $this->assertSame([], self::missingActions([['method' => 'GET', 'uri' => 'x', 'action' => 'Workdo\\Fake\\Controller@gone', 'module' => 'Fake', 'name' => null, 'authenticated' => true, 'middleware' => []]]));

        // and the both-ways arithmetic the gate above performs, on a declared set of one
        $declared = ['Workdo\\Fake\\Controller@gone'];
        $this->assertSame(['Workdo\\Fake\\Controller@newly_broken'], array_values(array_diff(['Workdo\\Fake\\Controller@gone', 'Workdo\\Fake\\Controller@newly_broken'], $declared)), 'A NEW missing action must be reported.');
        $this->assertSame($declared, array_values(array_diff($declared, [])), 'A declared action that now EXISTS must be reported.');
    }
}
