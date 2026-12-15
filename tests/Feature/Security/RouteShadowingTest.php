<?php

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * ROUTE SHADOWING -- the defect class where a later declaration sharing a method and a
 * URI silently replaces an earlier one.
 *
 * Illuminate\Routing\RouteCollection::addToCollections keys $routes[$method] by
 * domain+URI, and refreshNameLookups() rebuilds the name table from that index, so two
 * declarations of one method+URI leave ONE route in the matcher with NO error, NO warning
 * and NO startup failure. php -l cannot see it, a name-based grep cannot see it, and
 * reading either declaration in isolation cannot see it.
 *
 * It has produced four distinct defects in this codebase:
 *   - `order-view/{id}` was declared inside the administrative `auth` group AND in a
 *     public block; the UNAUTHENTICATED copy survived
 *     (UnauthenticatedRouteBoundaryTest::test_order_view_is_registered_exactly_once_and_is_the_authenticated_copy).
 *   - `profile.edit` was lost, so every successful merchant profile save wrote the record
 *     and then 500ed (NEW-ROUTE-SHADOW-01).
 *   - `contact.us` was lost latently (NEW-ROUTE-SHADOW-02).
 *   - and the one found this phase: an inline closure in routes/web.php took the POST slot
 *     of `api/delivery-syria/orders/update-status` away from
 *     Api\DeliverySyriaOrderController, disabling a per-store webhook credential check and
 *     leaving an anonymous GET that pushed a caller-chosen status to Zid using the
 *     merchant's own decrypted credentials (NEW-DS-ROUTE-SHADOW-01).
 *
 * So this suite does two things. It pins the three repairs, each with the positive
 * direction as well as the denial. And it adds a PROPERTY test that detects the class
 * itself against the booted router, which is the only place the collision is visible.
 */
class RouteShadowingTest extends TestCase
{
    /**
     * Shadowed method+URI pairs that are known, inspected and accepted, each with the
     * evidence for why it is not a defect. Anything NOT in here fails the property test.
     *
     * Format: "METHOD uri" => reason.
     */
    private const ACCEPTED_SHADOWS = [
        // ESewaPaymentController::failure() is unreachable: routes/web.php:662 declares
        // POST /plan-pay-with-esewa for it and :663 re-declares the same URI with
        // Route::any for success(), which wins every verb.
        //
        // NOT A DEFECT IN ITS OWN RIGHT, and deliberately left alone rather than
        // "tidied": success() branches on $request->status (:65) and already answers a
        // failed payment with `redirect()->route('plan.index')->with('error', 'Your
        // Payment has failed!')` (:122-124), which is what failure() (:129-131) does. The
        // two URLs the controller hands the gateway differ only in the query string --
        // route('plan.esewa.payment.success', [... 'status' => 'success']) at :46 and
        // route('plan.esewa.payment.failure', ['status' => 'faild']) at :47 -- and both
        // resolve to /plan-pay-with-esewa, so the shadow changes no outcome. Giving
        // failure() its own URI would change the callback URL this installation hands
        // eSewa, which is a payment-integration change and not a route repair.
        //
        // A SEPARATE AND REAL FINDING WAS FOUND HERE AND IS REPORTED, NOT FIXED:
        // success() trusts $request->status, $request->amount and $request->plan_id with
        // no verification against eSewa and no signature, and the route sits in the plain
        // ['auth','xss','setlocate','verified'] group, so an authenticated merchant can
        // reach $user->assignPlan() (:118) by replaying the success URL that appears in
        // the page source. The repair is inside ESewaPaymentController, which this agent
        // does not own; recorded as a cross-agent dependency.
        'POST plan-pay-with-esewa' => 'ESewaPaymentController@failure, benign -- see comment',
    ];

    /**
     * THE PROPERTY TEST. Walks the booted router and reports every declaration that lost
     * its method+URI slot to a later one.
     *
     * $allRoutes keeps one entry per route keyed by its LAST method plus the URI, while
     * $routes[$method] keeps the winner per verb, so a route that is in the iteration but
     * is not the winner for one of its own verbs is a shadowed declaration.
     *
     * WHAT THIS SEES AND WHAT IT CANNOT, stated so the test is not read as more than it
     * is. It sees a collision between declarations whose METHOD SETS DIFFER --
     * Route::post against Route::any (the eSewa pair below), Route::match(['GET','POST'])
     * against Route::post (NEW-DS-ROUTE-SHADOW-01) -- because the loser still has its own
     * $allRoutes key and so still appears in the iteration. It does NOT see a collision
     * between two declarations with the SAME method set, because addToCollections keys
     * $allRoutes by the last method plus the URI too, so the loser is overwritten there as
     * well and vanishes from the iteration entirely. MEASURED, not assumed: reintroducing
     * the `GET /profile` collision of NEW-ROUTE-SHADOW-01 does not trip this test -- it
     * trips test_every_route_name_declared_in_routes_is_registered, which reported
     * `[profile.edit] => web.php:436`.
     *
     * So the same-verb case is covered by two other tests here, from both sides:
     * the name scan catches it whenever the two declarations carry different names (which
     * is what was lost in both NEW-ROUTE-SHADOW-01 and -02), and
     * test_no_duplicate_method_and_uri_is_declared_in_the_route_files catches it
     * statically even when the names are identical, which is the one shape neither
     * runtime check can see.
     */
    public function test_no_route_declaration_is_shadowed_by_a_later_one(): void
    {
        $collection = Route::getRoutes();

        $shadowed = [];

        foreach ($collection as $route) {
            $key = $route->getDomain() . $route->uri();

            foreach ($route->methods() as $method) {
                $winners = $collection->get($method);

                if (!isset($winners[$key]) || $winners[$key] === $route) {
                    continue;
                }

                $winner = $winners[$key];

                $pair = $method . ' ' . $route->uri();

                if (array_key_exists($pair, self::ACCEPTED_SHADOWS)) {
                    continue;
                }

                $shadowed[$pair] = sprintf(
                    '%s %s -- the declaration named "%s" (%s) is dead; "%s" (%s) wins',
                    $method,
                    $route->uri(),
                    (string) $route->getName(),
                    $this->describeAction($route),
                    (string) $winner->getName(),
                    $this->describeAction($winner)
                );
            }
        }

        $this->assertSame(
            [],
            array_values($shadowed),
            "A route declaration is silently shadowed by a later one sharing its method "
            . "and URI. Laravel reports nothing: the earlier action becomes unreachable "
            . "and its name can disappear from the registry. Fix the declaration or, if "
            . "it is genuinely harmless, add it to ACCEPTED_SHADOWS with the evidence:\n  "
            . implode("\n  ", $shadowed)
        );
    }

    private function describeAction(\Illuminate\Routing\Route $route): string
    {
        $uses = $route->getAction('uses');

        if ($uses instanceof \Closure) {
            $reflection = new \ReflectionFunction($uses);

            return sprintf(
                'Closure at %s:%d',
                str_replace(base_path() . '/', '', (string) $reflection->getFileName()),
                (int) $reflection->getStartLine()
            );
        }

        return is_string($uses) ? $uses : $route->getActionName();
    }

    /**
     * Every name written in routes/ must survive registration, measured with comments
     * stripped so a commented-out declaration (routes/web.php has one) is not counted.
     *
     * This duplicates tests/Feature/Platform/RouteRegistrationIntegrityTest on purpose:
     * that suite belongs to another workstream, and the two repairs below are made in
     * routes/, so the guard has to live beside the thing it guards as well.
     */
    public function test_every_route_name_declared_in_routes_is_registered(): void
    {
        $declared = [];

        foreach (glob(base_path('routes') . '/*.php') ?: [] as $path) {
            $stripped = '';
            $depthAt  = [0 => 0];   // line index (0-based) => brace depth at the START of that line
            $line     = 0;
            $depth    = 0;

            foreach (token_get_all((string) file_get_contents($path)) as $token) {
                if (is_array($token)) {
                    $text = ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)
                        ? str_repeat("\n", substr_count($token[1], "\n"))
                        : $token[1];
                } else {
                    $text = $token;
                    if ($token === '{') {
                        $depth++;
                    } elseif ($token === '}') {
                        $depth--;
                    }
                }

                $stripped .= $text;

                /* The depth is taken from the TOKEN stream, not from the text: a route URI such as
                   '{storeSlug?}' carries braces inside a string, and PHP's tokenizer keeps those
                   inside T_CONSTANT_ENCAPSED_STRING where they are correctly invisible here. A
                   single-character `{` / `}` token never contains a newline, so recording the depth
                   after applying it is right for every token shape. */
                $newlines = substr_count($text, "\n");
                for ($n = 0; $n < $newlines; $n++) {
                    $line++;
                    $depthAt[$line] = $depth;
                }
            }

            /*
             * GROUP NAME PREFIXES. Kept IDENTICAL to the copy in
             * tests/Feature/Platform/RouteRegistrationIntegrityTest::declaredRouteNames(); the two
             * guards are duplicated on purpose and one of them being updated alone is the precise
             * failure this duplication exists to catch, so both were changed together.
             *
             * `Route::name('platform.')->group(function () { ... ->name('home') ... })` registers
             * `platform.home`. A scan that took every `->name()` literal at face value would report
             * `home` as a LOST NAME -- a false positive claiming a live route is missing. Measured
             * when the Phase 03 M5 platform-site group was added: eight names reported lost, all
             * eight registered under their prefixed names.
             *
             * This is not a weakening. A name that genuinely disappears inside a prefixed group is
             * still reported, now under the name it was really given.
             */
            $prefixes = [];

            foreach (explode("\n", $stripped) as $i => $text) {
                $depthHere = $depthAt[$i] ?? 0;

                while ($prefixes !== [] && $depthHere <= end($prefixes)['depth']) {
                    array_pop($prefixes);
                }

                if (! preg_match_all('/->name\(\s*[\'"]([^\'"]+)[\'"]\s*\)/', $text, $m)) {
                    continue;
                }

                $opensGroup = str_contains($text, '->group(');

                foreach ($m[1] as $name) {
                    if ($opensGroup) {
                        $prefixes[] = ['prefix' => $name, 'depth' => $depthHere];
                        continue;
                    }

                    $full = '';
                    foreach ($prefixes as $prefix) {
                        $full .= $prefix['prefix'];
                    }

                    $declared[$full . $name][] = basename($path) . ':' . ($i + 1);
                }
            }
        }

        $this->assertNotEmpty($declared, 'The scanner extracted no names, so this would pass vacuously.');

        $lost = [];

        foreach ($declared as $name => $sites) {
            if (array_key_exists($name, self::GATED_ROUTES)) {
                continue;   // asserted below, against its gate's ACTUAL state
            }

            if (!Route::has($name)) {
                $lost[$name] = implode(', ', $sites);
            }
        }

        $this->assertSame([], $lost, "Declared route names missing from the registry: " . print_r($lost, true));
    }

    /**
     * ROUTES DECLARED INSIDE A CONFIG GATE, each mapped to the gate that controls it.
     *
     * A name wrapped in `if (config(...))` is legitimately absent from the registry while the gate
     * is shut, which is exactly the thing the scan above would otherwise report as a LOST route.
     * The entry is not an exemption: `test_every_gated_route_follows_its_gate()` asserts the name
     * against the gate's real state in BOTH directions, so a gated route that disappears when its
     * gate is OPEN still fails, and one that appears when its gate is SHUT fails too.
     *
     * Keep this map tiny. A route belongs here only when a config key decides whether it exists at
     * all, and the reason has to be written down beside it.
     *
     * - `payment.callback.paytm.plan` (F241, `routes/api.php`): the provider-authenticated Paytm
     *   plan callback. It ships CLOSED because no LIVE Paytm transaction has been verified from
     *   this container — there are no Paytm credentials here and no network path to
     *   `securegw.paytm.in` — and the owner's condition is that no callback is exposed until
     *   authenticity, intent binding, replay resistance and concurrency safety are all proven. See
     *   `config/payments.php`.
     */
    private const GATED_ROUTES = [
        'payment.callback.paytm.plan' => 'payments.paytm_callback_enabled',
    ];

    /**
     * A GATED ROUTE EXISTS EXACTLY WHEN ITS GATE SAYS SO — the other half of the exemption above.
     *
     * This is what stops `GATED_ROUTES` from becoming a place to park a route that really did get
     * lost. The route file is read at BOOT, so the gate cannot be flipped and re-measured inside
     * one test; what is measured is agreement between the registry and the gate as this process
     * loaded them, plus the fact that the declaration really is wrapped in that gate.
     */
    public function test_every_gated_route_follows_its_gate(): void
    {
        $this->assertNotEmpty(self::GATED_ROUTES, 'premise: the map is empty, so this is vacuous');

        foreach (self::GATED_ROUTES as $name => $configKey) {
            $open = (bool) config($configKey);

            $this->assertSame($open, Route::has($name),
                $open
                    ? "config('{$configKey}') is TRUE but route '{$name}' is not registered, so the "
                      . 'gate is open and the route is genuinely lost'
                    : "config('{$configKey}') is FALSE but route '{$name}' IS registered, so the "
                      . 'gate is not actually gating anything');

            /*
             * AND THE DECLARATION IS REALLY INSIDE THAT GATE. Without this, an entry here would
             * excuse an ungated route whose name happened to be missing for some other reason.
             */
            $sources = '';

            foreach (glob(base_path('routes') . '/*.php') ?: [] as $path) {
                $sources .= (string) file_get_contents($path);
            }

            $this->assertStringContainsString("config('{$configKey}')", $sources,
                "'{$name}' is listed as gated by {$configKey}, but no route file consults that key");
        }
    }

    /**
     * NEW-ROUTE-SHADOW-01, repaired. BOTH directions:
     * the lost name is back AND the product's own profile screen still owns /profile.
     */
    public function test_profile_edit_is_registered_without_taking_the_product_profile_page(): void
    {
        $this->assertTrue(
            Route::has('profile.edit'),
            'ProfileController::update() ends in Redirect::route(\'profile.edit\') '
            . '(app/Http/Controllers/ProfileController.php:37), so losing this name makes '
            . 'every successful profile save write the record and then 500.'
        );

        $edit = Route::getRoutes()->getByName('profile.edit');

        $this->assertSame('profile/edit', $edit->uri());
        $this->assertStringContainsString('ProfileController@edit', $edit->getActionName());

        // THE POSITIVE DIRECTION: /profile is unchanged. It still serves the WorkDo
        // profile screen under the name `profile`, which partision/header.blade.php:46
        // links to and five GoogleAuthenticationController redirects target.
        $byMethod = [];

        foreach (Route::getRoutes() as $route) {
            if ($route->uri() !== 'profile') {
                continue;
            }

            foreach ($route->methods() as $method) {
                $byMethod[$method] = $route;
            }
        }

        $this->assertArrayHasKey('GET', $byMethod, 'GET /profile disappeared.');
        $this->assertSame('profile', $byMethod['GET']->getName());
        $this->assertStringContainsString(
            'UserController@profile',
            $byMethod['GET']->getActionName(),
            'GET /profile must keep serving the profile screen this product ships. '
            . 'Handing that URI to the Breeze screen instead would change which page a '
            . 'merchant sees, which is a product change and not a defect repair.'
        );

        $this->assertStringContainsString('ProfileController@update', $byMethod['PATCH']->getActionName());
        $this->assertStringContainsString('ProfileController@destroy', $byMethod['DELETE']->getActionName());

        $this->assertSame(url('/profile'), route('profile'));
        $this->assertSame(url('/profile/edit'), route('profile.edit'));
    }

    /**
     * NEW-ROUTE-SHADOW-02, repaired. The live name is the one that survived, and the
     * contact page itself is untouched.
     */
    public function test_the_storefront_contact_page_keeps_the_name_the_views_read(): void
    {
        $this->assertTrue(
            Route::has('page.contact_us'),
            'resources/views/front_end/jQueryRoute.blade.php:333 compares '
            . 'Request::route()->getName() against this literal.'
        );

        $route = Route::getRoutes()->getByName('page.contact_us');

        $this->assertSame('{storeSlug?}/contact-us', $route->uri());
        $this->assertStringContainsString('HomeController@contactUs', $route->getActionName());
        $this->assertNotContains(
            'auth',
            $route->gatherMiddleware(),
            'The storefront contact page is anonymous by design.'
        );

        $this->assertFalse(
            Route::has('contact.us'),
            'The duplicate declaration was removed, not re-homed: re-adding the name '
            . 'would need a second public URL for a page that already has one.'
        );
    }

    /**
     * NEW-DS-ROUTE-SHADOW-01, repaired. The hardened controller now answers, and the
     * anonymous GET is gone.
     */
    public function test_the_delivery_syria_status_endpoint_is_served_by_its_hardened_controller(): void
    {
        $uri = '/api/delivery-syria/orders/update-status';

        // The route table: exactly one POST declaration, and it is the controller.
        $winners = Route::getRoutes()->get('POST');

        $this->assertArrayHasKey('api/delivery-syria/orders/update-status', $winners);
        $this->assertStringContainsString(
            'Api\DeliverySyriaOrderController@updateStatus',
            $winners['api/delivery-syria/orders/update-status']->getActionName(),
            'An inline closure in routes/web.php used to win this slot, which made the '
            . 'per-store webhook secret check dead code.'
        );

        // DENIAL 1: no platform header. This is the reply the closure made impossible.
        $this->postJson($uri, [])
            ->assertStatus(403)
            ->assertJson(['message' => 'Invalid platform.']);

        // DENIAL 2: correct platform, no credential. 403, never 401 -- repo B's
        // lib/network/network.dart turns any 401 under /api into a forced logout.
        $this->postJson($uri, [], ['X-Platform' => 'deliverysyria'])
            ->assertStatus(403)
            ->assertJson(['message' => 'Invalid credentials.']);

        // DENIAL 3: the credential gate precedes validation, so an anonymous caller
        // cannot use a 422 to learn which payloads are well formed.
        $this->postJson($uri, ['product_order_id' => 'ZID-1'], ['X-Platform' => 'deliverysyria'])
            ->assertStatus(403);

        // DENIAL 4: the anonymous GET state-change is gone. It used to reach the
        // `zid_orders` lookup with no credential at all.
        $this->getJson($uri . '?product_order_id=ZID-1&status=1')->assertStatus(405);
    }

    /**
     * NEW-ZID-TOKEN-DUMP-01, repaired, plus the property that makes instance three
     * impossible to add quietly.
     */
    public function test_no_unauthenticated_route_dumps_decrypted_credentials(): void
    {
        foreach (Route::getRoutes() as $route) {
            $this->assertStringNotContainsString(
                'show-token',
                $route->uri(),
                'GET /zid/show-token decrypted a merchant\'s Zid bearer and manager token '
                . 'and returned them as text/plain, gated only by equality against a '
                . 'literal committed in routes/web.php.'
            );
        }

        // THE PROPERTY, not just the instance: no closure route outside `auth` may
        // contain Crypt::decryptString. This is what the URI-substring assertion in
        // UnauthenticatedRouteBoundaryTest::test_zid_statuses_test_route_no_longer_exists
        // could not catch -- that test matched 'zid-statuses-test' and stayed green while
        // /zid/show-token, the same closure shape at a different URI, was live.
        $offenders = [];

        foreach (Route::getRoutes() as $route) {
            $uses = $route->getAction('uses');

            if (!$uses instanceof \Closure) {
                continue;
            }

            if (in_array('auth', $route->gatherMiddleware(), true)) {
                continue;
            }

            $reflection = new \ReflectionFunction($uses);
            $file = (string) $reflection->getFileName();

            if ($file === '' || !is_file($file)) {
                continue;
            }

            $source = implode('', array_slice(
                file($file) ?: [],
                (int) $reflection->getStartLine() - 1,
                (int) $reflection->getEndLine() - (int) $reflection->getStartLine() + 1
            ));

            if (str_contains($source, 'decryptString') || str_contains($source, 'decrypt(')) {
                $offenders[] = sprintf(
                    '%s %s (%s:%d)',
                    implode('|', $route->methods()),
                    $route->uri(),
                    str_replace(base_path() . '/', '', $file),
                    (int) $reflection->getStartLine()
                );
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "An unauthenticated closure route decrypts stored credentials:\n  "
            . implode("\n  ", $offenders)
        );
    }

    /**
     * THE SAME-VERB CASE, which no runtime check can reach: two declarations of one verb
     * and one URI leave only the later one anywhere in the router, so the earlier action
     * is unreachable with nothing to observe. That is the `order-view/{id}` shape, where
     * the surviving copy was the UNAUTHENTICATED one.
     *
     * So it is scanned statically out of the route FILES, with comments stripped first
     * (routes/web.php contains a commented-out declaration, and a raw regex counts it).
     * Every duplicate is inventoried below with the evidence for why it is harmless; a
     * NEW one fails this test.
     *
     * The scan compares the verb and the URI LITERAL as written, so it deliberately
     * over-reports: two declarations of one literal inside different Route::prefix()
     * groups do not collide at all. Those are in the inventory marked as such. Being
     * over-sensitive is the right failure mode here -- a false positive costs one comment,
     * a false negative costs an unreachable security gate.
     */
    public function test_no_duplicate_method_and_uri_is_declared_in_the_route_files(): void
    {
        $accepted = [
            // FOUR ENTRIES LEFT THIS LIST ON 2026-12-13, and they left because the SCANNER was
            // fixed rather than because the routes changed -- which is the useful part. The prefix
            // pass above matched only `->prefix(`, and this file's admin group is written
            // `Route::prefix('admin')->as('admin.')->group(...)`: a STATIC first call in the chain.
            // So every one of the ~140 `api/admin` declarations was keyed on its BARE path, and the
            // four entries that used to sit here -- `post adminlogin`, `get product-brand-status`,
            // `get product-brand-popular`, `get product-label-status` -- were hand-written
            // exemptions for collisions that do not exist. Their own comments blamed the `api`
            // prefix that comes from `bootstrap/app.php` and is genuinely invisible here; that was
            // only half the reason, and the invisible half was fixable. The regex now accepts
            // `::prefix(` as well, which STRENGTHENS this guard twice over: it stops inventing
            // collisions between an admin API route and a same-named merchant web route, and it
            // stops four fabricated exemptions from sitting in the project's own shadowing ledger
            // looking like inspected findings. Measured before and after: 961 declarations scanned,
            // the duplicate set goes from eight keys to the FOUR below, and no new one appears.
            // It surfaced because `MKT-005`'s `api/admin/customer-segments` is the first admin path
            // whose bare spelling collides with a `routes/web.php` declaration -- the next lane to
            // add one would have hit it too.
            //
            // IDENTICAL declarations -- same controller action, same middleware, no name.
            // The later one wins and nothing is lost; copy-paste, not a shadow. RE-KEYED with the
            // `admin/` prefix the scanner can now see, and re-cited: the old citations read
            // api.php:217/:283 and :218/:286 against a real 431/504 and 432/507.
            'post admin/updateStoreLanguage' => 'identical declaration repeated (api.php:431, :504)',
            'get admin/getAvailableLanguages' => 'identical declaration repeated (api.php:432, :507)',
            // IDENTICAL declarations, same action AND same name, inside one group. Re-cited
            // 2026-12-13: these read web.php:982/:999 against a real 1196/1213.
            'post products/attribute_combination' => 'identical declaration repeated (web.php:1196, :1213)',
            // RE-CITED TWICE NOW, which is the point of keeping the history: web.php:931/:949
            // when the exemption was written, :1128/:1146 when P2.5-PKG-C re-pointed it, and
            // :2456/:2474 measured 2026-12-13. The test keys on verb+URI, so it stayed green
            // through every drift -- which is exactly why a stale citation survives in the
            // project's own shadowing ledger until somebody reads the lines, and why three of
            // the four citations in this list were stale when they were re-measured today.
            // Still genuinely harmless: same controller action, same name, same middleware
            // group, later declaration wins.
            'post abandon-wish-emailsend' => 'identical declaration repeated (web.php:2456, :2474)',
        ];

        $seen = [];

        foreach (glob(base_path('routes') . '/*.php') ?: [] as $path) {
            $stripped = '';
            $depthAt  = [0 => 0];
            $line     = 0;
            $depth    = 0;

            foreach (token_get_all((string) file_get_contents($path)) as $token) {
                if (is_array($token)) {
                    $text = ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)
                        ? str_repeat("\n", substr_count($token[1], "\n"))
                        : $token[1];
                } else {
                    $text = $token;
                    if ($token === '{') {
                        $depth++;
                    } elseif ($token === '}') {
                        $depth--;
                    }
                }

                $stripped .= $text;

                $newlines = substr_count($text, "\n");
                for ($n = 0; $n < $newlines; $n++) {
                    $line++;
                    $depthAt[$line] = $depth;
                }
            }

            /*
             * GROUP URI PREFIXES, the same mechanism this file already applies to group NAME
             * prefixes above. A declaration inside `Route::prefix('platform')->group(...)` is
             * registered at `platform/pricing`, not at `pricing`, so keying it on the bare literal
             * made it collide with the unrelated `Route::get('pricing', ...)` at web.php:460 and
             * reported a duplicate that does not exist. Measured when the Phase 03 M5 platform-site
             * group was added.
             *
             * This STRENGTHENS the guard rather than relaxing it: before, two genuinely identical
             * declarations in two DIFFERENT prefixed groups were reported as a collision they are
             * not, and the exemption list below carries three hand-written entries of exactly that
             * kind. Those three stay, because their prefix comes from `bootstrap/app.php`'s api
             * routing and not from a `->prefix()` in the file, so this pass cannot see it.
             */
            $prefixes = [];

            foreach (explode("\n", $stripped) as $i => $text) {
                $depthHere = $depthAt[$i] ?? 0;

                while ($prefixes !== [] && $depthHere <= end($prefixes)['depth']) {
                    array_pop($prefixes);
                }

                if (str_contains($text, '->group(')
                    && preg_match('/(?:->|::)prefix\(\s*[\x27"]([^\x27"]*)[\x27"]\s*\)/', $text, $pm) === 1) {
                    $prefixes[] = ['prefix' => trim($pm[1], '/'), 'depth' => $depthHere];
                    continue;
                }

                $matched = preg_match(
                    '/Route::(get|post|put|patch|delete|any|match|options)\s*\(\s*(\[[^\]]*\]\s*,\s*)?[\x27"]([^\x27"]*)[\x27"]/',
                    $text,
                    $m
                );

                if (!$matched) {
                    continue;
                }

                $uri = trim($m[3], '/');
                foreach (array_reverse($prefixes) as $prefix) {
                    $uri = trim($prefix['prefix'] . '/' . $uri, '/');
                }

                $key = strtolower($m[1]) . ' ' . $uri;
                $seen[$key][] = basename($path) . ':' . ($i + 1);
            }
        }

        $this->assertNotEmpty($seen, 'The scanner extracted no declarations, so this would pass vacuously.');

        $duplicates = [];

        foreach ($seen as $key => $sites) {
            if (count($sites) < 2 || array_key_exists($key, $accepted)) {
                continue;
            }

            $duplicates[$key] = implode(', ', $sites);
        }

        $this->assertSame(
            [],
            $duplicates,
            "One verb and one URI are declared twice in routes/. Only the later "
            . "declaration survives registration, with no error -- which is how an "
            . "authenticated `order-view/{id}` lost its slot to an unauthenticated copy. "
            . "Remove one, or add it to the inventory in this test with the evidence that "
            . "nothing is lost:\n  "
            . print_r($duplicates, true)
        );
    }

    /**
     * Route closures are invisible to UnauthenticatedRouteBoundaryTest, which sweeps by
     * CONTROLLER class and skips any action that is not "Class@method" -- that is exactly
     * how three unauthenticated closures survived every previous sweep in this file's
     * history. So the closures are inventoried explicitly: a new one, or an existing one
     * losing its gate, fails here.
     */
    public function test_the_route_closure_inventory_is_complete_and_gated(): void
    {
        $expected = [
            // Laravel's own health endpoint, declared by the framework in
            // ApplicationBuilder, intentionally public.
            /*
             * THE FOUR MyFatoorah PACKAGE ROUTES, WITHDRAWN AS 404 CLOSURES.
             *
             * They are not declared in this directory. `vendor/myfatoorah/laravel-package`'s
             * service provider registers them (auto-discovered -- `extra.laravel.dont-discover`
             * is empty) and they named methods on a controller WorkDo overwrote, so each answered
             * HTTP 500. They are now closures that answer 404 unconditionally.
             *
             * GATE: NONE, deliberately -- `->withoutMiddleware('web')` reproduces the package's
             * own empty middleware exactly. That is not a hole: the closure takes no input, reads
             * nothing and answers 404 to every caller, so there is nothing to gate. The
             * alternative was worse: inside the `web` group, CSRF runs BEFORE the action and
             * `myfatoorah/webhook` is not in `validateCsrfTokens(except:)`, so a provider's
             * tokenless POST would answer 419 and the declared 404 would never be reached -- a
             * route table that says one thing and does another. Driven, not assumed, by
             * `MyFatoorahPackageRoutesWithdrawnTest::test_the_webhook_answers_404_to_a_tokenless_post`.
             *
             * WHY THE NAMES ARE KEPT: nothing references them (measured across app/, resources/,
             * routes/, packages/, themes/, config/, database/, bootstrap/, .github/ AND tests/ --
             * the suite was missing from the first pass of that census and cost five Feature
             * assertions elsewhere), but `route()` on an undeclared name throws at RENDER time,
             * which turns one dead click into a blank page.
             *
             * THEY ARE LISTED HERE BECAUSE THE CHANGE THAT WITHDREW THEM MOVED THEM BETWEEN TWO
             * CENSUSES: a route rewritten from `Controller@action` to a closure LEAVES the
             * controller-action sweep (which is how `DEAD_ROUTE_ACTIONS` reached 0) and JOINS this
             * one. The first inventory was updated and this one was not, so the branch carried two
             * undeclared Feature failures. That is this test working as designed.
             */
            'GET|HEAD myfatoorah' => [],
            // myfatoorah/laravel-package 2.2.6 (Laravel-12 upgrade, up from 2.2.4) added this fifth
            // sample route pointing at MyFatoorahController@process, which does not exist. Withdrawn
            // as a 404 closure in routes/web.php exactly like its siblings. Registration order puts
            // it between `myfatoorah` and `myfatoorah/callback` (the vendor provider's own order).
            'GET|HEAD myfatoorah/process' => [],
            'GET|HEAD myfatoorah/callback' => [],
            'GET|HEAD myfatoorah/checkout' => [],
            'POST myfatoorah/webhook' => [],
            /*
             * LIVEWIRE v4 FRAMEWORK ASSET ROUTES. The Laravel-12 upgrade bumped livewire/livewire
             * 3.8 -> 4.4 (it is a TRANSITIVE dependency of yajra/laravel-datatables-export, whose
             * constraint `^2.12.8|^3.5.6|^4.0` resolves to Livewire 4 — the only line that supports
             * Laravel 12). Livewire 4 registers these closure routes to serve its compiled component
             * JS/CSS runtime. They are PUBLIC by design — a browser fetches the runtime before any
             * session exists, the same category as any static asset — take NO tenant input and read
             * NO tenant data (`{component}` selects a compiled asset, never a record). The live URL
             * prefix carries a per-build hash (`livewire-<hex>/`) which the loop below canonicalises
             * to `livewire/`, so a future Livewire release cannot silently break this census.
             */
            'GET|HEAD livewire/js/{component}.js' => [],
            'GET|HEAD livewire/css/{component}.css' => [],
            'GET|HEAD livewire/css/{component}.global.css' => [],
            'GET|HEAD up' => [],
            // Settings -> Cache "Clear Cache" button. Any authenticated user can run it
            // and Artisan::call('optimize') is process-global on a shared-database SaaS,
            // which is REPORTED as a finding rather than changed here: it is a shipped
            // merchant-facing control and gating it is a product decision.
            'GET|HEAD config-cache' => ['auth'],
            'GET|HEAD zid/{storeId}/orders' => ['auth'],
            'GET|HEAD zid/{storeId}/webhooks' => ['auth'],
            // The Zid webhook. Anonymous by necessity (Zid's servers call it) and gated by
            // a configured shared secret, which now fails closed -- ZidWebhookSecretTest.
            'POST zid/events/{v?}' => [],
            // packages/workdo/LandingPage/src/Routes/api.php:16. `auth:api` names a guard
            // config/auth.php does not define, so this route can only throw; it fails
            // CLOSED, and packages/ is not editable here. Reported.
            'GET|HEAD api/landingpage' => ['auth:api'],
        ];

        $actual = [];

        foreach (Route::getRoutes() as $route) {
            if (!$route->getAction('uses') instanceof \Closure) {
                continue;
            }

            // Canonicalise Livewire v4's asset-route prefix: it carries a per-build hash
            // (`livewire-<hex>/...`) that changes across Livewire releases. Pin the stable form so
            // this census tracks the ROUTE, not the hash. See the Livewire note in $expected above.
            $uri = preg_replace('#^livewire-[0-9a-f]+/#', 'livewire/', $route->uri());

            $key = implode('|', $route->methods()) . ' ' . $uri;
            $actual[$key] = $route->gatherMiddleware();
        }

        $this->assertSame(
            array_keys($expected),
            array_keys($actual),
            'The set of route closures changed. Every closure route is unreviewable by '
            . 'the controller-based sweep in UnauthenticatedRouteBoundaryTest, so each one '
            . 'has to be listed here with its gate and its justification.'
        );

        foreach ($expected as $key => $required) {
            foreach ($required as $middleware) {
                $this->assertContains(
                    $middleware,
                    array_map('strval', $actual[$key]),
                    "Closure route {$key} lost its `{$middleware}` middleware."
                );
            }
        }
    }
}
